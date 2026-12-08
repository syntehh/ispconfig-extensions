<?php
/**
 * appinstaller - job queue on the server.
 *
 * server.php (plugin) and cron.php (monitor) only write a job file and start a detached worker;
 * the worker (worker.php) does the actual work with a lock per app.
 * Jobs: /var/lib/ispconfig-appinstaller/jobs/<id>.<microtime>.json (root, 0600)
 */

require_once __DIR__.'/appinstaller_core.inc.php';

class appinstaller_jobs {

	public static function dir() {
		$d = appinstaller_core::STATE_DIR.'/jobs';
		if(!is_dir($d)) mkdir($d, 0700, true);
		return $d;
	}

	public static function add($id, $action, $record = null) {
		$id = intval($id);
		if($id <= 0) return;
		$job = array('id' => $id, 'action' => $action, 'record' => $record, 'time' => time());
		$name = self::dir().'/'.$id.'.'.sprintf('%.6f', microtime(true)).'.json';
		file_put_contents($name.'.tmp', json_encode($job));
		chmod($name.'.tmp', 0600);
		rename($name.'.tmp', $name);
	}

	public static function jobs_for($id) {
		$files = glob(self::dir().'/'.intval($id).'.*.json');
		sort($files);
		return $files;
	}

	public static function pending_ids() {
		$ids = array();
		foreach(glob(self::dir().'/*.json') as $f) {
			if(preg_match('/^(\d+)\./', basename($f), $m)) $ids[intval($m[1])] = true;
		}
		return array_keys($ids);
	}

	public static function lock_file($id) {
		$d = appinstaller_core::STATE_DIR.'/locks';
		if(!is_dir($d)) mkdir($d, 0700, true);
		return $d.'/app'.intval($id).'.lock';
	}

	/** true when a worker currently holds the lock of this app */
	public static function is_locked($id) {
		$fp = @fopen(self::lock_file($id), 'c');
		if(!$fp) return false;
		$locked = !flock($fp, LOCK_EX | LOCK_NB);
		if(!$locked) flock($fp, LOCK_UN);
		fclose($fp);
		return $locked;
	}

