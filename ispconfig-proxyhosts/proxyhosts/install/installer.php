<?php
/**
 * ISPConfig extension "proxyhosts" - installer class (ISPConfig 3.3 extension framework)
 *
 * Runs on every server (as root). Besides the files of file.list it installs the nginx support
 * files the generated configuration refers to:
 *   /etc/nginx/conf.d/ispconfig-proxyhosts.conf        map for WebSockets, cache zone (http context)
 *   /etc/nginx/ispconfig-proxyhosts/block-exploits.conf "Exploits blockieren"
 *   /etc/nginx/ispconfig-proxyhosts/{htpasswd,sites}/   written by the server plugin
 *   /var/cache/nginx/ispconfig-proxyhosts/              cache of "Assets cachen"
 */

class proxyhosts_installer extends extension_installer_base {

	const HTTP_CONF = '/etc/nginx/conf.d/ispconfig-proxyhosts.conf';
	const ETC_DIR = '/etc/nginx/ispconfig-proxyhosts';
	const CACHE_DIR = '/var/cache/nginx/ispconfig-proxyhosts';

	private function ext_dir($name) {
		return $this->extension_basedir.'/'.$name;
	}

	private function has_nginx() {
		return is_dir('/etc/nginx') && (is_executable('/usr/sbin/nginx') || is_executable('/usr/bin/nginx'));
	}

	private function nginx_user() {
		$user = 'www-data';
		if(is_readable('/etc/nginx/nginx.conf') && preg_match('/^\s*user\s+([a-z_][a-z0-9_-]*)/mi', file_get_contents('/etc/nginx/nginx.conf'), $m)) {
			$user = $m[1];
		}
		if(function_exists('posix_getpwnam') && !posix_getpwnam($user)) $user = 'www-data';
		return $user;
	}

	private function nginx_group() {
		$group = 'www-data';
		if(is_readable('/etc/nginx/nginx.conf') && preg_match('/^\s*user\s+([a-z_][a-z0-9_-]*)(?:\s+([a-z_][a-z0-9_-]*))?\s*;/mi', file_get_contents('/etc/nginx/nginx.conf'), $m)) {
			$group = (isset($m[2]) && $m[2] !== '') ? $m[2] : $m[1];
		}
		if(function_exists('posix_getgrnam') && !posix_getgrnam($group)) $group = 'www-data';
		return $group;
	}

	private function nginx_ok(&$out) {
		$out = array();
		$rc = 0;
		exec('nginx -t 2>&1', $out, $rc);
		return $rc === 0;
	}

	private function nginx_reload() {
		$rc = 0; $out = array();
		if(is_dir('/run/systemd/system')) exec('systemctl reload nginx 2>&1', $out, $rc);
		else exec('service nginx reload 2>&1 || /etc/init.d/nginx reload 2>&1', $out, $rc);
		return $rc === 0;
	}

