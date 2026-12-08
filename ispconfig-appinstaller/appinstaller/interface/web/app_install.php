<?php
/**
 * App installer - step 1: choose website, step 2: choose app, step 3: settings + install.
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once 'lib/appinstaller_panel.inc.php';

$app->auth->check_module_permissions('sites');

$ai = new appinstaller_panel();
$wb = $ai->wb;
$h = function($s) { return appinstaller_panel::h($s); };

if(!$ai->is_admin()) {
	$uid = $app->auth->get_user_id();
	if($app->auth->get_client_limit($uid, 'appinstaller') == 0 && $app->auth->get_client_limit($uid, 'appinstaller_container') == 0) {
		$app->error($ai->t('err_module_disabled'));
	}
}

$domain_id = isset($_REQUEST['domain_id']) ? intval($_REQUEST['domain_id']) : 0;
$app_key = isset($_REQUEST['app']) ? preg_replace('/[^a-z0-9_]/', '', (string)$_REQUEST['app']) : '';
$errors = array();
$website = $domain_id ? $ai->get_website($domain_id) : null;
if($domain_id && !$website) { $domain_id = 0; }

/* ======================================================================== POST: install */
if(isset($_POST['action']) && $_POST['action'] == 'install') {
	$app->auth->csrf_token_check();

	$app_def = appinstaller_catalog::get($app_key);
	if(!$website) $errors[] = $ai->t('err_no_website');
	if(!$app_def) $errors[] = $ai->t('err_no_app');

	if(empty($errors)) {
		$available = $ai->available_apps($website);
		if(!isset($available[$app_key]) || !$available[$app_key]['available']) $errors[] = $ai->t('err_app_not_available');
		if($website['active'] != 'y') $errors[] = $ai->t('err_website_inactive');
	}

	$client = $website ? $ai->client_by_group($website['sys_groupid']) : null;

	if(empty($errors)) {
		// path
		$path = '';
		if($app_def['kind'] == 'program' && $app_def['subdir']) {
			$path = appinstaller_catalog::normalize_path(isset($_POST['install_path']) ? $_POST['install_path'] : '');
			if($path === false) { $errors[] = $ai->t('err_path'); $path = ''; }
		}

		// params
		$params = array();
		foreach(array('site_title', 'admin_user', 'admin_email', 'language') as $f) {
			if(in_array($f, $app_def['fields'])) $params[$f] = trim((string)(isset($_POST[$f]) ? $_POST[$f] : ''));
		}
		if(!empty($app_def['versions'])) $params['version'] = trim((string)(isset($_POST['version']) ? $_POST['version'] : ''));
		$custom_pw = trim((string)(isset($_POST['admin_password']) ? $_POST['admin_password'] : ''));
		$params['admin_password'] = $custom_pw;
		foreach(appinstaller_catalog::validate_params($app_def, $params) as $e) $errors[] = $ai->t($e);
		unset($params['admin_password']);

		if(empty($_POST['accept_license'])) $errors[] = $ai->t('err_license');
		$overwrite = (!empty($_POST['overwrite'])) ? 'y' : 'n';
		if($app_def['kind'] == 'program' && $overwrite != 'y') $errors[] = $ai->t('err_overwrite');
		if($app_def['kind'] == 'container' && empty($_POST['confirm_proxy'])) $errors[] = $ai->t('err_confirm_proxy');
	}

	// serialise installations per client: limit and conflict checks plus the insert must not interleave
	$ai_lock = '';
	if(empty($errors)) {
		$ai_lock = 'appinstaller_'.intval($website['sys_groupid']);
		$lk = $app->db->queryOneRecord('SELECT GET_LOCK(?, 20) AS l', $ai_lock);
		if(!$lk || intval($lk['l']) != 1) $errors[] = $ai->t('err_busy');
	}
	if(empty($errors)) {
		$e = $ai->check_limits($client, $app_def);
		if($e !== '') $errors[] = $e;
	}
	if(empty($errors)) {
		$e = $ai->check_conflicts($website, $app_def, $path);
		if($e !== '') $errors[] = $e;
	}

	$port = 0;
	if(empty($errors) && appinstaller_catalog::is_docker($app_def)) {
		$count = appinstaller_catalog::port_count($app_def);
		$port = $ai->allocate_ports($website['server_id'], $count);
		if(!$port) $errors[] = $ai->t('err_no_port');
	}

	if(empty($errors)) {
		$admin_password = ($custom_pw !== '') ? $custom_pw : appinstaller_catalog::generate_password(20, true);
		$credentials = array('admin_password' => $admin_password, 'secrets' => array());
		$params['domain'] = $website['domain'];
		$params['url'] = $ai->website_url($website, $path);
		$params['lang_ui'] = $ai->lang;

		$sys_userid = $ai->sys_userid_for_group($website['sys_groupid']);
		$rec = array(
			'sys_userid' => $sys_userid,
			'sys_groupid' => intval($website['sys_groupid']),
			'sys_perm_user' => 'riud',
			'sys_perm_group' => 'riud',
			'sys_perm_other' => '',
			'server_id' => intval($website['server_id']),
			'parent_domain_id' => intval($website['domain_id']),
			'app_key' => $app_key,
			'kind' => $app_def['kind'],
			'install_path' => $path,
			'params' => json_encode($params),
			'credentials' => '',
			'port' => $port,
			'memory' => intval($app_def['memory_mb']),
			'overwrite' => $overwrite,
			'run_state' => 'running',
			'active' => 'n',
			'created' => time(),
		);
		// plain insert first (the id is needed for the config markers); the datalog insert is written
		// once DB/cron/web config exist, so the server sees them in the right order
		$app->db->query('INSERT INTO appinstaller_instance (sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other, server_id, parent_domain_id, app_key, kind, install_path, params, credentials, port, memory, overwrite, run_state, active, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			$rec['sys_userid'], $rec['sys_groupid'], $rec['sys_perm_user'], $rec['sys_perm_group'], $rec['sys_perm_other'], $rec['server_id'], $rec['parent_domain_id'], $rec['app_key'], $rec['kind'], $rec['install_path'], $rec['params'], $rec['credentials'], $rec['port'], $rec['memory'], $rec['overwrite'], $rec['run_state'], $rec['active'], $rec['created']);
		$instance_id = $app->db->insertID();

		$failed = '';
		$db_id = 0; $db_user_id = 0; $cron_id = 0;
		if($app_def['db']) {
			$db = $ai->create_database($website, $client, $app_key);
			if(is_string($db)) {
				$failed = $db;
			} else {
				list($db_id, $db_user_id, $db_name, $db_user, $db_password) = $db;
				$credentials['db_name'] = $db_name;
				$credentials['db_user'] = $db_user;
				$credentials['db_password'] = $db_password;
			}
		}
		$web_changes = array();
		$notes = array();
		if($failed === '') {
			$res = $ai->apply_web_config($website, $client, $app_def, $path, $instance_id, $port);
			if(is_string($res)) {
				$failed = $res;
			} else {
				$web_changes = $res['changes'];
				$notes = $res['notes'];
			}
		}
		if($failed === '' && !empty($app_def['cron'])) {
			$fresh = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $website['domain_id']);
			$cron_id = $ai->add_cron($fresh, $client, $app_def, $path, $ai->php_cli($fresh));
			if(!$cron_id) $notes[] = !empty($app_def['no_cron_note']) ? $app_def['no_cron_note'][$ai->lang] : $ai->t('note_no_cron');
		}

		if($failed !== '') {
			// roll back what was created
			$tmp = array('id' => $instance_id, 'database_id' => $db_id, 'database_user_id' => $db_user_id, 'cron_id' => $cron_id, 'parent_domain_id' => $website['domain_id'], 'web_changes' => json_encode($web_changes));
			$ai->delete_database($tmp);
			$ai->revert_web_config($tmp);
			$app->db->query('DELETE FROM appinstaller_instance WHERE id = ?', $instance_id);
			$errors[] = $failed;
		} else {
			$web_changes['notes'] = $notes;
			// status row first, so the panel can show progress immediately
			$app->db->query("REPLACE INTO appinstaller_status (instance_id, server_id, state, progress, step, message, info, log, updated) VALUES (?, ?, 'queued', 0, ?, '', '', '', ?)", $instance_id, $website['server_id'], $ai->t('step_queued'), time());
			// now hand the record to the server: complete the row and write the datalog insert for it
			// (datalogInsert() cannot be used with an explicit id: insertID() would return a wrong id)
			$app->db->query("UPDATE appinstaller_instance SET credentials = ?, database_id = ?, database_user_id = ?, cron_id = ?, web_changes = ?, active = 'y' WHERE id = ?",
				json_encode($credentials), $db_id, $db_user_id, $cron_id, json_encode($web_changes), $instance_id);
			$full = $app->db->queryOneRecord('SELECT * FROM appinstaller_instance WHERE id = ?', $instance_id);
			// passwords stay out of sys_datalog: the server reads them from the master database
			$full['credentials'] = '';
			$app->db->datalogSave('appinstaller_instance', 'INSERT', 'id', $instance_id, array(), $full);
			$new_id = $instance_id;
			$app->db->query('SELECT RELEASE_LOCK(?)', $ai_lock);
			echo 'HEADER_REDIRECT:appinstaller/app_show.php?id='.intval($new_id).'&new=1';
			exit;
		}
	}
}

