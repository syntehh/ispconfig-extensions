<?php
/**
 * ISPConfig extension "proxyhosts" - panel library
 *
 * Rights, owners, target policy, creating/updating proxy hosts (websites without PHP whose
 * nginx directives proxy to a target) and the reverse proxy locations of normal websites.
 * Everything goes through the sys_datalog like the core forms.
 */

require_once __DIR__.'/proxyhosts_conf.inc.php';

class proxyhosts_panel {

	const SNIPPET_NAME = proxyhosts_conf::SNIPPET_NAME;

	public $wb = array();

	public function __construct() {
		$this->load_lang();
	}

	// ------------------------------------------------------------------ basics

	public function load_lang() {
		global $app;
		$lng = isset($_SESSION['s']['language']) ? $app->functions->check_language($_SESSION['s']['language']) : 'en';
		$wb = array();
		$file = __DIR__.'/lang/'.$lng.'_proxyhosts.lng';
		if(!is_file($file)) $file = __DIR__.'/lang/en_proxyhosts.lng';
		include $file;
		$this->wb = $wb;
		return $wb;
	}

	public function t($key, $param = '') {
		$txt = isset($this->wb[$key]) ? $this->wb[$key] : $key;
		return $param !== '' ? str_replace('{p}', $param, $txt) : $txt;
	}

	/** Translates a list of validation errors array(key, param) into strings. */
	public function error_texts($errors) {
		$out = array();
		foreach($errors as $e) {
			$out[] = $this->t($e[0], isset($e[1]) ? (string)$e[1] : '');
		}
		return array_values(array_unique($out));
	}

	public function is_admin() {
		return isset($_SESSION['s']['user']['typ']) && $_SESSION['s']['user']['typ'] === 'admin';
	}

	public function is_reseller() {
		global $app;
		return !$this->is_admin() && $app->auth->has_clients($_SESSION['s']['user']['userid']);
	}

	public function user_id() {
		return (int)$_SESSION['s']['user']['userid'];
	}

	public function default_group() {
		return (int)$_SESSION['s']['user']['default_group'];
	}

	/** client_id of the logged in client/reseller (0 for admin). */
	public function own_client_id() {
		global $app;
		if($this->is_admin()) return 0;
		$rec = $app->db->queryOneRecord('SELECT client_id FROM sys_group WHERE groupid = ?', $this->default_group());
		return $rec ? (int)$rec['client_id'] : 0;
	}

	public function auth_sql($perm, $table = '') {
		global $app;
		$app->uses('tform');
		return $app->tform->getAuthSQL($perm, $table);
	}

	/** Per session token for the AJAX endpoint (sent as header X-Proxyhosts-Token). */
	public function token() {
		if(empty($_SESSION['proxyhosts_token']) || !is_string($_SESSION['proxyhosts_token'])) {
			$_SESSION['proxyhosts_token'] = bin2hex(random_bytes(24));
		}
		return $_SESSION['proxyhosts_token'];
	}

	public function check_token($token) {
		return is_string($token) && !empty($_SESSION['proxyhosts_token']) && hash_equals($_SESSION['proxyhosts_token'], $token);
	}

	public function sslimport_available() {
		return is_file(ISPC_WEB_PATH.'/sslimport/ajax.php');
	}

	// ------------------------------------------------------------------ owners and servers

	/** Client groups the user may assign (admin: all clients, reseller: himself and his clients). */
	public function client_groups() {
		global $app;
		if($this->is_admin()) {
			$rows = $app->db->queryAllRecords("SELECT g.groupid, g.name, c.company_name, c.contact_name, c.client_id FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.client_id > 0 ORDER BY c.company_name, c.contact_name, g.name");
		} elseif($this->is_reseller()) {
			$cid = $this->own_client_id();
			$rows = $app->db->queryAllRecords("SELECT g.groupid, g.name, c.company_name, c.contact_name, c.client_id FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE c.parent_client_id = ? OR c.client_id = ? ORDER BY c.company_name, c.contact_name, g.name", $cid, $cid);
		} else {
			return array();
		}
		$out = array();
		foreach((array)$rows as $r) {
			$label = trim($r['company_name']) !== '' ? $r['company_name'].' ('.$r['contact_name'].')' : ($r['contact_name'] !== '' ? $r['contact_name'] : $r['name']);
			$out[] = array('id' => (int)$r['groupid'], 'label' => $label);
		}
		return $out;
	}

	/** Web servers the user may use. */
	public function web_servers() {
		global $app;
		if($this->is_admin()) {
			$rows = $app->db->queryAllRecords("SELECT server_id, server_name FROM server WHERE web_server = 1 AND mirror_server_id = 0 ORDER BY server_name");
		} else {
			$client = $app->db->queryOneRecord("SELECT c.web_servers, c.default_webserver FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?", $this->default_group());
			$ids = array();
			if($client) {
				foreach(explode(',', (string)$client['web_servers']) as $id) if((int)$id > 0) $ids[] = (int)$id;
				if(empty($ids) && (int)$client['default_webserver'] > 0) $ids[] = (int)$client['default_webserver'];
			}
			if(empty($ids)) return array();
			$rows = $app->db->queryAllRecords("SELECT server_id, server_name FROM server WHERE web_server = 1 AND server_id IN ? ORDER BY server_name", $ids);
		}
		$out = array();
		foreach((array)$rows as $r) $out[] = array('id' => (int)$r['server_id'], 'label' => $r['server_name']);
		return $out;
	}

	public function server_allowed($server_id) {
		foreach($this->web_servers() as $s) if($s['id'] === (int)$server_id) return true;
		return false;
	}

	public function server_is_nginx($server_id) {
		global $app;
		$app->uses('getconf');
		$cfg = $app->getconf->get_server_config((int)$server_id, 'web');
		return isset($cfg['server_type']) && $cfg['server_type'] === 'nginx';
	}

	// ------------------------------------------------------------------ target policy

	public function server_settings($server_id) {
		global $app;
		$rec = $app->db->queryOneRecord('SELECT * FROM proxyhosts_server WHERE server_id = ?', (int)$server_id);
		if(!$rec) $rec = array('server_id' => (int)$server_id, 'client_allowlist' => '', 'allow_container_ports' => 'y');
		return $rec;
	}

