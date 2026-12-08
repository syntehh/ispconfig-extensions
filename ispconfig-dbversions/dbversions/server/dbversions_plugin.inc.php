<?php
/**
 * ISPConfig-Extension "dbversions" – Server-Plugin.
 *
 * Reagiert auf Änderungen an Datenbanken (web_database), Datenbank-Benutzern (web_database_user)
 * und den Container-Einstellungen (dbversions_database) sowie auf Remote-Actions aus dem Panel.
 * Lange Aufgaben (Backup, Wiederherstellung, Update) landen in einer Warteschlange und werden vom
 * minütlichen Monitor-Cron abgearbeitet, damit server.php nicht blockiert.
 */

class dbversions_plugin {

	var $plugin_name = 'dbversions_plugin';
	var $class_name = 'dbversions_plugin';

	function onInstall() {
		return false;
	}

	function onLoad() {
		global $app;
		$app->plugins->registerEvent('database_insert', $this->plugin_name, 'database_change');
		$app->plugins->registerEvent('database_update', $this->plugin_name, 'database_change');
		$app->plugins->registerEvent('database_delete', $this->plugin_name, 'database_delete');
		$app->plugins->registerEvent('database_user_update', $this->plugin_name, 'user_change');
		$app->plugins->registerEvent('database_user_delete', $this->plugin_name, 'user_change');
		$app->plugins->registerEvent('dbversions_database_insert', $this->plugin_name, 'settings_change');
		$app->plugins->registerEvent('dbversions_database_update', $this->plugin_name, 'settings_change');
		$app->plugins->registerEvent('dbversions_database_delete', $this->plugin_name, 'settings_delete');
		$app->plugins->registerEvent('dbversions_userpw_insert', $this->plugin_name, 'user_change');
		$app->plugins->registerEvent('dbversions_userpw_update', $this->plugin_name, 'user_change');
		foreach(array('dbv_restart', 'dbv_update', 'dbv_backup', 'dbv_restore', 'dbv_bdelete', 'dbv_bexport', 'dbv_pull') as $a) {
			$app->plugins->registerAction($a, $this->plugin_name, 'action');
		}
	}

	/** Treiber für diesen Server, null wenn die Extension hier nicht freigeschaltet ist */
	public static function driver() {
		global $app, $conf;
		require_once SCRIPT_PATH.'/lib/dbversions/dbversions_driver.inc.php';
		$srv = $app->dbmaster->queryOneRecord("SELECT * FROM dbversions_server WHERE server_id = ?", $conf['server_id']);
		if(!$srv || $srv['enabled'] != 'y') return null;
		return new dbversions_driver($srv);
	}

	private function is_container($type) {
		require_once SCRIPT_PATH.'/lib/dbversions/dbversions_catalog.inc.php';
		return dbversions_catalog::is_container_type($type);
	}

	private function run_apply($database_id, $opts = array()) {
		global $app;
		$drv = self::driver();
		if(!$drv) {
			$app->log('dbversions: Server nicht für Container-Datenbanken freigeschaltet, Datenbank '.$database_id.' nicht angewendet.', LOGLEVEL_WARN);
			return;
		}
		if(!$drv->lock()) { $app->log('dbversions: Lock nicht erhalten', LOGLEVEL_WARN); return; }
		try {
			$drv->apply($database_id, $opts);
		} catch(Exception $e) {
			$app->log('dbversions: Datenbank '.$database_id.': '.$e->getMessage(), LOGLEVEL_WARN);
			$drv->set_status($database_id, array('state' => 'error', 'last_error' => $e->getMessage()));
		}
		$drv->unlock();
	}

	function database_change($event_name, $data) {
		global $app, $conf;
		$new = isset($data['new']) ? $data['new'] : array();
		$old = isset($data['old']) ? $data['old'] : array();
		$new_c = !empty($new['type']) && $this->is_container($new['type']);
		$old_c = !empty($old['type']) && $this->is_container($old['type']);
		if(!$new_c && !$old_c) return;
		$sid = isset($new['server_id']) ? $new['server_id'] : $old['server_id'];
		if($sid != $conf['server_id']) {
			// Datenbank wurde auf einen anderen Server verschoben: hier entfernen
			if($old_c && $old['server_id'] == $conf['server_id']) $this->settings_delete($event_name, array('old' => array('database_id' => $old['database_id'])));
			return;
		}
		if($old_c && !$new_c) {
			// Kein Löschen der Daten: nur der Container wird entfernt (Daten bleiben unter db<ID>)
			$app->log('dbversions: Datenbank '.$old['database_id'].' ist keine Container-Datenbank mehr (Typ "'.$new['type'].'"), Container entfernt, Daten bleiben erhalten', LOGLEVEL_WARN);
			$drv = self::driver();
			if($drv && $drv->lock()) { $drv->remove($old['database_id'], false); $drv->unlock(); }
			return;
		}
		$this->run_apply($new['database_id']);
	}

