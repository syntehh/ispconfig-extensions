<?php

/*
 * ISPConfig extension "container" - monitor cronjob (every minute)
 *
 * - writes state, health and resource usage of every container to container_status
 * - refreshes the log tail of containers whose log view is open in the panel
 * - recreates containers that are active but missing (e.g. after docker rm),
 *   unless the customer stopped them
 * - removes managed docker containers whose record no longer exists
 */

class cronjob_container_monitor extends cronjob {

	protected $_schedule = '* * * * *';
	protected $_run_at_new = true;

	public function onRunJob() {
		global $app, $conf;

		$app->uses('container_spec,container_docker');
		$d = $app->container_docker;

		if(!$d->enabled()) {
			parent::onRunJob();
			return;
		}

		$records = $app->db->queryAllRecords("SELECT * FROM `container_instance` WHERE `server_id` = ?", $conf['server_id']);
		if(!is_array($records)) {
			// no local table / db error: never treat that as "all records deleted"
			parent::onRunJob();
			return;
		}

		$managed = $d->managed();
		if($managed === false) {
			$app->log('container monitor: docker is not reachable: '.$d->last_error, LOGLEVEL_WARN);
			foreach($records as $rec) {
				$d->set_status($rec['container_id'], array('state' => 'error', 'last_error' => 'Docker daemon not reachable on the server.'));
			}
			parent::onRunJob();
			return;
		}

		$stats = $d->stats();
		$now = time();
		$by_id = array();

		foreach($records as $rec) {
			$cid = intval($rec['container_id']);
			$by_id[$cid] = true;
			$status = $d->get_status($cid);

			if(isset($managed[$cid])) {
				$f = $d->status_from_inspect($managed[$cid]);
				if(isset($stats[$cid])) $f = array_merge($f, $stats[$cid]);
				// keep an error from the last apply visible while the container is not running
				if($f['state'] == 'running') $f['last_error'] = '';
				$d->set_status($cid, $f);
			} elseif($rec['active'] == 'y') {
				$user_stopped = (isset($status['user_stopped']) && $status['user_stopped'] == 'y');
				$recent_error = (isset($status['state']) && $status['state'] == 'error' && isset($status['last_action_ts']) && $now - $status['last_action_ts'] < 900);
				// server.php is still pulling the image for this container
				if(isset($status['state']) && $status['state'] == 'pulling' && isset($status['last_action_ts']) && $now - $status['last_action_ts'] < 1800) continue;
				if(!$user_stopped && !$recent_error) {
					// self-healing: retry at most every 15 minutes after an error
					$d->apply($rec, array('action' => 'monitor'));
				} elseif(!$recent_error) {
					$d->set_status($cid, array('state' => 'missing', 'docker_id' => ''));
				}
			}

			// Log tail for open log views
			if(isset($status['log_watch_until']) && $status['log_watch_until'] >= $now && isset($managed[$cid])) {
				$log = $d->logs($cid);
				if($log !== false) $d->set_status($cid, array('log_tail' => $log, 'log_updated' => $now));
			}
		}

		// Orphans: managed by ISPConfig on this server, but no record anymore
		foreach($managed as $cid => $c) {
			if(!isset($by_id[$cid])) {
				$app->log('container monitor: removing orphaned container ispc-'.$cid, LOGLEVEL_DEBUG);
				$domain_id = isset($c['Config']['Labels']['ispconfig.domain_id']) ? intval($c['Config']['Labels']['ispconfig.domain_id']) : 0;
				$d->remove_orphan($c['Id'], $cid, $domain_id);
			}
		}

		$this->deployments();

		parent::onRunJob();
	}

	/* Docker Compose deployments */
	private function deployments() {
		global $app, $conf;
		$app->uses('container_compose,container_deploy');
		$dp = $app->container_deploy;
		$recs = $app->db->queryAllRecords("SELECT * FROM `container_deployment` WHERE `server_id` = ?", $conf['server_id']);
		if(!is_array($recs)) return;

		$stats = $dp->stats_by_name();
		$now = time();
		$hour = intval(date('G'));
		$known = array();
		foreach($recs as $rec) {
			$id = intval($rec['deployment_id']);
			$known[$id] = true;
			$status = $dp->get_status($id);
			$n = $dp->refresh($rec, $stats);
			if($n === false) continue;

			if($rec['active'] == 'y') {
				$user_stopped = (isset($status['user_stopped']) && $status['user_stopped'] == 'y');
				$recent = (isset($status['last_action_ts']) && $now - $status['last_action_ts'] < 900);
				$busy = (isset($status['state']) && $status['state'] == 'pulling' && isset($status['last_action_ts']) && $now - $status['last_action_ts'] < 1800);
				// self-healing: nothing of the deployment exists any more
				if($n == 0 && !$user_stopped && !$busy && !($recent && isset($status['state']) && $status['state'] == 'error')) {
					$dp->apply($rec, array('action' => 'monitor'));
				}
				// automatic updates: at night, daily or weekly
				if($rec['auto_update'] != 'none' && !$user_stopped && !$busy && $hour >= 2 && $hour < 6) {
					$interval = ($rec['auto_update'] == 'weekly' ? 7 : 1) * 86400 - 3600;
					$last = isset($status['last_update_ts']) ? intval($status['last_update_ts']) : 0;
					if($last == 0) {
						$dp->set_status($id, array('last_update_ts' => $now));
					} elseif($now - $last >= $interval) {
						$dp->apply($rec, array('action' => 'auto-update', 'pull' => true));
					}
				}
			}
			if(isset($status['log_watch_until']) && $status['log_watch_until'] >= $now) {
				$log = $dp->logs($rec);
				if($log !== false) $dp->set_status($id, array('log_tail' => $log, 'log_updated' => $now));
			}
		}

		// orphans: containers of deployments whose record is gone
		$ids = $dp->deployment_ids_on_host();
		if(is_array($ids)) {
			foreach($ids as $did) {
				if(isset($known[$did])) continue;
				$cs = $dp->containers($did);
				$domain_id = (!empty($cs) && isset($cs[0]['Config']['Labels']['ispconfig.domain_id'])) ? intval($cs[0]['Config']['Labels']['ispconfig.domain_id']) : 0;
				$app->log('container monitor: removing orphaned deployment '.$did, LOGLEVEL_DEBUG);
				$dp->delete(array('deployment_id' => $did, 'parent_domain_id' => $domain_id));
			}
		}
	}
}
