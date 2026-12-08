<?php
/**
 * localca - certificates of the websites (admin).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/localca_panel.inc.php';

localca_panel::require_admin();
$lc = new localca_panel();
$h = function($s) { return localca_panel::h($s); };

$ca = localca_lib::active_ca($app->db);
$constraints = localca_lib::constraints_of($ca);
$s = localca_lib::settings($app->db);
$errors = array();
$msg = '';
$do = ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_GET['do'])) ? (string)$_GET['do'] : '';
$redirect_new = ($do !== '') ? !empty($_POST['redirect_new']) : ($s['auto_redirect'] == 'y');

if($do !== '') {
	$app->auth->csrf_token_check();
	$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
	$web = null;
	$row = null;
	if($id > 0) {
		$web = $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ? AND type IN ('vhost','vhostsubdomain','vhostalias')", $id);
		if(!$web) $errors[] = $lc->t('err_no_website');
		else $row = $lc->cert_row($id);
	}
	if(!$ca && in_array($do, array('issue', 'renew', 'issue_all'))) $errors[] = $lc->t('err_no_ca');
	if(empty($errors)) {
		switch($do) {
			case 'issue':
			case 'renew':
				$n = localca_lib::website_names($app->db, $web, $constraints);
				if(!in_array(localca_lib::ascii($web['domain']), $n['names'])) {
					$errors[] = $lc->t('err_domain_not_allowed_site', array('domain' => $web['domain']));
					break;
				}
				$redirect = ($do == 'renew' && $row) ? ($row['redirect'] == 'y') : $redirect_new;
				$lc->request($web, $redirect, $do == 'renew' ? 'manual_renew' : 'manual');
				$msg = $lc->t('msg_requested', array('domain' => $web['domain']));
				break;
			case 'remove':
				$lc->remove($web, $row);
				$msg = $lc->t('msg_removed', array('domain' => $web['domain']));
				break;
			case 'redirect_on':
			case 'redirect_off':
				if($web['ssl'] != 'y') { $errors[] = $lc->t('err_no_ssl'); break; }
				$lc->set_redirect($web, $row, $do == 'redirect_on');
				$msg = $lc->t('msg_saved');
				break;
			case 'issue_all':
				$cnt = 0;
				foreach($lc->websites() as $w) {
					if($w['ssl'] == 'y') continue;
					$r = $lc->cert_row($w['domain_id']);
					if($r && in_array($r['state'], array('requested', 'issued'))) continue;
					$full = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $w['domain_id']);
					$n = localca_lib::website_names($app->db, $full, $constraints);
					if(!in_array(localca_lib::ascii($w['domain']), $n['names'])) continue;
					$lc->request($full, $redirect_new, 'manual');
					$cnt++;
				}
				$msg = $lc->t('msg_requested_all', array('n' => $cnt));
				break;
			default:
				$errors[] = 'Unknown action';
		}
	}
}

$rows = array();
$pending = false;
$open = 0;
foreach($lc->websites() as $w) {
	$row = $lc->cert_row($w['domain_id']);
	$state = $lc->ssl_state($w, $row);
	if($state == 'requested') $pending = true;
	$full = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $w['domain_id']);
	$n = localca_lib::website_names($app->db, $full, $constraints);
	$allowed = in_array(localca_lib::ascii($w['domain']), $n['names']);
	if($state == 'localca' && $row) {
		$names = json_decode((string)$row['names'], true);
		$skipped = json_decode((string)$row['skipped'], true);
	} else {
		$names = $n['names'];
		$skipped = $n['skipped'];
	}
	if($state == 'none' && $allowed) $open++;
	$status = $lc->t('state_'.$state);
	$detail = '';
	if($state == 'localca') {
		$detail = $lc->t('valid_until', array('date' => $lc->date($row['not_after'])));
		if($row['reason'] == 'new_ca' || $row['reason'] == 'names' || $row['reason'] == 'renew') $detail .= ' · '.$lc->t('reason_'.$row['reason']);
	} elseif($state == 'failed') {
		$detail = $lc->error_text((string)$row['message']);
	} elseif($state == 'requested') {
		$detail = $lc->t('requested_at', array('date' => $lc->date($row['requested'], true)));
	} elseif(!$allowed && $ca) {
		$detail = $lc->t('not_allowed');
	}
	$rows[] = array(
		'domain_id' => intval($w['domain_id']),
		'domain' => $h($w['domain']),
		'server' => $h($w['server_name']),
		'inactive' => $w['active'] == 'y' ? 0 : 1,
		'state' => $h($state),
		'status' => $h($status),
		'detail' => $h($detail),
		'names' => $h(implode(', ', (array)$names)),
		'skipped' => $h(implode(', ', (array)$skipped)),
		'redirect' => $w['rewrite_to_https'] == 'y' ? 1 : 0,
		'ssl_on' => $w['ssl'] == 'y' ? 1 : 0,
		'can_issue' => ($ca && $allowed && in_array($state, array('none', 'failed', 'other', 'letsencrypt'))) ? 1 : 0,
		'confirm_issue' => in_array($state, array('other', 'letsencrypt')) ? $h($lc->t('confirm_replace_cert', array('domain' => $w['domain']))) : '',
		'can_renew' => ($ca && $state == 'localca') ? 1 : 0,
		'can_remove' => in_array($state, array('localca', 'requested', 'failed')) ? 1 : 0,
		'confirm_remove' => $h($lc->t($state == 'localca' ? 'confirm_remove' : 'confirm_cancel', array('domain' => $w['domain']))),
		'btn_remove_txt' => $h($lc->t($state == 'localca' ? 'btn_remove' : 'btn_cancel')),
	);
}

$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/certs.htm');
$app->tpl->setVar($lc->wb);
if(!empty($errors)) $app->tpl->setVar('error', '<li>'.implode('</li><li>', array_map($h, $errors)).'</li>');
if($msg !== '') $app->tpl->setVar('msg', $h($msg));
$app->tpl->setVar('cron_hint', $h($lc->cron_hint()));
$app->tpl->setVar('has_ca', $ca ? 1 : 0);
$app->tpl->setVar('ca_name', $ca ? $h($ca['name']) : '');
$app->tpl->setVar('pending', $pending ? 1 : 0);
$app->tpl->setVar('open', $open);
$app->tpl->setVar('btn_issue_all_txt', $h($lc->t('btn_issue_all', array('n' => $open))));
$app->tpl->setVar('confirm_issue_all', $h($lc->t('confirm_issue_all', array('n' => $open))));
$app->tpl->setVar('redirect_new_checked', $redirect_new ? 'checked' : '');
$app->tpl->setLoop('records', $rows);
$lc->csrf('localca_certs');
$app->tpl_defaults();
$app->tpl->pparse();
