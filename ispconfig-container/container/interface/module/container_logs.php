<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');
$app->uses('tpl,tform');

$id = $app->functions->intval(isset($_GET['id']) ? $_GET['id'] : 0);

$app->tform->formDef = array('auth' => 'yes', 'db_table' => 'container_instance', 'db_table_idx' => 'container_id');
$rec = $app->db->queryOneRecord("SELECT container_id, name, parent_domain_id, server_id FROM container_instance WHERE container_id = ? AND ".$app->tform->getAuthSQL('r'), $id);
if(!is_array($rec) || empty($rec)) $app->error($app->lng('error_no_view_permission'));

$site = $app->db->queryOneRecord("SELECT domain FROM web_domain WHERE domain_id = ?", $rec['parent_domain_id']);
$status = $app->db->queryOneRecord("SELECT log_tail, log_updated FROM container_status WHERE container_id = ?", $id);

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/container_logs.htm');

$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_container.lng';
if(!file_exists($lng_file)) $lng_file = 'lib/lang/en_container.lng';
$wb = array();
include $lng_file;
$app->tpl->setVar($wb);

$app->tpl->setVar('container_id', $id);
$app->tpl->setVar('container_name', $rec['name'], true);
$app->tpl->setVar('domain', is_array($site) ? $site['domain'] : '', true);
$app->tpl->setVar('log_tail', is_array($status) ? (string)$status['log_tail'] : '', true);
$app->tpl->setVar('log_updated', (is_array($status) && $status['log_updated'] > 0) ? date('d.m.Y H:i:s', $status['log_updated']) : '-');

$csrf = $app->auth->csrf_token_get('container_action');
$app->tpl->setVar('action_csrf_id', $csrf['csrf_id']);
$app->tpl->setVar('action_csrf_key', $csrf['csrf_key']);

$app->tpl_defaults();
$app->tpl->pparse();
