<?php
/**
 * App installer - settings of one server (admin).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/appinstaller_panel.inc.php';

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Only allowed for administrators.');

$ai = new appinstaller_panel();
$h = function($s) { return appinstaller_panel::h($s); };

$server_id = isset($_REQUEST['server_id']) ? intval($_REQUEST['server_id']) : 0;
$server = $app->db->queryOneRecord('SELECT * FROM server WHERE server_id = ? AND web_server = 1', $server_id);
if(!$server) $app->error('Server not found');

$rec = $app->db->queryOneRecord('SELECT * FROM appinstaller_server WHERE server_id = ?', $server_id);
if(!$rec) {
	$app->db->query('INSERT INTO appinstaller_server (server_id, enabled, allow_programs, allow_containers, updated) VALUES (?, ?, ?, ?, 0)', $server_id, 'n', 'y', 'n');
	$rec = $app->db->queryOneRecord('SELECT * FROM appinstaller_server WHERE server_id = ?', $server_id);
}
$errors = array();
$saved = false;
$apps = appinstaller_catalog::apps();

if(isset($_POST['action']) && $_POST['action'] == 'save') {
	$app->auth->csrf_token_check();
	$enabled = !empty($_POST['enabled']) ? 'y' : 'n';
	$allow_programs = !empty($_POST['allow_programs']) ? 'y' : 'n';
	$allow_containers = !empty($_POST['allow_containers']) ? 'y' : 'n';
	$send_mail = !empty($_POST['send_mail']) ? 'y' : 'n';
	$port_from = intval($_POST['port_from']);
	$port_to = intval($_POST['port_to']);
	$max_parallel = max(1, min(8, intval($_POST['max_parallel'])));
	$mail_from = trim((string)$_POST['mail_from']);
	$disabled = array();
	foreach($apps as $k => $a) {
		if(empty($_POST['app_'.$k])) $disabled[] = $k;
	}
	if($port_from < 1024 || $port_to > 65000 || $port_to < $port_from + 10) $errors[] = $ai->t('err_port_range');
	if($mail_from !== '' && !filter_var($mail_from, FILTER_VALIDATE_EMAIL)) $errors[] = $ai->t('err_mail_from');
	if($allow_containers == 'y' && $rec['docker_ok'] != 'y') $errors[] = $ai->t('err_docker_missing');
	if(empty($errors)) {
		$app->db->query('UPDATE appinstaller_server SET enabled = ?, allow_programs = ?, allow_containers = ?, send_mail = ?, port_from = ?, port_to = ?, max_parallel = ?, mail_from = ?, disabled_apps = ? WHERE server_id = ?',
			$enabled, $allow_programs, $allow_containers, $send_mail, $port_from, $port_to, $max_parallel, $mail_from, implode(',', $disabled), $server_id);
		$saved = true;
		$rec = $app->db->queryOneRecord('SELECT * FROM appinstaller_server WHERE server_id = ?', $server_id);
	} else {
		$rec = array_merge($rec, array('enabled' => $enabled, 'allow_programs' => $allow_programs, 'allow_containers' => $allow_containers, 'send_mail' => $send_mail, 'port_from' => $port_from, 'port_to' => $port_to, 'max_parallel' => $max_parallel, 'mail_from' => $mail_from, 'disabled_apps' => implode(',', $disabled)));
	}
}

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/server_edit.htm');
$app->tpl->setVar($ai->wb);
if(!empty($errors)) $app->tpl->setVar('error', '<li>'.implode('</li><li>', array_map($h, $errors)).'</li>');
if($saved) $app->tpl->setVar('msg', $h($ai->t('msg_saved')));
$app->tpl->setVar('server_id', $server_id);
$app->tpl->setVar('server_name', $h($server['server_name']));
foreach(array('enabled', 'allow_programs', 'allow_containers', 'send_mail') as $f) $app->tpl->setVar($f.'_checked', $rec[$f] == 'y' ? 'checked' : '');
$app->tpl->setVar('port_from', intval($rec['port_from']));
$app->tpl->setVar('port_to', intval($rec['port_to']));
$app->tpl->setVar('max_parallel', intval($rec['max_parallel']));
$app->tpl->setVar('mail_from', $h($rec['mail_from']));
$app->tpl->setVar('docker_ok', $rec['docker_ok'] == 'y' ? 1 : 0);
$info = json_decode((string)$rec['server_info'], true);
if(!is_array($info)) $info = array();
$app->tpl->setVar('info_docker', $h(isset($info['docker']) ? $info['docker'] : '–'));
$app->tpl->setVar('info_compose', $h(isset($info['compose']) ? $info['compose'] : '–'));
$app->tpl->setVar('info_php', $h(isset($info['php']) ? implode(', ', (array)$info['php']) : '–'));
$app->tpl->setVar('info_seen', $rec['updated'] ? $h(date('Y-m-d H:i', intval($rec['updated']))) : '–');
$disabled = array_map('trim', explode(',', (string)$rec['disabled_apps']));
$list = array();
foreach($apps as $k => $a) {
	$list[] = array('a_key' => $h($k), 'a_name' => $h($a['name']), 'a_kind' => $h($a['kind'] == 'program' ? $ai->t('kind_program') : $ai->t('kind_container')), 'a_checked' => in_array($k, $disabled) ? '' : 'checked', 'a_beta' => $a['beta'] ? 1 : 0);
}
$app->tpl->setLoop('apps', $list);
$csrf = $app->auth->csrf_token_get('appinstaller_server');
$app->tpl->setVar('_csrf_id', $csrf['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf['csrf_key']);
$app->tpl_defaults();
$app->tpl->pparse();
