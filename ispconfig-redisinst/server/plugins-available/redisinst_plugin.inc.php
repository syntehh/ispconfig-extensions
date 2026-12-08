<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Server plugin. Linked into server/plugins-enabled by the extension installer.
 *
 * Events:
 *   redisinst_instance_insert / _update / _delete  (raised by the core extension_module
 *                                                    from tables.php of this extension)
 *   web_domain_update / web_domain_delete           (raised by the core web_module)
 */

// ISPConfig 3.3.2p1: the core extension installer logs with LOGLEVEL_INFO, which is never
// defined. Uninstalling or updating an extension from the panel would end in a fatal error
// inside server.php. This plugin is loaded before the actions are processed, so define it here.
if(!defined('LOGLEVEL_INFO') && defined('LOGLEVEL_DEBUG')) define('LOGLEVEL_INFO', LOGLEVEL_DEBUG);

class redisinst_plugin {

	var $plugin_name = 'redisinst_plugin';
	var $class_name  = 'redisinst_plugin';

	/** @var redisinst_manager */
	private $manager = null;

	//* The plugin is enabled by the extension installer, never by the ISPConfig installer.
	function onInstall() {
		return false;
	}

	function onLoad() {
		global $app;

		$app->plugins->registerEvent('redisinst_instance_insert', $this->plugin_name, 'instance_insert');
		$app->plugins->registerEvent('redisinst_instance_update', $this->plugin_name, 'instance_update');
		$app->plugins->registerEvent('redisinst_instance_delete', $this->plugin_name, 'instance_delete');

		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'web_domain_update');
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'web_domain_delete');
	}

	private function manager() {
		if($this->manager === null) {
			// root owned copy made by the extension installer (file.list)
			require_once '/usr/local/ispconfig/server/lib/redisinst_manager.inc.php';
			$this->manager = new redisinst_manager();
		}
		return $this->manager;
	}

	/* ------------------------------------------------------------------ */

	function instance_insert($event_name, $data) {
		$this->instance_update($event_name, $data);
	}

	function instance_update($event_name, $data) {
		global $app, $conf;

		if(empty($data['new']['instance_id'])) return;
		if(intval($data['new']['server_id']) != intval($conf['server_id'])) return;

		$res = $this->manager()->apply($data['new']);
		$this->manager()->report_status($data['new']['instance_id'], $res['status'], $res['msg'], $res['socket']);

		if($res['status'] == 'error') {
			$app->log('redisinst: instance '.intval($data['new']['instance_id']).': '.$res['msg'], LOGLEVEL_WARN);
		} else {
			$app->log('redisinst: instance '.intval($data['new']['instance_id']).' '.$res['status'], LOGLEVEL_DEBUG);
		}
	}

	function instance_delete($event_name, $data) {
		global $app, $conf;

		if(empty($data['old']['instance_id'])) return;
		if(intval($data['old']['server_id']) != intval($conf['server_id'])) return;

		$parent = $this->manager()->get_parent_domain($data['old']['parent_domain_id']);
		$this->manager()->remove($data['old']['instance_id'], $parent, true);
		$app->log('redisinst: instance '.intval($data['old']['instance_id']).' removed', LOGLEVEL_DEBUG);
	}

	/* ------------------------------------------------------------------ */

	/*
	 * A website was changed: when its path, owner or state changed (e.g. moved to
	 * another client, or deactivated), every instance of it is applied again.
	 */
	function web_domain_update($event_name, $data) {
		global $app;

		if(!isset($data['new']['type']) || $data['new']['type'] != 'vhost') return;

		$relevant = array('document_root', 'system_user', 'system_group', 'active');
		$changed = false;
		foreach($relevant as $field) {
			$old = isset($data['old'][$field]) ? $data['old'][$field] : null;
			$new = isset($data['new'][$field]) ? $data['new'][$field] : null;
			if($old !== $new) {
				$changed = true;
				break;
			}
		}
		if(!$changed) return;

		$instances = $this->manager()->get_local_instances_of_domain($data['new']['domain_id']);
		foreach($instances as $inst) {
			// The web server plugin (runs before this one, plugins load alphabetically) has
			// already moved the document root including private/redis. Stop the old unit,
			// apply() writes a fresh one with the new paths.
			if(isset($data['old']['document_root']) && $data['old']['document_root'] !== $data['new']['document_root']) {
				$this->manager()->remove($inst['instance_id'], null, false);
			}
			$res = $this->manager()->apply($inst);
			$this->manager()->report_status($inst['instance_id'], $res['status'], $res['msg'], $res['socket']);
		}
	}

	/*
	 * A website was deleted. The panel deletes the instance records as well
	 * (interface plugin), but the services are stopped right here, so nothing
	 * keeps running in a document root that no longer exists.
	 */
	function web_domain_delete($event_name, $data) {
		if(!isset($data['old']['type']) || $data['old']['type'] != 'vhost') return;

		$instances = $this->manager()->get_local_instances_of_domain($data['old']['domain_id']);
		foreach($instances as $inst) {
			$this->manager()->remove($inst['instance_id'], null, false);
			$this->manager()->report_status($inst['instance_id'], 'stopped', 'Website wurde gelöscht.');
		}
	}
}
