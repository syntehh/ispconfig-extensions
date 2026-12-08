<?php
/**
 * App installer - list of installed apps.
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/appinstaller_panel.inc.php';

$app->auth->check_module_permissions('sites');

$ai = new appinstaller_panel();
$h = function($s) { return appinstaller_panel::h($s); };

$rows = $app->db->queryAllRecords("SELECT i.*, d.domain, d.ssl, s.state, s.progress, s.installed_version, s.url, s.admin_url, s.message,
		c.company_name, c.contact_name, c.username
	FROM appinstaller_instance i
	LEFT JOIN web_domain d ON d.domain_id = i.parent_domain_id
	LEFT JOIN appinstaller_status s ON s.instance_id = i.id
	LEFT JOIN sys_group g ON g.groupid = i.sys_groupid
	LEFT JOIN client c ON c.client_id = g.client_id
	WHERE ".$ai->group_sql('i.sys_groupid')."
	ORDER BY d.domain, i.install_path, i.id");

$records = array();
$any_running = false;
foreach($rows as $r) {
	$def = appinstaller_catalog::get($r['app_key']);
	$state = $r['state'] ? $r['state'] : 'queued';
	if(in_array($state, array('queued', 'installing', 'removing', 'updating'))) $any_running = true;
	$client = trim((string)$r['company_name']) !== '' ? $r['company_name'] : trim((string)$r['contact_name']);
	if($client === '') $client = (string)$r['username'];
	$url = $r['url'] ? $r['url'] : '';
	$records[] = array(
		'id' => intval($r['id']),
		'icon' => $def ? $ai->app_icon_html($def, 28) : '',
		'app_name' => $h($def ? $def['name'] : $r['app_key']),
		'domain' => $h($r['domain']),
		'path' => $h($r['install_path'] === '' ? '/' : $r['install_path']),
		'version' => $h($r['installed_version']),
		'state' => $h($ai->state_label($state)),
		'state_class' => $ai->state_class($state),
		'progress' => intval($r['progress']),
		'is_busy' => in_array($state, array('queued', 'installing', 'removing', 'updating')) ? 1 : 0,
		'url' => $h($url),
		'client' => $h($client),
		'kind' => $h($r['kind'] == 'program' ? $ai->t('kind_program') : ($r['kind'] == 'service' ? $ai->t('kind_service') : $ai->t('kind_container'))),
	);
}

$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/app_list.htm');
$app->tpl->setVar($ai->wb);
$app->tpl->setLoop('records', $records);
$app->tpl->setVar('has_records', count($records) ? 1 : 0);
$app->tpl->setVar('is_admin', $ai->is_admin() ? 1 : 0);
$app->tpl->setVar('any_running', $any_running ? 1 : 0);
$app->tpl_defaults();
$app->tpl->pparse();
