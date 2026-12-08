<?php

/**
 * phpversions - Erkennung der genauen PHP-Version je PHP-Eintrag eines Servers.
 *
 * Läuft auf jedem Server (Cronjob, Server-Plugin) als root. Ermittelt für die
 * Standard-PHP-Version des Servers und jeden Eintrag unter
 * "Weitere PHP-Versionen" das Binary (PHP-FPM, FastCGI, CLI) und ruft es mit
 * "-n -v" auf. Das Ergebnis landet als JSON in monitor_data (Typ "phpversions")
 * der Master-Datenbank; dafür haben auch Slaves bereits Rechte, die Extension
 * braucht keine eigene Tabelle und keine zusätzlichen Grants.
 */
class phpversions_detect {

	const MONITOR_TYPE = 'phpversions';
	const EXEC_TIMEOUT = 5;

	/** @var array cache path => result, damit ein Binary nur einmal pro Lauf aufgerufen wird */
	private $cache = array();

	/**
	 * Erkennung für den lokalen Server ausführen und in die Master-DB schreiben.
	 * @return array die gespeicherten Daten
	 */
	public function run() {
		global $app, $conf;

		$server_id = intval($conf['server_id']);
		$data = $this->scan($server_id);

		$state = empty($data['errors']) ? 'ok' : 'warning';
		$app->dbmaster->query(
			'REPLACE INTO monitor_data (server_id, type, created, data, state) VALUES (?, ?, UNIX_TIMESTAMP(), ?, ?)',
			$server_id, self::MONITOR_TYPE, json_encode($data), $state
		);
		// nur den neuesten Datensatz behalten
		$latest = $app->dbmaster->queryOneRecord(
			'SELECT MAX(created) AS created FROM monitor_data WHERE server_id = ? AND type = ?',
			$server_id, self::MONITOR_TYPE
		);
		if(!empty($latest['created'])) {
			$app->dbmaster->query(
				'DELETE FROM monitor_data WHERE server_id = ? AND type = ? AND created < ?',
				$server_id, self::MONITOR_TYPE, $latest['created']
			);
		}

		return $data;
	}

	/**
	 * @param int $server_id
	 * @return array
	 */
	public function scan($server_id) {
		global $app;

		$app->uses('getconf');
		$web_config = $app->getconf->get_server_config($server_id, 'web');
		$fastcgi_config = $app->getconf->get_server_config($server_id, 'fastcgi');

		$result = array(
			'detected_at' => time(),
			'server_id' => intval($server_id),
			'default' => array(),
			'php' => array(),
			'errors' => array()
		);

		// Standard-PHP des Servers (server_php_id = 0)
		$default = array();
		$default['fpm'] = $this->detect_fpm(
			isset($web_config['php_fpm_init_script']) ? $web_config['php_fpm_init_script'] : '',
			isset($web_config['php_fpm_ini_path']) ? dirname($web_config['php_fpm_ini_path']) : ''
		);
		$default['cgi'] = $this->detect_binary(isset($fastcgi_config['fastcgi_bin']) ? $fastcgi_config['fastcgi_bin'] : '');
		$default['cli'] = $this->detect_binary('/usr/bin/php');
		$result['default'] = $this->cleanup($default);
		if(empty($result['default'])) $result['errors'][] = 'default';

		// Weitere PHP-Versionen. server_php wird per Datalog auf alle Server repliziert,
		// die IDs sind identisch mit denen der Master-Datenbank.
		$records = $app->db->queryAllRecords('SELECT * FROM server_php WHERE server_id = ?', $server_id);
		if(is_array($records)) {
			foreach($records as $rec) {
				$entry = array();
				if(!empty($rec['php_fpm_init_script']) || !empty($rec['php_fpm_ini_dir'])) {
					$entry['fpm'] = $this->detect_fpm($rec['php_fpm_init_script'], $rec['php_fpm_ini_dir']);
				}
				if(!empty($rec['php_fastcgi_binary'])) {
					$entry['cgi'] = $this->detect_binary($rec['php_fastcgi_binary']);
				}
				if(!empty($rec['php_cli_binary'])) {
					$entry['cli'] = $this->detect_binary($rec['php_cli_binary']);
				}
				$entry = $this->cleanup($entry);
				$result['php'][strval(intval($rec['server_php_id']))] = $entry;
				if(empty($entry) && $rec['active'] == 'y') $result['errors'][] = strval(intval($rec['server_php_id']));
			}
		}

		return $result;
	}

	private function cleanup($entry) {
		foreach($entry as $k => $v) {
			if(empty($v)) unset($entry[$k]);
		}
		return $entry;
	}

	/**
	 * PHP-FPM-Binary zu einem Init-Skript / Dienstnamen finden und Version ermitteln.
	 * @return array|null array('version' => ..., 'binary' => ...)
	 */
	public function detect_fpm($init_script, $ini_dir) {
		foreach($this->fpm_candidates($init_script, $ini_dir) as $binary) {
			$res = $this->detect_binary($binary);
			if($res) return $res;
		}
		return null;
	}

