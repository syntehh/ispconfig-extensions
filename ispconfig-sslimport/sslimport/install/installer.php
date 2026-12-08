<?php

/**
 * Installer class of the ISPConfig extension "sslimport" (called by the extension framework
 * and by install.sh). The extension has no database tables; it only places panel files and
 * whitelists its form fields for PHPIDS.
 */
class sslimport_installer extends extension_installer_base {

	const IDS_BEGIN = '# sslimport:begin (managed by the extension "sslimport", do not edit)';
	const IDS_END = '# sslimport:end';

	private $ids_lines = array(
		'user:/sslimport/ajax.php:POST.password',
		'user:/sslimport/ajax.php:POST.existing_key',
		'user:/sslimport/ajax.php:POST.existing_csr',
		'user:/sslimport/ajax.php:POST.key',
		'user:/sslimport/ajax.php:POST.cert',
		'user:/sslimport/ajax.php:POST.bundle',
		'user:/sslimport/ajax.php:POST.name',
		'user:/sites/web_vhost_domain_edit.php:POST.sslimport_store_name',
		'user:/sites/web_vhost_domain_edit.php:POST.ssl_key',
		'user:/sites/web_vhost_domain_edit.php:POST.ssl_cert',
		'user:/sites/web_vhost_domain_edit.php:POST.ssl_bundle',
		'user:/sites/web_vhost_domain_edit.php:POST.ssl_request',
	);

	public function install($name = 'sslimport') {
		$this->ids_whitelist_add();
	}

	public function update($name = 'sslimport') {
		$this->ids_whitelist_add();
	}

	public function uninstall($name = 'sslimport') {
		$this->ids_whitelist_remove();
	}

	public function enable($name = 'sslimport') {
		global $app;
		if(!is_dir($this->ispconfig_dir.'/interface/web/sites')) return; // server without panel
		$app->extension_installer->enable_files('sslimport');
	}

	public function disable($name = 'sslimport') {
		global $app;
		if(!is_dir($this->ispconfig_dir.'/interface/web/sites')) return;
		$app->extension_installer->disable_files('sslimport');
	}

	/**
	 * ISPConfig reads ids.whitelist.custom instead of ids.whitelist when it exists,
	 * so a new custom file starts as a copy of the default list.
	 */
	private function ids_whitelist_add() {
		$sec = $this->ispconfig_dir.'/security';
		if(!is_dir($sec)) return;
		$custom = $sec.'/ids.whitelist.custom';
		if(is_file($custom) && !is_link($custom)) $content = file_get_contents($custom);
		elseif(is_file($sec.'/ids.whitelist')) $content = file_get_contents($sec.'/ids.whitelist');
		else $content = '';
		$content = $this->strip_block($content);
		$content = rtrim($content, "\n")."\n".self::IDS_BEGIN."\n".implode("\n", $this->ids_lines)."\n".self::IDS_END."\n";
		$this->write_atomic($custom, $content);
	}

	/** remove the block; delete the custom file if it is again just the default list */
	private function ids_whitelist_remove() {
		$sec = $this->ispconfig_dir.'/security';
		$custom = $sec.'/ids.whitelist.custom';
		if(!is_file($custom) || is_link($custom)) return;
		$content = $this->strip_block(file_get_contents($custom));
		$default = is_file($sec.'/ids.whitelist') ? file_get_contents($sec.'/ids.whitelist') : null;
		if($default !== null && rtrim($content, "\n") === rtrim($default, "\n")) {
			unlink($custom);
			return;
		}
		$this->write_atomic($custom, $content);
	}

	private function write_atomic($file, $content) {
		$tmp = $file.'.sslimport-'.getmypid();
		@unlink($tmp);
		if(file_put_contents($tmp, $content, LOCK_EX) === false) return;
		@chown($tmp, 'root');
		@chgrp($tmp, 'ispconfig');
		@chmod($tmp, 0640);
		rename($tmp, $file);
	}

	private function strip_block($content) {
		return preg_replace('/^'.preg_quote(self::IDS_BEGIN, '/').'\n.*?^'.preg_quote(self::IDS_END, '/').'\n?/ms', '', $content);
	}
}
