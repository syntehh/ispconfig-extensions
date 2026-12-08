<?php
/**
 * ISPConfig-Extension "dbversions" – Installer-Klasse für das Extension-Framework.
 */

class dbversions_installer extends extension_installer_base {

	private function framework() {
		global $app;
		if(isset($app->extension_installer) && is_object($app->extension_installer)) return $app->extension_installer;
		if(!class_exists('extension_installer')) require_once $this->ispconfig_dir.'/server/lib/classes/extension_installer.inc.php';
		return new extension_installer();
	}

	public function install() {
		// Neuinstallation merken: beim ersten enable() wird der lokale Server freigeschaltet, wenn Docker läuft
		touch($this->extension_basedir.'/dbversions/.fresh_install');
	}

	public function update() {
	}

	public function uninstall() {
		global $app;
		// Container stoppen und entfernen, Daten bleiben unter dem Datenverzeichnis erhalten
		$docker = is_executable('/usr/bin/docker') ? '/usr/bin/docker' : '';
		if($docker) {
			$ids = array();
			exec(escapeshellarg($docker).' ps -aq --filter label=ispconfig.dbversions=1 2>/dev/null', $ids);
			foreach($ids as $cid) {
				if(preg_match('/^[a-f0-9]{6,64}$/', trim($cid))) {
					exec(escapeshellarg($docker).' stop -t 120 '.escapeshellarg(trim($cid)).' >/dev/null 2>&1');
					exec(escapeshellarg($docker).' rm -f '.escapeshellarg(trim($cid)).' >/dev/null 2>&1');
				}
			}
			exec(escapeshellarg($docker).' network rm ispc-dbv >/dev/null 2>&1');
		}
		foreach(array('/usr/sbin/iptables', '/sbin/iptables') as $ipt) {
			if(!is_executable($ipt)) continue;
			for($i = 0; $i < 10; $i++) { exec(escapeshellarg($ipt).' -w -D DOCKER-USER -j ISPC-DBV >/dev/null 2>&1', $o, $rc); if($rc != 0) break; }
			exec(escapeshellarg($ipt).' -w -F ISPC-DBV >/dev/null 2>&1');
			exec(escapeshellarg($ipt).' -w -X ISPC-DBV >/dev/null 2>&1');
			break;
		}
	}

	public function enable() {
		global $app;
		$fw = $this->framework();
		$fw->enable_files('dbversions');
		$this->ids_whitelist(true);
		// Zwischengespeicherte Formularvorlagen verwerfen
		foreach(glob($this->ispconfig_dir.'/interface/temp/dbversions_database_edit_*.htm') as $f) @unlink($f);
		$this->auto_enable_local_server();
	}

	public function disable() {
		$fw = $this->framework();
		$fw->disable_files('dbversions');
		$this->ids_whitelist(false);
		foreach(glob($this->ispconfig_dir.'/interface/temp/dbversions_database_edit_*.htm') as $f) @unlink($f);
	}

	/**
	 * PHPIDS (Intrusion Detection) würde "--sql-mode=…" o. Ä. im Feld "Datenbank-Einstellungen" als Angriff werten.
	 * Die .custom-Datei ersetzt die Standardliste, daher wird sie bei Bedarf als Kopie angelegt.
	 */
	private function ids_whitelist($add) {
		$dir = $this->ispconfig_dir.'/security';
		if(!is_dir($dir)) return;
		$custom = $dir.'/ids.whitelist.custom';
		$begin = '# BEGIN dbversions';
		$end = '# END dbversions';
		$content = is_file($custom) ? file_get_contents($custom) : (is_file($dir.'/ids.whitelist') ? file_get_contents($dir.'/ids.whitelist') : '');
		$content = preg_replace('/\n?'.preg_quote($begin, '/').'.*?'.preg_quote($end, '/').'\n?/s', "\n", $content);
		if($add) {
			$content = rtrim($content)."\n".$begin."\nany:/sites/database_edit.php:POST.dbv_settings\nany:/sites/database_edit.php:POST.dbv_timezone\n".$end."\n";
		}
		if(!$add && !is_file($custom)) return;
		file_put_contents($custom, $content);
	}

	private function auto_enable_local_server() {
		global $app, $conf;
		$flag = $this->extension_basedir.'/dbversions/.fresh_install';
		if(!is_file($flag)) return;
		@unlink($flag);
		if(!isset($app->dbmaster) || !isset($conf['server_id'])) return;
		if(!is_executable('/usr/bin/docker')) return;
		exec('/usr/bin/docker version --format "{{.Server.Version}}" 2>/dev/null', $out, $rc);
		if($rc != 0) return;
		require_once $this->extension_basedir.'/dbversions/lib/dbversions_catalog.inc.php';
		$srv = $app->dbmaster->queryOneRecord("SELECT server_id FROM server WHERE server_id = ? AND db_server = 1", $conf['server_id']);
		if(!$srv) return;
		$exists = $app->dbmaster->queryOneRecord("SELECT server_id FROM dbversions_server WHERE server_id = ?", $conf['server_id']);
		if($exists) return;
		$app->dbmaster->query("INSERT INTO dbversions_server (server_id, enabled, versions) VALUES (?, 'y', ?)", $conf['server_id'], implode(',', dbversions_catalog::default_versions()));
		if(!defined('DBV_LOG_INFO')) define('DBV_LOG_INFO', 0);
		$app->log('dbversions: Server '.$conf['server_id'].' für Container-Datenbanken freigeschaltet (Docker gefunden)', DBV_LOG_INFO);
	}
}
