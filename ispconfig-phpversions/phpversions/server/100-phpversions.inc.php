<?php

/**
 * phpversions - Cronjob: genaue PHP-Versionen regelmäßig neu erkennen,
 * damit Paket-Updates (z. B. 8.4.26 -> 8.4.27) im Panel erscheinen.
 */
class cronjob_phpversions extends cronjob {

	protected $_schedule = '*/5 * * * *';
	protected $_run_at_new = true;

	public function onRunJob() {
		global $app;

		if(is_file('/usr/local/ispconfig/extensions/phpversions/active')) {
			$app->load('phpversions_detect');
			$detector = new phpversions_detect();
			$detector->run();
		}

		parent::onRunJob();
	}
}
