<?php

/**
 * phpversions - Hilfsklasse für das Panel.
 *
 * Liest die von den Servern erkannten Versionen (monitor_data, Typ "phpversions")
 * und die Einstellungen der Extension (sys_config, Gruppe "phpversions").
 */
class phpversions {

	const MONITOR_TYPE = 'phpversions';
	const CONFIG_GROUP = 'phpversions';

	/** Einstellungen mit Standardwerten */
	public static $defaults = array(
		'sort' => 'version_asc',        // version_asc | version_desc | core
		'default_position' => 'end',    // end | start
		'default_show_version' => 'n',  // y | n
	);

	public static $allowed = array(
		'sort' => array('version_asc', 'version_desc', 'core'),
		'default_position' => array('end', 'start'),
		'default_show_version' => array('y', 'n'),
	);

	public function get_settings() {
		global $app;

		$settings = self::$defaults;
		$rows = $app->db->queryAllRecords('SELECT `name`, `value` FROM sys_config WHERE `group` = ?', self::CONFIG_GROUP);
		if(is_array($rows)) {
			foreach($rows as $row) {
				if(isset(self::$allowed[$row['name']]) && in_array($row['value'], self::$allowed[$row['name']], true)) {
					$settings[$row['name']] = $row['value'];
				}
			}
		}
		return $settings;
	}

	public function save_settings($input) {
		global $app;

		foreach(self::$allowed as $name => $values) {
			if(!isset($input[$name]) || !in_array($input[$name], $values, true)) continue;
			$app->db->query('REPLACE INTO sys_config (`group`, `name`, `value`) VALUES (?, ?, ?)', self::CONFIG_GROUP, $name, $input[$name]);
		}
	}

	public function delete_settings() {
		global $app;
		$app->db->query('DELETE FROM sys_config WHERE `group` = ?', self::CONFIG_GROUP);
	}

	/**
	 * Erkannte Daten aller Server.
	 * @return array server_id => array(detected_at, default, php, errors)
	 */
	public function get_detected() {
		global $app;

		$out = array();
		$rows = $app->db->queryAllRecords(
			'SELECT m.server_id, m.data, m.created FROM monitor_data m '.
			'INNER JOIN (SELECT server_id, MAX(created) AS created FROM monitor_data WHERE type = ? GROUP BY server_id) l '.
			'ON l.server_id = m.server_id AND l.created = m.created WHERE m.type = ?',
			self::MONITOR_TYPE, self::MONITOR_TYPE
		);
		if(!is_array($rows)) return $out;
		foreach($rows as $row) {
			$data = json_decode($row['data'], true);
			if(!is_array($data)) continue;
			$out[intval($row['server_id'])] = array(
				'detected_at' => isset($data['detected_at']) ? intval($data['detected_at']) : intval($row['created']),
				'default' => $this->clean_entry(isset($data['default']) ? $data['default'] : array()),
				'php' => array(),
				'errors' => isset($data['errors']) && is_array($data['errors']) ? $data['errors'] : array()
			);
			if(isset($data['php']) && is_array($data['php'])) {
				foreach($data['php'] as $id => $entry) {
					$out[intval($row['server_id'])]['php'][intval($id)] = $this->clean_entry($entry);
				}
			}
		}
		return $out;
	}

	/** Nur gültige Versionsangaben durchlassen (die Daten kommen von den Servern) */
	private function clean_entry($entry) {
		$clean = array();
		if(!is_array($entry)) return $clean;
		foreach(array('fpm', 'cgi', 'cli') as $k) {
			if(isset($entry[$k]['version']) && is_string($entry[$k]['version']) && preg_match('/^\d+\.\d+\.\d+[0-9A-Za-z.+~-]{0,32}$/', $entry[$k]['version'])) {
				$clean[$k] = array(
					'version' => $entry[$k]['version'],
					'binary' => isset($entry[$k]['binary']) && is_string($entry[$k]['binary']) ? $entry[$k]['binary'] : ''
				);
			}
		}
		return $clean;
	}

	/** nur die Versionsnummern für das Dropdown: array('fpm' => '8.4.27', 'cgi' => ...) */
	private function versions_only($entry) {
		$out = array();
		foreach($entry as $k => $v) $out[$k] = $v['version'];
		return $out;
	}

	/**
	 * Daten für das Website-Formular. Kunden und Reseller sehen nur die Einträge,
	 * die sie auch im Dropdown wählen könnten (client_id 0, eigene, Kunden des Resellers).
	 */
	public function get_form_data() {
		global $app;

		$detected = $this->get_detected();

		$where = '';
		$params = array();
		if($_SESSION['s']['user']['typ'] != 'admin') {
			$client_ids = array(0);
			$own = intval($_SESSION['s']['user']['client_id']);
			if($own > 0) {
				$client_ids[] = $own;
				$subs = $app->db->queryAllRecords('SELECT client_id FROM client WHERE parent_client_id = ?', $own);
				if(is_array($subs)) foreach($subs as $s) $client_ids[] = intval($s['client_id']);
			}
			$where = ' WHERE client_id IN ('.implode(',', array_map('intval', $client_ids)).')';
		}
		$records = $app->db->queryAllRecords('SELECT server_php_id, server_id FROM server_php'.$where);

		$php = array();
		if(is_array($records)) {
			foreach($records as $rec) {
				$sid = intval($rec['server_id']);
				$id = intval($rec['server_php_id']);
				$entry = isset($detected[$sid]['php'][$id]) ? $this->versions_only($detected[$sid]['php'][$id]) : array();
				$entry['s'] = $sid;
				$php[strval($id)] = $entry;
			}
		}

		$servers = array();
		foreach($detected as $sid => $d) {
			$servers[strval($sid)] = $this->versions_only($d['default']);
		}

		return array(
			'php' => $php,
			'servers' => $servers,
			'settings' => $this->get_settings()
		);
	}
}
