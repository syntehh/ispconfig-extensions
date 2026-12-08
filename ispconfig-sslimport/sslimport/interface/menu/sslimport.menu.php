<?php
// ISPConfig extension "sslimport": menu entry "SSL certificates" in Sites → Websites
if(isset($module['nav']) && is_array($module['nav'])) {
	$sslimport_show = true;
	if(!$app->auth->is_admin()) {
		$sslimport_c = $app->db->queryOneRecord("SELECT limit_ssl FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", $app->functions->intval($_SESSION['s']['user']['default_group']));
		$sslimport_show = is_array($sslimport_c) && $sslimport_c['limit_ssl'] == 'y';
	}
	if($sslimport_show) {
		$sslimport_lang = isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de' ? 'SSL-Zertifikate' : 'SSL certificates';
		foreach($module['nav'] as $sslimport_i => $sslimport_nav) {
			if($sslimport_nav['title'] == 'Websites') {
				$module['nav'][$sslimport_i]['items'][] = array('title' => $sslimport_lang, 'target' => 'content', 'link' => 'sslimport/store.php', 'html_id' => 'sslimport_store');
				break;
			}
		}
	}
	unset($sslimport_show, $sslimport_c, $sslimport_lang, $sslimport_i, $sslimport_nav);
}
