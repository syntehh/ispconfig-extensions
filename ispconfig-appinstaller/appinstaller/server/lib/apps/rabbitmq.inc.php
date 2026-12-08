<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

class appinstaller_app_rabbitmq extends appinstaller_container {

	public function services() {
		return array(
			'rabbitmq' => array(
				'image' => 'rabbitmq:4-management-alpine',
				'memory' => 512,
				'ports' => array('web' => 15672, 'amqp' => 5672),
				'volumes' => array('data:/var/lib/rabbitmq'),
				'environment' => array(
					'RABBITMQ_DEFAULT_USER' => $this->params['admin_user'],
					'RABBITMQ_DEFAULT_PASS' => $this->admin_password(),
					'RABBITMQ_NODENAME' => 'rabbit@localhost',
					'HOME' => '/var/lib/rabbitmq',
				),
			),
		);
	}

	public function health_path() { return '/'; }

	public function startup_timeout() { return 240; }

	public function hint() {
		$ports = $this->ports();
		return $this->tr('AMQP für Anwendungen dieser Website: ', 'AMQP for applications of this website: ').'amqp://'.$this->params['admin_user'].':…@127.0.0.1:'.$ports['amqp'][0].'/ '.$this->tr('(nur lokal erreichbar).', '(local only).');
	}
}
