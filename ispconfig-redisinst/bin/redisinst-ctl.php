<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Runs the official ISPConfig extension installer for a package that is not
 * (yet) in repo.ispconfig.com. "ispc extension install" only accepts names from
 * the repository, so this script calls the same installer class directly.
 * The package must already be unpacked in /usr/local/ispconfig/extensions/redisinst
 * (install.sh does that).
 *
 * Usage: php redisinst-ctl.php install|update|uninstall|status
 */

if(PHP_SAPI !== 'cli') die("CLI only\n");
if(!function_exists('posix_getuid') || posix_getuid() != 0) die("This command must be run as root\n");

$action = isset($argv[1]) ? $argv[1] : '';
if(!in_array($action, array('install', 'update', 'uninstall', 'status'), true)) {
	die("Usage: php ".basename(__FILE__)." install|update|uninstall|status\n");
}

$name = 'redisinst';
$server_dir = '/usr/local/ispconfig/server';
if(!is_file($server_dir.'/lib/config.inc.php')) die("ISPConfig server not found in $server_dir\n");

chdir($server_dir.'/cli');
require $server_dir.'/lib/config.inc.php';
require $server_dir.'/lib/app.inc.php';
$app->setCaller('server');

// ISPConfig 3.3.2p1: extension_installer.inc.php logs with LOGLEVEL_INFO, which the
// core never defines (fatal error under PHP 8 as soon as SQL files are loaded).
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', LOGLEVEL_DEBUG);

if(version_compare(ISPC_APP_VERSION, '3.3.2', '<') && stripos(ISPC_APP_VERSION, 'dev') === false) {
	die("ISPConfig 3.3.2 or newer is required (found ".ISPC_APP_VERSION.")\n");
}

$app->uses('system,extension_installer');
$app->load('extension_installer_base');
$ei = $app->extension_installer;
$ext_dir = $ei->getExtensionBasedir().'/'.$name;

function redisinst_finish($ok) {
	global $ei;
	foreach($ei->getErrors() as $e) echo "ERROR: $e\n";
	$ok = $ok && count($ei->getErrors()) == 0;
	echo $ok ? "OK\n" : "FAILED - see /var/log/ispconfig/ispconfig.log\n";
	exit($ok ? 0 : 1);
}

switch($action) {
	case 'install':
		if(!is_file($ext_dir.'/install/installer.php')) die("Package not found in $ext_dir\n");
		// Schema first (needs MySQL root, see installer.php), nothing is enabled if it fails
		require_once $ext_dir.'/install/installer.php';
		$installer = new redisinst_installer();
		if(!$installer->ensure_schema()) redisinst_finish(false);
		// third parameter false: no dependency lookup in the remote repository
		$ok = $ei->install_extension($name, null, false);
		$ei->scan_extensions();
		redisinst_finish($ok);
		break;

	case 'update':
		if(!is_file($ext_dir.'/install/installer.php')) die("Package not found in $ext_dir\n");
		// same steps as extension_installer::update_extension(), without the download
		require_once $ext_dir.'/install/installer.php';
		$installer = new redisinst_installer();
		if(!$installer->ensure_schema()) redisinst_finish(false);
		$ok = $ei->run_sql_migrations($name) && $ei->register_master_grants($name);
		if($ok) $installer->enable($name);
		$ei->scan_extensions();
		redisinst_finish($ok);
		break;

	case 'uninstall':
		$ok = $ei->uninstall_extension($name);
		$ei->scan_extensions();
		redisinst_finish($ok);
		break;

	case 'status':
		echo "ISPConfig: ".ISPC_APP_VERSION."\n";
		echo "Extension: ".(is_dir($ext_dir) ? trim(@file_get_contents($ext_dir.'/version')).(is_file($ext_dir.'/active') ? ' (active)' : ' (inactive)') : 'not installed')."\n";
		if(is_file($ext_dir.'/dbversion')) echo "Schema:    ".trim(file_get_contents($ext_dir.'/dbversion'))."\n";
		if(is_file($ext_dir.'/lib/redisinst_manager.inc.php')) {
			require_once $ext_dir.'/lib/redisinst_manager.inc.php';
			$m = new redisinst_manager();
			$err = $m->check_prerequisites();
			echo "Binary:    ".(($b = $m->find_binary()) ? $b : '-')."\n";
			echo "systemd:   ".$m->systemd_version()."\n";
			echo "Check:     ".($err == '' ? 'ok' : $err)."\n";
			$tmp = $app->db->queryAllRecords("SHOW TABLES LIKE 'redisinst_instance'");
			if(!empty($tmp)) {
				foreach($m->get_local_instances() as $inst) {
					printf("  #%-5d %-8s %-10s %5d MB  %s\n", $inst['instance_id'], $inst['active'] == 'y' ? 'active' : 'inactive',
						$m->service_state($inst['instance_id']), $inst['maxmemory'], $inst['socket_path']);
				}
			}
		}
		exit(0);
}
