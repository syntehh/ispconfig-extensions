<?php
// Adds "Apps" to the navigation of the Sites module (included by capp.php after module.conf.php)
if(isset($module) && isset($app)) {
	$ai_lng = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de') ? 'de' : 'en';
	$ai_show = $app->auth->is_admin();
	if(!$ai_show) {
		$ai_uid = $app->auth->get_user_id();
		$ai_show = ($app->auth->get_client_limit($ai_uid, 'appinstaller') != 0 || $app->auth->get_client_limit($ai_uid, 'appinstaller_container') != 0);
	}
	if($ai_show) {
		$ai_items = array(
			array('title' => ($ai_lng == 'de' ? 'App installieren' : 'Install app'), 'target' => 'content', 'link' => 'appinstaller/app_install.php', 'html_id' => 'appinstaller_install'),
			array('title' => ($ai_lng == 'de' ? 'Installierte Apps' : 'Installed apps'), 'target' => 'content', 'link' => 'appinstaller/app_list.php', 'html_id' => 'appinstaller_list'),
		);
		// insert after the first navigation group (Websites)
		$ai_group = array('title' => 'Apps', 'open' => 1, 'items' => $ai_items);
		if(isset($module['nav']) && is_array($module['nav']) && count($module['nav']) > 0) {
			array_splice($module['nav'], 1, 0, array($ai_group));
		} else {
			$module['nav'][] = $ai_group;
		}
	}
	unset($ai_lng, $ai_show, $ai_uid, $ai_items, $ai_group);
}
