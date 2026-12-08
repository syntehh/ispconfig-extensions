<?php
/* phpversions: Menüpunkt "PHP-Versionen" direkt unter "Weitere PHP-Versionen" */
if(isset($module['nav']) && is_array($module['nav'])) {
	$phpversions_title = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de') ? 'PHP-Versionen (erkannt)' : 'Detected PHP versions';
	$phpversions_item = array(
		'title' => $phpversions_title,
		'target' => 'content',
		'link' => 'admin/phpversions.php',
		'html_id' => 'phpversions'
	);
	$phpversions_done = false;
	foreach($module['nav'] as $phpversions_n => $phpversions_nav) {
		if(!isset($phpversions_nav['items']) || !is_array($phpversions_nav['items'])) continue;
		foreach($phpversions_nav['items'] as $phpversions_i => $phpversions_it) {
			if(isset($phpversions_it['html_id']) && $phpversions_it['html_id'] == 'server_php_list') {
				array_splice($module['nav'][$phpversions_n]['items'], $phpversions_i + 1, 0, array($phpversions_item));
				$phpversions_done = true;
				break 2;
			}
		}
	}
	if(!$phpversions_done && isset($module['nav'][0]['items'])) $module['nav'][0]['items'][] = $phpversions_item;
	unset($phpversions_title, $phpversions_item, $phpversions_done, $phpversions_n, $phpversions_nav, $phpversions_i, $phpversions_it);
}
