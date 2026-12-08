<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

/**
 * Shopware 6 production template, installed with Composer as the website user.
 * Document root: web/public (##subroot public ## in the nginx config / prepared snippet).
 */
class appinstaller_app_shopware6 extends appinstaller_program {

	public function resolve() {
		$j = $this->http_json('https://repo.packagist.org/p2/shopware/core.json');
		$best = null;
		if(isset($j['packages']['shopware/core'])) {
			foreach($j['packages']['shopware/core'] as $p) {
				$v = ltrim($p['version'], 'v');
				if(!preg_match('/^6\.\d+\.\d+\.\d+$/', $v)) continue;
				if(!$best || version_compare($v, $best, '>')) $best = $v;
			}
		}
		return array('version' => $best ? $best : 'latest', 'url' => '', 'hash' => null, 'file' => '', 'strip' => null);
	}

	public function fetch($release) {
		return $this->tool('composer.phar', 'https://getcomposer.org/download/latest-stable/composer.phar', 'https://getcomposer.org/download/latest-stable/composer.phar.sha256');
	}

	private function composer(array $args, $cwd, $timeout = 2400) {
		$composer = self::CACHE_DIR.'/tools/composer.phar';
		return $this->run_as_web_ok(array_merge(array($this->php_cli(), '-d', 'memory_limit=-1', '-d', 'max_execution_time=0', $composer), $args, array('--no-interaction', '--no-progress', '--no-ansi')),
			$cwd, array('timeout' => $timeout, 'env' => array('COMPOSER_MEMORY_LIMIT' => '-1', 'COMPOSER_PROCESS_TIMEOUT' => '1800')), 'composer');
	}

	public function install_files($release, $composer_phar) {
		$this->step(42, 'Lade Shopware mit Composer (5–15 Minuten)', 'Downloading Shopware with Composer (5–15 minutes)');
		$tmp = $this->tmp_dir().'/appinstaller-'.$this->id();
		if(is_dir($tmp)) $this->rm_as_web($tmp);
		$this->run_as_web_ok(array('mkdir', '-p', '--', $tmp), $this->tmp_dir());
		$this->run_as_web_ok(array('mkdir', '-p', '--', $this->docroot().'/.composer'), $this->docroot());
		$this->composer(array('create-project', 'shopware/production', $tmp.'/shopware', '--no-dev'), $tmp);
		$this->move_into_target($tmp.'/shopware');
	}

	private function console(array $args, $error = '', $timeout = 1800) {
		$t = $this->target_dir();
		return $this->php_secret_ok(array_merge(array('bin/console'), $args, array('--no-interaction')), $t.'/bin/console', $t, array('APP_ENV' => 'prod'), $timeout, $error !== '' ? $error : 'bin/console '.$args[0]);
	}