	/** Installs or refreshes the nginx support files. Returns false (and restores) if nginx rejects them. */
	private function install_nginx_files($name) {
		global $app;
		if(!$this->has_nginx()) return true;
		$src = $this->ext_dir($name).'/server/conf';
		$group = $this->nginx_group();
		foreach(array(self::ETC_DIR, self::ETC_DIR.'/htpasswd', self::ETC_DIR.'/sites') as $dir) {
			if(is_link($dir)) unlink($dir);
			if(!is_dir($dir)) mkdir($dir, 0750, true);
			chown($dir, 'root'); chgrp($dir, $group); chmod($dir, 0750);
		}
		// /var/cache/nginx does not exist on every distribution; nginx workers must be able to traverse it
		if(!is_dir(dirname(self::CACHE_DIR))) mkdir(dirname(self::CACHE_DIR), 0755, true);
		$parent_mode = fileperms(dirname(self::CACHE_DIR)) & 0777;
		if(($parent_mode & 0001) === 0 && fileowner(dirname(self::CACHE_DIR)) === 0) chmod(dirname(self::CACHE_DIR), $parent_mode | 0711);
		if(!is_dir(self::CACHE_DIR)) mkdir(self::CACHE_DIR, 0700, true);
		chown(self::CACHE_DIR, $this->nginx_user());
		chmod(self::CACHE_DIR, 0700);

		$old_http = is_file(self::HTTP_CONF) ? file_get_contents(self::HTTP_CONF) : null;
		$old_block = is_file(self::ETC_DIR.'/block-exploits.conf') ? file_get_contents(self::ETC_DIR.'/block-exploits.conf') : null;
		copy($src.'/proxyhosts-http.conf', self::HTTP_CONF);
		chmod(self::HTTP_CONF, 0644);
		copy($src.'/block-exploits.conf', self::ETC_DIR.'/block-exploits.conf');
		chown(self::ETC_DIR.'/block-exploits.conf', 'root'); chgrp(self::ETC_DIR.'/block-exploits.conf', $group);
		chmod(self::ETC_DIR.'/block-exploits.conf', 0640);

		$out = array();
		if(!$this->nginx_ok($out)) {
			if($old_http !== null) file_put_contents(self::HTTP_CONF, $old_http); else @unlink(self::HTTP_CONF);
			if($old_block !== null) file_put_contents(self::ETC_DIR.'/block-exploits.conf', $old_block);
			$msg = 'proxyhosts: nginx rejected the support files, restored: '.implode(' ', $out);
			if(isset($app) && is_object($app)) $app->log($msg, LOGLEVEL_WARN);
			echo $msg."\n";
			return false;
		}
		if($old_http !== file_get_contents(self::HTTP_CONF) || $old_block !== file_get_contents(self::ETC_DIR.'/block-exploits.conf')) {
			$this->nginx_reload();
		}
		return true;
	}

	public function install($name = 'proxyhosts') {
		return $this->install_nginx_files($name);
	}

	public function update($name = 'proxyhosts') {
		return $this->install_nginx_files($name);
	}

	public function enable($name = 'proxyhosts') {
		global $app;
		$app->load('extension_installer');
		$ei = new extension_installer();
		$ok = $ei->enable_files($name);
		if(!$ok) {
			foreach($ei->getErrors() as $e) echo $e."\n";
		}
		$this->install_nginx_files($name);
		return $ok;
	}

	public function disable($name = 'proxyhosts') {
		global $app;
		// The nginx support files stay: existing proxy hosts refer to them and must keep working.
		$app->load('extension_installer');
		$ei = new extension_installer();
		return $ei->disable_files($name);
	}

	/**
	 * Removes the nginx support files, but only when no website refers to them any more
	 * (install.sh checks this before and asks for --force).
	 */
	public function uninstall($name = 'proxyhosts') {
		global $app;
		$in_use = false;
		$rec = @$app->db->queryOneRecord("SELECT COUNT(*) AS n FROM proxyhosts_host");
		if($rec && (int)$rec['n'] > 0) $in_use = true;
		// websites whose vhost still refers to the support files (e.g. after an uninstall --force and a reinstall)
		$refs = array();
		foreach(array_merge(glob('/etc/nginx/sites-enabled/*') ?: array(), glob('/etc/nginx/sites-available/*.vhost') ?: array()) as $f) {
			if(!is_file($f)) continue;
			$c = @file_get_contents($f);
			if($c !== false && preg_match('/ispconfig-proxyhosts|proxyhosts_connection_upgrade|proxyhosts_assets/', $c)) $refs[] = basename($f);
		}
		if(!empty($refs)) {
			$in_use = true;
			echo "proxyhosts: still referenced by: ".implode(', ', array_unique($refs))."\n";
		}
		if($in_use) {
			echo "proxyhosts: proxy hosts still exist, the nginx support files under ".self::ETC_DIR." and ".self::HTTP_CONF." are kept.\n";
			return true;
		}
		@unlink(self::HTTP_CONF);
		if(is_dir(self::ETC_DIR) && !is_link(self::ETC_DIR)) exec('rm -rf '.escapeshellarg(self::ETC_DIR));
		if(is_dir(self::CACHE_DIR) && !is_link(self::CACHE_DIR)) exec('rm -rf '.escapeshellarg(self::CACHE_DIR));
		$out = array();
		if($this->has_nginx() && $this->nginx_ok($out)) $this->nginx_reload();
		return true;
	}
}
