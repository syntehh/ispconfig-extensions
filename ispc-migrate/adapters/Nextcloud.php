<?php
/*
 * ispc-migrate - Nextcloud
 *
 * Layout on the target: Nextcloud in <docroot>/web/, data directory in
 * <docroot>/private/ncdata (outside the document root, inside open_basedir).
 */

final class NextcloudAdapter extends Adapter {

	public function name() { return 'nextcloud'; }

	public function detect(Source $src) {
		$p = $src->path;
		if(!$src->exists($p.'/occ') || !$src->exists($p.'/version.php') || !$src->exists($p.'/config/config.php')) {
			throw new MigrateError($p.' ist keine Nextcloud-Installation (occ, version.php oder config/config.php fehlt).');
		}

		// read config.php, the additional config/*.config.php files (merged over it in
		// alphabetical order, like Nextcloud does) and version.php with PHP itself
		$dir = var_export($p.'/config', true);
		$code = '$all = array(); $extra = array(); $CONFIG = array(); include '.$dir.'."/config.php"; $all = $CONFIG; '
			.'$files = glob('.$dir.'."/*.config.php") ?: array(); sort($files); '
			.'$per = array("config.php" => $CONFIG); '
			.'foreach($files as $f) { $CONFIG = array(); include $f; $all = array_merge($all, $CONFIG); $extra[] = basename($f); $per[basename($f)] = $CONFIG; } '
			.'include '.var_export($p.'/version.php', true).'; '
			.'echo json_encode(array("config" => $all, "files" => $per, "extra" => $extra, "version" => isset($OC_VersionString) ? $OC_VersionString : ""));';
		$data = $src->phpJson($code);
		if($data === null) throw new MigrateError('config/config.php konnte nicht gelesen werden (Rechte? ggf. --source-sudo).');
		$c = $data['config'];

		$dbtype = isset($c['dbtype']) ? $c['dbtype'] : 'sqlite3';
		$db = null;
		if($dbtype === 'mysql') {
			$host = isset($c['dbhost']) ? $c['dbhost'] : 'localhost';
			$port = isset($c['dbport']) && $c['dbport'] !== '' ? (int)$c['dbport'] : 3306;
			if(preg_match('/^(.+):(\d+)$/', $host, $m)) { $host = $m[1]; $port = (int)$m[2]; }
			elseif(strpos($host, ':/') !== false) { $host = 'localhost'; } // host:/path/to/socket
			$db = array('host' => $host, 'port' => $port, 'name' => $c['dbname'], 'user' => $c['dbuser'], 'pass' => $c['dbpassword']);
		} elseif($dbtype !== 'sqlite3') {
			throw new MigrateError('Datenbanktyp '.$dbtype.' wird nicht unterstützt (nur MySQL/MariaDB und SQLite).');
		}

		$datadir = isset($c['datadirectory']) ? rtrim($c['datadirectory'], '/') : $p.'/data';
		$uses_redis = (isset($c['memcache.locking']) && stripos($c['memcache.locking'], 'redis') !== false)
			|| (isset($c['memcache.distributed']) && stripos($c['memcache.distributed'], 'redis') !== false);

		return array(
			'version'     => $data['version'] !== '' ? $data['version'] : 'unbekannt',
			'extra_configs' => $data['extra'],
			// content of config.php and config/*.config.php per file: the copy's files are
			// written from these (never copied raw, see managedFiles())
			'config_files' => $data['files'],
			'sqlite_name' => (isset($c['dbname']) && $c['dbname'] !== '' ? $c['dbname'] : 'owncloud').'.db',
			'webroot'     => isset($c['overwritewebroot']) ? $c['overwritewebroot'] : (isset($c['htaccess.RewriteBase']) && $c['htaccess.RewriteBase'] !== '/' ? $c['htaccess.RewriteBase'] : ''),
			'db'          => $db,
			'dbtype'      => $dbtype,
			'tableprefix' => isset($c['dbtableprefix']) ? $c['dbtableprefix'] : 'oc_',
			'datadir'     => $datadir,
			'data_inside' => strpos($datadir.'/', $p.'/') === 0,
			'old_host'    => isset($c['overwrite.cli.url']) ? (string)parse_url($c['overwrite.cli.url'], PHP_URL_HOST) : '',
			'uses_redis'  => $uses_redis,
			'data_size'   => $src->size($datadir),
		);
	}

