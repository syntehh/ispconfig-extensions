<?php
/**
 * ISPConfig extension "appinstaller" - server side core.
 *
 * Runs as root inside the worker process (worker.php), never inside server.php/cron.php:
 * installations take minutes and must not block the ISPConfig queue.
 *
 * Rules:
 *  - no shell: every command runs through proc_open() with an argument array
 *  - everything inside a website runs as the website user (runuser), with a clean environment
 *  - the server never writes to sys_datalog (it would not reach the master from a slave);
 *    core tables are changed by the panel, the server only reports status through dbmaster
 */

require_once __DIR__.'/appinstaller_catalog.inc.php';

class appinstaller_exception extends Exception {}

class appinstaller_core {

	const STATE_DIR = '/var/lib/ispconfig-appinstaller';
	const CACHE_DIR = '/var/cache/ispconfig-appinstaller';
	const LOG_MAX = 60000;

	/** @var array instance record */
	public $inst;
	/** @var array catalog entry */
	public $def;
	/** @var array web_domain record */
	public $web;
	public $params = array();
	public $cred = array();
	public $state = array();
	protected $log_buffer = '';
	protected $last_flush = 0;
	protected $progress = 0;

	public function __construct($inst, $web = null) {
		$this->inst = $inst;
		$this->def = appinstaller_catalog::get($inst['app_key']);
		if(!$this->def) throw new appinstaller_exception('Unknown app '.$inst['app_key']);
		$this->web = $web;
		$p = json_decode((string)$inst['params'], true);
		$this->params = is_array($p) ? $p : array();
		$c = json_decode((string)$inst['credentials'], true);
		$this->cred = is_array($c) ? $c : array();
		$this->state = self::load_state($inst['id']);
		// state left over from an app with the same id before a reinstallation of the extension: not ours
		if(!empty($this->state) && isset($this->state['instance_created']) && intval($this->state['instance_created']) != intval($inst['created'])) {
			$this->state = array();
		}
		$this->state['instance_created'] = intval($inst['created']);
	}

	/* ================================================================ status / log */

	public function id() {
		return intval($this->inst['id']);
	}

	public function lang() {
		return (isset($this->params['lang_ui']) && $this->params['lang_ui'] == 'de') ? 'de' : 'en';
	}

	/** short bilingual helper for step texts */
	public function tr($de, $en) {
		return $this->lang() == 'de' ? $de : $en;
	}

	public function status($state, $progress = null, $step = null, $extra = array()) {
		global $app, $conf;
		if($progress !== null) $this->progress = $progress;
		$fields = array('state' => $state, 'updated' => time());
		if($progress !== null) $fields['progress'] = max(0, min(100, intval($progress)));
		if($step !== null) $fields['step'] = mb_substr($step, 0, 250);
		foreach($extra as $k => $v) $fields[$k] = $v;
		$fields['log'] = mb_substr($this->log_buffer, -self::LOG_MAX);
		$exists = $app->dbmaster->queryOneRecord('SELECT instance_id FROM appinstaller_status WHERE instance_id = ?', $this->id());
		if($exists) {
			$sql = 'UPDATE appinstaller_status SET ';
			$params = array();
			foreach($fields as $k => $v) { $sql .= '`'.$k.'` = ?, '; $params[] = $v; }
			$sql = rtrim($sql, ', ').' WHERE instance_id = ?';
			$params[] = $this->id();
			$app->dbmaster->query($sql, ...$params);
		} else {
			$fields['instance_id'] = $this->id();
			$fields['server_id'] = intval($conf['server_id']);
			$cols = array_keys($fields);
			$app->dbmaster->query('INSERT INTO appinstaller_status (`'.implode('`,`', $cols).'`) VALUES ('.implode(',', array_fill(0, count($cols), '?')).')', ...array_values($fields));
		}
		$this->last_flush = time();
	}

	public function step($progress, $de, $en) {
		$this->log('== '.$this->tr($de, $en));
		$this->status('installing', $progress, $this->tr($de, $en));
	}

	public function log($line) {
		$line = rtrim((string)$line);
		$line = $this->mask($line);
		$this->log_buffer .= '['.date('H:i:s').'] '.$line."\n";
		if(strlen($this->log_buffer) > self::LOG_MAX * 2) $this->log_buffer = substr($this->log_buffer, -self::LOG_MAX);
		@file_put_contents(self::STATE_DIR.'/logs/app'.$this->id().'.log', '['.date('Y-m-d H:i:s').'] '.$line."\n", FILE_APPEND);
		@chmod(self::STATE_DIR.'/logs/app'.$this->id().'.log', 0600);
		if(time() - $this->last_flush >= 3) {
			global $app;
			$app->dbmaster->query('UPDATE appinstaller_status SET log = ?, updated = ? WHERE instance_id = ?', mb_substr($this->log_buffer, -self::LOG_MAX), time(), $this->id());
			$this->last_flush = time();
		}
	}

