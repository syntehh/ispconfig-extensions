<?php
// System module: "App-Installer" settings page for administrators
if(isset($module) && isset($app) && $app->auth->is_admin()) {
	$ai_lng = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de') ? 'de' : 'en';
	$ai_item = array('title' => 'App-Installer', 'target' => 'content', 'link' => 'appinstaller/server_list.php', 'html_id' => 'appinstaller_server_list');
	$ai_done = false;
	if(isset($module['nav']) && is_array($module['nav'])) {
		foreach($module['nav'] as $i => $grp) {
			if(isset($grp['title']) && in_array($grp['title'], array('System', 'Server Config', 'Interface Config'))) {
				$module['nav'][$i]['items'][] = $ai_item;
				$ai_done = true;
				break;
			}
		}
	}
	if(!$ai_done) $module['nav'][] = array('title' => 'App-Installer', 'open' => 1, 'items' => array($ai_item));
	unset($ai_lng, $ai_item, $ai_done, $i, $grp);
}
