<?php
/**
 * ISPConfig-Extension "dbversions" – Server-Treiber.
 *
 * Jede Container-Datenbank läuft in einem eigenen Container "ispc-db<ID>":
 *  - eigene UID (uid_base + database_id), keine Capabilities, no-new-privileges, Read-only-Dateisystem
 *  - Daten unter <data_dir>/db<ID>/data, Konfiguration (TLS, pg_hba, Admin-Zugang) unter …/etc (read-only eingebunden)
 *  - Ports nur auf bind_ip (Standard 127.0.0.1) und bei Fremdzugriff zusätzlich auf remote_ip
 *  - alle Container in einem Docker-Netz ohne Verbindung untereinander (enable_icc=false)
 *
 * Docker wird ausschließlich über proc_open() mit Argument-Array aufgerufen (keine Shell).
 */

require_once __DIR__.'/dbversions_catalog.inc.php';

class dbversions_driver {

	const NETWORK = 'ispc-dbv';
	const PREFIX = 'ispc-db';

	public $server;      // Zeile aus dbversions_server
	public $errors = array();
	private $gateway = null;
	private $lock = null;

	public function __construct($server) {
		global $app;
		$this->server = $server;
		// Eigene (exakte) Versionen des Admins
		if(isset($app->dbmaster) && is_object($app->dbmaster)) {
			$rows = $app->dbmaster->queryAllRecords("SELECT * FROM dbversions_version");
			if(is_array($rows)) dbversions_catalog::load_custom($rows);
		}
	}

	/** Image-Name mit optionalem Registry-Präfix (z. B. mirror.gcr.io/library gegen das Pull-Limit von Docker Hub) */
	public function image_ref($image) {
		$reg = trim((string)(isset($this->server['image_registry']) ? $this->server['image_registry'] : ''), '/ ');
		if($reg === '' || !preg_match('~^[a-z0-9.-]+(:\d+)?(/[a-z0-9._-]+)*$~', $reg)) return $image;
		return $reg.'/'.$image;
	}

	// ------------------------------------------------------------------ Hilfsfunktionen

	public function log($msg, $level = LOGLEVEL_DEBUG) {
		global $app;
		$app->log('dbversions: '.$msg, $level);
	}

	public function docker_bin() {
		$bin = $this->server['docker_bin'] ?: '/usr/bin/docker';
		if(!preg_match('~^/[a-zA-Z0-9/._-]+$~', $bin) || !is_executable($bin)) {
			foreach(array('/usr/bin/docker', '/usr/local/bin/docker') as $b) if(is_executable($b)) return $b;
		}
		return $bin;
	}

	/**
	 * Führt ein Programm ohne Shell aus.
	 * @param array $cmd Argumente
	 * @param string|resource|null $stdin Text, Datei-Handle oder null
	 * @param resource|null $stdout_fh Ausgabe direkt in eine Datei schreiben
	 * @return array [rc, stdout, stderr]
	 */
	public function run(array $cmd, $stdin = null, $stdout_fh = null, $timeout = 600, $env = null) {
		$desc = array(
			0 => is_resource($stdin) ? $stdin : array('pipe', 'r'),
			1 => $stdout_fh ? $stdout_fh : array('pipe', 'w'),
			2 => array('pipe', 'w'),
		);
		if($env === null) $env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C');
		$p = proc_open($cmd, $desc, $pipes, null, $env);
		if(!is_resource($p)) return array(255, '', 'proc_open failed');
		if(!is_resource($stdin)) {
			if($stdin !== null && $stdin !== '') fwrite($pipes[0], $stdin);
			fclose($pipes[0]);
		}
		$out = '';
		$err = '';
		$streams = array();
		if(!$stdout_fh) { stream_set_blocking($pipes[1], false); $streams[] = $pipes[1]; }
		stream_set_blocking($pipes[2], false);
		$streams[] = $pipes[2];
		$start = time();
		while($streams) {
			$r = $streams; $w = null; $e = null;
			if(@stream_select($r, $w, $e, 1) === false) break;
			foreach($r as $s) {
				$chunk = fread($s, 65536);
				if($chunk === '' || $chunk === false) {
					if(feof($s)) { $streams = array_values(array_filter($streams, function($x) use ($s) { return $x !== $s; })); }
					continue;
				}
				if(!$stdout_fh && $s === $pipes[1]) { if(strlen($out) < 16777216) $out .= $chunk; }
				else { if(strlen($err) < 1048576) $err .= $chunk; }
			}
			if($timeout > 0 && time() - $start > $timeout) {
				proc_terminate($p, 9);
				$err .= "\n[Abbruch nach ".$timeout." s]";
				break;
			}
		}
		foreach(array(1, 2) as $i) if(isset($pipes[$i]) && is_resource($pipes[$i])) fclose($pipes[$i]);
		$rc = proc_close($p);
		return array($rc, $out, $err);
	}

	public function docker(array $args, $stdin = null, $stdout_fh = null, $timeout = 600) {
		return $this->run(array_merge(array($this->docker_bin()), $args), $stdin, $stdout_fh, $timeout);
	}

	/** Server-weiter Lock gegen gleichzeitige Änderungen (server.php und Cron) */
	public function lock() {
		if($this->lock) return true;
		$dir = $this->base_dir();
		if(!is_dir($dir)) { mkdir($dir, 0711, true); chmod($dir, 0711); }
		$this->lock = fopen($dir.'/.lock', 'c');
		if(!$this->lock) return false;
		$t = time();
		while(!flock($this->lock, LOCK_EX | LOCK_NB)) {
			if(time() - $t > 300) return false;
			usleep(250000);
		}
		return true;
	}

	public function unlock() {
		if($this->lock) { flock($this->lock, LOCK_UN); fclose($this->lock); $this->lock = null; }
	}

	public function base_dir() {
		$d = rtrim($this->server['data_dir'] ?: '/var/lib/ispconfig-dbversions', '/');
		if(!preg_match('~^/[a-zA-Z0-9/._-]+$~', $d) || strpos($d, '..') !== false || $d == '/') $d = '/var/lib/ispconfig-dbversions';
		return $d;
	}

	public function backup_base() {
		$d = rtrim($this->server['backup_dir'] ?: '/var/backup/dbversions', '/');
		if(!preg_match('~^/[a-zA-Z0-9/._-]+$~', $d) || strpos($d, '..') !== false || $d == '/') $d = '/var/backup/dbversions';
		return $d;
	}

	public function db_dir($id) { return $this->base_dir().'/db'.intval($id); }
	public function backup_dir($id) { return $this->backup_base().'/db'.intval($id); }
	public function cname($id) { return self::PREFIX.intval($id); }
	public function uid($id) { return intval($this->server['uid_base'] ?: 200000) + intval($id); }

	public function state_get($id) {
		$f = $this->db_dir($id).'/state.json';
		if(!is_file($f)) return array();
		$s = json_decode(file_get_contents($f), true);
		return is_array($s) ? $s : array();
	}

	public function state_set($id, array $values) {
		$s = array_merge($this->state_get($id), $values);
		$f = $this->db_dir($id).'/state.json';
		if(!is_dir(dirname($f))) return;
		file_put_contents($f.'.tmp', json_encode($s));
		chmod($f.'.tmp', 0600);
		rename($f.'.tmp', $f);
	}

	private function mkdir_owned($path, $uid, $mode) {
		if(!is_dir($path)) mkdir($path, $mode, true);
		if(is_link($path)) throw new Exception('Symlink im Datenpfad: '.$path);
		chown($path, $uid);
		chgrp($path, $uid);
		chmod($path, $mode);
	}

	private function write_owned($file, $content, $uid, $mode) {
		if(is_link($file)) unlink($file);
		file_put_contents($file.'.tmp', $content);
		chown($file.'.tmp', $uid);
		chgrp($file.'.tmp', $uid);
		chmod($file.'.tmp', $mode);
		rename($file.'.tmp', $file);
	}

	// ------------------------------------------------------------------ Docker-Umgebung

	public function docker_ok() {
		list($rc, $out) = $this->docker(array('version', '--format', '{{.Server.Version}}'), null, null, 20);
		return $rc == 0 ? trim($out) : false;
	}

