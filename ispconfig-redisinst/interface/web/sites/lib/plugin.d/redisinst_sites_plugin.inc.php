<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Interface plugin (loaded from interface/web/sites/lib/plugin.d by the core).
 *
 *  - Website deleted in the panel  -> its Redis instances are deleted too,
 *    the same way the core deletes crons, FTP and shell users of the website.
 *  - Website moved to another client -> the instances get the new owner,
 *    the same way the core re-owns FTP users, WebDAV users and folders.
 *
 * The 4th parameter of registerEvent() ('sites') tells the core to load this
 * file from interface/web/sites/lib/plugin.d when the event fires.
 *
 * Interface plugins are cached in the session at login: after installing the
 * extension, log out and in again once.
 */

class redisinst_sites_plugin {

	var $plugin_name = 'redisinst_sites_plugin';
	var $class_name  = 'redisinst_sites_plugin';

	function onLoad() {
		global $app;
		$app->plugin->registerEvent('sites:web_vhost_domain:on_before_delete', 'redisinst_sites_plugin', 'web_vhost_domain_delete', 'sites');
		$app->plugin->registerEvent('sites:web_vhost_domain:on_after_update', 'redisinst_sites_plugin', 'web_vhost_domain_update', 'sites');
	}

	private function table_exists() {
		global $app;
		$tmp = $app->db->queryAllRecords("SHOW TABLES LIKE 'redisinst_instance'");
		return !empty($tmp);
	}

	function web_vhost_domain_delete($event_name, $page_form) {
		global $app;

		$domain_id = $app->functions->intval($page_form->id);
		if($domain_id <= 0 || !$this->table_exists()) return;

		$web = $app->db->queryOneRecord("SELECT type FROM web_domain WHERE domain_id = ?", $domain_id);
		if(!is_array($web) || $web['type'] != 'vhost') return;

		$records = $app->db->queryAllRecords("SELECT instance_id FROM redisinst_instance WHERE parent_domain_id = ?", $domain_id);
		if(is_array($records)) {
			foreach($records as $rec) {
				$app->db->datalogDelete('redisinst_instance', 'instance_id', $rec['instance_id']);
			}
		}
	}

	/*
	 * Runs after the core plugin (core plugins load first), which has already
	 * written the new owner, system group and document root into web_domain.
	 */
	function web_vhost_domain_update($event_name, $page_form) {
		global $app;

		$domain_id = $app->functions->intval($page_form->id);
		if($domain_id <= 0 || !$this->table_exists()) return;

		$web = $app->db->queryOneRecord("SELECT type, sys_userid, sys_groupid, document_root FROM web_domain WHERE domain_id = ?", $domain_id);
		if(!is_array($web) || $web['type'] != 'vhost') return;

		$records = $app->db->queryAllRecords("SELECT instance_id, sys_userid, sys_groupid FROM redisinst_instance WHERE parent_domain_id = ?", $domain_id);
		if(!is_array($records)) return;

		foreach($records as $rec) {
			if(intval($rec['sys_groupid']) == intval($web['sys_groupid']) && intval($rec['sys_userid']) == intval($web['sys_userid'])) continue;

			$app->db->datalogUpdate('redisinst_instance', array(
				'sys_userid'  => intval($web['sys_userid']),
				'sys_groupid' => intval($web['sys_groupid']),
				'socket_path' => rtrim($web['document_root'], '/').'/private/redis/'.intval($rec['instance_id']).'/redis.sock',
				'status'      => 'pending',
			), 'instance_id', intval($rec['instance_id']));
		}
	}
}