	/**
	 * Host ports on the loopback interface that belong to containers of websites the user may read:
	 * containers and deployments of the extension "container", container apps and services of
	 * the extension "appinstaller". Only ports inside the port range of that extension count.
	 *
	 * Formats (written by the panels of these extensions, never free text of a client):
	 *   container_instance.port_map     one "<host port>:<container port>/<proto>" per line
	 *   container_deployment.port_map   one "PROXY_PORT=<host port>" / "PORT[2-5]=<host port>" per line
	 *   appinstaller_instance.port      first host port of the app
	 * Only the host side is taken. The container side (also container_instance.proxy_port) is a
	 * number the client chooses himself, it must never open a host port.
	 */
	public function owned_container_ports($server_id) {
		global $app;
		$ports = array();
		$sites = $app->db->queryAllRecords('SELECT domain_id FROM web_domain WHERE server_id = ? AND '.$this->auth_sql('r'), (int)$server_id);
		$site_ids = array();
		foreach((array)$sites as $s) $site_ids[] = (int)$s['domain_id'];
		if(empty($site_ids)) return $ports;
		$has_cols = function($tbl, $need) use ($app) {
			$found = $app->db->queryAllRecords('SHOW TABLES LIKE ?', $tbl);
			if(!is_array($found) || empty($found)) return false;
			$cols = array();
			foreach((array)$app->db->queryAllRecords('SHOW COLUMNS FROM ??', $tbl) as $c) $cols[] = $c['Field'];
			return !array_diff($need, $cols);
		};

		// extension "container"
		if($has_cols('container_server', array('server_id', 'port_min', 'port_max'))) {
			$srv = $app->db->queryOneRecord('SELECT port_min, port_max FROM container_server WHERE server_id = ?', (int)$server_id);
			$min = $srv ? (int)$srv['port_min'] : 0; $max = $srv ? (int)$srv['port_max'] : 0;
			if($min > 0 && $max >= $min) {
				foreach(array('container_instance', 'container_deployment') as $tbl) {
					if(!$has_cols($tbl, array('parent_domain_id', 'server_id', 'port_map'))) continue;
					$recs = $app->db->queryAllRecords('SELECT port_map FROM ?? WHERE parent_domain_id IN ? AND server_id = ?', $tbl, $site_ids, (int)$server_id);
					foreach((array)$recs as $rec) {
						foreach(preg_split('/\r\n|\r|\n/', (string)$rec['port_map']) as $line) {
							if(preg_match('/^([0-9]{1,5}):[0-9]{1,5}\/(?:tcp|udp)$/D', trim($line), $m) || preg_match('/^(?:PROXY_PORT|PORT[2-5]?)=([0-9]{1,5})$/D', trim($line), $m)) {
								$p = (int)$m[1];
								if($p >= $min && $p <= $max) $ports[$p] = $p;
							}
						}
					}
				}
			}
		}

		// extension "appinstaller"
		if($has_cols('appinstaller_server', array('server_id', 'port_from', 'port_to')) && $has_cols('appinstaller_instance', array('parent_domain_id', 'server_id', 'port'))) {
			$srv = $app->db->queryOneRecord('SELECT port_from, port_to FROM appinstaller_server WHERE server_id = ?', (int)$server_id);
			$min = $srv ? (int)$srv['port_from'] : 0; $max = $srv ? (int)$srv['port_to'] : 0;
			if($min > 0 && $max >= $min) {
				$recs = $app->db->queryAllRecords('SELECT port FROM appinstaller_instance WHERE parent_domain_id IN ? AND server_id = ? AND port > 0', $site_ids, (int)$server_id);
				foreach((array)$recs as $rec) {
					$p = (int)$rec['port'];
					if($p >= $min && $p <= $max) $ports[$p] = $p;
				}
			}
		}
		return array_values($ports);
	}

	public function policy($server_id) {
		$settings = $this->server_settings($server_id);
		$err = array();
		$policy = array(
			'allowlist' => proxyhosts_conf::parse_allowlist($settings['client_allowlist'], $err),
			'owned_local_ports' => ($settings['allow_container_ports'] === 'y') ? $this->owned_container_ports($server_id) : array(),
		);
		return $policy;
	}

	// ------------------------------------------------------------------ directive snippet for websites

	/** ID of the internal directive snippet of a website, created on first use. */
	public function snippet_id($domain_id, $create = true) {
		global $app;
		$domain_id = (int)$domain_id;
		if($domain_id < 1) return 0;
		$name = proxyhosts_conf::snippet_name($domain_id);
		$rec = $app->db->queryOneRecord("SELECT directive_snippets_id, snippet, active, customer_viewable FROM directive_snippets WHERE name = ? AND type = 'nginx'", $name);
		$content = proxyhosts_conf::snippet_content($domain_id);
		if($rec) {
			if($rec['snippet'] !== $content || $rec['active'] !== 'y' || $rec['customer_viewable'] !== 'y') {
				$app->db->datalogUpdate('directive_snippets', array('snippet' => $content, 'active' => 'y', 'customer_viewable' => 'y'), 'directive_snippets_id', $rec['directive_snippets_id']);
			}
			return (int)$rec['directive_snippets_id'];
		}
		if(!$create) return 0;
		$data = array(
			'sys_userid' => 1, 'sys_groupid' => 1, 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
			'name' => $name, 'type' => 'nginx', 'snippet' => $content,
			'customer_viewable' => 'y', 'required_php_snippets' => '', 'active' => 'y', 'master_directive_snippets_id' => 0,
		);
		$cols = array();
		foreach((array)$app->db->queryAllRecords('SHOW COLUMNS FROM directive_snippets') as $c) $cols[] = $c['Field'];
		foreach(array_keys($data) as $k) if(!in_array($k, $cols, true)) unset($data[$k]);
		if(in_array('update_sites', $cols, true)) $data['update_sites'] = 'n';
		return (int)$app->db->datalogInsert('directive_snippets', $data, 'directive_snippets_id');
	}

	/** Removes the internal directive snippet of a website (locations removed, website deleted). */
	public function snippet_remove($domain_id) {
		global $app;
		$rec = $app->db->queryOneRecord("SELECT directive_snippets_id FROM directive_snippets WHERE name = ? AND type = 'nginx'", proxyhosts_conf::snippet_name($domain_id));
		if($rec) $app->db->datalogDelete('directive_snippets', 'directive_snippets_id', $rec['directive_snippets_id']);
	}

	/** IDs of all internal directive snippets (never offered or kept as the main snippet of a website). */
	public function internal_snippet_ids() {
		global $app;
		$ids = array();
		$rows = $app->db->queryAllRecords("SELECT directive_snippets_id FROM directive_snippets WHERE type = 'nginx' AND (name = ? OR name LIKE ?)", proxyhosts_conf::SNIPPET_NAME, proxyhosts_conf::SNIPPET_NAME.' #%');
		foreach((array)$rows as $r) $ids[] = (int)$r['directive_snippets_id'];
		return $ids;
	}

	// ------------------------------------------------------------------ records

	public function host_by_domain($domain_id) {
		global $app;
		return $app->db->queryOneRecord('SELECT * FROM proxyhosts_host WHERE domain_id = ?', (int)$domain_id);
	}

	/** Website the user may read ($perm 'r') or change ('u'), or false. */
	public function website($domain_id, $perm = 'r') {
		global $app;
		return $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ? AND type = 'vhost' AND ".$this->auth_sql($perm), (int)$domain_id);
	}

	public function aliases_of($domain_id) {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT domain_id, domain FROM web_domain WHERE parent_domain_id = ? AND type = 'alias' ORDER BY domain_id", (int)$domain_id);
		return is_array($rows) ? $rows : array();
	}

