<?php

/**
 * ISPConfig extension "sslimport": certificate store (Sites → Websites → SSL certificates).
 * The page only renders the data; actions go through ajax.php.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/sslimport_panel.inc.php';
require_once __DIR__.'/lib/sslimport_store.inc.php';

$app->auth->check_module_permissions('sites');
if(!sslimport_user_may_ssl()) $app->error(sslimport_t('err_no_permission'));

$app->uses('tpl');
$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/store.htm');

$certs = array();
foreach(sslimport_store_list() as $c) {
	$certs[] = array(
		'id' => (int)$c['sslimport_cert_id'],
		'name' => $c['name'],
		'sans' => (string)$c['sans'],
		'issuer' => $c['issuer'],
		'key_type' => $c['key_type'],
		'valid_to' => (int)$c['valid_to'],
		'valid_until' => gmdate('Y-m-d', $c['valid_from']).' – '.gmdate('Y-m-d', $c['valid_to']),
		'owner_name' => (string)$c['owner_name'],
		'websites' => $c['websites'],
		'can_update' => (bool)sslimport_store_get($c['sslimport_cert_id'], 'u'),
		'can_delete' => (bool)sslimport_store_get($c['sslimport_cert_id'], 'd'),
	);
}
$cfg = sslimport_config();
$config = array(
	'url' => 'sslimport/ajax.php',
	'token' => sslimport_token(),
	'web_id' => 0,
	'max_files' => (int)$cfg['max_files'],
	'owners' => sslimport_owner_options(),
	'default_owner' => (int)$_SESSION['s']['user']['default_group'],
	'certs' => $certs,
	'lang' => sslimport_js_texts(),
);
$app->tpl->setVar('sslimport_config', htmlspecialchars(json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8'));
$app->tpl->setVar('sslimport_version', SSLIMPORT_VERSION);
$app->tpl->setVar('store_title', htmlspecialchars(sslimport_t('js_store_title'), ENT_QUOTES, 'UTF-8'));

$app->tpl_defaults();
$app->tpl->pparse();