	/**
	 * Mögliche Pfade des PHP-FPM-Binaries, wahrscheinlichste zuerst.
	 * @return string[]
	 */
	public function fpm_candidates($init_script, $ini_dir) {
		$init_script = trim((string)$init_script);
		$ini_dir = rtrim(trim((string)$ini_dir), '/');
		$candidates = array();

		// 1. systemd: ExecStart der Unit
		$unit = basename($init_script);
		if($unit !== '' && preg_match('/^[a-zA-Z0-9@._-]{1,128}$/', $unit)) {
			if(substr($unit, -8) !== '.service') $unit .= '.service';
			foreach(array('/usr/bin/systemctl', '/bin/systemctl') as $systemctl) {
				if(!is_executable($systemctl)) continue;
				$out = $this->exec(array($systemctl, 'show', '--property=ExecStart', '--value', '--', $unit));
				if($out !== false && preg_match_all('/path=([^\s;]+)/', $out, $m)) {
					foreach($m[1] as $p) $candidates[] = $p;
				}
				break;
			}
		}

		// 2. SysV-Init-Skript: Pfad zum php-fpm-Binary im Skript
		$script_files = array();
		if($init_script !== '' && $init_script[0] === '/') $script_files[] = $init_script;
		if($init_script !== '' && strpos($init_script, '/') === false) $script_files[] = '/etc/init.d/'.$init_script;
		foreach($script_files as $file) {
			if(is_file($file) && is_readable($file) && filesize($file) < 262144) {
				$content = file_get_contents($file);
				if(preg_match_all('#(/[A-Za-z0-9._/-]*php-?fpm[A-Za-z0-9._-]*)#', $content, $m)) {
					foreach($m[1] as $p) {
						if(substr($p, -4) === '.pid' || substr($p, -5) === '.conf' || substr($p, -5) === '.sock') continue;
						$candidates[] = $p;
					}
				}
			}
		}

		// 3. selbst kompilierte Versionen (z. B. /opt/php-8.4): <prefix>/sbin/php-fpm oberhalb des ini-Verzeichnisses
		if($ini_dir !== '' && $ini_dir[0] === '/') {
			$dir = $ini_dir;
			for($i = 0; $i < 4 && substr_count($dir, '/') >= 2; $i++) {
				$candidates[] = $dir.'/sbin/php-fpm';
				$dir = dirname($dir);
			}
		}

		// 4. Versionsnummer aus Dienstname oder ini-Verzeichnis
		$versions = array();
		foreach(array($init_script, $ini_dir) as $str) {
			if(preg_match('/(\d)\.(\d{1,2})/', $str, $m)) $versions[] = $m[1].'.'.$m[2];
			elseif(preg_match('/php-?(\d)(\d)(?!\d)/', $str, $m)) $versions[] = $m[1].'.'.$m[2];
		}
		foreach(array_unique($versions) as $v) {
			$nodot = str_replace('.', '', $v);
			$candidates[] = '/usr/sbin/php-fpm'.$v;
			$candidates[] = '/usr/sbin/php'.$v.'-fpm';
			$candidates[] = '/opt/php-'.$v.'/sbin/php-fpm';
			$candidates[] = '/opt/php'.$v.'/sbin/php-fpm';
			$candidates[] = '/opt/remi/php'.$nodot.'/root/usr/sbin/php-fpm';
			$candidates[] = '/opt/cpanel/ea-php'.$nodot.'/root/usr/sbin/php-fpm';
			$candidates[] = '/usr/local/php'.$nodot.'/sbin/php-fpm';
			$candidates[] = '/usr/local/php-'.$v.'/sbin/php-fpm';
		}

		// 5. unversionierter Standard (z. B. ältere Distributionen)
		if($init_script === 'php-fpm' || $init_script === 'php-fpm.service') {
			$candidates[] = '/usr/sbin/php-fpm';
		}

		$clean = array();
		foreach($candidates as $c) {
			if($c === '' || $c[0] !== '/' || strpos($c, '..') !== false) continue;
			if(!in_array($c, $clean, true)) $clean[] = $c;
		}
		return $clean;
	}

	/**
	 * Binary mit "-n -v" aufrufen und Version auslesen.
	 * @return array|null
	 */
	public function detect_binary($binary) {
		$binary = trim((string)$binary);
		if($binary === '' || $binary[0] !== '/' || strpos($binary, '..') !== false) return null;
		if(array_key_exists($binary, $this->cache)) return $this->cache[$binary];

		$res = null;
		if(is_file($binary) && is_executable($binary)) {
			$out = $this->exec(array($binary, '-n', '-v'));
			if($out !== false && preg_match('/^PHP (\d+\.\d+\.\d+[0-9A-Za-z.+~-]{0,32})/m', $out, $m)) {
				$res = array('version' => $m[1], 'binary' => $binary);
				if(preg_match('/^PHP \S+ \(([a-z-]+)\)/m', $out, $s)) $res['sapi'] = $s[1];
			}
		}
		$this->cache[$binary] = $res;
		return $res;
	}

	/**
	 * Befehl ohne Shell ausführen (Argument-Array), mit Timeout.
	 * @return string|false stdout
	 */
	private function exec(array $cmd) {
		$spec = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w'));
		$env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C', 'LC_ALL' => 'C');
		$proc = @proc_open($cmd, $spec, $pipes, '/', $env);
		if(!is_resource($proc)) return false;

		stream_set_blocking($pipes[1], false);
		$out = '';
		$start = microtime(true);
		while(true) {
			$chunk = fread($pipes[1], 8192);
			if($chunk !== false && $chunk !== '') $out .= $chunk;
			$status = proc_get_status($proc);
			if(!$status['running']) {
				$rest = stream_get_contents($pipes[1]);
				if($rest !== false) $out .= $rest;
				break;
			}
			if(microtime(true) - $start > self::EXEC_TIMEOUT) {
				proc_terminate($proc, 9);
				fclose($pipes[1]);
				proc_close($proc);
				return false;
			}
			if(strlen($out) > 65536) break;
			usleep(20000);
		}
		fclose($pipes[1]);
		proc_close($proc);
		return $out;
	}
}