	public function setup($release) {
		$t = $this->target_dir();
		$lang = (isset($this->params['language']) && $this->params['language'] == 'de') ? 'de' : 'en';
		$url = rtrim($this->url(), '/');
		$env = "# created by the ISPConfig app installer\n"
			."APP_ENV=prod\n"
			."APP_SECRET=".appinstaller_catalog::generate_secret(64)."\n"
			."APP_URL=".$url."\n"
			."DATABASE_URL=mysql://".rawurlencode($this->cred['db_user']).":".rawurlencode($this->cred['db_password'])."@localhost:3306/".rawurlencode($this->cred['db_name'])."\n"
			."LOCK_DSN=flock\n"
			."MAILER_DSN=native://default\n"
			."SHOPWARE_ES_ENABLED=0\n"
			."OPENSEARCH_URL=http://localhost:9200\n"
			."SHOPWARE_HTTP_CACHE_ENABLED=1\n"
			."SHOPWARE_HTTP_DEFAULT_TTL=7200\n"
			."COMPOSER_HOME=".$this->docroot()."/.composer\n"
			// the shop must not call its own URL from the outside (local and internal websites)
			."APP_URL_CHECK_DISABLED=1\n";
		$this->write_file_as_web($t.'/.env.local', $env, 0600);
		$this->write_performance_config();

		$this->status('installing', 70, $this->tr('Installiere Shopware (Datenbank, Assets, Theme)', 'Installing Shopware (database, assets, theme)'));
		$this->console(array('system:install', '--basic-setup', '--force',
			'--shop-name='.$this->params['site_title'], '--shop-email='.$this->params['admin_email'],
			'--shop-locale='.($lang == 'de' ? 'de-DE' : 'en-GB'), '--shop-currency=EUR'), 'system:install', 3600);

		$this->status('installing', 88, $this->tr('Lege den Administrator an', 'Creating the administrator'));
		$user = $this->params['admin_user'];
		if(strtolower($user) == 'admin') {
			$this->console(array('user:change-password', 'admin', '--password='.$this->cred['admin_password']), 'user:change-password');
		} else {
			$this->console(array('user:create', $user, '--admin', '--email='.$this->params['admin_email'], '--firstName=Shop', '--lastName=Admin', '--password='.$this->cred['admin_password']), 'user:create');
			// remove the default admin/shopware account of --basic-setup
			mysqli_report(MYSQLI_REPORT_OFF);
			$l = @new mysqli('localhost', $this->cred['db_user'], $this->cred['db_password'], $this->cred['db_name']);
			if(!$l->connect_error) {
				$l->query("DELETE FROM `user` WHERE username = 'admin'");
				$l->close();
			}
		}
		if($this->has_worker_cron()) {
			$this->console(array('scheduled-task:register'), 'scheduled-task:register');
			$this->write_worker_script();
		}
		$this->console(array('cache:clear'), 'cache:clear', 900);
		$v = $release['version'];
		if(is_file($t.'/vendor/composer/installed.json')) {
			$inst = json_decode(file_get_contents($t.'/vendor/composer/installed.json'), true);
			$pk = isset($inst['packages']) ? $inst['packages'] : $inst;
			foreach((array)$pk as $p) if(isset($p['name']) && $p['name'] == 'shopware/core') { $v = ltrim($p['version'], 'v'); break; }
		}
		return $v;
	}

	/** the panel created the cron job for the message queue (not possible with a client cron limit) */
	private function has_worker_cron() {
		return intval($this->inst['cron_id']) > 0;
	}

	/**
	 * Performance settings of the Shopware documentation ("Performance tweaks"), as config/packages/zz-ispconfig-appinstaller.yaml.
	 * Admin worker off and mails over the queue only when the cron job consumes the queue.
	 */
	private function write_performance_config() {
		$t = $this->target_dir();
		$cron = $this->has_worker_cron();
		$y = "# created by the ISPConfig app installer: performance settings from the Shopware documentation\n"
			."# (https://developer.shopware.com/docs/guides/hosting/performance/performance-tweaks.html)\n"
			."shopware:\n"
			."    mail:\n"
			."        update_mail_variables_on_send: false\n"
			."    product_stream:\n"
			."        indexing: false\n";
		if($cron) {
			$y .= "    admin_worker:\n"
				."        # the message queue is consumed by bin/ispconfig-worker (cron job of the website, every minute)\n"
				."        enable_admin_worker: false\n";
		}
		$y .= "framework:\n"
			."    secrets:\n"
			."        enabled: false\n";
		if($cron) {
			$y .= "    mailer:\n"
				."        message_bus: 'messenger.default_bus'\n";
		}
		$y .= "monolog:\n"
			."    handlers:\n"
			."        business_event_handler_buffer:\n"
			."            level: error\n";
		$this->write_file_as_web($t.'/config/packages/zz-ispconfig-appinstaller.yaml', $y, 0644);
		$this->log($this->tr('Performance-Einstellungen: ', 'Performance settings: ').'config/packages/zz-ispconfig-appinstaller.yaml'
			.($cron ? '' : $this->tr(' (Admin-Worker bleibt an: kein Cronjob)', ' (admin worker stays on: no cron job)')));
	}