/* ======================================================================== page */
$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/app_install.htm');
$app->tpl->setVar($wb);
$app->tpl->setVar('lang', $ai->lang);

if(!empty($errors)) {
	$app->tpl->setVar('error', '<li>'.implode('</li><li>', array_map($h, $errors)).'</li>');
}

// websites
$sites = $ai->websites();
$opts = '<option value="0">'.$h($ai->t('choose_website')).'</option>';
$no_server = true;
foreach($sites as $s) {
	$label = $s['domain'];
	if($ai->is_admin() || count(array_unique(array_column($sites, 'client_id'))) > 1) {
		$cl = trim((string)$s['company_name']) !== '' ? $s['company_name'] : trim((string)$s['contact_name']);
		if($cl === '' && !empty($s['username'])) $cl = $s['username'];
		if($cl !== '') $label .= ' – '.$cl;
	}
	if($s['active'] != 'y') $label .= ' ('.$ai->t('inactive').')';
	$opts .= '<option value="'.intval($s['domain_id']).'"'.($s['domain_id'] == $domain_id ? ' selected' : '').'>'.$h($label).'</option>';
	$st = $ai->server_settings($s['server_id']);
	if($st && $st['enabled'] == 'y') $no_server = false;
}
$app->tpl->setVar('website_options', $opts);
$app->tpl->setVar('has_websites', count($sites) > 0 ? 1 : 0);
$app->tpl->setVar('no_server', ($no_server && count($sites) > 0) ? 1 : 0);
$app->tpl->setVar('is_admin', $ai->is_admin() ? 1 : 0);
$app->tpl->setVar('domain_id', $domain_id);

