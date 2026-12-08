<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

class appinstaller_app_joomla extends appinstaller_program {

	/** minimum PHP per major version (JOOMLA_MINIMUM_PHP) */
	private static $min_php = array(6 => '8.3.0', 5 => '8.1.0', 4 => '7.2.5');

	public function resolve() {
		$info = $this->php_info();
		$j = $this->http_json('https://downloads.joomla.org/api/v1/latest/cms');
		$best = null;
		foreach($j['branches'] as $b) {
			if(!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $b['version'], $m)) continue;
			$major = intval($m[1]);
			if($major < 5 || !isset(self::$min_php[$major])) continue;
			if(version_compare($info['version'], self::$min_php[$major], '<')) continue;
			if(!$best || version_compare($b['version'], $best, '>')) $best = $b['version'];
		}
		if(!$best) throw new appinstaller_exception($this->tr('Keine Joomla-Version passt zu PHP ', 'No Joomla version fits PHP ').$info['version']);
		$major = intval($best);
		$dash = str_replace('.', '-', $best);
		$url = 'https://downloads.joomla.org/cms/joomla'.$major.'/'.$dash.'/Joomla_'.$dash.'-Stable-Full_Package.tar.gz?format=gz';
		return array('version' => $best, 'url' => $url, 'hash' => null, 'file' => 'Joomla_'.$dash.'-Full_Package.tar.gz', 'strip' => null);
	}

	public function setup($release) {
		$t = $this->target_dir();
		if(!is_file($t.'/installation/joomla.php')) throw new appinstaller_exception('installation/joomla.php missing');
		$prefix = substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5).'_';
		$this->php_secret_ok(array('joomla.php', 'install', '--no-interaction',
			'--site-name='.$this->params['site_title'],
			'--admin-user='.$this->params['admin_user'],
			'--admin-username='.$this->params['admin_user'],
			'--admin-password='.$this->cred['admin_password'],
			'--admin-email='.$this->params['admin_email'],
			'--db-type=mysqli', '--db-host=localhost',
			'--db-user='.$this->cred['db_user'], '--db-pass='.$this->cred['db_password'],
			'--db-name='.$this->cred['db_name'], '--db-prefix='.$prefix, '--db-encryption=0'),
			$t.'/installation/joomla.php', $t.'/installation', array(), 900, 'Joomla installation');
		// the CLI installer leaves the installation folder in place
		if(is_dir($t.'/installation')) $this->rm_as_web($t.'/installation');
		if(!is_file($t.'/configuration.php')) throw new appinstaller_exception('configuration.php was not created');
		// sef URLs with URL rewriting (nginx try_files)
		$conf = file_get_contents($t.'/configuration.php');
		$conf = preg_replace("/public \\\$sef_rewrite = (false|0|'0'|\"0\");/", 'public $sef_rewrite = true;', $conf);
		$conf = preg_replace("/public \\\$live_site = '[^']*';/", "public \$live_site = '';", $conf);
		$this->write_file_as_web($t.'/configuration.php', $conf, 0640);
		$v = $release['version'];
		if(is_file($t.'/libraries/src/Version.php')) {
			$src = file_get_contents($t.'/libraries/src/Version.php');
			$parts = array();
			foreach(array('MAJOR_VERSION', 'MINOR_VERSION', 'PATCH_VERSION') as $c) if(preg_match('/const '.$c.' = (\d+);/', $src, $m)) $parts[] = $m[1];
			if(count($parts) == 3) $v = implode('.', $parts);
		}
		return $v;
	}

	public function admin_url() {
		return $this->url().'administrator/';
	}
}
