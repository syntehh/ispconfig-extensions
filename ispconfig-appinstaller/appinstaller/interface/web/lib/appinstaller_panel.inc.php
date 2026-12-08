<?php
/**
 * ISPConfig extension "appinstaller" - panel helper functions.
 * Everything that touches core tables (web_domain, web_database, cron) is done here, through the
 * datalog of the panel, so it works the same on single and multi server setups.
 */

require_once __DIR__.'/appinstaller_catalog.inc.php';

class appinstaller_panel {

	public $wb = array();
	public $lang = 'en';

	public function __construct() {
		global $app;
		$this->lang = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de') ? 'de' : 'en';
		$wb = array();
		include __DIR__.'/lang/'.$this->lang.'_appinstaller.lng';
		$this->wb = $wb;
	}

	public function t($key, $vars = array()) {
		$s = isset($this->wb[$key]) ? $this->wb[$key] : $key;
		foreach($vars as $k => $v) $s = str_replace('{'.$k.'}', $v, $s);
		return $s;
	}

	public static function h($s) {
		return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
	}

	/* ------------------------------------------------------------------ access */

	public function is_admin() {
		global $app;
		return $app->auth->is_admin();
	}

	/** comma separated list of group ids the current user may access (client: own, reseller: own + clients) */
	public function group_sql($column = 'sys_groupid') {
		global $app;
		if($this->is_admin()) return '1 = 1';
		$groups = array();
		foreach(explode(',', (string)$_SESSION['s']['user']['groups']) as $g) {
			$g = intval($g);
			if($g > 0) $groups[] = $g;
		}
		if(empty($groups)) return '1 = 0';
		return $column.' IN ('.implode(',', $groups).')';
	}

	public function get_instance($id) {
		global $app;
		$id = intval($id);
		if($id <= 0) return null;
		$rec = $app->db->queryOneRecord('SELECT * FROM appinstaller_instance WHERE id = ? AND '.$this->group_sql(), $id);
		return $rec ? $rec : null;
	}

	public function get_website($domain_id) {
		global $app;
		$domain_id = intval($domain_id);
		$rec = $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ? AND type IN ('vhost','vhostsubdomain','vhostalias') AND ".$this->group_sql(), $domain_id);
		return $rec ? $rec : null;
	}

	/** websites the user may install apps on */
	public function websites() {
		global $app;
		$sql = "SELECT d.domain_id, d.domain, d.server_id, d.sys_groupid, d.type, d.php, d.redirect_type, d.active, s.server_name,
				c.client_id, c.company_name, c.contact_name, c.username
			FROM web_domain d
			LEFT JOIN server s ON s.server_id = d.server_id
			LEFT JOIN sys_group g ON g.groupid = d.sys_groupid
			LEFT JOIN client c ON c.client_id = g.client_id
			WHERE d.type IN ('vhost','vhostsubdomain','vhostalias') AND ".$this->group_sql('d.sys_groupid')."
			ORDER BY d.domain";
		$rows = $app->db->queryAllRecords($sql);
		return is_array($rows) ? $rows : array();
	}

	public function server_settings($server_id) {
		global $app;
		$rec = $app->db->queryOneRecord('SELECT * FROM appinstaller_server WHERE server_id = ?', intval($server_id));
		return $rec ? $rec : null;
	}

	public function server_type($server_id) {
		global $app;
		$app->uses('getconf');
		$web = $app->getconf->get_server_config(intval($server_id), 'web');
		return isset($web['server_type']) ? $web['server_type'] : 'nginx';
	}

	/** client record that owns a sys_group */
	public function client_by_group($groupid) {
		global $app;
		$rec = $app->db->queryOneRecord('SELECT c.* FROM sys_group g JOIN client c ON c.client_id = g.client_id WHERE g.groupid = ?', intval($groupid));
		return $rec ? $rec : null;
	}

	public function sys_userid_for_group($groupid) {
		global $app;
		$rec = $app->db->queryOneRecord('SELECT u.userid FROM sys_group g JOIN sys_user u ON u.client_id = g.client_id AND u.client_id > 0 WHERE g.groupid = ? ORDER BY u.userid LIMIT 1', intval($groupid));
		if($rec) return intval($rec['userid']);
		return intval($_SESSION['s']['user']['userid']);
	}

