<?php
// System module: "Lokale CA" pages for administrators
if(isset($module) && isset($app) && $app->auth->is_admin()) {
	$lc_de = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de');
	$lc_items = array(
		array('title' => $lc_de ? 'Lokale CA' : 'Local CA', 'target' => 'content', 'link' => 'localca/ca.php', 'html_id' => 'localca_ca'),
		array('title' => $lc_de ? 'Lokale Zertifikate' : 'Local certificates', 'target' => 'content', 'link' => 'localca/certs.php', 'html_id' => 'localca_certs'),
	);
	$lc_done = false;
	if(isset($module['nav']) && is_array($module['nav'])) {
		foreach($module['nav'] as $i => $grp) {
			if(isset($grp['title']) && in_array($grp['title'], array('System', 'Server Config', 'Interface Config'))) {
				foreach($lc_items as $it) $module['nav'][$i]['items'][] = $it;
				$lc_done = true;
				break;
			}
		}
	}
	if(!$lc_done) $module['nav'][] = array('title' => $lc_de ? 'Lokale CA' : 'Local CA', 'open' => 1, 'items' => $lc_items);
	unset($lc_de, $lc_items, $lc_done, $i, $grp, $it);
}