	/** Data for the form (no password hashes). */
	public function host_view($domain_id) {
		global $app;
		$web = $this->website($domain_id, 'r');
		if(!$web) return false;
		$h = $this->host_by_domain($domain_id);
		if(!$h || $h['mode'] !== 'host') return false;
		$s = proxyhosts_conf::row_to_settings($h);
		$aliases = array();
		foreach($this->aliases_of($domain_id) as $a) $aliases[] = $app->functions->idn_decode($a['domain']);
		$users = array();
		foreach($s['auth_users'] as $u) $users[] = array('user' => $u['user'], 'password' => '', 'has_hash' => true);
		$can_edit = (bool)$this->website($domain_id, 'u') && ($this->is_admin() || $h['admin_locked'] !== 'y');
		return array(
			'id' => (int)$domain_id,
			'domains' => proxyhosts_conf::join_domains($app->functions->idn_decode($web['domain']), $web['subdomain'], $aliases),
			'server_id' => (int)$web['server_id'],
			'client_group_id' => (int)$web['sys_groupid'],
			'forward_scheme' => $s['forward_scheme'], 'forward_host' => $s['forward_host'], 'forward_port' => (int)$s['forward_port'],
			'websockets' => $s['websockets'], 'cache_assets' => $s['cache_assets'], 'block_exploits' => $s['block_exploits'],
			'ssl' => $web['ssl'], 'letsencrypt' => $web['ssl_letsencrypt'], 'force_https' => $web['rewrite_to_https'],
			'hsts' => $s['hsts'], 'hsts_subdomains' => $s['hsts_subdomains'], 'max_body_mb' => (int)$s['max_body_mb'],
			'locations' => $s['locations'],
			'auth_users' => $users, 'auth_realm' => $s['auth_realm'], 'pass_auth' => $s['pass_auth'],
			'access_rules' => $s['access_rules'], 'access_default' => $s['access_default'], 'satisfy' => $s['satisfy'],
			'advanced' => $this->is_admin() ? $s['advanced'] : '',
			'has_advanced' => trim((string)$s['advanced']) !== '',
			'active' => ($web['active'] === 'y' && $h['active'] === 'y') ? 'y' : 'n',
			'admin_locked' => $h['admin_locked'],
			'can_edit' => $can_edit,
			'has_cert' => trim((string)$web['ssl_cert']) !== '' ? 'y' : 'n',
			'snippet_set' => (int)$web['directive_snippets_id'] > 0,
		);
	}

	// ------------------------------------------------------------------ domains

	/** Domain names (punycode) already used by another website, alias or subdomain. */
	public function domain_conflicts($domains, $exclude_ids) {
		global $app;
		$conflicts = array();
		$exclude_ids = array_values(array_filter(array_map('intval', $exclude_ids)));
		foreach($domains as $d) {
			$plain = (substr($d, 0, 2) === '*.') ? substr($d, 2) : $d;
			// the same name as website/alias/subdomain, as www. of a website with subdomain www, or a website "www.x" when x is checked
			$sql = "SELECT domain_id FROM web_domain WHERE (domain = ? OR (subdomain = 'www' AND CONCAT('www.', domain) = ?) OR (? LIKE 'www.%' AND domain = SUBSTRING(?, 5) AND subdomain = 'www') OR (subdomain = 'www' AND domain = CONCAT('www.', ?)))";
			if(!empty($exclude_ids)) {
				// records of the proxy host itself (website and its aliases)
				$rec = $app->db->queryOneRecord($sql." AND domain_id NOT IN ? AND parent_domain_id NOT IN ?", $plain, $plain, $plain, $plain, $plain, $exclude_ids, $exclude_ids);
			} else {
				$rec = $app->db->queryOneRecord($sql, $plain, $plain, $plain, $plain, $plain);
			}
			if($rec) $conflicts[] = $d;
		}
		return $conflicts;
	}

	/** With the domain module enabled, every name must belong to a domain of the client (or the admin). */
	public function domain_module_check($domains, $owner_group) {
		global $app;
		$app->uses('getconf');
		$settings = $app->getconf->get_global_config('domains');
		if(!isset($settings['use_domain_module']) || $settings['use_domain_module'] !== 'y') return array();
		$bad = array();
		foreach($domains as $d) {
			$name = (substr($d, 0, 2) === '*.') ? substr($d, 2) : $d;
			$candidates = array();
			$parts = explode('.', $name);
			while(count($parts) >= 2) { $candidates[] = implode('.', $parts); array_shift($parts); }
			if($this->is_admin()) {
				$rec = $app->db->queryOneRecord('SELECT domain_id FROM domain WHERE domain IN ?', $candidates);
			} else {
				$groups = array_map('intval', explode(',', (string)$_SESSION['s']['user']['groups']));
				$rec = $app->db->queryOneRecord('SELECT domain_id FROM domain WHERE domain IN ? AND sys_groupid IN ?', $candidates, $groups);
			}
			if(!$rec) $bad[] = $d;
		}
		return $bad;
	}

	// ------------------------------------------------------------------ limits

	private function limit_form($table = 'web_domain', $idx = 'domain_id') {
		global $app;
		$app->uses('tform');
		$app->tform->formDef = array('db_table' => $table, 'db_table_idx' => $idx, 'auth' => 'yes');
	}

	/** Returns an error text or '' (website limit and alias limit of client and reseller). */
	public function check_limits($new_aliases) {
		global $app;
		if($this->is_admin()) return '';
		$this->limit_form();
		if(!$app->tform->checkClientLimit('limit_web_domain', "type = 'vhost'") || !$app->tform->checkResellerLimit('limit_web_domain', "type = 'vhost'")) {
			return $this->t('err_limit_web_domain');
		}
		if($new_aliases > 0) {
			$err = $this->check_alias_limit($new_aliases);
			if($err !== '') return $err;
		}
		return '';
	}

	public function check_alias_limit($count) {
		global $app;
		if($this->is_admin() || $count < 1) return '';
		$client = $app->db->queryOneRecord('SELECT c.limit_web_aliasdomain AS lim, c.parent_client_id FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', $this->default_group());
		if($client && (int)$client['lim'] >= 0) {
			$used = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM web_domain WHERE type = 'alias' AND ".$this->auth_sql('u'));
			if((int)$used['n'] + $count > (int)$client['lim']) return $this->t('err_limit_web_aliasdomain');
		}
		$this->limit_form();
		if(!$app->tform->checkResellerLimit('limit_web_aliasdomain', "type = 'alias'")) return $this->t('err_limit_web_aliasdomain');
		return '';
	}

	/** Quota for the new website: -1 if the client has no quota limit, otherwise 10 MB (checked). */
	private function quota_for_owner($owner_group, &$error) {
		global $app;
		$error = '';
		if($this->is_admin()) return -1;
		$client = $app->db->queryOneRecord('SELECT c.limit_web_quota FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', $this->default_group());
		if(!$client || (int)$client['limit_web_quota'] < 0) return -1;
		$used = $app->db->queryOneRecord("SELECT SUM(hd_quota) AS q FROM web_domain WHERE type = 'vhost' AND hd_quota > 0 AND ".$this->auth_sql('u'));
		if((int)$used['q'] + 10 > (int)$client['limit_web_quota']) {
			$error = $this->t('err_limit_web_quota');
			return 0;
		}
		return 10;
	}

