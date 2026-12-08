<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Server side helper shared by the server plugin, the status cron job and the
 * extension installer. Everything that touches the system lives here:
 *
 *   - one systemd unit per instance:  /etc/systemd/system/ispconfig-redis-<id>.service
 *   - one Redis config per instance:  /etc/ispconfig-redis/<id>.conf   (root:root 0600)
 *   - data + socket inside the site:  <document_root>/private/redis/<id>/
 *
 * The Redis process runs as the website user (webX:clientY). It cannot read
 * or change its config file on disk: systemd hands it a private, read-only
 * copy through LoadCredential=. The data directory is created as the website
 * user (via sudo), so root never writes into customer controlled paths.
 */

class redisinst_manager {

	const UNIT_PREFIX = 'ispconfig-redis-';
	const UNIT_DIR    = '/etc/systemd/system';
	const CONF_DIR    = '/etc/ispconfig-redis';
	const MIN_SYSTEMD = 247;   // LoadCredential= for services with User=

	const MIN_MEMORY_MB = 8;
	const MAX_MEMORY_MB = 262144;
	const MIN_DATABASES = 1;
	const MAX_DATABASES = 64;

	public static $policies = array(
		'noeviction', 'allkeys-lru', 'allkeys-lfu', 'allkeys-random',
		'volatile-lru', 'volatile-lfu', 'volatile-random', 'volatile-ttl'
	);

	public static $persistence_modes = array('none', 'rdb', 'aof');

	/* -----------------------------------------------------------------
	 * Environment
	 * --------------------------------------------------------------- */

	public function find_binary() {
		$candidates = array(
			'/usr/bin/redis-server', '/usr/local/bin/redis-server',
			'/usr/bin/valkey-server', '/usr/local/bin/valkey-server'
		);
		foreach($candidates as $bin) {
			if(is_file($bin) && is_executable($bin)) return $bin;
		}
		return false;
	}

	public function systemd_version() {
		$out = array();
		exec('systemctl --version 2>/dev/null', $out);
		if(!empty($out[0]) && preg_match('/^systemd\s+(\d+)/', $out[0], $m)) {
			return intval($m[1]);
		}
		return 0;
	}

	/**
	 * @return string empty when everything needed is present, otherwise the reason
	 */
	public function check_prerequisites() {
		if($this->find_binary() === false) {
			return 'redis-server (oder valkey-server) ist nicht installiert. Bitte "apt install redis-server" ausführen.';
		}
		$v = $this->systemd_version();
		if($v < self::MIN_SYSTEMD) {
			return 'systemd '.self::MIN_SYSTEMD.' oder neuer wird benötigt (gefunden: '.($v > 0 ? $v : 'keins').').';
		}
		if(!is_file('/usr/bin/sudo') && !is_file('/bin/sudo')) {
			return 'sudo ist nicht installiert.';
		}
		return '';
	}

	/* -----------------------------------------------------------------
	 * Names and paths
	 * --------------------------------------------------------------- */

	public function unit_name($id) {
		return self::UNIT_PREFIX.intval($id).'.service';
	}

	public function unit_file($id) {
		return self::UNIT_DIR.'/'.$this->unit_name($id);
	}

	public function conf_file($id) {
		return self::CONF_DIR.'/'.intval($id).'.conf';
	}

	public function data_dir($parent, $id) {
		return rtrim($parent['document_root'], '/').'/private/redis/'.intval($id);
	}

	public function socket_path($parent, $id) {
		return $this->data_dir($parent, $id).'/redis.sock';
	}

	/* -----------------------------------------------------------------
	 * Database helpers
	 * --------------------------------------------------------------- */

