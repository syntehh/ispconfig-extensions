<?php
/**
 * ISPConfig extension "deploy": JSON endpoint of the website page (admin only).
 * Requests carry the page token in the header X-Deploy-Token (session bound,
 * protects against CSRF; the one-time CSRF tokens of the core do not work for
 * a series of chunk uploads).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/deploy_panel.inc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($data, $code = 200) {
	http_response_code($code);
	echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
}
function fail($msg, $code = 400) { out(array('ok' => false, 'error' => $msg), $code); }

if(!isset($_SESSION['s']['user']) || !$app->auth->is_admin()) fail('Nur für Administratoren.', 403);
if(!$app->auth->verify_module_permissions('sites')) fail('Keine Berechtigung für das Modul Sites.', 403);
$token = isset($_SERVER['HTTP_X_DEPLOY_TOKEN']) ? (string)$_SERVER['HTTP_X_DEPLOY_TOKEN'] : '';
if(empty($_SESSION['deploy_token']) || !hash_equals($_SESSION['deploy_token'], $token)) fail(deploy_panel::t('Sitzung abgelaufen, bitte die Seite neu laden.'), 403);
if($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST erwartet.', 405);
session_write_close(); // long requests (uploads, previews) must not block the panel

$action = isset($_GET['action']) ? (string)$_GET['action'] : '';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$user = $_SESSION['s']['user']['username'];
$in = array();
if($action !== 'upload_chunk') {
	$raw = file_get_contents('php://input');
	$in = $raw !== '' ? json_decode($raw, true) : array();
	if(!is_array($in)) fail('Ungültige Anfrage.');
}

try {
	$site = deploy_panel::site($id);
	switch($action) {
		case 'state':
			$cfg = $site['cfg'];
			$settings = deploy_panel::settings($site['server_id']);
			$running = $app->db->queryOneRecord("SELECT job_id FROM deploy_job WHERE domain_id = ? AND status IN ('queued','running') ORDER BY job_id DESC LIMIT 1", $site['domain_id']);
			unset($cfg['api_token_hash']);
			out(array('ok' => true,
				'site' => array('domain_id' => (int)$site['domain_id'], 'domain' => $site['domain'], 'active' => $site['active'], 'php_version' => $site['php_version'], 'system_user' => $site['system_user'], 'document_root' => $site['document_root'], 'hd_quota' => (int)$site['hd_quota']),
				'cfg' => $cfg,
				'settings' => array('chunk_size' => deploy_panel::chunk_size($settings), 'max_upload_mb' => $settings['max_upload_mb'], 'keep_releases' => $settings['keep_releases'], 'git_poll_minutes' => $settings['git_poll_minutes'], 'enabled' => $settings['enabled'], 'runner_seen' => $settings['runner_seen'], 'now' => time()),
				'releases' => deploy_panel::releases($site['domain_id']),
				'jobs' => deploy_panel::jobs($site['domain_id']),
				'running' => $running ? (int)$running['job_id'] : 0,
				'inbox' => deploy_panel::inbox_files(),
				'databases' => deploy_panel::databases($site['domain_id']),
			));

		case 'upload_start':
			out(array('ok' => true) + deploy_panel::upload_start($site, isset($in['filename']) ? $in['filename'] : '', isset($in['size']) ? $in['size'] : 0, 'panel', $user, isset($in['resume_id']) ? (string)$in['resume_id'] : ''));

		case 'upload_chunk':
			$sha = isset($_SERVER['HTTP_X_CHUNK_SHA256']) ? (string)$_SERVER['HTTP_X_CHUNK_SHA256'] : '';
			out(array('ok' => true) + deploy_panel::upload_chunk($site, isset($_GET['upload_id']) ? (string)$_GET['upload_id'] : '', isset($_GET['index']) ? $_GET['index'] : -1, $sha));

		case 'upload_finish':
			out(array('ok' => true) + deploy_panel::upload_finish($site, isset($in['upload_id']) ? (string)$in['upload_id'] : ''));

		case 'preview':
			if(!empty($in['upload_id'])) list($path, $name) = deploy_panel::upload_path($site, (string)$in['upload_id']);
			elseif(!empty($in['inbox_file'])) { $path = deploy_panel::inbox_path($in['inbox_file']); $name = basename($in['inbox_file']); }
			else fail('Keine Datei angegeben.');
			out(array('ok' => true, 'preview' => deploy_panel::preview($site, $path, $name)));

		case 'fetch':
			$url = trim((string)(isset($in['url']) ? $in['url'] : ''));
			if(!preg_match('#^https://\S+$#i', $url) || strlen($url) > 2000) fail(deploy_panel::t('Bitte eine https-URL angeben.'));
			out(array('ok' => true, 'job_id' => deploy_panel::create_job($site, 'fetch', 'url', array('url' => $url), $user, 'panel', parse_url($url, PHP_URL_HOST))));

		case 'deploy':
			out(array('ok' => true) + deploy_panel::request_deploy($site, $in, $user, 'panel'));

		case 'job':
			out(array('ok' => true, 'job' => deploy_panel::job(isset($in['job_id']) ? $in['job_id'] : 0, $site['domain_id'], isset($in['offset']) ? $in['offset'] : 0)));

		case 'cancel':
			$app->db->query("UPDATE deploy_job SET status = 'cancelled', finished = ?, phase = 'abgebrochen' WHERE job_id = ? AND domain_id = ? AND status = 'queued'", time(), (int)$in['job_id'], $site['domain_id']);
			out(array('ok' => true));

		case 'rollback':
			$r = $app->db->queryOneRecord("SELECT release_id, name, mode FROM deploy_release WHERE release_id = ? AND domain_id = ? AND deleted = 0", (int)$in['release_id'], $site['domain_id']);
			if(!$r) fail(deploy_panel::t('Release nicht gefunden.'));
			if($r['mode'] === 'merge') fail(deploy_panel::t('Releases im Modus "Zusammenführen" können nicht zurückgespielt werden.'));
			out(array('ok' => true, 'job_id' => deploy_panel::create_job($site, 'rollback', 'rollback', array('release_id' => (int)$r['release_id'], 'after_hooks' => !empty($in['after_hooks'])), $user, 'panel', 'Rollback auf '.$r['name'])));

		case 'export':
			$r = $app->db->queryOneRecord("SELECT release_id, name FROM deploy_release WHERE release_id = ? AND domain_id = ? AND deleted = 0", (int)$in['release_id'], $site['domain_id']);
			if(!$r) fail(deploy_panel::t('Release nicht gefunden.'));
			out(array('ok' => true, 'job_id' => deploy_panel::create_job($site, 'export', '', array('release_id' => (int)$r['release_id']), $user, 'panel', 'ZIP '.$r['name'])));

		case 'save_settings':
			deploy_panel::save_settings($site, $in);
			out(array('ok' => true));

		case 'profile_defaults':
			$d = deploy_panel::profile_defaults(isset($in['profile']) ? (string)$in['profile'] : '');
			$snip = deploy_panel::preset_snippet($d['preset']);
			$d['snippet'] = $snip;
			out(array('ok' => true, 'defaults' => $d));

		case 'save_git':
			deploy_panel::save_git($site, $in);
			out(array('ok' => true));

		case 'keygen':
			out(array('ok' => true, 'job_id' => deploy_panel::create_job($site, 'keygen', '', array(), $user, 'panel', 'Deploy-Key')));

		case 'webhook_regen':
			$app->db->query("UPDATE deploy_site SET webhook_secret = ? WHERE domain_id = ?", bin2hex(random_bytes(24)), $site['domain_id']);
			out(array('ok' => true));

		case 'token_create':
			out(array('ok' => true, 'token' => deploy_panel::token_create($site)));

		case 'token_revoke':
			deploy_panel::token_revoke($site);
			out(array('ok' => true));

		case 'inbox':
			out(array('ok' => true, 'inbox' => deploy_panel::inbox_files()));

		default:
			fail('Unbekannte Aktion.');
	}
} catch(deploy_panel_error $e) {
	fail($e->getMessage(), 200); // validation errors: HTTP 200 with ok=false (no console noise)
} catch(Throwable $e) {
	$app->log('deploy ajax: '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine(), LOGLEVEL_WARN);
	fail(deploy_panel::t('Interner Fehler: ').$e->getMessage(), 500);
}
