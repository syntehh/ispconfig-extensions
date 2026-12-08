<?php
/**
 * ISPConfig-Extension "dbversions" – Interface-Plugin für Sites → Datenbanken.
 *
 * - ersetzt im Formular "Typ" durch "Datenbank-Version" (System-MySQL/-PostgreSQL + Container-Versionen)
 * - ergänzt "Erweiterte Einstellungen" (SSL, Zeitzone, Update-Zeitplan, RAM, Datenbank-Einstellungen)
 *   sowie Status, Backups und Adminer für Container-Datenbanken
 * - prüft Limits und Eingaben und speichert die Einstellungen in dbversions_database (Datalog)
 */

class dbversions_ui_plugin {

	var $plugin_name = 'dbversions_ui_plugin';
	var $class_name = 'dbversions_ui_plugin';

	private $pending = null;

	function onLoad() {
		global $app;
		$m = 'dbversions';
		$app->plugin->registerEvent('sites:database:on_after_formdef', $this->plugin_name, 'on_formdef', $m);
		$app->plugin->registerEvent('sites:database:on_after_onShowEnd', $this->plugin_name, 'on_show', $m);
		$app->plugin->registerEvent('sites:database:on_before_insert', $this->plugin_name, 'on_before_save', $m);
		$app->plugin->registerEvent('sites:database:on_before_update', $this->plugin_name, 'on_before_save', $m);
		$app->plugin->registerEvent('sites:database:on_after_insert', $this->plugin_name, 'on_after_save', $m);
		$app->plugin->registerEvent('sites:database:on_after_update', $this->plugin_name, 'on_after_save', $m);
		$app->plugin->registerEvent('sites:database:on_after_delete', $this->plugin_name, 'on_after_delete', $m);
		$app->plugin->registerEvent('sites:database:on_remote_after_formdef', $this->plugin_name, 'on_remote_formdef', $m);
		$app->plugin->registerEvent('sites:database_user:on_after_insert', $this->plugin_name, 'on_user_save', $m);
		$app->plugin->registerEvent('sites:database_user:on_after_update', $this->plugin_name, 'on_user_save', $m);
		$app->plugin->registerEvent('sites:database_user:on_after_delete', $this->plugin_name, 'on_user_delete', $m);
	}

	private function load() {
		require_once ISPC_WEB_PATH.'/dbversions/lib/dbversions_panel.inc.php';
		dbversions_panel::init();
	}

	// ------------------------------------------------------------------ Formular-Definition

	function on_formdef($event_name, $tform) {
		global $app;
		$this->load();
		if(!isset($app->tform->formDef['tabs']['database'])) return;
		$app->uses('getconf');
		// Texte
		$app->tform->wordbook = array_merge($app->tform->wordbook, dbversions_panel::wordbook());
		// Container-Typen als gültige Werte
		foreach(dbversions_catalog::versions() as $k => $v) $app->tform->formDef['tabs']['database']['fields']['type']['value'][$k] = $v['label'];
		// Formular-Vorlage mit Versionsauswahl und erweiterten Einstellungen
		$tpl = $this->build_template();
		if($tpl) $app->tform->formDef['tabs']['database']['template'] = $tpl;
	}

	/** Remote-API: Container-Datenbanken lassen sich darüber nicht anlegen oder umstellen */
	function on_remote_formdef($event_name, $remoting_lib) {
		global $app;
		$this->load();
		if(isset($remoting_lib->formDef['fields']['type'])) {
			$remoting_lib->formDef['fields']['type']['validators'][] = array('type' => 'REGEX', 'regex' => '/^(mysql|postgresql|mongo)$/',
				'errmsg' => 'Container-Datenbanken (dbversions) können nur im Panel angelegt und geändert werden.');
		}
	}