	/** bin/ispconfig-worker: scheduled tasks + message queue, started by the cron job of the website every minute */
	private function write_worker_script() {
		$t = $this->target_dir();
		$php = $this->php_cli();
		$transports = array();
		$fw = (string)@file_get_contents($t.'/vendor/shopware/core/Framework/Resources/config/packages/framework.yaml');
		foreach(array('webhook', 'async', 'low_priority') as $tr) {
			if($tr == 'async' || preg_match('/^\s+'.$tr.':\s*$/m', $fw)) $transports[] = $tr;
		}
		$sh = "#!/bin/sh\n"
			."# created by the ISPConfig app installer: runs the scheduled tasks and the message queue of Shopware\n"
			."# (the admin worker is switched off). Started every minute by the cron job of the website.\n"
			."cd \"\$(dirname \"\$0\")/..\" || exit 1\n"
			."[ -f install.lock ] || exit 0\n"
			.escapeshellarg($php)." bin/console scheduled-task:run --no-wait --quiet\n"
			."exec ".escapeshellarg($php)." bin/console messenger:consume ".implode(' ', $transports)." --time-limit=50 --memory-limit=512M --quiet\n";
		$this->write_file_as_web($t.'/bin/ispconfig-worker', $sh, 0750);
		$this->log('bin/ispconfig-worker: messenger:consume '.implode(' ', $transports));
	}

	/** APP_URL in .env.local, domains of the sales channels, cache */
	public function change_url($old, $new) {
		$t = $this->target_dir();
		$new_base = rtrim($new, '/');
		$old_base = rtrim($old, '/');
		$this->edit_file_as_web($t.'/.env.local', array(array('/^APP_URL=.*$/m', 'APP_URL='.str_replace(array('\\', '$'), array('\\\\', '\\$'), $new_base))));
		$code = <<<'PHP'
<?php
$cfg = json_decode(stream_get_contents(STDIN), true);
$dsn = '';
foreach(array('.env.local', '.env') as $f) {
	if(!is_file($f)) continue;
	if(preg_match('/^DATABASE_URL=["\']?([^"\'\n]+)/m', file_get_contents($f), $m)) { $dsn = $m[1]; break; }
}
$u = parse_url($dsn);
if(!$u || empty($u['host'])) { echo json_encode(array('__ai' => 1, 'ok' => false, 'error' => 'DATABASE_URL not found')), "\n"; exit(1); }
$db = new PDO('mysql:host='.$u['host'].';port='.(isset($u['port']) ? $u['port'] : 3306).';dbname='.ltrim($u['path'], '/').';charset=utf8mb4', urldecode($u['user']), urldecode(isset($u['pass']) ? $u['pass'] : ''), array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$n = 0;
if($cfg['old'] !== '' && $cfg['old'] !== $cfg['new']) {
	// exact match and URLs below the old address (language paths like /en)
	$st = $db->prepare('UPDATE sales_channel_domain SET url = CONCAT(?, SUBSTRING(url, ?)), updated_at = NOW() WHERE url = ? OR url LIKE ?');
	$st->execute(array($cfg['new'], strlen($cfg['old']) + 1, $cfg['old'], str_replace(array('%', '_'), array('\%', '\_'), $cfg['old']).'/%'));
	$n = $st->rowCount();
}
echo json_encode(array('__ai' => 1, 'ok' => true, 'n' => $n)), "\n";
PHP;
		$r = $this->php_inline($code, array('old' => $old_base, 'new' => $new_base));
		$this->log('Shopware: APP_URL = '.$new_base.', '.intval($r['n']).$this->tr(' Verkaufskanal-Domain(s) angepasst', ' sales channel domain(s) updated'));
		$this->console(array('cache:clear'), 'cache:clear', 900);
	}

	public function admin_url() {
		return $this->url().'admin';
	}
}
