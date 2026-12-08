<?php
/**
 * localca - the CA: create, download, settings, replace (admin).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/localca_panel.inc.php';

localca_panel::require_admin();
$lc = new localca_panel();
$h = function($s) { return localca_panel::h($s); };

$errors = array();
$msg = '';
$action = ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_GET['do'])) ? (string)$_GET['do'] : '';
$ca = localca_lib::active_ca($app->db);
$s = localca_lib::settings($app->db);

if($action == 'create' || $action == 'replace') {
	$app->auth->csrf_token_check();
	$name = trim((string)$_POST['ca_name']);
	$years = intval($_POST['years']);
	$invalid = array();
	$constraints = localca_lib::parse_constraints((string)$_POST['constraints'], $invalid);
	if($name === '' || mb_strlen($name) > 64 || preg_match('/[\x00-\x1f<>]/', $name)) $errors[] = $lc->t('err_ca_name');
	if($years < 1 || $years > 30) $errors[] = $lc->t('err_years');
	if(!empty($invalid)) $errors[] = $lc->t('err_constraints', array('list' => implode(', ', $invalid)));
	if(empty($constraints) && empty($_POST['no_constraints'])) $errors[] = $lc->t('err_constraints_empty');
	if($action == 'create' && $ca) $errors[] = $lc->t('err_ca_exists');
	if($action == 'replace' && (!$ca || empty($_POST['confirm']))) $errors[] = $lc->t('err_confirm');
	if(json_decode((string)$s['ca_request'], true)) $errors[] = $lc->t('err_ca_pending');
	if(empty($errors)) {
		localca_lib::set_setting($app->db, 'ca_error', '');
		localca_lib::set_setting($app->db, 'ca_request', json_encode(array('name' => $name, 'years' => $years, 'constraints' => $constraints,
			'replace' => ($action == 'replace'), 'time' => time(), 'user' => $_SESSION['s']['user']['username'])));
		$msg = $lc->t('msg_ca_requested');
	}
}

if($action == 'settings') {
	$app->auth->csrf_token_check();
	$leaf_days = intval($_POST['leaf_days']);
	$renew_days = intval($_POST['renew_days']);
	if($leaf_days < 7 || $leaf_days > localca_lib::MAX_LEAF_DAYS) $errors[] = $lc->t('err_leaf_days', array('max' => localca_lib::MAX_LEAF_DAYS));
	if($renew_days < 1 || $renew_days >= $leaf_days) $errors[] = $lc->t('err_renew_days');
	if(empty($errors)) {
		$auto_new = !empty($_POST['auto_new']) ? 'y' : 'n';
		if($auto_new == 'y' && $s['auto_new'] != 'y') {
			// only websites created from now on; existing ones: "issue for all" on the certificates page
			$m = $app->db->queryOneRecord('SELECT MAX(domain_id) AS m FROM web_domain');
			localca_lib::set_setting($app->db, 'auto_from_id', intval($m['m']));
		}
		localca_lib::set_setting($app->db, 'auto_new', $auto_new);
		localca_lib::set_setting($app->db, 'auto_redirect', !empty($_POST['auto_redirect']) ? 'y' : 'n');
		localca_lib::set_setting($app->db, 'trust_servers', !empty($_POST['trust_servers']) ? 'y' : 'n');
		localca_lib::set_setting($app->db, 'leaf_days', $leaf_days);
		localca_lib::set_setting($app->db, 'renew_days', $renew_days);
		$msg = $lc->t('msg_saved');
	}
}

$ca = localca_lib::active_ca($app->db);
$s = localca_lib::settings($app->db);
$pending = json_decode((string)$s['ca_request'], true);

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/ca.htm');
$app->tpl->setVar($lc->wb);
if(!empty($errors)) $app->tpl->setVar('error', '<li>'.implode('</li><li>', array_map($h, $errors)).'</li>');
if($msg !== '') $app->tpl->setVar('msg', $h($msg));
if($s['ca_error'] !== '') $app->tpl->setVar('ca_error', $h($lc->t('err_ca_failed', array('msg' => $s['ca_error']))));
$app->tpl->setVar('cron_hint', $h($lc->cron_hint()));
$app->tpl->setVar('pending', is_array($pending) ? 1 : 0);
$app->tpl->setVar('has_ca', $ca ? 1 : 0);

// form defaults (also used for "replace")
$post = ($action == 'create' || $action == 'replace') && !empty($errors);
$suggest = localca_lib::suggest_constraints($app->db);
$hostname = trim((string)@file_get_contents('/etc/hostname'));
$app->tpl->setVar('f_ca_name', $h($post ? $_POST['ca_name'] : ($ca ? $ca['name'] : 'ISPConfig Local CA'.($hostname !== '' ? ' '.$hostname : ''))));
$app->tpl->setVar('f_years', $post ? intval($_POST['years']) : 10);
$app->tpl->setVar('f_constraints', $h($post ? $_POST['constraints'] : implode("\n", $ca ? localca_lib::constraints_of($ca) : $suggest)));
$app->tpl->setVar('f_no_constraints', ($post && !empty($_POST['no_constraints'])) ? 'checked' : '');
$app->tpl->setVar('suggestions', $h(implode(', ', $suggest)));

if($ca) {
	$cons = localca_lib::constraints_of($ca);
	$app->tpl->setVar('ca_name', $h($ca['name']));
	$app->tpl->setVar('ca_valid', $h($lc->date($ca['not_before']).' – '.$lc->date($ca['not_after'])));
	$app->tpl->setVar('ca_fp', $h(localca_lib::format_fp($ca['fingerprint'])));
	$app->tpl->setVar('ca_fp1', $h(localca_lib::format_fp($ca['fingerprint_sha1'])));
	$app->tpl->setVar('ca_constraints', $h(empty($cons) ? $lc->t('no_constraints') : implode(', ', $cons)));
	$app->tpl->setVar('ca_created', $h($lc->date($ca['created'], true)));
	$cnt = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM localca_cert WHERE state = 'issued' AND ca_id = ?", $ca['id']);
	$app->tpl->setVar('ca_certs', intval($cnt['n']));
	$app->tpl->setVar('ca_file', $h(preg_replace('/[^a-z0-9]+/', '-', strtolower($ca['name']))));
}
foreach(array('auto_new', 'auto_redirect', 'trust_servers') as $f) $app->tpl->setVar($f.'_checked', $s[$f] == 'y' ? 'checked' : '');
$app->tpl->setVar('leaf_days', intval($action == 'settings' && $errors ? $_POST['leaf_days'] : $s['leaf_days']));
$app->tpl->setVar('renew_days', intval($action == 'settings' && $errors ? $_POST['renew_days'] : $s['renew_days']));
$app->tpl->setVar('max_leaf_days', localca_lib::MAX_LEAF_DAYS);
$lc->csrf('localca_ca');
$app->tpl_defaults();
$app->tpl->pparse();
