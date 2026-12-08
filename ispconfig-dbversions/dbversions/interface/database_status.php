<?php
/**
 * ISPConfig-Extension "dbversions" – Status einer Container-Datenbank (JSON für das Formular)
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/dbversions_panel.inc.php';
dbversions_panel::init();

$app->auth->check_module_permissions('sites');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$db = dbversions_panel::get_database($id, 'r');
if(!$db || !dbversions_catalog::is_container_type($db['type'])) { echo json_encode(array('ok' => false)); exit; }
$ver = dbversions_catalog::get($db['type']);
$dbv = $app->db->queryOneRecord("SELECT * FROM dbversions_database WHERE database_id = ?", $id);
$st = $app->db->queryOneRecord("SELECT * FROM dbversions_status WHERE database_id = ?", $id);
$srv = dbversions_panel::server($db['server_id']);
$can_edit = (bool)dbversions_panel::get_database($id, 'u');

if(!$st) $st = array('state' => 'missing', 'pending' => 'sync');
unset($st['applied_settings']);
foreach(array('size_bytes', 'mem_bytes', 'mem_limit', 'action_time', 'updated', 'last_update', 'last_backup') as $k) if(isset($st[$k])) $st[$k] = (float)$st[$k];
// veraltete Statusmeldung (Server meldet sich nicht)
if(isset($st['updated']) && $st['updated'] > 0 && $st['updated'] < time() - 600 && $st['state'] == 'running') $st['state'] = 'error';

$remote = '';
if($db['remote_access'] == 'y' && $srv && $srv['remote_enabled'] == 'y') {
	$remote = $srv['remote_ip'];
	if($remote == '') {
		$ip = $app->db->queryOneRecord("SELECT ip_address FROM server_ip WHERE server_id = ? AND ip_type = 'IPv4' ORDER BY server_ip_id LIMIT 1", $db['server_id']);
		$remote = $ip ? $ip['ip_address'] : '';
	}
}

$backups = array();
foreach($app->db->queryAllRecords("SELECT * FROM dbversions_backup WHERE database_id = ? ORDER BY created DESC LIMIT 50", $id) as $b) {
	$bv = dbversions_catalog::get($b['db_version']);
	$backups[] = array('id' => intval($b['backup_id']), 'created' => intval($b['created']), 'size' => (float)$b['size'], 'kind' => $b['kind'], 'version' => $bv ? $bv['label'] : $b['db_version']);
}

$csrf = $can_edit ? $app->auth->csrf_token_get('dbversions_action') : null;
$adminer = is_file(__DIR__.'/adminer.php') ? 'dbversions/adminer_open.php?dbv='.$id : null;

echo json_encode(array(
	'ok' => true,
	'label' => $ver['label'],
	'engine' => $ver['engine'],
	'status' => $st,
	'quota_mb' => intval($db['database_quota']),
	'conn' => array('host' => $srv ? $srv['bind_ip'] : '127.0.0.1', 'port' => $dbv ? intval($dbv['host_port']) : 0, 'remote' => $remote, 'ssl' => $dbv && $dbv['ssl_enforce'] == 'y'),
	'backups' => $backups,
	'can_edit' => $can_edit,
	'csrf' => $csrf ? array('id' => $csrf['csrf_id'], 'key' => $csrf['csrf_key']) : null,
	'adminer' => $adminer,
));
