<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

class appinstaller_app_mattermost extends appinstaller_container {

	public function services() {
		$dsn = 'postgres://mmuser:'.$this->secret('db_password', 32).'@db:5432/mattermost?sslmode=disable&connect_timeout=10';
		return array(
			'db' => array(
				'image' => 'postgres:17-alpine',
				'memory' => 512,
				'volumes' => array('postgres:/var/lib/postgresql/data'),
				'environment' => array(
					'POSTGRES_USER' => 'mmuser',
					'POSTGRES_PASSWORD' => $this->secret('db_password', 32),
					'POSTGRES_DB' => 'mattermost',
					'PGDATA' => '/var/lib/postgresql/data/pgdata',
				),
				'tmpfs' => array('/var/run/postgresql'),
				'healthcheck' => array('test' => array('CMD-SHELL', 'pg_isready -U mmuser -d mattermost'), 'interval' => '10s', 'timeout' => '5s', 'retries' => 10),
			),
			'mattermost' => array(
				'image' => 'mattermost/mattermost-team-edition:latest',
				'memory' => 1536,
				'ports' => array('web' => 8065),
				'depends_on' => array('db' => array('condition' => 'service_healthy')),
				// the image health check calls mmctl --local, which needs local mode and a passwd entry: the monitor checks via HTTP instead
				'healthcheck' => array('disable' => true),
				'volumes' => array('data:/mattermost/data', 'logs:/mattermost/logs', 'plugins:/mattermost/plugins', 'client-plugins:/mattermost/client/plugins', 'bleve:/mattermost/bleve-indexes', 'config:/mattermost/config'),
				'environment' => array(
					'TZ' => 'Europe/Berlin',
					'MM_SQLSETTINGS_DRIVERNAME' => 'postgres',
					'MM_SQLSETTINGS_DATASOURCE' => $dsn,
					'MM_SERVICESETTINGS_SITEURL' => rtrim($this->url(), '/'),
					'MM_SERVICESETTINGS_LISTENADDRESS' => ':8065',
					'MM_SERVICESETTINGS_ENABLELOCALMODE' => 'false',
					'MM_BLEVESETTINGS_INDEXDIR' => '/mattermost/bleve-indexes',
					'MM_TEAMSETTINGS_SITENAME' => isset($this->params['site_title']) ? mb_substr($this->params['site_title'], 0, 30) : 'Mattermost',
					'MM_TEAMSETTINGS_ENABLEOPENSERVER' => 'false',
					'MM_LOGSETTINGS_ENABLEDIAGNOSTICS' => 'false',
					'MM_SERVICESETTINGS_ENABLESECURITYFIXALERT' => 'true',
					'MM_LOCALIZATIONSETTINGS_DEFAULTSERVERLOCALE' => (isset($this->params['lang_ui']) && $this->params['lang_ui'] == 'de') ? 'de' : 'en',
					'MM_LOCALIZATIONSETTINGS_DEFAULTCLIENTLOCALE' => (isset($this->params['lang_ui']) && $this->params['lang_ui'] == 'de') ? 'de' : 'en',
				),
			),
		);
	}

	public function health_path() { return '/api/v4/system/ping'; }

	public function startup_timeout() { return 420; }

	public function post_up() {
		// the first account created through the API becomes system admin
		list($code, $body) = $this->api('POST', '/api/v4/users', array(
			'email' => $this->params['admin_email'],
			'username' => strtolower($this->params['admin_user']),
			'password' => $this->admin_password(),
		));
		if($code == 201) { $this->log('Mattermost: '.$this->tr('Administrator angelegt', 'administrator created')); return; }
		$j = json_decode($body, true);
		if(is_array($j) && isset($j['id']) && in_array($j['id'], array('app.user.save.username_exists.app_error', 'app.user.save.email_exists.app_error'))) { $this->log('Mattermost: admin exists'); return; }
		throw new appinstaller_exception('Mattermost: creating the administrator failed (HTTP '.$code.') '.mb_substr($this->mask($body), 0, 300));
	}

	public function hint() {
		return $this->tr('Nach dem ersten Login legen Sie ein Team an und laden Mitglieder ein.', 'After the first login, create a team and invite members.');
	}
}
