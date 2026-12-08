<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Installer class, called by the core extension installer
 * (server/lib/classes/extension_installer.inc.php) on every server:
 *
 *   install:   install() -> (install SQL: none) -> master grants -> enable()
 *   update:    update()  -> (migrations: none)  -> master grants -> enable()
 *   uninstall: disable() -> uninstall()        -> revoke grants
 *
 * Database schema
 * ---------------
 * The core runs install_node.sql / upd_XXXX_*.sql as the ISPConfig database user.
 * On a standard installation that user only has SELECT, INSERT, UPDATE, DELETE on
 * dbispconfig (install/lib/installer_base.lib.php: grant for the ispconfig user),
 * so CREATE / ALTER / DROP fail with "command denied". All DDL of this extension
 * therefore runs here with the MySQL root credentials:
 *   1. /usr/local/ispconfig/server/lib/mysql_clientdb.conf (servers hosting databases)
 *   2. root via unix socket (default for MariaDB on Debian/Ubuntu when run as root)
 *   3. /etc/mysql/debian.cnf (older Debian setups)
 */

class redisinst_installer extends extension_installer_base {

	private $limit_columns = array('limit_redisinst', 'limit_redisinst_memory');
	private $root_defaults = null;   // working mysql option file content, cached

	public function install() {
		$this->ensure_schema();
	}

	public function update() {
		$this->ensure_schema();
	}

	public function uninstall() {
		global $app;

		//* Stop every instance on this server and remove units and configs.
		//  The data directories inside the websites are kept.
		$lib = $this->extension_basedir.'/redisinst/lib/redisinst_manager.inc.php';
		if(is_file($lib)) {
			require_once $lib;
			$m = new redisinst_manager();
			if($this->table_exists()) {
				foreach($m->get_local_instances() as $inst) {
					$m->remove($inst['instance_id'], null, false);
				}
			}
			// leftovers (e.g. records deleted while the extension was disabled)
			$units = glob(redisinst_manager::UNIT_DIR.'/'.redisinst_manager::UNIT_PREFIX.'*.service');
			foreach((is_array($units) ? $units : array()) as $unit) {
				if(preg_match('/'.preg_quote(redisinst_manager::UNIT_PREFIX, '/').'(\d+)\.service$/', $unit, $mm)) {
					$m->remove(intval($mm[1]), null, false);
				}
			}
			if(is_dir(redisinst_manager::CONF_DIR)) @rmdir(redisinst_manager::CONF_DIR);
		}

		//* Schema: only removed on the master (single server = master).
		//  Slave servers keep the table and the limit columns: they replicate the
		//  datalog of the master, and a REPLACE into a missing table or column would
		//  stop the replication for every service on that slave.
		if($app->running_on_masterserver()) {
			$sql = "DROP TABLE IF EXISTS `redisinst_instance`;\n";
			foreach(array('client', 'client_template') as $table) {
				foreach($this->limit_columns as $column) {
					if($this->column_exists($table, $column)) {
						$sql .= "ALTER TABLE `".$table."` DROP COLUMN `".$column."`;\n";
					}
				}
			}
			if(!$this->root_sql($sql)) {
				$app->log('redisinst: could not drop the table / limit columns (no MySQL root access). Remove them manually if wanted.', LOGLEVEL_WARN);
			}
		} else {
			$app->log('redisinst: slave server, table redisinst_instance and the limit columns are kept on purpose', LOGLEVEL_DEBUG);
		}
	}

	public function enable($name = 'redisinst') {
		global $app;

		//* Never enable the files without the schema: the panel and the server
		//  plugin would run into SQL errors.
		if(!$this->schema_complete()) {
			$app->extension_installer->addError('redisinst: database schema is missing, extension not enabled. See /var/log/ispconfig/ispconfig.log.');
			$app->log('redisinst: schema incomplete, files not enabled', LOGLEVEL_WARN);
			return;
		}

		$app->extension_installer->enable_files('redisinst');

		// root owned copy just placed by enable_files()
		$lib = $this->ispconfig_dir.'/server/lib/redisinst_manager.inc.php';
		if(!is_file($lib)) {
			$app->log('redisinst: '.$lib.' missing after enabling the extension files', LOGLEVEL_WARN);
			return;
		}
		require_once $lib;
		$m = new redisinst_manager();
		$err = $m->check_prerequisites();
		if($err != '') {
			$app->log('redisinst: '.$err, LOGLEVEL_WARN);
		}
	}

	public function disable($name = 'redisinst') {
		global $app;
		// Running instances are left alone; they are only no longer managed.
		$app->extension_installer->disable_files('redisinst');
	}

	/* ------------------------------------------------------------------
	 * Schema
	 *
	 * Table: on every server (slaves replicate it).
	 * Limit columns for the core limit registry
	 * (interface/web/client/lib/limits.d/redisinst.php):
	 *   `client` is datalogged with server_id 0, so every slave replicates it
	 *   -> columns on every server.
	 *   `client_template` only exists in the panel database -> master only.
	 * ---------------------------------------------------------------- */

