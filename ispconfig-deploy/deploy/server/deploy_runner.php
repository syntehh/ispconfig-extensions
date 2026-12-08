<?php
/**
 * ISPConfig extension "deploy": runner entry point (root, started by cron).
 *
 *   php deploy_runner.php            cron mode: process jobs for ~55 seconds
 *   php deploy_runner.php once       process queued jobs once and exit
 *   php deploy_runner.php job <id>   run one job (must be queued)
 *   php deploy_runner.php cleanup    run the cleanup now
 *   add -v for output on the console
 */

if(PHP_SAPI !== 'cli') exit(1);
if(posix_getuid() !== 0) { fwrite(STDERR, "deploy_runner muss als root laufen\n"); exit(1); }

$args = array_values(array_filter(array_slice($argv, 1), function($a) { return $a !== '-v'; }));
$verbose = in_array('-v', $argv, true);
$cmd = isset($args[0]) ? $args[0] : 'cron';

if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', 0); // used by core code, not defined in the server config
define('SCRIPT_PATH', '/usr/local/ispconfig/server');
$_SERVER['SCRIPT_FILENAME'] = SCRIPT_PATH.'/deploy_runner.php';
require SCRIPT_PATH.'/lib/config.inc.php';
// the runner must not print the debug output of the core
$conf['log_priority'] = max(1, (int)$conf['log_priority']);
require SCRIPT_PATH.'/lib/app.inc.php';
set_time_limit(0);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

$ext = '/usr/local/ispconfig/extensions/deploy';
if(!is_file($ext.'/active') && $cmd === 'cron') exit(0); // extension disabled in the panel
require $ext.'/lib/deploy_common.inc.php';
require $ext.'/lib/deploy_archive.inc.php';
require $ext.'/lib/deploy_detect.inc.php';
require $ext.'/server/lib/deploy_exec.inc.php';
require $ext.'/server/lib/deploy_runner.inc.php';

$runner = new deploy_runner($app, $conf);
$runner->verbose = $verbose;
if($runner->settings['enabled'] !== 'y' && $cmd === 'cron') exit(0);

switch($cmd) {
	case 'cron':
		$runner->run_cron(55);
		break;
	case 'once':
		$runner->run_cron(1);
		break;
	case 'job':
		$runner->ensure_base_dirs();
		$job = $app->dbmaster->queryOneRecord("SELECT * FROM deploy_job WHERE job_id = ? AND status = 'queued'", (int)$args[1]);
		if(!$job) { fwrite(STDERR, "Job nicht gefunden oder nicht in der Warteschlange\n"); exit(1); }
		$runner->run_job($job);
		$r = $app->dbmaster->queryOneRecord("SELECT status FROM deploy_job WHERE job_id = ?", (int)$args[1]);
		echo $r['status']."\n";
		exit($r['status'] === 'success' ? 0 : 2);
	case 'cleanup':
		$runner->cleanup();
		break;
	default:
		fwrite(STDERR, "Unbekannter Befehl\n");
		exit(1);
}