	/** Apps that may be offered for a website (server settings + kind) */
	public function available_apps($website) {
		$settings = $website ? $this->server_settings($website['server_id']) : null;
		$disabled = array();
		if($settings && trim((string)$settings['disabled_apps']) !== '') {
			$disabled = array_map('trim', explode(',', $settings['disabled_apps']));
		}
		$out = array();
		foreach(appinstaller_catalog::apps() as $key => $a) {
			if(in_array($key, $disabled)) continue;
			$a['available'] = true;
			$a['reason'] = '';
			if(!$settings || $settings['enabled'] != 'y') {
				$a['available'] = false;
				$a['reason'] = $this->t('reason_server_disabled');
			} elseif(appinstaller_catalog::is_docker($a)) {
				if($settings['allow_containers'] != 'y' || $settings['docker_ok'] != 'y') {
					$a['available'] = false;
					$a['reason'] = $this->t('reason_no_docker');
				}
			} else {
				if($settings['allow_programs'] != 'y') {
					$a['available'] = false;
					$a['reason'] = $this->t('reason_no_programs');
				}
			}
			$out[$key] = $a;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ limits */

	/**
	 * Returns '' when the client may add another app of this kind, else an error text.
	 * Admin is never limited. Resellers are checked against the sum of their clients.
	 */
	public function check_limits($client, $app_def) {
		global $app;
		if($this->is_admin() && empty($client)) return '';
		if(empty($client)) return $this->t('err_no_client');
		$docker = appinstaller_catalog::is_docker($app_def);
		$checks = array(array('limit_appinstaller', "1 = 1", 'limit_txt_apps'));
		if($docker) $checks[] = array('limit_appinstaller_container', "kind IN ('container','service')", 'limit_txt_containers');

		foreach($checks as $c) {
			list($col, $where, $txt) = $c;
			// client
			$limit = isset($client[$col]) ? intval($client[$col]) : -1;
			if($limit == 0) return $this->t('err_limit_zero', array('limit' => $this->t($txt)));
			if($limit > 0) {
				$cnt = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM appinstaller_instance i JOIN sys_group g ON g.groupid = i.sys_groupid WHERE g.client_id = ? AND $where", $client['client_id']);
				if(intval($cnt['n']) >= $limit) return $this->t('err_limit_reached', array('limit' => $this->t($txt)));
			}
			// reseller of the client
			if(intval($client['parent_client_id']) > 0) {
				$reseller = $app->db->queryOneRecord('SELECT * FROM client WHERE client_id = ?', $client['parent_client_id']);
				if($reseller) {
					$rlimit = isset($reseller[$col]) ? intval($reseller[$col]) : -1;
					if($rlimit == 0) return $this->t('err_limit_zero', array('limit' => $this->t($txt)));
					if($rlimit > 0) {
						$cnt = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM appinstaller_instance i JOIN sys_group g ON g.groupid = i.sys_groupid JOIN client c ON c.client_id = g.client_id WHERE (c.parent_client_id = ? OR c.client_id = ?) AND $where", $reseller['client_id'], $reseller['client_id']);
						if(intval($cnt['n']) >= $rlimit) return $this->t('err_limit_reached_reseller', array('limit' => $this->t($txt)));
					}
				}
			}
		}
		if($app_def['db']) {
			foreach(array('limit_database' => 'web_database', 'limit_database_user' => 'web_database_user') as $col => $table) {
				$limit = intval($client[$col]);
				if($limit == 0) return $this->t('err_db_limit');
				if($limit > 0) {
					$cnt = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM $table t JOIN sys_group g ON g.groupid = t.sys_groupid WHERE g.client_id = ?", $client['client_id']);
					if(intval($cnt['n']) >= $limit) return $this->t('err_db_limit');
				}
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ conflicts */

	/** '' or an error text when the website/path is already taken */
	public function check_conflicts($website, $app_def, $path) {
		global $app;
		$others = $app->db->queryAllRecords('SELECT * FROM appinstaller_instance WHERE parent_domain_id = ?', $website['domain_id']);
		foreach($others as $o) {
			$odef = appinstaller_catalog::get($o['app_key']);
			$oname = $odef ? $odef['name'] : $o['app_key'];
			if($o['kind'] == 'container' && ($app_def['kind'] != 'service')) return $this->t('err_conflict_container', array('app' => $oname));
			if($app_def['kind'] == 'container' && $o['kind'] == 'program') return $this->t('err_conflict_program_exists', array('app' => $oname));
			if($app_def['kind'] == 'program' && $o['kind'] == 'program') {
				$op = $o['install_path'];
				if($op === $path) return $this->t('err_conflict_path', array('app' => $oname));
				// nested installs are not supported
				if($op === '' || $path === '' || strpos($path.'/', $op.'/') === 0 || strpos($op.'/', $path.'/') === 0) {
					return $this->t('err_conflict_nested', array('app' => $oname, 'path' => ($op === '' ? '/' : $op)));
				}
			}
			if($app_def['kind'] == 'service' && $o['app_key'] == $app_def['key']) return $this->t('err_conflict_path', array('app' => $oname));
		}
		if($app_def['kind'] == 'container' && trim((string)$website['redirect_type']) !== '') {
			return $this->t('err_redirect_exists');
		}
		if($app_def['kind'] == 'container' && !empty($app_def['proxy'])) {
			$w = $app->db->queryOneRecord('SELECT nginx_directives FROM web_domain WHERE domain_id = ?', $website['domain_id']);
			if($w && self::has_root_location(self::strip_orphan_blocks($w['nginx_directives']))) return $this->t('err_location_exists');
		}
		return '';
	}

	/* ------------------------------------------------------------------ ports */

	/**
	 * Host ports the other container extensions (container, appinstaller, dbversions) use on
	 * this server. Each has its own port range, but the ranges may overlap (the defaults of
	 * container, 20000-29999, and appinstaller, 25000-25999, do): never hand out a port twice.
	 */
	public static function foreign_ports($server_id) {
		global $app;
		$ports = array();
		$has = function($tbl) use ($app) {
			$r = $app->db->queryAllRecords('SHOW TABLES LIKE ?', $tbl);
			return is_array($r) && !empty($r);
		};
		if($has('container_instance')) {
			foreach((array)$app->db->queryAllRecords('SELECT port_map FROM container_instance WHERE server_id = ?', $server_id) as $r) {
				if(preg_match_all('/^([0-9]{1,5}):[0-9]{1,5}\//m', (string)$r['port_map'], $m)) foreach($m[1] as $p) $ports[intval($p)] = true;
			}
		}
		if($has('container_deployment')) {
			foreach((array)$app->db->queryAllRecords('SELECT port_map FROM container_deployment WHERE server_id = ?', $server_id) as $r) {
				if(preg_match_all('/^(?:PROXY_PORT|PORT[2-5]?)=([0-9]{1,5})[ \t\r]*$/m', (string)$r['port_map'], $m)) foreach($m[1] as $p) $ports[intval($p)] = true;
			}
		}
		if($has('dbversions_database')) {
			foreach((array)$app->db->queryAllRecords('SELECT host_port FROM dbversions_database WHERE server_id = ? AND host_port > 0', $server_id) as $r) $ports[intval($r['host_port'])] = true;
		}
		return array_keys($ports);
	}

	public function allocate_ports($server_id, $count) {
		global $app;
		$s = $this->server_settings($server_id);
		$from = $s ? intval($s['port_from']) : 25000;
		$to = $s ? intval($s['port_to']) : 25999;
		$used = array();
		$rows = $app->db->queryAllRecords('SELECT port, app_key FROM appinstaller_instance WHERE server_id = ? AND port > 0', intval($server_id));
		foreach($rows as $r) {
			$def = appinstaller_catalog::get($r['app_key']);
			$n = $def ? appinstaller_catalog::port_count($def) : 1;
			for($i = 0; $i < $n; $i++) $used[intval($r['port']) + $i] = true;
		}
		foreach(self::foreign_ports(intval($server_id)) as $p) $used[$p] = true;
		for($p = $from; $p + $count - 1 <= $to; $p++) {
			$free = true;
			for($i = 0; $i < $count; $i++) if(isset($used[$p + $i])) { $free = false; break; }
			if($free) return $p;
		}
		return 0;
	}

	/* ------------------------------------------------------------------ database */

	/**
	 * Creates database user and database through the datalog.
	 * Returns array(database_id, database_user_id, name, user, password) or a string with an error.
	 */
	public function create_database($website, $client, $app_key) {
		global $app;

		$server = $app->db->queryOneRecord('SELECT * FROM server WHERE server_id = ?', $website['server_id']);
		if(!$server || intval($server['db_server']) != 1) return $this->t('err_no_db_server');

		$app->uses('getconf,tools_sites');
		$global = $app->getconf->get_global_config('sites');
		$client_id = $client ? intval($client['client_id']) : 0;
		$client_name = $client ? $client['username'] : 'admin';
		$repl = function($prefix) use ($client_id, $client_name, $website) {
			return str_replace(array('[CLIENTID]', '[CLIENTNAME]', '[DOMAINID]'), array($client_id, $client_name, $website['domain_id']), (string)$prefix);
		};
		$db_prefix = $repl(isset($global['dbname_prefix']) ? $global['dbname_prefix'] : '');
		$user_prefix = $repl(isset($global['dbuser_prefix']) ? $global['dbuser_prefix'] : '');
		$db_prefix = preg_replace('/[^a-zA-Z0-9_]/', '', $db_prefix);
		$user_prefix = preg_replace('/[^a-zA-Z0-9_]/', '', $user_prefix);

		$short = substr(preg_replace('/[^a-z0-9]/', '', $app_key), 0, 8);
		for($try = 0; $try < 10; $try++) {
			$suffix = $short.'_'.substr(bin2hex(random_bytes(3)), 0, 5);
			$db_name = substr($db_prefix.$suffix, 0, 64);
			$db_user = substr($user_prefix.$suffix, 0, 32);
			$x1 = $app->db->queryOneRecord('SELECT database_id FROM web_database WHERE database_name = ? AND server_id = ?', $db_name, $website['server_id']);
			$x2 = $app->db->queryOneRecord('SELECT database_user_id FROM web_database_user WHERE database_user = ? AND server_id = ?', $db_user, $website['server_id']);
			if(!$x1 && !$x2) break;
		}
		$password = appinstaller_catalog::generate_password(24);

		$app->uses('crypt');
		$sys_userid = $this->sys_userid_for_group($website['sys_groupid']);
		$user_rec = array(
			'sys_userid' => $sys_userid,
			'sys_groupid' => intval($website['sys_groupid']),
			'sys_perm_user' => 'riud',
			'sys_perm_group' => 'riud',
			'sys_perm_other' => '',
			'server_id' => intval($website['server_id']),
			'database_user' => $db_user,
			'database_user_prefix' => $user_prefix,
			'database_password' => $app->db->getPasswordHash($password),
			'database_password_sha2' => $app->db->getPasswordHash($password, 'caching_sha2_password'),
			'database_password_postgres' => $app->crypt->postgres_scram_sha_256($password),
		);
		$user_id = $app->db->datalogInsert('web_database_user', $user_rec, 'database_user_id');
		if(!$user_id) return $this->t('err_db_create');

		$db_rec = array(
			'sys_userid' => $sys_userid,
			'sys_groupid' => intval($website['sys_groupid']),
			'sys_perm_user' => 'riud',
			'sys_perm_group' => 'riud',
			'sys_perm_other' => '',
			'server_id' => intval($website['server_id']),
			'parent_domain_id' => intval($website['domain_id']),
			'type' => 'mysql',
			'database_name' => $db_name,
			'database_name_prefix' => $db_prefix,
			'database_quota' => 0,
			'database_user_id' => $user_id,
			'database_ro_user_id' => 0,
			'database_charset' => 'utf8mb4',
			'remote_access' => 'n',
			'remote_ips' => '',
			'backup_interval' => (isset($website['backup_interval']) ? $website['backup_interval'] : 'none'),
			'backup_copies' => (isset($website['backup_copies']) ? intval($website['backup_copies']) : 1),
			'active' => 'y',
		);
		$db_id = $app->db->datalogInsert('web_database', $db_rec, 'database_id');
		if(!$db_id) return $this->t('err_db_create');

		return array($db_id, $user_id, $db_name, $db_user, $password);
	}

	public function delete_database($instance) {
		global $app;
		if(intval($instance['database_id']) > 0) {
			$db = $app->db->queryOneRecord('SELECT database_id FROM web_database WHERE database_id = ?', $instance['database_id']);
			if($db) $app->db->datalogDelete('web_database', 'database_id', $db['database_id']);
		}
		if(intval($instance['database_user_id']) > 0) {
			// only when no other database uses this user
			$inuse = $app->db->queryOneRecord('SELECT COUNT(*) AS n FROM web_database WHERE database_user_id = ? OR database_ro_user_id = ?', $instance['database_user_id'], $instance['database_user_id']);
			if(intval($inuse['n']) == 0) {
				$u = $app->db->queryOneRecord('SELECT database_user_id FROM web_database_user WHERE database_user_id = ?', $instance['database_user_id']);
				if($u) $app->db->datalogDelete('web_database_user', 'database_user_id', $u['database_user_id']);
			}
		}
	}

	/* ------------------------------------------------------------------ web server config */

	public static function block($id, $content, $comment = '#') {
		return $comment.' appinstaller:begin '.$id."\n".rtrim($content)."\n".$comment.' appinstaller:end '.$id;
	}

	public static function strip_block($text, $id, $comment = '#') {
		$c = preg_quote($comment, '/');
		$text = preg_replace('/\R?'.$c.' appinstaller:begin '.intval($id).'\R.*?'.$c.' appinstaller:end '.intval($id).'[^\S\r\n]*/s', '', (string)$text);
		return $text;
	}

	/**
	 * nginx directives that send a whole website to a container app on 127.0.0.1:$port.
	 *
	 * Up to 1.2.x the website got the redirect type "proxy". With it the nginx template of
	 * ISPConfig drops access_log, error_log and the nginx directives of the website, so a
	 * container app had no log of its own (statistics, Fail2ban for Vaultwarden & co.).
	 * "location ^~ /" in the nginx directives keeps the vhost complete; the Let's Encrypt
	 * location of the template (longer prefix) stays local. The ##delete## lines remove the
	 * template locations that would answer instead of the app.
	 *
	 * Apps with a second HTTP port (Odoo: websocket) name it in the catalog (proxy_locations);
	 * these paths get a location of their own, the longer prefix wins over "/".
	 */
	public static function proxy_directives($port, $app_def = null) {
		$proxy = array(
			'proxy_http_version 1.1;', 'proxy_set_header Host $host;', 'proxy_set_header X-Real-IP $remote_addr;',
			'proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;', 'proxy_set_header X-Forwarded-Proto $scheme;',
			'proxy_set_header X-Forwarded-Host $host;', 'proxy_set_header Upgrade $http_upgrade;',
			'proxy_set_header Connection $http_connection;', 'proxy_read_timeout 3600s;', 'proxy_send_timeout 3600s;',
			'proxy_buffering off;', 'proxy_request_buffering off;', 'client_max_body_size 1024m;',
		);
		$out = array(
			'location = /favicon.ico { ##delete##', '}',
			'location = /robots.txt { ##delete##', '}',
			'location /stats/ { ##delete##', '}',
			'location ^~ /awstats-icon { ##delete##', '}',
		);
		$locations = is_array($app_def) ? appinstaller_catalog::proxy_locations($app_def, $port) : array();
		$locations['/'] = intval($port);
		foreach($locations as $path => $p) {
			$out[] = 'location ^~ '.$path.' {';
			$out[] = '    proxy_pass http://127.0.0.1:'.intval($p).';';
			foreach($proxy as $l) $out[] = '    '.$l;
			$out[] = '}';
		}
		return implode("\n", $out);
	}

	/** own nginx directives of a website with a location for /: nginx would refuse them next to the proxy block */
	public static function has_root_location($directives) {
		return (bool)preg_match('~^[ \t]*location[ \t]+(?:\^\~[ \t]+)?/[ \t]*\{~m', (string)$directives);
	}

	/**
	 * Container apps installed before 1.3.0 forward their website with the redirect type "proxy".
	 * Give these websites the block in the nginx directives instead (called by install.sh on the
	 * master after an update; datalog, the web servers rewrite the vhosts). Returns the messages.
	 */
	public static function migrate_legacy_proxies() {
		global $app;
		$msgs = array();
		$rows = $app->db->queryAllRecords("SELECT id, app_key, parent_domain_id, web_changes FROM appinstaller_instance WHERE kind = 'container'");
		foreach((array)$rows as $r) {
			$ch = json_decode((string)$r['web_changes'], true);
			if(!is_array($ch) || empty($ch['proxy']) || !empty($ch['proxy_block'])) continue;
			$w = $app->db->queryOneRecord('SELECT domain_id, domain, redirect_type, redirect_path, proxy_directives, nginx_directives, directive_snippets_id FROM web_domain WHERE domain_id = ?', $r['parent_domain_id']);
			if(!$w || $w['redirect_type'] != 'proxy' || $w['redirect_path'] != 'http://127.0.0.1:'.intval($ch['proxy']).'/') continue;
			$rest = trim(self::strip_block($w['nginx_directives'], $r['id']));
			if(self::has_root_location($rest)) {
				$msgs[] = 'Website '.$w['domain'].': eigene nginx-Direktiven mit location / – nicht umgestellt.';
				continue;
			}
			$update = array(
				'redirect_type' => '', 'redirect_path' => '',
				'proxy_directives' => trim(self::strip_block($w['proxy_directives'], $r['id'])),
				'nginx_directives' => ltrim($rest."\n".self::block($r['id'], self::proxy_directives($ch['proxy'], appinstaller_catalog::get($r['app_key'])))),
			);
			if(intval($w['directive_snippets_id']) > 0) {
				$ch['snippet_prev'] = intval($w['directive_snippets_id']);
				$update['directive_snippets_id'] = 0;
			}
			$app->db->datalogUpdate('web_domain', $update, 'domain_id', $w['domain_id']);
			$ch['nginx'] = true;
			$ch['proxy_block'] = true;
			$app->db->query('UPDATE appinstaller_instance SET web_changes = ? WHERE id = ?', json_encode($ch), $r['id']);
			$msgs[] = 'Website '.$w['domain'].': Weiterleitung auf nginx-Direktiven umgestellt (eigenes Log).';
		}
		return $msgs;
	}

	/** remove blocks of apps that no longer exist (e.g. left over from an earlier installation of the extension) */
	public static function strip_orphan_blocks($text, $comment = '#') {
		global $app;
		$c = preg_quote($comment, '/');
		if(!preg_match_all('/'.$c.' appinstaller:begin (\d+)\R/', (string)$text, $m)) return $text;
		foreach(array_unique($m[1]) as $id) {
			if(!$app->db->queryOneRecord('SELECT id FROM appinstaller_instance WHERE id = ?', intval($id))) $text = self::strip_block($text, $id, $comment);
		}
		return ltrim($text);
	}

	public function find_webpreset($names) {
		global $app;
		if(empty($names)) return null;
		foreach($names as $name) {
			$op = (strpos($name, '%') !== false) ? 'LIKE' : '=';
			$rec = $app->db->queryOneRecord("SELECT directive_snippets_id, name FROM directive_snippets WHERE type = 'nginx' AND active = 'y' AND customer_viewable = 'y' AND name $op ? ORDER BY directive_snippets_id LIMIT 1", $name);
			if($rec) return $rec;
		}
		return null;
	}

	public function website_url($website, $path) {
		$https = ($website['ssl'] == 'y');
		return ($https ? 'https' : 'http').'://'.$website['domain'].$path.'/';
	}

	/**
	 * Prepares the website for the app (PHP, nginx config, PHP settings, proxy).
	 * Returns array('changes' => array(...), 'notes' => array(...)).
	 */
	public function apply_web_config($website, $client, $app_def, $path, $instance_id, $port) {
		global $app;
		$changes = array();
		$notes = array();
		$update = array();
		$server_type = $this->server_type($website['server_id']);

		if($app_def['kind'] == 'program') {
			// PHP-FPM is required
			if(!in_array($website['php'], array('php-fpm', 'fast-cgi'))) {
				$allowed = $this->is_admin() || !$client || strpos((string)$client['web_php_options'], 'php-fpm') !== false;
				if(!$allowed) return $this->t('err_php_not_allowed');
				$changes['php_prev'] = $website['php'];
				$update['php'] = 'php-fpm';
			}

			// apps that must not have ISPConfig's error/ folder in their web root (Nextcloud integrity check)
			if(!empty($app_def['no_errordocs']) && $path === '' && intval($website['errordocs']) == 1) {
				$changes['errordocs_prev'] = 1;
				$update['errordocs'] = 0;
			}

			if($server_type == 'nginx') {
				$preset = ($path === '') ? $this->find_webpreset($app_def['webpreset']) : null;
				if($preset && intval($website['directive_snippets_id']) == 0) {
					$update['directive_snippets_id'] = intval($preset['directive_snippets_id']);
					$changes['snippet'] = intval($preset['directive_snippets_id']);
					$notes[] = $this->t('note_webpreset', array('name' => $preset['name']));
				} elseif(intval($website['directive_snippets_id']) > 0) {
					if($preset && intval($website['directive_snippets_id']) == intval($preset['directive_snippets_id'])) {
						$notes[] = $this->t('note_webpreset', array('name' => $preset['name']));
					} else {
						$notes[] = $this->t('note_snippet_kept');
					}
				} else {
					$directives = appinstaller_catalog::nginx_directives($app_def, $path);
					if(trim($directives) !== '') {
						$update['nginx_directives'] = trim(self::strip_block(self::strip_orphan_blocks($website['nginx_directives']), $instance_id)."\n".self::block($instance_id, $directives));
						$update['nginx_directives'] = ltrim($update['nginx_directives']);
						$changes['nginx'] = true;
					}
				}
				// PHP defaults: only when no prepared snippet (it brings its own PHP snippet)
				if((empty($changes['snippet']) || !empty($app_def['php_ini_always'])) && !empty($app_def['php_ini']) && $path === '') {
					$update['custom_php_ini'] = ltrim(trim(self::strip_block(self::strip_orphan_blocks($website['custom_php_ini'], ';'), $instance_id, ';'))."\n".self::block($instance_id, $app_def['php_ini'], ';'));
					$changes['php_ini'] = true;
				}
			} else {
				$notes[] = $this->t('note_apache');
				if(!empty($app_def['php_ini']) && $path === '') {
					$update['custom_php_ini'] = ltrim(trim(self::strip_block(self::strip_orphan_blocks($website['custom_php_ini'], ';'), $instance_id, ';'))."\n".self::block($instance_id, $app_def['php_ini'], ';'));
					$changes['php_ini'] = true;
				}
			}
		} elseif($app_def['kind'] == 'container' && !empty($app_def['proxy'])) {
			if($server_type == 'nginx') {
				// the forwarding is a block in the nginx directives, see proxy_directives()
				$rest = trim(self::strip_block(self::strip_orphan_blocks($website['nginx_directives']), $instance_id));
				$update['nginx_directives'] = ltrim($rest."\n".self::block($instance_id, self::proxy_directives($port, $app_def)));
				$changes['nginx'] = true;
				$changes['proxy'] = intval($port);
				$changes['proxy_block'] = true;
				// a directive snippet would make ISPConfig ignore the nginx directives: off while the app is installed
				if(intval($website['directive_snippets_id']) > 0) {
					$changes['snippet_prev'] = intval($website['directive_snippets_id']);
					$update['directive_snippets_id'] = 0;
				}
			} else {
				$notes[] = $this->t('note_apache_proxy', array('port' => intval($port)));
			}
		}

		if(!empty($update)) {
			$app->db->datalogUpdate('web_domain', $update, 'domain_id', $website['domain_id']);
		}
		return array('changes' => $changes, 'notes' => $notes);
	}

	/** Reverts what apply_web_config did, as far as it is still ours. */
	public function revert_web_config($instance) {
		global $app;
		$website = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $instance['parent_domain_id']);
		if(!$website) return;
		$ch = json_decode((string)$instance['web_changes'], true);
		if(!is_array($ch)) return;
		$update = array();
		if(!empty($ch['errordocs_prev']) && intval($website['errordocs']) == 0) {
			$update['errordocs'] = 1;
		}
		if(!empty($ch['snippet']) && intval($website['directive_snippets_id']) == intval($ch['snippet'])) {
			$update['directive_snippets_id'] = 0;
		}
		if(!empty($ch['nginx'])) {
			$new = trim(self::strip_block($website['nginx_directives'], $instance['id']));
			if($new !== trim((string)$website['nginx_directives'])) $update['nginx_directives'] = $new;
		}
		if(!empty($ch['snippet_prev']) && intval($website['directive_snippets_id']) == 0) {
			$snip = $app->db->queryOneRecord("SELECT directive_snippets_id FROM directive_snippets WHERE directive_snippets_id = ? AND type = 'nginx' AND active = 'y'", intval($ch['snippet_prev']));
			if($snip) $update['directive_snippets_id'] = intval($ch['snippet_prev']);
		}
		if(!empty($ch['php_ini'])) {
			$new = trim(self::strip_block($website['custom_php_ini'], $instance['id'], ';'));
			if($new !== trim((string)$website['custom_php_ini'])) $update['custom_php_ini'] = $new;
		}
		if(!empty($ch['proxy']) && $website['redirect_type'] == 'proxy' && $website['redirect_path'] == 'http://127.0.0.1:'.intval($ch['proxy']).'/') {
			$prev = isset($ch['redirect_prev']) ? $ch['redirect_prev'] : array();
			$update['redirect_type'] = isset($prev['redirect_type']) ? (string)$prev['redirect_type'] : '';
			$update['redirect_path'] = isset($prev['redirect_path']) ? (string)$prev['redirect_path'] : '';
			$update['proxy_directives'] = trim(self::strip_block($website['proxy_directives'], $instance['id']));
		}
		if(!empty($update)) $app->db->datalogUpdate('web_domain', $update, 'domain_id', $website['domain_id']);
	}

	/* ------------------------------------------------------------------ cron */

	public function add_cron($website, $client, $app_def, $path, $php_cli = '') {
		global $app;
		if(empty($app_def['cron'])) return 0;
		$limit = $client ? intval($client['limit_cron']) : -1;
		$type_limit = $client ? $client['limit_cron_type'] : 'full';
		if(!$this->is_admin()) {
			if($limit == 0) return 0;
			if($limit > 0) {
				$cnt = $app->db->queryOneRecord('SELECT COUNT(*) AS n FROM cron c JOIN sys_group g ON g.groupid = c.sys_groupid WHERE g.client_id = ?', $client['client_id']);
				if(intval($cnt['n']) >= $limit) return 0;
			}
			if($type_limit == 'url') return 0;
		}
		$web_path = '[web_root]'.$path;
		$c = $app_def['cron'];
		if(isset($c['shell'])) $command = str_replace('[WEB]', $web_path, $c['shell']);
		elseif(isset($c['script'])) $command = '{PHP} -f '.$web_path.'/'.$c['script'];
		else $command = '{PHP} '.$web_path.'/console '.$c['console'].($c['console'] == 'core:archive' ? ' --url='.escapeshellarg($this->website_url($website, $path)) : '');
		// the server replaces {PHP}; the cron plugin knows [web_root]
		$rec = array(
			'sys_userid' => $this->sys_userid_for_group($website['sys_groupid']),
			'sys_groupid' => intval($website['sys_groupid']),
			'sys_perm_user' => 'riud',
			'sys_perm_group' => 'riud',
			'sys_perm_other' => '',
			'server_id' => intval($website['server_id']),
			'parent_domain_id' => intval($website['domain_id']),
			'type' => 'full',
			'command' => str_replace('{PHP}', $php_cli !== '' ? $php_cli : '/usr/bin/php', $command),
			'run_min' => $c['minute'],
			'run_hour' => '*',
			'run_mday' => '*',
			'run_month' => '*',
			'run_wday' => '*',
			'log' => 'n',
			'active' => 'y',
		);
		return intval($app->db->datalogInsert('cron', $rec, 'id'));
	}

	/** PHP CLI binary for a website, as far as the panel can tell (the server re-checks) */
	public function php_cli($website) {
		global $app;
		if(intval($website['server_php_id']) > 0) {
			$p = $app->db->queryOneRecord('SELECT * FROM server_php WHERE server_php_id = ?', $website['server_php_id']);
			if($p) {
				if(!empty($p['php_cli_binary'])) return $p['php_cli_binary'];
				if(preg_match('#/(\d+\.\d+)/#', (string)$p['php_fpm_ini_dir'], $m)) return '/usr/bin/php'.$m[1];
			}
		}
		$app->uses('getconf');
		$web = $app->getconf->get_server_config(intval($website['server_id']), 'web');
		if(!empty($web['php_fpm_ini_path']) && preg_match('#/(\d+\.\d+)/#', $web['php_fpm_ini_path'], $m)) return '/usr/bin/php'.$m[1];
		return '/usr/bin/php';
	}

	public function delete_cron($instance) {
		global $app;
		if(intval($instance['cron_id']) > 0) {
			$c = $app->db->queryOneRecord('SELECT id FROM cron WHERE id = ? AND parent_domain_id = ?', $instance['cron_id'], $instance['parent_domain_id']);
			if($c) $app->db->datalogDelete('cron', 'id', $c['id']);
		}
	}

	/* ------------------------------------------------------------------ status */

	public function status($instance_id) {
		global $app;
		$s = $app->db->queryOneRecord('SELECT * FROM appinstaller_status WHERE instance_id = ?', intval($instance_id));
		return $s ? $s : array('state' => 'queued', 'progress' => 0, 'step' => '', 'message' => '', 'installed_version' => '', 'url' => '', 'admin_url' => '', 'info' => '', 'log' => '', 'container_log' => '', 'updated' => 0, 'started' => 0, 'finished' => 0);
	}

	public function state_label($state) {
		return $this->t('state_'.$state);
	}

	public function state_class($state) {
		switch($state) {
			case 'installed': case 'running': return 'success';
			case 'failed': case 'error': return 'danger';
			case 'stopped': return 'warning';
			default: return 'info';
		}
	}

	/** may the user change the SSL settings of websites (admin, or client/reseller with the SSL limit) */
	public function may_change_ssl() {
		global $app;
		if($this->is_admin()) return true;
		$cid = isset($_SESSION['s']['user']['client_id']) ? intval($_SESSION['s']['user']['client_id']) : 0;
		if($cid <= 0) return false;
		$c = $app->db->queryOneRecord('SELECT limit_ssl FROM client WHERE client_id = ?', $cid);
		return $c && $c['limit_ssl'] == 'y';
	}

	public function remote_action($server_id, $instance_id, $action) {
		global $app;
		$param = json_encode(array('id' => intval($instance_id), 'action' => $action));
		$app->db->query("INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) VALUES (?, ?, 'appinstaller_action', ?, 'pending', '')", intval($server_id), time(), $param);
	}

	public function app_icon_html($a, $size = 48) {
		$letter = mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $a['name']), 0, 1);
		if($a['key'] == 'n8n') $letter = 'n8n';
		$fs = ($size * (strlen($letter) > 1 ? 0.32 : 0.5));
		return '<span class="ai-icon" style="width:'.$size.'px;height:'.$size.'px;line-height:'.$size.'px;font-size:'.$fs.'px;background:'.self::h($a['color']).'">'.self::h($letter).'</span>';
	}
}
