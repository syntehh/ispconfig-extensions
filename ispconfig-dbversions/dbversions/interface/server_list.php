<?php
/**
 * ISPConfig-Extension "dbversions" – System → Datenbank-Versionen (Serverliste)
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/dbversions_panel.inc.php';
dbversions_panel::init();

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Allowed for administrators only.');

$app->uses('tpl');
$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', ISPC_WEB_PATH.'/dbversions/templates/dbv_server_list.htm');
$wb = dbversions_panel::wordbook();
$de = $_SESSION['s']['language'] == 'de';

// Zeile je Datenbank-/Webserver anlegen
foreach($app->db->queryAllRecords("SELECT server_id FROM server WHERE (db_server = 1 OR web_server = 1) AND mirror_server_id = 0") as $s) {
	$app->db->query("INSERT IGNORE INTO dbversions_server (server_id, versions) VALUES (?, ?)", $s['server_id'], implode(',', dbversions_catalog::default_versions()));
}

$rows = array();
foreach($app->db->queryAllRecords("SELECT s.server_name, d.* FROM dbversions_server d JOIN server s ON s.server_id = d.server_id ORDER BY s.server_name") as $r) {
	$n = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM web_database w JOIN dbversions_database v ON v.database_id = w.database_id WHERE w.server_id = ?", $r['server_id']);
	$per = array();
	foreach(array_filter(explode(',', (string)$r['versions'])) as $k) { $v = dbversions_catalog::get($k); if($v) $per[$v['engine']][] = $v['version']; }
	$labels = array();
	foreach(dbversions_catalog::$engines as $e => $name) {
		if(empty($per[$e])) continue;
		usort($per[$e], 'version_compare');
		$labels[] = $name.' '.(count($per[$e]) > 3 ? $per[$e][0].' – '.end($per[$e]).' ('.count($per[$e]).')' : implode(', ', $per[$e]));
	}
	$online = $r['last_seen'] > time() - 300;
	$rows[] = array(
		'server_id' => $r['server_id'],
		'server_name' => dbversions_panel::h($r['server_name']),
		'enabled' => $r['enabled'] == 'y' ? ($de ? 'Ja' : 'Yes') : ($de ? 'Nein' : 'No'),
		'enabled_class' => $r['enabled'] == 'y' ? 'success' : 'default',
		'docker' => $r['docker_version'] ? dbversions_panel::h('Docker '.$r['docker_version']) : ($r['last_seen'] ? ($de ? 'Docker nicht erreichbar' : 'Docker not reachable') : ($de ? 'noch keine Meldung' : 'no report yet')),
		'online' => $online ? 1 : 0,
		'versions' => dbversions_panel::h($labels ? implode(', ', $labels) : '–'),
		'count' => intval($n['n']),
		'ports' => intval($r['port_min']).'–'.intval($r['port_max']),
	);
}
$app->tpl->setLoop('records', $rows);
$app->tpl->setVar(array(
	'title_txt' => $de ? 'Datenbank-Versionen' : 'Database versions',
	'intro_txt' => $de ? 'Server freischalten, auf denen Datenbanken als eigener Container (MySQL, MariaDB, PostgreSQL in wählbaren Versionen) laufen dürfen. Docker muss auf dem Server installiert sein.' : 'Enable servers on which databases may run as their own container (MySQL, MariaDB, PostgreSQL in selectable versions). Docker must be installed on the server.',
	'col_server_txt' => 'Server', 'col_enabled_txt' => $de ? 'Freigeschaltet' : 'Enabled', 'col_docker_txt' => 'Docker',
	'col_versions_txt' => $de ? 'Versionen' : 'Versions', 'col_count_txt' => $de ? 'Datenbanken' : 'Databases', 'col_ports_txt' => 'Ports',
	'edit_txt' => $de ? 'Bearbeiten' : 'Edit',
	'custom_versions_txt' => $de ? 'Eigene Versionen verwalten (z. B. PostgreSQL 16.8)' : 'Manage custom versions (e.g. PostgreSQL 16.8)',
));
$app->tpl_defaults();
$app->tpl->pparse();
