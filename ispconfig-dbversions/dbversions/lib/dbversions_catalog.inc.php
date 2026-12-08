<?php
/**
 * ISPConfig-Extension "dbversions" – Versionskatalog und Prüfung der Datenbank-Einstellungen.
 *
 * Wird identisch im Panel (interface/web/dbversions/lib) und auf dem Server
 * (server/lib/dbversions) verwendet. Keine Abhängigkeiten zu ISPConfig-Klassen.
 */

// ISPConfig 3.3.2 definiert LOGLEVEL_INFO im Server-Kontext nicht
if(!defined('DBV_LOG_INFO')) define('DBV_LOG_INFO', defined('LOGLEVEL_INFO') ? LOGLEVEL_INFO : (defined('LOGLEVEL_DEBUG') ? LOGLEVEL_DEBUG : 0));

class dbversions_catalog {

	/** Engines mit Anzeigenamen */
	public static $engines = array(
		'mysql' => 'MySQL',
		'mariadb' => 'MariaDB',
		'pgsql' => 'PostgreSQL',
	);

	/**
	 * Mitgelieferte Versionen: jede Minor-Version (MySQL/MariaDB) bzw. Hauptversion (PostgreSQL),
	 * für die es ein offizielles Docker-Image gibt. Das Tag ist "rollend", Patch-Updates kommen über
	 * "Jetzt aktualisieren" bzw. den Update-Zeitplan. Exakte Versionen (z. B. PostgreSQL 16.8) legt der
	 * Admin unter System → Datenbank-Versionen als eigene Version an.
	 * eol: Ende des Hersteller-Supports (Jahr-Monat); lts: Langzeitversion
	 */
	public static function builtin_versions() {
		static $list = null;
		if($list !== null) return $list;
		$mysql = array(
			'5.5' => '2018-12', '5.6' => '2021-02', '5.7' => '2023-10', '8.0' => '2026-04',
			'8.1' => '2023-10', '8.2' => '2024-01', '8.3' => '2024-04', '8.4' => '2032-04',
			'9.0' => '2024-10', '9.1' => '2025-01', '9.2' => '2025-04', '9.3' => '2025-07', '9.4' => '2025-10',
			'9.5' => '2026-01', '9.6' => '2026-04', '9.7' => '2034-04', '26.7' => '',
		);
		$mysql_lts = array('8.0', '8.4', '9.7');
		$mariadb = array(
			'5.5' => '2020-04', '10.0' => '2019-03', '10.1' => '2020-10', '10.2' => '2022-05', '10.3' => '2023-05',
			'10.4' => '2024-06', '10.5' => '2025-06', '10.6' => '2026-07', '10.7' => '2023-02', '10.8' => '2023-05',
			'10.9' => '2023-08', '10.10' => '2023-11', '10.11' => '2028-02', '11.0' => '2024-06', '11.1' => '2024-08',
			'11.2' => '2024-11', '11.3' => '2024-05', '11.4' => '2029-05', '11.5' => '2024-11', '11.6' => '2025-02',
			'11.7' => '2025-05', '11.8' => '2028-06', '12.0' => '2025-11', '12.1' => '2026-02', '12.2' => '2026-05', '12.3' => '2029-06', '13.0' => '2026-12',
		);
		$mariadb_lts = array('5.5', '10.4', '10.5', '10.6', '10.11', '11.4', '11.8', '12.3');
		$pgsql = array(
			'9.2' => '2017-11', '9.3' => '2018-11', '9.4' => '2020-02', '9.5' => '2021-02', '9.6' => '2021-11',
			'10' => '2022-11', '11' => '2023-11', '12' => '2024-11', '13' => '2025-11', '14' => '2026-11', '15' => '2027-11',
			'16' => '2028-11', '17' => '2029-11', '18' => '2030-11',
		);
		$list = array();
		foreach($mysql as $v => $eol) {
			$list['mysql-'.$v] = self::entry('mysql', $v, $eol, in_array($v, $mysql_lts), false);
			// Innovation-Releases: Support nur bis zur nächsten Version
			if(!in_array($v, $mysql_lts) && version_compare($v, '8.1', '>=')) $list['mysql-'.$v]['label'] .= ' Innovation';
		}
		foreach($mariadb as $v => $eol) $list['mariadb-'.$v] = self::entry('mariadb', $v, $eol, in_array($v, $mariadb_lts), false);
		foreach($pgsql as $v => $eol) $list['pgsql-'.$v] = self::entry('pgsql', $v, $eol, false, false);
		return $list;
	}

