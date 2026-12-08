<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

class appinstaller_app_grafana extends appinstaller_container {

	public function services() {
		return array(
			'grafana' => array(
				'image' => 'grafana/grafana-oss:latest',
				'memory' => 512,
				'ports' => array('web' => 3000),
				'volumes' => array('data:/var/lib/grafana'),
				'environment' => array(
					'GF_SECURITY_ADMIN_USER' => $this->params['admin_user'],
					'GF_SECURITY_ADMIN_PASSWORD' => $this->admin_password(),
					'GF_SECURITY_ADMIN_EMAIL' => $this->params['admin_email'],
					'GF_SECURITY_COOKIE_SECURE' => $this->is_https() ? 'true' : 'false',
					'GF_SECURITY_SECRET_KEY' => $this->secret('secret_key', 32),
					'GF_SERVER_ROOT_URL' => $this->url(),
					'GF_SERVER_DOMAIN' => $this->web['domain'],
					'GF_USERS_ALLOW_SIGN_UP' => 'false',
					'GF_ANALYTICS_REPORTING_ENABLED' => 'false',
					'GF_ANALYTICS_CHECK_FOR_UPDATES' => 'false',
					'GF_ANALYTICS_CHECK_FOR_PLUGIN_UPDATES' => 'false',
					'GF_PLUGINS_PREINSTALL_DISABLED' => 'true',
					'GF_DEFAULT_LOCALE' => (isset($this->params['lang_ui']) && $this->params['lang_ui'] == 'de') ? 'de-DE' : 'en-US',
					'GF_PATHS_DATA' => '/var/lib/grafana',
				),
			),
		);
	}

	public function health_path() { return '/api/health'; }
}
