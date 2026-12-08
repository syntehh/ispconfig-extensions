<?php
/**
 * ISPConfig extension "localca" - every minute.
 * Master: CA creation, issuing / renewing certificates. Every server: CA in the system trust store.
 */
class cronjob_localca extends cronjob {

	protected $_schedule = '* * * * *';
	protected $_run_at_new = true;

	public function onRunJob() {
		global $app;
		if(!is_file('/usr/local/ispconfig/extensions/localca/active')) return;
		$lib = '/usr/local/ispconfig/server/lib/localca/localca_server.inc.php';
		if(!is_file($lib)) return;
		require_once $lib;
		try {
			$s = new localca_server();
			$s->run();
		} catch(Throwable $e) {
			$app->log('localca: '.$e->getMessage(), LOGLEVEL_WARN);
		}
		parent::onRunJob();
	}
}
