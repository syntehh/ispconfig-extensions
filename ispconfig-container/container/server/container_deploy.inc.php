<?php

/*
 * ISPConfig extension "container" - server side driver for Docker Compose
 * deployments ("Custom Deployments").
 *
 * Per deployment:
 *   project name   ispc-deploy<ID>
 *   work dir       /var/lib/ispconfig-container/deployments/<ID>   (root only:
 *                  generated compose.json, empty env file, temp docker config)
 *   data dir       <docroot>/private/deployments/<ID>   (bind mounts, owned by
 *                  the website user, part of quota and website backup)
 *   backups        <docroot>/private/deployment-backups/<ID>/*.tar.gz
 *
 * docker compose always runs with a clean environment, the root owned project
 * directory and an empty env file, so nothing of the host or of the customer's
 * files influences how the generated compose file is read.
 */

class container_deploy {

	const WORK_BASE = '/var/lib/ispconfig-container/deployments';
	const BACKUP_KEEP = 5;
	const HISTORY_MAX = 120;

	public $last_output = '';
	public $last_error = '';

	/** @return container_docker */
	private function d() {
		global $app;
		$app->uses('container_spec,container_docker,container_compose');
		return $app->container_docker;
	}

	public function project($id) {
		return 'ispc-deploy'.intval($id);
	}

	public function workdir($id, $create = true) {
		$dir = self::WORK_BASE.'/'.intval($id);
		if($create && !is_dir($dir)) {
			@mkdir($dir, 0700, true);
			@chmod(dirname(self::WORK_BASE), 0700);
		}
		return $dir;
	}

	public function data_rel($id) {
		return 'deployments/'.intval($id);
	}

	/* ------------------------------------------------------------------ */
	/* Status                                                              */
	/* ------------------------------------------------------------------ */

	public function set_status($id, array $fields) {
		global $app, $conf;
		$allowed = array('state', 'services', 'effective_compose', 'history', 'backups', 'user_stopped', 'last_action', 'last_action_ts',
			'last_update_ts', 'last_error', 'log_tail', 'log_updated');
		$cols = array('deployment_id', 'server_id', 'updated');
		$vals = array(intval($id), intval($conf['server_id']), time());
		$upd = array('`server_id` = VALUES(`server_id`)', '`updated` = VALUES(`updated`)');
		foreach($fields as $k => $v) {
			if(!in_array($k, $allowed, true)) continue;
			$cols[] = $k;
			$vals[] = $v;
			$upd[] = '`'.$k.'` = VALUES(`'.$k.'`)';
		}
		$sql = 'INSERT INTO `container_deployment_status` (`'.implode('`,`', $cols).'`) VALUES ('.implode(',', array_fill(0, count($cols), '?')).') ON DUPLICATE KEY UPDATE '.implode(', ', $upd);
		call_user_func_array(array($app->dbmaster, 'query'), array_merge(array($sql), $vals));
	}

	public function get_status($id) {
		global $app;
		$r = $app->dbmaster->queryOneRecord("SELECT * FROM `container_deployment_status` WHERE `deployment_id` = ?", $id);
		return is_array($r) ? $r : array();
	}