	/**
	 * Create the table and the limit columns when missing. Re-runnable.
	 * @return bool
	 */
	public function ensure_schema() {
		global $app;

		$sql = '';
		if(!$this->table_exists()) {
			$schema = file_get_contents($this->extension_basedir.'/redisinst/install/schema.sql');
			if($schema === false) {
				return $this->fail('install/schema.sql not readable');
			}
			$sql .= $schema."\n";
		}

		$tables = array('client');
		if($app->running_on_masterserver()) $tables[] = 'client_template';
		foreach($tables as $table) {
			foreach($this->limit_columns as $column) {
				if(!$this->column_exists($table, $column)) {
					$sql .= "ALTER TABLE `".$table."` ADD COLUMN `".$column."` int(11) NOT NULL DEFAULT '-1';\n";
				}
			}
		}

		if($sql == '') return true; // nothing to do

		if(!$this->root_sql($sql)) {
			return $this->fail('Could not create the database schema with MySQL root rights. '
				.'Make sure root can log in to MySQL/MariaDB via unix socket ("mysql" as root works without password) '
				.'or that '.$this->ispconfig_dir.'/server/lib/mysql_clientdb.conf contains working root credentials.');
		}

		if(!$this->schema_complete()) {
			return $this->fail('Schema still incomplete after creating it.');
		}
		$app->log('redisinst: database schema created/updated', LOGLEVEL_DEBUG);
		return true;
	}

	public function schema_complete() {
		global $app;

		if(!$this->table_exists()) return false;
		foreach($this->limit_columns as $column) {
			if(!$this->column_exists('client', $column)) return false;
			if($app->running_on_masterserver() && !$this->column_exists('client_template', $column)) return false;
		}
		return true;
	}

	private function fail($msg) {
		global $app;
		$app->log('redisinst: '.$msg, LOGLEVEL_WARN);
		$app->extension_installer->addError('redisinst: '.$msg);
		return false;
	}

	private function table_exists() {
		global $app;
		// queryOneRecord() would append "LIMIT 0,1", which SHOW does not accept
		$tmp = $app->db->queryAllRecords("SHOW TABLES LIKE 'redisinst_instance'");
		return !empty($tmp);
	}

	private function column_exists($table, $column) {
		global $app;
		$rec = $app->db->queryOneRecord(
			"SELECT COUNT(*) AS `n` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?",
			$table, $column);
		return (is_array($rec) && intval($rec['n']) > 0);
	}

	/* ------------------------------------------------------------------
	 * SQL with MySQL root rights (mysql command line client, like the core
	 * extension installer, credentials in a temporary option file)
	 * ---------------------------------------------------------------- */

	private function root_sql($sql) {
		global $app, $conf;

		$defaults = $this->find_root_defaults();
		if($defaults === false) {
			$app->log('redisinst: no working MySQL root access found', LOGLEVEL_WARN);
			return false;
		}

		$sql_file = tempnam(sys_get_temp_dir(), 'redisinst');
		chmod($sql_file, 0600);
		file_put_contents($sql_file, $sql);

		list($ok, $out) = $this->run_mysql($defaults, '-D '.escapeshellarg($conf['db_database']).' < '.escapeshellarg($sql_file));
		unlink($sql_file);

		if(!$ok) $app->log('redisinst: SQL as root failed: '.implode(' ', $out), LOGLEVEL_WARN);
		return $ok;
	}

	/**
	 * @return string|false content of a mysql option file that works for root
	 */
	private function find_root_defaults() {
		global $conf;

		if($this->root_defaults !== null) return $this->root_defaults;

		$quote = function($v) {
			return '"'.str_replace(array('\\', '"'), array('\\\\', '\\"'), $v).'"';
		};
		$candidates = array();

		// 1. credentials ISPConfig uses for client databases
		$clientdb_host = '';
		$clientdb_user = '';
		$clientdb_password = '';
		$f = $this->ispconfig_dir.'/server/lib/mysql_clientdb.conf';
		if(is_readable($f)) include $f;
		if($clientdb_user != '') {
			$c = "[client]\nuser=".$quote($clientdb_user)."\npassword=".$quote($clientdb_password)."\n";
			if($clientdb_host != '') $c .= "host=".$quote($clientdb_host)."\n";
			$candidates[] = $c;
		}

		// 2. root via unix socket (MariaDB default on Debian/Ubuntu)
		$candidates[] = "[client]\nuser=root\n";

		// 3. Debian maintenance account
		if(is_readable('/etc/mysql/debian.cnf')) {
			$candidates[] = file_get_contents('/etc/mysql/debian.cnf');
		}

		foreach($candidates as $c) {
			list($ok, $out) = $this->run_mysql($c, '-N -e '.escapeshellarg('SELECT 1'));
			if($ok) {
				$this->root_defaults = $c;
				return $c;
			}
		}
		$this->root_defaults = false;
		return false;
	}

	private function run_mysql($defaults_content, $args) {
		$defaults_file = tempnam(sys_get_temp_dir(), 'redisinstcnf');
		chmod($defaults_file, 0600);
		file_put_contents($defaults_file, $defaults_content);

		$out = array();
		$ret = 1;
		exec('mysql --defaults-extra-file='.escapeshellarg($defaults_file).' '.$args.' 2>&1', $out, $ret);
		unlink($defaults_file);

		return array($ret == 0, $out);
	}
}
