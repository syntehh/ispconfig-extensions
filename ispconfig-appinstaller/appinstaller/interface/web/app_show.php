<?php
/**
 * App installer - details, progress, credentials, actions and removal of one installed app.
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/appinstaller_panel.inc.php';

$app->auth->check_module_permissions('sites');

$ai = new appinstaller_panel();
$h = function($s) { return appinstaller_panel::h($s); };

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$inst = $ai->get_instance($id);
if(!$inst) $app->error($ai->t('err_not_found'));

$def = appinstaller_catalog::get($inst['app_key']);
$status = $ai->status($id);
$website = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $inst['parent_domain_id']);
$params = json_decode((string)$inst['params'], true);
if(!is_array($params)) $params = array();
$cred = json_decode((string)$inst['credentials'], true);
if(!is_array($cred)) $cred = array();
$changes = json_decode((string)$inst['web_changes'], true);
if(!is_array($changes)) $changes = array();
$info = json_decode((string)$status['info'], true);
if(!is_array($info)) $info = array();

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/app_show.htm');
$app->tpl->setVar($ai->wb);

$state = $status['state'];
$app->tpl->setVar('id', $id);
$app->tpl->setVar('app_name', $h($def ? $def['name'] : $inst['app_key']));
$app->tpl->setVar('app_icon', $def ? $ai->app_icon_html($def, 56) : '');
$app->tpl->setVar('domain', $h($website ? $website['domain'] : '?'));
$app->tpl->setVar('path', $h($inst['install_path'] === '' ? '/' : $inst['install_path']));
$app->tpl->setVar('kind_txt', $h($inst['kind'] == 'program' ? $ai->t('kind_program') : ($inst['kind'] == 'service' ? $ai->t('kind_service') : $ai->t('kind_container'))));
$app->tpl->setVar('is_program', $inst['kind'] == 'program' ? 1 : 0);
$app->tpl->setVar('is_docker', $inst['kind'] != 'program' ? 1 : 0);
$app->tpl->setVar('is_new', !empty($_GET['new']) ? 1 : 0);
$app->tpl->setVar('state', $h($state));
$app->tpl->setVar('state_label', $h($ai->state_label($state)));
$app->tpl->setVar('state_class', $ai->state_class($state));
$app->tpl->setVar('progress', intval($status['progress']));
$app->tpl->setVar('step', $h($status['step']));
$app->tpl->setVar('message', $h($status['message']));
$app->tpl->setVar('version', $h($status['installed_version']));
$app->tpl->setVar('url', $h($status['url'] ? $status['url'] : (isset($params['url']) ? $params['url'] : '')));
$app->tpl->setVar('admin_url', $h($status['admin_url']));
$app->tpl->setVar('log', $h($status['log']));
$app->tpl->setVar('container_log', $h($status['container_log']));
$app->tpl->setVar('created', $h(date($app->lng('conf_format_datetime') != 'conf_format_datetime' ? $app->lng('conf_format_datetime') : 'Y-m-d H:i', intval($inst['created']))));
$app->tpl->setVar('busy', in_array($state, array('queued', 'installing', 'removing', 'updating')) ? 1 : 0);
$app->tpl->setVar('failed', $state == 'failed' ? 1 : 0);
$app->tpl->setVar('done', in_array($state, array('installed', 'running', 'stopped')) ? 1 : 0);
$app->tpl->setVar('user_stopped', $inst['run_state'] == 'stopped' ? 1 : 0);

// credentials
$app->tpl->setVar('has_credentials', !empty($cred['admin_password']) ? 1 : 0);
$app->tpl->setVar('cred_user', $h(isset($params['admin_user']) ? $params['admin_user'] : (isset($params['admin_email']) ? $params['admin_email'] : '')));
$app->tpl->setVar('cred_email', $h(isset($params['admin_email']) ? $params['admin_email'] : ''));
$app->tpl->setVar('cred_password', $h(isset($cred['admin_password']) ? $cred['admin_password'] : ''));
$app->tpl->setVar('cred_db_name', $h(isset($cred['db_name']) ? $cred['db_name'] : ''));
$app->tpl->setVar('cred_db_user', $h(isset($cred['db_user']) ? $cred['db_user'] : ''));
$app->tpl->setVar('cred_db_password', $h(isset($cred['db_password']) ? $cred['db_password'] : ''));
$app->tpl->setVar('has_db', intval($inst['database_id']) > 0 ? 1 : 0);
$app->tpl->setVar('login_label', $h(in_array($inst['app_key'], array('vaultwarden')) ? $ai->t('lbl_admin_token') : $ai->t('lbl_password')));

// container info
$extra = array();
if($inst['kind'] != 'program' && $def) {
	$app->tpl->setVar('port', intval($inst['port']));
	$app->tpl->setVar('memory', intval($inst['memory']));
	foreach(appinstaller_catalog::port_map($def, $inst['port']) as $pname => $pp) {
		// ports the website forwards to itself are not something to connect to
		if($pname == 'web' || in_array($pname, $def['proxy_locations'], true)) continue;
		$extra[] = array('ep_name' => $h(strtoupper($pname)), 'ep_addr' => $h('127.0.0.1:'.$pp[0]));
	}
	$app->tpl->setVar('container_state', $h(isset($info['containers']) ? $info['containers'] : ''));
	$app->tpl->setVar('container_mem', $h(isset($info['mem']) ? $info['mem'] : ''));
	$app->tpl->setVar('container_cpu', $h(isset($info['cpu']) ? $info['cpu'] : ''));
	$app->tpl->setVar('proxy', !empty($def['proxy']) ? 1 : 0);
}
$app->tpl->setLoop('extra_ports', $extra);
$app->tpl->setVar('has_extra_ports', count($extra) ? 1 : 0);

// address: the website may have got HTTPS (or another domain) after the installation
$cur_url = (string)$status['url'];
$exp_url = ($website && $inst['kind'] != 'service') ? $ai->website_url($website, $inst['install_path']) : '';
$is_done = in_array($state, array('installed', 'running', 'stopped'));
$mismatch = $is_done && $exp_url !== '' && $cur_url !== '' && $cur_url !== $exp_url;
$app->tpl->setVar('can_update_url', ($inst['kind'] != 'service') ? 1 : 0);
$app->tpl->setVar('url_mismatch', $mismatch ? 1 : 0);
$app->tpl->setVar('hint_url_mismatch_txt', $h($ai->t('hint_url_mismatch', array('new' => $exp_url, 'old' => $cur_url))));
// HTTP -> HTTPS redirect of the website, offered once the app itself uses HTTPS (otherwise redirect loops)
$offer_redirect = $is_done && !$mismatch && $website && $website['ssl'] == 'y' && $website['rewrite_to_https'] != 'y'
	&& strpos($cur_url, 'https://') === 0 && $ai->may_change_ssl();
$app->tpl->setVar('offer_redirect', $offer_redirect ? 1 : 0);
$app->tpl->setVar('done_message', ($is_done && trim((string)$status['message']) !== '') ? $h($status['message']) : '');

// notes
$notes = isset($changes['notes']) && is_array($changes['notes']) ? $changes['notes'] : array();
$app->tpl->setVar('notes', count($notes) ? '<li>'.implode('</li><li>', array_map($h, $notes)).'</li>' : '');
$app->tpl->setVar('info_hint', $h(isset($info['hint']) ? $info['hint'] : ''));

$csrf = $app->auth->csrf_token_get('appinstaller_action');
$app->tpl->setVar('_csrf_id', $csrf['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf['csrf_key']);
$app->tpl->setVar('confirm_delete', $h($ai->t('confirm_delete', array('app' => $def ? $def['name'] : $inst['app_key']))));

$app->tpl_defaults();
$app->tpl->pparse();