	/**
	 * Erzeugt aus der Core-Vorlage (bzw. der Theme-Variante) eine Kopie mit den Erweiterungen.
	 * Die Kopie liegt in interface/temp und wird bei jeder Änderung einer Quelle neu erzeugt.
	 */
	private function build_template() {
		$base = ISPC_WEB_PATH.'/sites/templates/database_edit.htm';
		if(isset($_SESSION['s']['theme'])) {
			$t = ISPC_THEMES_PATH.'/'.$_SESSION['s']['theme'].'/templates/sites/database_edit.htm';
			if(is_file($t)) $base = $t;
		}
		$dir = ISPC_WEB_PATH.'/dbversions/templates';
		$parts = array('version' => $dir.'/version_block.htm', 'advanced' => $dir.'/advanced_block.htm');
		if(!is_file($base) || !is_file($parts['version']) || !is_file($parts['advanced'])) return '';
		$core = file_get_contents($base);
		$version = file_get_contents($parts['version']);
		$advanced = file_get_contents($parts['advanced']);
		$hash = md5($core.$version.$advanced.@file_get_contents(ISPC_WEB_PATH.'/dbversions/version'));
		$target = ISPC_ROOT_PATH.'/temp/dbversions_database_edit_'.$hash.'.htm';
		if(is_file($target)) return $target;

		$out = preg_replace('~<div class="form-group">\s*<tmpl_if name="type_value">.*?</tmpl_if>\s*</div>~s', str_replace('$', '\\$', $version), $core, 1, $count);
		if(!$count) $out = $version."\n".$core;
		$marker = '<input type="hidden" name="id"';
		$pos = strpos($out, $marker);
		if($pos !== false) $out = substr($out, 0, $pos).$advanced."\n        ".substr($out, $pos);
		else $out .= "\n".$advanced;

		foreach(glob(ISPC_ROOT_PATH.'/temp/dbversions_database_edit_*.htm') as $old) @unlink($old);
		file_put_contents($target.'.tmp', $out);
		rename($target.'.tmp', $target);
		return $target;
	}

	// ------------------------------------------------------------------ Anzeige

