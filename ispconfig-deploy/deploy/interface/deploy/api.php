<?php
/**
 * ISPConfig extension "deploy": token API for CI pipelines.
 *
 * Authorization: Bearer <token>   (one token per website)
 * Actions (?action=...):
 *   info                                   website and upload parameters
 *   upload_start   filename, size[, sha256] upload_id, chunk_size, chunks, received
 *   upload_chunk   upload_id, index        body = raw chunk (header X-Chunk-SHA256 optional)
 *   upload_finish  upload_id[, sha256]
 *   deploy         upload_id | source=git, label, mode, subdir, hooks, strip,
 *                  db_action, db_file, database_id, db_name, db_user, write_config
 *   job            job_id[, offset][, wait=1]   status and log (long poll up to 50 s)
 *   releases
 *   rollback       release_id
 * Parameters as query string, form fields or JSON body.
 */
define('REMOTE_API_CALL', true);
require_once '../../lib/config.inc.php';
$conf['start_session'] = false;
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

$action = isset($_GET['action']) ? (string)$_GET['action'] : '';

// token
$auth = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : '');
$token = '';
if(preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) $token = $m[1];
elseif(!empty($_SERVER['HTTP_X_DEPLOY_TOKEN'])) $token = (string)$_SERVER['HTTP_X_DEPLOY_TOKEN'];
$site = $token !== '' ? deploy_panel::site_by_token($token) : null;
if(!$site) {
	usleep(500000);
	fail('Ungültiges oder fehlendes Token.', 401);
}

// network
$settings = deploy_panel::settings($site['server_id']);
$ip = deploy_common::client_ip($settings['trusted_proxies']);
if(!deploy_common::ip_in_list($ip, $settings['api_nets'])) {
	$app->log('deploy api: request from '.$ip.' for '.$site['domain'].' refused (not in the allowed networks)', LOGLEVEL_WARN);
	fail('Zugriff von '.$ip.' ist nicht erlaubt (System → Deployment-Einstellungen → Erlaubte Netze).', 403);
}

// parameters
$in = $_GET;
if($action !== 'upload_chunk' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$ct = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
	if(stripos($ct, 'application/json') !== false) {
		$j = json_decode(file_get_contents('php://input'), true);
		if(is_array($j)) $in = array_merge($in, $j);
	} else {
		$in = array_merge($in, $_POST);
	}
}
$p = function($k, $d = '') use ($in) { return isset($in[$k]) ? $in[$k] : $d; };
$who = 'api@'.$ip;
$write = array('upload_start', 'upload_chunk', 'upload_finish', 'deploy', 'rollback');
if(in_array($action, $write, true) && $_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') fail('POST erwartet.', 405);

try {
	switch($action) {
		case 'info':
			out(array('ok' => true, 'domain' => $site['domain'], 'domain_id' => (int)$site['domain_id'], 'chunk_size' => deploy_panel::chunk_size($settings), 'max_upload_mb' => $settings['max_upload_mb'], 'git' => $site['cfg']['git_url'] !== ''));

		case 'upload_start':
			out(array('ok' => true) + deploy_panel::upload_start($site, $p('filename'), (int)$p('size'), 'api', $who, (string)$p('resume_id'), strtolower((string)$p('sha256'))));

		case 'upload_chunk':
			$sha = isset($_SERVER['HTTP_X_CHUNK_SHA256']) ? (string)$_SERVER['HTTP_X_CHUNK_SHA256'] : '';
			out(array('ok' => true) + deploy_panel::upload_chunk($site, (string)$p('upload_id'), (int)$p('index', -1), $sha));

		case 'upload_finish':
			out(array('ok' => true) + deploy_panel::upload_finish($site, (string)$p('upload_id'), strtolower((string)$p('sha256'))));

		case 'deploy':
			$req = array(
				'source' => $p('source') === 'git' ? 'git' : 'api',
				'upload_id' => (string)$p('upload_id'),
				'strip' => (string)$p('strip', 'auto'),
				'label' => (string)$p('label'),
				'hooks' => !in_array((string)$p('hooks', '1'), array('0', 'false', 'no'), true),
				'db_action' => (string)$p('db_action', 'none'),
				'db_file' => (string)$p('db_file'), 'database_id' => (int)$p('database_id'),
				'db_name' => (string)$p('db_name'), 'db_user' => (string)$p('db_user'),
				'write_config' => in_array((string)$p('write_config', '0'), array('1', 'true', 'yes'), true),
			);
			if($p('mode') !== '') $req['mode'] = (string)$p('mode');
			if(isset($in['subdir'])) $req['subdir'] = (string)$in['subdir'];
			out(array('ok' => true) + deploy_panel::request_deploy($site, $req, $who, 'api'));

		case 'job':
			$job_id = (int)$p('job_id');
			$offset = (int)$p('offset', 0);
			$job = deploy_panel::job($job_id, $site['domain_id'], $offset);
			if($p('wait') && in_array($job['status'], array('queued', 'running'), true) && $job['log'] === '') {
				// long poll: wait up to 50 s for log lines or a status change
				$t0 = time();
				while(time() - $t0 < 50) {
					usleep(1000000);
					$job = deploy_panel::job($job_id, $site['domain_id'], $offset);
					if($job['log'] !== '' || !in_array($job['status'], array('queued', 'running'), true)) break;
				}
			}
			out(array('ok' => true, 'job' => $job));

		case 'releases':
			out(array('ok' => true, 'releases' => deploy_panel::releases($site['domain_id'])));

		case 'rollback':
			$r = $app->db->queryOneRecord("SELECT release_id, name, mode FROM deploy_release WHERE release_id = ? AND domain_id = ? AND deleted = 0", (int)$p('release_id'), $site['domain_id']);
			if(!$r || $r['mode'] === 'merge') fail('Release nicht gefunden oder nicht rückspielbar.');
			out(array('ok' => true, 'job_id' => deploy_panel::create_job($site, 'rollback', 'rollback', array('release_id' => (int)$r['release_id'], 'after_hooks' => $site['cfg']['rollback_after_hooks'] === 'y'), $who, 'api', 'Rollback auf '.$r['name'])));

		default:
			fail('Unbekannte Aktion. Erlaubt: info, upload_start, upload_chunk, upload_finish, deploy, job, releases, rollback');
	}
} catch(deploy_panel_error $e) {
	fail($e->getMessage());
} catch(Throwable $e) {
	$app->log('deploy api: '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine(), LOGLEVEL_WARN);
	fail('Interner Fehler: '.$e->getMessage(), 500);
}
