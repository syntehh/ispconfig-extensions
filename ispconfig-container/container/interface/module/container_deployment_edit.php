<?php

$tform_def_file = 'form/container_deployment.tform.php';

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');

$app->uses('tpl,tform,tform_actions,container_spec,container_compose');
$app->load('tform_actions');
require_once 'lib/container_panel.inc.php';

class page_action extends tform_actions {

	private $proxy_state = '';

	private function on_pod_tab() {
		global $app;
		return ($this->id == 0 || $app->tform->getCurrentTab() == 'pod');
	}

	function onShowNew() {
		global $app;
		if(!$app->auth->is_admin()) {
			if(!$app->tform->checkClientLimit('limit_container_deployment')) $app->error($app->tform->lng('limit_deployment_txt'));
			if(!$app->tform->checkResellerLimit('limit_container_deployment')) $app->error('Reseller: '.$app->tform->lng('limit_deployment_txt'));
		}
		parent::onShowNew();
	}

	function onShowEnd() {
		global $app;
		$is_admin = $app->auth->is_admin();
		$app->tpl->setVar('is_admin', $is_admin ? 1 : 0);
		$app->tpl->setVar('deployment_id', $this->id);
		$csrf = $app->auth->csrf_token_get('container_deployment_action');
		$app->tpl->setVar('action_csrf_id', $csrf['csrf_id']);
		$app->tpl->setVar('action_csrf_key', $csrf['csrf_key']);

		$js = array();
		foreach($app->tform->wordbook as $k => $v) {
			if(preg_match('/^(state_|js_|btn_|confirm_|updated_txt)/', $k)) $js[$k] = html_entity_decode(strip_tags($v), ENT_QUOTES, 'UTF-8');
		}
		$app->tpl->setVar('js_lng', htmlspecialchars(json_encode($js), ENT_QUOTES, 'UTF-8'));

		$rec = $this->id > 0 ? $app->db->queryOneRecord("SELECT * FROM container_deployment WHERE deployment_id = ?", $this->id) : null;
		$status = $this->id > 0 ? $app->db->queryOneRecord("SELECT * FROM container_deployment_status WHERE deployment_id = ?", $this->id) : null;
		$tab = $app->tform->getNextTab();

		// filter selects (server, client) of the pod tab
		$servers = $app->db->queryAllRecords("SELECT server.server_id, server.server_name FROM server, container_server WHERE server.server_id = container_server.server_id AND container_server.active = 'y' ORDER BY server.server_name");
		$cur_server = $rec ? $rec['server_id'] : 0;
		$opt = '';
		if(is_array($servers)) foreach($servers as $s) {
			$opt .= '<option value="'.intval($s['server_id']).'"'.($s['server_id'] == $cur_server ? ' selected' : '').'>'.$app->functions->htmlentities($s['server_name']).'</option>';
		}
		$app->tpl->setVar('server_options', $opt);
		$app->tpl->setVar('multi_server', (is_array($servers) && count($servers) > 1) ? 1 : 0);
		$app->tpl->setVar('server_name', (is_array($servers) && count($servers) == 1) ? $app->functions->htmlentities($servers[0]['server_name']) : '');

		if($is_admin || $app->auth->has_clients($_SESSION['s']['user']['userid'])) {
			$clients = $app->db->queryAllRecords("SELECT client.client_id, sys_group.groupid, IF(client.company_name != '', CONCAT(client.company_name, ' :: ', client.contact_name), client.contact_name) AS name FROM client, sys_group WHERE sys_group.client_id = client.client_id AND ".$app->tform->getAuthSQL('r', 'client')." ORDER BY name");
			$cur_group = $rec ? $rec['sys_groupid'] : 0;
			$opt = '';
			if(is_array($clients)) foreach($clients as $c) {
				$opt .= '<option value="'.intval($c['groupid']).'"'.($c['groupid'] == $cur_group ? ' selected' : '').'>'.$app->functions->htmlentities($c['name']).'</option>';
			}
			$app->tpl->setVar('client_options', $opt);
			$app->tpl->setVar('show_client', 1);
		}

		if($rec) {
			$app->tpl->setVar('edit_disabled', 1);
			$app->tpl->setVar('parent_domain_id_value', $rec['parent_domain_id']);
			$site = $app->db->queryOneRecord("SELECT domain, document_root, server_id, redirect_type, redirect_path, nginx_directives FROM web_domain WHERE domain_id = ?", $rec['parent_domain_id']);
			$bind = container_panel::bind_ip($rec['server_id']);

			// assigned port variables
			$vars = array();
			foreach(container_compose::parse_port_map($rec['port_map']) as $k => $p) $vars[] = array('var' => '${'.$k.'}', 'port' => $bind.':'.$p);
			if($site) $vars[] = array('var' => '${DOMAIN}', 'port' => $app->functions->htmlentities($site['domain']));
			$app->tpl->setLoop('assigned_vars', $vars);
			$app->tpl->setVar('data_dir', '/private/deployments/'.$this->id);
			$app->tpl->setVar('backup_dir', '/private/deployment-backups/'.$this->id);

			// website forwarding
			$url = container_panel::deployment_proxy_url($rec);
			if($url !== '' && $site) {
				$app->tpl->setVar('proxy_url', $app->functions->htmlentities($url));
				$app->tpl->setVar('proxy_domain', $app->functions->htmlentities($site['domain']));
				if(!container_panel::is_nginx($rec['server_id'])) {
					$app->tpl->setVar('proxy_apache', 1);
					$app->tpl->setVar('apache_snippet', $app->functions->htmlentities("SSLProxyEngine On\nSSLProxyVerify none\nSSLProxyCheckPeerName off\nProxyPreserveHost On\nProxyPass /.well-known/acme-challenge !\nProxyPass / ".$url."\nProxyPassReverse / ".$url));
				} elseif(container_panel::site_proxy_is($site, 'd'.intval($this->id), $url)) {
					$app->tpl->setVar('proxy_active', 1);
				} elseif(($site['redirect_type'] != '' && $rec['proxy_managed'] != 'y') || (($pb = container_panel::proxy_block_find($site['nginx_directives'])) && $pb['owner'] != 'd'.intval($this->id))) {
					$app->tpl->setVar('proxy_conflict', 1);
				} else {
					$app->tpl->setVar('proxy_pending', 1);
				}
			}

			if(!$is_admin && $rec['admin_locked'] == 'y') $app->tpl->setVar('locked_for_client', 1);

			// status for the status tabs (rendered by JS)
			$st = is_array($status) ? $status : array('state' => 'pending');
			$wb = $app->tform->wordbook;
			$state = $st['state'] != '' ? $st['state'] : 'pending';
			$app->tpl->setVar('state', $state);
			$app->tpl->setVar('state_txt', isset($wb['state_'.$state.'_txt']) ? $wb['state_'.$state.'_txt'] : $app->functions->htmlentities($state));
			$app->tpl->setVar('status_json', htmlspecialchars(json_encode(array(
				'state' => $state,
				'services' => isset($st['services']) && $st['services'] != '' ? json_decode($st['services'], true) : array(),
				'history' => isset($st['history']) && $st['history'] != '' ? json_decode($st['history'], true) : array(),
				'backups' => isset($st['backups']) && $st['backups'] != '' ? json_decode($st['backups'], true) : array(),
				'last_error' => isset($st['last_error']) ? (string)$st['last_error'] : '',
				'user_stopped' => isset($st['user_stopped']) ? $st['user_stopped'] : 'n',
				'updated' => isset($st['updated']) ? intval($st['updated']) : 0,
			)), ENT_QUOTES, 'UTF-8'));

			if($tab == 'log') {
				$app->tpl->setVar('log_tail', isset($st['log_tail']) ? $app->functions->htmlentities((string)$st['log_tail']) : '');
				$app->tpl->setVar('log_updated', (isset($st['log_updated']) && $st['log_updated'] > 0) ? date('d.m.Y H:i:s', $st['log_updated']) : '-');
			}
			if($tab == 'compose') {
				$eff = '';
				if(!empty($st['effective_compose'])) {
					$j = json_decode($st['effective_compose'], true);
					if(is_array($j)) $eff = container_compose::dump($j);
				}
				$app->tpl->setVar('effective_compose', $app->functions->htmlentities($eff));
				$app->tpl->setVar('original_compose', $app->functions->htmlentities((string)$rec['compose']));
			}
		} else {
			$app->tpl->setVar('edit_disabled', 0);
		}

		if(isset($this->proxy_state) && $this->proxy_state == 'conflict') $app->tpl->setVar('proxy_conflict', 1);
		if($this->id == 0) $app->tpl->setVar('no_sites_hint', container_panel::no_sites_hint($app->tform->wordbook));
		parent::onShowEnd();
	}

