<?php
/**
 * appinstaller - base class of the PHP applications ("programs").
 */

require_once __DIR__.'/appinstaller_core.inc.php';

abstract class appinstaller_program extends appinstaller_core {

	protected $target_prepared = false;

	/**
	 * Which version to install and where to get it.
	 * Returns array('version' => '1.2.3', 'url' => 'https://…', 'hash' => array('sha256' => '…') | null,
	 *               'file' => 'cache-file-name', 'strip' => true | 'dirname' | null)
	 */
	abstract public function resolve();

	/** Runs the application's own installer once the files are in place. Returns the installed version. */
	abstract public function setup($release);

	public function admin_url() {
		return $this->url().$this->def['admin_path'];
	}

	public function min_disk_mb() {
		return !empty($this->def['needs_composer']) ? 2000 : 500;
	}

	/** download before anything in the website is touched (composer based apps override this) */
	public function fetch($release) {
		return $this->download($release['url'], $release['file'], $release['hash']);
	}

	/** put the files into the prepared target folder */
	public function install_files($release, $file) {
		$this->step(45, 'Entpacke die Dateien', 'Extracting files');
		$src = $this->extract($file, $release['strip']);
		$this->move_into_target($src);
	}

	/**
	 * Server wide PHP-FPM settings an app needs (catalog 'fpm_server_ini', e.g. OPcache memory, which a pool
	 * cannot change): written to <fpm ini dir>/conf.d/99-ispconfig-appinstaller.ini, values are only raised.
	 * Never fails the installation; a problem is only logged.
	 */
	public function tune_fpm_server() {
		global $app;
		if(empty($this->def['fpm_server_ini'])) return;
		try {
			$ini_dir = '';
			$init = '';
			if(intval($this->web['server_php_id']) > 0) {
				$p = $app->db->queryOneRecord('SELECT php_fpm_ini_dir, php_fpm_init_script FROM server_php WHERE server_php_id = ?', $this->web['server_php_id']);
				if($p) { $ini_dir = (string)$p['php_fpm_ini_dir']; $init = (string)$p['php_fpm_init_script']; }
			} else {
				$app->uses('getconf');
				$wc = $app->getconf->get_server_config($this->web['server_id'], 'web');
				$ini_dir = isset($wc['php_fpm_ini_path']) ? (string)$wc['php_fpm_ini_path'] : '';
				$init = isset($wc['php_fpm_init_script']) ? (string)$wc['php_fpm_init_script'] : '';
			}
			if(substr($ini_dir, -4) == '.ini') $ini_dir = dirname($ini_dir);
			$ini_dir = rtrim($ini_dir, '/');
			$confd = $ini_dir.'/conf.d';
			$bin = '';
			if(preg_match('/^php(\d+\.\d+)-fpm$/', basename($init), $m) && is_executable('/usr/sbin/php-fpm'.$m[1])) $bin = '/usr/sbin/php-fpm'.$m[1];
			if($ini_dir === '' || strpos($ini_dir, '..') !== false || !is_dir($confd) || $bin === '') {
				$this->log($this->tr('PHP-FPM-Einstellungen nicht automatisch gesetzt (Konfiguration nicht gefunden), bitte in der php.ini setzen: ',
					'PHP-FPM settings not set automatically (configuration not found), please set them in php.ini: ').$this->fpm_wanted_text());
				return;
			}
			list($code, $out) = $this->run(array($bin, '-i'), array('quiet' => true, 'log' => false, 'timeout' => 60));
			$current = array();
			foreach(explode("\n", (string)$out) as $line) {
				if(preg_match('/^([a-z0-9_.]+) => (.*?) => /', $line, $m)) $current[$m[1]] = trim($m[2]);
			}
			$file = $confd.'/99-ispconfig-appinstaller.ini';
			$old = is_file($file) ? (string)file_get_contents($file) : '';
			$values = array();
			foreach(explode("\n", $old) as $line) {
				if(preg_match('/^\s*([a-z0-9_.]+)\s*=\s*(.*?)\s*$/', $line, $m)) $values[$m[1]] = $m[2];
			}
			$changed = array();
			foreach($this->def['fpm_server_ini'] as $k => $spec) {
				$cur = isset($current[$k]) ? $current[$k] : null;
				if($cur !== null && is_numeric($cur) && intval($cur) >= intval($spec['min'])) continue;
				$values[$k] = (string)$spec['set'];
				$changed[] = $k.' '.($cur === null ? '?' : $cur).' -> '.$spec['set'];
			}
			if(empty($changed)) return;
			$txt = "; written by the ISPConfig app installer: settings apps need for this PHP version (applies to all websites)\n";
			foreach($values as $k => $v) $txt .= $k.' = '.$v."\n";
			file_put_contents($file, $txt);
			chmod($file, 0644);
			list($code, $out) = $this->run(array($bin, '-t'), array('quiet' => true, 'log' => false, 'timeout' => 60));
			if($code !== 0) {
				if($old === '') unlink($file); else file_put_contents($file, $old);
				$this->log('!! php-fpm -t: '.trim($out));
				return;
			}
			if(is_executable('/bin/systemctl') || is_executable('/usr/bin/systemctl')) $this->run(array('systemctl', 'reload', $init), array('quiet' => true, 'timeout' => 120));
			else $this->run(array('service', $init, 'reload'), array('quiet' => true, 'timeout' => 120));
			$this->log('PHP-FPM ('.basename($init).'): '.implode(', ', $changed).' ('.$file.')');
		} catch(Throwable $e) {
			$this->log('!! PHP-FPM: '.$e->getMessage());
		}
	}

