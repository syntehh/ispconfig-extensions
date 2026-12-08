<?php

/*
 * ISPConfig extension "webpresets"
 * Ready-made nginx/PHP directive snippets for common applications
 * (Shopware, Nextcloud, WordPress, ...), kept up to date by the extension.
 *
 * The framework (server/lib/classes/extension_installer.inc.php) runs the SQL
 * files and calls install()/update()/enable()/disable()/uninstall() of this class.
 * The snippets live in the master database, so the catalogue is synchronised
 * only where the master database is local; slaves receive the snippets
 * through the datalog like any snippet created in the panel.
 */

class webpresets_installer extends extension_installer_base {

	private $name = 'webpresets';

	public function __construct() {
		parent::__construct();
	}

	public function install() {
		global $app;
		$app->log('Installing extension webpresets', LOGLEVEL_DEBUG);
		parent::install();
	}

	public function update() {
		global $app;
		$app->log('Updating extension webpresets', LOGLEVEL_DEBUG);
		// remove the files of the old version, enable() installs the new ones
		$app->uses('extension_installer');
		$app->extension_installer->disable_files($this->name);
		parent::update();
	}

	/* runs after the install SQL / migrations: copy files, sync the catalogue */
	public function enable() {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->enable_files($this->name);
		if($this->master_db_local()) {
			$cat = $this->catalog();
			$changed = $cat->sync();
			$this->print_report($cat, $changed.' snippet(s) created or updated');
		}
		parent::enable();
	}

	/* Disabling keeps the snippets: websites using them must not lose their configuration. */
	public function disable() {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->disable_files($this->name);
		parent::disable();
	}

	/* before uninstall_master.sql drops the mapping table */
	public function uninstall() {
		global $app;
		$app->log('Uninstalling extension webpresets', LOGLEVEL_DEBUG);
		if($this->master_db_local() && $this->mapping_table_exists()) {
			$cat = $this->catalog();
			$cat->remove_all();
			$this->print_report($cat, 'snippets removed');
		}
		parent::uninstall();
	}

	private function catalog() {
		$dir = dirname(__DIR__);
		require_once $dir.'/lib/webpresets_catalog.inc.php';
		return new webpresets_catalog($dir.'/catalog');
	}

	private function print_report($cat, $summary) {
		global $app;
		foreach($cat->get_report() as $r) {
			$line = 'webpresets: '.($r['key'] != '' ? $r['key'].': ' : '').$r['msg'];
			// shown on the console (install.sh), otherwise written to the ISPConfig log
			if(PHP_SAPI == 'cli') echo ($r['level'] == 'info' ? '  ' : '  '.strtoupper($r['level']).': ').$line."\n";
			else $app->log($line, $r['level'] == 'info' ? LOGLEVEL_DEBUG : LOGLEVEL_WARN);
		}
		if(PHP_SAPI == 'cli') echo '  webpresets: '.$summary."\n";
	}

	/* same test as the framework (and server/lib/app.inc.php for $app->dbmaster) */
	private function master_db_local() {
		global $conf;
		if(empty($conf['dbmaster_host'])) return true;
		return ($conf['dbmaster_host'] == $conf['db_host']
			&& $conf['dbmaster_database'] == $conf['db_database']
			&& $conf['dbmaster_port'] == $conf['db_port']);
	}

	private function mapping_table_exists() {
		global $app;
		$tbl = $app->db->queryOneRecord("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'webpresets_snippet'");
		return !empty($tbl);
	}
}
