<?php
// ISPConfig-Extension "dbversions": Menüpunkt unter System → System
if(isset($module['nav']) && is_array($module['nav'])) {
	$dbv_title = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de') ? 'Datenbank-Versionen' : 'Database versions';
	for($dbv_m = 0; $dbv_m < count($module['nav']); $dbv_m++) {
		if($module['nav'][$dbv_m]['title'] != 'System' || !isset($module['nav'][$dbv_m]['items'])) continue;
		$dbv_items = array();
		foreach($module['nav'][$dbv_m]['items'] as $dbv_item) {
			$dbv_items[] = $dbv_item;
			if(isset($dbv_item['html_id']) && $dbv_item['html_id'] == 'server_php_list') {
				$dbv_items[] = array('title' => $dbv_title, 'target' => 'content', 'link' => 'dbversions/server_list.php', 'html_id' => 'dbversions_server_list');
			}
		}
		$dbv_found = false;
		foreach($dbv_items as $dbv_item) if(isset($dbv_item['html_id']) && $dbv_item['html_id'] == 'dbversions_server_list') $dbv_found = true;
		if(!$dbv_found) $dbv_items[] = array('title' => $dbv_title, 'target' => 'content', 'link' => 'dbversions/server_list.php', 'html_id' => 'dbversions_server_list');
		$module['nav'][$dbv_m]['items'] = $dbv_items;
		break;
	}
	unset($dbv_m, $dbv_items, $dbv_item, $dbv_found, $dbv_title);
}
