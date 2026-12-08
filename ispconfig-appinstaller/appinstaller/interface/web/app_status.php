<?php
/**
 * App installer - JSON status of one app (polled by app_show).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/appinstaller_panel.inc.php';

$app->auth->check_module_permissions('sites');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$ai = new appinstaller_panel();
$inst = $ai->get_instance(isset($_GET['id']) ? $_GET['id'] : 0);
if(!$inst) { echo json_encode(array('ok' => false)); exit; }
$s = $ai->status($inst['id']);
$info = json_decode((string)$s['info'], true);
if(!is_array($info)) $info = array();
$out = array(
	'ok' => true,
	'state' => $s['state'],
	'state_label' => $ai->state_label($s['state']),
	'state_class' => $ai->state_class($s['state']),
	'progress' => intval($s['progress']),
	'step' => (string)$s['step'],
	'message' => (string)$s['message'],
	'version' => (string)$s['installed_version'],
	'url' => (string)$s['url'],
	'log' => (string)$s['log'],
	'container_log' => (string)$s['container_log'],
	'updated' => intval($s['updated']),
);
if(isset($info['containers'])) $out['containers'] = (string)$info['containers'];
if(isset($info['mem'])) $out['mem'] = (string)$info['mem'];
echo json_encode($out);
