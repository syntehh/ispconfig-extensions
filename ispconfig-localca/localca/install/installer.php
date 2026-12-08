<?php
/**
 * Installer class of the ISPConfig extension "localca".
 */

class localca_installer extends extension_installer_base {

	const STATE_DIR = '/var/lib/ispconfig-localca';

	public function install($name = 'localca') {
		$this->create_dirs();
	}

	public function update($name = 'localca') {
		$this->create_dirs();
	}

	public function uninstall($name = 'localca') {
		// remove the CA from the trust store of this server; the key is archived by install.sh
		foreach(glob('/usr/local/share/ca-certificates/ispconfig-localca-*.crt') as $f) @unlink($f);
		foreach(glob('/etc/pki/ca-trust/source/anchors/ispconfig-localca-*.crt') as $f) @unlink($f);
		if(is_executable('/usr/sbin/update-ca-certificates')) exec('/usr/sbin/update-ca-certificates --fresh >/dev/null 2>&1');
		elseif(is_executable('/usr/bin/update-ca-trust')) exec('/usr/bin/update-ca-trust extract >/dev/null 2>&1');
	}

	public function enable($name = 'localca') {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->enable_files('localca');
		$dir = $this->ispconfig_dir.'/interface/web/localca';
		if(is_dir($dir)) {
			exec('find '.escapeshellarg($dir).' -type d -exec chmod 750 {} +');
			exec('find '.escapeshellarg($dir).' -type f -exec chmod 640 {} +');
			exec('chown -R ispconfig:ispconfig '.escapeshellarg($dir));
		}
		$dir = $this->ispconfig_dir.'/server/lib/localca';
		if(is_dir($dir)) {
			exec('find '.escapeshellarg($dir).' -type d -exec chmod 750 {} +');
			exec('find '.escapeshellarg($dir).' -type f -exec chmod 640 {} +');
			exec('chown -R root:root '.escapeshellarg($dir));
		}
	}

	public function disable($name = 'localca') {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->disable_files('localca');
	}

	private function create_dirs() {
		foreach(array(self::STATE_DIR => 0700, self::STATE_DIR.'/tmp' => 0700) as $dir => $mode) {
			if(!is_dir($dir)) mkdir($dir, $mode, true);
			chown($dir, 'root');
			chgrp($dir, 'root');
			chmod($dir, $mode);
		}
	}
}
