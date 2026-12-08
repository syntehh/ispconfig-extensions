<?php
/**
 * appinstaller - panel plugin of the Sites module.
 * Removes the app records of a website when the website is deleted.
 */
class appinstaller_sites_plugin {

	var $plugin_name = 'appinstaller_sites_plugin';
	var $class_name = 'appinstaller_sites_plugin';

	function onLoad() {
		global $app;
		$app->plugin->registerEvent('sites:web_vhost_domain:on_after_delete', 'appinstaller_sites_plugin', 'website_deleted', 'sites');
	}

	function website_deleted($event_name, $page_form) {
		global $app;
		$domain_id = intval($page_form->id);
		if($domain_id <= 0) return;
		$rows = $app->db->queryAllRecords('SELECT id FROM appinstaller_instance WHERE parent_domain_id = ?', $domain_id);
		if(!is_array($rows)) return;
		foreach($rows as $r) {
			// the website directory is removed by the core; the server only stops containers and cleans up
			$app->db->query("UPDATE appinstaller_instance SET remove_files = 'n', remove_data = 'n', credentials = '' WHERE id = ?", $r['id']);
			$app->db->query("UPDATE appinstaller_status SET state = 'removing', updated = ? WHERE instance_id = ?", time(), $r['id']);
			$app->db->datalogDelete('appinstaller_instance', 'id', $r['id']);
		}
	}
}