	public function set_log($text) {
		$this->log_buffer = (string)$text;
	}

	/** remove secrets from log output */
	public function mask($s) {
		$secrets = array();
		foreach(array('admin_password', 'db_password') as $k) if(!empty($this->cred[$k])) $secrets[] = $this->cred[$k];
		if(!empty($this->cred['secrets']) && is_array($this->cred['secrets'])) foreach($this->cred['secrets'] as $v) if(is_string($v) && strlen($v) >= 8) $secrets[] = $v;
		if(!empty($this->state['secrets']) && is_array($this->state['secrets'])) foreach($this->state['secrets'] as $v) if(is_string($v) && strlen($v) >= 8) $secrets[] = $v;
		foreach($secrets as $sec) $s = str_replace($sec, '********', $s);
		return $s;
	}

	/* ================================================================ state file */

	public static function app_dir($id) {
		return self::STATE_DIR.'/apps/'.intval($id);
	}

	public static function load_state($id) {
		$f = self::app_dir($id).'/state.json';
		if(is_file($f)) {
			$s = json_decode(file_get_contents($f), true);
			if(is_array($s)) return $s;
		}
		return array();
	}

	public function save_state() {
		$dir = self::app_dir($this->id());
		if(!is_dir($dir)) mkdir($dir, 0700, true);
		chmod($dir, 0700);
		$f = $dir.'/state.json';
		file_put_contents($f.'.tmp', json_encode($this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
		chmod($f.'.tmp', 0600);
		rename($f.'.tmp', $f);
	}

	/* ================================================================ website */

	public function load_website() {
		global $app;
		$this->web = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $this->inst['parent_domain_id']);
		if(!$this->web) throw new appinstaller_exception($this->tr('Die Website existiert nicht (mehr).', 'The website does not exist (any more).'));
		if(!is_dir($this->web['document_root'])) throw new appinstaller_exception($this->tr('Das Verzeichnis der Website fehlt – wurde die Website schon angelegt?', 'The website directory is missing – has the website been created yet?'));
		return $this->web;
	}

	public function docroot() {
		return rtrim($this->web['document_root'], '/');
	}

	public function web_dir() {
		$folder = trim((string)$this->web['web_folder'], '/');
		if($folder === '' || $this->web['type'] == 'vhost') $folder = 'web';
		if(strpos($folder, '..') !== false) throw new appinstaller_exception('invalid web folder');
		return $this->docroot().'/'.$folder;
	}

	public function target_dir() {
		$path = (string)$this->inst['install_path'];
		if($path !== '' && appinstaller_catalog::normalize_path($path) !== $path) throw new appinstaller_exception('invalid install path');
		return $this->web_dir().$path;
	}

	public function private_dir() {
		return $this->docroot().'/private';
	}

	public function tmp_dir() {
		return $this->docroot().'/tmp';
	}

	public function web_user() {
		$u = $this->web['system_user'];
		if(!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $u)) throw new appinstaller_exception('invalid system user');
		return $u;
	}

