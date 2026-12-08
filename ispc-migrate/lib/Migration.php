<?php
/*
 * ispc-migrate - migration flow
 *
 *  1. analyse the source (SSH)            4. initial sync: files + database (source stays online),
 *  2. create website + DB via the API        then point the copy at the new database right away
 *  3. wait for ISPConfig, optional Redis  5. final sync: source in maintenance, files (--delete) + database
 *                                         6. adapt the app, cron jobs, Let's Encrypt when DNS points here
 *
 * Everything that is created is recorded in /var/lib/ispc-migrate/<domain>.json,
 * so a run can be repeated or continued (e.g. --phase=final later).
 */

final class Migration {

	const STATE_DIR = '/var/lib/ispc-migrate';

	private $opt;
	private $cfg;
	/** @var IspApi */
	private $api;
	/** @var Source|null */
	private $src;
	/** @var Adapter */
	private $adapter;
	private $info = array();
	private $state = array();
	/** @var Target */
	private $target = null;

	public function __construct(array $opt, array $cfg, Adapter $adapter) {
		$this->opt = $opt;
		$this->cfg = $cfg;
		$this->adapter = $adapter;
		$this->src = $opt['source'] !== '' ? new Source($opt['source'], $opt['ssh-port'], $opt['ssh-key'], $opt['source-sudo']) : null;
		$this->api = new IspApi($cfg['url'], $cfg['user'], $cfg['password'], $cfg['verify_tls']);
	}

	/* ================================================================
	 * Entry points
	 * ============================================================== */

	public function check() {
		$this->analyse();
		$this->checkSpace(false);
		Log::step('Ergebnis');
		Log::ok('Quelle ist bereit für die Migration.');
	}

	public function run() {
		if($this->opt['domain'] === '') throw new MigrateError('--domain fehlt.');
		$this->preflightLocal();
		$this->loadState();
		$this->guardRerun();
		$this->analyse();
		$this->printPlan();
		$this->checkSpace(true);
		if($this->opt['dry-run']) {
			Log::step('Dry-Run: es wurde nichts verändert.');
			return;
		}

		$this->api->login();

		Log::step('ISPConfig: Website und Datenbank');
		$this->ensureSite();
		$this->ensureDatabase();
		$this->waitForJobs('Website und Datenbank anlegen');
		$this->ensureWebFolder();
		$this->loadTarget();
		$this->ensureRedis();

		$phase = $this->opt['phase'];
		if($phase === 'initial' || $phase === 'all') {
			Log::step('Erster Abgleich (Quelle bleibt online)');
			// before any file arrives: the copy must never talk to the source database
			$this->writeTargetConfig();
			$this->syncFiles(false);
			if($phase === 'all') {
				// the final sync right after this transfers the database again anyway: one
				// complete dump is enough (files are different: rsync only sends what changed)
				Log::info('Datenbank folgt im finalen Abgleich (bei --phase=all nur einmal übertragen).');
			} else {
				$this->transferDatabase();
			}
			$this->state['phase_initial'] = date('c');
			$this->saveState();
		}

		if($phase === 'final' || $phase === 'all') {
			$this->finalPhase();
		} else {
			Log::step('Erster Abgleich fertig');
			Log::info('Die Kopie nutzt bereits die neue Datenbank. Finalen Abgleich später starten mit:');
			Log::info('  ispc-migrate migrate '.$this->adapter->name().' (gleiche Optionen) --phase=final');
		}
		$this->api->logout();
	}

	private function finalPhase() {
		$maintenance = !$this->opt['no-source-maintenance'];

		Log::step('Finaler Abgleich (Quelle im Wartungsmodus)');
		if($maintenance) {
			if(isset($this->state['maintenance_info'])) $this->info = array_merge($this->info, $this->state['maintenance_info']);
			$before = array_keys($this->info);
			$this->adapter->sourceMaintenanceOn($this->src, $this->info);
			// remember what the adapter noted (e.g. which shops were open) for repeated runs
			if(!isset($this->state['maintenance_info'])) {
				$this->state['maintenance_info'] = array_diff_key($this->info, array_flip($before));
				$this->saveState();
			}
			Log::ok('Quelle im Wartungsmodus');
		}
		try {
			$this->writeTargetConfig();
			$this->syncFiles(true);
			$this->transferDatabase();
		} catch(Throwable $e) {
			if($maintenance) {
				$this->adapter->sourceMaintenanceOff($this->src, $this->info);
				Log::warn('Fehler beim finalen Abgleich – Wartungsmodus der Quelle wieder aus.');
			}
			throw $e;
		}

		try {
			Log::step('SSL');
			$this->ensureSsl(false);

			Log::step('App anpassen ('.$this->adapter->name().')');
			$ctx = $this->context();
			$this->adapter->configure($this->target, $this->info, $ctx);
			$this->state['url'] = $ctx['url'];
			$this->ensureCrons();
			$this->state['phase_final'] = date('c');
			$this->saveState();
		} catch(Throwable $e) {
			Log::err('Die Daten sind übertragen, aber die Anpassung der neuen Instanz ist fehlgeschlagen.');
			Log::info('Nach Behebung erneut ausführen: ispc-migrate migrate '.$this->adapter->name().' (gleiche Optionen) --phase=final');
			if($maintenance) Log::info('Die Quelle ist noch im Wartungsmodus – bei Abbruch dort wieder ausschalten.');
			throw $e;
		}

		if($this->opt['source-online'] && $maintenance) {
			$this->adapter->sourceMaintenanceOff($this->src, $this->info);
			Log::ok('Quelle wieder online (--source-online)');
		}
		$this->summary($ctx);
	}

	/* ================================================================
	 * Analysis
	 * ============================================================== */

