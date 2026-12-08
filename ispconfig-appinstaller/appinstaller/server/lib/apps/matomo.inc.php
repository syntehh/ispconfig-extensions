<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

/**
 * Matomo has no command line installer: the web installer is driven through the website itself
 * (local HTTP requests with a session cookie), exactly like a person would click through it.
 */
class appinstaller_app_matomo extends appinstaller_program {

	private $cookie = '';

	public function resolve() {
		$v = trim($this->http_get_ok('https://builds.matomo.org/LATEST'));
		if(!preg_match('/^\d+\.\d+\.\d+$/', $v)) throw new appinstaller_exception('unexpected Matomo version '.$v);
		$url = 'https://builds.matomo.org/matomo-'.$v.'.zip';
		return array('version' => $v, 'url' => $url, 'hash' => null, 'file' => 'matomo-'.$v.'.zip', 'strip' => 'matomo');
	}

	/** request against the local web server, Host = website domain */
	private function req($action, $post = null, $extra_query = '') {
		$u = parse_url($this->url());
		$ip = ($this->web['ip_address'] && $this->web['ip_address'] != '*') ? $this->web['ip_address'] : '127.0.0.1';
		$port = $u['scheme'] == 'https' ? 443 : 80;
		$url = $u['scheme'].'://'.$u['host'].$this->inst['install_path'].'/index.php?action='.$action.$extra_query;
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_RESOLVE => array($u['host'].':'.$port.':'.$ip),
			CURLOPT_PROXY => '',
			CURLOPT_COOKIEJAR => $this->cookie,
			CURLOPT_COOKIEFILE => $this->cookie,
			CURLOPT_TIMEOUT => 300,
			CURLOPT_SSL_VERIFYPEER => false, // our own web server on the loopback interface
			CURLOPT_SSL_VERIFYHOST => 0,
			CURLOPT_USERAGENT => 'Mozilla/5.0 (ISPConfig app installer)',
			CURLOPT_HEADER => true,
		));
		if($post !== null) {
			curl_setopt($ch, CURLOPT_POST, true);
			curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
		}
		$resp = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		$err = curl_error($ch);
		if(PHP_VERSION_ID < 80000) curl_close($ch); // no-op since PHP 8.0, deprecated in 8.5
		if($resp === false) throw new appinstaller_exception('Matomo installer: '.$err);
		$headers = substr($resp, 0, $hsize);
		$body = substr($resp, $hsize);
		$location = preg_match('/^Location:\s*(.+)$/mi', $headers, $m) ? trim($m[1]) : '';
		$this->log('  '.$action.($post !== null ? ' (POST)' : '').' → HTTP '.$code.($location ? ' → '.preg_replace('/^.*action=([a-zA-Z]+).*$/', '$1', $location) : ''));
		return array($code, $body, $location);
	}

	/** hidden inputs of the (only) form on an installer page */
	private function hidden_fields($html) {
		$fields = array();
		if(preg_match_all('/<input[^>]+type=["\']hidden["\'][^>]*>/i', $html, $m)) {
			foreach($m[0] as $tag) {
				if(preg_match('/name=["\']([^"\']+)["\']/', $tag, $n)) {
					$v = preg_match('/value=["\']([^"\']*)["\']/', $tag, $vv) ? html_entity_decode($vv[1], ENT_QUOTES) : '';
					$fields[$n[1]] = $v;
				}
			}
		}
		return $fields;
	}

	private function error_text($html) {
		if(preg_match('/<div[^>]*class="[^"]*(alert-danger|error)[^"]*"[^>]*>(.*?)<\/div>/is', $html, $m)) return trim(preg_replace('/\s+/', ' ', strip_tags($m[2])));
		if(preg_match('/class="form-errors"[^>]*>(.*?)<\/(ul|div)>/is', $html, $m)) return trim(preg_replace('/\s+/', ' ', strip_tags($m[1])));
		return '';
	}

	private function post_step($action, $values, $expect_next) {
		list($code, $html) = $this->req($action);
		if($code != 200) throw new appinstaller_exception('Matomo installer step '.$action.': HTTP '.$code);
		$post = array_merge($this->hidden_fields($html), $values);
		list($code, $html, $loc) = $this->req($action, $post);
		if($code >= 300 && $code < 400 && strpos($loc, 'action='.$expect_next) !== false) return;
		$err = $this->error_text($html);
		throw new appinstaller_exception('Matomo installer step '.$action.' failed'.($err ? ': '.$err : ' (HTTP '.$code.')'));
	}

	public function setup($release) {
		$t = $this->target_dir();
		$this->cookie = self::app_dir($this->id()).'/matomo-cookies.txt';
		if(!is_dir(dirname($this->cookie))) mkdir(dirname($this->cookie), 0700, true);
		@unlink($this->cookie);
		try {
			// PHP-FPM of the website has to pick up the new files: give nginx/FPM a moment
			$this->req('welcome');
			$this->req('systemCheck');
			$this->post_step('databaseSetup', array(
				'host' => 'localhost', 'username' => $this->cred['db_user'], 'password' => $this->cred['db_password'],
				'dbname' => $this->cred['db_name'], 'tables_prefix' => 'matomo_', 'adapter' => 'PDO\\MYSQL', 'schema' => 'Mysql',
				'submit' => 'Next',
			), 'tablesCreation');
			list($code, $html) = $this->req('tablesCreation');
			if($code != 200) throw new appinstaller_exception('Matomo installer step tablesCreation: HTTP '.$code);
			$this->post_step('setupSuperUser', array(
				'login' => $this->params['admin_user'], 'password' => $this->cred['admin_password'], 'password_bis' => $this->cred['admin_password'],
				'email' => $this->params['admin_email'], 'submit' => 'Next',
			), 'firstWebsiteSetup');
			$site_url = 'https://'.$this->web['domain'];
			$this->post_step('firstWebsiteSetup', array(
				'siteName' => $this->params['site_title'], 'url' => $site_url, 'timezone' => 'Europe/Berlin', 'ecommerce' => '0', 'submit' => 'Next',
			), 'trackingCode');
			$this->req('trackingCode');
			list($code, $html) = $this->req('finished');
			$post = array_merge($this->hidden_fields($html), array('do_not_track' => '1', 'anonymise_ip' => '1', 'submit' => 'Continue'));
			list($code, $html, $loc) = $this->req('finished', $post);
			if(!($code >= 300 && $code < 400)) {
				$err = $this->error_text($html);
				throw new appinstaller_exception('Matomo installer step finished failed'.($err ? ': '.$err : ' (HTTP '.$code.')'));
			}
		} finally {
			@unlink($this->cookie);
		}
		$cfg = $t.'/config/config.ini.php';
		if(!is_file($cfg) || strpos(file_get_contents($cfg), 'installation_in_progress') !== false) {
			throw new appinstaller_exception('Matomo installation did not complete');
		}
		// browser triggered archiving off: the cron job archives (core:archive)
		if(intval($this->inst['cron_id']) > 0) {
			$this->php_secret(array('console', 'config:set', '--section=General', '--key=browser_archiving_disabled_enforce', '--value=1'), $t.'/console', $t, array(), 300);
			$this->php_secret(array('console', 'config:set', '--section=General', '--key=enable_browser_archiving_triggering', '--value=0'), $t.'/console', $t, array(), 300);
		}
		return $release['version'];
	}

	public function change_url($old, $new) {
		$oh = self::url_host($old);
		$nh = self::url_host($new);
		if($oh === '' || $oh === $nh) {
			$this->log($this->tr('Matomo speichert nur die erlaubten Hosts (unverändert).', 'Matomo only stores the trusted hosts (unchanged).'));
			return;
		}
		$this->edit_file_as_web($this->target_dir().'/config/config.ini.php',
			array(array('/^trusted_hosts\[\] = "'.preg_quote($oh, '/').'"$/m', 'trusted_hosts[] = "'.$nh.'"')));
	}

	public function admin_url() {
		return $this->url();
	}
}
