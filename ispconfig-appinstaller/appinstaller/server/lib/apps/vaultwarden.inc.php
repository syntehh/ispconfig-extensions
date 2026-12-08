<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

class appinstaller_app_vaultwarden extends appinstaller_container {

	private function admin_token_hash() {
		if(empty($this->state['secrets']['admin_token_hash'])) {
			// Vaultwarden accepts an Argon2 PHC string as ADMIN_TOKEN
			$h = password_hash($this->admin_password(), PASSWORD_ARGON2ID, array('memory_cost' => 65540, 'time_cost' => 3, 'threads' => 4));
			if(!$h || strpos($h, '$argon2id$') !== 0) throw new appinstaller_exception('PHP has no Argon2 support (needed for the admin token)');
			$this->state['secrets']['admin_token_hash'] = $h;
		}
		return $this->state['secrets']['admin_token_hash'];
	}

	public function services() {
		return array(
			'vaultwarden' => array(
				'image' => 'vaultwarden/server:latest',
				'memory' => 256,
				'ports' => array('web' => 8080),
				'volumes' => array('data:/data'),
				'environment' => array(
					'DOMAIN' => rtrim($this->url(), '/'),
					'ROCKET_PORT' => '8080',
					'SIGNUPS_ALLOWED' => 'false',
					'INVITATIONS_ALLOWED' => 'true',
					'SIGNUPS_VERIFY' => 'false',
					'SHOW_PASSWORD_HINT' => 'false',
					'ADMIN_TOKEN' => $this->admin_token_hash(),
					'WEBSOCKET_ENABLED' => 'true',
					'IP_HEADER' => 'X-Real-IP',
					'TZ' => 'Europe/Berlin',
					'LOG_LEVEL' => 'warn',
				),
			),
		);
	}

	public function health_path() { return '/alive'; }

	public function hint() {
		return $this->tr('Admin-Bereich: ', 'Admin area: ').$this->url().'admin '.$this->tr('(Anmeldung mit dem Admin-Token). Benutzer laden Sie dort per Einladung ein; danach können sie sich mit der eingeladenen Adresse registrieren. Ohne SMTP-Einstellungen werden keine E-Mails verschickt.', '(sign in with the admin token). Invite users there; they can then register with the invited address. Without SMTP settings no e-mails are sent.');
	}
}