	private function fail($id, $msg, $action) {
		global $app;
		$app->log('deployment '.$id.': '.$msg, LOGLEVEL_WARN);
		$this->set_status($id, array('state' => 'error', 'last_error' => mb_substr($msg, 0, 8000), 'last_action' => $action, 'last_action_ts' => time()));
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* docker compose                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Runs "docker compose <args>" for a deployment. With a private registry
	 * the credentials live in a temporary docker config for this call only.
	 */
	public function compose($rec, array $args, $timeout = 900) {
		$d = $this->d();
		$id = intval($rec['deployment_id']);
		$wd = $this->workdir($id);
		$cfg = $d->server_config();
		$bin = ($cfg && !empty($cfg['docker_binary'])) ? $cfg['docker_binary'] : '/usr/bin/docker';
		if(!file_exists($wd.'/empty.env')) { touch($wd.'/empty.env'); chmod($wd.'/empty.env', 0600); }

		$docker_config = $wd.'/.docker';
		$login = false;
		if(!empty($rec['registry_host']) && !empty($rec['registry_user'])) {
			$docker_config = $wd.'/.docker-login-'.bin2hex(random_bytes(6));
			@mkdir($docker_config, 0700);
			$d->exec_cmd(array($bin, '--config', $docker_config, 'login', $rec['registry_host'], '--username', $rec['registry_user'], '--password-stdin'), $rec['registry_password'], null, 120);
			if($d->last_rc != 0) {
				$this->last_error = 'Registry login failed: '.$d->last_error;
				$d->rmtree($docker_config);
				return 1;
			}
			$login = true;
		} elseif(!is_dir($docker_config)) {
			@mkdir($docker_config, 0700);
		}

		$env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => $wd, 'DOCKER_CONFIG' => $docker_config);
		$cmd = array_merge(array($bin, 'compose', '--project-name', $this->project($id), '--project-directory', $wd,
			'--file', $wd.'/compose.json', '--env-file', $wd.'/empty.env'), $args);
		$rc = $d->exec_cmd($cmd, null, $env, $timeout);
		$this->last_output = $d->last_output;
		$this->last_error = $d->last_error;
		if($login) {
			$d->exec_cmd(array($bin, '--config', $docker_config, 'logout', $rec['registry_host']), null, null, 60);
			$d->rmtree($docker_config);
		}
		return $rc;
	}

	/** Containers of a deployment: list of docker inspect arrays */
	public function containers($id) {
		global $conf;
		$d = $this->d();
		if($d->docker(array('ps', '--all', '--quiet', '--no-trunc', '--filter', 'label=ispconfig.deployment_id='.intval($id), '--filter', 'label=ispconfig.server_id='.intval($conf['server_id'])), null, 60) != 0) return false;
		$ids = array_filter(array_map('trim', preg_split('/\r?\n/', $d->last_output)));
		if(empty($ids)) return array();
		if($d->docker(array_merge(array('container', 'inspect'), array_values($ids)), null, 120) != 0) return false;
		$j = json_decode($d->last_output, true);
		return is_array($j) ? $j : false;
	}

	/** All deployment ids that have containers on this server */
	public function deployment_ids_on_host() {
		global $conf;
		$d = $this->d();
		if($d->docker(array('ps', '--all', '--format', '{{.Label "ispconfig.deployment_id"}}', '--filter', 'label=ispconfig.deployment_id', '--filter', 'label=ispconfig.server_id='.intval($conf['server_id'])), null, 60) != 0) return false;
		$ids = array();
		foreach(preg_split('/\r?\n/', trim($d->last_output)) as $l) if(ctype_digit(trim($l))) $ids[intval($l)] = true;
		return array_keys($ids);
	}

	/* ------------------------------------------------------------------ */
	/* Build                                                               */
	/* ------------------------------------------------------------------ */

