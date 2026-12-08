<?php
/**
 * ISPConfig extension "appinstaller" - server plugin.
 * Only queues jobs and starts a detached worker, so server.php is never blocked by an installation.
 */
class appinstaller_plugin {

	var $plugin_name = 'appinstaller_plugin';
	var $class_name = 'appinstaller_plugin';

	function onInstall() {
		// keep the plugin enabled across ISPConfig updates while the extension is active
		return is_file('/usr/local/ispconfig/extensions/appinstaller/active');
	}

	function onLoad() {
		global $app;
		$app->plugins->registerEvent('appinstaller_instance_insert', $this->plugin_name, 'instance_insert');
		$app->plugins->registerEvent('appinstaller_instance_update', $this->plugin_name, 'instance_update');
		$app->plugins->registerEvent('appinstaller_instance_delete', $this->plugin_name, 'instance_delete');
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'web_domain_delete');
		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'web_domain_update');
		$app->plugins->registerAction('appinstaller_action', $this->plugin_name, 'remote_action');
	}

	private function lib() {
		require_once '/usr/local/ispconfig/server/lib/appinstaller/appinstaller_jobs.inc.php';
	}

	private function mine($rec) {
		global $conf;
		return is_array($rec) && intval($rec['server_id']) == intval($conf['server_id']);
	}

	function instance_insert($event_name, $data) {
		if(!$this->mine($data['new'])) return;
		$this->lib();
		appinstaller_jobs::add($data['new']['id'], 'install');
		appinstaller_jobs::launch($data['new']['id']);
	}

	function instance_update($event_name, $data) {
		// nothing to do: changes after the installation are actions (sys_remoteaction)
	}

	function instance_delete($event_name, $data) {
		if(!$this->mine($data['old'])) return;
		$this->lib();
		appinstaller_jobs::add($data['old']['id'], 'remove', $data['old']);
		appinstaller_jobs::launch($data['old']['id']);
	}

	/** stop the containers of a website before the core removes its directory */
	function web_domain_delete($event_name, $data) {
		global $app;
		if(!isset($data['old']['domain_id'])) return;
		$this->lib();
		$rows = $app->db->queryAllRecords("SELECT * FROM appinstaller_instance WHERE parent_domain_id = ? AND kind IN ('container','service')", $data['old']['domain_id']);
		foreach($rows as $r) {
			try {
				$recipe = appinstaller_jobs::recipe($r);
				if(is_file($recipe->compose_file())) {
					$recipe->compose(array('down', '--remove-orphans', '--timeout', '20'), array('timeout' => 120, 'quiet' => true));
				}
			} catch(Throwable $e) {
				$app->log('appinstaller: '.$e->getMessage(), LOGLEVEL_WARN);
			}
		}
	}

	/** website deactivated / activated: stop / start its container apps */
	function web_domain_update($event_name, $data) {
		global $app;
		if(!isset($data['new']['active']) || !isset($data['old']['active']) || $data['new']['active'] == $data['old']['active']) return;
		$this->lib();
		$rows = $app->db->queryAllRecords("SELECT id FROM appinstaller_instance WHERE parent_domain_id = ? AND kind IN ('container','service')", $data['new']['domain_id']);
		foreach($rows as $r) {
			appinstaller_jobs::add($r['id'], $data['new']['active'] == 'y' ? 'web_start' : 'web_stop');
			appinstaller_jobs::launch($r['id']);
		}
	}

	function remote_action($action_name, $data) {
		global $app;
		$p = json_decode((string)$data, true);
		if(!is_array($p) || empty($p['id']) || empty($p['action'])) return 'error';
		if(!in_array($p['action'], array('retry', 'start', 'stop', 'restart', 'update', 'update_url'))) return 'error';
		$inst = $app->db->queryOneRecord('SELECT id, server_id FROM appinstaller_instance WHERE id = ?', intval($p['id']));
		if(!$inst || !$this->mine($inst)) return 'ok';
		$this->lib();
		appinstaller_jobs::add($inst['id'], $p['action']);
		appinstaller_jobs::launch($inst['id']);
		return 'ok';
	}
}
