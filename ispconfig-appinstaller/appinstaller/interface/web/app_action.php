<?php
/**
 * App installer - actions (JSON) and removal (form post, redirects to the list).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/appinstaller_panel.inc.php';

$app->auth->check_module_permissions('sites');

$ai = new appinstaller_panel();
$action = isset($_POST['action']) ? (string)$_POST['action'] : '';

function ai_json($ok, $message) {
	global $app;
	$csrf = $app->auth->csrf_token_get('appinstaller_action');
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode(array('ok' => $ok, 'message' => $message, 'csrf_id' => $csrf['csrf_id'], 'csrf_key' => $csrf['csrf_key']));
	exit;
}

if($_SERVER['REQUEST_METHOD'] != 'POST') ai_json(false, 'POST required');
$app->auth->csrf_token_check();

$inst = $ai->get_instance(isset($_POST['id']) ? $_POST['id'] : 0);
if(!$inst) ai_json(false, $ai->t('err_not_found'));
$status = $ai->status($inst['id']);
$busy = in_array($status['state'], array('installing', 'removing', 'updating'));

switch($action) {
	case 'retry':
		if($status['state'] != 'failed') ai_json(false, $ai->t('err_not_failed'));
		$app->db->query("UPDATE appinstaller_status SET state = 'queued', progress = 0, step = ?, message = '', updated = ? WHERE instance_id = ?", $ai->t('step_queued'), time(), $inst['id']);
		$ai->remote_action($inst['server_id'], $inst['id'], 'retry');
		ai_json(true, $ai->t('msg_action_queued'));
		break;

	case 'start': case 'stop': case 'restart': case 'update':
		if($inst['kind'] == 'program') ai_json(false, 'not supported');
		if($busy) ai_json(false, $ai->t('err_busy'));
		if(!in_array($status['state'], array('installed', 'running', 'stopped'))) ai_json(false, $ai->t('err_not_installed'));
		// run_state is stored without datalog: it only matters for the self-healing of the monitor on the server,
		// which reads it from the master database
		if($action == 'stop') $app->db->query("UPDATE appinstaller_instance SET run_state = 'stopped' WHERE id = ?", $inst['id']);
		if($action == 'start' || $action == 'restart' || $action == 'update') $app->db->query("UPDATE appinstaller_instance SET run_state = 'running' WHERE id = ?", $inst['id']);
		$ai->remote_action($inst['server_id'], $inst['id'], $action);
		ai_json(true, $ai->t('msg_action_queued'));
		break;

	case 'update_url':
		if($inst['kind'] == 'service') ai_json(false, 'not supported');
		if($busy || $status['state'] == 'queued') ai_json(false, $ai->t('err_busy'));
		if(!in_array($status['state'], array('installed', 'running', 'stopped'))) ai_json(false, $ai->t('err_not_installed'));
		$ai->remote_action($inst['server_id'], $inst['id'], 'update_url');
		ai_json(true, $ai->t('msg_update_url_queued'));
		break;

	case 'https_redirect':
		$web = $ai->get_website($inst['parent_domain_id']);
		if(!$web) ai_json(false, $ai->t('err_not_found'));
		if($web['ssl'] != 'y') ai_json(false, $ai->t('err_site_no_ssl'));
		if(!$ai->may_change_ssl()) ai_json(false, $ai->t('err_no_ssl_permission'));
		if($web['rewrite_to_https'] != 'y') $app->db->datalogUpdate('web_domain', array('rewrite_to_https' => 'y'), 'domain_id', $web['domain_id']);
		ai_json(true, $ai->t('msg_redirect_on'));
		break;

	case 'clear_credentials':
		$cred = json_decode((string)$inst['credentials'], true);
		if(!is_array($cred)) $cred = array();
		if($busy || $status['state'] == 'queued') ai_json(false, $ai->t('err_busy'));
		// keep what the server still needs for container apps (secrets), drop what a person would read
		unset($cred['admin_password'], $cred['db_password']);
		$app->db->query('UPDATE appinstaller_instance SET credentials = ? WHERE id = ?', json_encode($cred), $inst['id']);
		ai_json(true, $ai->t('msg_credentials_cleared'));
		break;

	case 'delete':
		if($busy) {
			$app->error($ai->t('err_busy'));
		}
		$remove_files = !empty($_POST['remove_files']) ? 'y' : 'n';
		$remove_data = !empty($_POST['remove_data']) ? 'y' : 'n';
		// flags first (no datalog), so the delete record of the datalog carries them
		// flags in, passwords out (the delete record of the datalog contains the whole row)
		$app->db->query("UPDATE appinstaller_instance SET remove_files = ?, remove_data = ?, credentials = '' WHERE id = ?", $remove_files, $remove_data, $inst['id']);
		$inst['remove_files'] = $remove_files;
		$inst['remove_data'] = $remove_data;
		$ai->revert_web_config($inst);
		$ai->delete_cron($inst);
		$app->db->query("UPDATE appinstaller_status SET state = 'removing', progress = 0, step = ?, updated = ? WHERE instance_id = ?", $ai->t('step_removing'), time(), $inst['id']);
		$app->db->datalogDelete('appinstaller_instance', 'id', $inst['id']);
		if($inst['kind'] == 'program' && $remove_data == 'y') $ai->delete_database($inst);
		echo 'HEADER_REDIRECT:appinstaller/app_list.php';
		exit;

	default:
		ai_json(false, 'unknown action');
}
