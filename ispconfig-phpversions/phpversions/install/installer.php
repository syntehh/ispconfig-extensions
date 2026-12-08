<?php

/**
 * phpversions - Installer-Klasse für das ISPConfig-Extension-Framework.
 *
 * Server-Dateien (Erkennung, Cronjob, Server-Plugin) kommen über install/file.list
 * auf jeden Server. Die Panel-Dateien werden nur kopiert, wo das Panel installiert
 * ist (Master), deshalb stehen sie hier statt in file.list.
 */

class phpversions_installer extends extension_installer_base {

	private $name = 'phpversions';

	/** Panel-Dateien: Quelle (relativ zur Extension) => Ziel (relativ zu /usr/local/ispconfig) */
	private $interface_files = array(
		'interface/lib/phpversions.inc.php' => 'interface/lib/classes/phpversions.inc.php',
		'interface/plugins/phpversions_interface_plugin.inc.php' => 'interface/lib/plugins/phpversions_interface_plugin.inc.php',
		'interface/plugins/phpversions_interface.js' => 'interface/lib/plugins/phpversions_interface.js',
		'interface/admin/phpversions.php' => 'interface/web/admin/phpversions.php',
		'interface/admin/templates/phpversions.htm' => 'interface/web/admin/templates/phpversions.htm',
		'interface/admin/lang/de_phpversions.lng' => 'interface/web/admin/lib/lang/de_phpversions.lng',
		'interface/admin/lang/en_phpversions.lng' => 'interface/web/admin/lib/lang/en_phpversions.lng',
		'interface/admin/phpversions.menu.php' => 'interface/web/admin/lib/menu.d/phpversions.menu.php',
	);

	private $plugin_link = 'server/plugins-enabled/phpversions_plugin.inc.php';
	private $plugin_target = '../plugins-available/phpversions_plugin.inc.php';

	private function has_interface() {
		return is_dir($this->ispconfig_dir.'/interface/web/admin');
	}

	private function installer_core() {
		global $app;
		$app->load('extension_installer');
		return new extension_installer();
	}

	public function install($name = '') {
		global $app;
		$app->log('phpversions: install', LOGLEVEL_DEBUG);
	}

	public function update($name = '') {
		global $app;
		$app->log('phpversions: update', LOGLEVEL_DEBUG);
	}

	public function enable($name = '') {
		global $app;

		// Server-Dateien laut file.list, legt außerdem die Datei "active" an
		$core = $this->installer_core();
		if(!$core->enable_files($this->name)) {
			$app->log('phpversions: enable_files failed: '.implode(', ', $core->getErrors()), LOGLEVEL_WARN);
			return false;
		}

		// Server-Plugin aktivieren
		$link = $this->ispconfig_dir.'/'.$this->plugin_link;
		if(is_link($link) || is_file($link)) unlink($link);
		symlink($this->plugin_target, $link);

		// Panel-Dateien
		if($this->has_interface()) {
			foreach($this->interface_files as $src => $dst) {
				$source = $this->extension_basedir.'/'.$this->name.'/'.$src;
				$target = $this->ispconfig_dir.'/'.$dst;
				if(!is_file($source)) continue;
				if(!is_dir(dirname($target))) {
					mkdir(dirname($target), 0750, true);
					chown(dirname($target), 'ispconfig');
					chgrp(dirname($target), 'ispconfig');
				}
				if(is_link($target)) unlink($target);
				copy($source, $target);
				chown($target, 'ispconfig');
				chgrp($target, 'ispconfig');
				chmod($target, 0640);
			}
		}

		// gleich einmal erkennen, damit das Panel sofort Daten hat
		$this->scan();
		return true;
	}

	public function disable($name = '') {
		global $app;

		$link = $this->ispconfig_dir.'/'.$this->plugin_link;
		if(is_link($link)) unlink($link);

		foreach($this->interface_files as $src => $dst) {
			$target = $this->ispconfig_dir.'/'.$dst;
			if(is_file($target) || is_link($target)) unlink($target);
		}

		$core = $this->installer_core();
		$core->disable_files($this->name);
		return true;
	}

	public function uninstall($name = '') {
		global $app, $conf;

		// erkannte Daten dieses Servers entfernen
		if(isset($app->dbmaster) && is_object($app->dbmaster)) {
			$app->dbmaster->query('DELETE FROM monitor_data WHERE server_id = ? AND type = ?', intval($conf['server_id']), 'phpversions');
		}
		// Eintrag des Cronjobs in der lokalen Cron-Verwaltung
		if(isset($app->db) && is_object($app->db)) {
			$app->db->query('DELETE FROM sys_cron WHERE name = ?', 'cronjob_phpversions');
		}
		// Einstellungen liegen in der Master-DB, nur dort entfernen, wo das Panel läuft
		if($this->has_interface() && isset($app->dbmaster) && is_object($app->dbmaster)) {
			$app->dbmaster->query('DELETE FROM sys_config WHERE `group` = ?', 'phpversions');
		}
	}

	private function scan() {
		global $app;
		$lib = $this->ispconfig_dir.'/server/lib/classes/phpversions_detect.inc.php';
		if(!is_file($lib)) return;
		require_once $lib;
		$detector = new phpversions_detect();
		$res = $detector->run();
		echo 'phpversions: '.count($res['php'])." PHP-Einträge geprüft".(empty($res['errors']) ? '' : ', nicht erkannt: '.implode(', ', $res['errors']))."\n";
	}
}
