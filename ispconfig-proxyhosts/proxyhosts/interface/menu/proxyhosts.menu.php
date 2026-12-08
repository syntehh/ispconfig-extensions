<?php
/**
 * ISPConfig extension "proxyhosts" - menu entry "Proxy-Host" in Websites (sites/lib/menu.d)
 * Placed after "Aliasdomain (Vhost)" (or at the end of the Websites group).
 */
if(isset($module['nav']) && is_array($module['nav']) && $app->auth->get_client_limit($app->auth->get_user_id(), 'web_domain') != 0) {
	if(!function_exists('proxyhosts_menu_title')) {
		function proxyhosts_menu_title($lng) {
			$file = ISPC_WEB_PATH.'/proxyhosts/lib/lang/'.$lng.'_proxyhosts.lng';
			if(!is_file($file)) $file = ISPC_WEB_PATH.'/proxyhosts/lib/lang/en_proxyhosts.lng';
			$wb = array();
			if(is_file($file)) include $file;
			return isset($wb['menu_txt']) ? $wb['menu_txt'] : 'Proxy-Host';
		}
	}
	$ph_title = proxyhosts_menu_title(isset($_SESSION['s']['language']) ? $app->functions->check_language($_SESSION['s']['language']) : 'en');
	$ph_item = array('title' => $ph_title, 'target' => 'content', 'link' => 'proxyhosts/host_list.php', 'html_id' => 'proxyhosts_list');
	foreach($module['nav'] as $ph_k => $ph_group) {
		if(!isset($ph_group['title']) || $ph_group['title'] !== 'Websites' || !isset($ph_group['items'])) continue;
		$ph_items = array();
		$ph_done = false;
		foreach($ph_group['items'] as $ph_it) {
			$ph_items[] = $ph_it;
			if(isset($ph_it['link']) && strpos($ph_it['link'], 'web_vhost_domain_list.php?type=aliasdomain') !== false) { $ph_items[] = $ph_item; $ph_done = true; }
		}
		if(!$ph_done) $ph_items[] = $ph_item;
		$module['nav'][$ph_k]['items'] = $ph_items;
		break;
	}
	unset($ph_title, $ph_item, $ph_k, $ph_group, $ph_items, $ph_done, $ph_it);
}
