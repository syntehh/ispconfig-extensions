<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

class appinstaller_app_gitea extends appinstaller_container {

	public function services() {
		return array(
			'gitea' => array(
				'image' => 'docker.gitea.com/gitea:1-rootless',
				'memory' => 512,
				'ports' => array('web' => 3000),
				'volumes' => array('data:/var/lib/gitea', 'config:/etc/gitea'),
				'environment' => array(
					'GITEA__database__DB_TYPE' => 'sqlite3',
					'GITEA__database__PATH' => '/var/lib/gitea/data/gitea.db',
					'GITEA__server__DOMAIN' => $this->web['domain'],
					'GITEA__server__ROOT_URL' => $this->url(),
					'GITEA__server__HTTP_PORT' => '3000',
					'GITEA__server__DISABLE_SSH' => 'true',
					'GITEA__server__START_SSH_SERVER' => 'false',
					'GITEA__server__OFFLINE_MODE' => 'false',
					'GITEA__security__INSTALL_LOCK' => 'true',
					'GITEA__security__SECRET_KEY' => $this->secret('secret_key'),
					'GITEA__security__INTERNAL_TOKEN' => $this->secret('internal_token', 64),
					'GITEA__oauth2__JWT_SECRET' => $this->secret('jwt_secret', 43),
					'GITEA__service__DISABLE_REGISTRATION' => 'true',
					'GITEA__service__REQUIRE_SIGNIN_VIEW' => 'false',
					'GITEA__default__APP_NAME' => isset($this->params['site_title']) ? $this->params['site_title'] : 'Gitea',
					'GITEA__log__LEVEL' => 'Warn',
					'GITEA__session__COOKIE_SECURE' => $this->is_https() ? 'true' : 'false',
					// the container runs with the website UID, which has no passwd entry: Gitea falls back to $USER
					'USER' => 'git',
					'GITEA__DEFAULT__RUN_USER' => 'git',
					'USER_UID' => (string)$this->web_uid(),
					'USER_GID' => (string)$this->web_gid(),
				),
			),
		);
	}

	public function health_path() { return '/api/healthz'; }

	public function post_up() {
		$user = $this->params['admin_user'];
		// does the user exist already (retry)?
		list($rc, $out) = $this->exec_in('gitea', array('gitea', 'admin', 'user', 'list', '--admin'), null, 60);
		if($rc == 0 && preg_match('/\s'.preg_quote($user, '/').'\s/', $out)) { $this->log('Gitea: admin exists'); return; }
		// create with a random password (never in a process list), then set the real one through the API
		list($rc, $out) = $this->exec_in('gitea', array('gitea', 'admin', 'user', 'create', '--admin', '--username', $user,
			'--email', $this->params['admin_email'], '--random-password', '--random-password-length', '32', '--must-change-password=false'), null, 120);
		if($rc != 0) throw new appinstaller_exception('gitea admin user create failed');
		if(!preg_match("/generated random password is '([^']+)'/", $out, $m)) throw new appinstaller_exception('Gitea did not report the initial password');
		$tmp = $m[1];
		list($code, $body) = $this->api('PATCH', '/api/v1/admin/users/'.rawurlencode($user), array(
			'login_name' => $user, 'source_id' => 0, 'password' => $this->admin_password(), 'must_change_password' => false,
		), array('Authorization: Basic '.base64_encode($user.':'.$tmp)));
		if($code != 200) throw new appinstaller_exception('Gitea: setting the password failed (HTTP '.$code.')');
		$this->log('Gitea: '.$this->tr('Administrator angelegt: ', 'administrator created: ').$user);
	}

	public function mask($s) {
		$s = parent::mask($s);
		return preg_replace("/generated random password is '[^']+'/", "generated random password is '********'", $s);
	}

	public function hint() {
		return $this->tr('Git über HTTPS: ', 'Git over HTTPS: ').$this->url().'<user>/<repo>.git '.$this->tr('(SSH ist deaktiviert). Neue Benutzer legt der Administrator unter Site-Administration an.', '(SSH is disabled). The administrator creates new users under Site administration.');
	}
}
