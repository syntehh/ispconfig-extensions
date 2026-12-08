<?php

/**
 * phpversions - Admin-Seite: erkannte Versionen je Server und Einstellungen.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Allowed for administrators only.');

$app->uses('tpl,phpversions,getconf');

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/phpversions.htm');

$wb = array();
$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_phpversions.lng';
if(!is_file($lng_file)) $lng_file = 'lib/lang/en_phpversions.lng';
include $lng_file;

$msg = '';
$error = '';

$action = isset($_GET['phpversions_action']) ? $_GET['phpversions_action'] : '';
if($_SERVER['REQUEST_METHOD'] === 'POST' && ($action === 'save' || $action === 'scan')) {
	$app->auth->csrf_token_check();

	if($action === 'save') {
		$app->phpversions->save_settings(array(
			'sort' => isset($_POST['sort']) ? $_POST['sort'] : '',
			'default_position' => isset($_POST['default_position']) ? $_POST['default_position'] : '',
			'default_show_version' => (isset($_POST['default_show_version']) && $_POST['default_show_version'] === 'y') ? 'y' : 'n',
		));
		$msg = $wb['settings_saved_txt'];
	} elseif($action === 'scan') {
		$servers = $app->db->queryAllRecords("SELECT server_id FROM server WHERE web_server = 1 AND active = 1");
		foreach($servers as $s) {
			$pending = $app->db->queryOneRecord("SELECT action_id FROM sys_remoteaction WHERE server_id = ? AND action_type = 'phpversions_scan' AND action_state = 'pending'", $s['server_id']);
			if($pending) continue;
			$app->db->query("INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) VALUES (?, UNIX_TIMESTAMP(), 'phpversions_scan', '', 'pending', '')", $s['server_id']);
		}
		$msg = $wb['scan_scheduled_txt'];
	}
}

$settings = $app->phpversions->get_settings();
$detected = $app->phpversions->get_detected();

function phpversions_entry_row($entry, $type) {
	$order = $type === 'cgi' ? array('cgi', 'fpm', 'cli') : array('fpm', 'cgi', 'cli');
	foreach($order as $k) {
		if(!empty($entry[$k])) return array('version' => $entry[$k]['version'], 'binary' => $entry[$k]['binary'], 'source' => strtoupper($k));
	}
	return array('version' => '', 'binary' => '', 'source' => '');
}

$servers_out = array();
$servers = $app->db->queryAllRecords("SELECT server_id, server_name FROM server WHERE web_server = 1 ORDER BY server_name");
foreach($servers as $server) {
	$sid = intval($server['server_id']);
	$d = isset($detected[$sid]) ? $detected[$sid] : null;
	$web_config = $app->getconf->get_server_config($sid, 'web');
	$rows = array();

	// System-PHP
	$e = phpversions_entry_row($d ? $d['default'] : array(), 'fpm');
	$name = !empty($web_config['php_default_name']) ? $web_config['php_default_name'] : 'Default';
	$rows[] = array(
		'name' => $app->functions->htmlentities($name).' <span class="badge">'.$wb['system_php_txt'].'</span>',
		'version' => $app->functions->htmlentities($e['version']),
		'binary' => $app->functions->htmlentities($e['binary']),
		'source' => $e['source'],
		'state' => $e['version'] !== '' ? 'ok' : 'missing',
		'not_detected_txt' => $wb['not_detected_txt'],
		'active' => (!empty($web_config['php_default_hide']) && $web_config['php_default_hide'] == 'y') ? $wb['hidden_txt'] : $wb['yes_txt'],
	);

	$records = $app->db->queryAllRecords("SELECT * FROM server_php WHERE server_id = ? ORDER BY sortprio, server_php_id DESC", $sid);
	foreach($records as $rec) {
		$id = intval($rec['server_php_id']);
		$type = (!empty($rec['php_fpm_init_script']) && !empty($rec['php_fpm_ini_dir'])) ? 'fpm' : 'cgi';
		$e = phpversions_entry_row(($d && isset($d['php'][$id])) ? $d['php'][$id] : array(), $type);
		$rows[] = array(
			'name' => $app->functions->htmlentities($rec['name']),
			'version' => $app->functions->htmlentities($e['version']),
			'binary' => $app->functions->htmlentities($e['binary']),
			'source' => $e['source'],
			'state' => $e['version'] !== '' ? 'ok' : 'missing',
			'not_detected_txt' => $wb['not_detected_txt'],
			'active' => $rec['active'] == 'y' ? $wb['yes_txt'] : $wb['no_txt'],
		);
	}

	$servers_out[] = array(
		'server_name' => $app->functions->htmlentities($server['server_name']),
		'detected_at_txt' => $wb['detected_at_txt'],
		'detected_at' => $d ? date('d.m.Y H:i:s', $d['detected_at']) : $wb['never_txt'],
		'rows' => $rows,
	);
}
$app->tpl->setLoop('servers', $servers_out);

$options = array(
	'sort' => array('version_asc' => $wb['sort_version_asc_txt'], 'version_desc' => $wb['sort_version_desc_txt'], 'core' => $wb['sort_core_txt']),
	'default_position' => array('end' => $wb['default_position_end_txt'], 'start' => $wb['default_position_start_txt']),
);
foreach($options as $field => $values) {
	$html = '';
	foreach($values as $value => $label) {
		$html .= '<option value="'.$value.'"'.($settings[$field] === $value ? ' selected="selected"' : '').'>'.$app->functions->htmlentities($label).'</option>';
	}
	$app->tpl->setVar($field.'_options', $html);
}
$app->tpl->setVar('default_show_version_checked', $settings['default_show_version'] === 'y' ? 'checked="checked"' : '');

$app->tpl->setVar('msg', $app->functions->htmlentities($msg));
$app->tpl->setVar('error', $app->functions->htmlentities($error));

$csrf_token = $app->auth->csrf_token_get('phpversions');
$app->tpl->setVar('_csrf_id', $csrf_token['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf_token['csrf_key']);

$app->tpl->setVar($wb);
$app->tpl_defaults();
$app->tpl->pparse();
