<?php
// ISPConfig extension "deploy": server settings in the System module
if($app->auth->is_admin()) {
	$deploy_done = false;
	foreach($module['nav'] as $deploy_i => $deploy_group) {
		if($deploy_group['title'] == 'System') {
			$module['nav'][$deploy_i]['items'][] = array('title' => 'Deployment', 'target' => 'content', 'link' => 'deploy/settings.php', 'html_id' => 'deploy_settings');
			$deploy_done = true;
			break;
		}
	}
	if(!$deploy_done) {
		$module['nav'][] = array('title' => 'Deployment', 'open' => 1, 'items' => array(
			array('title' => 'Einstellungen', 'target' => 'content', 'link' => 'deploy/settings.php', 'html_id' => 'deploy_settings'),
		));
	}
	unset($deploy_done, $deploy_i, $deploy_group);
}
