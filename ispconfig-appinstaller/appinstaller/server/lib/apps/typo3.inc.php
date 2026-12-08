<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

/**
 * TYPO3 classic mode: the source package lives in private/typo3_src-<version>,
 * the web folder only holds the symlinks typo3_src, typo3 and index.php plus the site data.
 */
class appinstaller_app_typo3 extends appinstaller_program {

	public function resolve() {
		$majors = $this->http_json('https://get.typo3.org/api/v1/major/');
		$info = $this->php_info();
		$best = null;
		foreach($majors as $m) {
			$major = intval($m['version']);
			if($major < 12 || empty($m['lts'])) continue;
			if(!empty($m['maintained_until']) && strtotime($m['maintained_until']) < time()) continue;
			// TYPO3 13 needs PHP 8.2, TYPO3 14 needs PHP 8.2 as well
			if(version_compare($info['version'], '8.2.0', '<')) continue;
			try {
				$rel = $this->http_json('https://get.typo3.org/api/v1/major/'.$major.'/release/latest');
			} catch(Throwable $e) { continue; }
			if(empty($rel['version']) || !preg_match('/^\d+\.\d+\.\d+$/', $rel['version'])) continue;
			// only LTS releases (x.4 for 12/13, x.3 for 14 …): the minor must be the LTS minor
			$lts_minor = explode('.', number_format(floatval($m['lts']), 1, '.', ''))[1];
			if(explode('.', $rel['version'])[1] !== $lts_minor) continue;
			if(!$best || version_compare($rel['version'], $best['version'], '>')) $best = $rel;
		}
		if(!$best) throw new appinstaller_exception('No TYPO3 LTS release found');
		$v = $best['version'];
		return array('version' => $v, 'url' => 'https://get.typo3.org/'.$v.'/tar.gz', 'hash' => array('sha256' => $best['tar_package']['sha256sum']),
			'file' => 'typo3_src-'.$v.'.tar.gz', 'strip' => null);
	}

	private function src_dir($version) {
		return $this->private_dir().'/typo3_src-'.$version;
	}

	public function install_files($release, $file) {
		$this->step(45, 'Entpacke die Dateien', 'Extracting files');
		$src = $this->extract($file, 'typo3_src-'.$release['version']);
		$dest = $this->src_dir($release['version']);
		if(!is_dir($dest)) {
			$this->run_as_web_ok(array('mv', '-n', '-T', '--', $src, $dest), $this->private_dir(), array('quiet' => true));
		} else {
			$this->log($this->tr('Quellpaket bereits vorhanden: ', 'Source package already present: ').basename($dest));
		}
		$this->cleanup_tmp();
		$t = $this->target_dir();
		$this->run_as_web_ok(array('ln', '-s', $dest, 'typo3_src'), $t);
		$this->run_as_web_ok(array('ln', '-s', 'typo3_src/typo3', 'typo3'), $t);
		$this->run_as_web_ok(array('ln', '-s', 'typo3_src/index.php', 'index.php'), $t);
		$this->state['typo3_src'] = $dest;
	}

	public function setup($release) {
		$t = $this->target_dir();
		$bin = $t.'/typo3/sysext/core/bin/typo3';
		$env = array(
			'TYPO3_DB_PASSWORD' => $this->cred['db_password'],
			'TYPO3_SETUP_ADMIN_PASSWORD' => $this->cred['admin_password'],
			'TYPO3_CONTEXT' => 'Production',
			'TYPO3_PATH_ROOT' => $t,
			'TYPO3_PATH_APP' => $t,
		);
		$this->php_secret_ok(array($bin, 'setup', '--no-interaction', '--force', '--driver=mysqli', '--host=localhost', '--port=3306',
			'--dbname='.$this->cred['db_name'], '--username='.$this->cred['db_user'],
			'--admin-username='.$this->params['admin_user'], '--admin-email='.$this->params['admin_email'],
			'--project-name='.$this->params['site_title'], '--create-site='.$this->url(), '--server-type=other'),
			$bin, $t, $env, 900, 'typo3 setup');
		// no group write permissions (websites of the same client share the group)
		foreach(array(array('SYS/fileCreateMask', '0644'), array('SYS/folderCreateMask', '0755')) as $c) {
			$this->php_secret(array($bin, 'configuration:set', $c[0], $c[1]), $bin, $t, array('TYPO3_CONTEXT' => 'Production', 'TYPO3_PATH_ROOT' => $t, 'TYPO3_PATH_APP' => $t), 300);
		}
		$this->run_as_web(array('chmod', '-R', 'go-w', '--', $t), $t, array('quiet' => true));
		return $release['version'];
	}

	public function change_url($old, $new) {
		$t = $this->target_dir();
		$files = array_merge(glob($t.'/typo3conf/sites/*/config.yaml') ?: array(), glob($t.'/config/sites/*/config.yaml') ?: array());
		if(empty($files)) throw new appinstaller_exception('TYPO3 site configuration not found');
		$n = 0;
		foreach($files as $f) {
			if(is_link($f)) continue;
			$n += $this->edit_file_as_web($f, array(array('/^base: .*$/m', "base: '".str_replace(array('\\', '$', "'"), array('\\\\', '\\$', "''"), $new)."'")));
		}
		$this->run_as_web(array($this->php_cli(), $t.'/typo3/sysext/core/bin/typo3', 'cache:flush'), $t, array('quiet' => true, 'timeout' => 300,
			'env' => array('TYPO3_PATH_ROOT' => $t, 'TYPO3_PATH_APP' => $t)));
	}

	public function admin_url() {
		return $this->url().'typo3/';
	}

	public function remove() {
		parent::remove();
		if($this->inst['remove_files'] != 'y' || empty($this->state['typo3_src'])) return;
		$src = $this->state['typo3_src'];
		if(strpos($src, $this->private_dir().'/typo3_src-') !== 0 || !is_dir($src)) return;
		// shared by another TYPO3 installation of this website?
		global $app;
		$others = $app->db->queryAllRecords("SELECT id FROM appinstaller_instance WHERE parent_domain_id = ? AND app_key = 'typo3' AND id != ?", $this->inst['parent_domain_id'], $this->id());
		foreach($others as $o) {
			$st = self::load_state($o['id']);
			if(isset($st['typo3_src']) && $st['typo3_src'] == $src) return;
		}
		$this->rm_as_web($src);
	}
}
