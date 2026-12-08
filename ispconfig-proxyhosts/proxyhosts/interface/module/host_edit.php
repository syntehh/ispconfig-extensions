<?php
/**
 * ISPConfig extension "proxyhosts" - short form of a proxy host (NPM style)
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('sites');
require_once __DIR__.'/lib/proxyhosts_panel.inc.php';
$ph = new proxyhosts_panel();

$id = isset($_GET['id']) ? $app->functions->intval($_GET['id']) : 0;
$servers = $ph->web_servers();

if($id > 0) {
	$data = $ph->host_view($id);
	if(!$data) $app->error($ph->t('err_no_permission'));
} else {
	if($app->auth->get_client_limit($ph->user_id(), 'web_domain') == 0) $app->error($ph->t('err_limit_web_domain'));
	$groups = $ph->client_groups();
	$data = array(
		'id' => 0, 'domains' => array(),
		'server_id' => !empty($servers) ? $servers[0]['id'] : 0,
		'client_group_id' => !empty($groups) ? $groups[0]['id'] : 0,
		'forward_scheme' => 'http', 'forward_host' => '', 'forward_port' => '',
		'websockets' => 'n', 'cache_assets' => 'n', 'block_exploits' => 'y',
		'ssl' => 'n', 'letsencrypt' => 'n', 'force_https' => 'y', 'hsts' => 'n', 'hsts_subdomains' => 'n',
		'max_body_mb' => 2000, 'locations' => array(),
		'auth_users' => array(), 'auth_realm' => 'Restricted', 'pass_auth' => 'n',
		'access_rules' => array(), 'access_default' => 'allow', 'satisfy' => 'all',
		'advanced' => '', 'has_advanced' => false, 'active' => 'y', 'admin_locked' => 'n', 'can_edit' => true,
		'has_cert' => 'n', 'snippet_set' => false,
	);
}

// SSL rights of the client (the form hides what the client may not use)
$ssl_allowed = true; $le_allowed = true;
if(!$ph->is_admin()) {
	$lim = $app->db->queryOneRecord('SELECT c.limit_ssl, c.limit_ssl_letsencrypt FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', $ph->default_group());
	if($lim) {
		$ssl_allowed = ($lim['limit_ssl'] === 'y');
		$le_allowed = ($lim['limit_ssl_letsencrypt'] === 'y');
	}
}

$app->uses('tpl');
$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/host_edit.htm');

$cfg = array(
	'data' => $data,
	'servers' => $servers,
	'client_groups' => ($id === 0) ? $ph->client_groups() : array(),
	'is_admin' => $ph->is_admin(),
	'show_owner' => ($id === 0) && ($ph->is_admin() || $ph->is_reseller()),
	'ssl_allowed' => $ssl_allowed,
	'le_allowed' => $le_allowed,
	'sslimport' => $ph->sslimport_available(),
	'token' => $ph->token(),
	'lang' => $ph->wb,
);
$app->tpl->setVar('ph_config', json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE));
$app->tpl->setVar($ph->wb);
$app->tpl->setVar('ph_title', $id > 0 ? $ph->t('edit_head_txt') : $ph->t('new_head_txt'));
$app->tpl->setVar('is_admin', $ph->is_admin() ? 1 : 0);

$app->tpl_defaults();
$app->tpl->pparse();