	public function wantsRedis(array $info) { return $info['uses_redis']; }

	public function webpresetKey(array $info) { return 'nextcloud'; }

	/** Nextcloud lives directly in web/: web/error/ would fail its integrity check */
	public function errorDocs(array $info) { return false; }

	public function warnings(array $info) {
		$w = array();
		if($info['webroot'] !== '') $w[] = 'Die Quelle läuft in einem Unterpfad ('.$info['webroot'].'), das Ziel im Domain-Root – overwritewebroot/htaccess.RewriteBase werden entfernt.';
		if($info['extra_configs']) $w[] = 'Zusätzliche Konfigurationsdateien: '.implode(', ', $info['extra_configs']).' (werden mit angepasst).';
		return $w;
	}

	public function phpIni(array $info) {
		return implode("\n", array(
			'memory_limit = 512M',
			'upload_max_filesize = 16G',
			'post_max_size = 16G',
			'max_execution_time = 3600',
			'max_input_time = 3600',
			'output_buffering = 0',
			'apc.enable_cli = 1',
		));
	}

	/*
	 * Based on the nginx example of the Nextcloud admin manual, adapted to the
	 * ISPConfig template: the template's PHP locations are removed (##delete##)
	 * because Nextcloud needs PATH_INFO (/index.php/apps/..., /remote.php/dav/...),
	 * {FASTCGIPASS} is replaced by ISPConfig with the site's PHP-FPM socket.
	 * /.well-known/acme-challenge/ of the template stays (longer ^~ prefix wins),
	 * "index" is set inside "location /" (the template has a server-wide one), its last
	 * entry sends directory URLs like /apps/files/ to the front controller.
	 *
	 * No "include": since ISPConfig 3.3.3 the directives of a website must not contain
	 * include, error_log, access_log (other than "off") or *_temp_path
	 * (security/nginx_directives.blacklist), sites_web_domain_add refuses them with
	 * nginx_directive_blocked_error. So the FastCGI parameters are written out
	 * (Adapter::fastcgiParams()) and .mjs gets its type in an own location instead of
	 * "include mime.types; types { ... }" on server level.
	 */
	public function nginxDirectives(array $info) {
		return implode("\n", array(
			'client_max_body_size 16G;',
			'client_body_timeout 300s;',
			'fastcgi_buffers 64 4K;',
			'add_header Referrer-Policy "no-referrer" always;',
			'add_header X-Content-Type-Options "nosniff" always;',
			'add_header X-Frame-Options "SAMEORIGIN" always;',
			'add_header X-Permitted-Cross-Domain-Policies "none" always;',
			'add_header X-Robots-Tag "noindex, nofollow" always;',
			'add_header X-XSS-Protection "1; mode=block" always;',
			// browsers ignore HSTS over plain http, so it is harmless before Let's Encrypt
			'add_header Strict-Transport-Security "max-age=15552000; includeSubDomains" always;',
			'',
			'location = /robots.txt {',
			'    allow all;',
			'    log_not_found off;',
			'    access_log off;',
			'}',
			'',
			'location = /.well-known/carddav {',
			'    return 301 /remote.php/dav/;',
			'}',
			'location = /.well-known/caldav {',
			'    return 301 /remote.php/dav/;',
			'}',
			'location ^~ /.well-known {',
			'    return 301 /index.php$request_uri;',
			'}',
			'',
			'location ~ ^/(?:build|tests|config|lib|3rdparty|templates|data)(?:$|/) { return 404; }',
			'location ~ ^/(?:\.|autotest|occ|issue|indie|db_|console) { return 404; }',
			'',
			// ISPConfig's "deny everything with /." would block /index.php/.well-known/webfinger
			// (403 before the PHP location is reached); the rule above covers dot files in the root
			'location ~ /\. { ##delete##',
			'}',
			'location ~ \.php$ { ##delete##',
			'}',
			'location @php { ##delete##',
			'}',
			'',
			'location ~ \.php(?:$|/) {',
			'    rewrite ^/(?!index|remote|public|cron|core\/ajax\/update|status|ocs\/v[12]|updater\/.+|ocs-provider\/.+|.+\/richdocumentscode(_arm64)?\/proxy) /index.php$request_uri;',
			'    fastcgi_split_path_info ^(.+?\.php)(/.*)$;',
			'    set $path_info $fastcgi_path_info;',
			'    try_files $fastcgi_script_name =404;',
			self::fastcgiParams('    '),
			'    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;',
			'    fastcgi_param PATH_INFO $path_info;',
			'    fastcgi_param modHeadersAvailable true;',
			'    fastcgi_param front_controller_active true;',
			'    {FASTCGIPASS}',
			'    fastcgi_intercept_errors on;',
			'    fastcgi_request_buffering off;',
			'    fastcgi_max_temp_file_size 0;',
			'    fastcgi_read_timeout 3600s;',
			'}',
			'',
			// nginx's mime.types has no .mjs (Nextcloud's JavaScript modules): a types block
			// replaces the inherited list, so it is set only where every file is a .mjs
			'location ~ \.mjs$ {',
			'    types { text/javascript mjs; }',
			'    try_files $uri /index.php$request_uri;',
			'    expires 6M;',
			'    access_log off;',
			'}',
			'',
			'location ~ \.(?:css|js|svg|gif|ico|jpg|png|webp|wasm|tflite|map|ogg|flac)$ {',
			'    try_files $uri /index.php$request_uri;',
			'    expires 6M;',
			'    access_log off;',
			'}',
			'',
			'location ~ \.(otf|woff2?)$ {',
			'    try_files $uri /index.php$request_uri;',
			'    expires 7d;',
			'    access_log off;',
			'}',
			'',
			'location /remote {',
			'    return 301 /remote.php$request_uri;',
			'}',
			'',
			'location / {',
			'    index index.php index.html /index.php$request_uri;',
			'    try_files $uri $uri/ /index.php$request_uri;',
			'}',
		));
	}