	/** start a detached worker for an app (returns immediately) */
	public static function launch($id) {
		$php = (defined('PHP_BINARY') && PHP_BINARY && is_executable(PHP_BINARY) && strpos(basename(PHP_BINARY), 'php') === 0 && strpos(PHP_BINARY, 'fpm') === false) ? PHP_BINARY : '/usr/bin/php';
		$worker = __DIR__.'/worker.php';
		$log = appinstaller_core::STATE_DIR.'/logs/worker.log';
		$desc = array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $log, 'a'), 2 => array('file', $log, 'a'));
		$env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C.UTF-8', 'HOME' => '/root');
		foreach(array('HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'NO_PROXY', 'no_proxy') as $k) if(getenv($k) !== false && getenv($k) !== '') $env[$k] = getenv($k);
		$proc = @proc_open(array('/usr/bin/setsid', '-f', $php, $worker, (string)intval($id)), $desc, $pipes, '/', $env);
		if(is_resource($proc)) proc_close($proc);
	}

	/** the recipe object of an app */
	public static function recipe($inst) {
		$key = preg_replace('/[^a-z0-9_]/', '', (string)$inst['app_key']);
		$file = __DIR__.'/apps/'.$key.'.inc.php';
		if(!is_file($file)) throw new appinstaller_exception('No recipe for '.$key);
		require_once $file;
		$class = 'appinstaller_app_'.$key;
		return new $class($inst);
	}

	/** slots for parallel installations */
	protected static function acquire_slot() {
		global $app, $conf;
		$max = 2;
		$s = $app->dbmaster->queryOneRecord('SELECT max_parallel FROM appinstaller_server WHERE server_id = ?', $conf['server_id']);
		if($s && intval($s['max_parallel']) > 0) $max = intval($s['max_parallel']);
		for($i = 0; $i < $max; $i++) {
			$fp = fopen(appinstaller_core::STATE_DIR.'/locks/slot'.$i.'.lock', 'c');
			if($fp && flock($fp, LOCK_EX | LOCK_NB)) return $fp;
			if($fp) fclose($fp);
		}
		return null;
	}

	/** worker entry: process all jobs of one app */
	public static function run_worker($id) {
		global $app;
		$id = intval($id);
		$lock = fopen(self::lock_file($id), 'c');
		if(!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return; // another worker is busy with this app
		$slot = null;
		while(true) {
			$jobs = self::jobs_for($id);
			if(empty($jobs)) break;
			$file = $jobs[0];
			$job = json_decode((string)@file_get_contents($file), true);
			if(!is_array($job)) { @unlink($file); continue; }
			$action = $job['action'];

			if(in_array($action, array('install', 'retry'))) {
				// a later removal supersedes a pending installation
				foreach($jobs as $f) {
					$j = json_decode((string)@file_get_contents($f), true);
					if(is_array($j) && $j['action'] == 'remove') { @unlink($file); continue 2; }
				}
				if(!$slot) $slot = self::acquire_slot();
				if(!$slot) break; // all slots busy: the monitor starts us again
			}
			try {
				self::process($id, $job);
			} catch(Throwable $e) {
				$msg = $e->getMessage();
				// mask secrets of the app in the message
				try {
					$rec = is_array($job['record']) ? $job['record'] : $app->db->queryOneRecord('SELECT * FROM appinstaller_instance WHERE id = ?', $id);
					if($rec) {
						$m = $app->dbmaster->queryOneRecord('SELECT credentials FROM appinstaller_instance WHERE id = ?', $id);
						if($m && trim((string)$rec['credentials']) === '') $rec['credentials'] = $m['credentials'];
						$msg = self::recipe($rec)->mask($msg);
					}
				} catch(Throwable $x) { $msg = 'internal error (see /var/lib/ispconfig-appinstaller/logs)'; }
				$app->log('appinstaller job '.$action.' for app '.$id.' failed: '.$msg, LOGLEVEL_WARN);
				if($action != 'remove' && $action != 'web_stop') {
					try {
						$app->dbmaster->query("UPDATE appinstaller_status SET state = IF(state IN ('installing','queued','updating'), 'failed', state), message = ?, updated = ? WHERE instance_id = ?", mb_substr($msg, 0, 1000), time(), $id);
					} catch(Throwable $x) {}
				}
			}
			@unlink($file);
		}
		if($slot) { flock($slot, LOCK_UN); fclose($slot); }
		flock($lock, LOCK_UN);
		fclose($lock);
	}

	/**
	 * The website got (or lost) HTTPS or its domain changed: bring the app to the current address.
	 * Programs change their own configuration, containers get a new compose file and are recreated.
	 * A failure leaves the app in its previous state with a message (the app keeps working under the old address).
	 */
	protected static function update_url($r, $id) {
		global $app;
		$st = $app->dbmaster->queryOneRecord('SELECT state, url, log FROM appinstaller_status WHERE instance_id = ?', $id);
		if(!$st || !in_array($st['state'], array('installed', 'running', 'stopped'))) return;
		if($r->def['kind'] == 'service') return;
		$r->set_log($st['log']);
		$prev = $st['state'];
		$r->load_website();
		$old = (string)$st['url'];
		$new = $r->url();
		$r->log('== '.$r->tr('Adresse aktualisieren: ', 'Update address: ').($old !== '' ? $old : '?').' -> '.$new);
		$r->status('updating', 30, $r->tr('Aktualisiere die Adresse der App', 'Updating the address of the app'));
		try {
			if($r instanceof appinstaller_container) {
				$r->action('update_url');
				$prev = ($r->inst['run_state'] == 'stopped') ? 'stopped' : 'running';
			} else {
				$r->change_url($old, $new);
			}
			$r->log($r->tr('Adresse ist jetzt ', 'Address is now ').$new);
			$r->status($prev, 100, '', array('url' => $new, 'admin_url' => $r->admin_url(), 'message' => ''));
		} catch(Throwable $e) {
			$msg = $r->mask($e->getMessage());
			$r->log('!! '.$msg);
			$r->status($prev, 100, '', array('message' => mb_substr($r->tr('Adresse nicht aktualisiert: ', 'Address not updated: ').$msg, 0, 1000)));
		}
	}

	protected static function process($id, $job) {
		global $app;
		$action = $job['action'];
		if($action == 'remove') {
			$rec = $job['record'];
			if(!is_array($rec)) return;
			$st = $app->dbmaster->queryOneRecord('SELECT log FROM appinstaller_status WHERE instance_id = ?', $id);
			$r = self::recipe($rec);
			if($st) $r->set_log($st['log']);
			try {
				$r->remove();
			} finally {
				$app->dbmaster->query('DELETE FROM appinstaller_status WHERE instance_id = ?', $id);
				$dir = appinstaller_core::app_dir($id);
				if(is_dir($dir) && strpos(realpath($dir), appinstaller_core::STATE_DIR.'/apps/') === 0) {
					foreach(glob($dir.'/*') as $f) @unlink($f);
					@rmdir($dir);
				}
				$log = appinstaller_core::STATE_DIR.'/logs/app'.$id.'.log';
				if(is_file($log)) @rename($log, $log.'.removed');
			}
			return;
		}

		$inst = $app->db->queryOneRecord('SELECT * FROM appinstaller_instance WHERE id = ?', $id);
		if(!$inst) return;
		// run_state and credentials live in the master database (not in sys_datalog)
		$m = $app->dbmaster->queryOneRecord('SELECT run_state, credentials FROM appinstaller_instance WHERE id = ?', $id);
		if($m) {
			$inst['run_state'] = $m['run_state'];
			if(trim((string)$inst['credentials']) === '') $inst['credentials'] = $m['credentials'];
		}
		$r = self::recipe($inst);

		if($action == 'install' || $action == 'retry') {
			$st = $app->dbmaster->queryOneRecord('SELECT state, attempts FROM appinstaller_status WHERE instance_id = ?', $id);
			if($action == 'install' && $st && in_array($st['state'], array('installed', 'running', 'stopped'))) return;
			$attempts = $st ? intval($st['attempts']) + 1 : 1;
			$r->status('installing', 1, $r->tr('Installation gestartet', 'Installation started'), array('started' => time(), 'attempts' => $attempts, 'message' => ''));
			$r->install();
			return;
		}
		if($action == 'update_url') {
			self::update_url($r, $id);
			return;
		}
		if(in_array($action, array('start', 'stop', 'restart', 'update'))) {
			if(!($r instanceof appinstaller_container)) return;
			$st = $app->dbmaster->queryOneRecord('SELECT log FROM appinstaller_status WHERE instance_id = ?', $id);
			if($st) $r->set_log($st['log']);
			try {
				$r->log('== '.$action);
				$r->action($action);
				$r->status($action == 'stop' ? 'stopped' : 'running');
			} catch(Throwable $e) {
				$r->log('!! '.$e->getMessage());
				$r->status($action == 'stop' ? 'stopped' : 'running', null, null, array('message' => mb_substr($e->getMessage(), 0, 1000)));
			}
			return;
		}
		if($action == 'web_stop' || $action == 'web_start') {
			if(!($r instanceof appinstaller_container) || !is_file($r->compose_file())) return;
			if($action == 'web_stop') $r->compose(array('stop', '--timeout', '30'), array('timeout' => 300, 'quiet' => true));
			elseif($inst['run_state'] == 'running') {
				// only apps that are installed: a failed or unfinished installation must not be started
				$st = $app->dbmaster->queryOneRecord('SELECT state FROM appinstaller_status WHERE instance_id = ?', $id);
				if($st && in_array($st['state'], array('installed', 'running', 'stopped'))) { $r->load_website(); $r->compose(array('up', '-d'), array('timeout' => 600, 'quiet' => true)); }
			}
			return;
		}
	}
}
