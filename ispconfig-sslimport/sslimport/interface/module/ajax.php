<?php

/**
 * ISPConfig extension "sslimport": AJAX endpoint of the import field and the certificate store.
 * POST, header X-SSLImport-Token. Returns JSON.
 *
 * action=analyze (default)  files[], password, existing_key, existing_csr, web_id (0 = store page)
 * action=sources            web_id                 -> certificates the user can pick for the website
 * action=source             web_id, source         -> analysis of a picked certificate (fills the form)
 * action=store_save         key, cert, bundle, name, owner          -> new store entry
 * action=store_replace      id, key, cert, bundle                   -> renewal, updates assigned websites
 * action=store_rename       id, name
 * action=store_delete       id
 * action=store_assign       id, web_id, enable_ssl, disable_le
 * action=store_unassign     web_id
 * action=store_targets      id                     -> websites the entry can be assigned to
 *
 * analyze/sources/source change nothing; saving into a website goes through the core form.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/sslimport_panel.inc.php';
require_once __DIR__.'/lib/sslimport_store.inc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function sslimport_out($code, $data) {
	http_response_code($code);
	echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
	exit;
}
function sslimport_deny() {
	sslimport_out(403, array('status' => 'error', 'errors' => array(sslimport_t('err_no_permission'))));
}
function sslimport_post($k, $max = 65536) {
	return isset($_POST[$k]) ? substr((string)$_POST[$k], 0, $max) : '';
}

if(!isset($_SESSION['s']['user']) || !$app->auth->verify_module_permissions('sites')) sslimport_deny();
if($_SERVER['REQUEST_METHOD'] !== 'POST') {
	sslimport_out(405, array('status' => 'error', 'errors' => array('POST only')));
}
$token = isset($_SERVER['HTTP_X_SSLIMPORT_TOKEN']) ? $_SERVER['HTTP_X_SSLIMPORT_TOKEN'] : (isset($_POST['token']) ? $_POST['token'] : '');
if(!sslimport_check_token($token)) {
	sslimport_out(403, array('status' => 'error', 'errors' => array(sslimport_t('err_token'))));
}
// post_max_size exceeded: PHP drops the whole body
if(empty($_POST) && empty($_FILES) && isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 0) {
	sslimport_out(413, array('status' => 'error', 'errors' => array(sslimport_t('err_upload_limit'))));
}
if(!sslimport_user_may_ssl()) sslimport_deny();

$action = isset($_POST['action']) ? (string)$_POST['action'] : 'analyze';
$web_id = isset($_POST['web_id']) ? $app->functions->intval($_POST['web_id']) : 0;
sslimport_lang(); // load texts while the session (language) is available

/* ---------------------------------------------------------------- store actions */
if(strpos($action, 'store_') === 0) {
	$id = isset($_POST['id']) ? $app->functions->intval($_POST['id']) : 0;
	switch($action) {
		case 'store_save':
			$r = sslimport_store_create(sslimport_post('key'), sslimport_post('cert', 262144), sslimport_post('bundle', 262144), sslimport_post('name', 255), (int)sslimport_post('owner'));
			if(is_array($r)) sslimport_out(200, array('status' => 'error', 'errors' => $r['errors']));
			// directly assign to a website (from the SSL tab is done by the plugin; here: store page)
			sslimport_out(200, array('status' => 'ok', 'id' => $r));
		case 'store_replace':
			$r = sslimport_store_replace($id, sslimport_post('key'), sslimport_post('cert', 262144), sslimport_post('bundle', 262144));
			if(isset($r['errors'])) sslimport_out(200, array('status' => 'error', 'errors' => $r['errors']));
			sslimport_out(200, array('status' => 'ok', 'updated' => $r['updated'], 'names_lost' => $r['names_lost']));
		case 'store_rename':
			$r = sslimport_store_rename($id, sslimport_post('name', 255));
			if(is_array($r)) sslimport_out(200, array('status' => 'error', 'errors' => $r['errors']));
			sslimport_out(200, array('status' => 'ok'));
		case 'store_delete':
			$r = sslimport_store_delete($id);
			if(is_array($r)) sslimport_out(200, array('status' => 'error', 'errors' => $r['errors']));
			sslimport_out(200, array('status' => 'ok'));
		case 'store_assign':
			$r = sslimport_store_assign($id, $web_id, sslimport_post('enable_ssl') === 'y', sslimport_post('disable_le') === 'y');
			if(isset($r['errors'])) sslimport_out(200, array('status' => 'error', 'errors' => $r['errors']));
			sslimport_out(200, array('status' => 'ok', 'warnings' => $r['warnings'], 'domain' => $r['domain']));
		case 'store_unassign':
			if(!sslimport_get_web($web_id)) sslimport_deny();
			sslimport_unlink($web_id);
			sslimport_out(200, array('status' => 'ok'));
		case 'store_targets':
			$rec = sslimport_store_get($id, 'r');
			if(!$rec) sslimport_deny();
			$app->uses('tform');
			$webs = $app->db->queryAllRecords("SELECT domain_id, domain, `ssl`, ssl_letsencrypt FROM web_domain WHERE type IN ('vhost','vhostsubdomain','vhostalias') AND ".$app->tform->getAuthSQL('u')." ORDER BY domain");
			$a = new sslimport_cert();
			$names = array_filter(explode(',', (string)$rec['sans']));
			$assigned = array();
			foreach(sslimport_store_assigned($rec['sslimport_cert_id']) as $w) $assigned[$w['domain_id']] = true;
			$out = array();
			if(is_array($webs)) foreach($webs as $w) {
				if(isset($assigned[$w['domain_id']])) continue;
				$out[] = array('id' => (int)$w['domain_id'], 'domain' => $w['domain'], 'covers' => $a->name_covered($w['domain'], $names),
					'ssl' => $w['ssl'], 'le' => $w['ssl_letsencrypt'], 'can_toggle' => sslimport_may_toggle($w['domain_id']));
			}
			usort($out, function($x, $y) { return $x['covers'] != $y['covers'] ? ($x['covers'] ? -1 : 1) : strcasecmp($x['domain'], $y['domain']); });
			sslimport_out(200, array('status' => 'ok', 'websites' => $out));
	}
	sslimport_out(400, array('status' => 'error', 'errors' => array('unknown action')));
}