	// ------------------------------------------------------------------ save proxy host

	/**
	 * Creates or updates a proxy host. $in: decoded JSON of the form.
	 * Returns array('ok' => bool, 'errors' => array of texts, 'id' => domain_id).
	 */
	public function save_host($in) {
		global $app, $conf;
		$id = isset($in['id']) ? (int)$in['id'] : 0;
		$errors = array();
		$is_admin = $this->is_admin();

		$old_web = null; $old_host = null;
		if($id > 0) {
			$old_web = $this->website($id, 'u');
			$old_host = $this->host_by_domain($id);
			if(!$old_web || !$old_host || $old_host['mode'] !== 'host') return $this->fail(array($this->t('err_no_permission')));
			if(!$is_admin && $old_host['admin_locked'] === 'y') return $this->fail(array($this->t('err_admin_locked')));
			$server_id = (int)$old_web['server_id'];
		} else {
			$server_id = isset($in['server_id']) ? (int)$in['server_id'] : 0;
			$servers = $this->web_servers();
			if($server_id < 1 && count($servers) === 1) $server_id = $servers[0]['id'];
			if(!$this->server_allowed($server_id)) return $this->fail(array($this->t('err_server')));
		}
		if(!$this->server_is_nginx($server_id)) return $this->fail(array($this->t('err_not_nginx')));

		// owner
		if($id > 0) {
			$owner_group = (int)$old_web['sys_groupid'];
		} elseif($is_admin || $this->is_reseller()) {
			$owner_group = isset($in['client_group_id']) ? (int)$in['client_group_id'] : 0;
			$ok = false;
			foreach($this->client_groups() as $g) if($g['id'] === $owner_group) $ok = true;
			if(!$ok) return $this->fail(array($this->t('err_client')));
		} else {
			$owner_group = $this->default_group();
		}

		// domains
		$domain_input = isset($in['domains']) && is_array($in['domains']) ? $in['domains'] : array();
		$encoded = array();
		foreach($domain_input as $d) {
			if(!is_string($d)) continue;
			$d = trim($d);
			if($d === '') continue;
			$wild = (substr($d, 0, 2) === '*.');
			$enc = $app->functions->idn_encode($wild ? substr($d, 2) : $d);
			$encoded[] = ($wild ? '*.' : '').strtolower($enc);
		}
		$split = proxyhosts_conf::split_domains($encoded);
		$errors = array_merge($errors, $this->error_texts($split['errors']));
		if(!empty($split['errors'])) return $this->fail($errors);
		if($id > 0 && $split['domain'] !== $old_web['domain']) {
			return $this->fail(array($this->t('err_main_domain_fixed', $app->functions->idn_decode($old_web['domain']))));
		}
		$exclude = ($id > 0) ? array($id) : array();
		$check = array_merge(array($split['domain']), $split['aliases']);
		if($split['subdomain'] === 'www') $check[] = 'www.'.$split['domain'];
		$conf_list = $this->domain_conflicts($check, $exclude);
		if(!empty($conf_list)) {
			$names = array();
			foreach($conf_list as $c) $names[] = $app->functions->idn_decode($c);
			return $this->fail(array($this->t('err_domain_used', implode(', ', $names))));
		}
		$bad = $this->domain_module_check($check, $owner_group);
		if(!empty($bad)) return $this->fail(array($this->t('err_domain_module', implode(', ', $bad))));

		// settings
		$existing_users = array();
		if($old_host) {
			foreach(proxyhosts_conf::json_list($old_host['auth_users']) as $u) if(isset($u['user'], $u['hash'])) $existing_users[$u['user']] = $u['hash'];
		}
		if(!$is_admin) {
			// clients never send advanced directives; keep the admin's directives unchanged (locked records are rejected above)
			$in['advanced'] = '';
		}
		$policy = $this->policy($server_id);
		list($clean, $verrors) = proxyhosts_conf::validate_settings($in, 'host', array(
			'is_admin' => $is_admin,
			'policy' => $policy,
			'existing_users' => $existing_users,
		));
		if(!empty($verrors)) return $this->fail($this->error_texts($verrors));
		// The admin may use targets a client could not use, and advanced directives.
		// Such a record is locked for the client (view only), like admin_locked in the container extension.
		$admin_locked = 'n';
		if($is_admin) {
			$lock = trim($clean['advanced']) !== '';
			if(!$lock) {
				list($tmp, $client_errors) = proxyhosts_conf::validate_settings(array_merge($in, array('advanced' => '')), 'host', array('is_admin' => false, 'policy' => $policy, 'existing_users' => $existing_users, 'hash_password' => function($pw) { return '$2y$10$'.str_repeat('a', 53); }));
				foreach($client_errors as $e) if(in_array($e[0], array('err_target_not_allowed', 'err_target_unresolvable', 'err_target_name_not_allowed'), true)) $lock = true;
			}
			$admin_locked = $lock ? 'y' : 'n';
		}

		// SSL
		$yn = function($v) { return ($v === true || $v === 'y' || $v === '1' || $v === 1 || $v === 'on') ? 'y' : 'n'; };
		$ssl_le = $yn(isset($in['letsencrypt']) ? $in['letsencrypt'] : 'n');
		$ssl = $yn(isset($in['ssl']) ? $in['ssl'] : 'n');
		if($ssl_le === 'y') $ssl = 'y';
		$force_https = ($ssl === 'y') ? $yn(isset($in['force_https']) ? $in['force_https'] : 'n') : 'n';
		if($ssl !== 'y') { $clean['hsts'] = 'n'; $clean['hsts_subdomains'] = 'n'; }
		if($ssl_le === 'y' && !$is_admin) {
			$lim = $app->db->queryOneRecord('SELECT c.limit_ssl, c.limit_ssl_letsencrypt FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', $this->default_group());
			if($lim && ($lim['limit_ssl_letsencrypt'] !== 'y')) return $this->fail(array($this->t('err_no_letsencrypt')));
		}
		if($ssl === 'y' && !$is_admin) {
			$lim = $app->db->queryOneRecord('SELECT c.limit_ssl FROM sys_group g INNER JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', $this->default_group());
			if($lim && $lim['limit_ssl'] !== 'y' && $ssl_le !== 'y') return $this->fail(array($this->t('err_no_ssl')));
		}
		if($ssl_le === 'y' && $split['subdomain'] === '*') {
			$errors[] = $this->t('warn_wildcard_le');
		}
		$active = $yn(isset($in['active']) ? $in['active'] : 'y');

		// limits
		$old_aliases = array();
		if($id > 0) foreach($this->aliases_of($id) as $a) $old_aliases[$a['domain']] = (int)$a['domain_id'];
		$new_aliases = array_values(array_diff($split['aliases'], array_keys($old_aliases)));
		$removed_aliases = array_diff_key($old_aliases, array_flip($split['aliases']));
		if($id === 0) {
			$lim = $this->check_limits(count($new_aliases));
			if($lim !== '') return $this->fail(array($lim));
		} else {
			$lim = $this->check_alias_limit(count($new_aliases));
			if($lim !== '') return $this->fail(array($lim));
		}

		$host_row = array(
			'forward_scheme' => $clean['forward_scheme'], 'forward_host' => $clean['forward_host'], 'forward_port' => $clean['forward_port'],
			'websockets' => $clean['websockets'], 'cache_assets' => $clean['cache_assets'], 'block_exploits' => $clean['block_exploits'],
			'hsts' => $clean['hsts'], 'hsts_subdomains' => $clean['hsts_subdomains'], 'max_body_mb' => $clean['max_body_mb'],
			'locations' => proxyhosts_conf::to_json($clean['locations']),
			'auth_realm' => $clean['auth_realm'], 'auth_users' => proxyhosts_conf::to_json($clean['auth_users']), 'pass_auth' => $clean['pass_auth'],
			'access_rules' => proxyhosts_conf::to_json($clean['access_rules']), 'access_default' => $clean['access_default'], 'satisfy' => $clean['satisfy'],
			'advanced' => $clean['advanced'],
			'admin_locked' => $is_admin ? $admin_locked : ($old_host ? $old_host['admin_locked'] : 'n'),
			'active' => $active,
		);

		if($id === 0) {
			$qerr = '';
			$quota = $this->quota_for_owner($owner_group, $qerr);
			if($qerr !== '') return $this->fail(array($qerr));
			$id = $this->create_website($server_id, $owner_group, $split['domain'], $split['subdomain'], $ssl, $ssl_le, $force_https, $active, $quota);
			if($id < 1) return $this->fail(array($this->t('err_create_website')));
			$web = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $id);
			$host_row = array_merge($host_row, array(
				'sys_userid' => (int)$web['sys_userid'], 'sys_groupid' => (int)$web['sys_groupid'],
				'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
				'server_id' => $server_id, 'domain_id' => $id, 'mode' => 'host',
			));
			// proxy host first (htpasswd on the server), then the website, then the aliases
			$app->db->datalogInsert('proxyhosts_host', $host_row, 'host_id');
			$settings = proxyhosts_conf::row_to_settings($host_row);
			$directives = proxyhosts_conf::host_directives($settings, $id, $ssl === 'y');
			$app->db->query('UPDATE web_domain SET nginx_directives = ? WHERE domain_id = ?', $directives, $id);
			$new_rec = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $id);
			$app->db->datalogSave('web_domain', 'INSERT', 'domain_id', $id, array(), $new_rec);
			foreach($new_aliases as $alias) {
				if($this->create_alias($id, $alias) < 1) $errors[] = $this->t('err_create_alias', $app->functions->idn_decode($alias));
			}
		} else {
			$app->db->datalogUpdate('proxyhosts_host', $host_row, 'host_id', $old_host['host_id']);
			$settings = proxyhosts_conf::row_to_settings(array_merge($old_host, $host_row));
			$directives = proxyhosts_conf::host_directives($settings, $id, $ssl === 'y');
			$web_update = array(
				'subdomain' => $split['subdomain'],
				'ssl' => $ssl, 'ssl_letsencrypt' => $ssl_le, 'rewrite_to_https' => $force_https,
				'active' => $active,
				'nginx_directives' => $directives,
				'directive_snippets_id' => 0,
				'redirect_type' => '', 'redirect_path' => '',
				'php' => 'no', 'cgi' => 'n', 'ssi' => 'n', 'perl' => 'n', 'ruby' => 'n', 'python' => 'n', 'errordocs' => 0,
			);
			$app->db->datalogUpdate('web_domain', $web_update, 'domain_id', $id);
			foreach($removed_aliases as $alias_domain => $alias_id) {
				$app->db->datalogDelete('web_domain', 'domain_id', $alias_id);
			}
			foreach($new_aliases as $alias) {
				if($this->create_alias($id, $alias) < 1) $errors[] = $this->t('err_create_alias', $app->functions->idn_decode($alias));
			}
		}
		return array('ok' => true, 'errors' => array(), 'warnings' => $errors, 'id' => $id);
	}

	/** nginx directives the form would produce (admin, "Erweitert" -> Vorschau). Nothing is saved. */
	public function preview_host($in) {
		$id = isset($in['id']) ? (int)$in['id'] : 0;
		$server_id = isset($in['server_id']) ? (int)$in['server_id'] : 0;
		if($id > 0) {
			$web = $this->website($id, 'r');
			if(!$web) return $this->fail(array($this->t('err_no_permission')));
			$server_id = (int)$web['server_id'];
		}
		$existing = array();
		$h = ($id > 0) ? $this->host_by_domain($id) : null;
		if($h) foreach(proxyhosts_conf::json_list($h['auth_users']) as $u) if(isset($u['user'], $u['hash'])) $existing[$u['user']] = $u['hash'];
		list($clean, $errors) = proxyhosts_conf::validate_settings($in, 'host', array(
			'is_admin' => true, 'policy' => $this->policy($server_id), 'existing_users' => $existing,
			'hash_password' => function($pw) { return '$2y$10$'.str_repeat('x', 53); },
		));
		if(!empty($errors)) return $this->fail($this->error_texts($errors));
		$ssl = (isset($in['ssl']) && $in['ssl'] === 'y') || (isset($in['letsencrypt']) && $in['letsencrypt'] === 'y');
		return array('ok' => true, 'errors' => array(), 'directives' => proxyhosts_conf::host_directives($clean, $id, $ssl));
	}

	/** Admin settings per server: allow list for client targets, container ports. */
	public function save_settings($in) {
		global $app;
		$errors = array();
		$servers = isset($in['servers']) && is_array($in['servers']) ? $in['servers'] : array();
		$valid = array();
		foreach($this->web_servers() as $s) $valid[$s['id']] = true;
		foreach($servers as $s) {
			$sid = isset($s['server_id']) ? (int)$s['server_id'] : 0;
			if(!isset($valid[$sid])) continue;
			$text = isset($s['client_allowlist']) ? str_replace(array("\r\n", "\r"), "\n", (string)$s['client_allowlist']) : '';
			if(strlen($text) > 20000) { $errors[] = $this->t('err_allowlist_long'); continue; }
			$bad = array();
			proxyhosts_conf::parse_allowlist($text, $bad);
			if(!empty($bad)) { $errors[] = $this->t('err_allowlist_line', implode(', ', $bad)); continue; }
			$container = (isset($s['allow_container_ports']) && $s['allow_container_ports'] === 'y') ? 'y' : 'n';
			$rec = $app->db->queryOneRecord('SELECT proxyhosts_server_id FROM proxyhosts_server WHERE server_id = ?', $sid);
			if($rec) {
				$app->db->query('UPDATE proxyhosts_server SET client_allowlist = ?, allow_container_ports = ? WHERE proxyhosts_server_id = ?', trim($text), $container, $rec['proxyhosts_server_id']);
			} else {
				$app->db->query('INSERT INTO proxyhosts_server (server_id, client_allowlist, allow_container_ports) VALUES (?, ?, ?)', $sid, trim($text), $container);
			}
		}
		if(!empty($errors)) return $this->fail($errors);
		return array('ok' => true, 'errors' => array());
	}

	private function fail($errors) {
		return array('ok' => false, 'errors' => array_values($errors), 'id' => 0);
	}

	private function id_hash($id, $levels) {
		$hash = '' . $id % 10;
		$id /= 10;
		$levels--;
		while($levels > 0) {
			$hash .= '/' . $id % 10;
			$id /= 10;
			$levels--;
		}
		return $hash;
	}

	/**
	 * Creates the website of a proxy host the same way as the core form (web_vhost_domain_edit +
	 * sites_web_vhost_domain_plugin): row, document root, system user/group, owner, one datalog insert.
	 * The datalog insert is written by the caller after the nginx directives are known.
	 */
	private function create_website($server_id, $owner_group, $domain, $subdomain, $ssl, $ssl_le, $force_https, $active, $quota) {
		global $app;
		$app->uses('getconf');
		$web_config = $app->getconf->get_server_config($server_id, 'web');
		$server_config = $app->getconf->get_server_config($server_id, 'server');
		$log_retention = (isset($server_config['log_retention']) && (int)$server_config['log_retention'] > 0) ? (int)$server_config['log_retention'] : 10;
		$owner = $app->db->queryOneRecord('SELECT g.client_id, u.userid FROM sys_group g LEFT JOIN sys_user u ON u.default_group = g.groupid WHERE g.groupid = ?', $owner_group);
		if(!$owner) return 0;
		$client_id = (int)$owner['client_id'];

		$rec = array(
			'sys_userid' => $this->user_id(), 'sys_groupid' => $this->default_group(),
			'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
			'server_id' => $server_id, 'ip_address' => '*', 'ipv6_address' => '',
			'domain' => $domain, 'type' => 'vhost', 'parent_domain_id' => 0, 'vhost_type' => 'name',
			'document_root' => '-', 'web_folder' => '', 'system_user' => '-', 'system_group' => '-',
			'hd_quota' => $quota, 'traffic_quota' => -1,
			'cgi' => 'n', 'ssi' => 'n', 'suexec' => 'y', 'errordocs' => 0, 'is_subdomainwww' => 1, 'subdomain' => $subdomain,
			'php' => 'no', 'ruby' => 'n', 'python' => 'n', 'perl' => 'n',
			'redirect_type' => '', 'redirect_path' => '', 'seo_redirect' => '', 'rewrite_to_https' => $force_https,
			'ssl' => $ssl, 'ssl_letsencrypt' => $ssl_le, 'ssl_letsencrypt_exclude' => 'n',
			'stats_type' => '', 'stats_password' => '',
			'allow_override' => isset($web_config['htaccess_allow_override']) ? $web_config['htaccess_allow_override'] : 'All',
			'apache_directives' => '', 'nginx_directives' => '', 'proxy_directives' => '', 'rewrite_rules' => '',
			'php_fpm_use_socket' => 'y', 'php_fpm_chroot' => 'n', 'pm' => 'ondemand',
			'pm_max_children' => 10, 'pm_start_servers' => 2, 'pm_min_spare_servers' => 1, 'pm_max_spare_servers' => 5,
			'pm_process_idle_timeout' => 10, 'pm_max_requests' => 0,
			'custom_php_ini' => '', 'backup_interval' => 'none', 'backup_copies' => 1, 'backup_excludes' => '',
			'active' => $active, 'added_date' => date('Y-m-d'), 'added_by' => (string)$_SESSION['s']['user']['username'],
			'directive_snippets_id' => 0, 'enable_pagespeed' => 'n', 'http_port' => 80, 'https_port' => 443,
			'folder_directive_snippets' => '', 'log_retention' => $log_retention, 'proxy_protocol' => 'n', 'server_php_id' => 0,
			'disable_symlinknotowner' => 'n',
		);
		$cols = array();
		foreach((array)$app->db->queryAllRecords('SHOW COLUMNS FROM web_domain') as $c) $cols[] = $c['Field'];
		foreach(array_keys($rec) as $k) if(!in_array($k, $cols, true)) unset($rec[$k]);
		$keys = array(); $vals = array();
		foreach($rec as $k => $v) { $keys[] = '??'; $vals[] = '?'; }
		$params = array_merge(array_keys($rec), array_values($rec));
		$app->db->query('INSERT INTO web_domain ('.implode(',', $keys).') VALUES ('.implode(',', $vals).')', true, $params);
		$id = (int)$app->db->insertID();
		if($id < 1) return 0;

		// document root, system user/group (web_vhost_domain_edit::onAfterInsert)
		$document_root = str_replace('[website_id]', $id, $web_config['website_path']);
		for($i = 1; $i <= 4; $i++) $document_root = str_replace('[website_idhash_'.$i.']', $this->id_hash($id, $i), $document_root);
		$document_root = str_replace('[client_id]', $client_id, $document_root);
		for($i = 1; $i <= 4; $i++) $document_root = str_replace('[client_idhash_'.$i.']', $this->id_hash($client_id, $i), $document_root);
		$php_open_basedir = str_replace('[website_path]', $document_root, $web_config['php_open_basedir']);
		$php_open_basedir = str_replace('[website_domain]', $domain, $php_open_basedir);
		$app->db->query('UPDATE web_domain SET system_user = ?, system_group = ?, document_root = ?, php_open_basedir = ? WHERE domain_id = ?',
			'web'.$id, 'client'.$client_id, $document_root, $php_open_basedir, $id);

		// owner (web_vhost_domain_edit::onAfterInsert)
		if($this->is_admin()) {
			$app->uses('getconf');
			$global_config = $app->getconf->get_global_config('sites');
			if(isset($global_config['client_protection']) && $global_config['client_protection'] === 'y') {
				$app->db->query("UPDATE web_domain SET sys_groupid = ?, sys_perm_group = 'ru' WHERE domain_id = ?", $owner_group, $id);
			} else {
				$sysuser_id = ($owner['userid'] > 0) ? (int)$owner['userid'] : 1;
				$app->db->query("UPDATE web_domain SET sys_userid = ?, sys_groupid = ?, sys_perm_group = 'riud' WHERE domain_id = ?", $sysuser_id, $owner_group, $id);
			}
		} elseif($this->is_reseller()) {
			$app->db->query("UPDATE web_domain SET sys_groupid = ?, sys_perm_group = 'riud' WHERE domain_id = ?", $owner_group, $id);
		}
		return $id;
	}

	private function create_alias($parent_id, $alias) {
		global $app;
		$parent = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', (int)$parent_id);
		if(!$parent) return 0;
		$rec = array(
			'sys_userid' => (int)$parent['sys_userid'], 'sys_groupid' => (int)$parent['sys_groupid'],
			'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
			'server_id' => (int)$parent['server_id'], 'ip_address' => (string)$parent['ip_address'], 'ipv6_address' => (string)$parent['ipv6_address'],
			'domain' => $alias, 'type' => 'alias', 'parent_domain_id' => (int)$parent_id, 'vhost_type' => '',
			'subdomain' => 'none', 'redirect_type' => '', 'redirect_path' => '', 'seo_redirect' => '',
			'active' => 'y', 'ssl_letsencrypt_exclude' => 'n',
			'cgi' => 'n', 'ssi' => 'n', 'php' => 'no', 'errordocs' => 0, 'hd_quota' => 0, 'traffic_quota' => -1,
		);
		$cols = array();
		foreach((array)$app->db->queryAllRecords('SHOW COLUMNS FROM web_domain') as $c) $cols[] = $c['Field'];
		foreach(array_keys($rec) as $k) if(!in_array($k, $cols, true)) unset($rec[$k]);
		$dup = $app->db->queryOneRecord('SELECT domain_id FROM web_domain WHERE server_id = ? AND ip_address = ? AND domain = ?', $rec['server_id'], $rec['ip_address'], $alias);
		if($dup) return 0;
		return (int)$app->db->datalogInsert('web_domain', $rec, 'domain_id');
	}

	/**
	 * Regenerates the nginx directives of a proxy host from its stored settings, e.g. after the
	 * website was changed in the core form (SSL switched on: HSTS becomes possible).
	 */
	public function sync_host_directives($domain_id) {
		global $app;
		$h = $this->host_by_domain($domain_id);
		if(!$h || $h['mode'] !== 'host') return;
		$web = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', (int)$domain_id);
		if(!$web) return;
		$directives = proxyhosts_conf::host_directives(proxyhosts_conf::row_to_settings($h), (int)$domain_id, $web['ssl'] === 'y');
		$update = array();
		if((string)$web['nginx_directives'] !== $directives) $update['nginx_directives'] = $directives;
		if((int)$web['directive_snippets_id'] !== 0) $update['directive_snippets_id'] = 0;
		if((string)$web['redirect_type'] !== '') { $update['redirect_type'] = ''; $update['redirect_path'] = ''; }
		if(!empty($update)) $app->db->datalogUpdate('web_domain', $update, 'domain_id', (int)$domain_id);
	}

	// ------------------------------------------------------------------ locations of normal websites

	public function site_view($domain_id) {
		$web = $this->website($domain_id, 'r');
		if(!$web) return false;
		$h = $this->host_by_domain($domain_id);
		if($h && $h['mode'] === 'host') return false;
		$locations = $h ? proxyhosts_conf::json_list($h['locations']) : array();
		$can_edit = (bool)$this->website($domain_id, 'u') && (!$h || $this->is_admin() || $h['admin_locked'] !== 'y');
		return array(
			'id' => (int)$domain_id,
			'locations' => $locations,
			'active' => $h ? $h['active'] : 'y',
			'can_edit' => $can_edit,
			'admin_locked' => $h ? $h['admin_locked'] : 'n',
			'nginx' => $this->server_is_nginx($web['server_id']),
			'snippet_set' => (int)$web['directive_snippets_id'] > 0,
		);
	}

	public function save_site($in) {
		global $app;
		$id = isset($in['id']) ? (int)$in['id'] : 0;
		$web = $this->website($id, 'u');
		if(!$web) return $this->fail(array($this->t('err_no_permission')));
		if(!$this->server_is_nginx($web['server_id'])) return $this->fail(array($this->t('err_not_nginx')));
		$h = $this->host_by_domain($id);
		if($h && $h['mode'] === 'host') return $this->fail(array($this->t('err_is_proxy_host')));
		$is_admin = $this->is_admin();
		if($h && !$is_admin && $h['admin_locked'] === 'y') return $this->fail(array($this->t('err_admin_locked')));
		$policy = $this->policy($web['server_id']);
		list($clean, $errors) = proxyhosts_conf::validate_settings(array('locations' => isset($in['locations']) ? $in['locations'] : array()), 'site', array('is_admin' => $is_admin, 'policy' => $policy));
		if(!empty($errors)) return $this->fail($this->error_texts($errors));
		$admin_locked = 'n';
		if($is_admin) {
			list($tmp, $cerr) = proxyhosts_conf::validate_settings(array('locations' => isset($in['locations']) ? $in['locations'] : array()), 'site', array('is_admin' => false, 'policy' => $policy));
			$admin_locked = empty($cerr) ? 'n' : 'y';
		} elseif($h) {
			$admin_locked = $h['admin_locked'];
		}
		$active = (isset($in['active']) && $in['active'] === 'n') ? 'n' : 'y';
		$enable = !empty($clean['locations']) && $active === 'y';

		if(empty($clean['locations'])) {
			if($h) $app->db->datalogDelete('proxyhosts_host', 'host_id', $h['host_id']);
		} else {
			$row = array('locations' => proxyhosts_conf::to_json($clean['locations']), 'active' => $active, 'admin_locked' => $admin_locked);
			if($h) {
				$app->db->datalogUpdate('proxyhosts_host', $row, 'host_id', $h['host_id']);
			} else {
				$row = array_merge($row, array(
					'sys_userid' => (int)$web['sys_userid'], 'sys_groupid' => (int)$web['sys_groupid'],
					'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
					'server_id' => (int)$web['server_id'], 'domain_id' => $id, 'mode' => 'site',
					'auth_users' => '[]', 'access_rules' => '[]', 'advanced' => '',
				));
				$app->db->datalogInsert('proxyhosts_host', $row, 'host_id');
			}
		}
		// folder directive snippet line (include of the generated file); also works next to a directive snippet
		$snippet_id = $enable ? $this->snippet_id($id, true) : 0;
		$folder = proxyhosts_conf::folder_snippets_set((string)$web['folder_directive_snippets'], $snippet_id, $enable);
		if($folder !== (string)$web['folder_directive_snippets']) {
			$app->db->datalogUpdate('web_domain', array('folder_directive_snippets' => $folder), 'domain_id', $id);
		}
		if(empty($clean['locations'])) $this->snippet_remove($id);
		return array('ok' => true, 'errors' => array(), 'id' => $id);
	}

	/** Called after the core form saved a website: keep the folder snippet line in place. */
	public function sync_site_snippet($domain_id) {
		global $app;
		$h = $this->host_by_domain($domain_id);
		if(!$h || $h['mode'] !== 'site') return;
		$web = $app->db->queryOneRecord('SELECT folder_directive_snippets FROM web_domain WHERE domain_id = ?', (int)$domain_id);
		if(!$web) return;
		$enable = ($h['active'] === 'y' && proxyhosts_conf::json_list($h['locations']));
		$snippet_id = $enable ? $this->snippet_id($domain_id, true) : 0;
		$folder = proxyhosts_conf::folder_snippets_set((string)$web['folder_directive_snippets'], $snippet_id, $enable);
		if($folder !== (string)$web['folder_directive_snippets']) {
			$app->db->datalogUpdate('web_domain', array('folder_directive_snippets' => $folder), 'domain_id', (int)$domain_id);
		}
	}

	// ------------------------------------------------------------------ list

	public function list_hosts() {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT w.domain_id, w.domain, w.subdomain, w.active, w.ssl, w.ssl_letsencrypt, w.server_id, w.sys_groupid, h.forward_scheme, h.forward_host, h.forward_port, h.locations, h.auth_users, h.access_rules, h.access_default, h.active AS host_active, h.admin_locked, s.server_name FROM proxyhosts_host h INNER JOIN web_domain w ON w.domain_id = h.domain_id LEFT JOIN server s ON s.server_id = w.server_id WHERE h.mode = 'host' AND ".$this->auth_sql('r', 'w')." ORDER BY w.domain");
		$out = array();
		$status = $this->status_map();
		$clients = array();
		if($this->is_admin() || $this->is_reseller()) {
			foreach($this->client_groups() as $g) $clients[$g['id']] = $g['label'];
		}
		foreach((array)$rows as $r) {
			$aliases = array();
			foreach($this->aliases_of($r['domain_id']) as $a) $aliases[] = $app->functions->idn_decode($a['domain']);
			$domains = proxyhosts_conf::join_domains($app->functions->idn_decode($r['domain']), $r['subdomain'], $aliases);
			$st = isset($status[(int)$r['domain_id']]) ? $status[(int)$r['domain_id']] : null;
			$access = array();
			if(proxyhosts_conf::json_list($r['auth_users'])) $access[] = 'auth';
			if(proxyhosts_conf::json_list($r['access_rules']) || $r['access_default'] === 'deny') $access[] = 'ip';
			$out[] = array(
				'id' => (int)$r['domain_id'],
				'domains' => $domains,
				'target' => $r['forward_scheme'].'://'.proxyhosts_conf::url_host($r['forward_host']).':'.(int)$r['forward_port'],
				'locations' => count(proxyhosts_conf::json_list($r['locations'])),
				'ssl' => $r['ssl'], 'letsencrypt' => $r['ssl_letsencrypt'],
				'active' => ($r['active'] === 'y' && $r['host_active'] === 'y') ? 'y' : 'n',
				'server' => (string)$r['server_name'],
				'client' => isset($clients[(int)$r['sys_groupid']]) ? $clients[(int)$r['sys_groupid']] : '',
				'access' => $access,
				'admin_locked' => $r['admin_locked'],
				'status' => $st,
			);
		}
		return $out;
	}

	public function status_map($ids = null) {
		global $app;
		$sql = 'SELECT * FROM proxyhosts_status';
		$rows = $app->db->queryAllRecords($sql);
		$out = array();
		foreach((array)$rows as $r) {
			$out[(int)$r['domain_id']] = array(
				'state' => $r['state'], 'code' => (int)$r['http_code'], 'ms' => (int)$r['latency_ms'], 'message' => $r['message'],
				'locations' => json_decode((string)$r['locations_state'], true) ?: array(),
				'ssl_expires' => (int)$r['ssl_expires'], 'ssl_issuer' => $r['ssl_issuer'],
				'config_error' => (string)$r['config_error'], 'checked_at' => (int)$r['checked_at'],
			);
		}
		return $out;
	}

	/** Proxy host ids among the websites the user can read (badge in the website list). */
	public function proxy_ids() {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT h.domain_id, h.mode FROM proxyhosts_host h INNER JOIN web_domain w ON w.domain_id = h.domain_id WHERE ".$this->auth_sql('r', 'w'));
		$hosts = array(); $sites = array();
		foreach((array)$rows as $r) {
			if($r['mode'] === 'host') $hosts[] = (int)$r['domain_id']; else $sites[] = (int)$r['domain_id'];
		}
		return array('hosts' => $hosts, 'sites' => $sites, 'snippets' => $this->internal_snippet_ids());
	}

	// ------------------------------------------------------------------ target test

	/**
	 * "Ziel testen". On the panel server directly, otherwise through a remote action (the caller polls).
	 * Returns array('done' => bool, 'result' => probe result | null, 'token' => string, 'error' => string).
	 */
	public function test_target($server_id, $scheme, $host, $port, $host_header) {
		global $app, $conf;
		$scheme = proxyhosts_conf::valid_scheme($scheme);
		$host = proxyhosts_conf::normalize_host($host);
		$port = proxyhosts_conf::valid_port($port);
		if($scheme === false || $host === false || $port === false) return array('done' => true, 'result' => null, 'token' => '', 'error' => $this->t('err_location_target'));
		if(!$this->server_allowed($server_id)) return array('done' => true, 'result' => null, 'token' => '', 'error' => $this->t('err_server'));
		if(!$this->is_admin()) {
			list($ok, $why) = proxyhosts_conf::check_target_policy($host, $port, $this->policy($server_id));
			if(!$ok) return array('done' => true, 'result' => null, 'token' => '', 'error' => $this->t('err_'.$why, $host.':'.$port));
		}
		// rate limit: 20 tests per minute and session
		$now = time();
		$hist = isset($_SESSION['proxyhosts_tests']) && is_array($_SESSION['proxyhosts_tests']) ? $_SESSION['proxyhosts_tests'] : array();
		$hist = array_values(array_filter($hist, function($t) use ($now) { return $t > $now - 60; }));
		if(count($hist) >= 20) return array('done' => true, 'result' => null, 'token' => '', 'error' => $this->t('err_test_rate'));
		$hist[] = $now;
		$_SESSION['proxyhosts_tests'] = $hist;
		$hh = proxyhosts_conf::normalize_domain((string)$host_header) ?: '';

		if((int)$server_id === (int)$conf['server_id']) {
			return array('done' => true, 'result' => proxyhosts_conf::probe($scheme, $host, $port, 3.0, $hh), 'token' => '', 'error' => '');
		}
		$token = bin2hex(random_bytes(16));
		$app->db->query('INSERT INTO proxyhosts_test (server_id, token, result, created) VALUES (?, ?, ?, ?)', (int)$server_id, $token,
			json_encode(array('request' => array('scheme' => $scheme, 'host' => $host, 'port' => $port, 'host_header' => $hh), 'user' => $this->user_id())), time());
		$app->db->query("INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) VALUES (?, UNIX_TIMESTAMP(), 'proxyhosts_test', ?, 'pending', '')", (int)$server_id, $token);
		return array('done' => false, 'result' => null, 'token' => $token, 'error' => '');
	}

	public function test_result($token) {
		global $app;
		if(!is_string($token) || !preg_match('/^[a-f0-9]{32}$/D', $token)) return array('done' => true, 'result' => null, 'error' => 'invalid');
		$rec = $app->db->queryOneRecord('SELECT result FROM proxyhosts_test WHERE token = ?', $token);
		if(!$rec) return array('done' => true, 'result' => null, 'error' => 'invalid');
		$data = json_decode((string)$rec['result'], true);
		if(!is_array($data) || !isset($data['user']) || (int)$data['user'] !== $this->user_id()) return array('done' => true, 'result' => null, 'error' => 'invalid');
		if(isset($data['response'])) return array('done' => true, 'result' => $data['response'], 'error' => '');
		return array('done' => false, 'result' => null, 'error' => '');
	}
}
