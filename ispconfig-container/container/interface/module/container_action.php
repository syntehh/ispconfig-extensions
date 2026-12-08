<?php

/*
 * Container actions from the panel.
 *
 * POST id, op, _csrf_id, _csrf_key
 *   op = start|stop|restart|recreate|pull   -> sys_remoteaction for the server
 *   op = logs                               -> watch the log for 10 minutes (monitor cron refreshes it)
 *   op = proxy_on|proxy_off                 -> website redirect type "proxy" to the container (nginx)
 * GET  id, status=1                          -> JSON status (+ log tail) for polling
 *
 * Every JSON answer carries a fresh csrf token for the next POST.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/container_panel.inc.php';

$app->auth->check_module_permissions('container');
$app->uses('tform,container_spec');

// tform is used for the auth SQL helper only
$app->tform->formDef = array('auth' => 'yes', 'db_table' => 'container_instance', 'db_table_idx' => 'container_id');

// load the form wordbook for messages
$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_container.lng';
if(!file_exists($lng_file)) $lng_file = 'lib/lang/en_container.lng';
$wb = array();
include $lng_file;

function container_json($data) {
	global $app;
	$csrf = $app->auth->csrf_token_get('container_action');
	$data['csrf_id'] = $csrf['csrf_id'];
	$data['csrf_key'] = $csrf['csrf_key'];
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($data);
	exit;
}

$id = $app->functions->intval(isset($_REQUEST['id']) ? $_REQUEST['id'] : 0);
if($id < 1) container_json(array('ok' => false, 'msg' => 'Invalid ID'));

$perm = ($_SERVER['REQUEST_METHOD'] == 'POST') ? 'u' : 'r';
$rec = $app->db->queryOneRecord("SELECT * FROM container_instance WHERE container_id = ? AND ".$app->tform->getAuthSQL($perm), $id);
if(!is_array($rec) || empty($rec)) container_json(array('ok' => false, 'msg' => $app->lng('error_no_view_permission')));

/* ---------------- status polling ---------------- */
if($_SERVER['REQUEST_METHOD'] != 'POST') {
	$st = $app->db->queryOneRecord("SELECT state, health, status_text, last_error, last_action, last_action_ts, user_stopped, cpu_percent, mem_usage, mem_limit, pids, log_tail, log_updated, updated FROM container_status WHERE container_id = ?", $id);
	if(!is_array($st)) $st = array('state' => 'pending');
	$pending = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM sys_remoteaction WHERE server_id = ? AND action_type = 'container_action' AND action_state = 'pending' AND action_param LIKE ?", $rec['server_id'], '{"id":'.$id.',%');
	$st['actions_pending'] = intval($pending['cnt']);
	$datalog = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM sys_datalog, server WHERE sys_datalog.dbtable = 'container_instance' AND sys_datalog.dbidx = ? AND server.server_id = ? AND sys_datalog.datalog_id > server.updated", 'container_id:'.$id, $rec['server_id']);
	$st['changes_pending'] = intval($datalog['cnt']);
	if(empty($_GET['log'])) unset($st['log_tail']);
	else $st['log_updated_txt'] = $st['log_updated'] > 0 ? date('d.m.Y H:i:s', $st['log_updated']) : '-';
	container_json(array('ok' => true, 'status' => $st));
}

/* ---------------- actions (POST) ---------------- */
$app->auth->csrf_token_check('POST');

// locked clients may not change anything
if(!$app->auth->is_admin()) {
	$client_group_id = $app->functions->intval($_SESSION['s']['user']['default_group']);
	$client = $app->db->queryOneRecord("SELECT client.locked FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", $client_group_id);
	if(is_array($client) && $client['locked'] == 'y') container_json(array('ok' => false, 'msg' => $app->lng('client_you_are_locked')));
}

$op = isset($_POST['op']) ? $_POST['op'] : '';

if(in_array($op, array('start', 'stop', 'restart', 'recreate', 'pull'), true)) {
	if($rec['active'] != 'y' && $op != 'stop') container_json(array('ok' => false, 'msg' => $wb['action_inactive_txt']));
	$param = json_encode(array('id' => $id, 'op' => $op));
	$app->db->query("INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) VALUES (?, UNIX_TIMESTAMP(), 'container_action', ?, 'pending', '')", $rec['server_id'], $param);
	if(!$app->db->insertID()) container_json(array('ok' => false, 'msg' => 'Could not queue the action.'));
	$app->db->query("INSERT INTO container_status (container_id, server_id, last_action, last_action_ts, updated) VALUES (?, ?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_action = VALUES(last_action), last_action_ts = VALUES(last_action_ts)", $id, $rec['server_id'], $op.' (queued)');
	container_json(array('ok' => true, 'msg' => $wb['action_queued_txt']));
}

if($op == 'logs') {
	$app->db->query("INSERT INTO container_status (container_id, server_id, log_watch_until, updated) VALUES (?, ?, UNIX_TIMESTAMP() + 600, UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE log_watch_until = UNIX_TIMESTAMP() + 600", $id, $rec['server_id']);
	// immediate refresh through the remote action as well
	$param = json_encode(array('id' => $id, 'op' => 'logs'));
	$app->db->query("INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) VALUES (?, UNIX_TIMESTAMP(), 'container_action', ?, 'pending', '')", $rec['server_id'], $param);
	if(!$app->db->insertID()) container_json(array('ok' => false, 'msg' => 'Could not queue the action.'));
	container_json(array('ok' => true, 'msg' => ''));
}

if($op == 'proxy_on' || $op == 'proxy_off') {
	$site = $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ? AND ".$app->tform->getAuthSQL('u', 'web_domain'), $rec['parent_domain_id']);
	if(!is_array($site)) container_json(array('ok' => false, 'msg' => $app->lng('error_no_view_permission')));
	$app->uses('getconf');
	$web_config = $app->getconf->get_server_config($site['server_id'], 'web');
	if(!isset($web_config['server_type']) || $web_config['server_type'] != 'nginx') container_json(array('ok' => false, 'msg' => $wb['proxy_nginx_only_txt']));

	$cfg = $app->db->queryOneRecord("SELECT bind_ip FROM container_server WHERE server_id = ?", $rec['server_id']);
	$bind_ip = ($cfg && $cfg['bind_ip'] != '') ? $cfg['bind_ip'] : '127.0.0.1';
	$url = '';
	foreach(container_spec::parse_port_map($rec['port_map']) as $p) {
		if($p['proto'] == 'tcp' && $p['container'] == $rec['proxy_port']) $url = 'http://'.$bind_ip.':'.$p['host'].'/';
	}
	if($url == '') container_json(array('ok' => false, 'msg' => $wb['proxy_port_error_notmapped']));

	$owner = 'c'.intval($rec['container_id']);
	if($op == 'proxy_on') {
		if(container_panel::site_proxy_set($site['domain_id'], $owner, $url) != 'ok') container_json(array('ok' => false, 'msg' => $wb['proxy_location_conflict_txt']));
	} else {
		// only undo our own forwarding
		if(!container_panel::site_proxy_is($site, $owner, $url)) container_json(array('ok' => false, 'msg' => $wb['proxy_not_ours_txt']));
		if(!container_panel::site_proxy_clear($site['domain_id'])) {
			// redirect type "proxy" set by a version before 1.2.0
			$app->db->datalogUpdate('web_domain', array('redirect_type' => '', 'redirect_path' => ''), 'domain_id', $site['domain_id']);
		}
	}
	container_json(array('ok' => true, 'msg' => $wb['proxy_saved_txt']));
}

container_json(array('ok' => false, 'msg' => 'Unknown action'));