	public function get_parent_domain($domain_id) {
		global $app;
		return $app->db->queryOneRecord(
			"SELECT `domain_id`, `server_id`, `domain`, `type`, `document_root`, `system_user`, `system_group`, `active`
			 FROM `web_domain` WHERE `domain_id` = ?", intval($domain_id));
	}

	public function get_local_instances_of_domain($domain_id) {
		global $app, $conf;
		$recs = $app->db->queryAllRecords(
			"SELECT * FROM `redisinst_instance` WHERE `parent_domain_id` = ? AND `server_id` = ?",
			intval($domain_id), intval($conf['server_id']));
		return is_array($recs) ? $recs : array();
	}

	public function get_local_instances() {
		global $app, $conf;
		$recs = $app->db->queryAllRecords(
			"SELECT * FROM `redisinst_instance` WHERE `server_id` = ?", intval($conf['server_id']));
		return is_array($recs) ? $recs : array();
	}

	/**
	 * Write the runtime state back to the master database (not through the
	 * datalog, these columns are informational only).
	 */
	public function report_status($id, $status, $msg = '', $socket_path = null, $memory_mb = null) {
		global $app, $conf;

		$msg = mb_substr((string)$msg, 0, 250);
		$sql = "UPDATE `redisinst_instance` SET `status` = ?, `status_msg` = ?, `status_updated` = NOW()";
		$params = array($status, $msg);
		if($socket_path !== null) {
			$sql .= ", `socket_path` = ?";
			$params[] = $socket_path;
		}
		if($memory_mb !== null) {
			$sql .= ", `memory_used_mb` = ?";
			$params[] = intval($memory_mb);
		}
		$sql .= " WHERE `instance_id` = ? AND `server_id` = ?";
		$params[] = intval($id);
		$params[] = intval($conf['server_id']);

		$targets = array();
		if(is_object($app->dbmaster)) $targets[] = $app->dbmaster;
		// keep the local copy of a slave in line, so the next datalog replace does not look stale
		if(is_object($app->db) && $app->db !== $app->dbmaster) $targets[] = $app->db;

		foreach($targets as $db) {
			$args = array_merge(array($sql), $params);
			call_user_func_array(array($db, 'query'), $args);
		}
	}

	/* -----------------------------------------------------------------
	 * Validation (never trust the database blindly)
	 * --------------------------------------------------------------- */

	/**
	 * @return array normalized instance or a string with the error
	 */
	public function normalize_instance($rec) {
		$i = array();
		$i['instance_id'] = isset($rec['instance_id']) ? intval($rec['instance_id']) : 0;
		if($i['instance_id'] <= 0) return 'Ungültige Instanz-ID.';

		$i['parent_domain_id'] = intval($rec['parent_domain_id']);
		if($i['parent_domain_id'] <= 0) return 'Keine Website zugeordnet.';

		$i['maxmemory'] = intval($rec['maxmemory']);
		if($i['maxmemory'] < self::MIN_MEMORY_MB || $i['maxmemory'] > self::MAX_MEMORY_MB) {
			return 'Ungültiger Arbeitsspeicher-Wert.';
		}

		$i['db_count'] = intval($rec['db_count']);
		if($i['db_count'] < self::MIN_DATABASES || $i['db_count'] > self::MAX_DATABASES) {
			return 'Ungültige Anzahl Datenbanken.';
		}

		$i['maxmemory_policy'] = (string)$rec['maxmemory_policy'];
		if(!in_array($i['maxmemory_policy'], self::$policies, true)) return 'Ungültige Eviction-Policy.';

		$i['persistence'] = (string)$rec['persistence'];
		if(!in_array($i['persistence'], self::$persistence_modes, true)) return 'Ungültiger Persistenz-Modus.';

		$i['password'] = (string)$rec['password'];
		if(!preg_match('/^[A-Za-z0-9]{16,64}$/', $i['password'])) return 'Ungültiges Passwort.';

		$i['active'] = ($rec['active'] == 'y') ? 'y' : 'n';

		return $i;
	}

	/**
	 * @return string empty when the website can host an instance
	 */
	public function check_parent($parent) {
		global $app;

		if(!is_array($parent) || empty($parent['domain_id'])) return 'Die zugeordnete Website existiert nicht.';
		if($parent['type'] != 'vhost') return 'Redis-Instanzen sind nur für Websites (vhost) möglich.';

		$docroot = (string)$parent['document_root'];
		if(!preg_match('@^/[a-zA-Z0-9_./-]+$@', $docroot) || strpos($docroot, '..') !== false) {
			return 'Ungültiges Website-Verzeichnis.';
		}
		if(!is_dir($docroot.'/private') || is_link($docroot.'/private')) {
			return 'Verzeichnis '.$docroot.'/private fehlt.';
		}
		if(!$app->system->is_allowed_user($parent['system_user'], true, true)
			|| !$app->system->is_allowed_group($parent['system_group'], true, true)) {
			return 'Website-Benutzer oder -Gruppe ist ungültig.';
		}
		if(!$app->system->is_user($parent['system_user'])) {
			return 'Website-Benutzer '.$parent['system_user'].' existiert (noch) nicht.';
		}

		// Unix socket paths are limited to 107 bytes (sun_path)
		if(strlen($this->socket_path($parent, 999999)) > 104) {
			return 'Der Pfad zum Website-Verzeichnis ist zu lang für einen Unix-Socket.';
		}
		return '';
	}

	/* -----------------------------------------------------------------
	 * Rendering
	 * --------------------------------------------------------------- */

	public function render_config($inst, $data_dir, $socket) {
		$l = array();
		$l[] = '# Managed by ISPConfig extension redisinst (instance '.$inst['instance_id'].').';
		$l[] = '# Do not edit - changes are overwritten from the control panel.';
		$l[] = 'daemonize no';
		$l[] = 'supervised no';
		$l[] = 'port 0';
		$l[] = 'unixsocket "'.$socket.'"';
		$l[] = 'unixsocketperm 700';
		$l[] = 'dir "'.$data_dir.'"';
		$l[] = 'logfile ""';
		$l[] = 'loglevel notice';
		$l[] = 'databases '.$inst['db_count'];
		$l[] = 'maxclients 256';
		$l[] = 'timeout 0';
		$l[] = 'maxmemory '.$inst['maxmemory'].'mb';
		$l[] = 'maxmemory-policy '.$inst['maxmemory_policy'];
		$l[] = 'requirepass '.$inst['password'];

		switch($inst['persistence']) {
			case 'rdb':
				$l[] = 'save 3600 1 300 100 60 10000';
				$l[] = 'dbfilename dump.rdb';
				$l[] = 'appendonly no';
				break;
			case 'aof':
				$l[] = 'save ""';
				$l[] = 'appendonly yes';
				$l[] = 'appendfsync everysec';
				break;
			default:
				$l[] = 'save ""';
				$l[] = 'appendonly no';
		}
		// A full website quota must not turn a cache into a read-only outage
		$l[] = 'stop-writes-on-bgsave-error no';

		// Commands that would let a customer escape the limits set in the panel
		foreach(array('CONFIG', 'DEBUG', 'MODULE', 'REPLICAOF', 'SLAVEOF', 'SYNC', 'PSYNC') as $cmd) {
			$l[] = 'rename-command '.$cmd.' ""';
		}

		return implode("\n", $l)."\n";
	}

	public function render_unit($inst, $parent, $data_dir, $binary) {
		$mb = $inst['maxmemory'];
		$memory_high = $mb + max(16, (int)ceil($mb * 0.25));
		// fork for BGSAVE / AOF rewrite may temporarily need twice the memory
		$memory_max = ($inst['persistence'] == 'none') ? $memory_high + 32 : ($mb * 2) + 64;

		$domain = preg_replace('/[^a-zA-Z0-9._-]/', '', (string)$parent['domain']);
		$protect_home = (preg_match('@^/(home|root|run/user)(/|$)@', $data_dir)) ? 'no' : 'yes';

		$u = array();
		$u[] = '# Managed by ISPConfig extension redisinst. Do not edit.';
		$u[] = '[Unit]';
		$u[] = 'Description=ISPConfig Redis instance '.$inst['instance_id'].' ('.$domain.')';
		$u[] = 'After=network.target';
		$u[] = '';
		$u[] = '[Service]';
		$u[] = 'Type=simple';
		$u[] = 'User='.$parent['system_user'];
		$u[] = 'Group='.$parent['system_group'];
		$u[] = 'UMask=0077';
		$u[] = 'LoadCredential=redis.conf:'.$this->conf_file($inst['instance_id']);
		// $$ = literal $ for systemd, the shell expands it at runtime
		$u[] = 'ExecStart=/bin/sh -c \'exec '.$binary.' "$$CREDENTIALS_DIRECTORY/redis.conf"\'';
		$u[] = 'Restart=on-failure';
		$u[] = 'RestartSec=5';
		$u[] = 'TimeoutStopSec=30';
		$u[] = 'LimitNOFILE=1024';
		$u[] = 'TasksMax=64';
		$u[] = 'MemoryAccounting=yes';
		$u[] = 'MemoryHigh='.$memory_high.'M';
		$u[] = 'MemoryMax='.$memory_max.'M';
		$u[] = 'NoNewPrivileges=yes';
		$u[] = 'PrivateTmp=yes';
		$u[] = 'PrivateDevices=yes';
		$u[] = 'ProtectSystem=strict';
		$u[] = 'ProtectHome='.$protect_home;
		$u[] = 'ReadWritePaths='.$data_dir;
		$u[] = 'ProtectKernelTunables=yes';
		$u[] = 'ProtectKernelModules=yes';
		$u[] = 'ProtectKernelLogs=yes';
		$u[] = 'ProtectControlGroups=yes';
		$u[] = 'ProtectClock=yes';
		$u[] = 'ProtectHostname=yes';
		$u[] = 'RestrictNamespaces=yes';
		$u[] = 'RestrictRealtime=yes';
		$u[] = 'RestrictSUIDSGID=yes';
		$u[] = 'LockPersonality=yes';
		$u[] = 'SystemCallArchitectures=native';
		$u[] = 'RestrictAddressFamilies=AF_UNIX';
		$u[] = 'CapabilityBoundingSet=';
		$u[] = 'AmbientCapabilities=';
		$u[] = '';
		$u[] = '[Install]';
		$u[] = 'WantedBy=multi-user.target';

		return implode("\n", $u)."\n";
	}

	/* -----------------------------------------------------------------
	 * System actions
	 * --------------------------------------------------------------- */

	/**
	 * Create (or update) the instance and bring the service into the wanted state.
	 * @return array array('status' => ok|stopped|error, 'msg' => string, 'socket' => string|null)
	 */
	public function apply($rec) {
		global $app;

		$inst = $this->normalize_instance($rec);
		if(!is_array($inst)) return $this->result('error', $inst);

		$err = $this->check_prerequisites();
		if($err != '') return $this->result('error', $err);

		$parent = $this->get_parent_domain($inst['parent_domain_id']);
		$err = $this->check_parent($parent);
		if($err != '') return $this->result('error', $err);

		$id = $inst['instance_id'];
		$user = $parent['system_user'];
		$data_dir = $this->data_dir($parent, $id);
		$socket = $this->socket_path($parent, $id);

		//* Data directory, created as the website user (never as root inside the site)
		$redis_base = rtrim($parent['document_root'], '/').'/private/redis';
		foreach(array($redis_base, $data_dir) as $dir) {
			if(is_link($dir)) return $this->result('error', 'Symlink an Stelle von '.$dir.' gefunden, abgebrochen.', $socket);
			if(!is_dir($dir)) {
				$app->system->exec_safe('sudo -n -u ? mkdir -m 0700 -- ? 2>&1', $user, $dir);
				if(!is_dir($dir)) return $this->result('error', 'Konnte '.$dir.' nicht anlegen.', $socket);
			}
		}
		if(!function_exists('posix_getpwuid')) {
			return $this->result('error', 'PHP-Erweiterung posix fehlt, Besitzer kann nicht geprüft werden.', $socket);
		}
		$owner = posix_getpwuid(fileowner($data_dir));
		if(is_link($data_dir) || !is_array($owner) || $owner['name'] !== $user) {
			return $this->result('error', 'Datenverzeichnis gehört nicht dem Website-Benutzer.', $socket);
		}
		$real_data_dir = realpath($data_dir);
		$real_docroot = realpath($parent['document_root']);
		if($real_data_dir === false || $real_docroot === false || strpos($real_data_dir, $real_docroot.'/') !== 0) {
			return $this->result('error', 'Datenverzeichnis liegt außerhalb der Website.', $socket);
		}

		//* Config and unit (root owned, outside the site)
		if(!is_dir(self::CONF_DIR)) {
			mkdir(self::CONF_DIR, 0700, true);
		}
		chown(self::CONF_DIR, 'root');
		chgrp(self::CONF_DIR, 'root');
		chmod(self::CONF_DIR, 0700);

		$binary = $this->find_binary();
		$changed = false;
		$changed = $this->write_if_changed($this->conf_file($id), $this->render_config($inst, $real_data_dir, $socket), 0600) || $changed;
		$unit_changed = $this->write_if_changed($this->unit_file($id), $this->render_unit($inst, $parent, $real_data_dir, $binary), 0644);
		$changed = $unit_changed || $changed;

		$unit = $this->unit_name($id);
		if($unit_changed) $this->systemctl('daemon-reload');

		$should_run = ($inst['active'] == 'y' && $parent['active'] == 'y');
		if(!$should_run) {
			$this->systemctl('stop', $unit);
			$this->systemctl('disable', $unit);
			$why = ($inst['active'] != 'y') ? 'Instanz ist deaktiviert.' : 'Website ist deaktiviert.';
			return $this->result('stopped', $why, $socket);
		}

		$this->systemctl('enable', $unit);
		$state = $this->service_state($id);
		if($changed || $state != 'active') {
			$this->systemctl('reset-failed', $unit);
			$this->systemctl('restart', $unit);
			// give Redis a moment to load its data / open the socket
			for($i = 0; $i < 10; $i++) {
				usleep(300000);
				$state = $this->service_state($id);
				if($state == 'active' && file_exists($socket)) break;
				if($state == 'failed') break;
			}
		}

		if($state != 'active') {
			return $this->result('error', 'Dienst startet nicht ('.$state.'): '.$this->last_log_lines($id), $socket);
		}
		return $this->result('ok', '', $socket);
	}

	/**
	 * Stop the instance and remove its unit and config.
	 * @param bool $delete_data also remove <document_root>/private/redis/<id> (as the website user)
	 */
	public function remove($id, $parent = null, $delete_data = false) {
		global $app;

		$id = intval($id);
		if($id <= 0) return;
		$unit = $this->unit_name($id);

		if(is_file($this->unit_file($id))) {
			$this->systemctl('stop', $unit);
			$this->systemctl('disable', $unit);
			@unlink($this->unit_file($id));
			$this->systemctl('daemon-reload');
			$this->systemctl('reset-failed', $unit);
		}
		if(is_file($this->conf_file($id))) {
			@unlink($this->conf_file($id));
		}

		if($delete_data && is_array($parent) && $this->check_parent($parent) == '') {
			$dir = $this->data_dir($parent, $id);
			if(is_dir($dir) && !is_link($dir)) {
				// as the website user: a manipulated path can never reach outside the user's rights
				$app->system->exec_safe('sudo -n -u ? rm -rf -- ? 2>&1', $parent['system_user'], $dir);
			}
		}
	}

	public function service_state($id) {
		$out = array();
		exec('systemctl is-active '.escapeshellarg($this->unit_name($id)).' 2>/dev/null', $out);
		return isset($out[0]) ? trim($out[0]) : 'unknown';
	}

	/**
	 * Current memory usage of the service cgroup in MB, null when unknown.
	 */
	public function memory_current_mb($id) {
		$out = array();
		exec('systemctl show -p MemoryCurrent --value '.escapeshellarg($this->unit_name($id)).' 2>/dev/null', $out);
		if(isset($out[0]) && ctype_digit(trim($out[0]))) {
			return (int)round(intval(trim($out[0])) / 1048576);
		}
		return null;
	}

	/* -----------------------------------------------------------------
	 * Internals
	 * --------------------------------------------------------------- */

	private function result($status, $msg = '', $socket = null) {
		return array('status' => $status, 'msg' => $msg, 'socket' => $socket);
	}

	private function systemctl($action, $unit = null) {
		global $app;
		if($unit === null) {
			$app->system->exec_safe('systemctl ? 2>&1', $action);
		} else {
			$app->system->exec_safe('systemctl ? ? 2>&1', $action, $unit);
		}
	}

	private function last_log_lines($id) {
		$out = array();
		exec('journalctl -u '.escapeshellarg($this->unit_name($id)).' -n 3 --no-pager -o cat 2>/dev/null', $out);
		$txt = trim(implode(' | ', $out));
		return ($txt != '') ? $txt : 'siehe journalctl -u '.$this->unit_name($id);
	}

	/**
	 * Atomically write a root owned file when its content differs.
	 * @return bool true when the file was (re)written
	 */
	private function write_if_changed($file, $content, $mode) {
		if(is_link($file)) @unlink($file);
		if(is_file($file) && file_get_contents($file) === $content) {
			chmod($file, $mode);
			return false;
		}
		$tmp = $file.'.tmp'.getmypid();
		$old_umask = umask(0077);
		file_put_contents($tmp, $content);
		umask($old_umask);
		chown($tmp, 'root');
		chgrp($tmp, 'root');
		chmod($tmp, $mode);
		rename($tmp, $file);
		return true;
	}
}