	public function excludes(array $info) {
		$ex = array('/config/config.php.bak*');
		if($info['data_inside']) {
			// the data directory is transferred separately into private/
			$rel = substr($info['datadir'], strlen($this->sourcePath) + 1);
			$ex[] = '/'.$rel.'/';
		}
		return $ex;
	}

	public function managedFiles(array $info) {
		return array('/config/config.php', '/config/*.config.php');
	}

	/** set by the migration before excludes() is called */
	public $sourcePath = '';

	public function extraSyncs(array $info, Target $t) {
		return array(array(
			'src'      => $info['datadir'],
			'dst'      => $t->privateDir().'/ncdata',
			'excludes' => empty($this->opt['skip-previews']) ? array() : array('/appdata_*/preview/'),
		));
	}

	public function sourceMaintenanceOn(Source $src, array &$info) {
		$src->mustExec($this->srcAsOwner($src, 'php occ maintenance:mode --on'), 'Wartungsmodus auf der Quelle');
	}

	public function sourceMaintenanceOff(Source $src, array $info) {
		$src->exec($this->srcAsOwner($src, 'php occ maintenance:mode --off'));
	}

	/**
	 * Write config.php and config/*.config.php of the copy: the source's content of each
	 * file plus $changes (all in config.php, in an extra file only the keys it defines,
	 * like before) minus $unset. Extra files the source no longer has are removed, so a
	 * stale file can't override values. Everything travels over stdin as JSON and is
	 * written by the website user; no PHP file of the source is executed on this server.
	 */
	private function writeConfig(Target $t, array $info, array $changes, array $unset) {
		$dir = $t->webDir().'/config';
		$code = '$in = json_decode(stream_get_contents(STDIN), true); $dir = '.var_export($dir, true).'; '
			.'if(!is_dir($dir) && !mkdir($dir, 0750)) exit(1); '
			.'foreach(glob($dir."/*.config.php") ?: array() as $f) { if(!isset($in["files"][basename($f)])) unlink($f); } '
			.'foreach($in["files"] as $name => $CONFIG) { '
			.'  if(!preg_match("/^(config|[A-Za-z0-9_.-]+\\.config)\\.php$/", $name)) exit(1); '
			.'  foreach($in["changes"] as $k => $v) { if($name === "config.php" || array_key_exists($k, $CONFIG)) $CONFIG[$k] = $v; } '
			.'  foreach($in["unset"] as $k) unset($CONFIG[$k]); '
			.'  $f = $dir."/".$name; $tmp = $f.".ispc-tmp"; '
			.'  if(file_put_contents($tmp, "<?php\n\$CONFIG = ".var_export($CONFIG, true).";\n") === false || !chmod($tmp, 0640) || !rename($tmp, $f)) exit(1); '
			.'}';
		$files = isset($info['config_files']) && is_array($info['config_files']) ? $info['config_files'] : array();
		if(!isset($files['config.php'])) throw new MigrateError('Inhalt der config.php der Quelle fehlt (Analyse).');
		$t->mustRunAsUser(Shell::q($t->php).' -r '.Shell::q($code), 'Nextcloud-Konfiguration schreiben', null,
			json_encode(array('files' => $files, 'changes' => $changes, 'unset' => array_values($unset))));
	}