	private function preflightLocal() {
		if(posix_getuid() !== 0) throw new MigrateError('Bitte als root ausführen.');
		foreach(array('rsync', 'ssh', 'mysql', 'gzip', 'gunzip', 'sudo', 'sed') as $bin) {
			if(!Shell::exists($bin)) throw new MigrateError($bin.' fehlt auf diesem Server.');
		}
		if(!is_dir('/usr/local/ispconfig/server')) throw new MigrateError('ISPConfig nicht gefunden – das Tool läuft auf dem ISPConfig-Server.');
		if($this->opt['url'] !== '' && !preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/.*)?$#i', $this->opt['url'])) {
			throw new MigrateError('--url muss mit http:// oder https:// und einem Hostnamen beginnen.');
		}
	}

	/**
	 * A finished migration is the live instance: repeating the final sync would
	 * overwrite its database and delete files created since then.
	 */
	private function guardRerun() {
		if(empty($this->state)) return;
		if(!empty($this->state['source']) && $this->state['source'] !== $this->src->label() && !$this->opt['force']) {
			throw new MigrateError('Diese Migration lief bisher von '.$this->state['source'].', nicht von '.$this->src->label().'. Mit --force trotzdem fortsetzen.');
		}
		if(!empty($this->state['phase_final']) && $this->opt['phase'] !== 'initial' && !$this->opt['force']) {
			throw new MigrateError('Die Migration von '.$this->opt['domain'].' wurde am '.$this->state['phase_final'].' abgeschlossen. '
				.'Ein neuer Abgleich überschreibt die Datenbank der neuen Instanz und löscht seitdem hinzugekommene Dateien. '
				.'Nur für Testinstanzen: --force anhängen.');
		}
	}

	private function analyse() {
		Log::step('Quelle analysieren: '.$this->src->label());
		$this->src->checkConnection();
		Log::ok('SSH-Verbindung, rsync und mysqldump vorhanden');

		if($this->adapter instanceof NextcloudAdapter) $this->adapter->sourcePath = $this->src->path;
		$this->info = $this->adapter->detect($this->src);
		$this->info['php'] = $this->src->phpVersion();
		$this->info['app_size'] = $this->src->size($this->src->path);

		Log::ok(ucfirst($this->adapter->name()).' '.$this->info['version'].', PHP '.($this->info['php'] ?: '?')
			.', Dateien '.self::human($this->info['app_size']));
		if(isset($this->info['data_size'])) Log::ok('Datenverzeichnis '.$this->info['datadir'].': '.self::human($this->info['data_size']));

		if($this->info['db']) {
			$d = $this->info['db'];
			list($code, $out) = $this->src->dbQuery($d, "SELECT COALESCE(ROUND(SUM(data_length+index_length)),0) FROM information_schema.tables WHERE table_schema = DATABASE()");
			if($code !== 0) throw new MigrateError('Anmeldung an der Quell-Datenbank '.$d['name'].' fehlgeschlagen: '.implode(' ', $out));
			$this->info['db_size'] = (int)trim(end($out));
			Log::ok('Datenbank '.$d['name'].'@'.$d['host'].': '.self::human($this->info['db_size']));
		} else {
			Log::info('Keine MySQL-Datenbank zu übertragen');
		}
		foreach($this->adapter->warnings($this->info) as $w) Log::warn($w);
	}

	/**
	 * Enough free space on this server for files and database? Websites and MariaDB
	 * usually share the root file system, and filling it takes the database, mail and
	 * every other site down. So the run refuses to start instead of failing halfway.
	 * Files already copied by an earlier run and an existing target database count as
	 * available, because rsync and the import only replace them.
	 */
	private function checkSpace($strict) {
		Log::step('Speicherplatz auf diesem Server');
		$files = (int)$this->info['app_size'] + (isset($this->info['data_size']) ? (int)$this->info['data_size'] : 0);
		// InnoDB needs noticeably more than the logical size after an import (pages, indexes, undo)
		$db = isset($this->info['db_size']) ? (int)ceil($this->info['db_size'] * 1.5) : 0;

		$link = '/var/www/'.$this->opt['domain'];
		$site_dir = ($this->opt['domain'] !== '' && is_dir($link)) ? realpath($link) : false;
		$web_path = $site_dir ?: '/var/www';
		$have_files = $site_dir ? $this->localSize($site_dir) : 0;

		$db_path = '/var/lib/mysql';
		list($code, $out) = Shell::run('mysql -N -B -e '.Shell::q('SELECT @@datadir'));
		if($code === 0 && !empty($out[0]) && is_dir(trim($out[0]))) $db_path = trim($out[0]);
		$have_db = 0;
		if(!empty($this->state['db_name'])) {
			list($code, $out) = Shell::run('mysql -N -B -e '.Shell::q("SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.tables WHERE table_schema = '"
				.addslashes($this->state['db_name'])."'"));
			if($code === 0 && isset($out[0])) $have_db = (int)trim($out[0]);
		}

		// what each file system has to take; web and database often share one
		$need = array();
		$add = function($path, $bytes) use (&$need) {
			$st = @stat($path);
			$dev = $st ? $st['dev'] : $path;
			if(!isset($need[$dev])) $need[$dev] = array('path' => $path, 'bytes' => 0);
			$need[$dev]['bytes'] += max(0, $bytes);
		};
		$add($web_path, $files - $have_files);
		$add($db_path, $db - $have_db);

		$short = array();
		foreach($need as $n) {
			$free = (int)@disk_free_space($n['path']);
			$total = (int)@disk_total_space($n['path']);
			// keep a reserve: 5 % of the file system, at least 2 GB
			$reserve = max((int)($total * 0.05), 2 * 1024 * 1024 * 1024);
			$mount = trim((string)implode('', Shell::run('df --output=target '.Shell::q($n['path']).' | tail -n 1')[1]));
			$line = ($mount !== '' ? $mount : $n['path']).': benötigt '.self::human($n['bytes']).' + Reserve '.self::human($reserve)
				.', frei '.self::human($free);
			if($free - $n['bytes'] < $reserve) $short[] = $line;
			else Log::ok($line);
		}
		if($have_files > 0) Log::info('Bereits kopiert: '.self::human($have_files).' (zählt als vorhanden)');
		if(!empty($this->opt['skip-previews'])) Log::info('Vorschaubilder sind eingerechnet, der echte Bedarf ist mit --skip-previews etwas kleiner.');

		if($short) {
			$msg = "Zu wenig Speicherplatz:\n    ".implode("\n    ", $short)
				."\nEine volle Platte legt MariaDB, Mail und alle anderen Websites auf diesem Server lahm. Erst Platz schaffen (Platte vergrößern).";
			if($strict) throw new MigrateError($msg);
			Log::warn($msg);
		}
	}

	/** size of a local directory in bytes (du, so hard links and sparse files count once) */
	private function localSize($dir) {
		list($code, $out) = Shell::run('du -sb '.Shell::q($dir).' 2>/dev/null | cut -f1');
		return ($code === 0 && isset($out[0])) ? (int)trim($out[0]) : 0;
	}

	private function printPlan() {
		Log::step('Plan');
		Log::info('Domain:   '.$this->opt['domain']);
		Log::info('Kunde:    '.$this->opt['client']);
		Log::info('PHP:      '.($this->opt['php'] !== '' ? $this->opt['php'] : ($this->info['php'] ?: 'Server-Standard')));
		Log::info('Docroot:  web/'.$this->adapter->webFolder($this->info));
		Log::info('Phase:    '.$this->opt['phase']);
		$redis = $this->wantRedis();
		Log::info('Redis:    '.($redis ? $redis.' MB' : 'nein'));
	}

	/* ================================================================
	 * ISPConfig objects
	 * ============================================================== */

	private function resolveClientId() {
		$c = $this->opt['client'];
		if($c === '' || $c === '0' || strtolower($c) === 'admin') return 0;
		if(ctype_digit($c)) return (int)$c;
		$rec = $this->api->call('client_get_by_username', array('username' => $c));
		if(!is_array($rec) || empty($rec['client_id'])) throw new MigrateError('Kunde "'.$c.'" nicht gefunden.');
		return (int)$rec['client_id'];
	}

	private function serverId() {
		return isset($this->cfg['server_id']) && (int)$this->cfg['server_id'] > 0 ? (int)$this->cfg['server_id'] : 1;
	}

	/**
	 * @return array [server_php_id, php cli binary]
	 */
	private function pickPhp($server_id, array $web) {
		$want = $this->opt['php'] !== '' ? $this->opt['php'] : $this->info['php'];

		// ISPConfig's default PHP-FPM (server_php_id 0) is defined by the server config, not by /usr/bin/php
		$default = '';
		foreach(array('php_fpm_ini_path', 'php_fpm_pool_dir', 'php_fpm_init_script') as $k) {
			if(!empty($web[$k]) && preg_match('/php(\d+\.\d+)/', $web[$k], $m)) { $default = $m[1]; break; }
		}
		if($default === '') {
			list($code, $out) = Shell::run('php -r '.Shell::q('echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'));
			$default = ($code === 0 && isset($out[0])) ? trim($out[0]) : '';
		}
		$default_cli = ($default !== '' && is_executable('/usr/bin/php'.$default)) ? '/usr/bin/php'.$default : '/usr/bin/php';
		if($want === '' || $want === $default) return array(0, $default_cli);

		$versions = $this->api->call('server_get_php_versions', array('server_id' => $server_id, 'php' => 'php-fpm', 'get_full_data' => true));
		$names = array();
		foreach((array)$versions as $v) {
			if(isset($v['active']) && $v['active'] === 'n') continue;
			$names[] = $v['name'];
			$hay = $v['name'].' '.$v['php_cli_binary'].' '.$v['php_fpm_init_script'].' '.$v['php_fpm_pool_dir'];
			if(preg_match('/(^|[^0-9.])'.preg_quote($want, '/').'($|[^0-9])/', $hay)) {
				$cli = !empty($v['php_cli_binary']) ? $v['php_cli_binary'] : '/usr/bin/php'.$want;
				return array((int)$v['server_php_id'], $cli);
			}
		}
		throw new MigrateError('PHP '.$want.' ist in ISPConfig nicht eingerichtet (Standard: '.($default ?: '?')
			.($names ? ', zusätzlich: '.implode(', ', $names) : '').'). PHP-Version unter System > Zusätzliche PHP-Versionen anlegen oder --php angeben.');
	}

	private function ensureSite() {
		if(!empty($this->state['site_id'])) {
			Log::ok('Website existiert bereits (ID '.$this->state['site_id'].')');
			return;
		}

		$domain = $this->opt['domain'];
		$existing = $this->api->call('sites_web_domain_get', array('primary_id' => array('domain' => $domain)));
		if(!empty($existing)) {
			throw new MigrateError('Die Domain '.$domain.' gibt es in ISPConfig schon. Andere Domain wählen oder die Website vorher löschen.');
		}

		$client_id = $this->resolveClientId();
		$server_id = $this->serverId();
		$web = $this->api->call('server_get', array('server_id' => $server_id, 'section' => 'web'));
		$web = is_array($web) ? $web : array();
		$server_type = !empty($web['server_type']) ? $web['server_type'] : 'apache';
		list($php_id, $php_cli) = $this->pickPhp($server_id, $web);
		$app_folder = $this->adapter->webFolder($this->info);
		// prepared configuration of the webpresets extension, if installed (nginx only)
		$preset = ($server_type === 'nginx' && !$this->opt['no-preset']) ? $this->findWebpreset() : null;
		// such a snippet sets the document root sub folder itself; with ISPConfig's web folder
		// option on top the root would be web/public/public
		$web_folder = ($preset && $this->adapter->webpresetSetsWebFolder($this->info)) ? '' : $app_folder;

		$params = array(
			'server_id' => $server_id, 'ip_address' => '*', 'ipv6_address' => '', 'domain' => $domain,
			'type' => 'vhost', 'parent_domain_id' => 0, 'vhost_type' => 'name',
			'hd_quota' => -1, 'traffic_quota' => -1, 'traffic_quota_lock' => 'n',
			// ISPConfig's error pages live in web/error and are unreachable with a sub folder
			// as document root (internal redirect loop -> 500), the app brings its own
			'cgi' => 'n', 'ssi' => 'n', 'suexec' => 'y', 'errordocs' => ($app_folder === '' && $this->adapter->errorDocs($this->info)) ? 1 : 0,
			'subdomain' => $this->opt['www'] ? 'www' : 'none',
			'php' => 'php-fpm', 'server_php_id' => $php_id, 'php_fpm_use_socket' => 'y',
			'pm' => 'ondemand', 'pm_max_children' => 10, 'pm_process_idle_timeout' => 10, 'pm_max_requests' => 0,
			'ruby' => 'n', 'python' => 'n', 'perl' => 'n',
			'redirect_type' => '', 'redirect_path' => '',
			'ssl' => 'n', 'ssl_letsencrypt' => 'n',
			'stats_type' => '', 'allow_override' => 'All',
			'web_folder' => $web_folder,
			'custom_php_ini' => $this->adapter->phpIni($this->info),
			'nginx_directives' => ($server_type === 'nginx' && !$preset) ? $this->adapter->nginxDirectives($this->info) : '',
			'apache_directives' => $server_type !== 'nginx' ? $this->adapter->apacheDirectives($this->info) : '',
			'backup_interval' => '', 'backup_copies' => 1,
			'active' => 'y', 'http_port' => '80', 'https_port' => '443',
		);

		$id = $this->api->call('sites_web_domain_add', array('client_id' => $client_id, 'params' => $params, 'readonly' => false));
		if(!$id) throw new MigrateError('Website konnte nicht angelegt werden.');

		if($preset && !$this->applyWebpreset((int)$id, $preset['id'])) {
			// never leave the website without a configuration for the app: use the built-in one
			Log::warn('Das Schnipsel "'.$preset['name'].'" der Extension webpresets ließ sich nicht zuweisen, nutze die eingebaute nginx-Konfiguration.');
			$preset = null;
			$rec = $this->api->call('sites_web_domain_get', array('primary_id' => (int)$id));
			if(!is_array($rec)) throw new MigrateError('Website '.$id.' nicht gefunden.');
			$rec['nginx_directives'] = $this->adapter->nginxDirectives($this->info);
			$rec['web_folder'] = $app_folder;
			$this->api->call('sites_web_domain_update', array('client_id' => $client_id, 'primary_id' => (int)$id, 'params' => $rec));
		}

		$this->state = array_merge($this->state, array(
			'domain' => $domain, 'app' => $this->adapter->name(), 'source' => $this->src->label(),
			'site_id' => (int)$id, 'client_id' => $client_id, 'server_id' => $server_id,
			'server_type' => $server_type, 'server_php_id' => $php_id, 'php_cli' => $php_cli,
		));
		if($this->opt['url'] !== '') $this->state['url_override'] = rtrim($this->opt['url'], '/');
		if($preset) $this->state['webpreset'] = $preset;
		$this->saveState();
		Log::ok('Website '.$domain.' angelegt (ID '.$id.', '.$server_type.', PHP-ID '.$php_id.')');
		if($preset) Log::ok('nginx-Konfiguration: Schnipsel "'.$preset['name'].'" der Extension webpresets');
	}

	/**
	 * Assign a directive snippet to the website. The remote API ignores directive_snippets_id
	 * (in the panel a form plugin stores it, the field is not part of the form definition), so
	 * this uses ISPConfig's own datalog function: the change reaches the web server like one
	 * made in the panel. Returns false if the snippet is not stored afterwards.
	 */
	private function applyWebpreset($site_id, $snippet_id) {
		$php = 'define("SCRIPT_PATH", "/usr/local/ispconfig/server"); $_SERVER["SCRIPT_FILENAME"] = SCRIPT_PATH."/server.php"; chdir(SCRIPT_PATH);'
			.' require SCRIPT_PATH."/lib/config.inc.php"; if(!defined("LOGLEVEL_INFO")) define("LOGLEVEL_INFO", 1); require SCRIPT_PATH."/lib/app.inc.php";'
			.' if(method_exists($app, "setCaller")) $app->setCaller("ispc-migrate");'
			.' $app->dbmaster->datalogUpdate("web_domain", array("directive_snippets_id" => '.(int)$snippet_id.'), "domain_id", '.(int)$site_id.');'
			.' $r = $app->dbmaster->queryOneRecord("SELECT directive_snippets_id FROM web_domain WHERE domain_id = ?", '.(int)$site_id.');'
			.' echo "\nsnippet=".(is_array($r) ? (int)$r["directive_snippets_id"] : 0)."\n";';
		list($code, $out) = Shell::run('php -d display_errors=0 -r '.Shell::q($php));
		if($code === 0 && in_array('snippet='.(int)$snippet_id, array_map('trim', $out), true)) return true;
		Log::debug('applyWebpreset: Exit '.$code.' '.implode(' | ', array_slice($out, -5)));
		return false;
	}

	/**
	 * The nginx snippet of the webpresets extension for this app: array(id, name) or null.
	 * Read from the local ISPConfig database as root (the remote API has no function for
	 * directive snippets); this tool runs on the master, see preflightLocal().
	 */
	private function findWebpreset() {
		$key = $this->adapter->webpresetKey($this->info);
		if($key === '' || !preg_match('/^[a-z0-9-]+$/', $key) || !is_file('/usr/local/ispconfig/extensions/webpresets/active')) return null;
		list($code, $out) = Shell::run('php -r '.Shell::q('include "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_database"];'));
		$dbname = ($code === 0 && !empty($out[0]) && preg_match('/^[A-Za-z0-9_]+$/', trim($out[0]))) ? trim($out[0]) : 'dbispconfig';
		$sql = "SELECT s.directive_snippets_id, s.name FROM webpresets_snippet w INNER JOIN directive_snippets s ON s.directive_snippets_id = w.directive_snippets_id"
			." WHERE w.preset_key = '".$key."' AND w.type = 'nginx' AND s.type = 'nginx' AND s.active = 'y' AND s.customer_viewable = 'y' LIMIT 1";
		list($code, $out) = Shell::run('mysql --default-character-set=utf8mb4 -N -B -D '.Shell::q($dbname).' -e '.Shell::q($sql));
		if($code !== 0 || empty($out[0])) return null;
		$row = explode("\t", $out[0], 2);
		if(count($row) !== 2 || (int)$row[0] < 1) return null;
		// the name is only shown and kept in the state file: never let an odd byte break json_encode()
		return array('id' => (int)$row[0], 'name' => mb_convert_encoding($row[1], 'UTF-8', 'UTF-8'));
	}

	/** same placeholders and rules as ISPConfig's tools_sites::replacePrefix() */
	private function replacePrefix($prefix, $client_id, $client_name) {
		$name = strtolower(trim($client_name));
		$conv = '';
		for($i = 0; $i < strlen($name); $i++) {
			if($name[$i] === ' ') continue;
			$conv .= (strpos('abcdefghijklmnopqrstuvwxyz0123456789_', $name[$i]) !== false) ? $name[$i] : '_';
		}
		if($conv === '') $conv = 'default';
		return str_replace(
			array('[CLIENTNAME]', '[CLIENTID]', '[DOMAINID]'),
			array($conv, $client_id, (int)$this->state['site_id']),
			(string)$prefix);
	}

	private function ensureDatabase() {
		if(!$this->info['db']) return;
		if(!empty($this->state['db_id'])) {
			Log::ok('Datenbank existiert bereits ('.$this->state['db_name'].')');
			return;
		}

		$client_id = (int)$this->state['client_id'];
		$sid = (int)$this->state['server_id'];

		// prefixes as configured in ISPConfig (System > Main Config > Sites), e.g. c[CLIENTID]
		$cfg = $this->api->call('system_config_get', array('section' => 'sites'));
		$client_name = 'admin';
		if($client_id > 0) {
			$c = $this->api->call('client_get', array('client_id' => $client_id));
			$client_name = is_array($c) && isset($c['username']) ? $c['username'] : '';
		}
		$db_prefix = $this->replacePrefix(isset($cfg['dbname_prefix']) ? $cfg['dbname_prefix'] : '', $client_id, $client_name);
		$user_prefix = $this->replacePrefix(isset($cfg['dbuser_prefix']) ? $cfg['dbuser_prefix'] : '', $client_id, $client_name);

		$base = slug(explode('.', $this->opt['domain'])[0], 10);
		if($base === '') $base = 'app';
		$pass = random_password(24);

		for($try = 0; $try < 5; $try++) {
			$suffix = $try === 0 ? '' : (string)random_int(10, 99);
			$name = $db_prefix.$base.$suffix;
			$user = substr($user_prefix.$base.$suffix, 0, 32);
			$uid = 0;
			$dbid = 0;
			try {
				$uid = $this->api->call('sites_database_user_add', array('client_id' => $client_id, 'params' => array(
					'server_id' => $sid, 'database_user' => $user, 'database_password' => $pass)));
				$dbid = $this->api->call('sites_database_add', array('client_id' => $client_id, 'params' => array(
					'server_id' => $sid, 'type' => 'mysql', 'parent_domain_id' => (int)$this->state['site_id'],
					'database_name' => $name, 'database_user_id' => (int)$uid, 'database_ro_user_id' => 0,
					'database_charset' => 'utf8mb4', 'remote_access' => 'n', 'remote_ips' => '',
					'backup_interval' => 'none', 'backup_copies' => 1, 'active' => 'y')));
				$this->state = array_merge($this->state, array('db_id' => (int)$dbid, 'db_user_id' => (int)$uid,
					'db_name' => $name, 'db_user' => $user, 'db_pass' => $pass));
				$this->saveState();
				Log::ok('Datenbank '.$name.' mit Benutzer '.$user.' angelegt');
				return;
			} catch(MigrateError $e) {
				if($uid && !$dbid) {
					try { $this->api->call('sites_database_user_delete', array('primary_id' => (int)$uid)); } catch(Exception $x) {}
				}
				if(stripos($e->getMessage(), 'unique') === false && stripos($e->getMessage(), 'already') === false) throw $e;
			}
		}
		throw new MigrateError('Kein freier Datenbankname gefunden.');
	}

	private function waitForJobs($what) {
		$timeout = isset($this->cfg['job_timeout']) ? (int)$this->cfg['job_timeout'] : 600;
		$start = time();
		$shown = false;
		while(true) {
			$n = (int)$this->api->call('monitor_jobqueue_count', array('server_id' => (int)$this->state['server_id']));
			if($n === 0) break;
			if(!$shown) { Log::info('Warte auf ISPConfig ('.$what.', läuft jede Minute) …'); $shown = true; }
			if(time() - $start > $timeout) {
				throw new MigrateError('ISPConfig hat die Jobs nach '.$timeout.' s nicht abgearbeitet (Monitor > Jobqueue prüfen, läuft der ISPConfig-Cronjob?).');
			}
			sleep(5);
		}
		if($shown) Log::ok('ISPConfig fertig ('.(time() - $start).' s)');
	}

	/**
	 * Make sure the document root sub folder (e.g. web/public for Shopware) is really set.
	 * Seen on a real ISPConfig 3.3 install: sites_web_domain_add accepted the record but
	 * stored web_folder empty, so nginx served web/ (403/500). Checked and repaired here,
	 * also for sites created by an earlier version of this tool.
	 */
	private function ensureWebFolder() {
		$want = $this->adapter->webFolder($this->info);
		if($want === '') return;
		// the snippet of the webpresets extension sets the sub folder (##subroot##), the web folder stays empty
		if(!empty($this->state['webpreset']) && $this->adapter->webpresetSetsWebFolder($this->info)) return;
		$rec = $this->api->call('sites_web_domain_get', array('primary_id' => (int)$this->state['site_id']));
		if(!is_array($rec)) throw new MigrateError('Website '.$this->state['site_id'].' nicht gefunden.');
		if(trim((string)$rec['web_folder'], '/') === $want) return;

		Log::info('Web-Ordner ist "'.$rec['web_folder'].'", setze ihn auf "'.$want.'" …');
		$rec['web_folder'] = $want;
		$this->api->call('sites_web_domain_update', array('client_id' => (int)$this->state['client_id'], 'primary_id' => (int)$this->state['site_id'], 'params' => $rec));
		$this->waitForJobs('Web-Ordner setzen');
		$rec = $this->api->call('sites_web_domain_get', array('primary_id' => (int)$this->state['site_id']));
		if(trim((string)$rec['web_folder'], '/') !== $want) {
			throw new MigrateError('ISPConfig übernimmt den Web-Ordner "'.$want.'" nicht. Bitte im Panel unter Sites > Website > '
				.$this->state['domain'].' prüfen, oder mir die Ausgabe von "ispc-migrate status '.$this->state['domain'].'" schicken.');
		}
		Log::ok('Docroot: web/'.$want);
	}

	private function loadTarget() {
		$site = $this->api->call('sites_web_domain_get', array('primary_id' => (int)$this->state['site_id']));
		if(!is_array($site) || empty($site['document_root']) || $site['document_root'] === '-') {
			throw new MigrateError('Website-Daten unvollständig (document_root).');
		}
		if(!is_dir($site['document_root'].'/web')) {
			throw new MigrateError($site['document_root'].'/web existiert nicht. Läuft die Website auf diesem Server (server_id '.$this->state['server_id'].')?');
		}
		$db = !empty($this->state['db_name'])
			? array('name' => $this->state['db_name'], 'user' => $this->state['db_user'], 'pass' => $this->state['db_pass'])
			: array();
		$this->target = new Target($site, (string)$this->state['php_cli'], $db);

		if($db) {
			try { $this->target->sql('SELECT 1'); }
			catch(MigrateError $e) { throw new MigrateError('Neue Datenbank nicht erreichbar: '.$e->getMessage()); }
		}
		Log::ok('Ziel: '.$this->target->docroot().' ('.$this->target->user().':'.$this->target->group().', '.$this->target->php.')');
	}

	private function wantRedis() {
		if(!empty($this->state['redis'])) return (int)$this->opt['redis'] > 0 ? (int)$this->opt['redis'] : 128;
		if($this->opt['no-redis']) return 0;
		if((int)$this->opt['redis'] > 0) return (int)$this->opt['redis'];
		return $this->adapter->wantsRedis($this->info) ? 128 : 0;
	}

	private function ensureRedis() {
		if(empty($this->state['redis'])) {
			$mb = $this->wantRedis();
			if($mb <= 0) return;
			$tbl = $this->redisinstInstalled();
			if(!$tbl) {
				Log::warn('Redis gewünscht, aber das Modul redisinst ist nicht installiert – ohne Redis weiter.');
				return;
			}
			$out = Shell::mustRun('php '.Shell::q(__DIR__.'/redis_helper.php').' '.(int)$this->state['site_id'].' '.$mb, 'Redis-Instanz anlegen');
			$r = json_decode(end($out), true);
			if(!is_array($r)) throw new MigrateError('Redis-Helfer: unerwartete Ausgabe '.implode(' ', $out));
			$this->state['redis'] = $r;
			$this->saveState();
			Log::ok('Redis-Instanz '.$r['instance_id'].' ('.$mb.' MB) '.($r['created'] ? 'angelegt' : 'vorhanden'));
			$this->waitForJobs('Redis-Instanz');
		}

		// the service is started by the redisinst plugin; give it a moment
		$sock = $this->state['redis']['socket_path'];
		for($i = 0; $i < 24 && !file_exists($sock); $i++) sleep(5);
		if(file_exists($sock)) Log::ok('Redis läuft: '.$sock);
		else Log::warn('Redis-Socket '.$sock.' noch nicht da – Status unter Sites > Datenbanken > Redis prüfen.');
	}

	private function redisinstInstalled() {
		return is_file('/usr/local/ispconfig/extensions/redisinst/active');
	}

	private function ensureCrons() {
		$done = isset($this->state['crons']) ? $this->state['crons'] : array();
		foreach($this->adapter->crons($this->target, $this->info) as $c) {
			$key = md5($c[5]);
			if(isset($done[$key])) continue;
			$id = $this->api->call('sites_cron_add', array('client_id' => (int)$this->state['client_id'], 'params' => array(
				'server_id' => (int)$this->state['server_id'], 'parent_domain_id' => (int)$this->state['site_id'],
				'type' => 'full', 'command' => $c[5],
				'run_min' => $c[0], 'run_hour' => $c[1], 'run_mday' => $c[2], 'run_month' => $c[3], 'run_wday' => $c[4],
				'log' => 'n', 'active' => 'y')));
			$done[$key] = (int)$id;
			Log::ok('Cronjob: '.implode(' ', array_slice($c, 0, 5)).'  '.$c[5]);
		}
		$this->state['crons'] = $done;
		$this->saveState();
	}

	/**
	 * Let's Encrypt, but only when the domain already resolves to this server
	 * (otherwise ISPConfig would fail the challenge and switch SSL off again).
	 */
	public function ensureSsl($force) {
		if(!empty($this->state['ssl'])) { Log::ok('SSL bereits aktiv'); return true; }
		if($this->opt['no-ssl']) { Log::info('SSL übersprungen (--no-ssl)'); return false; }

		$domain = $this->state['domain'];
		$ips = gethostbynamel($domain) ?: array();
		list($code, $local) = Shell::run('hostname -I');
		$local = preg_split('/\s+/', trim(implode(' ', $local)));
		// behind NAT the domain points to the public address of the router
		$public = trim((string)@file_get_contents('https://api.ipify.org', false, stream_context_create(array('http' => array('timeout' => 5)))));
		if($public !== '') $local[] = $public;
		if(!array_intersect($ips, $local) && !$force) {
			Log::warn('DNS von '.$domain.' zeigt nicht auf diesen Server ('.($ips ? implode(', ', $ips) : 'kein Eintrag').') – SSL später mit: ispc-migrate ssl '.$domain);
			return false;
		}

		$rec = $this->api->call('sites_web_domain_get', array('primary_id' => (int)$this->state['site_id']));
		$rec['ssl'] = 'y';
		$rec['ssl_letsencrypt'] = 'y';
		$rec['rewrite_to_https'] = 'y';
		$this->api->call('sites_web_domain_update', array('client_id' => (int)$this->state['client_id'], 'primary_id' => (int)$this->state['site_id'], 'params' => $rec));
		$this->waitForJobs("Let's Encrypt");
		$rec = $this->api->call('sites_web_domain_get', array('primary_id' => (int)$this->state['site_id']));
		if($rec['ssl'] === 'y' && $rec['ssl_letsencrypt'] === 'y') {
			$this->state['ssl'] = true;
			$this->saveState();
			Log::ok("Let's-Encrypt-Zertifikat aktiv, http leitet auf https um");
			return true;
		}
		Log::warn("Let's Encrypt fehlgeschlagen (Log: /var/log/ispconfig/acme.log) – Website läuft vorerst per http.");
		return false;
	}

	/* ================================================================
	 * Transfer
	 * ============================================================== */

	/** configuration files of the copy: source content + target database/paths, never the raw source files */
	private function writeTargetConfig() {
		$this->adapter->configureDatabase($this->target, $this->info, $this->context());
	}

	private function syncFiles($final) {
		$t = $this->target;
		$dst = $t->webDir();
		$t->assertOwnDir($dst);

		// first run: remove ISPConfig's placeholder files (in web/ and in the web folder)
		if(!$final && empty($this->state['files_synced'])) {
			$folder = $this->adapter->webFolder($this->info);
			foreach(array_unique(array('', $folder)) as $sub) {
				$dir = $dst.($sub !== '' ? '/'.$sub : '');
				foreach(array('index.html', 'standard_index.html', 'robots.txt', 'favicon.ico') as $f) {
					$srcfile = $this->src->path.($sub !== '' ? '/'.$sub : '').'/'.$f;
					if($t->fileExists($dir.'/'.$f) && !$this->src->exists($srcfile)) {
						$t->runAsUser('rm -f -- '.Shell::q($dir.'/'.$f));
					}
				}
			}
		}

		$mode = fileperms($dst) & 0777;   // rsync copies the mode of the source directory
		$excludes = array_merge($this->adapter->excludes($this->info), $this->adapter->managedFiles($this->info));
		$this->rsync($this->src->path, $dst, $excludes, $final, array('/stats/', '/error/', '/.well-known/'));
		chmod($dst, $mode);

		foreach($this->adapter->extraSyncs($this->info, $t) as $x) {
			if(!file_exists($x['dst'])) {
				$t->mustRunAsUser('mkdir -p -m 0750 '.Shell::q($x['dst']), 'Verzeichnis '.$x['dst']);
			}
			$t->assertOwnDir($x['dst']);
			$xmode = fileperms($x['dst']) & 0777;
			$this->rsync($x['src'], $x['dst'], $x['excludes'], $final, array());
			chmod($x['dst'], $xmode);
		}
		$this->state['files_synced'] = date('c');
		$this->saveState();
	}

	private function rsync($from, $to, array $excludes, $final, array $protect) {
		$t = $this->target;
		$progress = (function_exists('posix_isatty') && posix_isatty(STDOUT)) ? ' --info=progress2 --human-readable' : ' --stats';
		// -a without -D: no device files or sockets from the source; no setuid/setgid bits,
		// nothing world-writable; group read so nginx (member of the client group) can serve files
		$cmd = 'rsync -rlptgo --protect-args'.$progress
			.' --chown='.Shell::q($t->user().':'.$t->group()).' --chmod='.Shell::q('ug-s,o-w,Dg+rx,Fg+r')
			.' -e '.Shell::q($this->src->rsyncShell()).$this->src->rsyncPathOption();
		foreach($excludes as $e) $cmd .= ' --exclude='.Shell::q($e);
		if($final) {
			$cmd .= ' --delete';
			foreach($protect as $p) $cmd .= ' --filter='.Shell::q('P '.$p);
		}
		$cmd .= ' '.Shell::q($this->src->rsyncRemote(rtrim($from, '/').'/')).' '.Shell::q(rtrim($to, '/').'/');
		Log::info('rsync '.$from.' → '.$to.($final ? ' (mit --delete)' : ''));

		// exit 24 = files vanished during transfer: normal while the source is live
		list($code, $out) = Shell::run($cmd, true);
		if($code === 24 && !$final) {
			Log::warn('Einige Dateien sind während der Übertragung verschwunden (Quelle ist live) – der finale Abgleich holt den Rest.');
		} elseif($code !== 0) {
			throw new MigrateError('rsync fehlgeschlagen (Exit '.$code.')');
		}
		Log::ok('Dateien übertragen: '.$to);
	}

	private function transferDatabase() {
		if(!$this->info['db']) return;
		$d = $this->info['db'];

		// MySQL 8 sources: no GTID statements, MariaDB has no utf8mb4_0900_* collations
		list($code) = $this->src->exec('mysqldump --help 2>/dev/null | grep -q set-gtid-purged');
		$gtid = $code === 0 ? ' --set-gtid-purged=OFF' : '';

		// --no-autocommit: one COMMIT per table instead of one per INSERT, much faster import into InnoDB
		$dump = 'mysqldump --single-transaction --quick --no-autocommit --routines --triggers --no-tablespaces --hex-blob'
			.' --default-character-set=utf8mb4'.$gtid.' -h '.Shell::q($d['host']).' -P '.intval($d['port']).' -u '.Shell::q($d['user'])
			.' '.Shell::q($d['name']).' | gzip -1';

		// passwords: source via stdin into MYSQL_PWD on the source, target via the environment
		$cmd = 'printf "%s\n" "$SRC_DB_PASS" | '.$this->src->remote(Source::withDbPassword($dump))
			.' | gunzip'
			.' | sed -E '.Shell::q('s/DEFINER=`[^`]+`@`[^`]+`//g; s/utf8mb4_0900_[a-z_]+/utf8mb4_unicode_ci/g')
			// imported as the website's own DB user: a dump can never touch other databases,
			// and views/triggers/routines get that user as definer
			.' | MYSQL_PWD="$DST_DB_PASS" mysql -h localhost -u "$DST_DB_USER" --default-character-set=utf8mb4 "$DST_DB_NAME"';

		Log::info('Datenbank '.$d['name'].' → '.$this->state['db_name'].' ('.self::human(isset($this->info['db_size']) ? $this->info['db_size'] : 0).') …');
		Log::info('  Fortschritt in einer zweiten Konsole: mysql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=\''.$this->state['db_name'].'\'"');
		$start = time();
		Shell::mustRun($cmd, 'Datenbank-Übertragung', false, array(
			'SRC_DB_PASS' => $d['pass'],
			'DST_DB_PASS' => $this->state['db_pass'], 'DST_DB_USER' => $this->state['db_user'], 'DST_DB_NAME' => $this->state['db_name'],
		));
		Log::ok('Datenbank übertragen ('.(time() - $start).' s)');
	}

	/* ================================================================
	 * Helpers
	 * ============================================================== */

	private function context() {
		$https = !empty($this->state['ssl']);
		$host = $this->state['domain'];
		$override = $this->opt['url'] !== '' ? rtrim($this->opt['url'], '/') : (isset($this->state['url_override']) ? $this->state['url_override'] : '');
		$url = $override !== '' ? $override : ($https ? 'https' : 'http').'://'.$host;
		return array(
			'url'     => $url,
			'scheme'  => (string)parse_url($url, PHP_URL_SCHEME),
			'host'    => (string)parse_url($url, PHP_URL_HOST),
			'www'     => (bool)$this->opt['www'],
			'db_name' => isset($this->state['db_name']) ? $this->state['db_name'] : '',
			'db_user' => isset($this->state['db_user']) ? $this->state['db_user'] : '',
			'db_pass' => isset($this->state['db_pass']) ? $this->state['db_pass'] : '',
			'redis'   => !empty($this->state['redis']) ? $this->state['redis'] : null,
		);
	}

	private function summary(array $ctx) {
		Log::step('Fertig');
		Log::info('URL:        '.$ctx['url']);
		Log::info('Verzeichnis: '.$this->target->webDir());
		if($ctx['db_name'] !== '') Log::info('Datenbank:  '.$ctx['db_name'].' / '.$ctx['db_user'].' (Passwort in '.$this->stateFile().')');
		if($ctx['redis']) Log::info('Redis:      '.$ctx['redis']['socket_path']);
		foreach($this->adapter->notes($this->target, $this->info, $ctx) as $n) Log::info('Hinweis:    '.$n);
		if(!$this->opt['source-online'] && !$this->opt['no-source-maintenance']) {
			Log::info('Die alte Instanz bleibt im Wartungsmodus. Ihre Cronjobs/Worker auf dem Quellserver laufen weiter – dort abschalten.');
		}
	}

	private function stateFile() {
		return self::STATE_DIR.'/'.preg_replace('/[^a-z0-9.-]/', '_', strtolower($this->opt['domain'])).'.json';
	}

	private function loadState() {
		$f = $this->stateFile();
		$this->state = is_file($f) ? (json_decode(file_get_contents($f), true) ?: array()) : array();
		if(!empty($this->state['app']) && $this->state['app'] !== $this->adapter->name()) {
			throw new MigrateError('Für '.$this->opt['domain'].' gibt es schon eine Migration mit "'.$this->state['app'].'" ('.$f.').');
		}
	}

	private function saveState() {
		if(!is_dir(self::STATE_DIR)) mkdir(self::STATE_DIR, 0700, true);
		$f = $this->stateFile();
		$json = json_encode($this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$tmp = $f.'.tmp';
		$old = umask(077);
		file_put_contents($tmp, $json."\n");
		umask($old);
		rename($tmp, $f);
	}

	public static function human($bytes) {
		$u = array('B', 'KB', 'MB', 'GB', 'TB');
		$i = 0;
		$b = (float)$bytes;
		while($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
		return round($b, $i ? 1 : 0).' '.$u[$i];
	}

	/**
	 * "ispc-migrate remove <domain>": delete everything this tool created in ISPConfig
	 * (cron jobs, Redis instance, database, database user, website incl. files).
	 * The source is not touched.
	 */
	public function remove() {
		$this->loadState();
		if(empty($this->state['site_id'])) throw new MigrateError('Keine Migration für '.$this->opt['domain'].' gefunden.');
		$this->api->login();
		Log::step('Entferne '.$this->state['domain'].' aus ISPConfig');
		foreach((array)(isset($this->state['crons']) ? $this->state['crons'] : array()) as $id) {
			try { $this->api->call('sites_cron_delete', array('cron_id' => (int)$id)); Log::ok('Cronjob '.$id); } catch(MigrateError $e) { Log::warn($e->getMessage()); }
		}
		if(!empty($this->state['redis']['instance_id'])) {
			list($code, $out) = Shell::run('php '.Shell::q(__DIR__.'/redis_helper.php').' delete '.(int)$this->state['redis']['instance_id']);
			if($code === 0) Log::ok('Redis-Instanz '.$this->state['redis']['instance_id']); else Log::warn('Redis: '.implode(' ', $out));
		}
		if(!empty($this->state['db_id'])) {
			try { $this->api->call('sites_database_delete', array('primary_id' => (int)$this->state['db_id'])); Log::ok('Datenbank '.$this->state['db_name']); } catch(MigrateError $e) { Log::warn($e->getMessage()); }
		}
		if(!empty($this->state['db_user_id'])) {
			try { $this->api->call('sites_database_user_delete', array('primary_id' => (int)$this->state['db_user_id'])); Log::ok('DB-Benutzer '.$this->state['db_user']); } catch(MigrateError $e) { Log::warn($e->getMessage()); }
		}
		$this->api->call('sites_web_domain_delete', array('primary_id' => (int)$this->state['site_id']));
		Log::ok('Website '.$this->state['domain'].' (inkl. Dateien)');
		$this->waitForJobs('Löschen');
		rename($this->stateFile(), $this->stateFile().'.removed-'.date('Ymd-His'));
		$this->api->logout();
		Log::ok('Fertig. Die Quelle wurde nicht verändert (sie bleibt ggf. im Wartungsmodus).');
	}

	/** "ispc-migrate ssl <domain>" */
	public function sslOnly() {
		$this->loadState();
		if(empty($this->state['site_id'])) throw new MigrateError('Keine Migration für '.$this->opt['domain'].' gefunden.');
		$this->api->login();
		if(!$this->ensureSsl($this->opt['force'])) return;
		$this->loadTarget();
		$ctx = $this->context();
		if(!empty($this->state['url']) && $this->state['url'] !== $ctx['url']) {
			Log::step('App auf '.$ctx['url'].' umstellen');
			$this->adapter->switchUrl($this->target, $this->state['url'], $ctx);
			$this->state['url'] = $ctx['url'];
			$this->saveState();
		}
		$this->api->logout();
	}
}
