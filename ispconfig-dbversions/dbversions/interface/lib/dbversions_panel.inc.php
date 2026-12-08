<?php
/**
 * ISPConfig-Extension "dbversions" – gemeinsame Funktionen für das Panel.
 */

require_once __DIR__.'/dbversions_catalog.inc.php';

class dbversions_panel {

	/** Eigene Versionen laden (einmal pro Anfrage) */
	private static $loaded = false;

	public static function reset() {
		self::$loaded = false;
		self::init();
	}

	public static function init() {
		global $app;
		if(self::$loaded) return;
		self::$loaded = true;
		$rows = $app->db->queryAllRecords("SELECT * FROM dbversions_version");
		if(is_array($rows)) dbversions_catalog::load_custom($rows);
	}

	/** Server-Einstellungen (dbversions_server) */
	public static function server($server_id) {
		self::init();
		global $app;
		return $app->db->queryOneRecord("SELECT * FROM dbversions_server WHERE server_id = ?", intval($server_id));
	}

	/** Für einen Server freigeschaltete Versionen (leer, wenn der Server nicht freigeschaltet ist) */
	public static function enabled_versions($server_id) {
		$srv = self::server($server_id);
		if(!$srv || $srv['enabled'] != 'y') return array();
		$r = array();
		foreach(array_filter(explode(',', (string)$srv['versions'])) as $k) if(dbversions_catalog::get($k)) $r[] = $k;
		return $r;
	}

	public static function lng($key) {
		global $app;
		$wb = self::wordbook();
		return isset($wb[$key]) ? $wb[$key] : $key;
	}

	public static function wordbook() {
		global $app;
		static $wb = null;
		if($wb !== null) return $wb;
		$lang = isset($_SESSION['s']['language']) ? $app->functions->check_language($_SESSION['s']['language']) : 'en';
		$wb = array();
		$file = ISPC_WEB_PATH.'/dbversions/lib/lang/'.$lang.'_dbversions.lng';
		if(!is_file($file)) $file = ISPC_WEB_PATH.'/dbversions/lib/lang/en_dbversions.lng';
		include $file;
		return $wb;
	}

	public static function h($s) {
		return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
	}

	public static function eol_note($v) {
		if(empty($v['eol'])) return '';
		$ts = strtotime($v['eol'].'-01');
		if(!$ts) return '';
		$m = date('m/Y', $ts);
		return $ts < time() ? ' – '.self::lng('dbv_eol_past_txt').' '.$m : '';
	}

	/**
	 * <option>-Liste für das Feld "Datenbank-Version".
	 * $current: aktueller Typ beim Bearbeiten (null bei neu), $allowed: erlaubte Schlüssel
	 */
	public static function type_options($allowed, $selected, $with_system = true) {
		global $app;
		$out = '';
		if($with_system) {
			$web_config = $app->getconf->get_global_config('sites');
			$out .= '<optgroup label="'.self::h(self::lng('dbv_group_system_txt')).'">';
			$out .= '<option value="mysql"'.($selected == 'mysql' ? ' selected="selected"' : '').'>MySQL / MariaDB ('.self::h(self::lng('dbv_system_txt')).')</option>';
			if($web_config['postgresql_database'] == 'y' || $selected == 'postgresql') {
				$out .= '<option value="postgresql"'.($selected == 'postgresql' ? ' selected="selected"' : '').'>PostgreSQL ('.self::h(self::lng('dbv_system_txt')).')</option>';
			}
			$out .= '</optgroup>';
		}
		$groups = array();
		foreach(dbversions_catalog::versions() as $k => $v) {
			if(!in_array($k, $allowed) && $k !== $selected) continue;
			$groups[$v['engine']][] = '<option value="'.self::h($k).'"'.($k === $selected ? ' selected="selected"' : '').'>'.self::h($v['label'].self::eol_note($v)).'</option>';
		}
		foreach(dbversions_catalog::$engines as $e => $label) {
			if(!empty($groups[$e])) $out .= '<optgroup label="'.self::h($label).'">'.implode('', $groups[$e]).'</optgroup>';
		}
		return $out;
	}