	/** Eigene (exakte) Versionen aus der Tabelle dbversions_version, vom Panel bzw. Server geladen */
	public static $custom = array();

	public static function load_custom($rows) {
		self::$custom = array();
		if(!is_array($rows)) return;
		foreach($rows as $r) {
			if(!self::valid_version($r['engine'], $r['version'])) continue;
			$key = self::make_key($r['engine'], $r['version']);
			if($key === null || isset(self::builtin_versions()[$key])) continue;
			$e = self::entry($r['engine'], $r['version'], isset($r['eol']) ? (string)$r['eol'] : '', false, true);
			if(!empty($r['label'])) $e['label'] = $r['label'];
			self::$custom[$key] = $e;
		}
	}

	/** Prüft eine Versionsangabe (für eigene Versionen) */
	public static function valid_version($engine, $version) {
		if(!isset(self::$engines[$engine])) return false;
		if($engine == 'pgsql') return (bool)preg_match('/^(9\.[2-6](\.\d{1,2})?|1\d(\.\d{1,2})?|[2-9]\d(\.\d{1,2})?)$/', $version);
		if($engine == 'mysql') return (bool)preg_match('/^(5\.[5-7]|8\.[0-4]|9\.\d|[1-9]\d\.\d{1,2})(\.\d{1,3})?$/', $version);
		return (bool)preg_match('/^(5\.5|10\.\d{1,2}|1[1-9]\.\d{1,2})(\.\d{1,3})?$/', $version);
	}

	public static function make_key($engine, $version) {
		$k = $engine.'-'.$version;
		return strlen($k) <= 16 ? $k : null;
	}

