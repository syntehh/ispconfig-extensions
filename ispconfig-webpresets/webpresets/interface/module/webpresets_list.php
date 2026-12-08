<?php

/*
 * ISPConfig extension "webpresets" - System > Ready-made configurations
 *
 * Overview of the catalogue: version, state, websites using a snippet.
 * Actions (GET with single use CSRF token, like the core delete links):
 *   action=sync              apply the catalogue (new and updated snippets)
 *   action=reset&key=...     discard local changes of a snippet
 *   action=restore&key=...   recreate a snippet the admin deleted
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Allowed for administrators only.');

$app->uses('tpl,webpresets_catalog');

$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_webpresets_list.lng';
if(!is_file($lng_file)) $lng_file = 'lib/lang/en_webpresets_list.lng';
$wb = array();
include $lng_file;

$cat = new webpresets_catalog();
$messages = array();
$errors = array();

$action = isset($_GET['action']) ? $_GET['action'] : '';
if($action != '') {
	$app->auth->csrf_token_check('GET');
	$key = isset($_GET['key']) ? $_GET['key'] : '';
	if($key != '' && !preg_match('/^[a-z0-9][a-z0-9\-]{0,62}$/', $key)) $app->error('Invalid key');
	$catalog = $cat->get_catalog();
	if($key != '' && !isset($catalog[$key])) $app->error('Invalid key');

	if($action == 'sync') {
		$n = $cat->sync();
	} elseif($action == 'reset') {
		$n = $cat->sync(array($key), array());
	} elseif($action == 'restore') {
		$n = $cat->sync(array(), array($key));
	} else {
		$app->error('Unknown action');
	}
	$messages[] = sprintf($wb['sync_done_txt'], $n);
	foreach($cat->get_report() as $r) {
		$name = ($r['key'] != '' && isset($catalog[$r['key']])) ? $catalog[$r['key']]['name'].': ' : '';
		$text = isset($wb['report_'.$r['code'].'_txt']) ? vsprintf($wb['report_'.$r['code'].'_txt'], $r['params']) : $r['msg'];
		if($r['level'] == 'info') $messages[] = $name.$text;
		else $errors[] = $name.$text;
	}
}

function webpresets_h($s) {
	global $app;
	return $app->functions->htmlentities($s);
}

function webpresets_action_link($action, $key, $label, $confirm, $class) {
	global $app;
	$csrf = $app->auth->csrf_token_get('webpresets_list');
	$url = 'webpresets/webpresets_list.php?action='.$action.($key != '' ? '&key='.$key : '').'&_csrf_id='.$csrf['csrf_id'].'&_csrf_key='.$csrf['csrf_key'];
	if($confirm != '') {
		return '<a class="btn btn-default formbutton-narrow '.$class.'" href="javascript: ISPConfig.confirm_action(\''.webpresets_h($url).'\',\''.webpresets_h(addslashes($confirm)).'\');">'.webpresets_h($label).'</a>';
	}
	return '<a class="btn btn-default formbutton-narrow '.$class.'" href="#" data-load-content="'.webpresets_h($url).'">'.webpresets_h($label).'</a>';
}

$status = $cat->status();
$names = array();
foreach($status as $k => $s) $names[$k] = $s['name'];

$badge = array(
	'ok'       => 'label-success',
	'update'   => 'label-info',
	'modified' => 'label-warning',
	'deleted'  => 'label-default',
	'missing'  => 'label-default',
	'inactive' => 'label-default',
);

$rows = array();
$pending = 0;
foreach($status as $key => $s) {
	if($s['status'] == 'update' || $s['status'] == 'missing') $pending++;
	$state = '<span class="label '.$badge[$s['status']].'">'.webpresets_h($wb['status_'.$s['status'].'_txt']).'</span>';

	$name = webpresets_h($s['name']);
	if($s['id'] > 0) $name = '<a href="#" data-load-content="admin/directive_snippets_edit.php?id='.$s['id'].'">'.$name.'</a>';
	$details = array();
	if($s['description'] != '') $details[] = webpresets_h($s['description']);
	if(!empty($s['requires'])) {
		$req = array();
		foreach($s['requires'] as $r) $req[] = isset($names[$r]) ? $names[$r] : $r;
		$details[] = webpresets_h($wb['requires_txt'].': '.implode(', ', $req));
	}
	if($s['source'] != '') $details[] = webpresets_h($wb['source_txt']).': <a href="'.webpresets_h($s['source']).'" target="_blank" rel="noopener noreferrer">'.webpresets_h(parse_url($s['source'], PHP_URL_HOST)).'</a>';

	$sites = '';
	if(!empty($s['sites'])) {
		$list = array();
		foreach($s['sites'] as $site) $list[] = '<a href="#" data-load-content="sites/web_vhost_domain_edit.php?id='.intval($site['domain_id']).'">'.webpresets_h($site['domain']).'</a>';
		$sites = count($s['sites']).($s['type'] == 'php' ? ' '.webpresets_h($wb['via_nginx_txt']) : '').'<br><small>'.implode(', ', $list).'</small>';
	} else {
		$sites = webpresets_h($wb['not_used_txt']);
	}

	$version = webpresets_h($s['version']);
	if($s['installed_version'] != '' && $s['installed_version'] != $s['version']) $version = webpresets_h($s['installed_version']).' &rarr; '.$version;

	$actions = '';
	if($s['status'] == 'modified') $actions .= webpresets_action_link('reset', $key, $wb['reset_txt'], $wb['reset_confirm_txt'], 'formbutton-danger');
	if($s['status'] == 'deleted') $actions .= webpresets_action_link('restore', $key, $wb['restore_txt'], '', 'formbutton-success');

	$rows[] = array(
		'name' => $name,
		'details' => implode('<br>', $details),
		'type' => webpresets_h($s['type'] == 'php' ? 'PHP' : 'nginx'),
		'version' => $version,
		'state' => $state,
		'sites' => $sites,
		'actions' => $actions,
	);
}

$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/webpresets_list.htm');
$app->tpl->setVar($wb);
$app->tpl->setLoop('records', $rows);
$app->tpl->setVar('sync_button', webpresets_action_link('sync', '', $wb['sync_txt'], '', 'formbutton-success'));
$app->tpl->setVar('pending_txt', $pending > 0 ? sprintf($wb['pending_txt'], $pending) : '');
$msg = '';
foreach($messages as $m) $msg .= webpresets_h($m).'<br>';
$err = '';
foreach($errors as $m) $err .= webpresets_h($m).'<br>';
$app->tpl->setVar('msg', $msg);
$app->tpl->setVar('error', $err);
$app->tpl_defaults();
$app->tpl->pparse();