	/** Builds the hardened compose structure for a record, prepares the bind mount dirs */
	public function build($rec, $site, &$error) {
		global $app, $conf;
		$d = $this->d();
		$cfg = $d->server_config();
		$id = intval($rec['deployment_id']);

		$pw = posix_getpwnam($site['system_user']);
		$gr = posix_getgrnam($site['system_group']);
		if(!$pw || !$gr) { $error = 'Website user/group not found.'; return false; }
		$uid = intval($pw['uid']);
		$gid = intval($gr['gid']);
		if($uid < 1000 || $gid < 1000) { $error = 'Refusing to run a deployment with a system uid/gid.'; return false; }

		$vars = array('DOMAIN' => $site['domain']);
		$host_ports = array();
		foreach(container_compose::parse_port_map($rec['port_map']) as $k => $p) {
			if($p < intval($cfg['port_min']) || $p > intval($cfg['port_max'])) { $error = 'Port '.$p.' is outside of the configured range.'; return false; }
			$vars[$k] = $p;
			$host_ports[] = $p;
		}

		$admin = (isset($rec['admin_locked']) && $rec['admin_locked'] == 'y');
		$force_user = !($rec['run_as_site_user'] == 'n' && ($cfg['allow_image_user'] == 'y' || $admin));

		$private = rtrim($site['document_root'], '/').'/private';
		$data_dir = $d->safe_mkdir($private, $this->data_rel($id), $uid, $gid);
		if($data_dir === false) { $error = 'Could not create '.$private.'/'.$this->data_rel($id).' (symlink in path?).'; return false; }

		$ctx = array(
			'vars' => $vars, 'data_dir' => $data_dir, 'config_dir' => $this->workdir($id, false).'/configs', 'uid' => $uid, 'gid' => $gid, 'force_user' => $force_user, 'is_admin' => $admin,
			'bind_ip' => $cfg['bind_ip'], 'host_ports' => $host_ports, 'web_network' => $d->network_name($rec['parent_domain_id']),
			'mem_default' => intval($rec['memory_limit']), 'cpu_default' => intval($rec['cpu_limit']),
			// the client limits were checked by the panel; the server only enforces the hard settings
			'mem_max' => -1, 'cpu_max' => -1,
			'pids_limit' => max(32, intval($cfg['pids_limit'])), 'log_max_size' => $cfg['log_max_size'],
			'allow_host_gateway' => ($cfg['allow_host_gateway'] == 'y'),
			'labels' => array('ispconfig.deployment_id' => (string)$id, 'ispconfig.domain_id' => (string)intval($rec['parent_domain_id']), 'ispconfig.server_id' => (string)intval($conf['server_id'])),
		);
		$r = container_compose::build($rec['compose'], $ctx);
		if(!empty($r['errors'])) { $error = implode("\n", $r['errors']); return false; }

		// bind mount sources
		$missing = array();
		foreach($r['binds'] as $b) {
			$full = $data_dir.($b['rel'] !== '' ? '/'.$b['rel'] : '');
			if(file_exists($full) || is_link($full)) {
				if(is_link($full) || realpath($full) !== $full) { $error = 'Volume path /private/'.$this->data_rel($id).'/'.$b['rel'].' must not be a symlink.'; return false; }
				// parents must not be symlinks either
				if($b['rel'] !== '' && $d->safe_mkdir($data_dir, dirname($b['rel']) === '.' ? '' : dirname($b['rel']), $uid, $gid) === false) { $error = 'Invalid volume path '.$b['rel']; return false; }
				continue;
			}
			if($b['file']) {
				if($d->safe_mkdir($data_dir, dirname($b['rel']) === '.' ? '' : dirname($b['rel']), $uid, $gid) === false) { $error = 'Invalid volume path '.$b['rel']; return false; }
				$missing[] = '/private/'.$this->data_rel($id).'/'.$b['rel'];
				continue;
			}
			if($d->safe_mkdir($data_dir, $b['rel'], $uid, $gid) === false) { $error = 'Could not create volume directory '.$b['rel'].' (symlink in path?).'; return false; }
		}
		if(!empty($missing)) {
			$error = "Files for bind mounts are missing, please upload them (SFTP/FTP):\n".implode("\n", $missing);
			return false;
		}
		return $r;
	}

	/* ------------------------------------------------------------------ */
	/* Lifecycle                                                           */
	/* ------------------------------------------------------------------ */

	public function apply($rec, $opt = array()) {
		$d = $this->d();
		$d->lock();
		try {
			return $this->do_apply($rec, $opt);
		} finally {
			$d->unlock();
		}
	}

