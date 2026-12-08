<?php
/**
 * ISPConfig-Extension "dbversions" – Aktionen für eine Container-Datenbank (POST, CSRF-geschützt)
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/dbversions_panel.inc.php';
dbversions_panel::init();

$app->auth->check_module_permissions('sites');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if($_SERVER['REQUEST_METHOD'] != 'POST') { echo json_encode(array('ok' => false)); exit; }
$app->auth->csrf_token_check('POST');
$de = $_SESSION['s']['language'] == 'de';

$id = isset($_POST['id']) ? intval($_POST['id']) : 0;
$action = isset($_POST['action']) ? $_POST['action'] : '';
$backup_id = isset($_POST['backup_id']) ? intval($_POST['backup_id']) : 0;
$db = dbversions_panel::get_database($id, 'u');
$out = array('ok' => false);
$csrf = $app->auth->csrf_token_get('dbversions_action');
$out['csrf'] = array('id' => $csrf['csrf_id'], 'key' => $csrf['csrf_key']);

$map = array('restart' => 'dbv_restart', 'update' => 'dbv_update', 'backup' => 'dbv_backup', 'restore' => 'dbv_restore', 'bdelete' => 'dbv_bdelete', 'bexport' => 'dbv_bexport');
if(!$db || !dbversions_catalog::is_container_type($db['type']) || !isset($map[$action])) {
	$out['msg'] = $de ? 'Keine Berechtigung.' : 'Permission denied.';
	echo json_encode($out); exit;
}
// Kunden: gesperrter Kunde darf nichts ändern
if(!$app->auth->is_admin()) {
	$c = $app->db->queryOneRecord("SELECT client.locked FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", intval($_SESSION['s']['user']['default_group']));
	if($c && $c['locked'] == 'y') { $out['msg'] = $app->lng('client_you_are_locked'); echo json_encode($out); exit; }
}
if(in_array($action, array('restore', 'bdelete', 'bexport'))) {
	$b = $app->db->queryOneRecord("SELECT backup_id FROM dbversions_backup WHERE backup_id = ? AND database_id = ?", $backup_id, $id);
	if(!$b) { $out['msg'] = $de ? 'Backup nicht gefunden.' : 'Backup not found.'; echo json_encode($out); exit; }
}
// Nicht mehrfach gleichzeitig dieselbe Aktion
$pending = $app->db->queryOneRecord("SELECT action_id FROM sys_remoteaction WHERE server_id = ? AND action_type = ? AND action_state = 'pending' AND action_param LIKE ?", $db['server_id'], $map[$action], '%"database_id":'.$id.',%');
if($pending) { $out['ok'] = true; $out['msg'] = $de ? 'Diese Aktion ist bereits beauftragt.' : 'This action is already queued.'; echo json_encode($out); exit; }

$ok = dbversions_panel::remote_action($db['server_id'], $map[$action], array('database_id' => $id, 'backup_id' => $backup_id));
$out['ok'] = $ok;
$out['msg'] = $ok ? ($de ? 'Auftrag übermittelt. Er wird innerhalb einer Minute ausgeführt, das Ergebnis erscheint im Status.' : 'Request sent. It runs within a minute; the result appears in the status.') : ($de ? 'Auftrag konnte nicht gespeichert werden.' : 'Could not store the request.');
echo json_encode($out);
