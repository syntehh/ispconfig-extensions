<?php
/*
 * ispc-migrate - helpers: logging, shell, passwords
 */

final class MigrateError extends RuntimeException {}

final class Log {
	public static $verbose = false;

	private static function out($prefix, $msg, $stream = STDOUT) {
		fwrite($stream, $prefix.$msg."\n");
	}
	public static function step($msg)  { self::out("\n\033[1m==> ", $msg."\033[0m"); }
	public static function info($msg)  { self::out('    ', $msg); }
	public static function ok($msg)    { self::out("    \033[32m✓\033[0m ", $msg); }
	public static function warn($msg)  { self::out("    \033[33m!\033[0m ", $msg, STDERR); }
	public static function err($msg)   { self::out("\033[31mFEHLER:\033[0m ", $msg, STDERR); }
	public static function debug($msg) { if(self::$verbose) self::out('    · ', $msg, STDERR); }
}

final class Shell {

	public static function q($s) {
		return escapeshellarg((string)$s);
	}

	/**
	 * Run a command through bash (pipefail on).
	 * Secrets are passed in $env (visible only to root / the same user, never in
	 * the process list) and referenced in $cmd as "$NAME"; $stdin is fed to the command.
	 * @return array [int exit code, string[] output lines]
	 */
	public static function run($cmd, $passthru = false, array $env = array(), $stdin = null) {
		Log::debug('$ '.$cmd);
		$spec = array(
			0 => $stdin === null ? array('file', '/dev/null', 'r') : array('pipe', 'r'),
			1 => $passthru ? STDOUT : array('pipe', 'w'),
			2 => $passthru ? STDERR : array('redirect', 1),
		);
		$full_env = null;
		if($env) {
			$full_env = getenv();
			foreach($env as $k => $v) $full_env[$k] = (string)$v;
		}
		$proc = proc_open(array('bash', '-o', 'pipefail', '-c', $cmd), $spec, $pipes, null, $full_env);
		if(!is_resource($proc)) return array(127, array('proc_open failed'));
		if($stdin !== null) {
			fwrite($pipes[0], (string)$stdin);
			fclose($pipes[0]);
		}
		$out = '';
		if(!$passthru) {
			$out = stream_get_contents($pipes[1]);
			fclose($pipes[1]);
		}
		$code = proc_close($proc);
		$lines = $out === '' ? array() : explode("\n", rtrim($out, "\n"));
		return array($code, $lines);
	}

	public static function mustRun($cmd, $what, $passthru = false, array $env = array(), $stdin = null, array $ok_codes = array(0)) {
		list($code, $out) = self::run($cmd, $passthru, $env, $stdin);
		if(!in_array($code, $ok_codes, true)) {
			throw new MigrateError($what.' fehlgeschlagen (Exit '.$code.')'.($out ? ":\n".implode("\n", array_slice($out, -15)) : ''));
		}
		return $out;
	}

	public static function exists($bin) {
		list($code) = self::run('command -v '.self::q($bin).' >/dev/null');
		return $code === 0;
	}
}

function random_password($len = 24) {
	$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
	$pw = '';
	for($i = 0; $i < $len; $i++) $pw .= $chars[random_int(0, strlen($chars) - 1)];
	return $pw;
}

/**
 * Lowercase slug with [a-z0-9] only, max $len chars
 */
function slug($s, $len = 12) {
	$s = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string)$s));
	return substr($s, 0, $len);
}

/**
 * Read KEY=value pairs of a dotenv file (quotes removed, no variable expansion)
 */
function parse_dotenv($content) {
	$vars = array();
	foreach(preg_split('/\r?\n/', (string)$content) as $line) {
		if(!preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\s*$/', $line, $m)) continue;
		$v = $m[2];
		if($v !== '' && ($v[0] == '"' || $v[0] == "'") && preg_match('/^'.$v[0].'((?:\\\\.|[^'.$v[0].'\\\\])*)'.$v[0].'/', $v, $q)) {
			$v = $v[0] == '"' ? stripcslashes($q[1]) : $q[1];
		} else {
			$v = preg_replace('/\s+#.*$/', '', $v);
		}
		$vars[$m[1]] = $v;
	}
	return $vars;
}

/**
 * Set KEY=value in dotenv content (replace existing line or append). Value is double quoted.
 */
function dotenv_set($content, $key, $value) {
	$line = $key.'="'.str_replace(array('\\', '"', '$'), array('\\\\', '\\"', '\\$'), $value).'"';
	$pattern = '/^\s*(?:export\s+)?'.preg_quote($key, '/').'\s*=.*$/m';
	if(preg_match($pattern, $content)) {
		return preg_replace($pattern, str_replace(array('\\', '$'), array('\\\\', '\\$'), $line), $content, 1);
	}
	return rtrim($content, "\n").($content === '' ? '' : "\n").$line."\n";
}