	function database_delete($event_name, $data) {
		global $app, $conf;
		$old = $data['old'];
		if(empty($old['type']) || !$this->is_container($old['type']) || $old['server_id'] != $conf['server_id']) return;
		$drv = self::driver();
		if(!$drv) return;
		if($drv->lock()) {
			$drv->remove($old['database_id'], true);
			$drv->unlock();
		}
	}

	function settings_change($event_name, $data) {
		global $conf;
		$new = $data['new'];
		if($new['server_id'] != $conf['server_id']) return;
		$this->run_apply($new['database_id']);
	}

	function settings_delete($event_name, $data) {
		global $app, $conf;
		$old = $data['old'];
		// Nur entfernen, wenn es die Datenbank nicht mehr als Container-Datenbank gibt
		$db = $app->db->queryOneRecord("SELECT type, server_id FROM web_database WHERE database_id = ?", $old['database_id']);
		if($db && $this->is_container($db['type']) && $db['server_id'] == $conf['server_id']) return;
		$drv = self::driver();
		if($drv && $drv->lock()) {
			$drv->remove($old['database_id'], !$db);
			$drv->unlock();
		}
	}

	function user_change($event_name, $data) {
		global $app, $conf;
		$uid = isset($data['new']['database_user_id']) ? $data['new']['database_user_id'] : $data['old']['database_user_id'];
		$rows = $app->db->queryAllRecords("SELECT database_id, type FROM web_database WHERE server_id = ? AND (database_user_id = ? OR database_ro_user_id = ?)", $conf['server_id'], $uid, $uid);
		// Nur Benutzer/Passwörter abgleichen, wenn sich etwas geändert hat (der Core meldet bei jedem
		// Speichern einer Datenbank auch ein Update des Benutzers)
		$drv = null;
		foreach($rows as $r) {
			if(!$this->is_container($r['type'])) continue;
			if(!$drv) { $drv = self::driver(); if(!$drv || !$drv->lock()) return; }
			try {
				$ctx = $drv->context($r['database_id']);
				if(!$ctx || $ctx['db']['active'] != 'y') continue;
				$st = $drv->inspect($r['database_id']);
				if($st['running'] && $drv->ping($ctx)) $drv->sync($ctx);
				else $drv->set_status($r['database_id'], array('pending' => 'sync'));
			} catch(Exception $e) {
				$app->log('dbversions: Datenbank '.$r['database_id'].': '.$e->getMessage(), LOGLEVEL_WARN);
			}
		}
		if($drv) $drv->unlock();
	}

	/** Remote-Actions aus dem Panel. Parameter: JSON {"database_id":..,"backup_id":..} */
	function action($action_name, $data) {
		global $app, $conf;
		$p = json_decode($data, true);
		if(!is_array($p)) $p = array();
		$drv = self::driver();
		if(!$drv) return 'error';
		$id = isset($p['database_id']) ? intval($p['database_id']) : 0;
		if($action_name == 'dbv_pull') {
			$this->queue(array('job' => 'pull'));
			return 'ok';
		}
		if($id <= 0) return 'error';
		$db = $app->db->queryOneRecord("SELECT database_id, type, server_id FROM web_database WHERE database_id = ?", $id);
		if(!$db || $db['server_id'] != $conf['server_id'] || !$this->is_container($db['type'])) return 'error';
		if($action_name == 'dbv_restart') {
			if(!$drv->lock()) return 'error';
			$st = $drv->inspect($id);
			if($st['exists']) {
				list($rc, , $err) = $drv->docker(array('restart', '-t', '120', $drv->cname($id)), null, null, 240);
				$drv->set_status($id, array('action_msg' => $rc == 0 ? 'Datenbank neu gestartet.' : 'Neustart fehlgeschlagen: '.trim($err), 'action_time' => time()));
			} else {
				try { $drv->apply($id); $drv->set_status($id, array('action_msg' => 'Datenbank neu erstellt.', 'action_time' => time())); }
				catch(Exception $e) { $drv->set_status($id, array('action_msg' => $e->getMessage(), 'action_time' => time())); }
			}
			$drv->unlock();
			return 'ok';
		}
		$map = array('dbv_update' => 'update', 'dbv_backup' => 'backup', 'dbv_restore' => 'restore', 'dbv_bdelete' => 'bdelete', 'dbv_bexport' => 'bexport');
		$job = array('job' => $map[$action_name], 'database_id' => $id, 'backup_id' => isset($p['backup_id']) ? intval($p['backup_id']) : 0);
		$this->queue($job);
		$drv->set_status($id, array('action_msg' => 'Auftrag angenommen, wird ausgeführt …', 'action_time' => time()));
		return 'ok';
	}

	private function queue($job) {
		$drv = self::driver();
		$dir = $drv->base_dir().'/jobs';
		if(!is_dir($dir)) mkdir($dir, 0700, true);
		$job['time'] = time();
		file_put_contents($dir.'/'.sprintf('%.6f', microtime(true)).'-'.bin2hex(random_bytes(3)).'.json', json_encode($job));
	}
}
