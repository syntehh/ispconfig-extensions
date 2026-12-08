<?php

/*
 * ISPConfig extension "container" - interface plugin
 *
 * - Website deleted in the panel: delete its containers through the datalog
 *   first, like the core does for cron jobs and FTP users. The server plugin
 *   removes the docker containers and the website network.
 * - Website owner changed: move the containers to the new owner.
 * - Client/reseller saved: show the Container module when limit_container != 0.
 *
 * Plugins in <module>/lib/plugin.d are picked up when the plugin cache is
 * built (at login), so users have to log in again after the installation.
 */

class container_interface_plugin {

	var $plugin_name = 'container_interface_plugin';
	var $class_name = 'container_interface_plugin';

	function onLoad() {
		global $app;
		$app->plugin->registerEvent('sites:web_vhost_domain:on_before_delete', $this->plugin_name, 'web_domain_delete', 'container');
		$app->plugin->registerEvent('sites:web_vhost_domain:on_after_update', $this->plugin_name, 'web_domain_update', 'container');
		foreach(array('client', 'reseller') as $form) {
			$app->plugin->registerEvent('client:'.$form.':on_after_insert', $this->plugin_name, 'client_module', 'container');
			$app->plugin->registerEvent('client:'.$form.':on_after_update', $this->plugin_name, 'client_module', 'container');
		}
	}

	/*
	 * Show the Container module to a client exactly when he may have containers:
	 * limit_container != 0 adds "container" to the modules of his panel user,
	 * 0 removes it. Runs after the core saved the client (and applied templates).
	 */
	function client_module($event_name, $page_form) {
		global $app;
		$client_id = intval($page_form->id);
		if($client_id < 1) return;
		$client = $app->db->queryOneRecord("SELECT limit_container, limit_container_deployment FROM client WHERE client_id = ?", $client_id);
		if(!is_array($client) || !isset($client['limit_container'])) return;
		$enabled = ($client['limit_container'] != 0 || $client['limit_container_deployment'] != 0);
		$users = $app->db->queryAllRecords("SELECT userid, modules, startmodule FROM sys_user WHERE client_id = ?", $client_id);
		if(!is_array($users)) return;
		foreach($users as $u) {
			$mods = array_filter(array_map('trim', explode(',', $u['modules'])));
			$has = in_array('container', $mods);
			if($enabled && !$has) {
				$mods[] = 'container';
			} elseif(!$enabled && $has) {
				$mods = array_diff($mods, array('container'));
			} else {
				continue;
			}
			$startmodule = ($u['startmodule'] == 'container' && !in_array('container', $mods)) ? 'dashboard' : $u['startmodule'];
			$app->db->query("UPDATE sys_user SET modules = ?, startmodule = ? WHERE userid = ?", implode(',', $mods), $startmodule, $u['userid']);
		}
	}

	function web_domain_delete($event_name, $page_form) {
		global $app;
		$domain_id = intval($page_form->id);
		if($domain_id < 1) return;
		$recs = $app->db->queryAllRecords("SELECT container_id FROM container_instance WHERE parent_domain_id = ?", $domain_id);
		if(is_array($recs)) {
			foreach($recs as $rec) {
				$app->db->datalogDelete('container_instance', 'container_id', $rec['container_id']);
			}
		}
		$recs = $app->db->queryAllRecords("SELECT deployment_id FROM container_deployment WHERE parent_domain_id = ?", $domain_id);
		if(is_array($recs)) {
			foreach($recs as $rec) {
				$app->db->datalogDelete('container_deployment', 'deployment_id', $rec['deployment_id']);
			}
		}
	}

	/* The owner of a website changed: move its containers along */
	function web_domain_update($event_name, $page_form) {
		global $app;
		$domain_id = intval($page_form->id);
		if($domain_id < 1) return;
		$web = $app->db->queryOneRecord("SELECT sys_groupid FROM web_domain WHERE domain_id = ?", $domain_id);
		if(is_array($web)) {
			$app->db->query("UPDATE container_instance SET sys_groupid = ? WHERE parent_domain_id = ? AND sys_groupid != ?", $web['sys_groupid'], $domain_id, $web['sys_groupid']);
			$app->db->query("UPDATE container_deployment SET sys_groupid = ? WHERE parent_domain_id = ? AND sys_groupid != ?", $web['sys_groupid'], $domain_id, $web['sys_groupid']);
		}
	}
}
