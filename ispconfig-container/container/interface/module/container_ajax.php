<?php

/* Website list of the deployment form, filtered by server and client */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');
$app->uses('tform');
$app->tform->formDef = array('auth' => 'yes', 'db_table' => 'web_domain', 'db_table_idx' => 'domain_id');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$type = isset($_GET['type']) ? $_GET['type'] : '';
if($type == 'domains') {
	$server_id = $app->functions->intval(isset($_GET['server_id']) ? $_GET['server_id'] : 0);
	$group_id = $app->functions->intval(isset($_GET['group_id']) ? $_GET['group_id'] : 0);
	$sql = "SELECT web_domain.domain_id, web_domain.domain FROM web_domain, container_server WHERE web_domain.type = 'vhost' AND container_server.server_id = web_domain.server_id AND container_server.active = 'y' AND ".$app->tform->getAuthSQL('r', 'web_domain');
	$params = array();
	if($server_id > 0) { $sql .= " AND web_domain.server_id = ?"; $params[] = $server_id; }
	if($group_id > 0) { $sql .= " AND web_domain.sys_groupid = ?"; $params[] = $group_id; }
	$sql .= " ORDER BY web_domain.domain";
	$rows = call_user_func_array(array($app->db, 'queryAllRecords'), array_merge(array($sql), $params));
	$out = array();
	if(is_array($rows)) foreach($rows as $r) $out[] = array('id' => intval($r['domain_id']), 'domain' => $r['domain']);
	echo json_encode($out);
	exit;
}
echo json_encode(array());
