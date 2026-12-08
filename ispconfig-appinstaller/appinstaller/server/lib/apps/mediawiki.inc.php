<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

class appinstaller_app_mediawiki extends appinstaller_program {

	/** LTS branches are 1.39, 1.43, 1.47 … (every fourth release) */
	private static function is_lts($branch) {
		$minor = intval(explode('.', $branch)[1]);
		return $minor >= 39 && ($minor - 39) % 4 == 0;
	}

	public function resolve() {
		$html = $this->http_get_ok('https://releases.wikimedia.org/mediawiki/');
		preg_match_all('#href="(1\.\d+)/"#', $html, $m);
		$branches = array_unique($m[1]);
		usort($branches, 'version_compare');
		$branches = array_reverse($branches);
		foreach($branches as $b) {
			if(!self::is_lts($b)) continue;
			$list = $this->http_get_ok('https://releases.wikimedia.org/mediawiki/'.$b.'/');
			preg_match_all('#href="(mediawiki-'.preg_quote($b, '#').'\.(\d+)\.tar\.gz)"#', $list, $f);
			if(empty($f[1])) continue;
			$files = $f[1];
			usort($files, function($a, $c) { return version_compare($a, $c); });
			$file = end($files);
			$v = substr($file, strlen('mediawiki-'), -strlen('.tar.gz'));
			return array('version' => $v, 'url' => 'https://releases.wikimedia.org/mediawiki/'.$b.'/'.$file, 'hash' => null, 'file' => $file, 'strip' => true);
		}
		throw new appinstaller_exception('No MediaWiki LTS release found');
	}

	public function setup($release) {
		$t = $this->target_dir();
		$lang = (isset($this->params['language']) && $this->params['language'] == 'de') ? 'de' : 'en';
		$u = parse_url($this->url());
		$this->php_secret_ok(array('run.php', 'install',
			'--dbtype=mysql', '--dbserver=localhost', '--dbname='.$this->cred['db_name'],
			'--dbuser='.$this->cred['db_user'], '--dbpass='.$this->cred['db_password'],
			'--server='.$u['scheme'].'://'.$u['host'], '--scriptpath='.$this->inst['install_path'],
			'--lang='.$lang, '--pass='.$this->cred['admin_password'], '--confpath='.$t,
			$this->params['site_title'], $this->params['admin_user']),
			$t.'/maintenance/run.php', $t, array(), 1200, 'MediaWiki installer');
		if(!is_file($t.'/LocalSettings.php')) throw new appinstaller_exception('LocalSettings.php was not created');
		// short URLs (/Seitenname) through nginx try_files at the web root, e-mail of the admin
		$ls = file_get_contents($t.'/LocalSettings.php');
		$add = "\n# added by the ISPConfig app installer\n";
		if($this->inst['install_path'] === '') $add .= "\$wgArticlePath = \"/\$1\";\n";
		$add .= "\$wgEmergencyContact = ".self::php_str($this->params['admin_email']).";\n\$wgPasswordSender = ".self::php_str($this->params['admin_email']).";\n";
		$this->write_file_as_web($t.'/LocalSettings.php', $ls.$add, 0640);
		return $release['version'];
	}

	public function change_url($old, $new) {
		$u = parse_url($new);
		$server = $u['scheme'].'://'.$u['host'];
		$this->edit_file_as_web($this->target_dir().'/LocalSettings.php',
			array(array('/^\$wgServer = "[^"\n]*";/m', '\$wgServer = "'.str_replace(array('\\', '$', '"'), array('\\\\', '\\$', '\\"'), $server).'";')));
	}

	public function admin_url() {
		return $this->url().'index.php?title=Special:UserLogin';
	}
}