	private function do_apply($rec, $opt) {
		global $app, $conf;
		$d = $this->d();
		$id = intval($rec['deployment_id']);
		$action = isset($opt['action']) ? $opt['action'] : 'apply';
		if($rec['server_id'] != $conf['server_id']) return true;
		if(!$d->enabled()) return $this->fail($id, 'Containers are not enabled for this server.', $action);

		$site = $d->get_site($rec['parent_domain_id']);
		if(!$site) return $this->fail($id, 'Website not found on this server.', $action);

		if($rec['active'] != 'y' || $site['active'] != 'y') {
			$this->do_down($rec, false);
			$this->set_status($id, array('state' => 'disabled', 'last_error' => '', 'last_action' => $action, 'last_action_ts' => time()));
			$d->cleanup_network($rec['parent_domain_id']);
			return true;
		}

		$error = '';
		$r = $this->build($rec, $site, $error);
		if($r === false) return $this->fail($id, $error, $action);

		$wd = $this->workdir($id);
		if(!$this->write_configs($wd, $r['configs'])) return $this->fail($id, 'Could not write the config files to '.$wd.'/configs.', $action);
		$json = json_encode($r['compose'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		$tmp = $wd.'/compose.json.tmp';
		file_put_contents($tmp, $json);
		chmod($tmp, 0600);
		rename($tmp, $wd.'/compose.json');

		if(!$d->ensure_network($rec['parent_domain_id'])) return $this->fail($id, 'Could not create the website network: '.$d->last_error, $action);

		$this->set_status($id, array('state' => !empty($opt['pull']) ? 'pulling' : 'pending', 'effective_compose' => $json, 'last_action' => $action, 'last_action_ts' => time()));

		if(!empty($opt['pull'])) {
			if($this->compose($rec, array('pull', '--quiet'), 1800) != 0) return $this->fail($id, "docker compose pull failed:\n".$this->last_error, $action);
		}
		$args = array('up', '--detach', '--remove-orphans', '--quiet-pull');
		if(!empty($opt['recreate'])) $args[] = '--force-recreate';
		if($this->compose($rec, $args, 1800) != 0) return $this->fail($id, "docker compose up failed:\n".$this->last_error, $action);

		$this->cleanup_configs($wd, $r['configs']);
		$f = array('user_stopped' => 'n', 'last_error' => '', 'last_action' => $action, 'last_action_ts' => time());
		if(!empty($opt['pull'])) $f['last_update_ts'] = time();
		$this->set_status($id, $f);
		$this->refresh($rec);
		return true;
	}

	/*
	 * Top-level "configs" with inline content. The files live in the root
	 * owned work dir (not in the website, the customer could replace them by
	 * symlinks there) and are mounted read-only. The name carries a hash of
	 * the content, so a changed content changes compose.json and docker
	 * compose recreates the container.
	 */
	private function write_configs($wd, $configs) {
		$dir = $wd.'/configs';
		if(is_link($dir)) return false;
		if(!is_dir($dir) && !@mkdir($dir, 0755)) return false;
		@chmod($dir, 0755);
		foreach($configs as $file => $content) {
			if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}-[a-f0-9]{12}$/', $file)) return false;
			$path = $dir.'/'.$file;
			if(is_link($path)) return false;
			if(is_file($path) && file_get_contents($path) === $content) continue;
			$tmp = $dir.'/.'.$file.'.tmp';
			if(file_put_contents($tmp, $content) === false) return false;
			chmod($tmp, 0644);
			if(!rename($tmp, $path)) return false;
		}
		return true;
	}

	/** removes config files of older versions, after the containers were recreated */
	private function cleanup_configs($wd, $configs) {
		$dir = $wd.'/configs';
		if(!is_dir($dir) || is_link($dir)) return;
		foreach(scandir($dir) as $f) {
			if($f === '.' || $f === '..' || isset($configs[$f])) continue;
			if(is_file($dir.'/'.$f) && !is_link($dir.'/'.$f)) @unlink($dir.'/'.$f);
		}
		if(empty($configs)) @rmdir($dir);
	}

	/** Stops and removes the containers and networks (data stays) */
	public function down($rec, $remove_workdir = false) {
		$d = $this->d();
		$d->lock();
		try {
			return $this->do_down($rec, $remove_workdir);
		} finally {
			$d->unlock();
		}
	}

	private function do_down($rec, $remove_workdir) {
		$d = $this->d();
		$id = intval($rec['deployment_id']);
		$wd = $this->workdir($id, false);
		if(is_file($wd.'/compose.json')) {
			$this->compose($rec, array('down', '--remove-orphans', '--timeout', '20'), 300);
		}
		// fallback / leftovers: everything that carries our label
		$cs = $this->containers($id);
		if(is_array($cs)) foreach($cs as $c) $d->docker(array('rm', '--force', $c['Id']), null, 120);
		if($d->docker(array('network', 'ls', '--quiet', '--filter', 'label=ispconfig.deployment_id='.$id), null, 60) == 0) {
			foreach(array_filter(array_map('trim', explode("\n", $d->last_output))) as $n) {
				if(preg_match('/^[a-f0-9]{12,64}$/', $n)) $d->docker(array('network', 'rm', $n), null, 60);
			}
		}
		if($remove_workdir && is_dir($wd)) $d->rmtree($wd);
		return true;
	}

	public function delete($rec) {
		global $app;
		$this->down($rec, true);
		$app->dbmaster->query("DELETE FROM `container_deployment_status` WHERE `deployment_id` = ?", $rec['deployment_id']);
		if(!empty($rec['parent_domain_id'])) $this->d()->cleanup_network($rec['parent_domain_id']);
	}

	/** start / stop / restart, optionally of one service */
	public function control($rec, $op, $service = '') {
		$d = $this->d();
		$id = intval($rec['deployment_id']);
		$args = array($op);
		if($service !== '') {
			if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/', $service)) return false;
			$args[] = $service;
		}
		$d->lock();
		try {
			$cs = $this->containers($id);
			if($op != 'stop' && (empty($cs) || !is_file($this->workdir($id).'/compose.json'))) {
				return $this->do_apply($rec, array('action' => $op));
			}
			if($op == 'stop' && empty($cs)) {
				$this->set_status($id, array('user_stopped' => 'y', 'last_action' => $op, 'last_action_ts' => time()));
				return true;
			}
			if($this->compose($rec, $args, 300) != 0) return $this->fail($id, $op.' failed: '.$this->last_error, $op);
			$f = array('last_error' => '', 'last_action' => $op.($service !== '' ? ' '.$service : ''), 'last_action_ts' => time());
			if($service === '') $f['user_stopped'] = ($op == 'stop' ? 'y' : 'n');
			$this->set_status($id, $f);
		} finally {
			$d->unlock();
		}
		$this->refresh($rec);
		return true;
	}

	public function logs($rec, $lines = 300) {
		if(!is_file($this->workdir($rec['deployment_id']).'/compose.json')) return false;
		if($this->compose($rec, array('logs', '--no-color', '--timestamps', '--tail', (string)intval($lines)), 60) != 0) return false;
		$log = $this->last_output;
		if(strlen($log) > 196608) $log = substr($log, -196608);
		return $log;
	}

	/* ------------------------------------------------------------------ */
	/* Status refresh                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Writes the per service state (+ stats when given) to the status table.
	 * Returns the number of containers of the deployment, false on docker error.
	 */
	public function refresh($rec, $stats = null) {
		$id = intval($rec['deployment_id']);
		$cs = $this->containers($id);
		if($cs === false) return false;
		// only the monitor (which passes $stats) records history points, at a steady pace
		$record_history = ($stats !== null);
		if($stats === null) $stats = $this->stats_by_name();

		$services = array();
		$running = 0; $total_cpu = 0; $total_mem = 0; $restarting = false;
		foreach($cs as $c) {
			$l = isset($c['Config']['Labels']) ? $c['Config']['Labels'] : array();
			$st = isset($c['State']) ? $c['State'] : array();
			$name = ltrim($c['Name'], '/');
			$ports = array();
			if(!empty($c['HostConfig']['PortBindings'])) {
				foreach($c['HostConfig']['PortBindings'] as $cp => $binds) {
					foreach((array)$binds as $b) $ports[] = $b['HostIp'].':'.$b['HostPort'].' → '.$cp;
				}
			}
			$s = array(
				'service' => isset($l['com.docker.compose.service']) ? $l['com.docker.compose.service'] : $name,
				'container' => $name,
				'image' => isset($c['Config']['Image']) ? $c['Config']['Image'] : '',
				'state' => isset($st['Status']) ? $st['Status'] : 'unknown',
				'health' => isset($st['Health']['Status']) ? $st['Health']['Status'] : '',
				'exit_code' => isset($st['ExitCode']) ? intval($st['ExitCode']) : 0,
				'oom' => !empty($st['OOMKilled']),
				'started' => isset($st['StartedAt']) ? $st['StartedAt'] : '',
				'ports' => $ports,
				'cpu' => 0, 'mem' => 0, 'mem_limit' => isset($c['HostConfig']['Memory']) ? intval($c['HostConfig']['Memory']) : 0,
				'net_rx' => 0, 'net_tx' => 0, 'blk_read' => 0, 'blk_write' => 0, 'pids' => 0,
			);
			if(isset($stats[$name]) && $s['state'] == 'running') {
				$s = array_merge($s, $stats[$name]);
			}
			if($s['state'] == 'running') { $running++; $total_cpu += $s['cpu']; $total_mem += $s['mem']; }
			if($s['state'] == 'restarting') $restarting = true;
			$services[] = $s;
		}
		usort($services, function($a, $b) { return strcmp($a['service'], $b['service']); });

		$status = $this->get_status($id);
		if(count($cs) == 0) $state = (isset($status['user_stopped']) && $status['user_stopped'] == 'y') ? 'stopped' : 'missing';
		elseif($restarting) $state = 'restarting';
		elseif($running == count($cs)) $state = 'running';
		elseif($running == 0) $state = 'stopped';
		else $state = 'partial';
		// keep an error from the last action visible as long as not everything runs
		if(isset($status['state']) && $status['state'] == 'error' && $state != 'running') $state = 'error';
		if($rec['active'] != 'y') $state = 'disabled';

		$hist = (isset($status['history']) && $status['history'] != '') ? json_decode($status['history'], true) : array();
		if(!is_array($hist)) $hist = array();
		if($record_history && $stats !== array()) {
			$hist[] = array(time(), round($total_cpu, 2), $total_mem);
			if(count($hist) > self::HISTORY_MAX) $hist = array_slice($hist, -self::HISTORY_MAX);
		}

		$this->set_status($id, array('state' => $state, 'services' => json_encode($services), 'history' => json_encode($hist)));
		return count($cs);
	}

	/** docker stats keyed by container name */
	public function stats_by_name() {
		$d = $this->d();
		$res = array();
		if($d->docker(array('stats', '--no-stream', '--format', '{{json .}}'), null, 120) != 0) return $res;
		foreach(preg_split('/\r?\n/', trim($d->last_output)) as $line) {
			$j = json_decode($line, true);
			if(!is_array($j) || empty($j['Name'])) continue;
			$mem = explode('/', isset($j['MemUsage']) ? $j['MemUsage'] : '0B / 0B');
			$net = explode('/', isset($j['NetIO']) ? $j['NetIO'] : '0B / 0B');
			$blk = explode('/', isset($j['BlockIO']) ? $j['BlockIO'] : '0B / 0B');
			$res[$j['Name']] = array(
				'cpu' => round(floatval(str_replace('%', '', isset($j['CPUPerc']) ? $j['CPUPerc'] : '0')), 2),
				'mem' => container_docker::to_bytes($mem[0]),
				'net_rx' => container_docker::to_bytes($net[0]), 'net_tx' => container_docker::to_bytes(isset($net[1]) ? $net[1] : '0'),
				'blk_read' => container_docker::to_bytes($blk[0]), 'blk_write' => container_docker::to_bytes(isset($blk[1]) ? $blk[1] : '0'),
				'pids' => intval(isset($j['PIDs']) ? $j['PIDs'] : 0),
			);
		}
		return $res;
	}

	/* ------------------------------------------------------------------ */
	/* Backups                                                             */
	/* ------------------------------------------------------------------ */

	private function backup_dir($site, $id, $uid, $gid) {
		return $this->d()->safe_mkdir(rtrim($site['document_root'], '/').'/private', 'deployment-backups/'.intval($id), $uid, $gid);
	}

	private function site_ids($site) {
		$pw = posix_getpwnam($site['system_user']);
		$gr = posix_getgrnam($site['system_group']);
		if(!$pw || !$gr || $pw['uid'] < 1000 || $gr['gid'] < 1000) return false;
		return array(intval($pw['uid']), intval($gr['gid']));
	}

	/** "now" in the server's time zone (php-cli often runs without date.timezone) */
	private function local_now() {
		$tz = ini_get('date.timezone');
		if(!$tz && is_readable('/etc/timezone')) $tz = trim(file_get_contents('/etc/timezone'));
		if(!$tz && is_link('/etc/localtime') && preg_match('~zoneinfo/(.+)$~', readlink('/etc/localtime'), $m)) $tz = $m[1];
		try {
			return new DateTime('now', new DateTimeZone($tz ? $tz : 'UTC'));
		} catch(Exception $e) {
			return new DateTime('now', new DateTimeZone('UTC'));
		}
	}

	public function list_backups($rec) {
		$d = $this->d();
		$site = $d->get_site($rec['parent_domain_id']);
		if(!$site || !($ids = $this->site_ids($site))) return array();
		$dir = $this->backup_dir($site, $rec['deployment_id'], $ids[0], $ids[1]);
		$out = array();
		if($dir) {
			foreach(scandir($dir) as $f) {
				if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}\.tar\.gz$/', $f) || is_link($dir.'/'.$f) || !is_file($dir.'/'.$f)) continue;
				$out[] = array('file' => $f, 'size' => filesize($dir.'/'.$f), 'mtime' => filemtime($dir.'/'.$f));
			}
		}
		usort($out, function($a, $b) { return strcmp($b['file'], $a['file']); });
		$this->set_status($rec['deployment_id'], array('backups' => json_encode($out)));
		return $out;
	}

