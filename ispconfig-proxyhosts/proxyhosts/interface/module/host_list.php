<?php
/**
 * ISPConfig extension "proxyhosts" - list of proxy hosts (Websites -> Proxy-Host)
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('sites');
require_once __DIR__.'/lib/proxyhosts_panel.inc.php';
$ph = new proxyhosts_panel();

// Proxy host rows whose website was deleted outside the sites module (no panel event) are removed here.
$orphans = $app->db->queryAllRecords('SELECT h.host_id FROM proxyhosts_host h LEFT JOIN web_domain w ON w.domain_id = h.domain_id WHERE w.domain_id IS NULL');
foreach((array)$orphans as $o) $app->db->datalogDelete('proxyhosts_host', 'host_id', $o['host_id']);

$app->uses('tpl');
$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/host_list.htm');

$csrf = $app->auth->csrf_token_get('web_vhost_domain_del');
$servers = $ph->web_servers();
$cfg = array(
	'hosts' => $ph->list_hosts(),
	'is_admin' => $ph->is_admin(),
	'show_client' => $ph->is_admin() || $ph->is_reseller(),
	'show_server' => count($servers) > 1,
	'can_add' => ($app->auth->get_client_limit($ph->user_id(), 'web_domain') != 0) && !empty($servers),
	'csrf_id' => $csrf['csrf_id'],
	'csrf_key' => $csrf['csrf_key'],
	'phpsessid' => session_id(),
	'now' => time(),
	'lang' => $ph->wb,
);
$app->tpl->setVar('ph_config', json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE));
$app->tpl->setVar($ph->wb);
$app->tpl->setVar('is_admin', $ph->is_admin() ? 1 : 0);
$app->tpl->setVar('can_add', $cfg['can_add'] ? 1 : 0);

$app->tpl_defaults();
$app->tpl->pparse();
