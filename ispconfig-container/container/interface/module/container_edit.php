<?php

$tform_def_file = 'form/container.tform.php';

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');

$app->uses('tpl,tform,tform_actions,container_spec,container_compose,getconf');
$app->load('tform_actions');
require_once 'lib/container_panel.inc.php';

class page_action extends tform_actions {

	private $site = null;
	private $server_cfg = null;

	function onShowNew() {
		global $app;
		if(!$app->auth->is_admin()) {
			if(!$app->tform->checkClientLimit('limit_container')) {
				$app->error($app->tform->lng('limit_container_txt'));
			}
			if(!$app->tform->checkResellerLimit('limit_container')) {
				$app->error('Reseller: '.$app->tform->lng('limit_container_txt'));
			}
		}
		parent::onShowNew();
	}

	function onShowEnd() {
		global $app;

		$is_admin = $app->auth->is_admin();
		$app->tpl->setVar('is_admin', $is_admin ? 1 : 0);

		if($this->id > 0) {
			$app->tpl->setVar('edit_disabled', 1);
			$app->tpl->setVar('parent_domain_id_value', $this->dataRecord['parent_domain_id'], true);

			$rec = $app->db->queryOneRecord("SELECT * FROM container_instance WHERE container_id = ?", $this->id);
			$status = $app->db->queryOneRecord("SELECT * FROM container_status WHERE container_id = ?", $this->id);
			$site = $app->db->queryOneRecord("SELECT domain_id, domain, document_root, server_id, redirect_type, redirect_path, nginx_directives FROM web_domain WHERE domain_id = ?", $rec['parent_domain_id']);
			$cfg = $app->db->queryOneRecord("SELECT * FROM container_server WHERE server_id = ?", $rec['server_id']);
			$bind_ip = ($cfg && $cfg['bind_ip'] != '') ? $cfg['bind_ip'] : '127.0.0.1';

			$app->tpl->setVar('show_status', 1);
			$app->tpl->setVar('container_id', $this->id);
			$app->tpl->setVar('docker_name', 'ispc-'.$this->id);
			$app->tpl->setVar('data_dir', '/private/containers/'.$rec['name'], true);
			$app->tpl->setVar('network_name', 'ispc-web'.intval($rec['parent_domain_id']));

			// State
			$state = is_array($status) && $status['state'] != '' ? $status['state'] : 'pending';
			$app->tpl->setVar('state', $state, true);
			$app->tpl->setVar('state_txt', $app->tform->lng('state_'.$state.'_txt') != 'state_'.$state.'_txt' ? $app->tform->lng('state_'.$state.'_txt') : $state, true);
			$app->tpl->setVar('state_class', $this->state_class($state));
			if(is_array($status)) {
				$app->tpl->setVar('status_text', $status['status_text'], true);
				$app->tpl->setVar('health', $status['health'], true);
				$app->tpl->setVar('last_error', $status['last_error'], true);
				$app->tpl->setVar('cpu_percent', number_format((float)$status['cpu_percent'], 2, ',', '.'));
				$app->tpl->setVar('mem_usage', $this->bytes($status['mem_usage']));
				$app->tpl->setVar('mem_limit', $this->bytes($status['mem_limit']));
				$app->tpl->setVar('mem_percent', $status['mem_limit'] > 0 ? min(100, round($status['mem_usage'] / $status['mem_limit'] * 100)) : 0);
				$app->tpl->setVar('net_io', $this->bytes($status['net_rx']).' / '.$this->bytes($status['net_tx']));
				$app->tpl->setVar('blk_io', $this->bytes($status['blk_read']).' / '.$this->bytes($status['blk_write']));
				$app->tpl->setVar('pids', intval($status['pids']));
				$app->tpl->setVar('started_at', $this->fmt_time($status['started_at']), true);
				$app->tpl->setVar('updated', $status['updated'] > 0 ? date('d.m.Y H:i:s', $status['updated']) : '-');
				$app->tpl->setVar('user_stopped', $status['user_stopped'] == 'y' ? 1 : 0);
				$app->tpl->setVar('image_id', substr(str_replace('sha256:', '', $status['image_id']), 0, 12), true);
			}

			// Reachability
			$endpoints = array();
			foreach(container_spec::parse_port_map($rec['port_map']) as $p) {
				$endpoints[] = array(
					'endpoint' => $bind_ip.':'.$p['host'],
					'container_port' => $p['container'].'/'.$p['proto'],
				);
			}
			if(!empty($endpoints)) $app->tpl->setLoop('endpoints', $endpoints);
			$app->tpl->setVar('internal_host', $rec['name'], true);

			// Website proxy helper
			$proxy_url = '';
			foreach(container_spec::parse_port_map($rec['port_map']) as $p) {
				if($p['proto'] == 'tcp' && $p['container'] == $rec['proxy_port']) $proxy_url = 'http://'.$bind_ip.':'.$p['host'].'/';
			}
			if($proxy_url != '' && is_array($site)) {
				$web_config = $app->getconf->get_server_config($site['server_id'], 'web');
				$is_nginx = (isset($web_config['server_type']) && $web_config['server_type'] == 'nginx');
				$app->tpl->setVar('proxy_url', $proxy_url, true);
				$app->tpl->setVar('proxy_domain', $site['domain'], true);
				$app->tpl->setVar('proxy_nginx', $is_nginx ? 1 : 0);
				$app->tpl->setVar('proxy_active', container_panel::site_proxy_is($site, 'c'.intval($rec['container_id']), $proxy_url) ? 1 : 0);
				$may_edit_site = $app->db->queryOneRecord("SELECT domain_id FROM web_domain WHERE domain_id = ? AND ".$app->tform->getAuthSQL('u'), $site['domain_id']);
				$app->tpl->setVar('proxy_may_edit', is_array($may_edit_site) ? 1 : 0);
				$app->tpl->setVar('apache_snippet', "ProxyPreserveHost On\nProxyPass /.well-known/acme-challenge !\nProxyPass / ".$proxy_url."\nProxyPassReverse / ".$proxy_url, true);
			}

			// Records with admin-only options may only be changed by the admin
			if(!$is_admin && $rec['admin_locked'] == 'y') {
				$app->tpl->setVar('locked_for_client', 1);
			}
		} else {
			$app->tpl->setVar('edit_disabled', 0);
		}

		// csrf token for the action buttons (container_action.php)
		$csrf = $app->auth->csrf_token_get('container_action');
		$app->tpl->setVar('action_csrf_id', $csrf['csrf_id']);
		$app->tpl->setVar('action_csrf_key', $csrf['csrf_key']);

		if($this->id == 0) $app->tpl->setVar('no_sites_hint', container_panel::no_sites_hint($app->tform->wordbook));
		parent::onShowEnd();
	}