	function onSubmit() {
		global $app;

		if(!$this->on_pod_tab()) {
			// status tabs have no fields; nothing to validate or save
			parent::onSubmit();
			return;
		}

		$is_admin = $app->auth->is_admin();
		$lng = function($k) use ($app) { return $app->tform->lng($k); };
		container_spec::set_messages($app->tform->wordbook);
		container_compose::set_messages($app->tform->wordbook);
		$errors = array();

		$old = array();
		if($this->id > 0) {
			$old = $app->tform->getDataRecord($this->id);
			if(!is_array($old) || empty($old)) $app->error($app->lng('error_no_view_permission'));
			$this->dataRecord['parent_domain_id'] = $old['parent_domain_id'];
			if(!$is_admin && $old['admin_locked'] == 'y') $app->tform->errorMessage .= $lng('admin_locked_error_txt').'<br />';
		} elseif(!$is_admin) {
			if(!$app->tform->checkClientLimit('limit_container_deployment')) $app->tform->errorMessage .= $lng('limit_deployment_txt').'<br />';
			if(!$app->tform->checkResellerLimit('limit_container_deployment')) $app->tform->errorMessage .= 'Reseller: '.$lng('limit_deployment_txt').'<br />';
		}

		$site = $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ? AND type = 'vhost' AND ".$app->tform->getAuthSQL('r'), @$this->dataRecord['parent_domain_id']);
		if(!is_array($site) || $site['domain_id'] != @$this->dataRecord['parent_domain_id']) {
			$app->tform->errorMessage .= $lng('no_domain_perm').'<br />';
			parent::onSubmit();
			return;
		}
		$cfg = $app->db->queryOneRecord("SELECT * FROM container_server WHERE server_id = ? AND active = 'y'", $site['server_id']);
		if(!is_array($cfg)) {
			$app->tform->errorMessage .= $lng('server_not_enabled_txt').'<br />';
			parent::onSubmit();
			return;
		}

		// run as website user
		$run_as_site_user = (@$this->dataRecord['run_as_site_user'] == 'y') ? 'y' : 'n';
		if($run_as_site_user == 'n' && !$is_admin && $cfg['allow_image_user'] != 'y') $errors[] = $lng('run_as_site_user_error');

		// resource defaults within the client limits
		$lim = container_panel::client_limits();
		$mem = intval(@$this->dataRecord['memory_limit']);
		$cpu = intval(@$this->dataRecord['cpu_limit']);
		if($lim['mem'] >= 0 && $mem > $lim['mem']) $errors[] = sprintf($lng('limit_container_ram_error'), $lim['mem']);
		if($lim['cpu'] >= 0 && $cpu > $lim['cpu']) $errors[] = sprintf($lng('limit_container_cpu_error'), $lim['cpu']);

		// port variables
		$compose = (string)@$this->dataRecord['compose'];
		$compose = str_replace("\r\n", "\n", $compose);
		$this->dataRecord['compose'] = $compose;
		$port_errors = array();
		$prev = $this->id > 0 ? container_compose::parse_port_map($old['port_map']) : array();
		$ports = container_compose::allocate(container_compose::port_vars_used($compose), $prev, container_panel::used_ports($site['server_id'], 0, $this->id), intval($cfg['port_min']), intval($cfg['port_max']), $port_errors);
		$errors = array_merge($errors, $port_errors);

		// dry run of the server side build
		$vars = array('DOMAIN' => $site['domain']);
		foreach($ports as $k => $p) $vars[$k] = $p;
		$force_user = !($run_as_site_user == 'n' && ($cfg['allow_image_user'] == 'y' || $is_admin));
		$ctx = array(
			'vars' => $vars, 'data_dir' => '/DATA', 'uid' => 1000, 'gid' => 1000, 'force_user' => $force_user, 'is_admin' => $is_admin,
			'bind_ip' => $cfg['bind_ip'], 'host_ports' => array_values($ports), 'web_network' => 'ispc-web'.intval($site['domain_id']),
			'mem_default' => $mem, 'cpu_default' => $cpu, 'mem_max' => $lim['mem'], 'cpu_max' => $lim['cpu'],
			'pids_limit' => intval($cfg['pids_limit']), 'log_max_size' => $cfg['log_max_size'],
			'allow_host_gateway' => ($cfg['allow_host_gateway'] == 'y'), 'labels' => array(),
		);
		$service_count = 0;
		$has_absolute = false;
		if(trim($compose) !== '') {
			$r = container_compose::build($compose, $ctx);
			$errors = array_merge($errors, $r['errors']);
			$service_count = count($r['services']);
			if(is_array($r['compose'])) {
				foreach($r['compose']['services'] as $svc) {
					if(isset($svc['volumes'])) foreach($svc['volumes'] as $v) {
						if(isset($v['source']) && strpos($v['source'], '/DATA') !== 0) $has_absolute = true;
					}
				}
			}
		}

		// registry
		$rh = trim((string)@$this->dataRecord['registry_host']);
		if($rh !== '' && trim((string)@$this->dataRecord['registry_user']) === '') $errors[] = $lng('registry_user_error_empty');
		if($rh !== '' && trim((string)@$this->dataRecord['registry_password']) === '' && ($this->id == 0 || $old['registry_password'] == '' || $old['registry_host'] != strtolower($rh))) $errors[] = $lng('registry_password_error_empty');
		if($rh === '') {
			$this->dataRecord['registry_user'] = '';
			if($this->id > 0 && $old['registry_password'] != '') $this->dataRecord['registry_password'] = '';
		}

		$this->dataRecord['server_id'] = $site['server_id'];
		$this->dataRecord['port_map'] = container_compose::format_port_map($ports);
		$this->dataRecord['service_count'] = $service_count;
		$this->dataRecord['run_as_site_user'] = $run_as_site_user;
		$this->dataRecord['admin_locked'] = ($is_admin && ($has_absolute || ($run_as_site_user == 'n' && $cfg['allow_image_user'] != 'y'))) ? 'y' : 'n';

		foreach($errors as $e) $app->tform->errorMessage .= nl2br(htmlspecialchars($e, ENT_QUOTES, 'UTF-8')).'<br />';
		parent::onSubmit();
	}