	/** tar.gz of the data dir; the containers are stopped meanwhile for consistent files */
	public function backup_create($rec) {
		$d = $this->d();
		$id = intval($rec['deployment_id']);
		$site = $d->get_site($rec['parent_domain_id']);
		if(!$site || !($ids = $this->site_ids($site))) return $this->fail($id, 'Website not found.', 'backup');
		$d->lock();
		try {
			$data = $d->safe_mkdir(rtrim($site['document_root'], '/').'/private', $this->data_rel($id), $ids[0], $ids[1]);
			$dir = $this->backup_dir($site, $id, $ids[0], $ids[1]);
			if(!$data || !$dir) return $this->fail($id, 'Backup directory could not be created (symlink in path?).', 'backup');

			$status = $this->get_status($id);
			$was_running = ($rec['active'] == 'y' && !(isset($status['user_stopped']) && $status['user_stopped'] == 'y') && is_file($this->workdir($id).'/compose.json'));
			if($was_running) $this->compose($rec, array('stop', '--timeout', '30'), 300);

			$file = $dir.'/'.$this->local_now()->format('Y-m-d_H-i-s').'.tar.gz';
			// O_EXCL: never follow a symlink the customer may have planted
			$fh = @fopen($file, 'x');
			$ok = false;
			$err = '';
			if($fh) {
				$proc = proc_open(array('tar', '-C', $data, '--numeric-owner', '-czf', '-', '.'), array(0 => array('file', '/dev/null', 'r'), 1 => $fh, 2 => array('pipe', 'w')), $pipes);
				if(is_resource($proc)) {
					$err = stream_get_contents($pipes[2]);
					fclose($pipes[2]);
					$rc = proc_close($proc);
					$ok = ($rc == 0 || $rc == 1); // 1 = files changed while reading
				}
				fclose($fh);
				@chown($file, $ids[0]);
				@chgrp($file, $ids[1]);
				@chmod($file, 0640);
				if(!$ok) @unlink($file);
			} else {
				$err = 'could not create '.$file;
			}

			if($was_running) $this->compose($rec, array('up', '--detach', '--remove-orphans'), 900);
			if(!$ok) return $this->fail($id, 'Backup failed: '.trim($err), 'backup');

			// retention
			$list = $this->list_backups($rec);
			foreach(array_slice($list, self::BACKUP_KEEP) as $old) @unlink($dir.'/'.$old['file']);
			$this->list_backups($rec);
			$this->set_status($id, array('last_error' => '', 'last_action' => 'backup', 'last_action_ts' => time()));
		} finally {
			$d->unlock();
		}
		$this->refresh($rec);
		return true;
	}

