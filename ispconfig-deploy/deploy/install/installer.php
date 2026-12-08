<?php
/**
 * ISPConfig extension "deploy": installer class (extension framework).
 *
 * Besides the files from file.list it sets up:
 *  - /usr/local/lib/ispconfig-deploy/   helper + libraries, readable for the website users
 *  - /var/lib/ispconfig-deploy/         spool (uploads, inbox, exports) and releases
 *  - /etc/cron.d/ispconfig-deploy       runner every minute (only while enabled)
 */

class deploy_installer extends extension_installer_base {

	const HELPER_DIR = '/usr/local/lib/ispconfig-deploy';
	const DATA_DIR = '/var/lib/ispconfig-deploy';
	const CRON_FILE = '/etc/cron.d/ispconfig-deploy';

	private function ext_dir($name) {
		return $this->extension_basedir.'/'.$name;
	}

	public function install($name = 'deploy') {
		$this->setup_system($name);
	}

	public function update($name = 'deploy') {
		$this->setup_system($name);
	}

	public function enable($name = 'deploy') {
		global $app;
		$this->setup_system($name);
		if(isset($app) && is_object($app)) {
			$app->uses('extension_installer');
			$app->extension_installer->enable_files($name);
		}
		$this->write_cron();
	}

	public function disable($name = 'deploy') {
		global $app;
		if(is_file(self::CRON_FILE)) unlink(self::CRON_FILE);
		if(isset($app) && is_object($app)) {
			$app->uses('extension_installer');
			$app->extension_installer->disable_files($name);
		}
	}

	public function uninstall($name = 'deploy') {
		if(is_file(self::CRON_FILE)) unlink(self::CRON_FILE);
		$this->rmtree(self::HELPER_DIR);
		// spool (uploads, exports) is temporary; releases stay unless install.sh uninstall --purge
		$this->rmtree(self::DATA_DIR.'/spool');
		@unlink(self::DATA_DIR.'/runner.lock');
		@unlink(self::DATA_DIR.'/last_cleanup');
	}

	private function setup_system($name) {
		$src = $this->ext_dir($name);
		// helper and libraries for the website users
		foreach(array(self::HELPER_DIR, self::HELPER_DIR.'/lib') as $d) {
			if(!is_dir($d)) mkdir($d, 0755, true);
			chown($d, 0); chgrp($d, 0); chmod($d, 0755);
		}
		$this->install_file($src.'/server/deploy_helper.php', self::HELPER_DIR.'/deploy_helper.php');
		foreach(array('deploy_archive', 'deploy_detect', 'deploy_common') as $f) {
			$this->install_file($src.'/lib/'.$f.'.inc.php', self::HELPER_DIR.'/lib/'.$f.'.inc.php');
		}
		// data directory; the runner completes and corrects the sub directories on every run
		$ispc = function_exists('posix_getpwnam') ? posix_getpwnam('ispconfig') : false;
		$dirs = array(
			array(self::DATA_DIR, 0711, 0, 0),
			array(self::DATA_DIR.'/sites', 0711, 0, 0),
			array(self::DATA_DIR.'/spool', 0711, 0, 0),
			array(self::DATA_DIR.'/spool/uploads', 0700, $ispc ? $ispc['uid'] : 0, $ispc ? $ispc['gid'] : 0),
			array(self::DATA_DIR.'/spool/exports', 0700, $ispc ? $ispc['uid'] : 0, $ispc ? $ispc['gid'] : 0),
			array(self::DATA_DIR.'/spool/inbox', 02770, 0, $ispc ? $ispc['gid'] : 0),
		);
		foreach($dirs as $d) {
			if(is_link($d[0])) unlink($d[0]);
			if(!is_dir($d[0])) mkdir($d[0], $d[1]);
			chown($d[0], $d[2]); chgrp($d[0], $d[3]); chmod($d[0], $d[1]);
		}
		// files of the panel side must be readable by nginx (group ispconfig) and php-fpm (user ispconfig)
		foreach(array('interface', 'lib', 'client') as $sub) {
			if(is_dir($src.'/'.$sub)) exec('chmod -R u=rwX,go=rX '.escapeshellarg($src.'/'.$sub));
		}
	}

	private function install_file($from, $to) {
		if(!is_file($from)) return;
		if(is_link($to)) unlink($to);
		copy($from, $to.'.tmp');
		chown($to.'.tmp', 0); chgrp($to.'.tmp', 0); chmod($to.'.tmp', 0644);
		rename($to.'.tmp', $to);
	}

	private function write_cron() {
		$php = is_executable('/usr/bin/php') ? '/usr/bin/php' : 'php';
		$line = "# ISPConfig extension deploy: runner (polls the job table for 55 seconds every minute)\n"
			."* * * * * root ".$php." /usr/local/ispconfig/extensions/deploy/server/deploy_runner.php >/dev/null 2>>/var/log/ispconfig/deploy.log\n";
		file_put_contents(self::CRON_FILE.'.tmp', $line);
		chmod(self::CRON_FILE.'.tmp', 0644);
		rename(self::CRON_FILE.'.tmp', self::CRON_FILE);
	}

	private function rmtree($dir) {
		if($dir === '' || $dir === '/' || !is_dir($dir) || is_link($dir)) return;
		exec('rm -rf --one-file-system '.escapeshellarg($dir));
	}
}