	/** Legt das gemeinsame Netz an (ohne Verbindung der Container untereinander) und liefert die Gateway-IP. */
	public function ensure_network() {
		if($this->gateway) return $this->gateway;
		list($rc, $out) = $this->docker(array('network', 'inspect', self::NETWORK, '--format', '{{range .IPAM.Config}}{{.Gateway}} {{end}}'), null, null, 30);
		if($rc != 0) {
			list($rc, $out, $err) = $this->docker(array('network', 'create', '--driver', 'bridge',
				'--opt', 'com.docker.network.bridge.enable_icc=false',
				'--opt', 'com.docker.network.bridge.name=ispc-dbv0',
				'--label', 'ispconfig.dbversions=1', self::NETWORK), null, null, 60);
			if($rc != 0) throw new Exception('Docker-Netz konnte nicht angelegt werden: '.trim($err));
			list($rc, $out) = $this->docker(array('network', 'inspect', self::NETWORK, '--format', '{{range .IPAM.Config}}{{.Gateway}} {{end}}'), null, null, 30);
		}
		foreach(preg_split('/\s+/', trim($out)) as $gw) {
			if(filter_var($gw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $this->gateway = $gw; return $gw; }
		}
		throw new Exception('Gateway des Docker-Netzes '.self::NETWORK.' nicht ermittelbar.');
	}

	public function image_id($image) {
		list($rc, $out) = $this->docker(array('image', 'inspect', '--format', '{{.Id}}', $image), null, null, 30);
		return $rc == 0 ? trim($out) : '';
	}

	public function pull($image) {
		$this->log('pull '.$image);
		list($rc, $out, $err) = $this->docker(array('pull', '-q', $image), null, null, 1800);
		if($rc != 0) throw new Exception('Image '.$image.' konnte nicht geladen werden: '.trim($err ?: $out));
		return $this->image_id($image);
	}

	public function ensure_image($image) {
		$id = $this->image_id($image);
		return $id ?: $this->pull($image);
	}

	/** Zustand eines Containers: [exists, running, status, health, spec, image_id, restart_count] */
	public function inspect($id) {
		list($rc, $out) = $this->docker(array('inspect', '--type', 'container', '--format',
			'{{json .State}}|{{index .Config.Labels "ispconfig.spec"}}|{{.Image}}|{{.RestartCount}}|{{range $k, $v := .NetworkSettings.Networks}}{{$v.IPAddress}} {{end}}', $this->cname($id)), null, null, 30);
		if($rc != 0) return array('exists' => false, 'running' => false, 'status' => 'missing', 'health' => '', 'spec' => '', 'image_id' => '', 'restarts' => 0, 'ip' => '');
		$parts = explode('|', trim($out), 5);
		$st = json_decode($parts[0], true);
		return array(
			'exists' => true,
			'running' => !empty($st['Running']),
			'status' => isset($st['Status']) ? $st['Status'] : '',
			'health' => isset($st['Health']['Status']) ? $st['Health']['Status'] : '',
			'exit_code' => isset($st['ExitCode']) ? $st['ExitCode'] : 0,
			'oom' => !empty($st['OOMKilled']),
			'started' => isset($st['StartedAt']) ? $st['StartedAt'] : '',
			'spec' => isset($parts[1]) ? $parts[1] : '',
			'image_id' => isset($parts[2]) ? $parts[2] : '',
			'restarts' => isset($parts[3]) ? intval($parts[3]) : 0,
			'ip' => isset($parts[4]) ? trim($parts[4]) : '',
		);
	}

	// ------------------------------------------------------------------ Kontext einer Datenbank

	/**
	 * Lädt alles, was für eine Datenbank nötig ist, aus der lokalen ISPConfig-Datenbank.
	 * Liefert null, wenn es keine Container-Datenbank (mehr) ist.
	 */
	public function context($database_id) {
		global $app;
		$db = $app->db->queryOneRecord("SELECT * FROM web_database WHERE database_id = ?", $database_id);
		if(!$db) return null;
		$ver = dbversions_catalog::get($db['type']);
		if(!$ver) return null;
		$dbv = $app->db->queryOneRecord("SELECT * FROM dbversions_database WHERE database_id = ?", $database_id);
		if(!$dbv) return null;
		$users = array();
		foreach(array('rw' => 'database_user_id', 'ro' => 'database_ro_user_id') as $mode => $col) {
			if(!empty($db[$col])) {
				$u = $app->db->queryOneRecord("SELECT * FROM web_database_user WHERE database_user_id = ?", $db[$col]);
				if($u && $u['database_user'] != '') {
					if($mode == 'ro' && isset($users['rw']) && $users['rw']['database_user'] == $u['database_user']) continue;
					$pw = $app->db->queryOneRecord("SELECT database_user, md5_hash FROM dbversions_userpw WHERE database_user_id = ?", $u['database_user_id']);
					$u['pg_md5'] = ($pw && $pw['database_user'] === $u['database_user']) ? $pw['md5_hash'] : '';
					$users[$mode] = $u;
				}
			}
		}
		$ver['key'] = $db['type'];
		return array('id' => intval($database_id), 'db' => $db, 'dbv' => $dbv, 'ver' => $ver, 'users' => $users);
	}

	/** Hosts, von denen sich die Benutzer verbinden dürfen */
	public function allowed_hosts($ctx) {
		$hosts = array($this->ensure_network());
		if($this->remote_active($ctx)) {
			$ips = trim((string)$ctx['db']['remote_ips']);
			if($ips === '') {
				$hosts[] = '%';
			} else {
				foreach(preg_split('/[\s,]+/', $ips) as $ip) {
					$ip = trim($ip);
					if($ip === '') continue;
					if($ip == '%' || filter_var($ip, FILTER_VALIDATE_IP) || preg_match('~^[0-9.]+/\d{1,2}$~', $ip) || preg_match('/^[0-9.]+\.%$/', $ip)) $hosts[] = $ip;
					else $this->log('Remote-IP ignoriert: '.$ip, LOGLEVEL_WARN);
				}
			}
		}
		return array_values(array_unique($hosts));
	}

	public function remote_active($ctx) {
		return $ctx['db']['remote_access'] == 'y' && $this->server['remote_enabled'] == 'y' && $this->remote_ip() != '';
	}

	public function remote_ip() {
		$ip = trim($this->server['remote_ip']);
		if($ip == '') {
			global $app;
			$ip = '';
			$srv = $app->db->queryOneRecord("SELECT ip_address FROM server_ip WHERE server_id = ? AND ip_type = 'IPv4' ORDER BY server_ip_id LIMIT 1", $this->server['server_id']);
			if($srv) $ip = $srv['ip_address'];
		}
		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : '';
	}

	// ------------------------------------------------------------------ Spezifikation

	/** Baut die docker-run-Argumente. Gleiche Argumente = gleicher Hash = kein Neustart. */
	public function spec($ctx, $use_settings = true) {
		$id = $ctx['id'];
		$ver = $ctx['ver'];
		$dbv = $ctx['dbv'];
		$engine = $ver['engine'];
		$uid = $this->uid($id);
		$dir = $this->db_dir($id);
		$port = intval($dbv['host_port']);
		$cport = dbversions_catalog::container_port($engine);
		$mem = intval($dbv['memory_limit']);
		if($mem <= 0) $mem = intval($this->server['memory_default'] ?: 1024);
		if($mem < 256) $mem = 256;
		$tz = preg_match('~^[A-Za-z]+(?:[/_+-][A-Za-z0-9_+-]+)*$~', $dbv['timezone']) ? $dbv['timezone'] : 'UTC';
		$bind = filter_var($this->server['bind_ip'], FILTER_VALIDATE_IP) ? $this->server['bind_ip'] : '127.0.0.1';
		if($port < 1024 || $port > 65535) throw new Exception('Ungültiger Host-Port '.$port.'.');

		$a = array('run', '-d', '--name', $this->cname($id), '--hostname', 'db'.$id,
			'--network', self::NETWORK,
			'--label', 'ispconfig.dbversions=1',
			'--label', 'ispconfig.database_id='.$id,
			'--label', 'ispconfig.type='.$ver['key'],
			'--restart', 'unless-stopped',
			'--user', $uid.':'.$uid,
			'--cap-drop', 'ALL',
			'--security-opt', 'no-new-privileges',
			'--read-only',
			'--memory', $mem.'m', '--memory-swap', $mem.'m',
			'--pids-limit', '1024',
			'--log-driver', 'json-file', '--log-opt', 'max-size=10m', '--log-opt', 'max-file=3',
			'--stop-timeout', '120',
			'-e', 'TZ='.$tz,
			'-v', $dir.'/tmp:/tmp',
			'-v', $dir.'/etc:/etc/ispc:ro',
			'-p', $bind.':'.$port.':'.$cport,
		);
		if(floatval($this->server['cpu_limit']) > 0) { $a[] = '--cpus'; $a[] = (string)floatval($this->server['cpu_limit']); }
		if($this->remote_active($ctx)) { $a[] = '-p'; $a[] = $this->remote_ip().':'.$port.':'.$cport; }

		$args = array();
		$user_args = array();
		if($use_settings) {
			$errors = array();
			$user_args = dbversions_catalog::parse_settings($ver['key'], (string)$dbv['settings'], $mem, $errors);
			if($errors) {
				$this->errors[] = 'Datenbank-Einstellungen ungültig, sie werden ignoriert: '.implode(' ', $errors);
				$user_args = array();
			}
		}
		$user_names = array();
		foreach($user_args as $ua) { $user_names[] = preg_replace('/^--([a-z0-9-]+).*$/', '$1', $ua); }

		$f = dbversions_catalog::features($ver);
		if($engine == 'pgsql') {
			$a = array_merge($a, array(
				'--tmpfs', '/var/run/postgresql:rw,nosuid,nodev,noexec,uid='.$uid.',gid='.$uid.',mode=0700',
				'--shm-size', max(64, intval($mem / 4)).'m',
				'-v', $dir.'/data:'.$f['data_mount'],
				'-e', 'POSTGRES_PASSWORD_FILE=/etc/ispc/root.pw',
				'-e', 'POSTGRES_INITDB_ARGS=--encoding=UTF8 --locale='.($f['scram'] ? 'C.UTF-8' : 'C'),
				'--health-cmd', $f['pg_isready'] ? 'pg_isready -q -U postgres -h 127.0.0.1 -p 5432' : 'psql -q -h /var/run/postgresql -U postgres -c "SELECT 1" postgres',
			));
			// Ältere Images kennen beliebige UIDs nicht (kein nss_wrapper): passwd/group mit der UID der Datenbank
			if(!$f['nss_wrapper']) {
				$a = array_merge($a, array('-v', $dir.'/etc/passwd:/etc/passwd:ro', '-v', $dir.'/etc/group:/etc/group:ro'));
			}
			$args = array('-c', 'hba_file=/etc/ispc/pg_hba.conf', '-c', 'listen_addresses=*');
			if($f['tls']) $args = array_merge($args, array('-c', 'ssl=on', '-c', 'ssl_cert_file=/etc/ispc/tls/cert.pem', '-c', 'ssl_key_file=/etc/ispc/tls/key.pem'));
			$args = array_merge($args, array('-c', 'timezone='.$tz, '-c', 'log_timezone='.$tz));
			if($f['scram']) $args = array_merge($args, array('-c', 'password_encryption=scram-sha-256'));
			foreach($user_args as $ua) {
				if(preg_match('/^--([a-z0-9-]+)=(.*)$/s', $ua, $m)) { $args[] = '-c'; $args[] = str_replace('-', '_', $m[1]).'='.$m[2]; }
			}
		} else {
			$mariadb = $engine == 'mariadb';
			$p = $f['env'];
			$a = array_merge($a, array(
				'--tmpfs', $f['run_dir'].':rw,nosuid,nodev,noexec,uid='.$uid.',gid='.$uid.',mode=0700',
				'-v', $dir.'/data:/var/lib/mysql',
				'-e', $p.'_ROOT_PASSWORD_FILE=/etc/ispc/root.pw',
				'-e', $p.'_ROOT_HOST=localhost',
			));
			if($mariadb && $f['auto_upgrade']) $a = array_merge($a, array('-e', 'MARIADB_AUTO_UPGRADE=1', '-e', 'MARIADB_DISABLE_UPGRADE_BACKUP=1'));
			$a = array_merge($a, array('--health-cmd', $f['bin']['admin'].' ping -h 127.0.0.1 --protocol=TCP --silent'));
			$args = array('--skip-name-resolve', '--tmpdir=/tmp');
			// TLS nur, wenn die Version es brauchbar kann; sonst bieten Server TLS 1.0 an und aktuelle Clients brechen ab
			if($f['tls']) $args = array_merge($args, array('--ssl-cert=/etc/ispc/tls/cert.pem', '--ssl-key=/etc/ispc/tls/key.pem'));
			if($f['socket_arg']) $args[] = '--socket='.$f['run_dir'].'/mysqld.sock';
			// "SSL erzwingen" wirkt über REQUIRE SSL je Benutzer (alle Versionen), siehe sync_my()
			if($f['skip_log_bin']) $args[] = '--skip-log-bin';
			if($f['mysqlx']) $args[] = '--mysqlx=OFF';
			// Benutzer ohne sha2-Hash brauchen mysql_native_password (in 8.4 nur per Schalter)
			$st_native = $this->state_get($id);
			if($f['native_flag'] && ($this->needs_native_password($ctx) || !empty($st_native['need_native']))) $args[] = '--mysql-native-password=ON';
			// Standard-Zeichensatz utf8mb4 (MariaDB und MySQL vor 8.0 haben sonst latin1)
			if(($mariadb || dbversions_catalog::vlt($ver, '8.0')) && !in_array('character-set-server', $user_names)) {
				$args[] = '--character-set-server=utf8mb4';
				if(!in_array('collation-server', $user_names)) $args[] = '--collation-server=utf8mb4_unicode_ci';
			}
			foreach($user_args as $ua) if($ua != '--skip-name-resolve') $args[] = $ua;
		}
		$a = array_merge($a, array('--health-interval', '30s', '--health-timeout', '10s', '--health-retries', '5', '--health-start-period', '600s'));

		$image = $this->image_ref($ver['image']);
		$hash = substr(hash('sha256', json_encode(array($a, $image, $args, 2))), 0, 32);
		$run = array_merge($a, array('--label', 'ispconfig.spec='.$hash, $image), $args);
		return array('hash' => $hash, 'image' => $image, 'run' => $run, 'user_args' => $user_args, 'memory' => $mem);
	}

	public function needs_native_password($ctx) {
		foreach($ctx['users'] as $u) if(empty($u['database_password_sha2'])) return true;
		return false;
	}

	// ------------------------------------------------------------------ Dateien

	/** Verzeichnisse, Root-Passwort, TLS und Zugangsdateien anlegen */
	public function prepare_files($ctx) {
		$id = $ctx['id'];
		$uid = $this->uid($id);
		$base = $this->base_dir();
		if(!is_dir($base)) mkdir($base, 0711, true);
		chmod($base, 0711);
		$dir = $this->db_dir($id);
		if(is_link($dir)) throw new Exception('Symlink im Datenpfad.');
		if(!is_dir($dir)) mkdir($dir, 0700);
		chown($dir, 0); chgrp($dir, 0); chmod($dir, 0700);
		$this->mkdir_owned($dir.'/data', $uid, 0700);
		$this->mkdir_owned($dir.'/tmp', $uid, 0700);
		$this->mkdir_owned($dir.'/etc', $uid, 0500);
		$this->mkdir_owned($dir.'/etc/tls', $uid, 0500);

		// Root-Passwort: nur für den Datenbankprozess und root lesbar
		$pwfile = $dir.'/etc/root.pw';
		if(!is_file($pwfile) || filesize($pwfile) < 20) {
			$pw = rtrim(strtr(base64_encode(random_bytes(30)), '+/', 'Aa'), '=');
			$this->write_owned($pwfile, $pw, $uid, 0400);
		}
		$pw = trim(file_get_contents($pwfile));
		$f = dbversions_catalog::features($ctx['ver']);
		if($ctx['ver']['engine'] != 'pgsql') {
			$sock = $f['run_dir'].'/mysqld.sock';
			$this->write_owned($dir.'/etc/admin.cnf', "[client]\nuser=root\npassword=\"".$pw."\"\nsocket=".$sock."\n", $uid, 0400);
		}

		// TLS-Zertifikat (selbst signiert, 10 Jahre), Name = Hostname des Servers
		if(!is_file($dir.'/etc/tls/cert.pem') || !is_file($dir.'/etc/tls/key.pem')) {
			$this->make_cert($dir.'/etc/tls', $uid);
		}
		if($ctx['ver']['engine'] == 'pgsql') {
			if(!$f['nss_wrapper']) {
				$this->write_owned($dir.'/etc/passwd', "root:x:0:0:root:/root:/bin/sh\npostgres:x:".$uid.":".$uid.":PostgreSQL:/var/lib/postgresql:/bin/sh\n", $uid, 0444);
				$this->write_owned($dir.'/etc/group', "root:x:0:\npostgres:x:".$uid.":\n", $uid, 0444);
			}
			$this->write_pg_hba($ctx);
		}
	}

	private function make_cert($tlsdir, $uid) {
		$host = gethostname() ?: 'localhost';
		$tmp = sys_get_temp_dir().'/dbv-'.bin2hex(random_bytes(6));
		mkdir($tmp, 0700);
		$cnf = "[req]\ndistinguished_name=dn\nx509_extensions=ext\nprompt=no\n[dn]\nCN=".$host."\n[ext]\nsubjectAltName=DNS:".$host.",DNS:localhost,IP:127.0.0.1\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n";
		file_put_contents($tmp.'/req.cnf', $cnf);
		// Schlüssel im PKCS#1-Format: das verstehen auch alte Server (MySQL 5.5 mit yaSSL)
		list($rc, , $err) = $this->run(array('openssl', 'genrsa', '-traditional', '-out', $tmp.'/key.pem', '2048'), null, null, 60);
		if($rc != 0) list($rc, , $err) = $this->run(array('openssl', 'genrsa', '-out', $tmp.'/key.pem', '2048'), null, null, 60);
		if($rc == 0) list($rc, , $err) = $this->run(array('openssl', 'req', '-x509', '-key', $tmp.'/key.pem', '-days', '3650',
			'-out', $tmp.'/cert.pem', '-config', $tmp.'/req.cnf'), null, null, 60);
		if($rc != 0) { $this->run(array('rm', '-rf', $tmp)); throw new Exception('TLS-Zertifikat konnte nicht erzeugt werden: '.$err); }
		$this->write_owned($tlsdir.'/key.pem', file_get_contents($tmp.'/key.pem'), $uid, 0600);
		$this->write_owned($tlsdir.'/cert.pem', file_get_contents($tmp.'/cert.pem'), $uid, 0644);
		$this->run(array('rm', '-rf', $tmp));
	}

	/** pg_hba.conf: Socket im Container ohne Passwort (nur für die Verwaltung), sonst SCRAM je Benutzer und Host */
	public function write_pg_hba($ctx) {
		$dir = $this->db_dir($ctx['id']);
		$ssl = $ctx['dbv']['ssl_enforce'] == 'y' && dbversions_catalog::features($ctx['ver'])['tls'];
		$type = $ssl ? 'hostssl' : 'host';
		$q = function($s) { return '"'.str_replace('"', '""', $s).'"'; };
		$lines = array("# Von ISPConfig (dbversions) erzeugt – Änderungen werden überschrieben", "local all all trust");
		$dbname = $q($ctx['db']['database_name']);
		foreach($this->allowed_hosts($ctx) as $h) {
			if($h == '%') $net = '0.0.0.0/0';
			elseif(strpos($h, '/') !== false) $net = $h;
			elseif(preg_match('/^([0-9.]+)\.%$/', $h, $m)) { $parts = explode('.', $m[1]); $bits = count($parts) * 8; $net = implode('.', array_pad($parts, 4, '0')).'/'.$bits; }
			else $net = $h.'/32';
			foreach($ctx['users'] as $u) $lines[] = $type.' '.$dbname.' '.$q($u['database_user']).' '.$net.' '.(dbversions_catalog::features($ctx['ver'])['scram'] ? 'scram-sha-256' : 'md5');
		}
		if($ssl) $lines[] = 'hostnossl all all 0.0.0.0/0 reject';
		$content = implode("\n", $lines)."\n";
		$file = $dir.'/etc/pg_hba.conf';
		$changed = !is_file($file) || file_get_contents($file) !== $content;
		if($changed) $this->write_owned($file, $content, $this->uid($ctx['id']), 0400);
		return $changed;
	}

	// ------------------------------------------------------------------ Anwenden

	/**
	 * Container anlegen/neu erstellen/starten und Benutzer abgleichen.
	 * $opts: force_recreate, wait (Sekunden auf Bereitschaft warten), no_backup
	 */
	public function apply($database_id, array $opts = array()) {
		global $app;
		$this->errors = array();
		$ctx = $this->context($database_id);
		if(!$ctx) return $this->remove($database_id, false);
		$id = $ctx['id'];
		if($ctx['db']['server_id'] != $this->server['server_id']) return true;

		if($ctx['db']['active'] != 'y') {
			$st = $this->inspect($id);
			if($st['running']) $this->docker(array('stop', '-t', '120', $this->cname($id)), null, null, 180);
			$this->set_status($id, array('state' => 'inactive', 'pending' => ''));
			return true;
		}

		$this->prepare_files($ctx);
		$this->ensure_network();
		$state = $this->state_get($id);
		$bad = isset($state['bad_settings']) && $state['bad_settings'] !== '' && $state['bad_settings'] === md5((string)$ctx['dbv']['settings']);
		$no_settings = !empty($opts['no_settings']) || $bad;
		if(!$bad && !empty($state['bad_settings'])) $this->state_set($id, array('bad_settings' => ''));
		$spec = $this->spec($ctx, !$no_settings);
		$this->ensure_image($spec['image']);
		$st = $this->inspect($id);
		$first = !$st['exists'] && !is_file($this->db_dir($id).'/data/.dbv_initialized');

		if($st['exists'] && $st['spec'] === $spec['hash'] && empty($opts['force_recreate'])) {
			if(!$st['running']) $this->docker(array('start', $this->cname($id)), null, null, 120);
		} else {
			// Versionswechsel (Upgrade): vorher sichern
			$old_type = isset($state['type']) ? $state['type'] : '';
			if($st['exists'] && $old_type && $old_type != $ctx['ver']['key'] && empty($opts['no_backup'])) {
				$this->log('Upgrade '.$old_type.' -> '.$ctx['ver']['key'].' für Datenbank '.$id.', Backup vorab', DBV_LOG_INFO);
				$b = $this->backup($id, 'upgrade', $old_type);
				if(!$b) throw new Exception('Upgrade abgebrochen: Backup vor dem Upgrade fehlgeschlagen. '.implode(' ', $this->errors));
				$old_ver = dbversions_catalog::get($old_type);
				if($old_ver && $old_ver['engine'] == 'mysql' && dbversions_catalog::features($old_ver)['sha2']) {
					$old_ctx = $ctx; $old_ver['key'] = $old_type; $old_ctx['ver'] = $old_ver;
					$this->root_to_sha2($old_ctx);
				}
			}
			// Einstellungen bei MySQL vorab prüfen, damit ein Tippfehler die laufende Datenbank nicht stoppt
			if($st['exists'] && $spec['user_args'] && !$no_settings) {
				$err = $ctx['ver']['engine'] == 'pgsql' ? $this->validate_pg_args($ctx, $spec) : $this->validate_my_args($ctx, $spec);
				if($err !== '') {
					$this->errors[] = 'Datenbank-Einstellungen nicht übernommen: '.$err;
					$this->state_set($id, array('bad_settings' => md5((string)$ctx['dbv']['settings'])));
					$no_settings = true;
					$spec = $this->spec($ctx, false);
					$this->set_status($id, array('last_error' => implode("\n", $this->errors)));
					if($st['spec'] === $spec['hash'] && $st['running']) return false;
				}
			}
			if($st['exists']) {
				$this->docker(array('stop', '-t', '120', $this->cname($id)), null, null, 180);
				$this->docker(array('rm', '-f', $this->cname($id)), null, null, 60);
			}
			list($rc, $out, $err) = $this->docker($spec['run'], null, null, 120);
			if($rc != 0) {
				$this->docker(array('rm', '-f', $this->cname($id)), null, null, 60);
				throw new Exception('Container konnte nicht gestartet werden: '.trim($err));
			}
			$old_type = isset($state['type']) ? $state['type'] : '';
			$f = dbversions_catalog::features($ctx['ver']);
			$needs_upgrade = $old_type && $old_type != $ctx['ver']['key'] && $ctx['ver']['engine'] != 'pgsql' && !$f['auto_upgrade'];
			$this->state_set($id, array(
				'spec' => $spec['hash'], 'type' => $ctx['ver']['key'], 'verify_until' => time() + 300,
				'run_upgrade' => $needs_upgrade ? 1 : (isset($state['run_upgrade']) ? $state['run_upgrade'] : 0),
				'prev_settings' => isset($state['good_settings']) ? $state['good_settings'] : '',
				'synced' => '', 'created' => isset($state['created']) ? $state['created'] : time(),
			));
			$this->log('Container '.$this->cname($id).' erstellt ('.$ctx['ver']['key'].', spec '.$spec['hash'].')', DBV_LOG_INFO);
		}
		$this->firewall();

		$wait = isset($opts['wait']) ? $opts['wait'] : ($first ? 90 : 30);
		if($this->wait_ready($ctx, $wait)) {
			if($first) touch($this->db_dir($id).'/data/.dbv_initialized');
			$this->run_upgrade_tool($ctx);
			$this->sync($ctx, true);
		} else {
			$this->set_status($id, array('pending' => 'sync'));
		}
		$upd = array('applied_settings' => implode("\n", $spec['user_args']));
		if(!$no_settings || $this->errors) $upd['last_error'] = $this->errors ? implode("\n", $this->errors) : '';
		$this->set_status($id, $upd);
		return true;
	}

	/**
	 * Nach einem Versionswechsel bei Versionen, die das Datenverzeichnis nicht selbst aktualisieren
	 * (MySQL vor 8.0.16, MariaDB vor 10.4): mysql_upgrade ausführen und neu starten.
	 */
	public function run_upgrade_tool($ctx) {
		$state = $this->state_get($ctx['id']);
		if(empty($state['run_upgrade'])) return;
		$f = dbversions_catalog::features($ctx['ver']);
		list($rc, $out, $err) = $this->docker(array('exec', $this->cname($ctx['id']), $f['bin']['upgrade'], '--defaults-extra-file=/etc/ispc/admin.cnf'), null, null, 1800);
		$this->state_set($ctx['id'], array('run_upgrade' => 0));
		if($rc != 0) {
			$this->errors[] = 'Upgrade der Systemtabellen ('.$f['bin']['upgrade'].') meldet: '.self::error_summary($err."\n".$out);
			return;
		}
		$this->log('Systemtabellen von Datenbank '.$ctx['id'].' aktualisiert ('.$f['bin']['upgrade'].')', DBV_LOG_INFO);
		$this->docker(array('restart', '-t', '120', $this->cname($ctx['id'])), null, null, 240);
		$this->wait_ready($ctx, 90);
	}

	/** MySQL/MariaDB: Konfiguration ohne Start prüfen (mysqld --validate-config, sonst --verbose --help) */
	private function validate_my_args($ctx, $spec) {
		$f = dbversions_catalog::features($ctx['ver']);
		$args = array('run', '--rm', '--network', 'none', '--user', $this->uid($ctx['id']).':'.$this->uid($ctx['id']), '--cap-drop', 'ALL',
			'--entrypoint', $f['bin']['server'], $spec['image']);
		$args = array_merge($args, $f['validate_config'] ? array('--validate-config', '--log-error-verbosity=1') : array('--no-defaults', '--verbose', '--help'));
		foreach($spec['user_args'] as $ua) $args[] = $ua;
		list($rc, $out, $err) = $this->docker($args, null, null, 120);
		if($rc == 0) return '';
		return self::error_summary($err."\n".($f['validate_config'] ? $out : ''));
	}

	/** PostgreSQL: Einstellungen mit "postgres -C" gegen das (schreibgeschützt eingebundene) Datenverzeichnis prüfen */
	private function validate_pg_args($ctx, $spec) {
		$f = dbversions_catalog::features($ctx['ver']);
		if(!$f['config_check']) return '';
		$dir = $this->db_dir($ctx['id']);
		$sub = $f['data_sub'] !== '' ? $f['data_sub'].'/' : '';
		if(!is_file($dir.'/data/'.$sub.'PG_VERSION')) return '';
		$uid = $this->uid($ctx['id']);
		$args = array('run', '--rm', '--network', 'none', '--user', $uid.':'.$uid, '--cap-drop', 'ALL',
			'-v', $dir.'/data:'.$f['data_mount'].':ro');
		if(!$f['nss_wrapper']) $args = array_merge($args, array('-v', $dir.'/etc/passwd:/etc/passwd:ro', '-v', $dir.'/etc/group:/etc/group:ro'));
		$args = array_merge($args, array('--entrypoint', 'postgres', $spec['image'], '-D', rtrim($f['data_mount'].'/'.$f['data_sub'], '/'), '-C', 'max_connections'));
		foreach($spec['user_args'] as $ua) {
			if(preg_match('/^--([a-z0-9-]+)=(.*)$/s', $ua, $m)) { $args[] = '-c'; $args[] = str_replace('-', '_', $m[1]).'='.$m[2]; }
		}
		list($rc, $out, $err) = $this->docker($args, null, null, 120);
		return $rc == 0 ? '' : self::error_summary($err);
	}

	/** Nur die Fehlerzeilen der mysql/psql-Ausgabe (ohne wiederholte Statements) */
	public static function sql_error($err) {
		$out = array();
		foreach(preg_split('/\n/', (string)$err) as $l) if(preg_match('/^(ERROR|FATAL|psql:)/', trim($l))) $out[] = trim($l);
		return $out ? implode(' ', array_slice($out, 0, 3)) : trim(mb_substr((string)$err, 0, 500));
	}

	/** Die aussagekräftigen Fehlerzeilen aus einer MySQL/MariaDB/PostgreSQL-Ausgabe */
	public static function error_summary($text) {
		$msg = array();
		foreach(preg_split('/\n/', $text) as $l) {
			$l = trim($l);
			if($l === '' || stripos($l, 'max_open_files') !== false || stripos($l, '[Entrypoint]') !== false || stripos($l, 'command was:') === 0) continue;
			if(preg_match('/\[ERROR\]|^(mysqld|mariadbd|postgres):|FATAL|ERROR:|unknown variable|unknown option|invalid value/i', $l)) {
				$l = preg_replace('/^\[ERROR\]\s*/', '', $l);
				$l = preg_replace('/^\S+\s+\d+\s+\[ERROR\]\s*(\[[^\]]+\]\s*)*/', '', $l);
				$l = preg_replace('/^\d{4}-\d\d-\d\d[ T][\d:.+Z-]+\s+(\S+\s+)?(\[\d+\]\s+)?/', '', $l);
				$l = preg_replace('/^[\d:.]+\s+[A-Z]{2,5}\s+(\[\d+\]\s+)?/', '', $l);
				$l = preg_replace('/^(\d+\s+)?(\[[A-Za-z]+\]\s*)+/', '', $l);
				if(!in_array($l, $msg)) $msg[] = $l;
			}
		}
		return $msg ? implode(' ', array_slice($msg, 0, 4)) : trim(mb_substr($text, -500));
	}

	/** Wartet, bis die Datenbank Verbindungen annimmt */
	public function wait_ready($ctx, $seconds) {
		$end = time() + $seconds;
		do {
			$st = $this->inspect($ctx['id']);
			if(!$st['exists']) return false;
			if($st['running'] && $this->ping($ctx)) return true;
			if(!$st['running'] && $st['status'] == 'exited' && time() > $end - $seconds + 15) return false;
			sleep(2);
		} while(time() < $end);
		return false;
	}

	/**
	 * Bereit = der eigentliche Server nimmt TCP-Verbindungen an (der temporäre Server des Entrypoints
	 * bei Initialisierung/Upgrade lauscht nur auf dem Socket) und SQL funktioniert.
	 */
	public function ping($ctx) {
		$c = $this->cname($ctx['id']);
		$f = dbversions_catalog::features($ctx['ver']);
		if($ctx['ver']['engine'] == 'pgsql') {
			if($f['pg_isready']) {
				list($rc) = $this->docker(array('exec', $c, 'pg_isready', '-q', '-h', '127.0.0.1', '-p', '5432', '-U', 'postgres'), null, null, 20);
				if($rc != 0) return false;
			} else {
				// ohne pg_isready: der eigentliche Server lauscht auf TCP, der temporäre nicht
				list($rc, $out) = $this->docker(array('exec', $c, 'psql', '-h', '127.0.0.1', '-U', 'nobody_dbv', '-d', 'postgres', '-tAc', 'SELECT 1'), null, null, 20);
				if(stripos($out, 'could not connect') !== false) return false;
			}
			list($rc, $out) = $this->docker(array('exec', $c, 'psql', '-h', '/var/run/postgresql', '-U', 'postgres', '-d', 'postgres', '-tAc', 'SELECT 1'), null, null, 20);
			return $rc == 0 && trim($out) == '1';
		}
		list($rc) = $this->docker(array('exec', $c, $f['bin']['admin'], 'ping', '-h', '127.0.0.1', '--protocol=TCP', '--silent'), null, null, 20);
		if($rc != 0) return false;
		list($rc, $out) = $this->sql($ctx, 'SELECT 1', 20);
		return $rc == 0 && trim($out) == '1';
	}

	/** SQL als Administrator im Container ausführen (über den Socket im Container) */
	public function sql($ctx, $sql, $timeout = 120, $database = null) {
		$c = $this->cname($ctx['id']);
		if($ctx['ver']['engine'] == 'pgsql') {
			// Verwaltung auch bei schreibgeschützter Datenbank (Quota überschritten)
			$cmd = array('exec', '-i', '-e', 'PGOPTIONS=-c default_transaction_read_only=off', $c, 'psql', '-X', '-q', '-v', 'ON_ERROR_STOP=1', '-h', '/var/run/postgresql', '-U', 'postgres', '-d', $database ?: 'postgres', '-tA');
		} else {
			$f = dbversions_catalog::features($ctx['ver']);
			$cmd = array('exec', '-i', $c, $f['bin']['client'], '--defaults-extra-file=/etc/ispc/admin.cnf', '--batch', '--skip-column-names');
			if($database) $cmd[] = $database;
		}
		return $this->docker($cmd, $sql, null, $timeout);
	}

	// ------------------------------------------------------------------ Benutzer und Rechte

	private function my_q($s) { return "'".str_replace(array('\\', "'"), array('\\\\', "\\'"), $s)."'"; }
	private function my_id($s) { return '`'.str_replace('`', '``', $s).'`'; }
	private function pg_id($s) { return '"'.str_replace('"', '""', $s).'"'; }
	private function pg_lit($s) { return "'".str_replace("'", "''", $s)."'"; }

	/** Gewünschter Zustand als Hash (Benutzer, Passwörter, Hosts, Quota-Status) */
	public function sync_hash($ctx) {
		global $app;
		$q = $app->dbmaster->queryOneRecord("SELECT quota_exceeded FROM dbversions_status WHERE database_id = ?", $ctx['id']);
		$parts = array($ctx['db']['database_name'], $ctx['db']['database_charset'], $this->allowed_hosts($ctx), $ctx['dbv']['ssl_enforce'], $q ? $q['quota_exceeded'] : 'n');
		foreach($ctx['users'] as $m => $u) $parts[] = array($m, $u['database_user'], $u['database_password'], $u['database_password_sha2'], $u['database_password_postgres'], isset($u['pg_md5']) ? $u['pg_md5'] : '');
		return substr(hash('sha256', json_encode($parts)), 0, 32);
	}

	/** Datenbank, Benutzer und Rechte abgleichen */
	public function sync($ctx, $force = false) {
		global $app;
		$hash = $this->sync_hash($ctx);
		$state = $this->state_get($ctx['id']);
		if(!$force && isset($state['synced']) && $state['synced'] === $hash) return true;
		$q = $app->dbmaster->queryOneRecord("SELECT quota_exceeded FROM dbversions_status WHERE database_id = ?", $ctx['id']);
		$quota = $q && $q['quota_exceeded'] == 'y';
		try {
			if($ctx['ver']['engine'] == 'pgsql') $this->sync_pg($ctx, $quota);
			else $this->sync_my($ctx, $quota);
			$this->state_set($ctx['id'], array('synced' => $hash));
			$upd = array('pending' => '');
			$cur = $app->dbmaster->queryOneRecord("SELECT last_error FROM dbversions_status WHERE database_id = ?", $ctx['id']);
			if($cur && strpos((string)$cur['last_error'], 'Abgleich: ') === 0) $upd['last_error'] = '';
			$this->set_status($ctx['id'], $upd);
			return true;
		} catch(Exception $e) {
			if(stripos($e->getMessage(), "'mysql_native_password' is not loaded") !== false && dbversions_catalog::features($ctx['ver'])['native_flag']) {
				// root bzw. Benutzer noch mit mysql_native_password (aus 5.x übernommen): einmal mit Plugin starten, dann umstellen
				$this->state_set($ctx['id'], array('need_native' => 1));
			}
			$this->errors[] = 'Abgleich: '.$e->getMessage();
			$this->set_status($ctx['id'], array('pending' => 'sync', 'last_error' => 'Abgleich: '.$e->getMessage()));
			$this->log('Abgleich Datenbank '.$ctx['id'].' fehlgeschlagen: '.$e->getMessage(), LOGLEVEL_WARN);
			return false;
		}
	}

	private function sync_my($ctx, $quota) {
		$ver = $ctx['ver'];
		$f = dbversions_catalog::features($ver);
		$mariadb = $ver['engine'] == 'mariadb';
		$dbn = $ctx['db']['database_name'];
		$cs = $ctx['db']['database_charset'];
		$ssl = $ctx['dbv']['ssl_enforce'] == 'y' && $f['tls'];
		$require = $ssl ? 'REQUIRE SSL' : 'REQUIRE NONE';
		$s = array();
		$s[] = 'CREATE DATABASE IF NOT EXISTS '.$this->my_id($dbn).(in_array($cs, array('latin1', 'utf8', 'utf8mb4')) ? ' CHARACTER SET '.$cs : '').';';
		$hosts = $this->allowed_hosts($ctx);
		$want = array();
		foreach($ctx['users'] as $mode => $u) {
			$name = $u['database_user'];
			if(in_array(strtolower($name), array('root', 'mysql', 'mariadb.sys', 'healthcheck', 'mysql.sys', 'mysql.session', 'mysql.infoschema', 'debian-sys-maint'))) throw new Exception('Benutzername '.$name.' ist nicht erlaubt.');
			$native = preg_match('/^\*[0-9A-F]{40}$/', (string)$u['database_password']) ? $u['database_password'] : '';
			// Passwort-Klausel je nach Version
			if($f['sha2'] && !empty($u['database_password_sha2'])) {
				$ident = "IDENTIFIED WITH caching_sha2_password AS 0x".bin2hex($u['database_password_sha2']);
			} elseif($native !== '' && $f['native']) {
				$ident = $mariadb || !$f['alter_user'] ? "IDENTIFIED BY PASSWORD ".$this->my_q($native) : "IDENTIFIED WITH mysql_native_password AS ".$this->my_q($native);
			} elseif(!$f['native']) {
				throw new Exception('Benutzer '.$name.' hat kein Passwort im Format caching_sha2_password (nötig ab MySQL 9). Bitte das Passwort des Datenbank-Benutzers einmal neu setzen.');
			} else {
				throw new Exception('Benutzer '.$name.' hat kein gültiges Passwort. Bitte das Passwort des Datenbank-Benutzers neu setzen.');
			}
			if($mode == 'ro') $grants = 'SELECT';
			elseif($quota) $grants = 'SELECT, DELETE, ALTER, DROP';
			else $grants = 'ALL PRIVILEGES';
			foreach($hosts as $h) {
				$want[strtolower($name.'@'.$h)] = true;
				$acct = $this->my_q($name).'@'.$this->my_q($h);
				if($f['alter_user']) {
					$s[] = 'CREATE USER IF NOT EXISTS '.$acct.' '.$ident.';';
					$s[] = 'ALTER USER '.$acct.' '.$ident.' '.$require.';';
				} else {
					// MySQL < 5.7, MariaDB < 10.2: GRANT legt den Benutzer an und setzt Passwort und TLS-Pflicht
					$s[] = 'GRANT USAGE ON *.* TO '.$acct.' '.$ident.' '.$require.';';
				}
				$s[] = 'REVOKE ALL PRIVILEGES, GRANT OPTION FROM '.$acct.';';
				$s[] = 'GRANT '.$grants.' ON '.$this->my_id(str_replace(array('_', '%'), array('\\_', '\\%'), $dbn)).'.* TO '.$acct.';';
			}
		}
		$s[] = 'FLUSH PRIVILEGES;';
		list($rc, $out, $err) = $this->sql($ctx, implode("\n", $s));
		if($rc != 0) throw new Exception('SQL-Fehler: '.self::sql_error($err));
		if($f['sha2']) $this->root_to_sha2($ctx);
		// Nicht mehr zugewiesene Benutzer entfernen; root nur lokal
		list($rc, $out) = $this->sql($ctx, "SELECT CONCAT(user, '|', host) FROM mysql.user WHERE user NOT IN ('mysql.sys','mysql.session','mysql.infoschema','mariadb.sys','healthcheck','','PUBLIC')");
		if($rc == 0) {
			$drop = array();
			foreach(preg_split('/\n/', trim($out)) as $l) {
				if($l === '') continue;
				// --batch maskiert Tabulatoren, daher "|" als Trenner (kommt in Benutzer- und Hostnamen nicht vor)
				list($u, $h) = array_pad(explode('|', $l, 2), 2, '');
				if($u === 'root') {
					if(in_array($h, array('localhost', '127.0.0.1', '::1'), true)) continue;
				} elseif(isset($want[strtolower($u.'@'.$h)])) {
					continue;
				}
				$drop[] = 'DROP USER '.($f['drop_if_exists'] ? 'IF EXISTS ' : '').$this->my_q($u).'@'.$this->my_q($h).';';
			}
			if($drop) $this->sql($ctx, implode("\n", $drop));
		}
		// anonyme Benutzer alter Versionen entfernen
		if(!$f['alter_user']) $this->sql($ctx, "DELETE FROM mysql.user WHERE user = '';\nFLUSH PRIVILEGES;");
	}

	/**
	 * Aus MySQL 5.x übernommene Datenverzeichnisse haben root mit mysql_native_password. Ab 8.4 ist das
	 * Plugin aus (ab 9.0 entfernt): root vorher auf caching_sha2_password umstellen.
	 */
	public function root_to_sha2($ctx) {
		list($rc, $out) = $this->sql($ctx, "SELECT plugin FROM mysql.user WHERE user = 'root' AND host = 'localhost'");
		if($rc != 0 || trim($out) === '' || trim($out) === 'caching_sha2_password') {
			if($rc == 0 && trim($out) === 'caching_sha2_password' && !empty($this->state_get($ctx['id'])['need_native'])) $this->state_set($ctx['id'], array('need_native' => 0));
			return;
		}
		$pw = trim(file_get_contents($this->db_dir($ctx['id']).'/etc/root.pw'));
		list($rc, , $err) = $this->sql($ctx, "ALTER USER 'root'@'localhost' IDENTIFIED WITH caching_sha2_password BY ".$this->my_q($pw).";");
		if($rc == 0) {
			$this->log('root von Datenbank '.$ctx['id'].' auf caching_sha2_password umgestellt', DBV_LOG_INFO);
			$this->state_set($ctx['id'], array('need_native' => 0));
		} else {
			$this->errors[] = 'root konnte nicht auf caching_sha2_password umgestellt werden: '.self::sql_error($err);
		}
	}

	private function sync_pg($ctx, $quota) {
		$f = dbversions_catalog::features($ctx['ver']);
		$dbn = $ctx['db']['database_name'];
		if(empty($ctx['users']['rw'])) throw new Exception('Kein Datenbank-Benutzer zugewiesen.');
		$s = array();
		foreach($ctx['users'] as $mode => $u) {
			$name = $u['database_user'];
			if(in_array(strtolower($name), array('postgres', 'root')) || stripos($name, 'pg_') === 0) throw new Exception('Benutzername '.$name.' ist nicht erlaubt.');
			if($f['scram']) {
				if(strpos((string)$u['database_password_postgres'], 'SCRAM-SHA-256$') !== 0) throw new Exception('Benutzer '.$name.' hat kein PostgreSQL-Passwort (SCRAM). Bitte das Passwort des Datenbank-Benutzers einmal neu setzen.');
				$pwhash = $u['database_password_postgres'];
			} else {
				// PostgreSQL < 10 kennt nur md5 (md5(passwort + benutzer)), von der Extension beim Speichern des Benutzers erzeugt
				if(!preg_match('/^md5[0-9a-f]{32}$/', (string)$u['pg_md5'])) throw new Exception('Benutzer '.$name.' hat kein Passwort für PostgreSQL '.$ctx['ver']['version'].' (md5). Bitte das Passwort des Datenbank-Benutzers im Panel einmal neu setzen.');
				$pwhash = $u['pg_md5'];
			}
			$s[] = "DO \$dbv\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = ".$this->pg_lit($name).") THEN CREATE ROLE ".$this->pg_id($name)." LOGIN; END IF; END \$dbv\$;";
			$s[] = "ALTER ROLE ".$this->pg_id($name)." LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD ".$this->pg_lit($pwhash).";";
		}
		$owner = $ctx['users']['rw']['database_user'];
		// CREATE DATABASE geht nicht in einem DO-Block; vorher prüfen (alle Versionen, ohne \gexec)
		list($rc, $out) = $this->sql($ctx, "SELECT 1 FROM pg_database WHERE datname = ".$this->pg_lit($dbn));
		if($rc == 0 && trim($out) !== '1') {
			$pre = implode("\n", $s);
			list($rc, , $err) = $this->sql($ctx, $pre);
			if($rc != 0) throw new Exception('SQL-Fehler: '.self::sql_error($err));
			list($rc, , $err) = $this->sql($ctx, "CREATE DATABASE ".$this->pg_id($dbn)." OWNER ".$this->pg_id($owner)." ENCODING 'UTF8' TEMPLATE template0;");
			if($rc != 0) throw new Exception('SQL-Fehler: '.self::sql_error($err));
		}
		$s[] = "ALTER DATABASE ".$this->pg_id($dbn)." OWNER TO ".$this->pg_id($owner).";";
		$s[] = "REVOKE ALL ON DATABASE ".$this->pg_id($dbn)." FROM PUBLIC;";
		$s[] = "GRANT CONNECT, TEMPORARY ON DATABASE ".$this->pg_id($dbn)." TO ".$this->pg_id($owner).";";
		if(isset($ctx['users']['ro'])) $s[] = "GRANT CONNECT ON DATABASE ".$this->pg_id($dbn)." TO ".$this->pg_id($ctx['users']['ro']['database_user']).";";
		$s[] = $quota ? "ALTER DATABASE ".$this->pg_id($dbn)." SET default_transaction_read_only = on;" : "ALTER DATABASE ".$this->pg_id($dbn)." RESET default_transaction_read_only;";
		list($rc, $out, $err) = $this->sql($ctx, implode("\n", $s));
		if($rc != 0) throw new Exception('SQL-Fehler: '.self::sql_error($err));

		// In der Datenbank: Schema-Rechte, Nur-Lesen-Benutzer
		$d = array("ALTER SCHEMA public OWNER TO ".$this->pg_id($owner).";");
		if(isset($ctx['users']['ro'])) {
			$ro = $this->pg_id($ctx['users']['ro']['database_user']);
			$d[] = "GRANT USAGE ON SCHEMA public TO ".$ro.";";
			$d[] = "GRANT SELECT ON ALL TABLES IN SCHEMA public TO ".$ro.";";
			$d[] = "GRANT SELECT ON ALL SEQUENCES IN SCHEMA public TO ".$ro.";";
			$d[] = "ALTER DEFAULT PRIVILEGES FOR ROLE ".$this->pg_id($owner)." IN SCHEMA public GRANT SELECT ON TABLES TO ".$ro.";";
			$d[] = "ALTER DEFAULT PRIVILEGES FOR ROLE ".$this->pg_id($owner)." IN SCHEMA public GRANT SELECT ON SEQUENCES TO ".$ro.";";
		}
		list($rc, $out, $err) = $this->sql($ctx, implode("\n", $d), 120, $dbn);
		if($rc != 0) throw new Exception('SQL-Fehler: '.self::sql_error($err));

		// Nicht mehr zugewiesene Rollen entfernen (Objekte gehen an den Eigentümer)
		$keep = array();
		foreach($ctx['users'] as $u) $keep[] = $u['database_user'];
		list($rc, $out) = $this->sql($ctx, "SELECT rolname FROM pg_roles WHERE NOT rolsuper AND rolname !~ '^pg_' AND rolname <> 'postgres'");
		if($rc == 0) {
			foreach(preg_split('/\n/', trim($out)) as $r) {
				$r = trim($r);
				if($r === '' || in_array($r, $keep, true)) continue;
				$this->sql($ctx, "REASSIGN OWNED BY ".$this->pg_id($r)." TO ".$this->pg_id($owner).";\nDROP OWNED BY ".$this->pg_id($r).";", 120, $dbn);
				$this->sql($ctx, "DROP OWNED BY ".$this->pg_id($r).";\nDROP ROLE IF EXISTS ".$this->pg_id($r).";");
			}
		}
		if($this->write_pg_hba($ctx)) $this->sql($ctx, 'SELECT pg_reload_conf();');
	}

	// ------------------------------------------------------------------ Entfernen

	/** Container entfernen, bei $purge auch die Daten */
	public function remove($database_id, $purge = true) {
		global $app;
		$id = intval($database_id);
		if($id <= 0) return false;
		$this->docker(array('stop', '-t', '60', $this->cname($id)), null, null, 120);
		$this->docker(array('rm', '-f', $this->cname($id)), null, null, 60);
		if($purge) {
			$dir = $this->db_dir($id);
			$real = realpath($dir);
			if($real && strpos($real, realpath($this->base_dir()).'/db') === 0 && basename($real) === 'db'.$id) {
				$this->run(array('rm', '-rf', '--one-file-system', $real), null, null, 600);
				$this->log('Daten von Datenbank '.$id.' gelöscht', DBV_LOG_INFO);
			}
			$app->dbmaster->query("DELETE FROM dbversions_status WHERE database_id = ? AND server_id = ?", $id, $this->server['server_id']);
			$app->dbmaster->query("DELETE FROM dbversions_backup WHERE database_id = ? AND server_id = ?", $id, $this->server['server_id']);
		}
		$this->firewall();
		return true;
	}

	// ------------------------------------------------------------------ Status

	public function set_status($id, array $values) {
		global $app;
		$id = intval($id);
		$exists = $app->dbmaster->queryOneRecord("SELECT database_id FROM dbversions_status WHERE database_id = ?", $id);
		$values['updated'] = time();
		if(!$exists) {
			$app->dbmaster->query("INSERT INTO dbversions_status (database_id, server_id, updated) VALUES (?, ?, ?)", $id, $this->server['server_id'], time());
		}
		$sets = array();
		$params = array();
		foreach($values as $k => $v) { $sets[] = '`'.preg_replace('/[^a-z_]/', '', $k).'` = ?'; $params[] = $v; }
		$params[] = $id;
		$app->dbmaster->query("UPDATE dbversions_status SET ".implode(', ', $sets)." WHERE database_id = ?", ...$params);
	}

	public function logs($id, $lines = 60) {
		list($rc, $out, $err) = $this->docker(array('logs', '--tail', (string)intval($lines), '--timestamps', $this->cname($id)), null, null, 30);
		$text = $out.$err;
		// Zeilen nach Zeitstempel sortieren (stdout und stderr getrennt)
		$l = preg_split('/\n/', trim($text));
		sort($l);
		$text = implode("\n", array_slice($l, -$lines));
		return mb_substr($text, -60000);
	}

	public function size($ctx) {
		if($ctx['ver']['engine'] == 'pgsql') {
			// Wie bei MySQL nur Tabellen und Indizes zählen (eine leere PostgreSQL-Datenbank belegt schon ~7 MB Katalog)
			list($rc, $out) = $this->sql($ctx, "SELECT COALESCE(SUM(pg_total_relation_size(c.oid)), 0) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'm') AND n.nspname NOT IN ('pg_catalog', 'information_schema') AND n.nspname !~ '^pg_toast'", 60, $ctx['db']['database_name']);
		} else {
			list($rc, $out) = $this->sql($ctx, "SELECT IFNULL(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = ".$this->my_q($ctx['db']['database_name']), 60);
		}
		return $rc == 0 ? (float)trim($out) : null;
	}

	public function version_full($ctx) {
		list($rc, $out) = $this->sql($ctx, $ctx['ver']['engine'] == 'pgsql' ? 'SHOW server_version' : 'SELECT VERSION()', 30);
		return $rc == 0 ? trim(preg_replace('/\s.*$/s', '', trim($out))) : '';
	}

	// ------------------------------------------------------------------ Backup / Restore

	/** Dump der Datenbank nach <backup_dir>/db<ID>/ (gzip). Liefert backup_id oder false. */
	public function backup($database_id, $kind = 'manual', $type_override = '') {
		global $app;
		$ctx = $this->context($database_id);
		if(!$ctx) { $this->errors[] = 'Keine Container-Datenbank.'; return false; }
		if($type_override && dbversions_catalog::get($type_override)) {
			$ctx['ver'] = dbversions_catalog::get($type_override);
			$ctx['ver']['key'] = $type_override;
		}
		$id = $ctx['id'];
		$st = $this->inspect($id);
		if(!$st['running'] || !$this->ping($ctx)) { $this->errors[] = 'Die Datenbank läuft nicht, Backup nicht möglich.'; return false; }
		$dir = $this->backup_dir($id);
		if(!is_dir($this->backup_base())) mkdir($this->backup_base(), 0700, true);
		if(!is_dir($dir)) mkdir($dir, 0700, true);
		chmod($dir, 0700);
		$pg = $ctx['ver']['engine'] == 'pgsql';
		$name = preg_replace('/[^a-zA-Z0-9_]/', '_', $ctx['db']['database_name']).'_'.date('Y-m-d_H-i-s').'_'.$kind.($pg ? '.pgdump' : '.sql.gz');
		$file = $dir.'/'.$name;
		$fh = fopen($file.'.part', 'w');
		chmod($file.'.part', 0600);
		$c = $this->cname($id);
		if($pg) {
			$cmd = array('exec', $c, 'pg_dump', '-h', '/var/run/postgresql', '-U', 'postgres', '-Fc', '-Z', '6', '--no-owner', '--no-privileges', $ctx['db']['database_name']);
			list($rc, , $err) = $this->docker($cmd, null, $fh, 7200);
		} else {
			$f = dbversions_catalog::features($ctx['ver']);
			$bin = $f['bin']['dump'];
			$extra = $ctx['ver']['engine'] == 'mysql' ? array('--no-tablespaces') : array();
			if($f['gtid_purged']) $extra[] = '--set-gtid-purged=OFF';
			$cmd = array_merge(array($this->docker_bin(), 'exec', $c, 'sh', '-c',
				'{ '.$bin.' --defaults-extra-file=/etc/ispc/admin.cnf --single-transaction --quick --routines --triggers --events --hex-blob '.implode(' ', $extra).' "$0" || echo DBV_DUMP_FAILED >&2; } | gzip -6', $ctx['db']['database_name']));
			list($rc, , $err) = $this->run($cmd, null, $fh, 7200);
			if(strpos($err, 'DBV_DUMP_FAILED') !== false) $rc = 1;
		}
		fclose($fh);
		if($rc != 0 || filesize($file.'.part') < 20) {
			@unlink($file.'.part');
			$this->errors[] = 'Backup fehlgeschlagen: '.trim($err);
			$this->log('Backup Datenbank '.$id.' fehlgeschlagen: '.trim($err), LOGLEVEL_WARN);
			return false;
		}
		rename($file.'.part', $file);
		$app->dbmaster->query("INSERT INTO dbversions_backup (database_id, server_id, filename, size, created, kind, db_version) VALUES (?, ?, ?, ?, ?, ?, ?)",
			$id, $this->server['server_id'], $name, filesize($file), time(), $kind, $ctx['ver']['key']);
		$bid = $app->dbmaster->insertID();
		$this->set_status($id, array('last_backup' => time()));
		$this->rotate_backups($ctx);
		$this->log('Backup '.$name.' erstellt', DBV_LOG_INFO);
		return $bid;
	}

	/** Behält je Art die eingestellte Anzahl (auto: backup_copies der Datenbank, manual: Server-Einstellung, upgrade/restore/update: 2) */
	public function rotate_backups($ctx) {
		global $app;
		$keep = array(
			'auto' => max(1, intval($ctx['db']['backup_copies'])),
			'manual' => max(1, intval($this->server['backup_keep_manual'] ?: 5)),
		);
		$rows = $app->dbmaster->queryAllRecords("SELECT * FROM dbversions_backup WHERE database_id = ? AND server_id = ? ORDER BY created DESC, backup_id DESC", $ctx['id'], $this->server['server_id']);
		$count = array();
		foreach($rows as $r) {
			$k = $r['kind'];
			$count[$k] = isset($count[$k]) ? $count[$k] + 1 : 1;
			$limit = isset($keep[$k]) ? $keep[$k] : 2;
			if($count[$k] > $limit) $this->delete_backup($r);
		}
	}

	public function delete_backup($row) {
		global $app;
		$f = $this->backup_dir($row['database_id']).'/'.basename($row['filename']);
		if(is_file($f) && !is_link($f)) unlink($f);
		$app->dbmaster->query("DELETE FROM dbversions_backup WHERE backup_id = ?", $row['backup_id']);
	}

	/** Spielt ein Backup ein. Vorher wird der aktuelle Stand gesichert (Art "restore"). */
	public function restore($database_id, $backup_id) {
		global $app;
		$ctx = $this->context($database_id);
		if(!$ctx) { $this->errors[] = 'Keine Container-Datenbank.'; return false; }
		$b = $app->dbmaster->queryOneRecord("SELECT * FROM dbversions_backup WHERE backup_id = ? AND database_id = ? AND server_id = ?", $backup_id, $database_id, $this->server['server_id']);
		if(!$b) { $this->errors[] = 'Backup nicht gefunden.'; return false; }
		$file = $this->backup_dir($database_id).'/'.basename($b['filename']);
		if(!is_file($file) || is_link($file)) { $this->errors[] = 'Backup-Datei fehlt: '.$b['filename']; return false; }
		$pg = $ctx['ver']['engine'] == 'pgsql';
		if($pg != (substr($file, -7) == '.pgdump')) { $this->errors[] = 'Das Backup passt nicht zur Datenbank-Engine.'; return false; }
		$this->backup($database_id, 'restore');
		$dbn = $ctx['db']['database_name'];
		$c = $this->cname($ctx['id']);
		$fh = fopen($file, 'r');
		if($pg) {
			// Verbindungen trennen, Datenbank leeren, Dump als Eigentümer einspielen
			$owner = $ctx['users']['rw']['database_user'];
			$this->sql($ctx, "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ".$this->pg_lit($dbn)." AND pid <> pg_backend_pid();");
			list($rc, , $err) = $this->sql($ctx, "DROP SCHEMA IF EXISTS public CASCADE;\nCREATE SCHEMA public AUTHORIZATION ".$this->pg_id($owner).";", 600, $dbn);
			if($rc != 0) { fclose($fh); $this->errors[] = 'Leeren fehlgeschlagen: '.trim($err); return false; }
			list($rc, , $err) = $this->docker(array('exec', '-i', '-e', 'PGOPTIONS=-c default_transaction_read_only=off', $c, 'pg_restore', '-h', '/var/run/postgresql', '-U', 'postgres', '-d', $dbn,
				'--no-owner', '--no-privileges', '--role='.$owner, '--exit-on-error'), $fh, null, 7200);
		} else {
			$bin = dbversions_catalog::features($ctx['ver'])['bin']['client'];
			list($rc, , $err) = $this->sql($ctx, 'DROP DATABASE IF EXISTS '.$this->my_id($dbn).";\nCREATE DATABASE ".$this->my_id($dbn).(in_array($ctx['db']['database_charset'], array('latin1', 'utf8', 'utf8mb4')) ? ' CHARACTER SET '.$ctx['db']['database_charset'] : '').';');
			if($rc != 0) { fclose($fh); $this->errors[] = 'Leeren fehlgeschlagen: '.trim($err); return false; }
			list($rc, , $err) = $this->run(array($this->docker_bin(), 'exec', '-i', $c, 'sh', '-c',
				'{ gzip -dc || echo DBV_GZIP_FAILED >&2; } | '.$bin.' --defaults-extra-file=/etc/ispc/admin.cnf "$0"', $dbn), $fh, null, 7200);
			if(strpos($err, 'DBV_GZIP_FAILED') !== false) $rc = 1;
		}
		fclose($fh);
		$this->sync($ctx, true);
		if($rc != 0) { $this->errors[] = 'Wiederherstellung fehlgeschlagen: '.trim(mb_substr($err, 0, 2000)); return false; }
		$this->log('Backup '.$b['filename'].' in Datenbank '.$database_id.' eingespielt', DBV_LOG_INFO);
		return true;
	}

	/** Kopiert ein Backup in den private-Ordner der Website (für den Download per SFTP) */
	public function export_backup($database_id, $backup_id) {
		global $app;
		$ctx = $this->context($database_id);
		if(!$ctx) return false;
		$b = $app->dbmaster->queryOneRecord("SELECT * FROM dbversions_backup WHERE backup_id = ? AND database_id = ? AND server_id = ?", $backup_id, $database_id, $this->server['server_id']);
		$web = $app->db->queryOneRecord("SELECT document_root, system_user, system_group FROM web_domain WHERE domain_id = ?", $ctx['db']['parent_domain_id']);
		if(!$b || !$web || $web['document_root'] == '' || !is_dir($web['document_root'].'/private')) { $this->errors[] = 'Website oder Backup nicht gefunden.'; return false; }
		$src = $this->backup_dir($database_id).'/'.basename($b['filename']);
		if(!is_file($src) || is_link($src)) { $this->errors[] = 'Backup-Datei fehlt.'; return false; }
		$user = $web['system_user'];
		$group = $web['system_group'];
		if(!preg_match('/^[a-z0-9_-]+$/i', $user) || !preg_match('/^[a-z0-9_-]+$/i', $group)) return false;
		// Als Website-Benutzer schreiben: keine Symlink-Tricks im private-Ordner möglich
		$target_dir = $web['document_root'].'/private/db-backups';
		$cmd = array('setpriv', '--reuid='.$user, '--regid='.$group, '--init-groups', 'sh', '-c', 'umask 077; mkdir -p -- "$0" && cat > "$0/$1"', $target_dir, basename($b['filename']));
		$fh = fopen($src, 'r');
		list($rc, , $err) = $this->run($cmd, $fh, null, 3600);
		fclose($fh);
		if($rc != 0) { $this->errors[] = 'Kopieren fehlgeschlagen: '.trim($err); return false; }
		return true;
	}

	// ------------------------------------------------------------------ Firewall für Fremdzugriff

	/**
	 * Eigene Kette ISPC-DBV, eingehängt in DOCKER-USER: Verbindungen von außen zu einem
	 * Datenbank-Container nur von den eingetragenen IPs (wenn eine IP-Liste gesetzt ist).
	 */
	public function firewall() {
		global $app;
		if($this->server['firewall'] != 'y') return;
		$ipt = is_executable('/usr/sbin/iptables') ? '/usr/sbin/iptables' : (is_executable('/sbin/iptables') ? '/sbin/iptables' : '');
		if(!$ipt) return;
		list($rc) = $this->run(array($ipt, '-w', '-L', 'DOCKER-USER', '-n'), null, null, 30);
		if($rc != 0) return;
		$rules = array();
		$rows = $app->db->queryAllRecords("SELECT d.database_id FROM web_database d JOIN dbversions_database v ON v.database_id = d.database_id WHERE d.server_id = ? AND d.remote_access = 'y' AND d.active = 'y'", $this->server['server_id']);
		foreach($rows as $r) {
			$ctx = $this->context($r['database_id']);
			if(!$ctx || !$this->remote_active($ctx)) continue;
			$ips = array();
			foreach($this->allowed_hosts($ctx) as $h) {
				if($h == '%') { $ips = array(); break; }
				if($h == $this->ensure_network()) continue;
				if(filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || preg_match('~^[0-9.]+/\d{1,2}$~', $h)) $ips[] = $h;
			}
			if(!$ips) continue;
			$st = $this->inspect($ctx['id']);
			if(!$st['ip']) continue;
			$cport = (string)dbversions_catalog::container_port($ctx['ver']['engine']);
			foreach($ips as $ip) $rules[] = array('-d', $st['ip'], '-p', 'tcp', '--dport', $cport, '-s', $ip, '-j', 'RETURN');
			$rules[] = array('-d', $st['ip'], '-p', 'tcp', '--dport', $cport, '-j', 'DROP');
		}
		$hash = md5(json_encode($rules));
		$hf = $this->base_dir().'/.firewall';
		list($rc_chain) = $this->run(array($ipt, '-w', '-L', 'ISPC-DBV', '-n'), null, null, 30);
		if($rc_chain == 0 && is_file($hf) && file_get_contents($hf) === $hash) return;
		if($rc_chain != 0) $this->run(array($ipt, '-w', '-N', 'ISPC-DBV'));
		$this->run(array($ipt, '-w', '-F', 'ISPC-DBV'));
		foreach($rules as $r) $this->run(array_merge(array($ipt, '-w', '-A', 'ISPC-DBV'), $r));
		$this->run(array($ipt, '-w', '-A', 'ISPC-DBV', '-j', 'RETURN'));
		list($rc) = $this->run(array($ipt, '-w', '-C', 'DOCKER-USER', '-j', 'ISPC-DBV'));
		if($rc != 0) $this->run(array($ipt, '-w', '-I', 'DOCKER-USER', '1', '-j', 'ISPC-DBV'));
		file_put_contents($hf, $hash);
	}

	public function firewall_remove() {
		$ipt = is_executable('/usr/sbin/iptables') ? '/usr/sbin/iptables' : (is_executable('/sbin/iptables') ? '/sbin/iptables' : '');
		if(!$ipt) return;
		while(true) { list($rc) = $this->run(array($ipt, '-w', '-D', 'DOCKER-USER', '-j', 'ISPC-DBV')); if($rc != 0) break; }
		$this->run(array($ipt, '-w', '-F', 'ISPC-DBV'));
		$this->run(array($ipt, '-w', '-X', 'ISPC-DBV'));
		@unlink($this->base_dir().'/.firewall');
	}

	// ------------------------------------------------------------------ Image-Update

	/** Image neu laden; hat es sich geändert, Backup und Container neu erstellen */
	public function update_image($database_id, $kind = 'update') {
		$ctx = $this->context($database_id);
		if(!$ctx) return false;
		$old = $this->inspect($ctx['id']);
		$new_id = $this->pull($this->image_ref($ctx['ver']['image']));
		if($old['exists'] && $old['image_id'] === $new_id) {
			$this->set_status($ctx['id'], array('last_update' => time()));
			return 'unchanged';
		}
		if($old['running']) $this->backup($ctx['id'], $kind);
		$this->apply($ctx['id'], array('force_recreate' => true));
		$this->set_status($ctx['id'], array('last_update' => time()));
		return 'updated';
	}
}