	/**
	 * Restores a backup: extracts it as the website user into a fresh
	 * directory and swaps it with the data dir. The old data is removed
	 * only after a successful extraction.
	 */
	public function backup_restore($rec, $file) {
		$d = $this->d();
		$id = intval($rec['deployment_id']);
		if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}\.tar\.gz$/', $file)) return false;
		$site = $d->get_site($rec['parent_domain_id']);
		if(!$site || !($ids = $this->site_ids($site))) return $this->fail($id, 'Website not found.', 'restore');
		$d->lock();
		try {
			$private = rtrim($site['document_root'], '/').'/private';
			$dir = $this->backup_dir($site, $id, $ids[0], $ids[1]);
			$parent = $d->safe_mkdir($private, 'deployments', $ids[0], $ids[1]);
			if(!$dir || !$parent || is_link($dir.'/'.$file) || !is_file($dir.'/'.$file)) return $this->fail($id, 'Backup '.$file.' not found.', 'restore');

			$this->compose($rec, array('down', '--remove-orphans', '--timeout', '20'), 300);

			$data = $parent.'/'.$id;
			$new = $parent.'/.restore-'.$id.'-'.time();
			$old = $parent.'/.old-'.$id.'-'.time();
			if(!@mkdir($new, 0750)) return $this->fail($id, 'Could not create restore directory.', 'restore');
			chown($new, $ids[0]);
			chgrp($new, $ids[1]);
			// unprivileged extraction: the archive is in a customer writable place
			$rc = $d->exec_cmd(array('setpriv', '--reuid='.$ids[0], '--regid='.$ids[1], '--clear-groups', '--',
				'tar', '-xzf', $dir.'/'.$file, '-C', $new, '--no-same-owner'), null, null, 1800);
			if($rc != 0) {
				$err = $d->last_error;
				$d->rmtree($new);
				$this->compose($rec, array('up', '--detach'), 900);
				return $this->fail($id, "Restore failed, the previous data was kept:\n".mb_substr($err, 0, 2000), 'restore');
			}
			if(is_dir($data) && !is_link($data)) rename($data, $old);
			rename($new, $data);
			if(is_dir($old)) $d->rmtree($old);
		} finally {
			$d->unlock();
		}
		$this->set_status($id, array('user_stopped' => 'n'));
		return $this->apply($rec, array('action' => 'restore'));
	}

	public function backup_delete($rec, $file) {
		$d = $this->d();
		if(!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}\.tar\.gz$/', $file)) return false;
		$site = $d->get_site($rec['parent_domain_id']);
		if(!$site || !($ids = $this->site_ids($site))) return false;
		$dir = $this->backup_dir($site, $rec['deployment_id'], $ids[0], $ids[1]);
		if($dir && (is_file($dir.'/'.$file) || is_link($dir.'/'.$file))) @unlink($dir.'/'.$file);
		$this->list_backups($rec);
		return true;
	}
}
