<?php
/**
 * ISPConfig-Extension "dbversions" – Adminer für eine Container-Datenbank öffnen.
 *
 * Prüft die Rechte des Panel-Benutzers und stellt ein Zugangsticket aus (Cookie + Datei in
 * interface/temp, 8 Stunden gültig). Adminer selbst läuft danach mit eigener Sitzung, getrennt
 * von der ISPConfig-Sitzung, und verbindet sich nur mit der Datenbank aus dem Ticket.
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/dbversions_panel.inc.php';
dbversions_panel::init();

$app->auth->check_module_permissions('sites');

$id = isset($_GET['dbv']) ? intval($_GET['dbv']) : 0;
$db = dbversions_panel::get_database($id, 'r');
if(!$db || !dbversions_catalog::is_container_type($db['type'])) die('Keine Berechtigung.');
$dbv = $app->db->queryOneRecord("SELECT * FROM dbversions_database WHERE database_id = ?", $id);
$srv = dbversions_panel::server($db['server_id']);
if(!$dbv || !$srv) die('Keine Berechtigung.');

$host = $srv['bind_ip'];
// Datenbank auf einem anderen Server: über die IP für Fremdzugriff (dort muss die Panel-IP erlaubt sein)
if(isset($conf['server_id']) && intval($conf['server_id']) != intval($db['server_id'])) {
	$host = $srv['remote_ip'];
	if($host == '') {
		$ip = $app->db->queryOneRecord("SELECT ip_address FROM server_ip WHERE server_id = ? AND ip_type = 'IPv4' ORDER BY server_ip_id LIMIT 1", $db['server_id']);
		$host = $ip ? $ip['ip_address'] : '';
	}
}
$users = array();
foreach(array('database_user_id', 'database_ro_user_id') as $col) {
	if(!empty($db[$col])) {
		$u = $app->db->queryOneRecord("SELECT database_user FROM web_database_user WHERE database_user_id = ?", $db[$col]);
		if($u && !in_array($u['database_user'], $users)) $users[] = $u['database_user'];
	}
}
$ver = dbversions_catalog::get($db['type']);
$ticket = array(
	'id' => $id,
	'driver' => $ver['engine'] == 'pgsql' ? 'pgsql' : 'server',
	'host' => $host.':'.intval($dbv['host_port']),
	'database' => $db['database_name'],
	'users' => $users,
	'label' => $ver['label'],
	'expires' => time() + 8 * 3600,
	'panel_user' => intval($_SESSION['s']['user']['userid']),
);

// Alte Tickets aufräumen
foreach(glob(ISPC_ROOT_PATH.'/temp/dbv_adminer_*.json') as $f) {
	if(filemtime($f) < time() - 9 * 3600) @unlink($f);
}
$token = bin2hex(random_bytes(32));
$file = ISPC_ROOT_PATH.'/temp/dbv_adminer_'.hash('sha256', $token).'.json';
file_put_contents($file, json_encode($ticket));
chmod($file, 0600);
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off');
setcookie('dbv_adminer_'.$id, $token, array('expires' => 0, 'path' => '/dbversions/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict'));
header('Location: adminer.php?'.http_build_query(array($ticket['driver'] => 'dbv'.$id, 'username' => $users ? $users[0] : '', 'db' => $db['database_name'])));