	function on_show($event_name, $page) {
		global $app;
		$this->load();
		if(!isset($app->tform->formDef['tabs']['database'])) return;
		$app->uses('getconf');
		$is_admin = $_SESSION['s']['user']['typ'] == 'admin';
		$id = intval($page->id);
		$rec = $page->dataRecord;
		$posted = count($_POST) > 1;
		$tmp = $id > 0 ? $app->db->queryOneRecord("SELECT type FROM web_database WHERE database_id = ?", $id) : null;
		$current_type = $tmp ? $tmp['type'] : '';
		$type = $posted && isset($_POST['type']) ? $_POST['type'] : ($id > 0 ? $current_type : 'mysql');
		$dbv = $id > 0 ? $app->db->queryOneRecord("SELECT * FROM dbversions_database WHERE database_id = ?", $id) : null;

		// Server: beim Bearbeiten fest, bei neu der vorausgewählte bzw. erste erlaubte
		$server_id = intval(isset($rec['server_id']) ? $rec['server_id'] : 0);
		if(!$server_id && !$is_admin) {
			$c = $this->client_row();
			if($c) {
				$ids = array_filter(array_map('intval', explode(',', (string)$c['db_servers'])));
				$server_id = intval($c['default_dbserver']) && in_array(intval($c['default_dbserver']), $ids) ? intval($c['default_dbserver']) : intval(reset($ids));
			}
		}
		if(!$server_id) {
			$settings = $app->getconf->get_global_config('sites');
			$server_id = intval($settings['default_dbserver']);
		}
		if(!$server_id) {
			$tmp = $app->db->queryOneRecord("SELECT server_id FROM server WHERE db_server = 1 AND mirror_server_id = 0 ORDER BY server_name LIMIT 1");
			$server_id = $tmp ? intval($tmp['server_id']) : 0;
		}

		// Erlaubte Versionen je Server (für den Wechsel des Servers im Formular)
		$by_server = array();
		foreach($app->db->queryAllRecords("SELECT server_id FROM dbversions_server WHERE enabled = 'y'") as $s) {
			$by_server[$s['server_id']] = dbversions_panel::enabled_versions($s['server_id']);
		}

		if($id > 0) {
			if(dbversions_catalog::is_container_type($current_type)) {
				$targets = dbversions_catalog::upgrade_targets($current_type);
				$enabled = isset($by_server[$rec['server_id']]) ? $by_server[$rec['server_id']] : array();
				$targets = array_values(array_intersect($targets, $enabled));
				$allowed = array_merge(array($current_type), $targets);
				$app->tpl->setVar('dbv_type_options', dbversions_panel::type_options($allowed, $type, false));
				$app->tpl->setVar('dbv_type_locked', count($targets) == 0 ? 1 : 0);
			} else {
				$app->tpl->setVar('dbv_type_options', dbversions_panel::type_options(array(), $current_type, true));
				$app->tpl->setVar('dbv_type_locked', 1);
			}
			$app->tpl->setVar('dbv_current_type', $current_type, true);
		} else {
			$allowed = isset($by_server[$server_id]) ? $by_server[$server_id] : array();
			if(!$is_admin && !$this->client_may_use()) $allowed = array();
			$app->tpl->setVar('dbv_type_options', dbversions_panel::type_options($allowed, $type, true));
			$app->tpl->setVar('dbv_type_locked', 0);
			$app->tpl->setVar('dbv_current_type', '');
			if(!$is_admin && !$this->client_may_use()) $by_server = array();
		}

		// Werte der erweiterten Einstellungen
		$srv = dbversions_panel::server($server_id);
		$mem_default = $srv ? intval($srv['memory_default']) : 1024;
		$vals = array(
			'ssl_enforce' => $dbv ? $dbv['ssl_enforce'] : 'n',
			'timezone' => $dbv ? $dbv['timezone'] : $this->default_timezone(),
			'update_schedule' => $dbv ? $dbv['update_schedule'] : 'never',
			'memory_limit' => $dbv ? intval($dbv['memory_limit']) : $mem_default,
			'settings' => $dbv ? $dbv['settings'] : '',
		);
		if($posted) {
			$vals['ssl_enforce'] = isset($_POST['dbv_ssl_enforce']) && $_POST['dbv_ssl_enforce'] == 'y' ? 'y' : 'n';
			foreach(array('timezone', 'update_schedule', 'memory_limit', 'settings') as $k) if(isset($_POST['dbv_'.$k])) $vals[$k] = $_POST['dbv_'.$k];
		}
		$app->tpl->setVar('dbv_ssl_enforce_checked', $vals['ssl_enforce'] == 'y' ? 'checked="checked"' : '');
		$app->tpl->setVar('dbv_memory_limit', intval($vals['memory_limit']));
		$app->tpl->setVar('dbv_settings', $vals['settings'], true);
		$tz = '';
		foreach(timezone_identifiers_list() as $z) $tz .= '<option value="'.dbversions_panel::h($z).'"'.($z == $vals['timezone'] ? ' selected="selected"' : '').'>'.dbversions_panel::h($z).'</option>';
		$app->tpl->setVar('dbv_timezone_options', $tz);
		$us = '';
		foreach(dbversions_catalog::update_schedules() as $k => $l) {
			if($_SESSION['s']['language'] != 'de') $l = array('never' => 'never', 'daily' => 'daily', 'weekly' => 'weekly (Sundays)', 'monthly' => 'monthly (1st)')[$k];
			$us .= '<option value="'.$k.'"'.($k == $vals['update_schedule'] ? ' selected="selected"' : '').'>'.dbversions_panel::h($l).'</option>';
		}
		$app->tpl->setVar('dbv_update_schedule_options', $us);

		// Speicher-Grenzen
		$mem_max = $srv ? intval($srv['memory_max']) : 8192;
		if(!$is_admin) {
			$lim = $this->client_limit('limit_dbversions_memory');
			if($lim >= 0 && $lim < $mem_max) $mem_max = max(256, $lim);
		}
		$app->tpl->setVar('dbv_memory_max', $mem_max);

		// Daten für das Skript
		$js = array(
			'id' => $id,
			'type' => $type,
			'current_type' => $current_type,
			'container' => dbversions_catalog::is_container_type($current_type),
			'by_server' => $by_server,
			'directives' => dbversions_panel::directives_map(),
			'lang' => dbversions_panel::wordbook(),
			'is_admin' => $is_admin,
			'port' => $dbv ? intval($dbv['host_port']) : 0,
			'version' => @trim(file_get_contents(ISPC_WEB_PATH.'/dbversions/version')),
		);
		$app->tpl->setVar('dbv_js', json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE));
		$app->tpl->setVar('dbv_asset_version', rawurlencode($js['version']));
	}

	private function default_timezone() {
		$tz = @trim((string)@file_get_contents('/etc/timezone'));
		if($tz == '' || $tz == 'Etc/UTC' || !in_array($tz, timezone_identifiers_list(), true)) $tz = date_default_timezone_get();
		if($tz == '' || $tz == 'UTC' || !in_array($tz, timezone_identifiers_list(), true)) $tz = 'Europe/Berlin';
		return $tz;
	}

	// ------------------------------------------------------------------ Limits

	private function client_row() {
		global $app;
		$gid = intval($_SESSION['s']['user']['default_group']);
		return $app->db->queryOneRecord("SELECT client.* FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", $gid);
	}

	private function client_limit($col) {
		$c = $this->client_row();
		return ($c && isset($c[$col])) ? intval($c[$col]) : -1;
	}

	private function client_may_use() {
		return $this->client_limit('limit_dbversions') != 0;
	}

	// ------------------------------------------------------------------ Speichern

	function on_before_save($event_name, $page) {
		global $app;
		$this->load();
		$this->pending = null;
		$wb = dbversions_panel::wordbook();
		$rec = &$page->dataRecord;
		$is_admin = $_SESSION['s']['user']['typ'] == 'admin';
		$is_update = $page->id > 0;
		$old = $is_update ? $app->db->queryOneRecord("SELECT * FROM web_database WHERE database_id = ?", $page->id) : null;
		// Fehlt der Typ im Formular (z. B. ungültige Auswahl), bleibt beim Bearbeiten der bisherige erhalten
		if($is_update && (!isset($rec['type']) || $rec['type'] === '' || $rec['type'] === null)) $rec['type'] = $old['type'];
		if(!$is_update && (!isset($rec['type']) || $rec['type'] === '')) $rec['type'] = 'mysql';
		$type = $rec['type'];
		$new_c = dbversions_catalog::is_container_type($type);
		$old_c = $old && dbversions_catalog::is_container_type($old['type']);

		if($is_update) {
			if($old_c && !$new_c) { $app->tform->errorMessage .= $wb['dbv_err_change_type_txt'].'<br />'; $rec['type'] = $old['type']; return; }
			if(!$old_c && $new_c) { $app->tform->errorMessage .= $wb['dbv_err_to_container_txt'].'<br />'; $rec['type'] = $old['type']; return; }
			if($old_c && $type != $old['type'] && !in_array($type, dbversions_catalog::upgrade_targets($old['type']))) {
				$app->tform->errorMessage .= $wb['dbv_err_change_type_txt'].'<br />'; $rec['type'] = $old['type']; return;
			}
			if($old_c && $type != $old['type']) {
				// Nur ein Upgrade-Schritt zur Zeit: der laufende Server muss die bisherige Version haben
				$st = $app->db->queryOneRecord("SELECT version_full, health FROM dbversions_status WHERE database_id = ?", $page->id);
				$ov = dbversions_catalog::get($old['type']);
				$series = $ov ? dbversions_catalog::series($ov) : '';
				if(!$st || $st['health'] != 'healthy' || strpos((string)$st['version_full'], $series.'.') !== 0) {
					$app->tform->errorMessage .= $wb['dbv_err_upgrade_pending_txt'].'<br />'; $rec['type'] = $old['type']; return;
				}
			}
			if($old_c && isset($rec['database_name']) && $rec['database_name'] != $old['database_name']) {
				$app->tform->errorMessage .= $wb['dbv_err_rename_txt'].'<br />';
				return;
			}
		}
		if(!$new_c) return;

		$server_id = intval($is_update ? $old['server_id'] : $rec['server_id']);
		$srv = dbversions_panel::server($server_id);
		if(!$srv || $srv['enabled'] != 'y') { $app->tform->errorMessage .= $wb['dbv_err_server_txt'].'<br />'; return; }
		$enabled = dbversions_panel::enabled_versions($server_id);
		if(!in_array($type, $enabled) && (!$is_update || $type != $old['type'])) { $app->tform->errorMessage .= $wb['dbv_err_version_txt'].'<br />'; return; }
		$ver = dbversions_catalog::get($type);

		// Anzahl-Limit (Kunde und Reseller)
		if(!$is_update && !$is_admin) {
			$client = $this->client_row();
			$limit = $client ? intval($client['limit_dbversions']) : 0;
			if($limit >= 0) {
				$n = dbversions_panel::count_container_dbs('sys_groupid = ?', array(intval($_SESSION['s']['user']['default_group'])));
				if($n >= $limit) { $app->tform->errorMessage .= $wb['dbv_err_limit_txt'].'<br />'; return; }
			}
			if($client && $client['parent_client_id'] > 0) {
				$res = $app->db->queryOneRecord("SELECT limit_dbversions FROM client WHERE client_id = ?", $client['parent_client_id']);
				if($res && intval($res['limit_dbversions']) >= 0) {
					$groups = $app->db->queryAllRecords("SELECT sys_group.groupid FROM sys_group, client WHERE sys_group.client_id = client.client_id AND (client.parent_client_id = ? OR client.client_id = ?)", $client['parent_client_id'], $client['parent_client_id']);
					$ids = array_map(function($g) { return intval($g['groupid']); }, $groups);
					$n = $ids ? dbversions_panel::count_container_dbs('sys_groupid IN ?', array($ids)) : 0;
					if($n >= intval($res['limit_dbversions'])) { $app->tform->errorMessage .= 'Reseller: '.$wb['dbv_err_limit_txt'].'<br />'; return; }
				}
			}
		}

		// Eingaben
		$dbv_old = $is_update ? $app->db->queryOneRecord("SELECT * FROM dbversions_database WHERE database_id = ?", $page->id) : null;
		$ssl = isset($_POST['dbv_ssl_enforce']) && $_POST['dbv_ssl_enforce'] == 'y' ? 'y' : 'n';
		if($ssl == 'y' && !dbversions_catalog::features($ver)['tls']) {
			$app->tform->errorMessage .= str_replace('{version}', dbversions_panel::h($ver['label']), $wb['dbv_err_no_tls_txt']).'<br />';
		}
		$tz = isset($_POST['dbv_timezone']) ? trim($_POST['dbv_timezone']) : 'Europe/Berlin';
		if(!in_array($tz, timezone_identifiers_list(), true)) $app->tform->errorMessage .= $wb['dbv_err_timezone_txt'].'<br />';
		$sched = isset($_POST['dbv_update_schedule']) ? $_POST['dbv_update_schedule'] : 'never';
		if(!isset(dbversions_catalog::update_schedules()[$sched])) $sched = 'never';
		$mem = isset($_POST['dbv_memory_limit']) ? intval($_POST['dbv_memory_limit']) : intval($srv['memory_default']);
		$mem_max = intval($srv['memory_max']);
		if(!$is_admin) {
			$lim = $this->client_limit('limit_dbversions_memory');
			if($lim >= 0 && $lim < $mem_max) $mem_max = $lim;
			// eine vom Admin gesetzte höhere Grenze bleibt beim Bearbeiten erhalten
			if($dbv_old && intval($dbv_old['memory_limit']) > $mem_max && $mem == intval($dbv_old['memory_limit'])) $mem_max = $mem;
		}
		if($mem < 256 || $mem > max(256, $mem_max)) {
			$app->tform->errorMessage .= str_replace(array('{min}', '{max}'), array(256, max(256, $mem_max)), $wb['dbv_err_memory_txt']).'<br />';
		}
		$settings = isset($_POST['dbv_settings']) ? str_replace("\r\n", "\n", (string)$_POST['dbv_settings']) : '';
		$errors = array();
		dbversions_catalog::parse_settings($type, $settings, $mem, $errors);
		foreach($errors as $e) $app->tform->errorMessage .= $wb['dbv_settings_txt'].': '.$e.'<br />';

		// Benutzer und Passwort-Hashes
		if(empty($rec['database_user_id'])) {
			$app->tform->errorMessage .= $wb['dbv_err_user_required_txt'].'<br />';
		} else {
			foreach(array('database_user_id', 'database_ro_user_id') as $col) {
				if(empty($rec[$col])) continue;
				$u = $app->db->queryOneRecord("SELECT database_user_id, database_user, database_password_sha2, database_password_postgres FROM web_database_user WHERE database_user_id = ?", $rec[$col]);
				if(!$u) continue;
				$feat = dbversions_catalog::features($ver);
				if($ver['engine'] == 'pgsql' && $feat['scram'] && strpos((string)$u['database_password_postgres'], 'SCRAM-SHA-256$') !== 0) {
					$app->tform->errorMessage .= str_replace('{user}', dbversions_panel::h($u['database_user']), $wb['dbv_err_pg_password_txt']).'<br />';
				}
				if($ver['engine'] == 'pgsql' && !$feat['scram']) {
					$pw = $app->db->queryOneRecord("SELECT database_user, md5_hash FROM dbversions_userpw WHERE database_user_id = ?", $u['database_user_id']);
					if(!$pw || $pw['database_user'] !== $u['database_user'] || $pw['md5_hash'] === '') {
						$app->tform->errorMessage .= str_replace(array('{user}', '{version}'), array(dbversions_panel::h($u['database_user']), dbversions_panel::h($ver['label'])), $wb['dbv_err_pg_md5_txt']).'<br />';
					}
				}
				if($ver['engine'] == 'mysql' && !$feat['native'] && empty($u['database_password_sha2'])) {
					$app->tform->errorMessage .= str_replace('{user}', dbversions_panel::h($u['database_user']), $wb['dbv_err_sha2_password_txt']).'<br />';
				}
			}
		}
		if($ver['engine'] == 'pgsql') $rec['database_charset'] = '';

		// Port
		$port = $dbv_old ? intval($dbv_old['host_port']) : dbversions_panel::free_port($server_id);
		if(!$port) $app->tform->errorMessage .= $wb['dbv_err_no_port_txt'].'<br />';

		$this->pending = array(
			'server_id' => $server_id,
			'host_port' => $port,
			'memory_limit' => $mem,
			'ssl_enforce' => $ssl,
			'timezone' => $tz,
			'update_schedule' => $sched,
			'settings' => $settings,
		);
	}

	function on_after_save($event_name, $page) {
		global $app;
		$this->load();
		if(!$this->pending || $app->tform->errorMessage != '') return;
		$id = intval($page->id);
		$db = $app->db->queryOneRecord("SELECT * FROM web_database WHERE database_id = ?", $id);
		if(!$db || !dbversions_catalog::is_container_type($db['type'])) return;
		$row = $this->pending;
		$row['sys_userid'] = $db['sys_userid'];
		$row['sys_groupid'] = $db['sys_groupid'];
		$row['sys_perm_user'] = 'riud';
		$row['sys_perm_group'] = 'riud';
		$row['sys_perm_other'] = '';
		$existing = $app->db->queryOneRecord("SELECT * FROM dbversions_database WHERE database_id = ?", $id);
		if($existing) {
			$changed = false;
			foreach($row as $k => $v) if((string)$existing[$k] !== (string)$v) $changed = true;
			if($changed) $app->db->datalogUpdate('dbversions_database', $row, 'dbv_id', $existing['dbv_id']);
		} else {
			$row['database_id'] = $id;
			$app->db->datalogInsert('dbversions_database', $row, 'dbv_id');
		}
		$this->pending = null;
	}

	/**
	 * PostgreSQL vor Version 10 kennt nur md5-Passwörter (md5(passwort + benutzername)). ISPConfig speichert
	 * dafür nichts; beim Speichern eines Datenbank-Benutzers mit neuem Passwort legt die Extension den Hash an.
	 */
	function on_user_save($event_name, $page) {
		global $app;
		$id = intval($page->id);
		$pw = isset($page->dataRecord['database_password']) ? (string)$page->dataRecord['database_password'] : '';
		$u = $app->db->queryOneRecord("SELECT database_user_id, database_user, server_id, sys_userid, sys_groupid FROM web_database_user WHERE database_user_id = ?", $id);
		if(!$u) return;
		$row = $app->db->queryOneRecord("SELECT * FROM dbversions_userpw WHERE database_user_id = ?", $id);
		if($pw === '') {
			// Nur der Name geändert: der alte Hash passt nicht mehr
			if($row && $row['database_user'] !== $u['database_user']) $app->db->datalogUpdate('dbversions_userpw', array('database_user' => $u['database_user'], 'md5_hash' => ''), 'userpw_id', $row['userpw_id']);
			return;
		}
		$data = array(
			'sys_userid' => $u['sys_userid'], 'sys_groupid' => $u['sys_groupid'], 'sys_perm_user' => 'riud', 'sys_perm_group' => 'ru', 'sys_perm_other' => '',
			'server_id' => $u['server_id'], 'database_user' => $u['database_user'], 'md5_hash' => 'md5'.md5($pw.$u['database_user']),
		);
		if($row) {
			if($row['md5_hash'] !== $data['md5_hash'] || $row['database_user'] !== $data['database_user'] || $row['server_id'] != $data['server_id']) $app->db->datalogUpdate('dbversions_userpw', $data, 'userpw_id', $row['userpw_id']);
		} else {
			$data['database_user_id'] = $id;
			$app->db->datalogInsert('dbversions_userpw', $data, 'userpw_id');
		}
	}

	function on_user_delete($event_name, $page) {
		global $app;
		$row = $app->db->queryOneRecord("SELECT userpw_id FROM dbversions_userpw WHERE database_user_id = ?", intval($page->id));
		if($row) $app->db->datalogDelete('dbversions_userpw', 'userpw_id', $row['userpw_id']);
	}

	function on_after_delete($event_name, $page) {
		global $app;
		$row = $app->db->queryOneRecord("SELECT dbv_id FROM dbversions_database WHERE database_id = ?", intval($page->id));
		if($row) $app->db->datalogDelete('dbversions_database', 'dbv_id', $row['dbv_id']);
	}
}