if($website) {
	$app->tpl->setVar('website_domain', $h($website['domain']));
	// existing apps on this website
	$existing = $app->db->queryAllRecords('SELECT * FROM appinstaller_instance WHERE parent_domain_id = ?', $website['domain_id']);
	$ex = array();
	foreach($existing as $e) {
		$d = appinstaller_catalog::get($e['app_key']);
		$ex[] = array('ex_name' => $h($d ? $d['name'] : $e['app_key']), 'ex_path' => $h($e['install_path'] === '' ? '/' : $e['install_path']), 'ex_id' => intval($e['id']));
	}
	$app->tpl->setLoop('existing', $ex);
	$app->tpl->setVar('has_existing', count($ex) ? 1 : 0);

	$available = $ai->available_apps($website);
	$cats = appinstaller_catalog::categories();
	$groups = array();
	foreach($cats as $ckey => $ctitle) {
		$tiles = array();
		foreach($available as $a) {
			if($a['category'] != $ckey) continue;
			$kind_txt = $a['kind'] == 'program' ? $ai->t('kind_program') : ($a['kind'] == 'service' ? $ai->t('kind_service') : $ai->t('kind_container'));
			$tiles[] = array(
				'tile_key' => $h($a['key']),
				'tile_name' => $h($a['name']),
				'tile_icon' => $ai->app_icon_html($a, 44),
				'tile_desc' => $h(appinstaller_catalog::text($a, 'desc', $ai->lang)),
				'tile_kind' => $h($kind_txt),
				'tile_kind_class' => $a['kind'] == 'program' ? 'program' : 'docker',
				'tile_version' => $h($a['version_label']),
				'tile_beta' => $a['beta'] ? 1 : 0,
				'tile_available' => $a['available'] ? 1 : 0,
				'tile_reason' => $h($a['reason']),
				'tile_selected' => ($a['key'] == $app_key) ? 1 : 0,
			);
		}
		if(count($tiles)) $groups[] = array('cat_title' => $h($ctitle[$ai->lang]), 'tiles' => $tiles);
	}
	$app->tpl->setLoop('categories', $groups);

	$app_def = ($app_key !== '' && isset($available[$app_key]) && $available[$app_key]['available']) ? $available[$app_key] : null;
	if($app_def) {
		$client = $ai->client_by_group($website['sys_groupid']);
		$app->tpl->setVar('app_selected', 1);
		$app->tpl->setVar('app_key', $h($app_def['key']));
		$app->tpl->setVar('app_name', $h($app_def['name']));
		$app->tpl->setVar('app_icon', $ai->app_icon_html($app_def, 56));
		$app->tpl->setVar('app_desc', $h(appinstaller_catalog::text($app_def, 'desc', $ai->lang)));
		$app->tpl->setVar('ai_app_version', $h($app_def['version_label']));
		$app->tpl->setVar('app_license', $h($app_def['license']));
		$app->tpl->setVar('app_license_url', $h($app_def['license_url']));
		$app->tpl->setVar('app_homepage', $h($app_def['homepage']));
		$app->tpl->setVar('app_beta', $app_def['beta'] ? 1 : 0);
		$app->tpl->setVar('app_kind_program', $app_def['kind'] == 'program' ? 1 : 0);
		$app->tpl->setVar('app_kind_container', $app_def['kind'] == 'container' ? 1 : 0);
		$app->tpl->setVar('app_kind_service', $app_def['kind'] == 'service' ? 1 : 0);
		$app->tpl->setVar('app_subdir', $app_def['subdir'] ? 1 : 0);
		$app->tpl->setVar('app_db', $app_def['db'] ? 1 : 0);
		$app->tpl->setVar('app_memory', intval($app_def['memory_mb']));
		$app->tpl->setVar('app_needs_https', (!empty($app_def['needs_https']) && $website['ssl'] != 'y') ? 1 : 0);
		$app->tpl->setVar('app_min_php', $h(isset($app_def['min_php']) ? $app_def['min_php'] : ''));
		$app->tpl->setVar('app_composer', !empty($app_def['needs_composer']) ? 1 : 0);
		foreach(array('site_title', 'admin_user', 'admin_email', 'language') as $f) {
			$app->tpl->setVar('field_'.$f, in_array($f, $app_def['fields']) ? 1 : 0);
		}
		$app->tpl->setVar('field_admin_password', count($app_def['fields']) ? 1 : 0);
		// apps with their own wording for a field (Odoo: company name instead of site title)
		if(!empty($app_def['labels'])) {
			foreach($app_def['labels'] as $f => $txt) $app->tpl->setVar('lbl_'.$f, $h(isset($txt[$ai->lang]) ? $txt[$ai->lang] : $txt['en']));
		}
		// selectable versions: the first one is the default
		$ver_opts = array();
		$sel_ver = (isset($_POST['version']) && in_array($_POST['version'], $app_def['versions'], true)) ? $_POST['version'] : (empty($app_def['versions']) ? '' : $app_def['versions'][0]);
		foreach($app_def['versions'] as $v) $ver_opts[] = array('ver_value' => $h($v), 'ver_selected' => ($v === $sel_ver) ? 'selected' : '');
		$app->tpl->setLoop('versions', $ver_opts);
		$app->tpl->setVar('field_version', count($ver_opts) ? 1 : 0);
		$def_email = $client ? $client['email'] : (isset($_SESSION['s']['user']['email']) ? $_SESSION['s']['user']['email'] : '');
		$app->tpl->setVar('val_site_title', $h(isset($_POST['site_title']) ? $_POST['site_title'] : ($app_def['key'] == 'odoo' && $client && trim((string)$client['company_name']) !== '' ? $client['company_name'] : ($app_def['kind'] == 'program' || in_array($app_def['key'], array('gitea', 'mattermost', 'odoo')) ? $website['domain'] : ''))));
		$app->tpl->setVar('val_admin_user', $h(isset($_POST['admin_user']) ? $_POST['admin_user'] : ($app_def['key'] == 'rabbitmq' ? 'rabbit' : 'webadmin')));
		$app->tpl->setVar('val_admin_email', $h(isset($_POST['admin_email']) ? $_POST['admin_email'] : $def_email));
		$app->tpl->setVar('val_install_path', $h(isset($_POST['install_path']) ? $_POST['install_path'] : ''));
		$sel_lang = isset($_POST['language']) ? $_POST['language'] : ($client && $client['language'] == 'de' ? 'de' : $ai->lang);
		$app->tpl->setVar('lang_de_selected', $sel_lang == 'de' ? 'selected' : '');
		$app->tpl->setVar('lang_en_selected', $sel_lang == 'en' ? 'selected' : '');
		$app->tpl->setVar('target_dir', $h('web'.($app_def['subdir'] ? '/…' : '')));
		$app->tpl->setVar('confirm_txt', $h($ai->t('confirm_install', array('app' => $app_def['name'], 'domain' => $website['domain']))));

		// hints
		$limit_error = $ai->check_limits($client, $app_def);
		$conflict = $ai->check_conflicts($website, $app_def, '');
		$hints = array();
		if($limit_error !== '') $hints[] = $limit_error;
		if($conflict !== '' && !($app_def['kind'] == 'program' && $app_def['subdir'])) $hints[] = $conflict;
		$app->tpl->setVar('hint_errors', count($hints) ? '<li>'.implode('</li><li>', array_map($h, $hints)).'</li>' : '');
		$preset = ($app_def['kind'] == 'program') ? $ai->find_webpreset($app_def['webpreset']) : null;
		$app->tpl->setVar('preset_name', $preset ? $h($preset['name']) : '');
		$app->tpl->setVar('server_type_apache', $ai->server_type($website['server_id']) != 'nginx' ? 1 : 0);
	}
}

$csrf = $app->auth->csrf_token_get('appinstaller_install');
$app->tpl->setVar('_csrf_id', $csrf['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf['csrf_key']);

$app->tpl_defaults();
$app->tpl->pparse();
