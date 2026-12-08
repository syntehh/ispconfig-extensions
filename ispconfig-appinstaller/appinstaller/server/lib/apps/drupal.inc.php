<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

class appinstaller_app_drupal extends appinstaller_program {

	public function resolve() {
		$xml = $this->http_get_ok('https://updates.drupal.org/release-history/drupal/current');
		libxml_use_internal_errors(true);
		$doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
		if(!$doc) throw new appinstaller_exception('Invalid release history');
		$info = $this->php_info();
		foreach($doc->releases->release as $r) {
			$v = (string)$r->version;
			if(!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $v, $m)) continue;
			if((string)$r->status != 'published') continue;
			// Drupal 11 needs PHP 8.3, Drupal 10 PHP 8.1
			$need = intval($m[1]) >= 11 ? '8.3.0' : '8.1.0';
			if(version_compare($info['version'], $need, '<')) continue;
			foreach($r->files->file as $f) {
				if((string)$f->archive_type == 'tar.gz') {
					$url = (string)$f->url;
					if(!preg_match('#^https://ftp\.drupal\.org/files/projects/drupal-[0-9.]+\.tar\.gz$#', $url)) continue;
					return array('version' => $v, 'url' => $url, 'hash' => array('md5' => (string)$f->md5), 'file' => basename($url), 'strip' => true);
				}
			}
		}
		throw new appinstaller_exception('No suitable Drupal release found');
	}

	public function setup($release) {
		$t = $this->target_dir();
		$lang = (isset($this->params['language']) && $this->params['language'] == 'de') ? 'de' : 'en';
		$code = <<<'PHP'
<?php
$cfg = json_decode(stream_get_contents(STDIN), true);
chdir($cfg['root']);
$u = parse_url($cfg['url']);
$_SERVER['HTTP_HOST'] = $u['host']; $_SERVER['SERVER_NAME'] = $u['host']; $_SERVER['SCRIPT_NAME'] = '/index.php'; $_SERVER['SCRIPT_FILENAME'] = $cfg['root'].'/index.php';
$_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['SERVER_SOFTWARE'] = 'nginx'; $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['SERVER_PORT'] = $u['scheme'] == 'https' ? 443 : 80;
if($u['scheme'] == 'https') $_SERVER['HTTPS'] = 'on';
$autoloader = require $cfg['root'].'/autoload.php';
require_once $cfg['root'].'/core/includes/install.core.inc';
$driver = 'Drupal\\mysql\\Driver\\Database\\mysql';
$settings = array(
	'parameters' => array('profile' => 'standard', 'langcode' => $cfg['langcode']),
	'forms' => array(
		'install_settings_form' => array(
			'driver' => $driver,
			$driver => array('database' => $cfg['db_name'], 'username' => $cfg['db_user'], 'password' => $cfg['db_password'], 'host' => 'localhost', 'port' => '3306', 'prefix' => ''),
			'op' => 'Save and continue',
		),
		'install_configure_form' => array(
			'site_name' => $cfg['title'],
			'site_mail' => $cfg['email'],
			'account' => array('name' => $cfg['user'], 'mail' => $cfg['email'], 'pass' => array('pass1' => $cfg['password'], 'pass2' => $cfg['password'])),
			'enable_update_status_module' => TRUE,
			'enable_update_status_emails' => FALSE,
			'site_default_country' => $cfg['langcode'] == 'de' ? 'DE' : '',
			'date_default_timezone' => 'Europe/Berlin',
			'op' => 'Save and continue',
		),
	),
);
try {
	install_drupal($autoloader, $settings);
	echo json_encode(array('__ai' => 1, 'ok' => true, 'version' => \Drupal::VERSION)), "\n";
} catch(\Throwable $e) {
	echo json_encode(array('__ai' => 1, 'ok' => false, 'error' => get_class($e).': '.$e->getMessage())), "\n";
	exit(1);
}
PHP;
		$r = $this->php_inline($code, array(
			'root' => $t, 'url' => $this->url(), 'langcode' => $lang, 'db_name' => $this->cred['db_name'], 'db_user' => $this->cred['db_user'],
			'db_password' => $this->cred['db_password'], 'title' => $this->params['site_title'], 'email' => $this->params['admin_email'],
			'user' => $this->params['admin_user'], 'password' => $this->cred['admin_password']), 1800);

		// trusted host patterns (otherwise Drupal warns and accepts any Host header)
		$settings_file = $t.'/sites/default/settings.php';
		if(is_file($settings_file)) {
			$hosts = array('^'.preg_quote($this->web['domain'], null).'$');
			if(!empty($this->web['subdomain']) && $this->web['subdomain'] == 'www') $hosts[] = '^'.preg_quote('www.'.$this->web['domain'], null).'$';
			$add = "\n// added by the ISPConfig app installer\n\$settings['trusted_host_patterns'] = ".var_export($hosts, true).";\n";
			$this->run_as_web(array('chmod', 'u+w', $settings_file, $t.'/sites/default'), $t, array('quiet' => true));
			$this->write_file_as_web($settings_file, file_get_contents($settings_file).$add, 0440);
			$this->run_as_web(array('chmod', 'a-w', $t.'/sites/default'), $t, array('quiet' => true));
		}
		return $r['version'];
	}

	public function change_url($old, $new) {
		if(self::url_host($old) === self::url_host($new)) {
			$this->log($this->tr('Drupal speichert keine Adresse, nur die erlaubten Hosts (unverändert).', 'Drupal stores no address, only the trusted hosts (unchanged).'));
			return;
		}
		$hosts = array('^'.preg_quote($this->web['domain'], null).'$');
		if(!empty($this->web['subdomain']) && $this->web['subdomain'] == 'www') $hosts[] = '^'.preg_quote('www.'.$this->web['domain'], null).'$';
		$line = "\$settings['trusted_host_patterns'] = ".var_export($hosts, true).";";
		$this->edit_file_as_web($this->target_dir().'/sites/default/settings.php',
			array(array("/^\\\$settings\\['trusted_host_patterns'\\] = array \\(.*?\\);/ms", str_replace(array('\\', '$'), array('\\\\', '\\$'), $line))));
	}

	public function admin_url() {
		return $this->url().'user/login';
	}
}
