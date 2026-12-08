<?php
/*
 * ispc-migrate - ISPConfig remote API client (JSON/REST: /remote/json.php)
 */

final class IspApi {

	private $url;
	private $user;
	private $pass;
	private $verify;
	private $session = null;

	public function __construct($url, $user, $pass, $verify_tls = true) {
		$this->url = $url;
		$this->user = $user;
		$this->pass = $pass;
		$this->verify = $verify_tls;
	}

	public function login() {
		$this->session = $this->raw('login', array('username' => $this->user, 'password' => $this->pass, 'client_login' => false));
		if(!$this->session) throw new MigrateError('Login an der ISPConfig-API fehlgeschlagen.');
		return $this;
	}

	public function logout() {
		if($this->session) {
			try { $this->raw('logout', array('session_id' => $this->session)); } catch(Exception $e) {}
			$this->session = null;
		}
	}

	/**
	 * Call an API function. Parameters are passed by name (json_handler maps them
	 * to the PHP parameter names of the remote function).
	 */
	public function call($method, array $params = array()) {
		if($this->session === null) $this->login();
		try {
			$params['session_id'] = $this->session;
			return $this->raw($method, $params);
		} catch(MigrateError $e) {
			// API sessions expire after 30 minutes; long rsync/DB runs exceed that
			if(stripos($e->getMessage(), 'session') === false) throw $e;
			Log::debug('API-Session abgelaufen, neu anmelden');
			$this->login();
			$params['session_id'] = $this->session;
			return $this->raw($method, $params);
		}
	}

	private function raw($method, array $params) {
		$ch = curl_init();
		curl_setopt_array($ch, array(
			CURLOPT_URL            => $this->url.'?'.$method,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => json_encode($params),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => array('Content-Type: application/json'),
			CURLOPT_TIMEOUT        => 120,
			CURLOPT_SSL_VERIFYPEER => $this->verify,
			CURLOPT_SSL_VERIFYHOST => $this->verify ? 2 : 0,
		));
		$body = curl_exec($ch);
		$err = curl_error($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		// no-op since PHP 8.0 and deprecated in 8.5
		if(PHP_VERSION_ID < 80000) curl_close($ch);

		if($body === false) throw new MigrateError('ISPConfig-API nicht erreichbar ('.$this->url.'): '.$err);
		$data = json_decode($body, true);
		if(!is_array($data)) {
			// ISPConfig 3.3.3 and newer: off on new installations, and switched off by the update
			// on servers without a remote user; the answer is plain text, not JSON
			if(stripos($body, 'Remote API is disabled') !== false) {
				throw new MigrateError("Die Remote-API ist in ISPConfig abgeschaltet (seit 3.3.3 Standard).\n"
					."Einschalten: in /usr/local/ispconfig/security/security_settings.ini den Wert remote_api_allowed=yes setzen.");
			}
			throw new MigrateError('Ungültige Antwort der ISPConfig-API bei '.$method.' (HTTP '.$code.'): '.substr($body, 0, 300));
		}
		if($data['code'] !== 'ok') {
			throw new MigrateError('ISPConfig-API '.$method.': '.$data['code'].' - '.strip_tags((string)$data['message']));
		}
		return $data['response'];
	}
}