	/** Datenbank lesen, wenn der angemeldete Benutzer die Rechte $perm hat */
	public static function get_database($id, $perm = 'r') {
		global $app;
		$app->uses('tform');
		return $app->db->queryOneRecord("SELECT * FROM web_database WHERE database_id = ? AND ".$app->tform->getAuthSQL($perm), intval($id));
	}

	/** Anzahl Container-Datenbanken einer Kundengruppe bzw. aller Kunden eines Resellers */
	public static function count_container_dbs($where_sql, $params = array()) {
		global $app;
		$types = array_keys(dbversions_catalog::versions());
		$rec = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM web_database WHERE type IN ? AND ".$where_sql, $types, ...$params);
		return intval($rec['n']);
	}

	/**
	 * Host ports the other container extensions (container, appinstaller, dbversions) use on
	 * this server. Each has its own port range, but the ranges may overlap (the defaults of
	 * container, 20000-29999, and appinstaller, 25000-25999, do): never hand out a port twice.
	 */
	public static function foreign_ports($server_id) {
		global $app;
		$ports = array();
		$has = function($tbl) use ($app) {
			$r = $app->db->queryAllRecords('SHOW TABLES LIKE ?', $tbl);
			return is_array($r) && !empty($r);
		};
		if($has('container_instance')) {
			foreach((array)$app->db->queryAllRecords('SELECT port_map FROM container_instance WHERE server_id = ?', $server_id) as $r) {
				if(preg_match_all('/^([0-9]{1,5}):[0-9]{1,5}\//m', (string)$r['port_map'], $m)) foreach($m[1] as $p) $ports[intval($p)] = true;
			}
		}
		if($has('container_deployment')) {
			foreach((array)$app->db->queryAllRecords('SELECT port_map FROM container_deployment WHERE server_id = ?', $server_id) as $r) {
				if(preg_match_all('/^(?:PROXY_PORT|PORT[2-5]?)=([0-9]{1,5})[ \t\r]*$/m', (string)$r['port_map'], $m)) foreach($m[1] as $p) $ports[intval($p)] = true;
			}
		}
		// an app of the app installer uses up to four consecutive ports
		if($has('appinstaller_instance')) {
			foreach((array)$app->db->queryAllRecords('SELECT port FROM appinstaller_instance WHERE server_id = ? AND port > 0', $server_id) as $r) {
				for($i = 0; $i < 4; $i++) $ports[intval($r['port']) + $i] = true;
			}
		}
		return array_keys($ports);
	}

	/** Nächster freier Host-Port auf dem Server */
	public static function free_port($server_id, $exclude_db = 0) {
		global $app;
		$srv = self::server($server_id);
		if(!$srv) return 0;
		$used = array();
		foreach($app->db->queryAllRecords("SELECT host_port FROM dbversions_database WHERE server_id = ? AND database_id != ?", $server_id, $exclude_db) as $r) $used[intval($r['host_port'])] = true;
		foreach(self::foreign_ports($server_id) as $p) $used[$p] = true;
		for($p = intval($srv['port_min']); $p <= intval($srv['port_max']); $p++) {
			if(!isset($used[$p])) return $p;
		}
		return 0;
	}

	/** Verfügbare Direktiven je Version (für die Liste im Formular) */
	public static function directives_map() {
		$map = array();
		foreach(dbversions_catalog::versions() as $k => $v) {
			$f = dbversions_catalog::features($v);
			$list = array();
			foreach(dbversions_catalog::directives_for($k) as $name => $d) {
				$list[] = array($name, $d['type'] == 'flag' ? '--'.$name : '--'.$name.'='.$d['example']);
			}
			$map[$k] = array('engine' => $v['engine'], 'label' => $v['label'], 'directives' => $list, 'tls' => $f['tls'],
				'eol' => $v['eol'] !== '' && $v['eol'] < date('Y-m'));
		}
		return $map;
	}

	/** Remote-Action für den Server der Datenbank anlegen */
	public static function remote_action($server_id, $type, $params) {
		global $app;
		$app->db->query("INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) VALUES (?, ?, ?, ?, 'pending', '')",
			intval($server_id), time(), $type, json_encode($params));
		return $app->db->insertID() > 0;
	}
}
