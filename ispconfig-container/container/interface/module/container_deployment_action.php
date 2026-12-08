<?php

/*
 * Actions and status of a Docker Compose deployment.
 *
 * GET  id, status=1[, log=1]       -> JSON status for polling
 * POST id, op[, service, file]     -> sys_remoteaction for the server
 *   op = start|stop|restart|recreate|pull   (service optional for start/stop/restart)
 *        logs       watch the log for 10 minutes
 *        backup|backups|restore|backup_delete
 *
 * Every JSON answer carries a fresh csrf token for the next POST.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');
$app->uses('tform,container_spec,container_compose');
require_once 'lib/container_panel.inc.php';

$app->tform->formDef = array('auth' => 'yes', 'db_table' => 'container_deployment', 'db_table_idx' => 'deployment_id');
$wb = container_panel::wordbook('container_deployment');

function deploy_json($data) {
	global $app;
	$csrf = $app->auth->csrf_token_get('container_deployment_action');
	$data['csrf_id'] = $csrf['csrf_id'];
	$data['csrf_key'] = $csrf['csrf_key'];
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($data);
	exit;
}

$id = $app->functions->intval(isset($_REQUEST['id']) ? $_REQUEST['id'] : 0);
if($id < 1) deploy_json(array('ok' => false, 'msg' => 'Invalid ID'));

$perm = ($_SERVER['REQUEST_METHOD'] == 'POST') ? 'u' : 'r';
$rec = $app->db->queryOneRecord("SELECT * FROM container_deployment WHERE deployment_id = ? AND ".$app->tform->getAuthSQL($perm), $id);
if(!is_array($rec) || empty($rec)) deploy_json(array('ok' => false, 'msg' => $app->lng('error_no_view_permission')));

/* ---------------- status ---------------- */
if($_SERVER['REQUEST_METHOD'] != 'POST') {
	$st = $app->db->queryOneRecord("SELECT state, services, history, backups, user_stopped, last_error, last_action, last_action_ts, log_tail, log_updated, updated FROM container_deployment_status WHERE deployment_id = ?", $id);
	if(!is_array($st)) $st = array('state' => 'pending');
	foreach(array('services', 'history', 'backups') as $k) {
		$st[$k] = (isset($st[$k]) && $st[$k] != '') ? json_decode($st[$k], true) : array();
	}
	$st['updated'] = isset($st['updated']) ? intval($st['updated']) : 0;
	$st['log_updated'] = isset($st['log_updated']) ? intval($st['log_updated']) : 0;
	if(empty($_GET['log'])) unset($st['log_tail']);
	$p = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM sys_remoteaction WHERE server_id = ? AND action_type = 'container_deploy' AND action_state = 'pending' AND action_param LIKE ? AND action_param NOT LIKE '%\"op\":\"logs\"%' AND action_param NOT LIKE '%\"op\":\"backups\"%'", $rec['server_id'], '{"id":'.$id.',%');
	$st['actions_pending'] = intval($p['cnt']);
	$p = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM sys_datalog, server WHERE sys_datalog.dbtable = 'container_deployment' AND sys_datalog.dbidx = ? AND server.server_id = ? AND sys_datalog.datalog_id > server.updated", 'deployment_id:'.$id, $rec['server_id']);
	$st['changes_pending'] = intval($p['cnt']);
	deploy_json(array('ok' => true, 'status' => $st));
}

/* ---------------- actions ---------------- */
$app->auth->csrf_token_check('POST');

if(!$app->auth->is_admin()) {
	$gid = $app->functions->intval($_SESSION['s']['user']['default_group']);
	$client = $app->db->queryOneRecord("SELECT client.locked FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", $gid);
	if(is_array($client) && $client['locked'] == 'y') deploy_json(array('ok' => false, 'msg' => $app->lng('client_you_are_locked')));
}

$op = isset($_POST['op']) ? (string)$_POST['op'] : '';
$service = isset($_POST['service']) ? (string)$_POST['service'] : '';
$file = isset($_POST['file']) ? (string)$_POST['file'] : '';
$ops = array('start', 'stop', 'restart', 'recreate', 'pull', 'logs', 'backup', 'backups', 'restore', 'backup_delete');
if(!in_array($op, $ops, true)) deploy_json(array('ok' => false, 'msg' => 'Unknown action'));
if($service !== '' && (!in_array($op, array('start', 'stop', 'restart'), true) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/', $service))) deploy_json(array('ok' => false, 'msg' => 'Invalid service'));
if(in_array($op, array('restore', 'backup_delete'), true) && !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}\.tar\.gz$/', $file)) deploy_json(array('ok' => false, 'msg' => 'Invalid file'));
if($rec['active'] != 'y' && !in_array($op, array('stop', 'logs', 'backups', 'backup', 'backup_delete'), true)) deploy_json(array('ok' => false, 'msg' => $wb['action_inactive_txt']));

$param = array('id' => $id, 'op' => $op);
if($service !== '') $param['service'] = $service;
if($file !== '') $param['file'] = $file;
$app->db->query("INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) VALUES (?, UNIX_TIMESTAMP(), 'container_deploy', ?, 'pending', '')", $rec['server_id'], json_encode($param));
if(!$app->db->insertID()) deploy_json(array('ok' => false, 'msg' => 'Could not queue the action.'));

if($op == 'logs') {
	$app->db->query("INSERT INTO container_deployment_status (deployment_id, server_id, log_watch_until, updated) VALUES (?, ?, UNIX_TIMESTAMP() + 600, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE log_watch_until = UNIX_TIMESTAMP() + 600", $id, $rec['server_id']);
	deploy_json(array('ok' => true, 'msg' => ''));
}
if($op == 'backups') deploy_json(array('ok' => true, 'msg' => ''));

$app->db->query("INSERT INTO container_deployment_status (deployment_id, server_id, last_action, last_action_ts, updated) VALUES (?, ?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_action = VALUES(last_action), last_action_ts = VALUES(last_action_ts)", $id, $rec['server_id'], $op.' (queued)');
deploy_json(array('ok' => true, 'msg' => $wb['action_queued_txt']));