	/** everything the copy needs that differs from the source; maintenance stays on */
	private function targetConfig(Target $t, array $info, array $ctx) {
		$c = array('datadirectory' => $t->privateDir().'/ncdata', 'maintenance' => true);
		if($info['dbtype'] === 'mysql') {
			$c['dbhost'] = 'localhost';
			$c['dbport'] = '';
			$c['dbname'] = $ctx['db_name'];
			$c['dbuser'] = $ctx['db_user'];
			$c['dbpassword'] = $ctx['db_pass'];
		}
		$c['trusted_domains'] = $ctx['www'] ? array($ctx['host'], 'www.'.$ctx['host']) : array($ctx['host']);
		$c['overwrite.cli.url'] = $ctx['url'];
		$unset = array('overwritewebroot', 'htaccess.RewriteBase', 'overwritehost', 'overwriteprotocol');

		if($this->hasApcu($t)) {
			$c['memcache.local'] = '\\OC\\Memcache\\APCu';
		} else {
			$unset[] = 'memcache.local';
		}
		if($ctx['redis']) {
			$c['memcache.locking'] = '\\OC\\Memcache\\Redis';
			$c['memcache.distributed'] = '\\OC\\Memcache\\Redis';
			$c['redis'] = array('host' => $ctx['redis']['socket_path'], 'port' => 0, 'password' => $ctx['redis']['password'], 'dbindex' => 0, 'timeout' => 1.5);
		} else {
			$unset = array_merge($unset, array('memcache.locking', 'memcache.distributed', 'redis', 'redis.cluster'));
		}
		return array($c, $unset);
	}

	private $apcu = null;
	private function hasApcu(Target $t) {
		if($this->apcu === null) {
			list($code, $mods) = Shell::run(Shell::q($t->php).' -m');
			$this->apcu = in_array('apcu', array_map('strtolower', array_map('trim', $mods)), true);
		}
		return $this->apcu;
	}

	public function configureDatabase(Target $t, array $info, array $ctx) {
		list($c, $unset) = $this->targetConfig($t, $info, $ctx);
		$this->writeConfig($t, $info, $c, $unset);
		Log::ok('Konfiguration der Kopie geschrieben: neue Datenbank, Datenverzeichnis'.($ctx['redis'] ? ', Redis' : '').', Wartungsmodus an');
	}

