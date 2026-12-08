<?php
/**
 * Installer class of the ISPConfig extension "appinstaller".
 * Called by the ISPConfig extension framework (install_extension / update_extension / ...).
 */

class appinstaller_installer extends extension_installer_base {

	const STATE_DIR = '/var/lib/ispconfig-appinstaller';
	const CACHE_DIR = '/var/cache/ispconfig-appinstaller';

	public function install($name = 'appinstaller') {
		$this->create_dirs();
	}

	public function update($name = 'appinstaller') {
		$this->create_dirs();
	}

	public function uninstall($name = 'appinstaller') {
		// Container apps are stopped by install.sh (uninstall --force) before this is called.
		// Program files in the websites and the app data under private/apps stay where they are.
	}

	public function enable($name = 'appinstaller') {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->enable_files('appinstaller');
		// the panel needs the template/js/css files readable (enable_files copies with 640 for files only)
		$dir = $this->ispconfig_dir.'/interface/web/appinstaller';
		if(is_dir($dir)) {
			exec('find '.escapeshellarg($dir).' -type d -exec chmod 750 {} +');
			exec('find '.escapeshellarg($dir).' -type f -exec chmod 640 {} +');
			exec('chown -R ispconfig:ispconfig '.escapeshellarg($dir));
		}
		$dir = $this->ispconfig_dir.'/server/lib/appinstaller';
		if(is_dir($dir)) {
			exec('find '.escapeshellarg($dir).' -type d -exec chmod 750 {} +');
			exec('find '.escapeshellarg($dir).' -type f -exec chmod 640 {} +');
			exec('chown -R root:root '.escapeshellarg($dir));
		}
	}

	public function disable($name = 'appinstaller') {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->disable_files('appinstaller');
	}

	private function create_dirs() {
		// tools (composer.phar) are run by website users: readable, everything else root only
		$dirs = array(self::STATE_DIR => 0700, self::STATE_DIR.'/apps' => 0700, self::STATE_DIR.'/locks' => 0700, self::STATE_DIR.'/logs' => 0700,
			self::STATE_DIR.'/jobs' => 0700, self::CACHE_DIR => 0755, self::CACHE_DIR.'/downloads' => 0700, self::CACHE_DIR.'/tools' => 0755);
		foreach($dirs as $dir => $mode) {
			if(!is_dir($dir)) mkdir($dir, $mode, true);
			chown($dir, 'root');
			chgrp($dir, 'root');
			chmod($dir, $mode);
		}
	}
}
