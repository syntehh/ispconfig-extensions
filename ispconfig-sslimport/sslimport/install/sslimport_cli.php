<?php
/**
 * Helper for install.sh: runs the ISPConfig extension framework for "sslimport" without the
 * extension repository (ispc extension install only knows repo.ispconfig.com packages).
 * Usage (as root): php sslimport_cli.php install|update|disable|enable|uninstall
 */

if(PHP_SAPI !== 'cli') exit(1);
if(function_exists('posix_getuid') && posix_getuid() != 0) { fwrite(STDERR, "Must run as root.\n"); exit(1); }

$cmd = isset($argv[1]) ? $argv[1] : '';
if(!in_array($cmd, array('install', 'update', 'disable', 'enable', 'uninstall'), true)) {
	fwrite(STDERR, "Usage: php sslimport_cli.php install|update|disable|enable|uninstall\n");
	exit(1);
}

chdir('/usr/local/ispconfig/server/cli');
require '/usr/local/ispconfig/server/lib/config.inc.php';
// ISPConfig 3.3.2p1: the extension installer logs with LOGLEVEL_INFO, which the server config does not define
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', defined('LOGLEVEL_DEBUG') ? LOGLEVEL_DEBUG : 0);
require '/usr/local/ispconfig/server/lib/app.inc.php';
if(method_exists($app, 'setCaller')) $app->setCaller('server');

$app->uses('extension_installer');
$app->load('extension_installer_base');
$ei = $app->extension_installer;
$name = 'sslimport';
$dir = $ei->getExtensionBasedir().'/'.$name;

if(!is_file($dir.'/install/installer.php')) { fwrite(STDERR, "Extension files missing in $dir\n"); exit(1); }
require_once $dir.'/install/installer.php';
$installer = new sslimport_installer();

$ok = true;
switch($cmd) {
	case 'install':
		// no repository lookup for dependencies, the files are already in place
		$ok = $ei->install_extension($name, null, false);
		break;
	case 'update':
		$installer->update($name);
		$ok = $ei->run_sql_migrations($name) && $ei->register_master_grants($name);
		if($ok) $installer->enable($name);
		break;
	case 'disable':
		$installer->disable($name);
		break;
	case 'enable':
		$installer->enable($name);
		break;
	case 'uninstall':
		$ok = $ei->uninstall_extension($name);
		break;
}

$errors = $ei->getErrors();
if($cmd != 'disable') $ei->scan_extensions();

if(!$ok || !empty($errors)) {
	foreach($errors as $e) fwrite(STDERR, "Error: $e\n");
	exit(1);
}
exit(0);
