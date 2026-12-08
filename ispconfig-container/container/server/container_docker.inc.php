<?php

/*
 * ISPConfig extension "container" - server side Docker driver.
 *
 * Loaded with $app->uses('container_docker') from the server plugin and the
 * monitor cronjob. All docker calls go through proc_open() with an argument
 * array, no shell is involved.
 *
 * Every container that ISPConfig manages carries these labels:
 *   ispconfig.managed=1, ispconfig.container_id, ispconfig.domain_id,
 *   ispconfig.server_id, ispconfig.spec (hash of the run spec)
 */

class container_docker {

	public $last_output = '';
	public $last_error = '';
	public $last_rc = 0;

	private $cfg_cache = null;
	private $lock_fp = null;
	private $lock_depth = 0;

	/*
	 * server.php (datalog, remote actions) and cron.php (monitor) run in
	 * parallel every minute. All changing operations are serialized with an
	 * exclusive lock so they never work on the same container at once.
	 */
	public function lock() {
		if($this->lock_depth++ > 0) return;
		$this->lock_fp = fopen(sys_get_temp_dir().'/ispconfig-container.lock', 'c');
		if($this->lock_fp) flock($this->lock_fp, LOCK_EX);
	}

	public function unlock() {
		if(--$this->lock_depth > 0) return;
		if($this->lock_fp) {
			flock($this->lock_fp, LOCK_UN);
			fclose($this->lock_fp);
			$this->lock_fp = null;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Process helpers                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Runs a command without a shell. $cmd is an argument array.
	 * Returns the exit code, stdout in $this->last_output, stderr in $this->last_error.
	 */
	public function exec_cmd(array $cmd, $stdin = null, $env = null, $timeout = 900) {
		global $app;

		$descriptors = array(
			0 => array('pipe', 'r'),
			1 => array('pipe', 'w'),
			2 => array('pipe', 'w'),
		);
		$this->last_output = '';
		$this->last_error = '';
		$this->last_rc = -1;

		$proc = @proc_open($cmd, $descriptors, $pipes, null, $env);
		if(!is_resource($proc)) {
			$this->last_error = 'Could not execute '.$cmd[0];
			return -1;
		}
		if($stdin !== null) fwrite($pipes[0], $stdin);
		fclose($pipes[0]);

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$start = time();
		$out = '';
		$err = '';
		while(true) {
			$r = array($pipes[1], $pipes[2]);
			$w = null;
			$e = null;
			if(@stream_select($r, $w, $e, 1) === false) break;
			foreach($r as $pipe) {
				$chunk = fread($pipe, 65536);
				if($chunk === false) continue;
				if($pipe === $pipes[1]) $out .= $chunk; else $err .= $chunk;
			}
			$status = proc_get_status($proc);
			if(!$status['running']) {
				// drain
				$out .= stream_get_contents($pipes[1]);
				$err .= stream_get_contents($pipes[2]);
				$this->last_rc = $status['exitcode'];
				break;
			}
			if($timeout > 0 && time() - $start > $timeout) {
				proc_terminate($proc, 9);
				$err .= "\nTimeout after ".$timeout.'s';
				$this->last_rc = 124;
				break;
			}
		}
		fclose($pipes[1]);
		fclose($pipes[2]);
		$rc = proc_close($proc);
		if($this->last_rc === -1) $this->last_rc = $rc;

		$this->last_output = $out;
		$this->last_error = trim($err);

		$app->log('container: exec '.$this->redact(implode(' ', $cmd)).' -> rc '.$this->last_rc, LOGLEVEL_DEBUG);
		return $this->last_rc;
	}

	private function redact($s) {
		return preg_replace('/(--password\S*\s+)\S+/', '$1***', $s);
	}

	public function docker(array $args, $stdin = null, $timeout = 900) {
		$cfg = $this->server_config();
		$bin = ($cfg && !empty($cfg['docker_binary'])) ? $cfg['docker_binary'] : '/usr/bin/docker';
		array_unshift($args, $bin);
		return $this->exec_cmd($args, $stdin, null, $timeout);
	}

	/* ------------------------------------------------------------------ */
	/* Configuration and lookups                                           */
	/* ------------------------------------------------------------------ */

	/** Settings of this server from the master table container_server. */
	public function server_config($reload = false) {
		global $app, $conf;
		if($this->cfg_cache !== null && !$reload) return $this->cfg_cache;
		$rec = $app->dbmaster->queryOneRecord("SELECT * FROM `container_server` WHERE `server_id` = ?", $conf['server_id']);
		if(!is_array($rec) || empty($rec)) {
			$this->cfg_cache = false;
			return false;
		}
		// Only absolute paths for the binary, fall back to the default otherwise
		if(empty($rec['docker_binary']) || substr($rec['docker_binary'], 0, 1) !== '/' || !preg_match('~^/[A-Za-z0-9._/-]+$~', $rec['docker_binary'])) {
			$rec['docker_binary'] = '/usr/bin/docker';
		}
		if(!filter_var($rec['bind_ip'], FILTER_VALIDATE_IP)) $rec['bind_ip'] = '127.0.0.1';
		if(!preg_match('/^[0-9]{1,6}[kmg]$/', $rec['log_max_size'])) $rec['log_max_size'] = '10m';
		$this->cfg_cache = $rec;
		return $rec;
	}

	public function enabled() {
		$cfg = $this->server_config();
		return ($cfg && $cfg['active'] == 'y');
	}

	public function get_site($domain_id) {
		global $app;
		$site = $app->db->queryOneRecord("SELECT `domain_id`, `domain`, `document_root`, `system_user`, `system_group`, `sys_groupid`, `server_id`, `active` FROM `web_domain` WHERE `domain_id` = ?", $domain_id);
		if(!is_array($site) || empty($site['domain_id'])) return false;
		return $site;
	}

	public function docker_name($container_id) {
		return 'ispc-'.intval($container_id);
	}

	public function network_name($domain_id) {
		return 'ispc-web'.intval($domain_id);
	}

	/** Base data directory of a container below the website. */
	public function data_dir($site, $name) {
		return rtrim($site['document_root'], '/').'/private/containers/'.$name;
	}

	/* ------------------------------------------------------------------ */
	/* Status table                                                        */
	/* ------------------------------------------------------------------ */

	public function set_status($container_id, array $fields) {
		global $app, $conf;
		$allowed = array('docker_id', 'state', 'health', 'status_text', 'image_id', 'started_at', 'cpu_percent',
			'mem_usage', 'mem_limit', 'net_rx', 'net_tx', 'blk_read', 'blk_write', 'pids', 'user_stopped',
			'last_action', 'last_action_ts', 'last_error', 'log_tail', 'log_updated');
		$fields['updated'] = time();
		$cols = array('container_id', 'server_id');
		$vals = array(intval($container_id), intval($conf['server_id']));
		$upd = array('`server_id` = VALUES(`server_id`)');
		foreach($fields as $k => $v) {
			if($k != 'updated' && !in_array($k, $allowed)) continue;
			$cols[] = $k;
			$vals[] = $v;
			$upd[] = '`'.$k.'` = VALUES(`'.$k.'`)';
		}
		$sql = 'INSERT INTO `container_status` (`'.implode('`,`', $cols).'`) VALUES ('.implode(',', array_fill(0, count($cols), '?')).') ON DUPLICATE KEY UPDATE '.implode(', ', $upd);
		$params = array_merge(array($sql), $vals);
		call_user_func_array(array($app->dbmaster, 'query'), $params);
	}

	public function get_status($container_id) {
		global $app;
		$r = $app->dbmaster->queryOneRecord("SELECT * FROM `container_status` WHERE `container_id` = ?", $container_id);
		return is_array($r) ? $r : array();
	}

	public function delete_status($container_id) {
		global $app, $conf;
		$app->dbmaster->query("DELETE FROM `container_status` WHERE `container_id` = ? AND `server_id` = ?", $container_id, $conf['server_id']);
	}

	private function fail($container_id, $msg, $action = '') {
		global $app;
		$app->log('container '.$container_id.': '.$msg, LOGLEVEL_WARN);
		$f = array('state' => 'error', 'last_error' => mb_substr($msg, 0, 4000));
		if($action != '') { $f['last_action'] = $action; $f['last_action_ts'] = time(); }
		$this->set_status($container_id, $f);
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Docker objects                                                      */
	/* ------------------------------------------------------------------ */

	/** docker inspect of one container, false if it does not exist */
	public function inspect($name) {
		if($this->docker(array('container', 'inspect', $name), null, 60) != 0) return false;
		$j = json_decode($this->last_output, true);
		return (is_array($j) && isset($j[0])) ? $j[0] : false;
	}

	public function image_id($image) {
		if($this->docker(array('image', 'inspect', '--format', '{{.Id}}', $image), null, 60) != 0) return false;
		return trim($this->last_output);
	}

	public function ensure_network($domain_id) {
		$net = $this->network_name($domain_id);
		if($this->docker(array('network', 'inspect', $net), null, 60) == 0) return true;
		$rc = $this->docker(array('network', 'create', '--driver', 'bridge',
			'--label', 'ispconfig.managed=1', '--label', 'ispconfig.domain_id='.intval($domain_id), $net), null, 60);
		return ($rc == 0);
	}

	/** Removes the website network when no container uses it anymore. */
	public function cleanup_network($domain_id) {
		$net = $this->network_name($domain_id);
		if($this->docker(array('network', 'inspect', '--format', '{{len .Containers}}', $net), null, 60) != 0) return;
		if(intval(trim($this->last_output)) == 0) {
			$this->docker(array('network', 'rm', $net), null, 60);
		}
	}

	/**
	 * Pulls an image. With a registry, the credentials are used through a
	 * throw-away client config, so no login is stored on the server.
	 */
	public function pull($rec) {
		global $app;
		$image = $rec['image'];
		$registry = null;
		if(intval($rec['registry_id']) > 0) {
			$registry = $app->dbmaster->queryOneRecord("SELECT * FROM `container_registry` WHERE `registry_id` = ? AND `active` = 'y'", $rec['registry_id']);
			if(!is_array($registry) || empty($registry)) {
				$this->last_error = 'Registry '.$rec['registry_id'].' not found or inactive.';
				return false;
			}
			// The registry must belong to the owner of the container (or the admin)
			if($registry['sys_groupid'] != $rec['sys_groupid'] && $registry['sys_groupid'] != 1 && $registry['sys_userid'] != 1) {
				$this->last_error = 'Registry does not belong to the owner of the container.';
				return false;
			}
		}

		if($registry) {
			$cfgdir = sys_get_temp_dir().'/ispc-container-'.bin2hex(random_bytes(8));
			if(!@mkdir($cfgdir, 0700)) {
				$this->last_error = 'Could not create temporary docker config dir.';
				return false;
			}
			$rc = $this->docker(array('--config', $cfgdir, 'login', $registry['registry_host'], '--username', $registry['username'], '--password-stdin'), $registry['password'], 120);
			if($rc != 0) {
				$err = 'Registry login failed: '.$this->last_error;
				$this->rmtree($cfgdir);
				$this->last_error = $err;
				return false;
			}
			$rc = $this->docker(array('--config', $cfgdir, 'pull', '--quiet', $image), null, 1800);
			$err = $this->last_error;
			$this->docker(array('--config', $cfgdir, 'logout', $registry['registry_host']), null, 60);
			$this->rmtree($cfgdir);
			$this->last_error = $err;
			return ($rc == 0);
		}

		return ($this->docker(array('pull', '--quiet', $image), null, 1800) == 0);
	}

	public function rmtree($dir) {
		if(!is_dir($dir) || is_link($dir)) return;
		foreach(scandir($dir) as $f) {
			if($f == '.' || $f == '..') continue;
			$p = $dir.'/'.$f;
			if(is_dir($p) && !is_link($p)) $this->rmtree($p); else @unlink($p);
		}
		@rmdir($dir);
	}

	/* ------------------------------------------------------------------ */
	/* Data directories                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Creates $base/$rel one level at a time, owned by the website user.
	 * Refuses symlinks on the whole way from <docroot>/private on, so a
	 * customer can not point a volume at a path outside of his website.
	 */
	public function safe_mkdir($root, $rel, $uid, $gid) {
		$path = rtrim($root, '/');
		if(!is_dir($path) || is_link($path)) return false;
		if($rel === '') return $path;
		foreach(explode('/', trim($rel, '/')) as $seg) {
			if($seg === '' || $seg === '.' || $seg === '..') return false;
			$path .= '/'.$seg;
			if(is_link($path)) return false;
			if(!file_exists($path)) {
				if(!@mkdir($path, 0750)) return false;
				@chown($path, $uid);
				@chgrp($path, $gid);
			} elseif(!is_dir($path)) {
				return false;
			}
		}
		return $path;
	}

	/** Prepares all bind mounts. Returns list of [src, target, readonly] or false. */
	public function prepare_volumes($rec, $site, $uid, $gid, &$error) {
		$vol = container_spec::parse_volumes($rec['volumes'], true);
		if(!empty($vol['errors'])) {
			$error = implode(' ', $vol['errors']);
			return false;
		}
		$private = rtrim($site['document_root'], '/').'/private';
		if(!is_dir($private) || is_link($private)) {
			$error = 'Website directory '.$private.' does not exist.';
			return false;
		}
		$base = $this->safe_mkdir($private, 'containers/'.$rec['name'], $uid, $gid);
		if($base === false) {
			$error = 'Could not create the container data directory (symlink in path?).';
			return false;
		}
		$owner = $this->get_owner($rec);
		$mounts = array();
		foreach($vol['items'] as $v) {
			if($v['absolute']) {
				// Absolute host paths are only accepted from records created by the admin
				if(!$owner['is_admin']) {
					$error = 'Absolute volume source '.$v['source'].' is only allowed for admin containers.';
					return false;
				}
				if(!file_exists($v['source'])) {
					$error = 'Volume source '.$v['source'].' does not exist.';
					return false;
				}
				$src = $v['source'];
			} else {
				$src = $this->safe_mkdir($base, $v['source'], $uid, $gid);
				if($src === false) {
					$error = 'Could not create volume directory '.$v['source'].' (symlink in path?).';
					return false;
				}
				// Final check: the real path must be what we built
				if(realpath($src) !== $src) {
					$error = 'Volume path '.$v['source'].' resolves outside of the data directory.';
					return false;
				}
			}
			$mounts[] = array($src, $v['target'], $v['readonly']);
		}
		return $mounts;
	}

	/**
	 * Admin-only options (absolute host paths, image user without server
	 * permission) are honoured only on records the panel marked as
	 * admin_locked. The panel sets that flag only for admin users and
	 * refuses edits of such records by clients.
	 */
	public function get_owner($rec) {
		return array('is_admin' => (isset($rec['admin_locked']) && $rec['admin_locked'] == 'y'));
	}

	/* ------------------------------------------------------------------ */
	/* Run spec                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Builds the docker run argument list for a record.
	 * Returns array('args' => [...], 'env' => string, 'hash' => sha1) or false ($error set).
	 */
	public function build_spec($rec, $site, &$error) {
		$cfg = $this->server_config();
		$id = intval($rec['container_id']);

		if(!container_spec::valid_name($rec['name'])) { $error = 'Invalid container name.'; return false; }
		if(!container_spec::valid_image($rec['image'])) { $error = 'Invalid image reference.'; return false; }

		$pw = posix_getpwnam($site['system_user']);
		$gr = posix_getgrnam($site['system_group']);
		if(!$pw || !$gr) { $error = 'Website user/group '.$site['system_user'].':'.$site['system_group'].' not found.'; return false; }
		$uid = intval($pw['uid']);
		$gid = intval($gr['gid']);
		if($uid < 1000 || $gid < 1000) { $error = 'Refusing to run a container with a system uid/gid.'; return false; }

		$mounts = $this->prepare_volumes($rec, $site, $uid, $gid, $error);
		if($mounts === false) return false;

		$env = container_spec::parse_env($rec['env']);
		if(!empty($env['errors'])) { $error = implode(' ', $env['errors']); return false; }
		$cmd = container_spec::parse_command($rec['command']);
		if(!empty($cmd['errors'])) { $error = implode(' ', $cmd['errors']); return false; }

		$mem = max(16, intval($rec['memory_limit']));
		$cpu = max(1, intval($rec['cpu_limit']));

		$args = array('run', '--detach',
			'--name', $this->docker_name($id),
			'--hostname', $rec['name'],
			'--network', $this->network_name($rec['parent_domain_id']),
			'--network-alias', $rec['name'],
			'--label', 'ispconfig.managed=1',
			'--label', 'ispconfig.container_id='.$id,
			'--label', 'ispconfig.domain_id='.intval($rec['parent_domain_id']),
			'--label', 'ispconfig.server_id='.intval($rec['server_id']),
			'--restart', in_array($rec['restart_policy'], array('no', 'on-failure', 'always', 'unless-stopped')) ? $rec['restart_policy'] : 'unless-stopped',
			'--memory', $mem.'m',
			'--memory-swap', $mem.'m',
			'--cpus', sprintf('%.2F', $cpu / 100),
			'--pids-limit', (string)max(32, intval($cfg['pids_limit'])),
			'--security-opt', 'no-new-privileges',
			'--log-driver', 'json-file',
			'--log-opt', 'max-size='.$cfg['log_max_size'],
			'--log-opt', 'max-file=3',
		);

		$owner = $this->get_owner($rec);
		$image_user = ($rec['run_as_site_user'] == 'n' && ($cfg['allow_image_user'] == 'y' || $owner['is_admin']));
		if($image_user) {
			// Keep the Docker default capabilities minus the ones a web service never needs
			foreach(array('NET_RAW', 'MKNOD', 'AUDIT_WRITE', 'SYS_CHROOT', 'SETFCAP') as $cap) {
				$args[] = '--cap-drop';
				$args[] = $cap;
			}
		} else {
			$args[] = '--user';
			$args[] = $uid.':'.$gid;
			$args[] = '--cap-drop';
			$args[] = 'ALL';
		}

		if($cfg['allow_host_gateway'] == 'y') {
			$args[] = '--add-host';
			$args[] = 'host.docker.internal:host-gateway';
		}

		foreach(container_spec::parse_port_map($rec['port_map']) as $p) {
			if($p['host'] < intval($cfg['port_min']) || $p['host'] > intval($cfg['port_max'])) {
				$error = 'Host port '.$p['host'].' is outside of the configured range.';
				return false;
			}
			$args[] = '--publish';
			$args[] = $cfg['bind_ip'].':'.$p['host'].':'.$p['container'].'/'.$p['proto'];
		}

		foreach($mounts as $m) {
			$args[] = '--mount';
			$args[] = 'type=bind,source='.$m[0].',target='.$m[1].($m[2] ? ',readonly' : '');
		}

		$env_content = '';
		foreach($env['items'] as $k => $v) $env_content .= $k.'='.$v."\n";

		if(trim($rec['entrypoint']) !== '') {
			$args[] = '--entrypoint';
			$args[] = trim($rec['entrypoint']);
		}

		$hash_src = json_encode(array($args, sha1($env_content), $rec['image'], $cmd['items']));
		$hash = substr(sha1($hash_src), 0, 16);
		$args[] = '--label';
		$args[] = 'ispconfig.spec='.$hash;

		// --env-file is inserted at run time (temporary file), after the options
		$tail = array_merge(array($rec['image']), $cmd['items']);

		return array('args' => $args, 'tail' => $tail, 'env' => $env_content, 'hash' => $hash);
	}

	/* ------------------------------------------------------------------ */
	/* Lifecycle                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Brings the container in line with its record.
	 * $opt: recreate (bool), pull (bool), action (string for the status)
	 */
	public function apply($rec, $opt = array()) {
		$this->lock();
		try {
			return $this->do_apply($rec, $opt);
		} finally {
			$this->unlock();
		}
	}

	private function do_apply($rec, $opt) {
		global $app, $conf;

		$id = intval($rec['container_id']);
		$action = isset($opt['action']) ? $opt['action'] : 'apply';
		$name = $this->docker_name($id);

		if($rec['server_id'] != $conf['server_id']) return true;
		if(!$this->enabled()) return $this->fail($id, 'Containers are not enabled for this server (Container > Server settings).', $action);

		$site = $this->get_site($rec['parent_domain_id']);
		if(!$site) return $this->fail($id, 'Website '.$rec['parent_domain_id'].' not found on this server.', $action);

		if($rec['active'] != 'y' || $site['active'] != 'y') {
			if($this->inspect($name)) $this->docker(array('rm', '--force', $name), null, 120);
			$this->set_status($id, array('state' => 'disabled', 'status_text' => '', 'docker_id' => '', 'last_error' => '', 'last_action' => $action, 'last_action_ts' => time(),
				'cpu_percent' => 0, 'mem_usage' => 0, 'pids' => 0));
			$this->cleanup_network($rec['parent_domain_id']);
			return true;
		}

		$error = '';
		$spec = $this->build_spec($rec, $site, $error);
		if($spec === false) return $this->fail($id, $error, $action);

		if(!$this->ensure_network($rec['parent_domain_id'])) return $this->fail($id, 'Could not create the website network: '.$this->last_error, $action);

		$existing = $this->inspect($name);
		$status = $this->get_status($id);

		// Image: pull when asked or when it is not on the server yet
		$old_image_id = ($existing && isset($existing['Image'])) ? $existing['Image'] : '';
		$have_image = $this->image_id($rec['image']);
		if(!empty($opt['pull']) || $have_image === false) {
			$this->set_status($id, array('state' => 'pulling', 'last_action' => $action, 'last_action_ts' => time()));
			if(!$this->pull($rec)) return $this->fail($id, 'Image pull failed: '.$this->last_error, $action);
			$have_image = $this->image_id($rec['image']);
		}
		$image_changed = ($old_image_id !== '' && $have_image !== false && $old_image_id !== $have_image);

		if($existing) {
			$cur_hash = isset($existing['Config']['Labels']['ispconfig.spec']) ? $existing['Config']['Labels']['ispconfig.spec'] : '';
			if($cur_hash === $spec['hash'] && empty($opt['recreate']) && !$image_changed) {
				// Unchanged: only make sure it runs (unless the customer stopped it)
				$running = !empty($existing['State']['Running']);
				$user_stopped = (isset($status['user_stopped']) && $status['user_stopped'] == 'y');
				if(!$running && !$user_stopped) {
					if($this->docker(array('start', $name), null, 120) != 0) return $this->fail($id, 'Start failed: '.$this->last_error, $action);
				}
				$this->refresh_one($id, $action);
				return true;
			}
			if($this->docker(array('rm', '--force', $name), null, 120) != 0) return $this->fail($id, 'Could not remove the old container: '.$this->last_error, $action);
		}

		// Write env file (mode 0600, removed right after docker run read it)
		$env_file = tempnam(sys_get_temp_dir(), 'ispc-env-');
		chmod($env_file, 0600);
		file_put_contents($env_file, $spec['env']);
		$args = array_merge($spec['args'], array('--env-file', $env_file), $spec['tail']);
		$rc = $this->docker($args, null, 300);
		$out = trim($this->last_output);
		$err = $this->last_error;
		@unlink($env_file);

		if($rc != 0) {
			// a half created container would block the next try
			$this->docker(array('rm', '--force', $name), null, 60);
			return $this->fail($id, 'docker run failed: '.$err, $action);
		}

		$this->set_status($id, array('docker_id' => substr($out, 0, 64), 'user_stopped' => 'n', 'last_error' => '', 'last_action' => $action, 'last_action_ts' => time()));
		$this->refresh_one($id, $action);
		return true;
	}

	/** Removes the container of a record (data directory stays). */
	public function remove($rec) {
		$this->lock();
		try {
			return $this->do_remove($rec);
		} finally {
			$this->unlock();
		}
	}

	private function do_remove($rec) {
		$id = intval($rec['container_id']);
		$name = $this->docker_name($id);
		if($this->inspect($name)) {
			$this->docker(array('rm', '--force', $name), null, 120);
		}
		$this->delete_status($id);
		if(!empty($rec['parent_domain_id'])) $this->cleanup_network($rec['parent_domain_id']);
		return true;
	}

	/** Removes a managed docker container by its docker id (record is gone). */
	public function remove_orphan($docker_id, $container_id, $domain_id) {
		if(!preg_match('/^[a-f0-9]{12,64}$/', $docker_id)) return false;
		$this->lock();
		try {
			$this->docker(array('rm', '--force', $docker_id), null, 120);
			$this->delete_status($container_id);
			if($domain_id > 0) $this->cleanup_network($domain_id);
		} finally {
			$this->unlock();
		}
		return true;
	}

	/** start / stop / restart from the panel */
	public function control($rec, $op) {
		$this->lock();
		try {
			return $this->do_control($rec, $op);
		} finally {
			$this->unlock();
		}
	}

	private function do_control($rec, $op) {
		$id = intval($rec['container_id']);
		$name = $this->docker_name($id);
		if(!$this->inspect($name)) {
			if($op == 'stop') {
				$this->set_status($id, array('user_stopped' => 'y', 'last_action' => $op, 'last_action_ts' => time()));
				return true;
			}
			// not there yet: (re)create it
			$this->set_status($id, array('user_stopped' => 'n'));
			return $this->apply($rec, array('action' => $op));
		}
		$args = array($op, $name);
		if($this->docker($args, null, 180) != 0) return $this->fail($id, $op.' failed: '.$this->last_error, $op);
		$this->set_status($id, array('user_stopped' => ($op == 'stop' ? 'y' : 'n'), 'last_error' => '', 'last_action' => $op, 'last_action_ts' => time()));
		$this->refresh_one($id, $op);
		return true;
	}

	/** Updates the status row of one container from docker inspect. */
	public function refresh_one($container_id, $action = '') {
		$c = $this->inspect($this->docker_name($container_id));
		if(!$c) {
			$this->set_status($container_id, array('state' => 'missing', 'docker_id' => ''));
			return;
		}
		$this->set_status($container_id, $this->status_from_inspect($c));
	}

	public function status_from_inspect($c) {
		$st = isset($c['State']) ? $c['State'] : array();
		$f = array(
			'docker_id' => substr($c['Id'], 0, 64),
			'state' => isset($st['Status']) ? substr($st['Status'], 0, 20) : 'unknown',
			'health' => isset($st['Health']['Status']) ? substr($st['Health']['Status'], 0, 20) : '',
			'image_id' => isset($c['Image']) ? substr($c['Image'], 0, 128) : '',
			'started_at' => isset($st['StartedAt']) ? substr($st['StartedAt'], 0, 40) : '',
		);
		$txt = '';
		if(!empty($st['OOMKilled'])) $txt = 'OOM killed (memory limit too low?)';
		elseif(isset($st['Status']) && $st['Status'] == 'exited') $txt = 'Exit code '.intval($st['ExitCode']).(!empty($st['Error']) ? ': '.$st['Error'] : '');
		elseif(isset($st['Status']) && $st['Status'] == 'restarting') $txt = 'Restarting (crash loop?)';
		$f['status_text'] = mb_substr($txt, 0, 255);
		if(isset($st['Status']) && $st['Status'] != 'running') {
			$f['cpu_percent'] = 0;
			$f['mem_usage'] = 0;
			$f['pids'] = 0;
		}
		return $f;
	}

	/** Last log lines (stdout + stderr) of a container */
	public function logs($container_id, $lines = 300) {
		$rc = $this->docker(array('logs', '--tail', (string)intval($lines), '--timestamps', $this->docker_name($container_id)), null, 60);
		if($rc != 0) return false;
		// docker logs writes the container's stderr to our stderr; interleave is lost, keep both
		$log = $this->last_output;
		if($this->last_error !== '') {
			$log = $this->merge_logs($this->last_output, $this->last_error);
		}
		if(strlen($log) > 131072) $log = substr($log, -131072);
		return $log;
	}

	/** Merges two timestamped log streams by their RFC3339 prefix. */
	private function merge_logs($a, $b) {
		$all = array();
		foreach(array($a, $b) as $s) {
			foreach(preg_split('/\r?\n/', $s) as $line) {
				if($line !== '') $all[] = $line;
			}
		}
		usort($all, function($x, $y) { return strcmp(substr($x, 0, 30), substr($y, 0, 30)); });
		return implode("\n", $all)."\n";
	}

	/* ------------------------------------------------------------------ */
	/* Stats                                                               */
	/* ------------------------------------------------------------------ */

	/** "1.5MiB" / "3.2kB" / "12B" -> bytes */
	public static function to_bytes($s) {
		$s = trim($s);
		if(!preg_match('/^([0-9.]+)\s*([kKMGTP]?i?)B?$/', $s, $m)) return 0;
		$n = floatval($m[1]);
		$u = strtolower($m[2]);
		$mul = array('' => 1, 'k' => 1000, 'm' => 1000000, 'g' => 1000000000, 't' => 1000000000000,
			'ki' => 1024, 'mi' => 1048576, 'gi' => 1073741824, 'ti' => 1099511627776);
		return (int)round($n * (isset($mul[$u]) ? $mul[$u] : 1));
	}

	/** docker stats for all running managed containers: [container_id => fields] */
	public function stats() {
		$res = array();
		if($this->docker(array('stats', '--no-stream', '--format', '{{json .}}'), null, 120) != 0) return $res;
		foreach(preg_split('/\r?\n/', trim($this->last_output)) as $line) {
			$j = json_decode($line, true);
			if(!is_array($j) || empty($j['Name'])) continue;
			if(!preg_match('/^ispc-([0-9]+)$/', $j['Name'], $m)) continue;
			$mem = explode('/', isset($j['MemUsage']) ? $j['MemUsage'] : '0B / 0B');
			$net = explode('/', isset($j['NetIO']) ? $j['NetIO'] : '0B / 0B');
			$blk = explode('/', isset($j['BlockIO']) ? $j['BlockIO'] : '0B / 0B');
			$res[intval($m[1])] = array(
				'cpu_percent' => round(floatval(str_replace('%', '', isset($j['CPUPerc']) ? $j['CPUPerc'] : '0')), 2),
				'mem_usage' => self::to_bytes($mem[0]),
				'mem_limit' => self::to_bytes(isset($mem[1]) ? $mem[1] : '0'),
				'net_rx' => self::to_bytes($net[0]),
				'net_tx' => self::to_bytes(isset($net[1]) ? $net[1] : '0'),
				'blk_read' => self::to_bytes($blk[0]),
				'blk_write' => self::to_bytes(isset($blk[1]) ? $blk[1] : '0'),
				'pids' => intval(isset($j['PIDs']) ? $j['PIDs'] : 0),
			);
		}
		return $res;
	}

	/** All managed containers of this server: [container_id => inspect] */
	public function managed() {
		global $conf;
		$res = array();
		if($this->docker(array('ps', '--all', '--quiet', '--no-trunc', '--filter', 'label=ispconfig.managed=1', '--filter', 'label=ispconfig.server_id='.intval($conf['server_id'])), null, 60) != 0) return false;
		$ids = array_filter(array_map('trim', preg_split('/\r?\n/', $this->last_output)));
		if(empty($ids)) return $res;
		if($this->docker(array_merge(array('container', 'inspect'), array_values($ids)), null, 120) != 0) return false;
		$j = json_decode($this->last_output, true);
		if(!is_array($j)) return false;
		foreach($j as $c) {
			$cid = isset($c['Config']['Labels']['ispconfig.container_id']) ? intval($c['Config']['Labels']['ispconfig.container_id']) : 0;
			if($cid > 0) $res[$cid] = $c;
		}
		return $res;
	}
}
