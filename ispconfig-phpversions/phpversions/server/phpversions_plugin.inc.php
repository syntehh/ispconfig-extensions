<?php

/**
 * phpversions - Server-Plugin.
 *
 * Erkennt die PHP-Versionen neu, sobald unter "Weitere PHP-Versionen" ein Eintrag
 * angelegt oder geändert wird, und auf Anforderung aus dem Panel
 * (Remote-Aktion "phpversions_scan"). Zusätzlich läuft alle 5 Minuten der
 * Cronjob 100-phpversions, der Paket-Updates (z. B. 8.4.26 -> 8.4.27) erfasst.
 */
class phpversions_plugin {

	var $plugin_name = 'phpversions_plugin';
	var $class_name = 'phpversions_plugin';

	function onInstall() {
		return true;
	}

	function onLoad() {
		global $app;

		$app->plugins->registerEvent('server_php_insert', $this->plugin_name, 'rescan');
		$app->plugins->registerEvent('server_php_update', $this->plugin_name, 'rescan');
		$app->plugins->registerEvent('server_php_delete', $this->plugin_name, 'rescan');
		$app->plugins->registerEvent('server_update', $this->plugin_name, 'rescan');
		$app->plugins->registerAction('phpversions_scan', $this->plugin_name, 'action_scan');
	}

	function rescan($event_name, $data) {
		global $app, $conf;

		// nur Einträge dieses Servers (server_update: Server-Konfiguration geändert)
		$rec = !empty($data['new']) ? $data['new'] : (!empty($data['old']) ? $data['old'] : array());
		if(isset($rec['server_id']) && intval($rec['server_id']) != intval($conf['server_id'])) return;

		$this->scan();
	}

	function action_scan($action_name, $data) {
		return $this->scan() ? 'ok' : 'warning';
	}

	private function scan() {
		global $app;

		if(!is_file('/usr/local/ispconfig/extensions/phpversions/active')) return true;

		$app->load('phpversions_detect');
		$detector = new phpversions_detect();
		$res = $detector->run();
		$app->log('phpversions: PHP-Versionen neu erkannt ('.count($res['php']).' Einträge'.(empty($res['errors']) ? '' : ', nicht erkannt: '.implode(', ', $res['errors'])).')', LOGLEVEL_DEBUG);
		return empty($res['errors']);
	}
}
