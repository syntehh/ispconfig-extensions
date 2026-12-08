<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

class appinstaller_app_n8n extends appinstaller_container {

	public function services() {
		$https = $this->is_https();
		return array(
			'n8n' => array(
				'image' => 'docker.n8n.io/n8nio/n8n:stable',
				'memory' => 1024,
				'ports' => array('web' => 5678),
				'volumes' => array('n8n:/home/node'),
				'environment' => array(
					'N8N_HOST' => $this->web['domain'],
					'N8N_PROTOCOL' => $https ? 'https' : 'http',
					'N8N_PORT' => '5678',
					'N8N_LISTEN_ADDRESS' => '0.0.0.0',
					'WEBHOOK_URL' => $this->url(),
					'N8N_EDITOR_BASE_URL' => $this->url(),
					'N8N_PROXY_HOPS' => '1',
					'N8N_SECURE_COOKIE' => $https ? 'true' : 'false',
					'N8N_ENCRYPTION_KEY' => $this->secret('encryption_key'),
					'N8N_DIAGNOSTICS_ENABLED' => 'false',
					'N8N_VERSION_NOTIFICATIONS_ENABLED' => 'false',
					'N8N_PERSONALIZATION_ENABLED' => 'false',
					'N8N_TEMPLATES_ENABLED' => 'true',
					'N8N_RUNNERS_ENABLED' => 'true',
					'N8N_ENFORCE_SETTINGS_FILE_PERMISSIONS' => 'true',
					'GENERIC_TIMEZONE' => 'Europe/Berlin',
					'TZ' => 'Europe/Berlin',
					// the whole home folder is the mounted data folder (n8n keeps .n8n and .cache there)
					'HOME' => '/home/node',
					'N8N_USER_FOLDER' => '/home/node',
				),
			),
		);
	}

	public function health_path() { return '/healthz'; }

	public function startup_timeout() { return 420; }

	public function post_up() {
		// n8n needs a moment after /healthz before the REST API accepts the owner setup
		$start = time();
		while(true) {
			list($code, $body) = $this->api('GET', '/rest/settings');
			if($code == 200) break;
			if(time() - $start > 180) throw new appinstaller_exception('n8n REST API not ready (HTTP '.$code.')');
			sleep(3);
		}
		// the REST routes appear some seconds after /healthz; right after that the owner setup is not always kept:
		// set up (retrying while the route is missing), then check by logging in
		$owner = array('email' => $this->params['admin_email'], 'firstName' => 'Admin', 'lastName' => 'n8n', 'password' => $this->admin_password());
		for($round = 1; $round <= 3; $round++) {
			$deadline = time() + 240;
			while(true) {
				list($code, $body) = $this->api('POST', '/rest/owner/setup', $owner);
				if($code == 200 || $code == 400) break;
				if(in_array($code, array(404, 502, 503)) && time() < $deadline) { sleep(5); continue; }
				throw new appinstaller_exception('n8n owner setup failed: HTTP '.$code.' '.mb_substr(strip_tags($this->mask($body)), 0, 200));
			}
			for($i = 0; $i < 4; $i++) {
				sleep(5 + 5 * $i);
				list($lcode, $lbody) = $this->api('POST', '/rest/login', array('emailOrLdapLoginId' => $this->params['admin_email'], 'password' => $this->admin_password()));
				if($lcode == 200) {
					$this->log('n8n: '.$this->tr('Besitzer angelegt: ', 'owner created: ').$this->params['admin_email']);
					return;
				}
				if($lcode != 429) break; // 401: set up again
			}
			$this->log('n8n: login check HTTP '.$lcode.', '.$this->tr('neuer Versuch', 'retrying'));
		}
		throw new appinstaller_exception('n8n owner setup did not persist');
	}

	public function hint() {
		return $this->tr('Anmeldung mit der Administrator-E-Mail. Webhooks erreichen n8n unter ', 'Sign in with the administrator e-mail. Webhooks reach n8n at ').$this->url().'webhook/…';
	}
}
