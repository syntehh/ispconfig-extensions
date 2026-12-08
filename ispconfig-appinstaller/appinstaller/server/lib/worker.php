<?php
/**
 * appinstaller worker - processes the queued jobs of one app.
 * Started detached by the server plugin / monitor: php worker.php <app id>
 */
if(PHP_SAPI !== 'cli') exit(1);
if(posix_getuid() !== 0) { fwrite(STDERR, "must run as root\n"); exit(1); }
$id = isset($argv[1]) ? intval($argv[1]) : 0;
if($id <= 0) exit(1);

define('SCRIPT_PATH', '/usr/local/ispconfig/server');
$_SERVER['SCRIPT_FILENAME'] = SCRIPT_PATH.'/server.php';
chdir(SCRIPT_PATH);
require SCRIPT_PATH.'/lib/config.inc.php';
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', 1);
require SCRIPT_PATH.'/lib/app.inc.php';
$app->setCaller('appinstaller');
set_time_limit(0);
ini_set('memory_limit', '512M');
ini_set('error_reporting', E_ALL & ~E_NOTICE & ~E_DEPRECATED);
umask(0077);
$conf['server_id'] = intval($conf['server_id']);
$app->uses('getconf,system,functions');

require_once __DIR__.'/appinstaller_jobs.inc.php';
require_once __DIR__.'/appinstaller_program.inc.php';
require_once __DIR__.'/appinstaller_container.inc.php';

appinstaller_jobs::run_worker($id);
