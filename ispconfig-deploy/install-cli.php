<?php
/**
 * ISPConfig extension "deploy": called by install.sh, runs the framework steps.
 *   php install-cli.php install|update|uninstall
 */
if(PHP_SAPI !== 'cli' || posix_getuid() !== 0) exit(1);
$action = isset($argv[1]) ? $argv[1] : '';
$name = 'deploy';

// workaround 2: extension_installer logs with LOGLEVEL_INFO, the server config does not define it
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', 1);
define('SCRIPT_PATH', '/usr/local/ispconfig/server');
$_SERVER['SCRIPT_FILENAME'] = SCRIPT_PATH.'/install-cli.php';
require SCRIPT_PATH.'/lib/config.inc.php';
require SCRIPT_PATH.'/lib/app.inc.php';
if(!class_exists('extension_installer_base')) require_once ISPC_CLASS_PATH.'/extension_installer_base.inc.php';
$app->uses('extension_installer');
$ei = $app->extension_installer;
require_once '/usr/local/ispconfig/extensions/'.$name.'/install/installer.php';
$inst = new deploy_installer();

function fail($ei, $msg) {
	fwrite(STDERR, "FEHLER: $msg\n");
	foreach((array)$ei->getErrors() as $e) fwrite(STDERR, "  $e\n");
	exit(1);
}

switch($action) {
	case 'install':
		$inst->install($name);
		if(!$ei->load_install_sql($name)) fail($ei, 'Install-SQL fehlgeschlagen');
		if(!$ei->register_master_grants($name)) fail($ei, 'Master-Rechte konnten nicht registriert werden');
		$inst->enable($name);
		echo "Tabellen angelegt, Dateien aktiviert, Cronjob eingerichtet.\n";
		break;
	case 'update':
		$inst->disable($name); // remove old panel files (a deleted file must not stay behind)
		$inst->update($name);
		if(!$ei->run_sql_migrations($name)) fail($ei, 'Schema-Migration fehlgeschlagen');
		if(!$ei->register_master_grants($name)) fail($ei, 'Master-Rechte konnten nicht registriert werden');
		$inst->enable($name);
		echo "Update fertig (Schema-Version ".trim((string)@file_get_contents('/usr/local/ispconfig/extensions/'.$name.'/dbversion')).").\n";
		break;
	case 'uninstall':
		$inst->disable($name);
		$inst->uninstall($name);
		$ei->unregister_master_grants($name);
		$ei->run_uninstall_sql($name);
		echo "Tabellen und Dateien entfernt.\n";
		break;
	default:
		fail($ei, 'unbekannte Aktion');
}
