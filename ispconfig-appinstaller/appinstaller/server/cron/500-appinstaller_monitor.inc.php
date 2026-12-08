<?php
/**
 * ISPConfig extension "appinstaller" - monitor (every minute).
 *  - reports Docker/PHP availability of the server to the panel
 *  - starts workers for queued jobs (all slots busy, worker died, …)
 *  - status, statistics and logs of container apps, self-healing, stop when stopped in the panel
 *  - removes containers of apps that no longer exist
 */
class cronjob_appinstaller_monitor extends cronjob {

	protected $_schedule = '* * * * *';
	protected $_run_at_new = true;

	public function onRunJob() {
		global $app, $conf;
		if(!is_file('/usr/local/ispconfig/extensions/appinstaller/active')) return;
		$lib = '/usr/local/ispconfig/server/lib/appinstaller';
		if(!is_file($lib.'/appinstaller_jobs.inc.php')) return;
		require_once $lib.'/appinstaller_jobs.inc.php';
		require_once $lib.'/appinstaller_program.inc.php';
		require_once $lib.'/appinstaller_container.inc.php';
		$server_id = intval($conf['server_id']);

		try { $this->report_server($server_id); } catch(Throwable $e) { $app->log('appinstaller monitor: '.$e->getMessage(), LOGLEVEL_WARN); }

		// 1. queued jobs without a running worker
		foreach(appinstaller_jobs::pending_ids() as $id) {
			if(!appinstaller_jobs::is_locked($id)) appinstaller_jobs::launch($id);
		}

		// 2. status rows that wait or hang
		$rows = $app->dbmaster->queryAllRecords("SELECT instance_id, state, updated FROM appinstaller_status WHERE server_id = ? AND state IN ('queued','installing','updating','removing')", $server_id);
		foreach($rows as $r) {
			$id = intval($r['instance_id']);
			if(appinstaller_jobs::is_locked($id) || count(appinstaller_jobs::jobs_for($id))) continue;
			$age = time() - intval($r['updated']);
			$exists = $app->db->queryOneRecord('SELECT id FROM appinstaller_instance WHERE id = ?', $id);
			if($r['state'] == 'queued' && $exists && $age > 120) {
				// the datalog event was missed (e.g. extension updated meanwhile): queue the installation again
				appinstaller_jobs::add($id, 'install');
				appinstaller_jobs::launch($id);
			} elseif(in_array($r['state'], array('installing', 'updating')) && $age > 300) {
				$app->dbmaster->query("UPDATE appinstaller_status SET state = 'failed', message = ?, updated = ? WHERE instance_id = ?", 'Worker stopped unexpectedly (server restart?). Please retry.', time(), $id);
			} elseif($r['state'] == 'removing' && !$exists && $age > 600) {
				$app->dbmaster->query('DELETE FROM appinstaller_status WHERE instance_id = ?', $id);
			}
		}

		// 3. container apps
		$apps = $app->db->queryAllRecords("SELECT * FROM appinstaller_instance WHERE server_id = ? AND kind IN ('container','service')", $server_id);
		$known = array();
		$stats = array();
		if(count($apps)) {
			$o = array();
			exec('docker stats --no-stream --format '.escapeshellarg('{{.Name}}|{{.CPUPerc}}|{{.MemUsage}}').' 2>/dev/null', $o);
			foreach($o as $l) { $p = explode('|', $l); if(count($p) == 3) $stats[$p[0]] = array($p[1], $p[2]); }
		}
		foreach($apps as $inst) {
			$known[intval($inst['id'])] = true;
			if(appinstaller_jobs::is_locked($inst['id']) || count(appinstaller_jobs::jobs_for($inst['id']))) continue;
			$m = $app->dbmaster->queryOneRecord('SELECT run_state FROM appinstaller_instance WHERE id = ?', $inst['id']);
			$run_state = $m ? $m['run_state'] : $inst['run_state'];
			$web = $app->db->queryOneRecord('SELECT active FROM web_domain WHERE domain_id = ?', $inst['parent_domain_id']);
			if($web && $web['active'] != 'y') $run_state = 'stopped';
			try {
				$r = appinstaller_jobs::recipe($inst);
				$r->load_website();
				$r->monitor($run_state, $stats);
			} catch(Throwable $e) {
				$app->log('appinstaller monitor app '.$inst['id'].': '.$e->getMessage(), LOGLEVEL_DEBUG);
			}
		}

		// 4. orphaned containers (app deleted, removal job lost)
		$out = array();
		exec('docker ps -a --filter label=ispconfig.appinstaller --format '.escapeshellarg('{{.Label "ispconfig.appinstaller"}}').' 2>/dev/null', $out);
		$pending = array_flip(appinstaller_jobs::pending_ids());
		foreach(array_unique($out) as $id) {
			$id = intval($id);
			if($id <= 0 || isset($known[$id]) || isset($pending[$id]) || appinstaller_jobs::is_locked($id)) continue;
			$exists = $app->db->queryOneRecord('SELECT id FROM appinstaller_instance WHERE id = ?', $id);
			if($exists) continue;
			$app->log('appinstaller: removing containers of deleted app '.$id, LOGLEVEL_DEBUG);
			$ids = array();
			exec('docker ps -aq --filter '.escapeshellarg('label=ispconfig.appinstaller='.$id), $ids);
			foreach($ids as $cid) exec('docker rm -f '.escapeshellarg(trim($cid)).' >/dev/null 2>&1');
			exec('docker network rm '.escapeshellarg('ispc-app'.$id).' >/dev/null 2>&1');
		}
	}

	private function report_server($server_id) {
		global $app;
		$rec = $app->dbmaster->queryOneRecord('SELECT server_id, updated FROM appinstaller_server WHERE server_id = ?', $server_id);
		if($rec && time() - intval($rec['updated']) < 240) return;
		$docker = ''; $compose = '';
		$o = array(); $rc = 1;
		exec('docker version --format '.escapeshellarg('{{.Server.Version}}').' 2>/dev/null', $o, $rc);
		if($rc === 0 && !empty($o)) $docker = trim($o[0]);
		$o = array(); $rc = 1;
		exec('docker compose version --short 2>/dev/null', $o, $rc);
		if($rc === 0 && !empty($o)) $compose = trim($o[0]);
		$php = array();
		foreach(glob('/usr/bin/php[0-9].[0-9]') as $b) $php[] = substr(basename($b), 3);
		sort($php, SORT_NATURAL);
		$info = json_encode(array('docker' => $docker !== '' ? $docker : 'n/a', 'compose' => $compose !== '' ? $compose : 'n/a', 'php' => $php));
		$docker_ok = ($docker !== '' && $compose !== '') ? 'y' : 'n';
		if($rec) {
			$app->dbmaster->query('UPDATE appinstaller_server SET docker_ok = ?, server_info = ?, updated = ? WHERE server_id = ?', $docker_ok, $info, time(), $server_id);
		} else {
			$app->dbmaster->query("INSERT INTO appinstaller_server (server_id, enabled, allow_programs, allow_containers, docker_ok, server_info, updated) VALUES (?, 'n', 'y', 'n', ?, ?, ?)", $server_id, $docker_ok, $info, time());
		}
	}
}
