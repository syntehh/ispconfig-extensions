<?php
/**
 * ISPConfig extension "proxyhosts" - server plugin
 *
 * Reacts to changes of proxyhosts_host (sys_datalog) and of websites:
 *  - writes the htpasswd file of a proxy host (Basic Auth),
 *  - writes the include file with the reverse proxy locations of a normal website,
 *  - removes both when the proxy host or the website is deleted,
 *  - answers the remote action "proxyhosts_test" (Ziel testen on servers without panel).
 *
 * The nginx configuration of a proxy host itself lives in web_domain.nginx_directives and is
 * written by the core nginx plugin.
 */

class proxyhosts_plugin {

	var $plugin_name = 'proxyhosts_plugin';
	var $class_name = 'proxyhosts_plugin';

	function onInstall() {
		global $conf;
		return ($conf['services']['web'] == true);
	}

	function onLoad() {
		global $app;
		$app->plugins->registerEvent('proxyhosts_host_insert', $this->plugin_name, 'host_changed');
		$app->plugins->registerEvent('proxyhosts_host_update', $this->plugin_name, 'host_changed');
		$app->plugins->registerEvent('proxyhosts_host_delete', $this->plugin_name, 'host_deleted');
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'web_domain_deleted');
		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'web_domain_updated');
		$app->plugins->registerAction('proxyhosts_test', $this->plugin_name, 'test_action');
	}

	private function lib() {
		if(!class_exists('proxyhosts_conf')) {
			require_once '/usr/local/ispconfig/extensions/proxyhosts/lib/proxyhosts_conf.inc.php';
		}
	}

	/** Group of the nginx worker processes (reads the htpasswd files). */
	private function nginx_group() {
		$group = 'www-data';
		$conf_file = '/etc/nginx/nginx.conf';
		if(is_readable($conf_file) && preg_match('/^\s*user\s+([a-z_][a-z0-9_-]*)(?:\s+([a-z_][a-z0-9_-]*))?\s*;/mi', file_get_contents($conf_file), $m)) {
			$group = isset($m[2]) && $m[2] !== '' ? $m[2] : $m[1];
			if(function_exists('posix_getgrnam') && !posix_getgrnam($group)) {
				$group = 'www-data';
			}
		}
		return $group;
	}

	private function ensure_dirs() {
		$this->lib();
		$base = proxyhosts_conf::ETC_DIR;
		foreach(array($base, $base.'/htpasswd', $base.'/sites') as $dir) {
			if(is_link($dir)) @unlink($dir);
			if(!is_dir($dir)) mkdir($dir, 0750, true);
			chown($dir, 'root');
			chgrp($dir, $this->nginx_group());
			chmod($dir, 0750);
		}
	}

	/** Writes a root owned file atomically (temp file in the same directory, rename). Returns true if the content changed. */
	private function write_file($path, $content, $mode = 0640) {
		$old = (is_file($path) && !is_link($path)) ? file_get_contents($path) : null;
		if($old === $content) return false;
		$dir = dirname($path);
		$tmp = tempnam($dir, '.ph');
		if($tmp === false) return false;
		chmod($tmp, $mode);
		chown($tmp, 'root');
		chgrp($tmp, $this->nginx_group());
		file_put_contents($tmp, $content);
		if(is_link($path)) @unlink($path);
		rename($tmp, $path);
		return true;
	}

	private function remove_file($path) {
		if(is_link($path) || is_file($path)) {
			unlink($path);
			return true;
		}
		return false;
	}

	private function nginx_test(&$output) {
		$output = array();
		$retval = 0;
		exec('nginx -t 2>&1', $output, $retval);
		return $retval === 0;
	}

	private function set_config_error($domain_id, $message) {
		global $app, $conf;
		$domain_id = (int)$domain_id;
		$rec = $app->dbmaster->queryOneRecord('SELECT status_id FROM proxyhosts_status WHERE domain_id = ?', $domain_id);
		if($rec) {
			$app->dbmaster->query('UPDATE proxyhosts_status SET config_error = ? WHERE status_id = ?', $message, $rec['status_id']);
		} else {
			$app->dbmaster->query('INSERT INTO proxyhosts_status (server_id, domain_id, state, config_error, locations_state) VALUES (?, ?, ?, ?, ?)', (int)$conf['server_id'], $domain_id, 'unknown', $message, '');
		}
	}

	// ------------------------------------------------------------------ events

	function host_changed($event_name, $data) {
		global $app, $conf;
		$this->lib();
		$row = $data['new'];
		if((int)$row['server_id'] !== (int)$conf['server_id']) return;
		$domain_id = (int)$row['domain_id'];
		if($domain_id < 1) return;

		$web = $app->db->queryOneRecord('SELECT domain_id, active FROM web_domain WHERE domain_id = ?', $domain_id);
		$this->ensure_dirs();
		$settings = proxyhosts_conf::row_to_settings($row);
		$reload = false;

		// Re-validate everything that ends up in files (structure only, the target policy is the panel's job)
		list($clean, $errors) = proxyhosts_conf::validate_settings($settings, $row['mode'] === 'site' ? 'site' : 'host', array('is_admin' => true, 'check_policy' => false));
		if(!empty($errors)) {
			$msg = 'proxyhosts: invalid record for website '.$domain_id.': '.json_encode($errors);
			$app->log($msg, LOGLEVEL_WARN);
			$this->set_config_error($domain_id, $msg);
			return;
		}

		// htpasswd (proxy host only)
		$htpasswd = proxyhosts_conf::htpasswd_path($domain_id);
		if($row['mode'] === 'host' && !empty($clean['auth_users'])) {
			if($this->write_file($htpasswd, proxyhosts_conf::htpasswd_content($clean['auth_users']), 0640)) {
				$app->log('proxyhosts: wrote '.$htpasswd, LOGLEVEL_DEBUG);
			}
		} else {
			$this->remove_file($htpasswd);
		}

		// include with the locations of a normal website
		$include = proxyhosts_conf::site_include_path($domain_id);
		$want_include = ($row['mode'] === 'site' && $row['active'] === 'y' && !empty($clean['locations']) && $web);
		if($want_include) {
			$old = is_file($include) ? file_get_contents($include) : null;
			$content = proxyhosts_conf::site_include($clean, $domain_id);
			if($this->write_file($include, $content, 0640)) {
				$out = array();
				if(!$this->nginx_test($out)) {
					// restore the previous state so nginx keeps running
					if($old !== null) $this->write_file($include, $old, 0640);
					else $this->remove_file($include);
					$msg = implode("\n", $out);
					$app->log('proxyhosts: nginx rejected the locations of website '.$domain_id.', previous state restored: '.$msg, LOGLEVEL_WARN);
					$app->dbmaster->datalogError('proxyhosts: '.$msg);
					$this->set_config_error($domain_id, $msg);
					return;
				}
				$reload = true;
			}
		} else {
			if($this->remove_file($include)) $reload = true;
		}
		$this->set_config_error($domain_id, '');
		if($reload) $app->services->restartServiceDelayed('httpd', 'reload');
	}

	function host_deleted($event_name, $data) {
		global $app, $conf;
		$this->lib();
		$row = $data['old'];
		if((int)$row['server_id'] !== (int)$conf['server_id']) return;
		$this->cleanup((int)$row['domain_id']);
	}

	function web_domain_deleted($event_name, $data) {
		global $app, $conf;
		if(!isset($data['old']['domain_id'])) return;
		$this->lib();
		$this->cleanup((int)$data['old']['domain_id']);
	}

	/**
	 * A website was updated by the core. If the website is a proxy host whose htpasswd file is missing
	 * (e.g. after a restore), write it again from the local copy of proxyhosts_host.
	 */
	function web_domain_updated($event_name, $data) {
		global $app, $conf;
		if(!isset($data['new']['domain_id'])) return;
		$this->lib();
		$row = $app->db->queryOneRecord('SELECT * FROM proxyhosts_host WHERE domain_id = ?', (int)$data['new']['domain_id']);
		if(!$row || (int)$row['server_id'] !== (int)$conf['server_id']) return;
		$need = false;
		if($row['mode'] === 'host' && $row['auth_users'] !== '' && $row['auth_users'] !== '[]' && !is_file(proxyhosts_conf::htpasswd_path($row['domain_id']))) $need = true;
		if($row['mode'] === 'site' && $row['active'] === 'y' && $row['locations'] !== '' && $row['locations'] !== '[]' && !is_file(proxyhosts_conf::site_include_path($row['domain_id']))) $need = true;
		if($need) $this->host_changed('proxyhosts_host_update', array('new' => $row, 'old' => $row));
	}

	private function cleanup($domain_id) {
		global $app;
		if($domain_id < 1) return;
		$reload = false;
		$this->remove_file(proxyhosts_conf::htpasswd_path($domain_id));
		if($this->remove_file(proxyhosts_conf::site_include_path($domain_id))) $reload = true;
		$app->dbmaster->query('DELETE FROM proxyhosts_status WHERE domain_id = ?', $domain_id);
		if($reload) $app->services->restartServiceDelayed('httpd', 'reload');
	}

	// ------------------------------------------------------------------ remote action

	/**
	 * "Ziel testen" for servers that are not the panel server. action_param is the token of a row in
	 * proxyhosts_test (master) that holds the request; the panel validated the target already.
	 */
	function test_action($action_name, $data) {
		global $app, $conf;
		$this->lib();
		$token = trim((string)$data);
		if(!preg_match('/^[a-f0-9]{32}$/D', $token)) return 'error';
		$rec = $app->dbmaster->queryOneRecord('SELECT * FROM proxyhosts_test WHERE token = ? AND server_id = ?', $token, (int)$conf['server_id']);
		if(!$rec) return 'error';
		$req = json_decode((string)$rec['result'], true);
		if(!is_array($req) || !isset($req['request'])) return 'error';
		$r = $req['request'];
		$res = proxyhosts_conf::probe(isset($r['scheme']) ? $r['scheme'] : 'http', isset($r['host']) ? $r['host'] : '', isset($r['port']) ? $r['port'] : 0, 3.0, isset($r['host_header']) ? $r['host_header'] : '');
		$req['response'] = $res;
		$app->dbmaster->query('UPDATE proxyhosts_test SET result = ? WHERE test_id = ?', json_encode($req), $rec['test_id']);
		return 'ok';
	}
}
