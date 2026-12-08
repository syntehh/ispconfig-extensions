<?php

/*
 * ISPConfig extension "container" - panel helpers shared by the controllers
 */

class container_panel {

	/** Host ports in use on a server by containers and deployments */
	public static function used_ports($server_id, $exclude_container = 0, $exclude_deployment = 0) {
		global $app;
		$used = array();
		$rows = $app->db->queryAllRecords("SELECT port_map FROM container_instance WHERE server_id = ? AND container_id != ?", $server_id, $exclude_container);
		if(is_array($rows)) foreach($rows as $r) foreach(container_spec::parse_port_map($r['port_map']) as $p) $used[] = $p['host'];
		$rows = $app->db->queryAllRecords("SELECT port_map FROM container_deployment WHERE server_id = ? AND deployment_id != ?", $server_id, $exclude_deployment);
		if(is_array($rows)) foreach($rows as $r) foreach(container_compose::parse_port_map($r['port_map']) as $p) $used[] = $p;

		// A port that a website still proxies to is not free, even when no container holds it any
		// more: the next container on that port would be served under the domain of that website.
		// The ports of the record that is being edited stay available to it.
		$own = array();
		if($exclude_container > 0) {
			$rec = $app->db->queryOneRecord("SELECT port_map FROM container_instance WHERE container_id = ?", $exclude_container);
			if(is_array($rec)) foreach(container_spec::parse_port_map($rec['port_map']) as $p) $own[] = intval($p['host']);
		}
		if($exclude_deployment > 0) {
			$rec = $app->db->queryOneRecord("SELECT port_map FROM container_deployment WHERE deployment_id = ?", $exclude_deployment);
			if(is_array($rec)) foreach(container_compose::parse_port_map($rec['port_map']) as $p) $own[] = intval($p);
		}
		foreach(self::proxied_ports($server_id) as $p) {
			if(!in_array($p, $own)) $used[] = $p;
		}
		foreach(self::foreign_ports($server_id) as $p) $used[] = $p;
		return $used;
	}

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
		// an app of the app installer uses up to four consecutive ports
		if($has('appinstaller_instance')) {
			foreach((array)$app->db->queryAllRecords('SELECT port FROM appinstaller_instance WHERE server_id = ? AND port > 0', $server_id) as $r) {
				for($i = 0; $i < 4; $i++) $ports[intval($r['port']) + $i] = true;
			}
		}
		if($has('dbversions_database')) {
			foreach((array)$app->db->queryAllRecords('SELECT host_port FROM dbversions_database WHERE server_id = ? AND host_port > 0', $server_id) as $r) $ports[intval($r['host_port'])] = true;
		}
		return array_keys($ports);
	}

	/**
	 * Local ports the websites of a server send requests to: redirect type "proxy" and
	 * proxy_pass/grpc_pass in the nginx directives (as written by "Website auf Container
	 * leiten", the deployments, the app installer and the proxyhosts extension).
	 */
	public static function proxied_ports($server_id) {
		global $app;
		$ports = array();
		$hosts = array('127\\.0\\.0\\.1', 'localhost', '\\[::1\\]');
		$bind = self::bind_ip($server_id);
		if($bind != '127.0.0.1') $hosts[] = preg_quote($bind, '~');
		$re = '~://(?:'.implode('|', $hosts).'):([0-9]{1,5})(?![0-9])~i';
		$rows = $app->db->queryAllRecords("SELECT redirect_type, redirect_path, nginx_directives FROM web_domain WHERE server_id = ? AND (redirect_type = 'proxy' OR nginx_directives LIKE '%\\_pass%')", $server_id);
		if(!is_array($rows)) return $ports;
		foreach($rows as $r) {
			$text = ($r['redirect_type'] == 'proxy' ? $r['redirect_path'] : '')."\n".$r['nginx_directives'];
			if(preg_match_all($re, $text, $m)) foreach($m[1] as $p) $ports[intval($p)] = true;
		}

		// locations of the proxyhosts extension are not part of the website record
		$local = array('127.0.0.1', 'localhost', '::1', '[::1]', $bind);
		// (queryOneRecord() appends a LIMIT, which SHOW TABLES does not accept)
		$has = $app->db->queryAllRecords("SHOW TABLES LIKE 'proxyhosts_host'");
		if(is_array($has) && !empty($has)) {
			$rows = $app->db->queryAllRecords("SELECT forward_host, forward_port, locations FROM proxyhosts_host WHERE server_id = ?", $server_id);
			if(is_array($rows)) foreach($rows as $r) {
				if(in_array(strtolower((string)$r['forward_host']), $local) && intval($r['forward_port']) > 0) $ports[intval($r['forward_port'])] = true;
				$locations = json_decode((string)$r['locations'], true);
				if(is_array($locations)) foreach($locations as $l) {
					if(is_array($l) && isset($l['host'], $l['port']) && in_array(strtolower((string)$l['host']), $local) && intval($l['port']) > 0) $ports[intval($l['port'])] = true;
				}
			}
		}
		return array_keys($ports);
	}

	/**
	 * A container gave up host ports (deleted, or its ports changed): take back the redirect
	 * "Website auf Container leiten" set when it points to one of them. Without this the
	 * website keeps proxying to a port that the next container, maybe of another client, gets.
	 */
	public static function release_container_proxy($parent_domain_id, $server_id, $freed_ports) {
		global $app;
		if(empty($freed_ports)) return false;
		$site = $app->db->queryOneRecord("SELECT domain_id, redirect_type, redirect_path, nginx_directives FROM web_domain WHERE domain_id = ?", $parent_domain_id);
		if(!is_array($site)) return false;
		$bind = self::bind_ip($server_id);
		$block = self::proxy_block_find($site['nginx_directives']);
		if($block) {
			foreach($freed_ports as $port) {
				if($block['url'] == 'http://'.$bind.':'.intval($port).'/') return self::site_proxy_clear($site['domain_id']);
			}
			return false;
		}
		// redirect type "proxy" set by a version before 1.2.0
		if($site['redirect_type'] != 'proxy') return false;
		foreach($freed_ports as $port) {
			if($site['redirect_path'] == 'http://'.$bind.':'.intval($port).'/') {
				$app->db->datalogUpdate('web_domain', array('redirect_type' => '', 'redirect_path' => ''), 'domain_id', $site['domain_id']);
				return true;
			}
		}
		return false;
	}

	/** Per container RAM/CPU limits of the logged in client (-1 = unlimited) */
	public static function client_limits() {
		global $app;
		if($app->auth->is_admin()) return array('mem' => -1, 'cpu' => -1);
		$gid = $app->functions->intval($_SESSION['s']['user']['default_group']);
		$c = $app->db->queryOneRecord("SELECT client.limit_container_ram, client.limit_container_cpu FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", $gid);
		if(!is_array($c)) return array('mem' => -1, 'cpu' => -1);
		return array('mem' => intval($c['limit_container_ram']), 'cpu' => intval($c['limit_container_cpu']));
	}

	public static function bind_ip($server_id) {
		global $app;
		$cfg = $app->db->queryOneRecord("SELECT bind_ip FROM container_server WHERE server_id = ?", $server_id);
		return ($cfg && $cfg['bind_ip'] != '') ? $cfg['bind_ip'] : '127.0.0.1';
	}

	public static function is_nginx($server_id) {
		global $app;
		$app->uses('getconf');
		$web = $app->getconf->get_server_config($server_id, 'web');
		return (isset($web['server_type']) && $web['server_type'] == 'nginx');
	}

	public static function default_proxy_directives() {
		return "proxy_http_version 1.1;\nproxy_set_header Host \$host;\nproxy_set_header X-Real-IP \$remote_addr;\nproxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\nproxy_set_header X-Forwarded-Proto \$scheme;\nproxy_set_header Upgrade \$http_upgrade;\nproxy_set_header Connection \"upgrade\";\nproxy_read_timeout 300s;";
	}

	// ------------------------------------------------------------------ website forwarding
	//
	// Up to 1.1.3 the website got the redirect type "proxy". With it the nginx template of
	// ISPConfig drops the whole block with access_log, error_log and the nginx directives of
	// the website, so a forwarded website had no log of its own (statistics, traffic, Fail2ban).
	// Since 1.2.0 the forwarding is a marked block in the nginx directives of the website with
	// "location ^~ /": the vhost keeps its logs, the Let's Encrypt location of the template
	// (longer prefix) stays local. Same approach as the proxyhosts extension.

	const PROXY_BEGIN = '# container:proxy begin';
	const PROXY_END = '# container:proxy end';

	/**
	 * The block for the nginx directives. $owner: "c<container_id>" or "d<deployment_id>",
	 * $snippet_id: directive snippet the website had before (restored with the forwarding).
	 */
	public static function proxy_block($owner, $url, $snippet_id = 0) {
		$url = rtrim((string)$url, '/');
		$lines = array(
			self::PROXY_BEGIN.' '.$owner.' '.$url.' snippet='.intval($snippet_id),
			'# managed by the ISPConfig extension "container": set and removed with the website forwarding',
			// locations of the template that would answer instead of the container
			'location = /favicon.ico { ##delete##', '}',
			'location = /robots.txt { ##delete##', '}',
			'location /stats/ { ##delete##', '}',
			'location ^~ /awstats-icon { ##delete##', '}',
			'location ^~ / {',
			'    proxy_pass '.$url.';',
		);
		foreach(explode("\n", self::default_proxy_directives()) as $l) $lines[] = '    '.$l;
		$lines[] = '}';
		$lines[] = self::PROXY_END;
		return implode("\n", $lines);
	}

	/** The forwarding block in nginx directives: null or array(owner, url (with trailing /), snippet, text) */
	public static function proxy_block_find($directives) {
		$re = '~^'.preg_quote(self::PROXY_BEGIN, '~').' ([cd][0-9]+) (\S+) snippet=([0-9]+)[ \t]*\r?\n.*?^'.preg_quote(self::PROXY_END, '~').'[ \t]*(?:\r?\n|$)~ms';
		if(!preg_match($re, (string)$directives, $m)) return null;
		return array('owner' => $m[1], 'url' => rtrim($m[2], '/').'/', 'snippet' => intval($m[3]), 'text' => $m[0]);
	}

	public static function proxy_block_remove($directives) {
		$b = self::proxy_block_find($directives);
		return $b ? trim(str_replace($b['text'], '', (string)$directives)) : (string)$directives;
	}

	/**
	 * Sends the website to $url. Replaces a forwarding of this extension (block or the redirect
	 * type "proxy" of older versions). Returns ok | conflict (own nginx directives of the website
	 * already have a location for /, nginx would refuse the vhost).
	 */
	public static function site_proxy_set($domain_id, $owner, $url) {
		global $app;
		$site = $app->db->queryOneRecord("SELECT domain_id, redirect_type, redirect_path, proxy_directives, nginx_directives, directive_snippets_id FROM web_domain WHERE domain_id = ?", $domain_id);
		if(!is_array($site)) return 'conflict';
		$b = self::proxy_block_find($site['nginx_directives']);
		$rest = self::proxy_block_remove($site['nginx_directives']);
		if(preg_match('~^[ \t]*location[ \t]+(?:\^\~[ \t]+)?/[ \t]*\{~m', $rest)) return 'conflict';
		// a directive snippet would make ISPConfig ignore the nginx directives: off while forwarded
		$snippet = $b ? $b['snippet'] : intval($site['directive_snippets_id']);
		$upd = array('nginx_directives' => trim(self::proxy_block($owner, $url, $snippet)."\n".$rest), 'directive_snippets_id' => 0);
		if($site['redirect_type'] != '') { $upd['redirect_type'] = ''; $upd['redirect_path'] = ''; }
		if(trim((string)$site['proxy_directives']) == self::default_proxy_directives()) $upd['proxy_directives'] = '';
		$app->db->datalogUpdate('web_domain', $upd, 'domain_id', $site['domain_id']);
		return 'ok';
	}

	/** Removes the forwarding block of a website (and gives it its directive snippet back). */
	public static function site_proxy_clear($domain_id) {
		global $app;
		$site = $app->db->queryOneRecord("SELECT domain_id, nginx_directives, directive_snippets_id FROM web_domain WHERE domain_id = ?", $domain_id);
		if(!is_array($site)) return false;
		$b = self::proxy_block_find($site['nginx_directives']);
		if(!$b) return false;
		$upd = array('nginx_directives' => self::proxy_block_remove($site['nginx_directives']));
		if($b['snippet'] > 0 && intval($site['directive_snippets_id']) == 0) {
			$snip = $app->db->queryOneRecord("SELECT directive_snippets_id FROM directive_snippets WHERE directive_snippets_id = ? AND type = 'nginx' AND active = 'y'", $b['snippet']);
			if(is_array($snip)) $upd['directive_snippets_id'] = $b['snippet'];
		}
		$app->db->datalogUpdate('web_domain', $upd, 'domain_id', $site['domain_id']);
		return true;
	}

	/** Is the website forwarded to $url by $owner (block), or by the redirect type "proxy" of older versions? */
	public static function site_proxy_is($site, $owner, $url) {
		$b = self::proxy_block_find(isset($site['nginx_directives']) ? $site['nginx_directives'] : '');
		if($b) return ($b['owner'] == $owner && rtrim($b['url'], '/') == rtrim((string)$url, '/'));
		return ($site['redirect_type'] == 'proxy' && rtrim((string)$site['redirect_path'], '/') == rtrim((string)$url, '/'));
	}

	/**
	 * Websites that are still forwarded with the redirect type "proxy" by a container or a
	 * deployment get the block instead (called by the installer on the master after an update).
	 * Returns the number of changed websites.
	 */
	public static function migrate_legacy_proxies() {
		global $app;
		$n = 0;
		$rows = $app->db->queryAllRecords("SELECT c.container_id, c.server_id, c.port_map, c.proxy_port, w.domain_id, w.redirect_path FROM container_instance c INNER JOIN web_domain w ON w.domain_id = c.parent_domain_id WHERE c.proxy_port > 0 AND w.redirect_type = 'proxy'");
		foreach((array)$rows as $r) {
			$bind = self::bind_ip($r['server_id']);
			foreach(container_spec::parse_port_map($r['port_map']) as $p) {
				if($p['proto'] != 'tcp' || $p['container'] != $r['proxy_port']) continue;
				$url = 'http://'.$bind.':'.$p['host'].'/';
				if($r['redirect_path'] == $url && self::site_proxy_set($r['domain_id'], 'c'.intval($r['container_id']), $url) == 'ok') $n++;
			}
		}
		$rows = $app->db->queryAllRecords("SELECT d.*, w.redirect_path FROM container_deployment d INNER JOIN web_domain w ON w.domain_id = d.parent_domain_id WHERE d.proxy_managed = 'y' AND w.redirect_type = 'proxy'");
		foreach((array)$rows as $r) {
			$url = self::deployment_proxy_url($r);
			if($url !== '' && $r['redirect_path'] == $url && self::site_proxy_set($r['parent_domain_id'], 'd'.intval($r['deployment_id']), $url) == 'ok') $n++;
		}
		return $n;
	}

	/** Proxy URL of a deployment, '' when it does not use ${PROXY_PORT} */
	public static function deployment_proxy_url($rec) {
		$map = container_compose::parse_port_map($rec['port_map']);
		if(!isset($map['PROXY_PORT'])) return '';
		return ($rec['container_ssl'] == 'y' ? 'https' : 'http').'://'.self::bind_ip($rec['server_id']).':'.$map['PROXY_PORT'].'/';
	}

	/**
	 * Points the website to ${PROXY_PORT} of the deployment (nginx redirect
	 * type "proxy") or removes that redirect again. Only touches websites
	 * without a redirect or with the redirect this deployment set.
	 * Returns ok|apache|conflict|none
	 */
	public static function sync_deployment_proxy($deployment_id, $remove = false) {
		global $app;
		$rec = $app->db->queryOneRecord("SELECT * FROM container_deployment WHERE deployment_id = ?", $deployment_id);
		if(!is_array($rec)) return 'none';
		$site = $app->db->queryOneRecord("SELECT domain_id, server_id, redirect_type, redirect_path, proxy_directives, nginx_directives FROM web_domain WHERE domain_id = ?", $rec['parent_domain_id']);
		if(!is_array($site)) return 'none';
		if(!self::is_nginx($site['server_id'])) return 'apache';

		$want = (!$remove && $rec['active'] == 'y') ? self::deployment_proxy_url($rec) : '';
		$owner = 'd'.intval($deployment_id);
		$bind = preg_quote(self::bind_ip($rec['server_id']), '~');
		$block = self::proxy_block_find($site['nginx_directives']);
		$ours_block = ($block && $block['owner'] == $owner);
		// redirect type "proxy" set by a version before 1.2.0
		$ours_legacy = ($rec['proxy_managed'] == 'y' && $site['redirect_type'] == 'proxy' && preg_match('~^https?://'.$bind.':[0-9]+/$~', $site['redirect_path']));

		if($want !== '') {
			if(($site['redirect_type'] != '' && !$ours_legacy) || ($block && !$ours_block)) return 'conflict';
			if(!($ours_block && rtrim($block['url'], '/') == rtrim($want, '/'))) {
				if(self::site_proxy_set($site['domain_id'], $owner, $want) != 'ok') return 'conflict';
			}
			if($rec['proxy_managed'] != 'y') $app->db->query("UPDATE container_deployment SET proxy_managed = 'y' WHERE deployment_id = ?", $deployment_id);
			return 'ok';
		}
		if($ours_block) {
			self::site_proxy_clear($site['domain_id']);
		} elseif($ours_legacy) {
			$app->db->datalogUpdate('web_domain', array('redirect_type' => '', 'redirect_path' => ''), 'domain_id', $site['domain_id']);
		}
		if($rec['proxy_managed'] == 'y') $app->db->query("UPDATE container_deployment SET proxy_managed = 'n' WHERE deployment_id = ?", $deployment_id);
		return 'none';
	}

	/**
	 * Explains an empty website list: no server enabled for containers,
	 * or no website of the user on an enabled server. '' when sites exist.
	 */
	public static function no_sites_hint($wb) {
		global $app;
		$app->uses('tform');
		$cnt = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM web_domain, container_server WHERE web_domain.type = 'vhost' AND container_server.server_id = web_domain.server_id AND container_server.active = 'y' AND ".$app->tform->getAuthSQL('r', 'web_domain'));
		if($cnt['cnt'] > 0) return '';
		$enabled = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM container_server WHERE active = 'y'");
		if($enabled['cnt'] == 0) {
			if($app->auth->is_admin()) {
				return $wb['no_server_admin_txt'].' <a href="#" data-load-content="container/container_server_edit.php">'.$wb['no_server_link_txt'].'</a>';
			}
			return $wb['no_server_client_txt'];
		}
		return $wb['no_sites_txt'];
	}

	public static function bytes($b) {
		$b = (float)$b;
		$u = array('B', 'KiB', 'MiB', 'GiB', 'TiB');
		$i = 0;
		while($b >= 1024 && $i < count($u) - 1) { $b /= 1024; $i++; }
		return number_format($b, $i > 0 ? 1 : 0, ',', '.').' '.$u[$i];
	}

	/** loads a module language file into an array */
	public static function wordbook($name) {
		global $app;
		$wb = array();
		$f = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_'.$name.'.lng';
		if(!file_exists($f)) $f = 'lib/lang/en_'.$name.'.lng';
		include $f;
		return $wb;
	}
}
