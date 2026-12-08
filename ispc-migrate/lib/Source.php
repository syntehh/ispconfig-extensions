<?php
/*
 * ispc-migrate - access to the source server over SSH (no ISPConfig needed there)
 */

final class Source {

	public $user;
	public $host;
	public $path;
	public $port;
	public $key;
	public $sudo;

	/**
	 * @param string $spec user@host:/path/to/app
	 */
	public function __construct($spec, $port = 22, $key = '', $sudo = false) {
		if(!preg_match('#^(?:([A-Za-z0-9._-]+)@)?([A-Za-z0-9.:\[\]_-]+):(/.+)$#', $spec, $m)) {
			throw new MigrateError('--source muss die Form user@host:/pfad/zur/app haben.');
		}
		$this->user = $m[1] !== '' ? $m[1] : 'root';
		$this->host = $m[2];
		$this->path = rtrim($m[3], '/');
		$this->port = intval($port) > 0 ? intval($port) : 22;
		$this->key  = (string)$key;
		$this->sudo = (bool)$sudo;
	}

	public function label() {
		return $this->user.'@'.$this->host.':'.$this->path;
	}

	/** ssh command without the remote command */
	public function sshCmd() {
		$c = 'ssh -p '.$this->port.' -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30';
		if($this->key !== '') $c .= ' -i '.Shell::q($this->key);
		return $c.' '.Shell::q($this->user.'@'.$this->host);
	}

	/** value for rsync -e */
	public function rsyncShell() {
		$c = 'ssh -p '.$this->port.' -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30';
		if($this->key !== '') $c .= ' -i '.Shell::q($this->key);
		return $c;
	}

	public function rsyncRemote($path) {
		return $this->user.'@'.$this->host.':'.$path;
	}

	public function rsyncPathOption() {
		return $this->sudo ? ' --rsync-path='.Shell::q('sudo rsync') : '';
	}

	/** shell command line to run on the source (as root via sudo when configured) */
	public function remote($cmd) {
		if($this->sudo) $cmd = 'sudo -n bash -c '.Shell::q($cmd);
		return $this->sshCmd().' '.Shell::q($cmd);
	}

	public function exec($cmd, $stdin = null) {
		return Shell::run($this->remote($cmd), false, array(), $stdin);
	}

	public function mustExec($cmd, $what, $stdin = null) {
		return Shell::mustRun($this->remote($cmd), $what, false, array(), $stdin);
	}

	/**
	 * Remote command that reads the DB password from the first line of stdin into
	 * MYSQL_PWD (so it never shows up in a process list on either server) and runs
	 * $cmd with pipefail.
	 */
	public static function withDbPassword($cmd) {
		return 'bash -o pipefail -c '.Shell::q('IFS= read -r MYSQL_PWD; export MYSQL_PWD; '.$cmd);
	}

	/** run a mysql query on the source with the app's credentials */
	public function dbQuery(array $db, $sql) {
		$cmd = 'mysql -N -B -h '.Shell::q($db['host']).' -P '.intval($db['port']).' -u '.Shell::q($db['user']).' -e '.Shell::q($sql).' '.Shell::q($db['name']);
		return $this->exec(self::withDbPassword($cmd), $db['pass']."\n");
	}

	public function readFile($file) {
		list($code, $out) = $this->exec('cat '.Shell::q($file).' 2>/dev/null');
		return $code === 0 ? implode("\n", $out) : null;
	}

	public function exists($file) {
		list($code) = $this->exec('test -e '.Shell::q($file));
		return $code === 0;
	}

	public function hasCommand($bin) {
		list($code) = $this->exec('command -v '.Shell::q($bin).' >/dev/null');
		return $code === 0;
	}

	/** "8.2" of the php CLI on the source, '' if none */
	public function phpVersion() {
		list($code, $out) = $this->exec('php -r '.Shell::q('echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'));
		return ($code === 0 && isset($out[0]) && preg_match('/^\d+\.\d+$/', trim($out[0]))) ? trim($out[0]) : '';
	}

	/**
	 * Run PHP code on the source and return its JSON output decoded.
	 * Used to read PHP config files (Nextcloud config.php) exactly as PHP sees them.
	 */
	public function phpJson($code) {
		list($rc, $out) = $this->exec('php -r '.Shell::q($code));
		if($rc !== 0) return null;
		$data = json_decode(implode("\n", $out), true);
		return is_array($data) ? $data : null;
	}

	/** size in bytes */
	public function size($path) {
		list($code, $out) = $this->exec('du -sb '.Shell::q($path).' 2>/dev/null | cut -f1');
		return ($code === 0 && isset($out[0])) ? (int)trim($out[0]) : 0;
	}

	public function checkConnection() {
		list($code, $out) = $this->exec('echo ok');
		if($code !== 0 || trim(end($out)) !== 'ok') {
			throw new MigrateError('SSH-Verbindung zu '.$this->user.'@'.$this->host.':'.$this->port." fehlgeschlagen.\n"
				.implode("\n", $out)."\nTipp: SSH-Key einrichten (ssh-copy-id -p ".$this->port.' '.$this->user.'@'.$this->host.').');
		}
		foreach(array('rsync', 'mysqldump') as $bin) {
			if(!$this->hasCommand($bin)) throw new MigrateError($bin.' fehlt auf dem Quellserver (apt install '.($bin == 'mysqldump' ? 'mariadb-client' : $bin).').');
		}
		if(!$this->exists($this->path)) throw new MigrateError('Pfad '.$this->path.' existiert auf dem Quellserver nicht.');
	}
}
