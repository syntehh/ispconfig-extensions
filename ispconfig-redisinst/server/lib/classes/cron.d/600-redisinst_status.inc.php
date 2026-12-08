<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Every 5 minutes:
 *  - report the real service state and memory usage of all instances on this
 *    server to the panel,
 *  - start instances that should run but are down (crash beyond systemd's
 *    restart limit, never applied, ...),
 *  - on the master: delete instance records whose website no longer exists
 *    (website deleted through the remote API or together with its client,
 *    where no panel event fires).
 */

class cronjob_redisinst_status extends cronjob {

	protected $_schedule = '*/5 * * * *';
	protected $_run_at_new = true;

	public function onRunJob() {
		global $app, $conf;

		// root owned copy installed by the extension (file.list); missing = extension disabled
		$lib = '/usr/local/ispconfig/server/lib/redisinst_manager.inc.php';
		if(!is_file($lib) || !is_file('/usr/local/ispconfig/extensions/redisinst/active')) {
			parent::onRunJob();
			return;
		}
		require_once $lib;
		$app->uses('system');

		$m = new redisinst_manager();

		//* Orphans: only the master may write the datalog
		if($app->running_on_masterserver()) {
			$orphans = $app->db->queryAllRecords(
				"SELECT i.instance_id FROM redisinst_instance i LEFT JOIN web_domain w ON w.domain_id = i.parent_domain_id WHERE w.domain_id IS NULL");
			if(is_array($orphans)) {
				foreach($orphans as $o) {
					$app->db->datalogDelete('redisinst_instance', 'instance_id', intval($o['instance_id']));
					$app->log('redisinst: deleted instance '.intval($o['instance_id']).', its website no longer exists', LOGLEVEL_DEBUG);
				}
			}
		}

		foreach($m->get_local_instances() as $inst) {
			$id = intval($inst['instance_id']);
			$parent = $m->get_parent_domain($inst['parent_domain_id']);

			if(!is_array($parent) || empty($parent['domain_id'])) {
				// website gone: make sure nothing runs, the record is removed by the master
				$m->remove($id, null, false);
				$m->report_status($id, 'stopped', 'Website existiert nicht mehr.', null, 0);
				continue;
			}

			$should_run = ($inst['active'] == 'y' && $parent['active'] == 'y');

			if(!is_file($m->unit_file($id)) || ($should_run && $m->service_state($id) != 'active')) {
				$res = $m->apply($inst);
				$m->report_status($id, $res['status'], $res['msg'], $res['socket'], $m->memory_current_mb($id));
				continue;
			}

			if($should_run) {
				$m->report_status($id, 'ok', '', null, $m->memory_current_mb($id));
			} else {
				$m->report_status($id, 'stopped', ($inst['active'] != 'y') ? 'Instanz ist deaktiviert.' : 'Website ist deaktiviert.', null, 0);
			}
		}

		parent::onRunJob();
	}
}