	private function fpm_wanted_text() {
		$t = array();
		foreach($this->def['fpm_server_ini'] as $k => $spec) $t[] = $k.' = '.$spec['set'];
		return implode(', ', $t);
	}

	/** adapt the app to a new address (HTTP <-> HTTPS, domain); default: nothing stored, nothing to do */
	public function change_url($old, $new) {
		$this->log($this->tr('Die App speichert ihre Adresse nicht, keine Änderung nötig.', 'The app does not store its address, nothing to change.'));
	}

	/** host part of a URL */
	public static function url_host($url) {
		$h = parse_url((string)$url, PHP_URL_HOST);
		return $h ? strtolower($h) : '';
	}

	/**
	 * Regex replacements in a file of the app, done by the website user (read-only files are made writable
	 * for the moment and get their mode back). Returns the number of replacements.
	 */
	public function edit_file_as_web($path, array $pairs) {
		if(strpos($path, $this->target_dir().'/') !== 0 || strpos($path, '..') !== false) throw new appinstaller_exception('invalid path '.$path);
		$code = <<<'PHP'
<?php
$cfg = json_decode(stream_get_contents(STDIN), true);
$f = $cfg['file'];
if(!is_file($f) || is_link($f)) { echo json_encode(array('__ai' => 1, 'ok' => false, 'error' => 'file not found: '.basename($f))), "
"; exit(1); }
$c = file_get_contents($f);
$n = 0;
foreach($cfg['pairs'] as $p) { $c = preg_replace($p[0], $p[1], $c, -1, $cnt); if($c === null) { echo json_encode(array('__ai' => 1, 'ok' => false, 'error' => 'regex')), "
"; exit(1); } $n += $cnt; }
if($n > 0) {
	$mode = fileperms($f) & 0777;
	if(!($mode & 0200)) chmod($f, $mode | 0200);
	$ok = file_put_contents($f, $c) !== false;
	chmod($f, $mode);
	if(!$ok) { echo json_encode(array('__ai' => 1, 'ok' => false, 'error' => 'cannot write '.basename($f))), "
"; exit(1); }
}
echo json_encode(array('__ai' => 1, 'ok' => true, 'n' => $n)), "
";
PHP;
		$r = $this->php_inline($code, array('file' => $path, 'pairs' => $pairs), 120);
		$this->log(substr($path, strlen($this->target_dir()) + 1).': '.intval($r['n']).$this->tr(' Änderung(en)', ' change(s)'));
		return intval($r['n']);
	}

	public function install() {
		$this->load_website();
		$this->state = array_merge($this->state, array(
			'app_key' => $this->def['key'], 'kind' => 'program', 'domain_id' => intval($this->inst['parent_domain_id']),
			'docroot' => $this->docroot(), 'install_path' => $this->inst['install_path'], 'web_user' => $this->web_user()));
		try {
			$this->step(3, 'Prüfe Voraussetzungen', 'Checking requirements');
			$this->check_php();
			$free = $this->free_disk_mb($this->docroot());
			if($free < $this->min_disk_mb()) throw new appinstaller_exception($this->tr('Zu wenig freier Speicherplatz (', 'Not enough free disk space (').$free.' MB)');

			$this->step(8, 'Ermittle die aktuelle Version', 'Looking up the latest version');
			$release = $this->resolve();
			$this->log($this->def['name'].' '.$release['version']);

			$this->step(12, 'Lade '.$this->def['name'].' '.$release['version'], 'Downloading '.$this->def['name'].' '.$release['version']);
			$file = $this->fetch($release);

			if($this->def['db']) {
				$this->step(30, 'Warte auf die Datenbank', 'Waiting for the database');
				$this->wait_for_database();
				$this->reset_database();
			}

			$this->step(38, 'Bereite den Zielordner vor', 'Preparing the target folder');
			$this->prepare_target();
			$this->target_prepared = true;

			$this->install_files($release, $file);

			$this->step(60, 'Richte '.$this->def['name'].' ein', 'Setting up '.$this->def['name']);
			$version = $this->setup($release);
			if(!$version) $version = $release['version'];

			$this->tune_fpm_server();

			$this->step(96, 'Abschluss', 'Finishing');
			$this->cleanup_tmp();
			$this->state['version'] = $version;
			$this->state['installed'] = time();
			$this->save_state();
			$this->log($this->tr('Fertig: ', 'Done: ').$this->url());
			$this->status('installed', 100, $this->tr('Installiert', 'Installed'), array(
				'installed_version' => (string)$version, 'url' => $this->url(), 'admin_url' => $this->admin_url(), 'message' => '', 'finished' => time()));
			$this->send_mail();
			$this->status('installed');
		} catch(Throwable $e) {
			$this->fail($e);
		}
	}

	public function fail($e) {
		$msg = $e->getMessage();
		$this->log('!! '.$msg);
		if(!($e instanceof appinstaller_exception)) $this->log($e->getFile().':'.$e->getLine());
		try { $this->cleanup_tmp(); } catch(Throwable $x) {}
		if($this->target_prepared) {
			try { $this->clear_target(); } catch(Throwable $x) { $this->log('cleanup: '.$x->getMessage()); }
			try { $this->reset_database(); } catch(Throwable $x) {}
		}
		$this->save_state();
		$this->status('failed', 0, $this->tr('Fehlgeschlagen', 'Failed'), array('message' => mb_substr($this->mask($msg), 0, 1000), 'finished' => time()));
	}

	/** removal: the panel already reverted web config, cron and (optionally) the database */
	public function remove() {
		try {
			$this->load_website();
		} catch(Throwable $e) {
			$this->log($e->getMessage());
			return;
		}
		if($this->inst['remove_files'] == 'y') {
			$this->log($this->tr('Lösche die Dateien in ', 'Deleting the files in ').substr($this->target_dir(), strlen($this->docroot()) + 1));
			$this->clear_target();
			if($this->inst['install_path'] !== '' && is_dir($this->target_dir())) {
				@rmdir($this->target_dir());
			}
		}
		if($this->inst['remove_data'] == 'y') {
			$this->remove_extra_files();
		}
	}

	/** files outside the target folder (data directories …), only on explicit removal */
	public function remove_extra_files() {}

	/* ------------------------------------------------------------------ helpers for recipes */

	/**
	 * Run a PHP script as website user with arguments and environment passed through stdin,
	 * so passwords never show up in the process list.
	 */
	public function php_secret(array $argv, $script, $cwd, $env = array(), $timeout = 1800, $server = array()) {
		$wrapper = $this->tmp_dir().'/appinstaller-'.$this->id().'-run.php';
		$code = '<?php
$__ai = json_decode(stream_get_contents(STDIN), true);
foreach($__ai["env"] as $__k => $__v) { putenv($__k."=".$__v); $_ENV[$__k] = $__v; $_SERVER[$__k] = $__v; }
foreach($__ai["server"] as $__k => $__v) { $_SERVER[$__k] = $__v; }
$argv = $__ai["argv"]; $argc = count($argv);
$_SERVER["argv"] = $argv; $_SERVER["argc"] = $argc; $GLOBALS["argv"] = $argv; $GLOBALS["argc"] = $argc;
$_SERVER["SCRIPT_NAME"] = $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $__ai["script"];
chdir($__ai["cwd"]);
$__script = $__ai["script"];
unset($__ai, $__k, $__v);
require $__script;
';
		$this->write_file_as_web($wrapper, $code, 0600);
		$input = json_encode(array('env' => (object)$env, 'server' => (object)$server, 'argv' => array_values($argv), 'script' => $script, 'cwd' => $cwd));
		try {
			list($rc, $out) = $this->run_as_web(array($this->php_cli(), '-d', 'memory_limit=1024M', '-d', 'max_execution_time=0', $wrapper), $cwd, array('input' => $input, 'timeout' => $timeout));
		} finally {
			@unlink($wrapper);
		}
		return array($rc, $out);
	}

	public function php_secret_ok(array $argv, $script, $cwd, $env = array(), $timeout = 1800, $error = '', $server = array()) {
		list($rc, $out) = $this->php_secret($argv, $script, $cwd, $env, $timeout, $server);
		if($rc != 0) {
			$lines = array_values(array_filter(explode("\n", $this->mask(preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $out))), 'trim'));
			throw new appinstaller_exception(($error !== '' ? $error.': ' : '').mb_substr(trim(implode(' | ', array_slice($lines, -4))), 0, 700));
		}
		return $out;
	}

	/** run an inline PHP program as website user, JSON config on stdin, JSON result on the last output line */
	public function php_inline($code, $config, $timeout = 900) {
		$file = $this->tmp_dir().'/appinstaller-'.$this->id().'-inline.php';
		$this->write_file_as_web($file, $code, 0600);
		try {
			list($rc, $out) = $this->run_as_web(array($this->php_cli(), '-d', 'memory_limit=1024M', '-d', 'max_execution_time=0', $file), $this->target_dir(), array('input' => json_encode($config), 'timeout' => $timeout));
		} finally {
			@unlink($file);
		}
		$result = null;
		foreach(array_reverse(explode("\n", trim($out))) as $line) {
			$j = json_decode(trim($line), true);
			if(is_array($j) && isset($j['__ai'])) { $result = $j; break; }
		}
		if($rc != 0 || !$result || empty($result['ok'])) {
			$lines = array_values(array_filter(explode("\n", $this->mask($out)), 'trim'));
			$err = $result && !empty($result['error']) ? $result['error'] : trim(implode(' | ', array_slice($lines, -4)));
			throw new appinstaller_exception(mb_substr($this->mask($err), 0, 700));
		}
		return $result;
	}

	public static function random_key($len = 64) {
		$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!#%&()*+,-.:;<=>?@[]^_{|}~';
		$s = '';
		for($i = 0; $i < $len; $i++) $s .= $chars[random_int(0, strlen($chars) - 1)];
		return $s;
	}

	/** PHP string literal (single quoted) */
	public static function php_str($s) {
		return "'".str_replace(array('\\', "'"), array('\\\\', "\\'"), (string)$s)."'";
	}

	public function has_fpm_extension($ext) {
		$php = isset($this->state['php']) ? $this->state['php'] : $this->php_cli();
		if(preg_match('#^/usr/bin/php(\d+\.\d+)$#', $php, $m)) {
			return count(glob('/etc/php/'.$m[1].'/fpm/conf.d/*'.$ext.'*.ini')) > 0;
		}
		return false;
	}
}
