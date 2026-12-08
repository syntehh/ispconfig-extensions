<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

class appinstaller_app_nextcloud extends appinstaller_program {

	public function move_error_dir() {
		// Nextcloud's integrity check reports foreign files; the error pages come from nginx instead
		return true;
	}

	public function resolve() {
		$url = 'https://download.nextcloud.com/server/releases/latest.tar.bz2';
		$sums = $this->http_get_ok($url.'.sha256');
		$hash = null;
		foreach(preg_split('/\R/', trim($sums)) as $line) {
			if(preg_match('/^([a-f0-9]{64})\s+\*?latest\.tar\.bz2$/', trim($line), $m)) { $hash = $m[1]; break; }
		}
		if(!$hash) throw new appinstaller_exception('No checksum for latest.tar.bz2');
		return array('version' => 'latest', 'url' => $url, 'hash' => array('sha256' => $hash), 'file' => 'nextcloud-'.substr($hash, 0, 16).'.tar.bz2', 'strip' => 'nextcloud');
	}

	public function data_dir() {
		return $this->private_dir().'/nextcloud-data'.($this->inst['install_path'] !== '' ? '-'.$this->id() : '');
	}

	private function occ(array $args, $error = '', $timeout = 1800) {
		$t = $this->target_dir();
		return $this->php_secret_ok(array_merge(array('occ'), $args, array('--no-interaction')), $t.'/occ', $t, array(), $timeout, $error !== '' ? $error : 'occ '.$args[0]);
	}

	public function setup($release) {
		$t = $this->target_dir();
		$data = $this->data_dir();
		if(is_dir($data) && count(array_diff(scandir($data), array('.', '..'))) > 0) {
			// left over from an earlier installation: keep it, start with a fresh one
			$old = $data.'-'.date('Ymd-His');
			$this->log($this->tr('Altes Datenverzeichnis wird umbenannt in ', 'Renaming old data directory to ').basename($old));
			$this->run_as_web_ok(array('mv', '-n', '--', $data, $old), $this->private_dir(), array('quiet' => true));
		}
		if(!is_dir($data)) $this->run_as_web_ok(array('mkdir', '-m', '0770', '--', $data), $this->private_dir());

		$lang = (isset($this->params['language']) && $this->params['language'] == 'de') ? 'de' : 'en';
		$this->occ(array('maintenance:install',
			'--database=mysql', '--database-name='.$this->cred['db_name'], '--database-host=localhost',
			'--database-user='.$this->cred['db_user'], '--database-pass='.$this->cred['db_password'],
			'--admin-user='.$this->params['admin_user'], '--admin-pass='.$this->cred['admin_password'],
			'--admin-email='.$this->params['admin_email'], '--data-dir='.$data), 'maintenance:install');

		$this->status('installing', 80, $this->tr('Konfiguriere Nextcloud', 'Configuring Nextcloud'));
		$domains = array($this->web['domain']);
		if(!empty($this->web['subdomain']) && $this->web['subdomain'] == 'www') $domains[] = 'www.'.$this->web['domain'];
		foreach($domains as $i => $d) $this->occ(array('config:system:set', 'trusted_domains', (string)$i, '--value='.$d));
		$url = rtrim($this->url(), '/');
		$this->occ(array('config:system:set', 'overwrite.cli.url', '--value='.$url));
		if($this->is_https()) $this->occ(array('config:system:set', 'overwriteprotocol', '--value=https'));
		if($this->inst['install_path'] !== '') $this->occ(array('config:system:set', 'overwritewebroot', '--value='.$this->inst['install_path']));
		else $this->occ(array('config:system:set', 'htaccess.RewriteBase', '--value=/'));
		$this->occ(array('config:system:set', 'default_language', '--value='.$lang));
		$this->occ(array('config:system:set', 'default_locale', '--value='.($lang == 'de' ? 'de_DE' : 'en_US')));
		if($lang == 'de') $this->occ(array('config:system:set', 'default_phone_region', '--value=DE'));
		$this->occ(array('config:system:set', 'maintenance_window_start', '--type=integer', '--value=1'));
		if($this->has_fpm_extension('apcu')) {
			$this->occ(array('config:system:set', 'memcache.local', '--value=\\OC\\Memcache\\APCu'));
		}
		if(intval($this->inst['cron_id']) > 0) $this->occ(array('background:cron'));
		$this->occ(array('db:add-missing-indices'), 'db:add-missing-indices', 900);
		$this->occ(array('maintenance:repair', '--include-expensive'), 'maintenance:repair', 1800);
		// first run of the background jobs, so the admin overview starts clean
		$this->run_as_web(array($this->php_cli(), '-f', $t.'/cron.php'), $t, array('timeout' => 600, 'log' => false));

		$out = $this->occ(array('status', '--output=json'));
		$version = '';
		if(preg_match('/\{.*\}/s', $out, $m)) {
			$j = json_decode($m[0], true);
			if(is_array($j) && !empty($j['versionstring'])) $version = $j['versionstring'];
		}
		return $version;
	}

	public function change_url($old, $new) {
		$this->occ(array('config:system:set', 'overwrite.cli.url', '--value='.rtrim($new, '/')));
		if(parse_url($new, PHP_URL_SCHEME) == 'https') $this->occ(array('config:system:set', 'overwriteprotocol', '--value=https'));
		else $this->occ(array('config:system:delete', 'overwriteprotocol'));
		// the (new) domain has to be a trusted domain
		$host = self::url_host($new);
		$t = $this->target_dir();
		list($rc, $out) = $this->php_secret(array('occ', 'config:system:get', 'trusted_domains', '--output=json', '--no-interaction'), $t.'/occ', $t);
		$list = (preg_match('/\[.*\]/s', (string)$out, $m) && $rc == 0) ? json_decode($m[0], true) : null;
		if(!is_array($list)) {
			$this->log($this->tr('Vertrauenswürdige Domains nicht lesbar, unverändert.', 'Trusted domains not readable, unchanged.'));
		} elseif(!in_array($host, $list)) {
			$this->occ(array('config:system:set', 'trusted_domains', (string)(max(array_merge(array(-1), array_map('intval', array_keys($list)))) + 1), '--value='.$host));
		}
		$this->log('Nextcloud: overwrite.cli.url = '.rtrim($new, '/'));
	}

	public function admin_url() {
		return $this->url().'index.php/login';
	}

	public function remove_extra_files() {
		$d = $this->data_dir();
		if(is_dir($d)) {
			$this->log($this->tr('Lösche das Datenverzeichnis ', 'Deleting the data directory ').basename($d));
			$this->rm_as_web($d);
		}
	}
}