	function onUpdateSave($sql) {
		global $app;
		// an empty registry host clears the stored password (PASSWORD fields are skipped when empty)
		parent::onUpdateSave($sql);
		if($this->on_pod_tab() && trim((string)@$this->dataRecord['registry_host']) === '') {
			$app->db->query("UPDATE container_deployment SET registry_password = '' WHERE deployment_id = ?", $this->id);
		}
	}

	function onAfterInsert() {
		global $app;
		$web = $app->db->queryOneRecord("SELECT sys_groupid, server_id FROM web_domain WHERE domain_id = ?", $this->dataRecord['parent_domain_id']);
		$app->db->query("UPDATE container_deployment SET sys_groupid = ?, server_id = ? WHERE deployment_id = ?", $web['sys_groupid'], $web['server_id'], $this->id);
		$app->db->query("REPLACE INTO container_deployment_status (deployment_id, server_id, state, updated) VALUES (?, ?, 'pending', UNIX_TIMESTAMP())", $this->id, $web['server_id']);
		$this->proxy_state = container_panel::sync_deployment_proxy($this->id);
		// continue with the status of the new deployment
		$_SESSION['s']['form']['return_to_url'] = 'container_deployment_edit.php?id='.$this->id.'&next_tab=container';
	}

	function onAfterUpdate() {
		global $app;
		if(!$this->on_pod_tab()) return;
		$app->db->query("INSERT INTO container_deployment_status (deployment_id, server_id, state, updated) VALUES (?, ?, 'pending', UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE state = IF(state IN ('running','error','stopped','missing','partial','disabled'), 'pending', state)", $this->id, $this->dataRecord['server_id']);
		$this->proxy_state = container_panel::sync_deployment_proxy($this->id);
	}
}

$page = new page_action;
$page->onLoad();
