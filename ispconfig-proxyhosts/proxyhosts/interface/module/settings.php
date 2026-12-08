<?php
/**
 * ISPConfig extension "proxyhosts" - settings of the admin (targets clients may use)
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('sites');
require_once __DIR__.'/lib/proxyhosts_panel.inc.php';
$ph = new proxyhosts_panel();
if(!$ph->is_admin()) $app->error($ph->t('err_no_permission'));

$servers = array();
foreach($ph->web_servers() as $s) {
	$set = $ph->server_settings($s['id']);
	$servers[] = array(
		'server_id' => $s['id'],
		'server_name' => htmlspecialchars($s['label'], ENT_QUOTES, 'UTF-8'),
		'client_allowlist' => htmlspecialchars((string)$set['client_allowlist'], ENT_QUOTES, 'UTF-8'),
		'container_checked' => $set['allow_container_ports'] === 'y' ? 'checked' : '',
		'container_ext' => is_dir(ISPC_WEB_PATH.'/container') ? 1 : 0,
	);
}

$app->uses('tpl');
$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/settings.htm');
$app->tpl->setVar($ph->wb);
$app->tpl->setLoop('servers', $servers);
$app->tpl->setVar('ph_config', json_encode(array('token' => $ph->token(), 'lang' => $ph->wb), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE));
$app->tpl_defaults();
$app->tpl->pparse();