	private static function entry($engine, $version, $eol, $lts, $custom) {
		$names = array('mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'pgsql' => 'PostgreSQL');
		if($engine == 'pgsql') {
			$image = 'postgres:'.$version.'-alpine';
		} else {
			$image = $engine.':'.$version;
		}
		return array(
			'engine' => $engine,
			'version' => $version,
			'label' => $names[$engine].' '.$version.($lts ? ' LTS' : ''),
			'image' => $image,
			'eol' => $eol,
			'lts' => $lts,
			'custom' => $custom,
			'default' => !$custom && ($eol === '' || $eol >= date('Y-m')),
		);
	}

	/** Alle Versionen (mitgeliefert + eigene), sortiert nach Engine und Version */
	public static function versions() {
		$all = self::builtin_versions() + self::$custom;
		uasort($all, function($a, $b) {
			$o = array('mysql' => 0, 'mariadb' => 1, 'pgsql' => 2);
			if($a['engine'] != $b['engine']) return $o[$a['engine']] - $o[$b['engine']];
			return version_compare($a['version'], $b['version']);
		});
		return $all;
	}

	/** Liefert die Versionsdaten zu einem web_database.type oder null (System-MySQL/-PostgreSQL). */
	public static function get($key) {
		$v = self::builtin_versions();
		if(isset($v[$key])) return $v[$key];
		return isset(self::$custom[$key]) ? self::$custom[$key] : null;
	}

	/** Container-Typen erkennt man auch ohne geladene eigene Versionen am Schlüssel */
	public static function is_container_type($type) {
		if(self::get($type) !== null) return true;
		return (bool)preg_match('/^(mysql|mariadb|pgsql)-\d[\d.]*$/', (string)$type);
	}

	public static function default_versions() {
		$r = array();
		foreach(self::builtin_versions() as $k => $v) if($v['default']) $r[] = $k;
		return $r;
	}

	/**
	 * Vergleichbare Versionsnummer: ein rollendes Tag (8.0, 16) steht für die neueste Patch-Version,
	 * eine exakte Version (8.0.28, 16.8) für sich selbst.
	 */
	public static function cmp_version($v) {
		$ver = is_array($v) ? $v['version'] : $v;
		$engine = is_array($v) ? $v['engine'] : '';
		$parts = explode('.', $ver);
		$pinned = $engine == 'pgsql' ? (intval($parts[0]) >= 10 ? count($parts) >= 2 : count($parts) >= 3) : count($parts) >= 3;
		return $pinned ? $ver : $ver.'.9999';
	}

	/** Versionsvergleich für eine Version (Array) gegen eine Grenze */
	public static function vge($v, $min) { return version_compare(self::cmp_version($v), $min, '>='); }
	public static function vlt($v, $max) { return version_compare(self::cmp_version($v), $max, '<'); }

	/** Reihe der Version (für Upgrades): MySQL/MariaDB "8.4", PostgreSQL "16" bzw. "9.6" */
	public static function series($v) {
		$p = explode('.', $v['version']);
		if($v['engine'] == 'pgsql') return intval($p[0]) >= 10 ? $p[0] : $p[0].'.'.$p[1];
		return $p[0].'.'.$p[1];
	}

	/**
	 * Eigenschaften einer Version, nach denen der Server-Treiber arbeitet.
	 */
	public static function features($v) {
		$e = $v['engine'];
		$f = array('engine' => $e);
		if($e == 'mysql') {
			$f['sha2'] = self::vge($v, '8.0');                          // caching_sha2_password
			$f['native'] = self::vlt($v, '9.0');                        // mysql_native_password vorhanden
			$f['native_flag'] = self::vge($v, '8.4') && self::vlt($v, '9.0'); // --mysql-native-password=ON nötig
			$f['alter_user'] = self::vge($v, '5.7.6');                  // CREATE USER IF NOT EXISTS / ALTER USER
			$f['drop_if_exists'] = self::vge($v, '5.7.8');
			$f['skip_log_bin'] = self::vge($v, '8.0');
			$f['mysqlx'] = self::vge($v, '8.0');
			$f['validate_config'] = self::vge($v, '8.0.16');
			$f['tls'] = self::vge($v, '5.6');                           // 5.5 kann nur TLS 1.0 (yaSSL)
			$f['require_secure_transport'] = self::vge($v, '5.7.8');
			$f['gtid_purged'] = self::vge($v, '5.6.9');
			$f['auto_upgrade'] = self::vge($v, '8.0.16');               // Server aktualisiert das Datenverzeichnis selbst
			$f['bin'] = array('client' => 'mysql', 'admin' => 'mysqladmin', 'dump' => 'mysqldump', 'server' => 'mysqld', 'upgrade' => 'mysql_upgrade');
			$f['env'] = 'MYSQL';
			$f['run_dir'] = '/var/run/mysqld';
			$f['socket_arg'] = self::vlt($v, '5.6');                    // 5.5 nutzt sonst /tmp/mysql.sock
		} elseif($e == 'mariadb') {
			$f['sha2'] = false;
			$f['native'] = true;
			$f['native_flag'] = false;
			$f['alter_user'] = self::vge($v, '10.2');
			$f['drop_if_exists'] = self::vge($v, '10.1.3');
			$f['skip_log_bin'] = false;
			$f['mysqlx'] = false;
			$f['validate_config'] = false;
			$f['tls'] = true;
			$f['require_secure_transport'] = self::vge($v, '10.5.2');
			$f['gtid_purged'] = false;
			$f['auto_upgrade'] = self::vge($v, '10.3');                 // MARIADB_AUTO_UPGRADE im Image
			$new = self::vge($v, '10.4.6');
			$f['bin'] = $new
				? array('client' => 'mariadb', 'admin' => 'mariadb-admin', 'dump' => 'mariadb-dump', 'server' => 'mariadbd', 'upgrade' => 'mariadb-upgrade')
				: array('client' => 'mysql', 'admin' => 'mysqladmin', 'dump' => 'mysqldump', 'server' => 'mysqld', 'upgrade' => 'mysql_upgrade');
			$f['env'] = self::vge($v, '10.4') ? 'MARIADB' : 'MYSQL';
			$f['run_dir'] = '/run/mysqld';
			$f['socket_arg'] = false;
		} else {
			$f['scram'] = self::vge($v, '10');
			$f['pg_isready'] = self::vge($v, '9.3');
			$f['config_check'] = self::vge($v, '9.2');                  // postgres -C
			$f['ssl_files'] = self::vge($v, '9.2');                     // ssl_cert_file/ssl_key_file
			$f['data_mount'] = self::vge($v, '18') ? '/var/lib/postgresql' : '/var/lib/postgresql/data';
			$f['data_sub'] = self::vge($v, '18') ? self::series($v).'/docker' : '';
			$f['tls'] = self::vge($v, '9.4');                           // 9.2/9.3: 1024-Bit-DH, von aktuellen Clients abgelehnt
			$f['nss_wrapper'] = self::vge($v, '11');                    // Entrypoint kommt mit beliebiger UID zurecht
		}
		return $f;
	}

	/**
	 * Erlaubte Ziele beim Versionswechsel einer bestehenden Datenbank:
	 * gleiche Engine, höhere Version, nicht über die nächste Langzeitversion hinweg (MySQL),
	 * PostgreSQL nur innerhalb der Hauptversion (z. B. 16.4 → 16.8 oder → 16).
	 */
	public static function upgrade_targets($from) {
		$f = self::get($from);
		if(!$f) return array();
		$fv = self::cmp_version($f);
		$r = array();
		foreach(self::versions() as $k => $v) {
			if($k === $from || $v['engine'] != $f['engine']) continue;
			$tv = self::cmp_version($v);
			if(!version_compare($tv, $fv, '>')) continue;
			if($f['engine'] == 'pgsql') {
				if(self::series($v) !== self::series($f)) continue;
			} elseif($f['engine'] == 'mysql') {
				// nächste Station nach der Ausgangsversion: 5.5→5.6→5.7→8.0→8.4→9.7
				$steps = array('5.5', '5.6', '5.7', '8.0', '8.4', '9.7');
				$next = null;
				foreach($steps as $s) { if(version_compare($s, self::series($f), '>')) { $next = $s; break; } }
				if($next !== null && version_compare(self::series($v), $next, '>')) continue;
			}
			$r[] = $k;
		}
		return $r;
	}

	/** Container-Port der Engine */
	public static function container_port($engine) {
		return $engine == 'pgsql' ? 5432 : 3306;
	}

	/**
	 * Verfügbare Direktiven.
	 * type: size, int, bool, flag, charset, collation, sqlmode, optswitch, enum, float, pgsize, pgtime, list
	 * only: Engines, für die die Direktive gilt
	 * min/max: Versionsgrenzen je Engine (max exklusiv)
	 */
	public static function directive_definitions() {
		$my = array('mysql', 'mariadb');
		return array(
			// MySQL / MariaDB
			'character-set-filesystem' => array('type' => 'charset', 'only' => $my, 'example' => 'binary'),
			'character-set-server' => array('type' => 'charset', 'only' => $my, 'example' => 'utf8mb4'),
			'collation-server' => array('type' => 'collation', 'only' => $my, 'example' => 'utf8mb4_general_ci'),
			'event-scheduler' => array('type' => 'enum', 'values' => array('ON', 'OFF', 'DISABLED'), 'only' => $my, 'example' => 'ON'),
			'ft-min-word-len' => array('type' => 'int', 'minv' => 1, 'maxv' => 84, 'only' => $my, 'example' => '4'),
			'ft-max-word-len' => array('type' => 'int', 'minv' => 10, 'maxv' => 84, 'only' => $my, 'example' => '84'),
			'group-concat-max-len' => array('type' => 'int', 'minv' => 4, 'maxv' => 4294967295, 'only' => $my, 'example' => '1048576'),
			'innodb-buffer-pool-instances' => array('type' => 'int', 'minv' => 1, 'maxv' => 64, 'only' => $my, 'max' => array('mariadb' => '10.6'), 'example' => '2'),
			'innodb-buffer-pool-size' => array('type' => 'size', 'only' => $my, 'example' => '2G', 'memory' => true),
			'innodb-lock-wait-timeout' => array('type' => 'int', 'minv' => 1, 'maxv' => 1073741824, 'only' => $my, 'example' => '50'),
			'innodb-strict-mode' => array('type' => 'bool', 'only' => $my, 'example' => 'ON'),
			'innodb-log-file-size' => array('type' => 'size', 'only' => $my, 'max' => array('mysql' => '9.3'), 'example' => '512M'),
			'innodb-redo-log-capacity' => array('type' => 'size', 'only' => array('mysql'), 'min' => array('mysql' => '8.0.30'), 'example' => '512M'),
			'interactive-timeout' => array('type' => 'int', 'minv' => 1, 'maxv' => 31536000, 'only' => $my, 'example' => '1800'),
			'join-buffer-size' => array('type' => 'size', 'only' => $my, 'example' => '4M'),
			'join-buffer-space-limit' => array('type' => 'size', 'only' => array('mariadb'), 'example' => '4M'),
			'key-buffer-size' => array('type' => 'size', 'only' => $my, 'example' => '256M'),
			'local-infile' => array('type' => 'bool', 'only' => $my, 'example' => '1'),
			'max-allowed-packet' => array('type' => 'size', 'only' => $my, 'example' => '20M'),
			'max-connections' => array('type' => 'int', 'minv' => 1, 'maxv' => 10000, 'example' => '200'),
			'max-execution-time' => array('type' => 'int', 'minv' => 0, 'maxv' => 4294967295, 'only' => array('mysql'), 'min' => array('mysql' => '5.7.8'), 'example' => '1800000'),
			'max-heap-table-size' => array('type' => 'size', 'only' => $my, 'example' => '256M'),
			'max-statement-time' => array('type' => 'float', 'only' => array('mariadb'), 'min' => array('mariadb' => '10.1'), 'example' => '1800'),
			'myisam-repair-threads' => array('type' => 'int', 'minv' => 1, 'maxv' => 64, 'only' => $my, 'max' => array('mysql' => '5.7'), 'example' => '1'),
			'myisam-sort-buffer-size' => array('type' => 'size', 'only' => $my, 'example' => '134217720'),
			'optimizer-search-depth' => array('type' => 'int', 'minv' => 0, 'maxv' => 62, 'only' => $my, 'example' => '0'),
			'optimizer-switch' => array('type' => 'optswitch', 'only' => $my, 'example' => '"rowid_filter=off"'),
			'optimizer-use-condition-selectivity' => array('type' => 'int', 'minv' => 1, 'maxv' => 5, 'only' => array('mariadb'), 'min' => array('mariadb' => '10.0'), 'example' => '4'),
			'query-cache-limit' => array('type' => 'size', 'only' => $my, 'max' => array('mysql' => '8.0'), 'example' => '10M'),
			'query-cache-size' => array('type' => 'size', 'only' => $my, 'max' => array('mysql' => '8.0'), 'example' => '256M', 'memory' => true),
			'query-cache-type' => array('type' => 'enum', 'values' => array('0', '1', '2', 'OFF', 'ON', 'DEMAND'), 'only' => $my, 'max' => array('mysql' => '8.0'), 'example' => '0'),
			'performance-schema' => array('type' => 'bool', 'only' => $my, 'example' => 'ON'),
			'read-buffer-size' => array('type' => 'size', 'only' => $my, 'example' => '128K'),
			'skip-name-resolve' => array('type' => 'flag', 'only' => $my, 'example' => ''),
			'skip-restrict-fk-on-non-standard-key' => array('type' => 'flag', 'only' => array('mysql'), 'min' => array('mysql' => '8.4'), 'example' => ''),
			'sort-buffer-size' => array('type' => 'size', 'only' => $my, 'example' => '2M'),
			'sql-mode' => array('type' => 'sqlmode', 'only' => $my, 'example' => '"ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION"'),
			'table-definition-cache' => array('type' => 'int', 'minv' => 400, 'maxv' => 524288, 'only' => $my, 'example' => '400'),
			'table-open-cache' => array('type' => 'int', 'minv' => 1, 'maxv' => 524288, 'only' => $my, 'example' => '2000'),
			'table-open-cache-instances' => array('type' => 'int', 'minv' => 1, 'maxv' => 64, 'only' => $my, 'min' => array('mysql' => '5.6', 'mariadb' => '10.2'), 'example' => '16'),
			'thread-cache-size' => array('type' => 'int', 'minv' => 0, 'maxv' => 16384, 'only' => $my, 'example' => '256'),
			'thread-stack' => array('type' => 'int', 'minv' => 131072, 'maxv' => 16777216, 'only' => $my, 'example' => '299008'),
			'tmp-table-size' => array('type' => 'size', 'only' => $my, 'example' => '256M'),
			'wait-timeout' => array('type' => 'int', 'minv' => 1, 'maxv' => 31536000, 'only' => $my, 'example' => '1800'),

			// PostgreSQL
			'shared-buffers' => array('type' => 'pgsize', 'only' => array('pgsql'), 'example' => '256MB', 'memory' => true),
			'effective-cache-size' => array('type' => 'pgsize', 'only' => array('pgsql'), 'example' => '1GB'),
			'work-mem' => array('type' => 'pgsize', 'only' => array('pgsql'), 'example' => '16MB'),
			'maintenance-work-mem' => array('type' => 'pgsize', 'only' => array('pgsql'), 'example' => '128MB'),
			'temp-buffers' => array('type' => 'pgsize', 'only' => array('pgsql'), 'example' => '16MB'),
			'wal-buffers' => array('type' => 'pgsize', 'only' => array('pgsql'), 'example' => '16MB'),
			'min-wal-size' => array('type' => 'pgsize', 'only' => array('pgsql'), 'min' => array('pgsql' => '9.5'), 'example' => '80MB'),
			'max-wal-size' => array('type' => 'pgsize', 'only' => array('pgsql'), 'min' => array('pgsql' => '9.5'), 'example' => '1GB'),
			'checkpoint-timeout' => array('type' => 'pgtime', 'only' => array('pgsql'), 'example' => '5min'),
			'checkpoint-completion-target' => array('type' => 'float', 'minf' => 0, 'maxf' => 1, 'only' => array('pgsql'), 'example' => '0.9'),
			'random-page-cost' => array('type' => 'float', 'only' => array('pgsql'), 'example' => '1.1'),
			'seq-page-cost' => array('type' => 'float', 'only' => array('pgsql'), 'example' => '1'),
			'effective-io-concurrency' => array('type' => 'int', 'minv' => 0, 'maxv' => 1000, 'only' => array('pgsql'), 'example' => '200'),
			'default-statistics-target' => array('type' => 'int', 'minv' => 1, 'maxv' => 10000, 'only' => array('pgsql'), 'example' => '100'),
			'statement-timeout' => array('type' => 'pgtime', 'only' => array('pgsql'), 'example' => '30s'),
			'lock-timeout' => array('type' => 'pgtime', 'only' => array('pgsql'), 'min' => array('pgsql' => '9.3'), 'example' => '10s'),
			'idle-in-transaction-session-timeout' => array('type' => 'pgtime', 'only' => array('pgsql'), 'min' => array('pgsql' => '9.6'), 'example' => '10min'),
			'idle-session-timeout' => array('type' => 'pgtime', 'only' => array('pgsql'), 'min' => array('pgsql' => '14'), 'example' => '1h'),
			'log-min-duration-statement' => array('type' => 'pgtime', 'only' => array('pgsql'), 'example' => '1s'),
			'max-parallel-workers-per-gather' => array('type' => 'int', 'minv' => 0, 'maxv' => 64, 'only' => array('pgsql'), 'min' => array('pgsql' => '9.6'), 'example' => '2'),
			'max-parallel-workers' => array('type' => 'int', 'minv' => 0, 'maxv' => 64, 'only' => array('pgsql'), 'min' => array('pgsql' => '10'), 'example' => '4'),
			'max-worker-processes' => array('type' => 'int', 'minv' => 1, 'maxv' => 64, 'only' => array('pgsql'), 'min' => array('pgsql' => '9.4'), 'example' => '8'),
			'max-locks-per-transaction' => array('type' => 'int', 'minv' => 10, 'maxv' => 10000, 'only' => array('pgsql'), 'example' => '64'),
			'jit' => array('type' => 'bool', 'only' => array('pgsql'), 'min' => array('pgsql' => '11'), 'example' => 'off'),
			'synchronous-commit' => array('type' => 'enum', 'values' => array('on', 'off', 'local', 'remote_write', 'remote_apply'), 'only' => array('pgsql'), 'example' => 'off'),
			'track-io-timing' => array('type' => 'bool', 'only' => array('pgsql'), 'example' => 'on'),
			'autovacuum' => array('type' => 'bool', 'only' => array('pgsql'), 'example' => 'on'),
			'autovacuum-max-workers' => array('type' => 'int', 'minv' => 1, 'maxv' => 16, 'only' => array('pgsql'), 'example' => '3'),
			'autovacuum-naptime' => array('type' => 'pgtime', 'only' => array('pgsql'), 'example' => '1min'),
			'autovacuum-vacuum-scale-factor' => array('type' => 'float', 'minf' => 0, 'maxf' => 100, 'only' => array('pgsql'), 'example' => '0.1'),
			'autovacuum-analyze-scale-factor' => array('type' => 'float', 'minf' => 0, 'maxf' => 100, 'only' => array('pgsql'), 'example' => '0.05'),
			'default-text-search-config' => array('type' => 'regex', 'regex' => '/^pg_catalog\.[a-z_]{2,32}$/', 'only' => array('pgsql'), 'example' => 'pg_catalog.german'),
			'shared-preload-libraries' => array('type' => 'list', 'values' => array('pg_stat_statements', 'auto_explain'), 'only' => array('pgsql'), 'example' => 'pg_stat_statements'),
			'default-transaction-isolation' => array('type' => 'enum', 'values' => array('read committed', 'repeatable read', 'serializable'), 'only' => array('pgsql'), 'example' => '"read committed"'),
		);
	}

	/** Direktiven, die für eine Version gelten (Name => Definition) */
	public static function directives_for($key) {
		$v = self::get($key);
		if(!$v) return array();
		$r = array();
		foreach(self::directive_definitions() as $name => $d) {
			if(isset($d['only']) && !in_array($v['engine'], $d['only'])) continue;
			if(!isset($d['only']) && $v['engine'] == 'pgsql' && $name != 'max-connections') continue;
			if(isset($d['min'][$v['engine']]) && !self::vge($v, $d['min'][$v['engine']])) continue;
			if(isset($d['max'][$v['engine']]) && !self::vlt($v, $d['max'][$v['engine']])) continue;
			$r[$name] = $d;
		}
		return $r;
	}

	/** Größenangabe in Bytes (MySQL-Syntax 512M bzw. PostgreSQL-Syntax 512MB) */
	public static function to_bytes($value) {
		if(!preg_match('/^(\d+)\s*([kKmMgGtT]?)([bB]?)$/', trim($value), $m)) return null;
		$n = (float)$m[1];
		switch(strtoupper($m[2])) {
			case 'K': $n *= 1024; break;
			case 'M': $n *= 1048576; break;
			case 'G': $n *= 1073741824; break;
			case 'T': $n *= 1099511627776; break;
		}
		return $n;
	}

	/**
	 * Prüft die Datenbank-Einstellungen.
	 * @param string $key Versionsschlüssel
	 * @param string $text Eingabe (eine Direktive pro Zeile)
	 * @param int $memory_mb RAM-Limit des Containers (0 = unbegrenzt)
	 * @param array $errors Fehlermeldungen (de)
	 * @return array Liste der normalisierten Argumente (z. B. "--max-connections=200")
	 */
	public static function parse_settings($key, $text, $memory_mb, &$errors) {
		$errors = array();
		$args = array();
		$v = self::get($key);
		if(!$v) { $errors[] = 'Unbekannte Datenbank-Version.'; return array(); }
		$allowed = self::directives_for($key);
		$all = self::directive_definitions();
		$seen = array();
		$lines = preg_split('/\r\n|\r|\n/', (string)$text);
		if(count($lines) > 100) { $errors[] = 'Höchstens 100 Direktiven erlaubt.'; return array(); }
		$memory_total = 0;
		foreach($lines as $no => $line) {
			$line = trim($line);
			if($line === '' || $line[0] == '#') continue;
			if(strlen($line) > 512) { $errors[] = 'Zeile '.($no + 1).': zu lang.'; continue; }
			if(!preg_match('/^--([a-z0-9][a-z0-9_-]*)(?:\s*=\s*(.*))?$/i', $line, $m)) {
				$errors[] = 'Zeile '.($no + 1).': Format "--name=wert" erwartet ('.self::esc($line).').';
				continue;
			}
			$name = strtolower(str_replace('_', '-', $m[1]));
			$has_value = isset($m[2]);
			$value = $has_value ? trim($m[2]) : null;
			if($has_value && strlen($value) >= 2 && (($value[0] == '"' && substr($value, -1) == '"') || ($value[0] == "'" && substr($value, -1) == "'"))) {
				$value = substr($value, 1, -1);
			}
			if(!isset($allowed[$name])) {
				if(isset($all[$name])) $errors[] = 'Zeile '.($no + 1).': --'.$name.' gibt es bei '.$v['label'].' nicht.';
				else $errors[] = 'Zeile '.($no + 1).': --'.self::esc($name).' ist nicht erlaubt.';
				continue;
			}
			if(isset($seen[$name])) { $errors[] = 'Zeile '.($no + 1).': --'.$name.' ist doppelt.'; continue; }
			$seen[$name] = true;
			$d = $allowed[$name];
			if($d['type'] == 'flag') {
				if($has_value) { $errors[] = 'Zeile '.($no + 1).': --'.$name.' hat keinen Wert.'; continue; }
				$args[] = '--'.$name;
				continue;
			}
			if(!$has_value || $value === '') { $errors[] = 'Zeile '.($no + 1).': --'.$name.' braucht einen Wert (z. B. --'.$name.'='.trim($d['example'], '"').').'; continue; }
			$err = self::check_value($d, $value);
			if($err) { $errors[] = 'Zeile '.($no + 1).': --'.$name.': '.$err; continue; }
			if(!empty($d['memory'])) $memory_total += self::to_bytes($value);
			$args[] = '--'.$name.'='.$value;
		}
		if($memory_mb > 0 && $memory_total > $memory_mb * 1048576 * 0.9) {
			$errors[] = 'Die Puffer ('.round($memory_total / 1048576).' MB) passen nicht in das RAM-Limit der Datenbank ('.$memory_mb.' MB). Puffer verkleinern oder RAM-Limit erhöhen.';
		}
		if(isset($seen['ft-min-word-len'], $seen['ft-max-word-len'])) {
			// grobe Plausibilitätsprüfung
		}
		return $errors ? array() : $args;
	}

	private static function check_value($d, $value) {
		switch($d['type']) {
			case 'size':
				if(!preg_match('/^\d{1,15}[KMGkmg]?$/', $value)) return 'Größe erwartet (z. B. 256M).';
				return '';
			case 'pgsize':
				if(!preg_match('/^(-1|\d{1,12}(B|kB|MB|GB|TB)?)$/', $value)) return 'Größe erwartet (z. B. 256MB, Einheiten kB/MB/GB).';
				return '';
			case 'pgtime':
				if(!preg_match('/^(-1|\d{1,10}(us|ms|s|min|h|d)?)$/', $value)) return 'Zeit erwartet (z. B. 30s, 5min).';
				return '';
			case 'int':
				if(!preg_match('/^\d{1,12}$/', $value)) return 'Ganzzahl erwartet.';
				if(isset($d['minv']) && $value < $d['minv']) return 'Wert muss mindestens '.$d['minv'].' sein.';
				if(isset($d['maxv']) && $value > $d['maxv']) return 'Wert darf höchstens '.$d['maxv'].' sein.';
				return '';
			case 'float':
				if(!preg_match('/^\d{1,10}(\.\d{1,6})?$/', $value)) return 'Zahl erwartet.';
				if(isset($d['minf']) && (float)$value < $d['minf']) return 'Wert muss mindestens '.$d['minf'].' sein.';
				if(isset($d['maxf']) && (float)$value > $d['maxf']) return 'Wert darf höchstens '.$d['maxf'].' sein.';
				return '';
			case 'bool':
				if(!preg_match('/^(ON|OFF|0|1|TRUE|FALSE|on|off|true|false)$/', $value)) return 'ON oder OFF erwartet.';
				return '';
			case 'enum':
				foreach($d['values'] as $ok) if(strcasecmp($ok, $value) === 0) return '';
				return 'Erlaubt: '.implode(', ', $d['values']).'.';
			case 'list':
				foreach(explode(',', $value) as $p) if(!in_array(trim($p), $d['values'], true)) return 'Erlaubt: '.implode(', ', $d['values']).'.';
				return '';
			case 'charset':
				if(!preg_match('/^[a-z0-9]{2,32}$/', $value)) return 'Zeichensatz erwartet (z. B. utf8mb4).';
				return '';
			case 'collation':
				if(!preg_match('/^[a-z0-9]{2,32}_[a-z0-9_]{2,40}$/', $value)) return 'Kollation erwartet (z. B. utf8mb4_general_ci).';
				return '';
			case 'sqlmode':
				if(!preg_match('/^[A-Z_]*(,[A-Z_]+)*$/', $value)) return 'Kommagetrennte SQL-Modi in Großbuchstaben erwartet.';
				return '';
			case 'optswitch':
				if(!preg_match('/^[a-z_]{2,64}=(on|off|default)(,[a-z_]{2,64}=(on|off|default))*$/', $value)) return 'Format name=on|off, kommagetrennt.';
				return '';
			case 'regex':
				if(!preg_match($d['regex'], $value)) return 'Ungültiger Wert.';
				return '';
		}
		return 'Ungültiger Typ.';
	}

	private static function esc($s) {
		return htmlspecialchars(mb_substr($s, 0, 80), ENT_QUOTES, 'UTF-8');
	}

	/** Zeitplan-Optionen für Updates */
	public static function update_schedules() {
		return array('never' => 'nie', 'daily' => 'täglich', 'weekly' => 'wöchentlich (sonntags)', 'monthly' => 'monatlich (am 1.)');
	}
}