	public function web_group() {
		$g = $this->web['system_group'];
		if(!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $g)) throw new appinstaller_exception('invalid system group');
		return $g;
	}

	public function web_uid() {
		$pw = posix_getpwnam($this->web_user());
		if(!$pw) throw new appinstaller_exception('system user '.$this->web_user().' missing');
		return intval($pw['uid']);
	}

	public function web_gid() {
		$gr = posix_getgrnam($this->web_group());
		if(!$gr) throw new appinstaller_exception('system group '.$this->web_group().' missing');
		return intval($gr['gid']);
	}

	public function url() {
		$https = ($this->web['ssl'] == 'y');
		return ($https ? 'https' : 'http').'://'.$this->web['domain'].$this->inst['install_path'].'/';
	}

	public function is_https() {
		return $this->web['ssl'] == 'y';
	}

	/* ================================================================ commands */

	/**
	 * Run a command (argument array, no shell).
	 * Returns array(exit_code, output). Throws on timeout.
	 */
	public function run(array $cmd, $opts = array()) {
		$cwd = isset($opts['cwd']) ? $opts['cwd'] : '/';
		$env = isset($opts['env']) ? $opts['env'] : array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C.UTF-8', 'HOME' => '/root');
		$timeout = isset($opts['timeout']) ? intval($opts['timeout']) : 600;
		$input = isset($opts['input']) ? $opts['input'] : null;
		$quiet = !empty($opts['quiet']);
		$log_output = !isset($opts['log']) || $opts['log'];

		if(!$quiet) $this->log('$ '.$this->format_cmd(isset($opts['display']) ? $opts['display'] : $cmd));
		$stdin_file = isset($opts['stdin_file']) ? $opts['stdin_file'] : null;
		// a file as stdin is opened here (as root) and only the descriptor is handed to the child
		$desc = array(0 => ($stdin_file !== null ? array('file', $stdin_file, 'r') : array('pipe', 'r')), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$proc = proc_open($cmd, $desc, $pipes, $cwd, $env);
		if(!is_resource($proc)) throw new appinstaller_exception('Could not start '.$cmd[0]);
		if($stdin_file === null) {
			if($input !== null) fwrite($pipes[0], $input);
			fclose($pipes[0]);
		}
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$out = '';
		$start = time();
		$partial = '';
		while(true) {
			$read = array($pipes[1], $pipes[2]);
			$w = null; $e = null;
			$n = @stream_select($read, $w, $e, 1);
			if($n) {
				foreach($read as $r) {
					$chunk = fread($r, 65536);
					if($chunk !== false && $chunk !== '') {
						$out .= $chunk;
						if($log_output) {
							$partial .= $chunk;
							while(($pos = strpos($partial, "\n")) !== false) {
								$l = substr($partial, 0, $pos);
								$partial = substr($partial, $pos + 1);
								$l = preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $l);
								if(trim($l) !== '') $this->log('  '.mb_substr($l, 0, 500));
							}
						}
					}
				}
			}
			$st = proc_get_status($proc);
			if(!$st['running']) {
				// drain
				foreach(array(1, 2) as $i) {
					while(($chunk = fread($pipes[$i], 65536)) !== false && $chunk !== '') { $out .= $chunk; if($log_output) $partial .= $chunk; }
				}
				if($log_output && trim($partial) !== '') foreach(explode("\n", $partial) as $l) if(trim($l) !== '') $this->log('  '.mb_substr(preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $l), 0, 500));
				$code = $st['exitcode'];
				break;
			}
			if(time() - $start > $timeout) {
				proc_terminate($proc, 9);
				throw new appinstaller_exception('Timeout after '.$timeout.'s: '.$this->format_cmd($cmd));
			}
		}
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($proc);
		if(!$quiet && $code != 0) $this->log('  (exit '.$code.')');
		return array($code, $out);
	}

	public function run_ok(array $cmd, $opts = array(), $error = '') {
		list($code, $out) = $this->run($cmd, $opts);
		if($code != 0) {
			$last = trim(implode("\n", array_slice(array_filter(explode("\n", $this->mask($out)), 'trim'), -3)));
			throw new appinstaller_exception(($error !== '' ? $error.': ' : '').($last !== '' ? $last : 'exit code '.$code));
		}
		return $out;
	}

	protected function format_cmd($cmd) {
		$parts = array();
		foreach($cmd as $c) $parts[] = preg_match('/^[a-zA-Z0-9_\/.:=@%+,-]+$/', $c) ? $c : escapeshellarg($c);
		return $this->mask(implode(' ', $parts));
	}

	/** environment for commands that run as the website user */
	public function web_env($extra = array()) {
		$env = array(
			'PATH' => '/usr/local/bin:/usr/bin:/bin',
			'HOME' => $this->docroot(),
			'LANG' => 'C.UTF-8',
			'TMPDIR' => $this->tmp_dir(),
			'COMPOSER_HOME' => $this->docroot().'/.composer',
			'COMPOSER_NO_INTERACTION' => '1',
			'COMPOSER_ALLOW_SUPERUSER' => '0',
		);
		// pass a proxy through when the server uses one (corporate networks)
		foreach(array('HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'NO_PROXY', 'no_proxy') as $k) {
			if(getenv($k) !== false && getenv($k) !== '') $env[$k] = getenv($k);
		}
		foreach($extra as $k => $v) $env[$k] = $v;
		return $env;
	}

	/** run a command as the website user (umask 022) */
	public function run_as_web(array $cmd, $cwd, $opts = array()) {
		$env = $this->web_env(isset($opts['env']) ? $opts['env'] : array());
		$envargs = array();
		foreach($env as $k => $v) $envargs[] = $k.'='.$v;
		$full = array_merge(array('/usr/sbin/runuser', '-u', $this->web_user(), '--', '/usr/bin/env', '-i'), $envargs, array('/bin/sh', '-c', 'umask 022; cd "$0" && exec "$@"', $cwd), $cmd);
		$opts['cwd'] = '/';
		$opts['env'] = array('PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C.UTF-8');
		$opts['display'] = array_merge(array('['.$this->web_user().']'), $cmd);
		return $this->run($full, $opts);
	}

	public function run_as_web_ok(array $cmd, $cwd, $opts = array(), $error = '') {
		list($code, $out) = $this->run_as_web($cmd, $cwd, $opts);
		if($code != 0) {
			$lines = array_values(array_filter(explode("\n", $this->mask(preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $out))), 'trim'));
			$last = trim(implode(' | ', array_slice($lines, -3)));
			throw new appinstaller_exception(($error !== '' ? $error.': ' : '').($last !== '' ? mb_substr($last, 0, 600) : 'exit code '.$code));
		}
		return $out;
	}

	/* ================================================================ PHP */

	public function php_cli() {
		global $app;
		$bin = '';
		if(intval($this->web['server_php_id']) > 0) {
			$p = $app->db->queryOneRecord('SELECT * FROM server_php WHERE server_php_id = ?', $this->web['server_php_id']);
			if($p) {
				if(!empty($p['php_cli_binary'])) $bin = $p['php_cli_binary'];
				elseif(preg_match('#/(\d+\.\d+)/#', (string)$p['php_fpm_ini_dir'], $m)) $bin = '/usr/bin/php'.$m[1];
			}
		}
		if($bin === '') {
			$app->uses('getconf');
			$wc = $app->getconf->get_server_config($this->web['server_id'], 'web');
			if(!empty($wc['php_fpm_ini_path']) && preg_match('#/(\d+\.\d+)/#', $wc['php_fpm_ini_path'], $m) && is_executable('/usr/bin/php'.$m[1])) $bin = '/usr/bin/php'.$m[1];
		}
		if($bin === '' || !is_executable($bin)) $bin = is_executable('/usr/bin/php') ? '/usr/bin/php' : '';
		if($bin === '') throw new appinstaller_exception($this->tr('Kein PHP-CLI-Programm für die PHP-Version der Website gefunden.', 'No PHP CLI binary found for the PHP version of the website.'));
		if(strpos($bin, '..') !== false || $bin[0] != '/') throw new appinstaller_exception('invalid php binary');
		return $bin;
	}

	/** php.ini of the FPM pool (to check extensions the web requests will have) */
	public function php_info() {
		$php = $this->php_cli();
		list($code, $out) = $this->run(array($php, '-r', 'echo PHP_VERSION, "\n", implode(",", array_map("strtolower", get_loaded_extensions())), "\n", ini_get("memory_limit");'), array('quiet' => true, 'log' => false));
		$lines = explode("\n", trim($out));
		return array('binary' => $php, 'version' => isset($lines[0]) ? $lines[0] : '0', 'extensions' => isset($lines[1]) ? explode(',', $lines[1]) : array());
	}

	public function check_php() {
		$info = $this->php_info();
		$this->log('PHP '.$info['version'].' ('.$info['binary'].')');
		$this->state['php'] = $info['binary'];
		if(!empty($this->def['min_php']) && version_compare($info['version'], $this->def['min_php'], '<')) {
			throw new appinstaller_exception($this->tr('Die Website nutzt PHP '.$info['version'].'; '.$this->def['name'].' braucht mindestens PHP '.$this->def['min_php'].'. Bitte unter Website → PHP-Version umstellen.',
				'The website uses PHP '.$info['version'].'; '.$this->def['name'].' needs at least PHP '.$this->def['min_php'].'. Please change it under Website → PHP version.'));
		}
		$missing = array();
		foreach($this->def['php_ext'] as $ext) {
			$e = strtolower($ext);
			if($e == 'json' && version_compare($info['version'], '8.0', '>=')) continue;
			if($e == 'opcache') $e = 'zend opcache';
			if(!in_array($e, $info['extensions'])) $missing[] = $ext;
		}
		if(!empty($missing)) {
			throw new appinstaller_exception($this->tr('Fehlende PHP-Erweiterungen für PHP '.$info['version'].': '.implode(', ', $missing).' (z. B. apt install php'.substr($info['version'], 0, 3).'-…)',
				'Missing PHP extensions for PHP '.$info['version'].': '.implode(', ', $missing).' (e.g. apt install php'.substr($info['version'], 0, 3).'-…)'));
		}
		return $info;
	}

	/* ================================================================ HTTP */

	public function http_get($url, $timeout = 60, $headers = array(), $post = null, $follow = true) {
		$ch = curl_init($url);
		$local = (bool)preg_match('#^http://127\.0\.0\.1[:/]#', $url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => $follow,
			CURLOPT_MAXREDIRS => 5,
			CURLOPT_CONNECTTIMEOUT => 20,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_USERAGENT => 'ISPConfig-appinstaller/'.appinstaller_catalog::VERSION,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_HTTPHEADER => $headers,
		));
		if($local) curl_setopt($ch, CURLOPT_PROXY, '');
		if($post !== null) {
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
		}
		$body = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$err = curl_error($ch);
		if(PHP_VERSION_ID < 80000) curl_close($ch); // no-op since PHP 8.0, deprecated in 8.5
		if($body === false) throw new appinstaller_exception('HTTP error '.$url.': '.$err);
		return array($code, $body);
	}

	public function http_get_ok($url, $timeout = 60) {
		list($code, $body) = $this->http_get($url, $timeout);
		if($code != 200) throw new appinstaller_exception('HTTP '.$code.' '.$url);
		return $body;
	}

	public function http_json($url) {
		$j = json_decode($this->http_get_ok($url), true);
		if(!is_array($j)) throw new appinstaller_exception('Invalid JSON from '.$url);
		return $j;
	}

	/**
	 * Download into the cache. With a checksum the cached file is reused.
	 * $hash: array(algo => hex) or null
	 */
	public function download($url, $filename, $hash = null) {
		if(!preg_match('#^https://#', $url)) throw new appinstaller_exception('Only HTTPS downloads are allowed: '.$url);
		$dir = self::CACHE_DIR.'/downloads';
		if(!is_dir($dir)) mkdir($dir, 0700, true);
		$filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
		$dest = $dir.'/'.$filename;
		if(is_file($dest) && $hash && $this->verify($dest, $hash, false)) {
			$this->log('Cache: '.$filename);
			return $dest;
		}
		$this->log('Download '.$url);
		$tmp = $dest.'.part';
		for($attempt = 1; $attempt <= 3; $attempt++) {
			$fp = fopen($tmp, 'wb');
			$ch = curl_init($url);
			curl_setopt_array($ch, array(
				CURLOPT_FILE => $fp,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_MAXREDIRS => 5,
				CURLOPT_CONNECTTIMEOUT => 30,
				CURLOPT_TIMEOUT => 1800,
				CURLOPT_USERAGENT => 'ISPConfig-appinstaller/'.appinstaller_catalog::VERSION,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
				CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_FAILONERROR => true,
			));
			$ok = curl_exec($ch);
			$err = curl_error($ch);
			$size = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
			if(PHP_VERSION_ID < 80000) curl_close($ch); // no-op since PHP 8.0, deprecated in 8.5
			fclose($fp);
			if($ok) break;
			@unlink($tmp);
			if($attempt < 3) { $this->log('  '.$err.' – '.$this->tr('neuer Versuch', 'retrying')); sleep(5 * $attempt); }
		}
		if(!$ok) throw new appinstaller_exception('Download failed: '.$url.' ('.$err.')');
		$this->log(sprintf('  %.1f MB', $size / 1048576));
		if($hash) $this->verify($tmp, $hash, true);
		else $this->log('  '.$this->tr('keine Prüfsumme vom Hersteller, nur HTTPS', 'no vendor checksum, HTTPS only'));
		chmod($tmp, 0600);
		rename($tmp, $dest);
		return $dest;
	}

	public function verify($file, $hash, $throw = true) {
		foreach($hash as $algo => $expected) {
			$expected = strtolower(trim($expected));
			$actual = hash_file($algo, $file);
			if(!hash_equals($expected, $actual)) {
				if($throw) throw new appinstaller_exception($this->tr('Prüfsumme stimmt nicht', 'Checksum mismatch').' ('.$algo.'): '.basename($file));
				return false;
			}
			if($throw) $this->log('  '.$algo.' ok');
		}
		return true;
	}

	/** a tool (phar) in the shared tools cache, readable for website users */
	public function tool($name, $url, $hash_url = null, $algo = 'sha256') {
		$dir = self::CACHE_DIR.'/tools';
		if(!is_dir($dir)) mkdir($dir, 0755, true);
		chmod(self::CACHE_DIR, 0755);
		chmod($dir, 0755);
		$dest = $dir.'/'.$name;
		if(is_file($dest) && filemtime($dest) > time() - 7 * 86400) return $dest;
		$hash = null;
		if($hash_url) {
			$h = trim($this->http_get_ok($hash_url));
			$h = preg_split('/\s+/', $h)[0];
			if(!preg_match('/^[a-f0-9]{40,128}$/i', $h)) throw new appinstaller_exception('Invalid checksum file '.$hash_url);
			$hash = array($algo => $h);
		}
		$file = $this->download($url, 'tool-'.$name, $hash);
		copy($file, $dest.'.tmp');
		chmod($dest.'.tmp', 0644);
		rename($dest.'.tmp', $dest);
		return $dest;
	}

	/* ================================================================ files */

	/** ISPConfig default files that may be replaced without asking */
	public static function default_files() {
		return array('standard_index.html', 'index.html', 'favicon.ico', 'robots.txt', 'error', '.htaccess', 'stats', 'webstats');
	}

	/**
	 * Make sure the target directory exists and is empty. Existing content is moved to
	 * private/appinstaller-backup/<id>-<date>/ (the user confirmed that in the panel).
	 * At the web root, folders of other apps installed in subdirectories are left alone.
	 */
	public function prepare_target() {
		$target = $this->target_dir();
		$web = $this->web_dir();
		if(!is_dir($web)) throw new appinstaller_exception('web folder missing: '.$web);
		if(is_link($target)) throw new appinstaller_exception($this->tr('Das Zielverzeichnis ist ein Symlink.', 'The target directory is a symlink.'));
		if(!is_dir($target)) {
			// create (as website user) every level of the path
			$this->run_as_web_ok(array('mkdir', '-p', '--', $target), $web);
			$this->state['created_dir'] = true;
			return;
		}
		$keep = array('.', '..');
		if($target === $web) {
			global $app;
			$others = $app->db->queryAllRecords("SELECT install_path FROM appinstaller_instance WHERE parent_domain_id = ? AND id != ? AND kind = 'program' AND install_path != ''", $this->inst['parent_domain_id'], $this->id());
			foreach($others as $o) $keep[] = explode('/', trim($o['install_path'], '/'))[0];
			// folders ISPConfig manages (error/ holds the error pages the vhost refers to)
			$keep[] = 'stats';
			if(!$this->move_error_dir()) $keep[] = 'error';
		}
		$entries = array_diff(scandir($target), $keep);
		if(empty($entries)) return;
		$backup = $this->private_dir().'/appinstaller-backup/'.$this->id().'-'.date('Ymd-His');
		$this->log($this->tr('Vorhandene Dateien werden verschoben nach ', 'Moving existing files to ').substr($backup, strlen($this->docroot()) + 1));
		$this->run_as_web_ok(array('mkdir', '-p', '--', $backup), $this->private_dir());
		// moved by the website user, never by root (the website user controls these paths)
		$uid = $this->web_uid();
		foreach($entries as $e) {
			$src = $target.'/'.$e;
			if(!is_link($src) && !file_exists($src)) continue;
			$st = @lstat($src);
			if($st && $st['uid'] != $uid && !is_link($src)) {
				// e.g. ISPConfig's error/ folder (re)created by root: the website user cannot move it
				if(in_array($e, self::default_files())) {
					$this->log($this->tr('Entferne ISPConfig-Standarddatei ', 'Removing ISPConfig default file ').$e);
					// rm does not follow symlinks; a swapped path can only hit files of the website user
					$this->run(array('rm', '-rf', '--one-file-system', '--', $src), array('quiet' => true, 'log' => false));
					continue;
				}
				throw new appinstaller_exception($this->tr('Im Zielordner liegt eine Datei, die nicht dem Website-Benutzer gehört: ', 'The target folder contains a file not owned by the website user: ').$e);
			}
			$this->run_as_web_ok(array('mv', '-n', '--', $src, $backup.'/'), $target, array('quiet' => true));
		}
		$this->state['backup_dir'] = $backup;
	}

	/** apps that serve the ISPConfig error pages from nginx (and must not have error/ in the web root) */
	public function move_error_dir() {
		return false;
	}

	/**
	 * Extract an archive as website user into a fresh temp directory, returns the directory with the content.
	 * Root never writes into the website here: tar archives are handed to tar (running as website user) as an
	 * already opened stdin descriptor; zip archives are first repacked into a tar in a root-only staging folder.
	 */
	public function extract($archive, $strip_dir = null) {
		$tmp = $this->tmp_dir().'/appinstaller-'.$this->id();
		if(is_dir($tmp) || is_link($tmp)) $this->rm_as_web($tmp);
		$out = $tmp.'/x';
		$this->run_as_web_ok(array('mkdir', '-p', '-m', '0750', '--', $out), $this->tmp_dir());
		$staging = null;
		$tar = $archive;
		$flag = '-xzf';
		if(preg_match('/\.zip$/', $archive)) {
			$staging = self::STATE_DIR.'/extract-'.$this->id().'-'.bin2hex(random_bytes(4));
			mkdir($staging, 0700);
			$this->run_ok(array('unzip', '-q', '-o', $archive, '-d', $staging.'/c'), array('timeout' => 900, 'log' => false), 'unzip');
			$this->run_ok(array('tar', '-cf', $staging.'/c.tar', '-C', $staging.'/c', '.'), array('timeout' => 900, 'log' => false), 'tar');
			$tar = $staging.'/c.tar';
			$flag = '-xf';
		} elseif(preg_match('/\.bz2$/', $archive)) {
			$flag = '-xjf';
		}
		try {
			$this->run_as_web_ok(array('tar', $flag, '-', '-C', $out, '--no-same-owner', '--no-same-permissions'), $tmp,
				array('timeout' => 900, 'log' => false, 'stdin_file' => $tar), 'tar');
		} finally {
			if($staging !== null && strpos($staging, self::STATE_DIR.'/extract-') === 0) $this->run(array('rm', '-rf', '--', $staging), array('quiet' => true, 'log' => false));
		}
		$src = $out;
		if($strip_dir === true) {
			$items = array_values(array_diff(scandir($out), array('.', '..')));
			if(count($items) == 1 && is_dir($out.'/'.$items[0]) && !is_link($out.'/'.$items[0])) $src = $out.'/'.$items[0];
		} elseif(is_string($strip_dir) && $strip_dir !== '') {
			if(!is_dir($out.'/'.$strip_dir) || is_link($out.'/'.$strip_dir)) throw new appinstaller_exception('archive layout unexpected (missing '.$strip_dir.')');
			$src = $out.'/'.$strip_dir;
		}
		return $src;
	}

	/** move the content of $src into the (empty) target directory */
	public function move_into_target($src) {
		$target = $this->target_dir();
		$items = array();
		foreach(array_diff(scandir($src), array('.', '..')) as $e) {
			if(file_exists($target.'/'.$e) || is_link($target.'/'.$e)) throw new appinstaller_exception('target not empty: '.$e);
			$items[] = $src.'/'.$e;
		}
		// one mv as the website user (it can only move what it may write anyway)
		foreach(array_chunk($items, 200) as $chunk) {
			$this->run_as_web_ok(array_merge(array('mv', '-n', '-t', $target, '--'), $chunk), $src, array('quiet' => true, 'timeout' => 900));
		}
		$this->cleanup_tmp();
	}

	public function cleanup_tmp() {
		$tmp = $this->tmp_dir().'/appinstaller-'.$this->id();
		if(is_dir($tmp)) $this->rm_as_web($tmp);
	}

	/** recursive delete as the website user (never as root inside a website) */
	public function rm_as_web($path) {
		if(strpos($path, $this->docroot().'/') !== 0 || strpos($path, '..') !== false) throw new appinstaller_exception('refusing to delete '.$path);
		// apps make folders read-only (Drupal sites/default …): give the owner write access back first
		if(is_dir($path) && !is_link($path)) $this->run_as_web(array('chmod', '-R', 'u+w', '--', $path), $this->docroot(), array('quiet' => true, 'log' => false));
		$this->run_as_web(array('rm', '-rf', '--', $path), $this->docroot(), array('quiet' => true, 'log' => false));
	}

	/** empty the target directory of a program (removal / failed installation) */
	public function clear_target($keep_backup_note = false) {
		$target = $this->target_dir();
		if(!is_dir($target) || is_link($target)) return;
		$keep = array('.', '..');
		if($target === $this->web_dir()) {
			global $app;
			$others = $app->db->queryAllRecords("SELECT install_path FROM appinstaller_instance WHERE parent_domain_id = ? AND id != ? AND kind = 'program' AND install_path != ''", $this->inst['parent_domain_id'], $this->id());
			foreach($others as $o) $keep[] = explode('/', trim($o['install_path'], '/'))[0];
			$keep[] = 'stats';
			$keep[] = 'error';
		}
		foreach(array_diff(scandir($target), $keep) as $e) $this->rm_as_web($target.'/'.$e);
	}

	public function write_file_as_web($path, $content, $mode = 0640) {
		if(strpos($path, $this->docroot().'/') !== 0 || strpos($path, '..') !== false) throw new appinstaller_exception('invalid path '.$path);
		$dir = dirname($path);
		// the website user writes the file itself (content through stdin): no root file operation in the website
		$tmp = $dir.'/.ai-'.bin2hex(random_bytes(6));
		$this->run_as_web_ok(array('/bin/sh', '-c', 'umask 077; cat > "$1" && chmod "$2" "$1" && mv -f -- "$1" "$3"', 'sh', $tmp, sprintf('%o', $mode), $path),
			$dir, array('quiet' => true, 'log' => false, 'input' => $content));
	}

	public function free_disk_mb($path) {
		$f = @disk_free_space($path);
		return $f === false ? 999999 : intval($f / 1048576);
	}

	/* ================================================================ database */

	public function mysql_root() {
		$host = 'localhost'; $user = ''; $pass = '';
		$clientdb_host = ''; $clientdb_user = ''; $clientdb_password = '';
		if(is_readable('/usr/local/ispconfig/server/lib/mysql_clientdb.conf')) {
			include '/usr/local/ispconfig/server/lib/mysql_clientdb.conf';
			$host = $clientdb_host ? $clientdb_host : 'localhost';
			$user = $clientdb_user;
			$pass = $clientdb_password;
		}
		mysqli_report(MYSQLI_REPORT_OFF);
		$link = $user !== '' ? @new mysqli($host, $user, $pass) : null;
		if(!$link || $link->connect_error) throw new appinstaller_exception('No MySQL root access (mysql_clientdb.conf)');
		return $link;
	}

	/** wait until the database exists and the app user can log in */
	public function wait_for_database($timeout = 300) {
		$name = $this->cred['db_name'];
		$user = $this->cred['db_user'];
		$pw = $this->cred['db_password'];
		$start = time();
		mysqli_report(MYSQLI_REPORT_OFF);
		while(true) {
			$l = @new mysqli('localhost', $user, $pw, $name);
			if(!$l->connect_error) {
				$l->close();
				$this->log($this->tr('Datenbank ', 'Database ').$name.' ok');
				return true;
			}
			if(time() - $start > $timeout) throw new appinstaller_exception($this->tr('Die Datenbank wurde nicht rechtzeitig angelegt: ', 'The database was not created in time: ').$l->connect_error);
			sleep(5);
		}
	}

	/** drop all tables of the app database (failed installation, retry) */
	public function reset_database() {
		if(empty($this->cred['db_name'])) return;
		$name = $this->cred['db_name'];
		if(!preg_match('/^[a-zA-Z0-9_]{1,64}$/', $name)) return;
		mysqli_report(MYSQLI_REPORT_OFF);
		$l = @new mysqli('localhost', $this->cred['db_user'], $this->cred['db_password'], $name);
		if($l->connect_error) return;
		$l->query('SET FOREIGN_KEY_CHECKS = 0');
		$res = $l->query('SHOW FULL TABLES');
		$n = 0;
		if($res) {
			while($row = $res->fetch_row()) {
				$t = str_replace('`', '``', $row[0]);
				$l->query(($row[1] == 'VIEW' ? 'DROP VIEW' : 'DROP TABLE').' IF EXISTS `'.$t.'`');
				$n++;
			}
		}
		$l->close();
		if($n) $this->log($this->tr('Datenbank geleert (', 'Database emptied (').$n.')');
	}

	/* ================================================================ mail */

	public function send_mail() {
		global $app;
		$settings = $app->dbmaster->queryOneRecord('SELECT * FROM appinstaller_server WHERE server_id = ?', $this->inst['server_id']);
		if($settings && $settings['send_mail'] != 'y') return;
		$to = isset($this->params['admin_email']) ? $this->params['admin_email'] : '';
		if($to === '') {
			$client = $app->db->queryOneRecord('SELECT c.email FROM sys_group g JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', $this->inst['sys_groupid']);
			if($client) $to = $client['email'];
		}
		if($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
		$app->uses('getconf');
		$mailconf = $app->getconf->get_global_config('mail');
		$from = ($settings && $settings['mail_from'] !== '') ? $settings['mail_from'] : (isset($mailconf['admin_mail']) ? $mailconf['admin_mail'] : '');
		if($from === '') $from = 'noreply@'.gethostname();
		$st = $app->dbmaster->queryOneRecord('SELECT * FROM appinstaller_status WHERE instance_id = ?', $this->id());
		$name = $this->def['name'];
		$lines = array();
		$lines[] = $this->tr("Hallo,\n\n$name wurde auf ".$this->web['domain']." installiert.", "Hello,\n\n$name has been installed on ".$this->web['domain'].".");
		$lines[] = '';
		$lines[] = $this->tr('Adresse: ', 'Address: ').($st ? $st['url'] : $this->url());
		if($st && $st['admin_url']) $lines[] = $this->tr('Administration: ', 'Administration: ').$st['admin_url'];
		if(!empty($this->params['admin_user'])) $lines[] = $this->tr('Benutzer: ', 'User: ').$this->params['admin_user'];
		elseif(!empty($this->params['admin_email'])) $lines[] = $this->tr('Benutzer: ', 'User: ').$this->params['admin_email'];
		if(!empty($this->cred['admin_password'])) $lines[] = ($this->def['key'] == 'vaultwarden' ? 'Admin-Token: ' : $this->tr('Passwort: ', 'Password: ')).$this->cred['admin_password'];
		$lines[] = '';
		$lines[] = $this->tr('Bitte ändern Sie das Passwort nach dem ersten Login. Die Zugangsdaten stehen auch im Server-Panel unter Webseiten → Installierte Apps.', 'Please change the password after the first login. The credentials are also shown in the server panel under Sites → Installed apps.');
		try {
			// same as functions->mail(), but with the result of send()
			$app->uses('ispcmail');
			$mail_config = $app->getconf->get_global_config('mail');
			if(isset($mail_config['smtp_enabled']) && $mail_config['smtp_enabled'] == 'y') {
				$mail_config['use_smtp'] = true;
				$app->ispcmail->setOptions($mail_config);
			}
			$app->ispcmail->setSender($from);
			$app->ispcmail->setSubject($this->tr("$name installiert: ", "$name installed: ").$this->web['domain']);
			$app->ispcmail->setMailText(implode("\n", $lines));
			$res = @$app->ispcmail->send($to);
			$app->ispcmail->finish();
			if($res === false) $this->log($this->tr('E-Mail an ', 'E-mail to ').$to.$this->tr(' konnte nicht gesendet werden (Mailserver/SMTP prüfen).', ' could not be sent (check mail server/SMTP).'));
			else $this->log($this->tr('Zugangsdaten an ', 'Credentials handed to the mail system for ').$to.$this->tr(' übergeben', ''));
		} catch(Throwable $e) {
			$this->log('Mail: '.$e->getMessage());
		}
	}
}