/* ---------------------------------------------------------------- import field */
$web = null;
if($web_id > 0 || $action != 'analyze') {
	$web = sslimport_get_web($web_id);
	if(!$web) sslimport_deny();
}

if($action == 'sources') {
	sslimport_out(200, array('status' => 'ok', 'sources' => sslimport_sources_for_web($web)));
}

if($action == 'source') {
	$src = sslimport_source_pems(sslimport_post('source', 32), $web);
	if(!$src) sslimport_deny();
	session_write_close();
	$files = array(
		array('name' => $src['label'].'.crt', 'data' => $src['cert']."\n".$src['bundle']),
		array('name' => $src['label'].'.key', 'data' => $src['key']),
	);
	$res = sslimport_translate(sslimport_analyzer()->analyze($files, '', sslimport_domains($web), array('csr' => sslimport_post('existing_csr'))));
	$res['domain'] = $web['domain'];
	$res['source'] = array('id' => sslimport_post('source', 32), 'store_id' => $src['store_id'], 'label' => $src['label']);
	sslimport_out(200, $res);
}

if($action != 'analyze') sslimport_out(400, array('status' => 'error', 'errors' => array('unknown action')));

$lock_name = 'sslimport-'.hash('sha256', session_id()).'.lock';
session_write_close();

// one analysis per session at a time (PFX decryption and AIA downloads cost time)
$lock_dir = (!empty($conf['temppath']) && is_dir($conf['temppath'])) ? $conf['temppath'] : sys_get_temp_dir();
$lock = @fopen($lock_dir.'/'.$lock_name, 'c');
if($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
	sslimport_out(429, array('status' => 'error', 'errors' => array(sslimport_t('err_busy'))));
}
register_shutdown_function(function() use ($lock, $lock_dir, $lock_name) {
	if($lock) { flock($lock, LOCK_UN); fclose($lock); @unlink($lock_dir.'/'.$lock_name); }
});

$cfg = sslimport_config();
$files = array();
if(isset($_FILES['files']) && is_array($_FILES['files']['name'])) {
	$n = count($_FILES['files']['name']);
	for($i = 0; $i < $n; $i++) {
		$err = $_FILES['files']['error'][$i];
		$name = (string)$_FILES['files']['name'][$i];
		if($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
			sslimport_out(413, array('status' => 'error', 'errors' => array(sslimport_t('err_upload_limit'))));
		}
		if($err !== UPLOAD_ERR_OK) continue;
		$tmp = $_FILES['files']['tmp_name'][$i];
		if(!is_uploaded_file($tmp)) continue;
		// read at most one byte more than allowed, the analyzer reports oversized files
		$files[] = array('name' => $name, 'data' => (string)file_get_contents($tmp, false, null, 0, (int)$cfg['max_file_bytes'] + 1));
	}
}

$password = sslimport_post('password', 1025);
if(strlen($password) > 1024) $password = '';
$existing = array('key' => sslimport_post('existing_key'), 'csr' => sslimport_post('existing_csr'));

$res = sslimport_analyzer()->analyze($files, $password, $web ? sslimport_domains($web) : array(), $existing);
$res = sslimport_translate($res);
$res['domain'] = $web ? $web['domain'] : '';
if(!$web && $res['info']) {
	// store page: is this certificate already stored?
	$fp = strtolower(str_replace(':', '', $res['info']['fingerprint']));
	$dup = $app->db->queryOneRecord("SELECT name FROM sslimport_cert WHERE fingerprint = ? AND ".sslimport_auth('r'), $fp);
	if($dup) $res['warnings'][] = sslimport_t('warn_store_exists', array($dup['name']));
}

sslimport_out(200, $res);