	public function configure(Target $t, array $info, array $ctx) {
		$app = $t->webDir();
		$newdata = $t->privateDir().'/ncdata';
		$ini = '-d apc.enable_cli=1 -d memory_limit=1G';

		list($changes, $unset) = $this->targetConfig($t, $info, $ctx);
		if(!$this->hasApcu($t)) Log::warn('PHP-Erweiterung apcu fehlt für '.$t->php.' – memcache.local entfernt (apt install php-apcu empfohlen).');
		$this->writeConfig($t, $info, $changes, $unset);
		Log::ok('Konfiguration angepasst (Datenbank, Datenverzeichnis, Domain'.($ctx['redis'] ? ', Redis' : '').')');

		//* storage id of the data directory contains its absolute path;
		//  Nextcloud stores md5(id) when the id is longer than 64 characters
		$sid = function($id) { return strlen($id) > 64 ? md5($id) : $id; };
		$old_id = $sid('local::'.$info['datadir'].'/');
		$new_id = $sid('local::'.$newdata.'/');
		$table = $info['tableprefix'].'storages';
		if($old_id !== $new_id) {
			if($info['dbtype'] === 'mysql') {
				$out = $t->sql("UPDATE `".str_replace('`', '', $table)."` SET id = '".addslashes($new_id)."' WHERE id = '".addslashes($old_id)."'; SELECT ROW_COUNT();");
				$rows = intval(end($out));
			} else {
				$sqlite = $newdata.'/'.$info['sqlite_name'];
				$php = '$in = json_decode(stream_get_contents(STDIN), true); if(!is_file($in["db"])) exit(2); $p = new PDO("sqlite:".$in["db"]); '
					.'$s = $p->prepare("UPDATE ".$in["table"]." SET id = ? WHERE id = ?"); $s->execute(array($in["new"], $in["old"])); echo $s->rowCount();';
				$out = $t->mustRunAsUser(Shell::q($t->php).' -r '.Shell::q($php), 'Speicher-ID (SQLite '.$sqlite.')', null,
					json_encode(array('db' => $sqlite, 'table' => preg_replace('/[^A-Za-z0-9_]/', '', $table), 'new' => $new_id, 'old' => $old_id)));
				$rows = intval(end($out));
			}
			if($rows !== 1) {
				throw new MigrateError('Speicher-ID des Datenverzeichnisses nicht gefunden ('.$old_id.' in '.$table.', '.$rows.' Zeilen). '
					.'Ohne diese Anpassung legt Nextcloud einen neuen Speicher an und alle Dateien wären verwaist. Wartungsmodus bleibt an.');
			}
			Log::ok('Speicher-ID des Datenverzeichnisses umgestellt');
		}

		$occ = function($args, $what, $must = false) use ($t, $app, $ini) {
			list($code, $out) = Shell::run($t->php('occ '.$args, $app, $ini));
			if($code !== 0) {
				if($must) throw new MigrateError($what.' fehlgeschlagen: '.implode("\n", array_slice($out, -5)));
				Log::warn($what.' fehlgeschlagen: '.implode(' ', array_slice($out, -3)));
			} else {
				Log::ok($what);
			}
		};
		$occ('maintenance:mode --off', 'Wartungsmodus aus', true);
		$occ('status --output=json', 'occ status');
		$occ('background:cron', 'Hintergrundjobs auf Cron umgestellt');
		$occ('maintenance:update:htaccess', '.htaccess aktualisiert');
		$occ('db:add-missing-indices', 'Fehlende DB-Indizes ergänzt');
		if(!empty($this->opt['skip-previews'])) $occ('files:scan-app-data', 'App-Daten neu eingelesen (Vorschaubilder)');
	}

	public function switchUrl(Target $t, $old_url, array $ctx) {
		list($code, $out) = Shell::run($t->php('occ config:system:set overwrite.cli.url --value='.Shell::q($ctx['url']), $t->webDir(), '-d apc.enable_cli=1'));
		if($code === 0) Log::ok('overwrite.cli.url = '.$ctx['url']);
		else Log::warn('overwrite.cli.url nicht gesetzt: '.implode(' ', $out));
	}

	public function crons(Target $t, array $info) {
		return array(
			array('*/5', '*', '*', '*', '*', $t->php.' -d apc.enable_cli=1 -f '.$t->webDir().'/cron.php'),
		);
	}

	public function notes(Target $t, array $info, array $ctx) {
		return array(
			'Admin-Oberfläche > Verwaltung > Übersicht auf Warnungen prüfen (z. B. Telefonregion, Wartungsfenster).',
			'OPcache gilt pro PHP-FPM-Dienst, nicht pro Website: Nextcloud braucht opcache.interned_strings_buffer >= 16, z. B. in /etc/php/<version>/fpm/conf.d/90-opcache-tuning.ini (danach PHP-FPM neu starten).',
		);
	}
}