	private function state_class($state) {
		switch($state) {
			case 'running': return 'success';
			case 'pending':
			case 'pulling':
			case 'created':
			case 'restarting': return 'warning';
			case 'disabled':
			case 'exited': return 'default';
			default: return 'danger';
		}
	}

	private function bytes($b) {
		$b = (float)$b;
		$u = array('B', 'KiB', 'MiB', 'GiB', 'TiB');
		$i = 0;
		while($b >= 1024 && $i < count($u) - 1) { $b /= 1024; $i++; }
		return number_format($b, $i > 0 ? 1 : 0, ',', '.').' '.$u[$i];
	}

	private function fmt_time($iso) {
		if($iso == '' || substr($iso, 0, 4) == '0001') return '-';
		$t = strtotime($iso);
		return $t ? date('d.m.Y H:i:s', $t) : '-';
	}

	function onSubmit() {
		global $app;

		$is_admin = $app->auth->is_admin();
		$errors = array();
		$lng = function($k) use ($app) { return $app->tform->lng($k); };
		container_spec::set_messages($app->tform->wordbook);

		$old = array();
		if($this->id > 0) {
			$old = $app->tform->getDataRecord($this->id);
			if(!is_array($old) || empty($old)) $app->error($app->tform->lng('error_no_view_permission'));
			// the website of a container can not be changed
			$this->dataRecord['parent_domain_id'] = $old['parent_domain_id'];
			if(!$is_admin && $old['admin_locked'] == 'y') {
				$app->tform->errorMessage .= $lng('admin_locked_error_txt').'<br />';
			}
		}

		// Limits (count) on insert
		if(!$is_admin && $this->id == 0) {
			if(!$app->tform->checkClientLimit('limit_container')) $app->tform->errorMessage .= $lng('limit_container_txt').'<br />';
			if(!$app->tform->checkResellerLimit('limit_container')) $app->tform->errorMessage .= 'Reseller: '.$lng('limit_container_txt').'<br />';
		}

		// Website: must exist and be readable for the user
		$site = $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ? AND type = 'vhost' AND ".$app->tform->getAuthSQL('r'), @$this->dataRecord['parent_domain_id']);
		if(!is_array($site) || $site['domain_id'] != @$this->dataRecord['parent_domain_id']) {
			$app->tform->errorMessage .= $lng('no_domain_perm').'<br />';
			parent::onSubmit();
			return;
		}
		$this->site = $site;

		// Server must have containers enabled
		$cfg = $app->db->queryOneRecord("SELECT * FROM container_server WHERE server_id = ? AND active = 'y'", $site['server_id']);
		if(!is_array($cfg)) {
			$app->tform->errorMessage .= $lng('server_not_enabled_txt').'<br />';
			parent::onSubmit();
			return;
		}
		$this->server_cfg = $cfg;

		$name = strtolower(trim((string)@$this->dataRecord['name']));
		$tmp = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM container_instance WHERE parent_domain_id = ? AND name = ? AND container_id != ?", $site['domain_id'], $name, $this->id);
		if($tmp['cnt'] > 0) $errors[] = $lng('name_error_unique');
		if($this->id > 0 && $old['name'] != $name) {
			// renaming changes the data directory, refuse it to not lose data
			$errors[] = $lng('name_error_rename');
		}

		$image = trim((string)@$this->dataRecord['image']);
		if($image != '' && !container_spec::valid_image($image)) $errors[] = $lng('image_error_invalid');

		// Registry
		$registry_id = intval(@$this->dataRecord['registry_id']);
		if($registry_id > 0) {
			$reg = $app->db->queryOneRecord("SELECT * FROM container_registry WHERE registry_id = ? AND ".$app->tform->getAuthSQL('r'), $registry_id);
			if(!is_array($reg)) {
				$errors[] = $lng('registry_error_perm');
			} elseif(container_spec::image_registry_host($image) !== strtolower($reg['registry_host'])) {
				$errors[] = sprintf($lng('registry_error_host'), $reg['registry_host']);
			}
		}
		$this->dataRecord['registry_id'] = $registry_id;

		$cmd = container_spec::parse_command(@$this->dataRecord['command']);
		foreach($cmd['errors'] as $e) $errors[] = $lng('command_txt').': '.$e;

		$env = container_spec::parse_env(@$this->dataRecord['env']);
		foreach($env['errors'] as $e) $errors[] = $lng('env_txt').': '.$e;

		$vol = container_spec::parse_volumes(@$this->dataRecord['volumes'], $is_admin);
		foreach($vol['errors'] as $e) $errors[] = $lng('volumes_txt').': '.$e;
		$has_absolute = false;
		foreach($vol['items'] as $v) if($v['absolute']) $has_absolute = true;

		// Ports: assign host ports from the server's range
		$ports = container_spec::parse_ports(@$this->dataRecord['ports']);
		foreach($ports['errors'] as $e) $errors[] = $lng('ports_txt').': '.$e;
		$port_map = '';
		if(empty($ports['errors'])) {
			$used = container_panel::used_ports($site['server_id'], $this->id, 0);
			$prev = $this->id > 0 ? container_spec::parse_port_map($old['port_map']) : array();
			$alloc = container_spec::allocate_ports($ports['items'], $prev, $used, $cfg['port_min'], $cfg['port_max']);
			foreach($alloc['errors'] as $e) $errors[] = $lng('ports_txt').': '.$e;
			$port_map = container_spec::format_port_map($alloc['items']);
		}

		// Proxy port must be one of the TCP container ports
		$proxy_port = intval(@$this->dataRecord['proxy_port']);
		if($proxy_port > 0) {
			$found = false;
			foreach($ports['items'] as $p) if($p['container'] == $proxy_port && $p['proto'] == 'tcp') $found = true;
			if(!$found) $errors[] = $lng('proxy_port_error_notmapped');
		}

		// Run as website user
		$run_as_site_user = (@$this->dataRecord['run_as_site_user'] == 'y') ? 'y' : 'n';
		if($run_as_site_user == 'n' && !$is_admin && $cfg['allow_image_user'] != 'y') {
			$errors[] = $lng('run_as_site_user_error');
		}

		// Resource limits of the client (per container)
		$mem = intval(@$this->dataRecord['memory_limit']);
		$cpu = intval(@$this->dataRecord['cpu_limit']);
		if(!$is_admin) {
			$client_group_id = $app->functions->intval($_SESSION['s']['user']['default_group']);
			$client = $app->db->queryOneRecord("SELECT client.limit_container_ram, client.limit_container_cpu FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", $client_group_id);
			if(is_array($client)) {
				if($client['limit_container_ram'] >= 0 && $mem > $client['limit_container_ram']) $errors[] = sprintf($lng('limit_container_ram_error'), intval($client['limit_container_ram']));
				if($client['limit_container_cpu'] >= 0 && $cpu > $client['limit_container_cpu']) $errors[] = sprintf($lng('limit_container_cpu_error'), intval($client['limit_container_cpu']));
			}
		}

		// Computed fields (never taken from the request)
		$this->dataRecord['name'] = $name;
		$this->dataRecord['server_id'] = $site['server_id'];
		$this->dataRecord['port_map'] = $port_map;
		$this->dataRecord['proxy_port'] = $proxy_port;
		$this->dataRecord['run_as_site_user'] = $run_as_site_user;
		if($is_admin) {
			$this->dataRecord['admin_locked'] = ($has_absolute || ($run_as_site_user == 'n' && $cfg['allow_image_user'] != 'y')) ? 'y' : 'n';
		} else {
			$this->dataRecord['admin_locked'] = 'n';
		}

		// parser messages may contain user input, the panel prints errorMessage as HTML
		foreach($errors as $e) $app->tform->errorMessage .= htmlspecialchars($e, ENT_QUOTES, 'UTF-8').'<br />';

		parent::onSubmit();
	}

