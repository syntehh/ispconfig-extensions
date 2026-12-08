<?php
/**
 * App installer - server settings overview (admin).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/appinstaller_panel.inc.php';

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Only allowed for administrators.');

$ai = new appinstaller_panel();
$h = function($s) { return appinstaller_panel::h($s); };

$servers = $app->db->queryAllRecords('SELECT s.server_id, s.server_name, s.db_server, a.enabled, a.allow_programs, a.allow_containers, a.docker_ok, a.port_from, a.port_to, a.server_info, a.updated
	FROM server s LEFT JOIN appinstaller_server a ON a.server_id = s.server_id WHERE s.web_server = 1 ORDER BY s.server_name');
$rows = array();
foreach($servers as $s) {
	$info = json_decode((string)$s['server_info'], true);
	if(!is_array($info)) $info = array();
	$cnt = $app->db->queryOneRecord('SELECT COUNT(*) AS n FROM appinstaller_instance WHERE server_id = ?', $s['server_id']);
	$rows[] = array(
		'server_id' => intval($s['server_id']),
		'server_name' => $h($s['server_name']),
		'enabled' => $s['enabled'] == 'y' ? 1 : 0,
		'programs' => $s['allow_programs'] == 'y' ? 1 : 0,
		'containers' => ($s['allow_containers'] == 'y' && $s['docker_ok'] == 'y') ? 1 : 0,
		'docker' => $h(isset($info['docker']) ? $info['docker'] : ($s['docker_ok'] == 'y' ? 'ok' : '–')),
		'php' => $h(isset($info['php']) ? implode(', ', (array)$info['php']) : ''),
		'ports' => $s['port_from'] ? intval($s['port_from']).'–'.intval($s['port_to']) : '',
		'apps' => intval($cnt['n']),
		'seen' => $s['updated'] ? $h(date('Y-m-d H:i', intval($s['updated']))) : '–',
	);
}
$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/server_list.htm');
$app->tpl->setVar($ai->wb);
$app->tpl->setLoop('records', $rows);
$app->tpl_defaults();
$app->tpl->pparse();
