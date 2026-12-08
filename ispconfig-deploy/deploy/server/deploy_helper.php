<?php
/**
 * ISPConfig extension "deploy": helper that runs as the WEBSITE USER.
 *
 * Everything that touches archive content or files of a release runs here,
 * started by the runner with setpriv (uid/gid of the website, no supplementary
 * groups, no new privileges). Output protocol on stdout:
 *   P <files> <bytes>     progress
 *   R <json>              result (last line)
 *   E <message>           error (exit code 1)
 */

if(function_exists('posix_getuid') && posix_getuid() === 0) {
	fwrite(STDOUT, "E deploy_helper darf nicht als root laufen\n");
	exit(1);
}
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
set_time_limit(0);

$libdir = is_dir(__DIR__.'/lib') ? __DIR__.'/lib' : __DIR__.'/../lib';
require $libdir.'/deploy_archive.inc.php';
require $libdir.'/deploy_detect.inc.php';

function out_result($data) {
	fwrite(STDOUT, 'R '.json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
	exit(0);
}
function out_error($msg) {
	fwrite(STDOUT, 'E '.str_replace("\n", ' ', $msg)."\n");
	exit(1);
}

$op = isset($argv[1]) ? $argv[1] : '';
umask(022);

try {
	switch($op) {
		case 'scan':
			$limits = json_decode($argv[3], true);
			$scan = deploy_archive::scan($argv[2], $limits);
			// the runner needs no path lists here (detection runs later on the unpacked tree)
			unset($scan['paths'], $scan['probes'], $scan['sample']);
			out_result($scan);

		case 'extract':
			$limits = json_decode($argv[4], true);
			$max = (float)$argv[5];
			$stats = deploy_archive::extract($argv[2], $argv[3], $limits, array(
				'max_bytes' => $max,
				'progress' => function($files, $bytes) { fwrite(STDOUT, "P $files $bytes\n"); fflush(STDOUT); },
			));
			out_result($stats);

		case 'tree':
			$t = deploy_archive::scan_tree($argv[2], true);
			out_result($t);

		case 'normalize':
			deploy_archive::normalize_modes($argv[2]);
			out_result(array('ok' => true));

		case 'dedupe':
			out_result(array('saved' => deploy_archive::dedupe($argv[2], $argv[3])));

		case 'zip':
			$root = rtrim($argv[2], '/');
			$out = $argv[3];
			$zip = new ZipArchive();
			if($zip->open($out, ZipArchive::CREATE | ZipArchive::EXCL) !== true) out_error('ZIP-Datei kann nicht angelegt werden');
			$t = deploy_archive::scan_tree($root, false);
			if(!empty($t['bad'])) out_error('Release enthält Symlinks oder Sonderdateien: '.implode(', ', array_slice($t['bad'], 0, 5)));
			$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
			$n = 0;
			foreach($it as $f) {
				$rel = substr($f->getPathname(), strlen($root) + 1);
				if($f->isLink()) continue;
				if($f->isDir()) $zip->addEmptyDir($rel);
				elseif($f->isFile()) { $zip->addFile($f->getPathname(), $rel); $n++; }
			}
			if(!$zip->close()) out_error('ZIP-Datei kann nicht geschrieben werden');
			out_result(array('files' => $n, 'size' => filesize($out)));

		case 'config':
			// writes a config file in the target dir if it does not exist yet; secrets come via environment
			$cfg = json_decode(getenv('DEPLOY_CONFIG'), true);
			if(!is_array($cfg)) out_error('Keine Konfiguration übergeben');
			out_result(write_config($argv[2], $argv[3], $cfg));

		default:
			out_error('Unbekannte Operation: '.$op);
	}
} catch(Throwable $e) {
	out_error($e->getMessage());
}

/**
 * Create the database configuration for an application. Never overwrites an
 * existing file (fopen 'x').
 */
function write_config($type, $dir, $cfg) {
	$dir = rtrim($dir, '/');
	$db = $cfg['db'];
	$host = isset($db['host']) ? $db['host'] : 'localhost';
	$port = isset($db['port']) ? (int)$db['port'] : 3306;
	switch($type) {
		case 'wordpress':
			$target = $dir.'/wp-config.php';
			if(file_exists($target)) return array('written' => false, 'file' => 'wp-config.php', 'reason' => 'existiert bereits');
			if(!is_file($dir.'/wp-config-sample.php')) return array('written' => false, 'file' => 'wp-config.php', 'reason' => 'wp-config-sample.php fehlt');
			$c = file_get_contents($dir.'/wp-config-sample.php');
			$q = function($s) { return addcslashes($s, "\\'"); };
			$c = str_replace(array("'database_name_here'", "'username_here'", "'password_here'"), array("'".$q($db['name'])."'", "'".$q($db['user'])."'", "'".$q($db['password'])."'"), $c);
			$c = preg_replace("/define\(\s*'DB_HOST',\s*'[^']*'\s*\)/", "define( 'DB_HOST', '".$q($host.($port != 3306 ? ':'.$port : ''))."' )", $c);
			$c = preg_replace_callback("/'put your unique phrase here'/", function() { return "'".str_replace(array("'", '\\'), array('x', 'y'), base64_encode(random_bytes(48)))."'"; }, $c);
			write_new($target, $c, 0600);
			return array('written' => true, 'file' => 'wp-config.php');

		case 'laravel_env':
			$target = $dir.'/.env';
			if(file_exists($target)) return array('written' => false, 'file' => '.env', 'reason' => 'existiert bereits');
			$c = is_file($dir.'/.env.example') ? file_get_contents($dir.'/.env.example') : "APP_NAME=Laravel\nAPP_ENV=production\nAPP_KEY=\nAPP_DEBUG=false\n";
			$set = array(
				'DB_CONNECTION' => 'mysql', 'DB_HOST' => ($host === 'localhost' ? '127.0.0.1' : $host), 'DB_PORT' => (string)$port,
				'DB_DATABASE' => $db['name'], 'DB_USERNAME' => $db['user'], 'DB_PASSWORD' => $db['password'],
				'APP_ENV' => 'production', 'APP_DEBUG' => 'false',
			);
			if(!empty($cfg['url'])) $set['APP_URL'] = $cfg['url'];
			if(!preg_match('/^APP_KEY=\S+/m', $c)) $set['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
			foreach($set as $k => $v) {
				$line = $k.'='.env_quote($v);
				// also uncomment "# DB_HOST=..." lines of newer .env.example files
				if(preg_match('/^#?\s*'.preg_quote($k, '/').'=.*$/m', $c)) $c = preg_replace('/^#?\s*'.preg_quote($k, '/').'=.*$/m', str_replace(array('\\', '$'), array('\\\\', '\$'), $line), $c, 1);
				else $c .= "\n".$line;
			}
			write_new($target, rtrim($c)."\n", 0600);
			return array('written' => true, 'file' => '.env');

		case 'symfony_env':
			$target = $dir.'/.env.local';
			if(file_exists($target)) return array('written' => false, 'file' => '.env.local', 'reason' => 'existiert bereits');
			$url = 'mysql://'.rawurlencode($db['user']).':'.rawurlencode($db['password']).'@'.($host === 'localhost' ? '127.0.0.1' : $host).':'.$port.'/'.rawurlencode($db['name']);
			$c = "# angelegt von ISPConfig Deployment\nDATABASE_URL=".env_quote($url)."\n";
			if(!empty($cfg['url'])) $c .= 'APP_URL='.env_quote($cfg['url'])."\n";
			$c .= "APP_ENV=prod\nAPP_SECRET=".bin2hex(random_bytes(16))."\n";
			write_new($target, $c, 0600);
			return array('written' => true, 'file' => '.env.local');
	}
	return array('written' => false, 'file' => '', 'reason' => 'für dieses Profil wird keine Konfiguration geschrieben');
}

function env_quote($v) {
	if(preg_match('/^[A-Za-z0-9_.:\/@%+\-]*$/', $v)) return $v;
	return '"'.str_replace(array('\\', '"', '$'), array('\\\\', '\\"', '\\$'), $v).'"';
}

function write_new($path, $content, $mode) {
	$fh = @fopen($path, 'xb');
	if(!$fh) throw new Exception('Datei kann nicht angelegt werden: '.basename($path));
	fwrite($fh, $content);
	fclose($fh);
	@chmod($path, $mode);
}
