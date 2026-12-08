<?php
/*
 * ISPConfig extension "webpresets": menu entry in System, right below
 * "Directive Snippets". capp.php includes admin/lib/menu.d/*.menu.php after
 * module.conf.php, with $module in scope.
 */
if(isset($module['nav']) && is_array($module['nav'])) {
	$webpresets_lang = isset($_SESSION['s']['language']) ? $_SESSION['s']['language'] : 'en';
	$webpresets_item = array(
		'title'   => ($webpresets_lang == 'de' ? 'Vorgefertigte Konfigurationen' : 'Ready-made configurations'),
		'target'  => 'content',
		'link'    => 'webpresets/webpresets_list.php',
		'html_id' => 'webpresets_list'
	);
	$webpresets_done = false;
	for($webpresets_m = 0; $webpresets_m < count($module['nav']) && !$webpresets_done; $webpresets_m++) {
		if(!isset($module['nav'][$webpresets_m]['items']) || !is_array($module['nav'][$webpresets_m]['items'])) continue;
		$webpresets_items = array();
		foreach($module['nav'][$webpresets_m]['items'] as $webpresets_it) {
			$webpresets_items[] = $webpresets_it;
			if(isset($webpresets_it['html_id']) && $webpresets_it['html_id'] == 'directive_snippets_list') {
				$webpresets_items[] = $webpresets_item;
				$webpresets_done = true;
			}
		}
		if($webpresets_done) $module['nav'][$webpresets_m]['items'] = $webpresets_items;
	}
	if(!$webpresets_done) {
		$module['nav'][] = array('title' => $webpresets_item['title'], 'open' => 1, 'items' => array($webpresets_item));
	}
	unset($webpresets_lang, $webpresets_item, $webpresets_done, $webpresets_m, $webpresets_items, $webpresets_it);
}
