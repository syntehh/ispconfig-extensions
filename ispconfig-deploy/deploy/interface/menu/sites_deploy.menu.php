<?php
// ISPConfig extension "deploy": menu entry in the Sites module (admin only)
if($app->auth->is_admin()) {
	$deploy_nav = array('title' => 'Deployment', 'open' => 1, 'items' => array(
		array('title' => 'Websites deployen', 'target' => 'content', 'link' => 'deploy/site_list.php', 'html_id' => 'deploy_site_list'),
	));
	// directly below the "Websites" group
	$deploy_pos = count($module['nav']);
	foreach($module['nav'] as $deploy_i => $deploy_group) {
		if($deploy_group['title'] == 'Websites') { $deploy_pos = $deploy_i + 1; break; }
	}
	array_splice($module['nav'], $deploy_pos, 0, array($deploy_nav));
	unset($deploy_nav, $deploy_pos, $deploy_i, $deploy_group);
}
