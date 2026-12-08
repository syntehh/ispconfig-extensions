<?php
/**
 * ISPConfig extension "deploy": running commands as the website user.
 *
 * Every command is started with proc_open() and an argument array (no shell),
 * wrapped as:  timeout -k 10 <sec>  nice -n 10  setpriv --reuid --regid
 * --clear-groups --no-new-privs --inh-caps=-all  <command>
 * timeout puts the command in its own process group and kills the whole group
 * when the time is up.
 */

class deploy_exec {

	public static $timeout_bin = '/usr/bin/timeout';
	public static $setpriv_bin = '/usr/bin/setpriv';
	public static $nice_bin = '/usr/bin/nice';

	/**
	 * @param array $user array(uid, gid, home)
	 * @param array $argv command and arguments
	 * @param string $cwd
	 * @param array $env  environment (PATH etc. are added)
	 * @param int $timeout seconds
	 * @param callable|null $on_line function($line, $stream) for every output line
	 * @return array(exit_code, timed_out)
	 */
	public static function run_as($user, $argv, $cwd, $env, $timeout, $on_line = null) {
		list($uid, $gid) = $user;
		if((int)$uid <= 0 || (int)$gid <= 0) throw new Exception('Ungültiger Website-Benutzer (uid/gid 0)');
		$cmd = array(self::$timeout_bin, '-k', '10', (string)max(1, (int)$timeout),
			self::$nice_bin, '-n', '10',
			self::$setpriv_bin, '--reuid='.(int)$uid, '--regid='.(int)$gid, '--clear-groups', '--no-new-privs', '--inh-caps=-all', '--');
		foreach($argv as $a) $cmd[] = (string)$a;
		return self::run($cmd, $cwd, self::base_env($user) + $env, $on_line);
	}

	/** run as root (only fixed tools: ssh-keygen, mysql client for checks) */
	public static function run_root($argv, $cwd, $env, $timeout, $on_line = null) {
		$cmd = array(self::$timeout_bin, '-k', '10', (string)max(1, (int)$timeout));
		foreach($argv as $a) $cmd[] = (string)$a;
		return self::run($cmd, $cwd, $env + array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C.UTF-8'), $on_line);
	}

	public static function base_env($user) {
		$home = isset($user[2]) ? $user[2] : '/tmp';
		$env = array(
			'PATH' => '/usr/local/bin:/usr/bin:/bin',
			'HOME' => $home,
			'LANG' => 'C.UTF-8',
			'LC_ALL' => 'C.UTF-8',
			'TMPDIR' => $home,
		);
		// proxy settings of the server (git, composer, curl in hooks)
		foreach(array('http_proxy', 'https_proxy', 'no_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY') as $k) {
			$v = getenv($k);
			if($v !== false && $v !== '') $env[$k] = $v;
		}
		return $env;
	}

	/**
	 * proc_open() passes ALL open descriptors of the runner to the child (PHP sets no
	 * close-on-exec on mysqli sockets). The runner holds connections to the ISPConfig
	 * database and, during an import, to MySQL as root. Every command therefore starts
	 * through this bash wrapper, which closes all descriptors above 2 before exec.
	 */
	const CLOSE_FDS = 'for f in /proc/self/fd/*; do n=${f##*/}; if [ "$n" -gt 2 ] 2>/dev/null; then eval "exec $n>&-" 2>/dev/null; fi; done; exec "$@"';

	private static function run($cmd, $cwd, $env, $on_line) {
		$cmd = array_merge(array('/bin/bash', '-c', self::CLOSE_FDS, 'closefds'), $cmd);
		$desc = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$env = array_map('strval', $env);
		$proc = proc_open($cmd, $desc, $pipes, $cwd, $env);
		if(!is_resource($proc)) throw new Exception('Prozess kann nicht gestartet werden.');
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$buf = array(1 => '', 2 => '');
		$open = array(1 => true, 2 => true);
		while($open[1] || $open[2]) {
			$read = array();
			if($open[1]) $read[] = $pipes[1];
			if($open[2]) $read[] = $pipes[2];
			$w = null; $e = null;
			$n = @stream_select($read, $w, $e, 1);
			if($n === false) break;
			foreach($read as $r) {
				$i = ($r === $pipes[1]) ? 1 : 2;
				$data = fread($r, 65536);
				if($data === '' || $data === false) {
					if(feof($r)) $open[$i] = false;
					continue;
				}
				$buf[$i] .= $data;
				while(($pos = strpos($buf[$i], "\n")) !== false) {
					$line = substr($buf[$i], 0, $pos);
					$buf[$i] = substr($buf[$i], $pos + 1);
					if($on_line) call_user_func($on_line, rtrim($line, "\r"), $i);
				}
				// very long lines without newline (the helper's result line can be large, keep it in one piece)
				if(strlen($buf[$i]) > 67108864) {
					if($on_line) call_user_func($on_line, $buf[$i], $i);
					$buf[$i] = '';
				}
			}
			if($n === 0 && $on_line) call_user_func($on_line, null, 0); // tick for log flushing
		}
		foreach(array(1, 2) as $i) {
			if($buf[$i] !== '' && $on_line) call_user_func($on_line, rtrim($buf[$i], "\r\n"), $i);
			fclose($pipes[$i]);
		}
		$code = proc_close($proc);
		return array($code, $code == 124 || $code == 137);
	}
}
