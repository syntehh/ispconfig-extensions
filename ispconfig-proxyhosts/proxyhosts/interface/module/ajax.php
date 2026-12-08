<?php
/**
 * ISPConfig extension "proxyhosts" - AJAX endpoint of the panel
 *
 * GET  ?action=ids                     proxy host / website ids for the badge in the website list
 * GET  ?action=status                  monitor status of the visible proxy hosts
 * POST action=save_host   (JSON body)  create/update a proxy host
 * POST action=save_site   (JSON body)  reverse proxy locations of a normal website
 * POST action=test        (JSON body)  "Ziel testen"
 * GET  ?action=test_result&token=...   result of a test on another server
 *
 * POST requests need the header X-Proxyhosts-Token (per session token from the page).
 * Data is sent as JSON body, so nginx directives typed by the admin do not trip PHPIDS.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('sites');

require_once __DIR__.'/lib/proxyhosts_panel.inc.php';
$ph = new proxyhosts_panel();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function ph_out($data, $code = 200) {
	http_response_code($code);
	echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	exit;
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$action = isset($_GET['action']) ? (string)$_GET['action'] : '';

if($method === 'GET') {
	switch($action) {
		case 'ids':
			ph_out(array('ok' => true) + $ph->proxy_ids());
		case 'status':
			$out = array();
			foreach($ph->list_hosts() as $h) $out[$h['id']] = $h['status'];
			ph_out(array('ok' => true, 'status' => $out, 'now' => time()));
		case 'test_result':
			$r = $ph->test_result(isset($_GET['token']) ? (string)$_GET['token'] : '');
			ph_out(array('ok' => true) + $r);
		default:
			ph_out(array('ok' => false, 'errors' => array('unknown action')), 400);
	}
}

if($method !== 'POST') ph_out(array('ok' => false, 'errors' => array('method not allowed')), 405);

$token = isset($_SERVER['HTTP_X_PROXYHOSTS_TOKEN']) ? (string)$_SERVER['HTTP_X_PROXYHOSTS_TOKEN'] : '';
if(!$ph->check_token($token)) ph_out(array('ok' => false, 'errors' => array($ph->t('err_token'))), 403);

$raw = file_get_contents('php://input', false, null, 0, 1048577);
if($raw === false || strlen($raw) > 1048576) ph_out(array('ok' => false, 'errors' => array('request too large')), 413);
$in = json_decode($raw, true);
if(!is_array($in)) ph_out(array('ok' => false, 'errors' => array('invalid JSON')), 400);

// a locked client may not change anything (same rule as tform_actions::onSubmit)
if(!$ph->is_admin()) {
	$client = $app->db->queryOneRecord('SELECT c.locked FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', $ph->default_group());
	if($client && $client['locked'] === 'y' && $action !== 'test') ph_out(array('ok' => false, 'errors' => array($app->lng('client_you_are_locked'))), 403);
}

switch($action) {
	case 'save_host':
		ph_out($ph->save_host($in));
	case 'save_site':
		ph_out($ph->save_site($in));
	case 'preview':
		if(!$ph->is_admin()) ph_out(array('ok' => false, 'errors' => array($ph->t('err_no_permission'))), 403);
		ph_out($ph->preview_host($in));
	case 'save_settings':
		if(!$ph->is_admin()) ph_out(array('ok' => false, 'errors' => array($ph->t('err_no_permission'))), 403);
		ph_out($ph->save_settings($in));
	case 'test':
		$r = $ph->test_target(isset($in['server_id']) ? (int)$in['server_id'] : 0, isset($in['scheme']) ? $in['scheme'] : '', isset($in['host']) ? $in['host'] : '', isset($in['port']) ? $in['port'] : '', isset($in['host_header']) ? $in['host_header'] : '');
		ph_out(array('ok' => true) + $r);
	default:
		ph_out(array('ok' => false, 'errors' => array('unknown action')), 400);
}
