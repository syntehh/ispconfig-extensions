<?php

/**
 * phpversions - Kommandozeile für install.sh (läuft als root mit der Server-Umgebung von ISPConfig).
 * Aufruf: php cli.php install|update|uninstall|enable|disable|scan
 */

if(php_sapi_name() !== 'cli') die('CLI only');
if(function_exists('posix_getuid') && posix_getuid() !== 0) die("Bitte als root ausführen.\n");

$action = isset($argv[1]) ? $argv[1] : '';
$name = 'phpversions';

chdir('/usr/local/ispconfig/server');
require_once '/usr/local/ispconfig/server/lib/config.inc.php';
// ISPConfig 3.3.2p1: das Extension-Framework nutzt LOGLEVEL_INFO, das dort nicht definiert ist
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', 1);
require_once '/usr/local/ispconfig/server/lib/app.inc.php';

$app->load('extension_installer_base,extension_installer,getconf');
$ei = new extension_installer();
$ext_dir = '/usr/local/ispconfig/extensions/'.$name;

function phpversions_installer_obj() {
	require_once '/usr/local/ispconfig/extensions/phpversions/install/installer.php';
	return new phpversions_installer();
}

function phpversions_fail($ei, $msg) {
	$errors = $ei->getErrors();
	fwrite(STDERR, $msg.(empty($errors) ? '' : ': '.implode('; ', $errors))."\n");
	exit(1);
}

switch($action) {
	case 'install':
		if(!$ei->install_extension($name, null, false)) phpversions_fail($ei, 'Installation fehlgeschlagen');
		break;

	case 'update':
		$inst = phpversions_installer_obj();
		$inst->update($name);
		if(!$ei->run_sql_migrations($name)) phpversions_fail($ei, 'Migration fehlgeschlagen');
		if(!$ei->register_master_grants($name)) phpversions_fail($ei, 'Grants fehlgeschlagen');
		if(!$inst->enable($name)) phpversions_fail($ei, 'Aktivieren fehlgeschlagen');
		break;

	case 'uninstall':
		if(!$ei->uninstall_extension($name)) phpversions_fail($ei, 'Deinstallation fehlgeschlagen');
		break;

	case 'enable':
		if(!phpversions_installer_obj()->enable($name)) phpversions_fail($ei, 'Aktivieren fehlgeschlagen');
		break;

	case 'disable':
		phpversions_installer_obj()->disable($name);
		break;

	case 'scan':
		if(!is_file($ext_dir.'/active')) phpversions_fail($ei, 'Extension ist nicht aktiv');
		$app->load('phpversions_detect');
		$detector = new phpversions_detect();
		$res = $detector->run();
		if(!empty($res['default'])) {
			foreach($res['default'] as $k => $v) echo str_pad('Standard ('.$k.')', 34).$v['version'].'  '.$v['binary']."\n";
		}
		foreach($res['php'] as $id => $entry) {
			$rec = $app->db->queryOneRecord('SELECT name FROM server_php WHERE server_php_id = ?', $id);
			if(empty($entry)) { echo str_pad('#'.$id.' '.$rec['name'], 34)."nicht erkannt\n"; continue; }
			foreach($entry as $k => $v) echo str_pad('#'.$id.' '.$rec['name'].' ('.$k.')', 34).$v['version'].'  '.$v['binary']."\n";
		}
		break;

	default:
		fwrite(STDERR, "Aufruf: php cli.php install|update|uninstall|enable|disable|scan\n");
		exit(2);
}

$ei->scan_extensions();
exit(0);