	function onAfterInsert() {
		global $app;
		// The container belongs to the owner of the website (like cron jobs)
		$web = $app->db->queryOneRecord("SELECT sys_groupid, server_id FROM web_domain WHERE domain_id = ?", $this->dataRecord['parent_domain_id']);
		$app->db->query("UPDATE container_instance SET sys_groupid = ?, server_id = ? WHERE container_id = ?", $web['sys_groupid'], $web['server_id'], $this->id);
		$app->db->query("REPLACE INTO container_status (container_id, server_id, state, updated) VALUES (?, ?, 'pending', UNIX_TIMESTAMP())", $this->id, $web['server_id']);
	}

	function onAfterUpdate() {
		global $app;
		// host ports the container no longer has: take back a website redirect to them
		$now = array();
		foreach(container_spec::parse_port_map($this->dataRecord['port_map']) as $p) $now[] = intval($p['host']);
		$freed = array();
		foreach(container_spec::parse_port_map(isset($this->oldDataRecord['port_map']) ? $this->oldDataRecord['port_map'] : '') as $p) {
			if(!in_array(intval($p['host']), $now)) $freed[] = intval($p['host']);
		}
		container_panel::release_container_proxy($this->oldDataRecord['parent_domain_id'], $this->oldDataRecord['server_id'], $freed);
		$app->db->query("INSERT INTO container_status (container_id, server_id, state, updated) VALUES (?, ?, 'pending', UNIX_TIMESTAMP()) ON DUPLICATE KEY UPDATE state = IF(state = 'running' OR state = 'error' OR state = 'exited' OR state = 'missing', 'pending', state)", $this->id, $this->dataRecord['server_id']);
	}
}

$page = new page_action;
$page->onLoad();
