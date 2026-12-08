<?php

/*
 * ISPConfig extension "container" - server plugin
 *
 * Events (raised by the core extension_module for the tables in tables.php):
 *   container_instance_insert / _update / _delete
 * Events of the core web_module:
 *   web_domain_update (website (de)activated), web_domain_delete
 * Remote action (sys_remoteaction, inserted by the panel):
 *   container_action  param: {"id":<container_id>,"op":"start|stop|restart|recreate|pull|logs"}
 */

class container_plugin {

	var $plugin_name = 'container_plugin';
	var $class_name = 'container_plugin';

	function onInstall() {
		return true;
	}

	function onLoad() {
		global $app;

		$app->plugins->registerEvent('container_instance_insert', $this->plugin_name, 'insert');
		$app->plugins->registerEvent('container_instance_update', $this->plugin_name, 'update');
		$app->plugins->registerEvent('container_instance_delete', $this->plugin_name, 'delete');

		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'web_domain_update');
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'web_domain_delete');

		$app->plugins->registerEvent('container_deployment_insert', $this->plugin_name, 'deployment_insert');
		$app->plugins->registerEvent('container_deployment_update', $this->plugin_name, 'deployment_update');
		$app->plugins->registerEvent('container_deployment_delete', $this->plugin_name, 'deployment_delete');

		$app->plugins->registerAction('container_action', $this->plugin_name, 'action');
		$app->plugins->registerAction('container_deploy', $this->plugin_name, 'deploy_action');
	}

	private function deployer() {
		global $app;
		$app->uses('container_spec,container_docker,container_compose,container_deploy');
		return $app->container_deploy;
	}

	/* ---------------- Docker Compose deployments ---------------- */

	function deployment_insert($event_name, $data) {
		global $conf;
		if($data['new']['server_id'] != $conf['server_id']) return;
		$this->deployer()->apply($data['new'], array('action' => 'create'));
	}

	function deployment_update($event_name, $data) {
		global $conf;
		$dp = $this->deployer();
		if(isset($data['old']['server_id']) && $data['old']['server_id'] == $conf['server_id'] && $data['new']['server_id'] != $conf['server_id']) {
			$dp->delete($data['old']);
			return;
		}
		if($data['new']['server_id'] != $conf['server_id']) return;
		// new image tags are pulled by "up" automatically; registry changes need a fresh pull
		$pull = (isset($data['old']['registry_host']) && ($data['old']['registry_host'] != $data['new']['registry_host'] || $data['old']['registry_user'] != $data['new']['registry_user']));
		$dp->apply($data['new'], array('action' => 'update', 'pull' => $pull));
	}

	function deployment_delete($event_name, $data) {
		global $conf;
		if($data['old']['server_id'] != $conf['server_id']) return;
		$this->deployer()->delete($data['old']);
	}

	function deploy_action($action_name, $data) {
		global $app, $conf;
		$p = json_decode($data, true);
		if(!is_array($p) || empty($p['id']) || empty($p['op'])) return 'error';
		$ops = array('start', 'stop', 'restart', 'recreate', 'pull', 'logs', 'backup', 'restore', 'backup_delete', 'backups');
		if(!in_array($p['op'], $ops, true)) return 'error';
		$rec = $app->db->queryOneRecord("SELECT * FROM `container_deployment` WHERE `deployment_id` = ? AND `server_id` = ?", $p['id'], $conf['server_id']);
		if(!is_array($rec) || empty($rec)) return 'error';
		$dp = $this->deployer();
		$service = isset($p['service']) ? (string)$p['service'] : '';
		$file = isset($p['file']) ? (string)$p['file'] : '';
		switch($p['op']) {
			case 'start': case 'stop': case 'restart':
				$ok = $dp->control($rec, $p['op'], $service); break;
			case 'recreate':
				$dp->set_status($rec['deployment_id'], array('user_stopped' => 'n'));
				$ok = $dp->apply($rec, array('action' => 'recreate', 'recreate' => true)); break;
			case 'pull':
				$dp->set_status($rec['deployment_id'], array('user_stopped' => 'n'));
				$ok = $dp->apply($rec, array('action' => 'pull', 'pull' => true)); break;
			case 'logs':
				$log = $dp->logs($rec);
				$ok = ($log !== false);
				if($ok) $dp->set_status($rec['deployment_id'], array('log_tail' => $log, 'log_updated' => time()));
				break;
			case 'backup':        $ok = $dp->backup_create($rec); break;
			case 'restore':       $ok = $dp->backup_restore($rec, $file); break;
			case 'backup_delete': $ok = $dp->backup_delete($rec, $file); break;
			case 'backups':       $dp->list_backups($rec); $ok = true; break;
			default: $ok = false;
		}
		return $ok ? 'ok' : 'error';
	}

	private function driver() {
		global $app;
		$app->uses('container_spec,container_docker');
		return $app->container_docker;
	}

	function insert($event_name, $data) {
		global $conf;
		if($data['new']['server_id'] != $conf['server_id']) return;
		$this->driver()->apply($data['new'], array('action' => 'create'));
	}

	function update($event_name, $data) {
		global $conf;
		$d = $this->driver();

		// Moved to another server: remove it here
		if(isset($data['old']['server_id']) && $data['old']['server_id'] == $conf['server_id'] && $data['new']['server_id'] != $conf['server_id']) {
			$d->remove($data['old']);
			return;
		}
		if($data['new']['server_id'] != $conf['server_id']) return;

		// Image changed: pull the new one
		$pull = (isset($data['old']['image']) && $data['old']['image'] != $data['new']['image']);
		$d->apply($data['new'], array('action' => 'update', 'pull' => $pull));

		// Website changed: the old network may be empty now
		if(!empty($data['old']['parent_domain_id']) && $data['old']['parent_domain_id'] != $data['new']['parent_domain_id']) {
			$d->cleanup_network($data['old']['parent_domain_id']);
		}
	}

	function delete($event_name, $data) {
		global $conf;
		if($data['old']['server_id'] != $conf['server_id']) return;
		$this->driver()->remove($data['old']);
	}

	/* A website was (de)activated: follow its state. */
	function web_domain_update($event_name, $data) {
		global $app, $conf;
		if(!isset($data['old']['active']) || $data['old']['active'] == $data['new']['active']) return;
		$d = $this->driver();
		$recs = $app->db->queryAllRecords("SELECT * FROM `container_instance` WHERE `parent_domain_id` = ? AND `server_id` = ?", $data['new']['domain_id'], $conf['server_id']);
		if(is_array($recs)) {
			foreach($recs as $rec) $d->apply($rec, array('action' => 'website-'.($data['new']['active'] == 'y' ? 'on' : 'off')));
		}
		$recs = $app->db->queryAllRecords("SELECT * FROM `container_deployment` WHERE `parent_domain_id` = ? AND `server_id` = ?", $data['new']['domain_id'], $conf['server_id']);
		if(is_array($recs)) {
			$dp = $this->deployer();
			foreach($recs as $rec) $dp->apply($rec, array('action' => 'website-'.($data['new']['active'] == 'y' ? 'on' : 'off')));
		}
	}

	/*
	 * Website deleted. The panel deletes the container records first (see
	 * interface plugin), this is the safety net for deletions that did not
	 * go through the panel form: remove the docker side of every container
	 * of that website. Data lived inside the website dir and is gone with it.
	 */
	function web_domain_delete($event_name, $data) {
		global $app, $conf;
		if(empty($data['old']['domain_id'])) return;
		$d = $this->driver();
		$managed = $d->managed();
		if(is_array($managed)) {
			foreach($managed as $cid => $c) {
				if(isset($c['Config']['Labels']['ispconfig.domain_id']) && intval($c['Config']['Labels']['ispconfig.domain_id']) == intval($data['old']['domain_id'])) {
					$d->remove_orphan($c['Id'], $cid, intval($data['old']['domain_id']));
				}
			}
		}
		// deployments of the website (records normally deleted by the panel before)
		$dp = $this->deployer();
		$ids = $dp->deployment_ids_on_host();
		if(is_array($ids)) {
			foreach($ids as $did) {
				$cs = $dp->containers($did);
				if(!empty($cs) && isset($cs[0]['Config']['Labels']['ispconfig.domain_id']) && intval($cs[0]['Config']['Labels']['ispconfig.domain_id']) == intval($data['old']['domain_id'])) {
					$dp->delete(array('deployment_id' => $did, 'parent_domain_id' => $data['old']['domain_id']));
				}
			}
		}
		$d->cleanup_network($data['old']['domain_id']);
	}

	/* Remote actions from the panel */
	function action($action_name, $data) {
		global $app, $conf;

		$p = json_decode($data, true);
		if(!is_array($p) || empty($p['id']) || empty($p['op'])) return 'error';
		$ops = array('start', 'stop', 'restart', 'recreate', 'pull', 'logs');
		if(!in_array($p['op'], $ops, true)) return 'error';

		$rec = $app->db->queryOneRecord("SELECT * FROM `container_instance` WHERE `container_id` = ? AND `server_id` = ?", $p['id'], $conf['server_id']);
		if(!is_array($rec) || empty($rec)) {
			$app->log('container_action: container '.intval($p['id']).' not found on this server', LOGLEVEL_WARN);
			return 'error';
		}

		$d = $this->driver();
		switch($p['op']) {
			case 'start':
			case 'stop':
			case 'restart':
				$ok = $d->control($rec, $p['op']);
				break;
			case 'recreate':
				$d->set_status($rec['container_id'], array('user_stopped' => 'n'));
				$ok = $d->apply($rec, array('action' => 'recreate', 'recreate' => true));
				break;
			case 'pull':
				$d->set_status($rec['container_id'], array('user_stopped' => 'n'));
				$ok = $d->apply($rec, array('action' => 'pull', 'pull' => true));
				break;
			case 'logs':
				$log = $d->logs($rec['container_id']);
				$ok = ($log !== false);
				if($ok) $d->set_status($rec['container_id'], array('log_tail' => $log, 'log_updated' => time()));
				break;
			default:
				$ok = false;
		}
		return $ok ? 'ok' : 'error';
	}
}
