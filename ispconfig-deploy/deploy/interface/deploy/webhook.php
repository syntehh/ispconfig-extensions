<?php
/**
 * ISPConfig extension "deploy": push webhook (GitHub, GitLab, Gitea/Forgejo).
 * webhook.php?site=<domain_id>; the secret of the website is checked:
 *   GitHub, Gitea, Forgejo: HMAC-SHA256 of the body (X-Hub-Signature-256 / X-Gitea-Signature)
 *   GitLab: X-Gitlab-Token
 *   other: header X-Deploy-Secret
 * A valid push on the configured branch queues a Git deployment.
 */
define('REMOTE_API_CALL', true);
require_once '../../lib/config.inc.php';
$conf['start_session'] = false;
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/deploy_panel.inc.php';

header('Content-Type: application/json; charset=utf-8');
function out($data, $code = 200) {
	http_response_code($code);
	echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	exit;
}

if($_SERVER['REQUEST_METHOD'] !== 'POST') out(array('ok' => false, 'error' => 'POST erwartet'), 405);
$len = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
if($len > 5242880) out(array('ok' => false, 'error' => 'zu groß'), 413);
$body = file_get_contents('php://input', false, null, 0, 5242880);
$id = isset($_GET['site']) ? (int)$_GET['site'] : 0;

$cfg = $id ? $app->db->queryOneRecord("SELECT * FROM deploy_site WHERE domain_id = ?", $id) : null;
$secret = $cfg ? (string)$cfg['webhook_secret'] : '';
$valid = false;
if($secret !== '') {
	$h = function($n) { $k = 'HTTP_'.strtoupper(str_replace('-', '_', $n)); return isset($_SERVER[$k]) ? trim((string)$_SERVER[$k]) : ''; };
	$mac = hash_hmac('sha256', $body, $secret);
	if(($s = $h('X-Hub-Signature-256')) !== '') $valid = hash_equals('sha256='.$mac, $s);
	elseif(($s = $h('X-Gitea-Signature')) !== '') $valid = hash_equals($mac, $s);
	elseif(($s = $h('X-Forgejo-Signature')) !== '') $valid = hash_equals($mac, $s);
	elseif(($s = $h('X-Gitlab-Token')) !== '') $valid = hash_equals($secret, $s);
	elseif(($s = $h('X-Deploy-Secret')) !== '') $valid = hash_equals($secret, $s);
}
if(!$valid) {
	usleep(500000);
	$app->log('deploy webhook: invalid signature for site '.$id.' from '.(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '?'), LOGLEVEL_WARN);
	out(array('ok' => false, 'error' => 'Signatur ungültig'), 403);
}

$event = '';
foreach(array('HTTP_X_GITHUB_EVENT', 'HTTP_X_GITEA_EVENT', 'HTTP_X_FORGEJO_EVENT', 'HTTP_X_GITLAB_EVENT') as $k) if(!empty($_SERVER[$k])) { $event = strtolower($_SERVER[$k]); break; }
if($event === 'ping') out(array('ok' => true, 'pong' => true));
if($event !== '' && strpos($event, 'push') === false) out(array('ok' => true, 'ignored' => 'Ereignis '.$event));

try {
	$site = deploy_panel::site($id);
	if($site['cfg']['git_url'] === '') out(array('ok' => false, 'error' => 'Kein Git-Repository eingetragen'), 409);
	$payload = json_decode($body, true);
	if(!is_array($payload) && isset($_POST['payload'])) $payload = json_decode((string)$_POST['payload'], true); // form encoded GitHub hooks
	$ref = is_array($payload) && isset($payload['ref']) ? (string)$payload['ref'] : '';
	$branch = $site['cfg']['git_branch'] !== '' ? $site['cfg']['git_branch'] : 'main';
	if($ref !== '' && $ref !== 'refs/heads/'.$branch) out(array('ok' => true, 'ignored' => 'Push auf '.$ref.', eingestellt ist '.$branch));
	if(is_array($payload) && !empty($payload['deleted'])) out(array('ok' => true, 'ignored' => 'Branch gelöscht'));
	$queued = $app->db->queryOneRecord("SELECT job_id FROM deploy_job WHERE domain_id = ? AND type = 'deploy' AND source = 'git' AND status = 'queued' LIMIT 1", $site['domain_id']);
	if($queued) out(array('ok' => true, 'job_id' => (int)$queued['job_id'], 'note' => 'bereits in der Warteschlange'), 202);
	$after = is_array($payload) && isset($payload['after']) && preg_match('/^[0-9a-f]{40,64}$/', $payload['after']) ? $payload['after'] : '';
	$job_id = deploy_panel::create_job($site, 'deploy', 'git', array('mode' => $site['cfg']['default_mode'], 'subdir' => $site['cfg']['subdir'], 'hooks' => true, 'remote_sha' => $after), 'webhook', 'webhook', '');
	out(array('ok' => true, 'job_id' => $job_id), 202);
} catch(deploy_panel_error $e) {
	out(array('ok' => false, 'error' => $e->getMessage()), 400);
}
