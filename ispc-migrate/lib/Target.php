<?php
/*
 * ispc-migrate - local side (the ISPConfig server this tool runs on)
 *
 * Everything inside the website is read and written as the website user (sudo),
 * never as root, and database work uses the website's own DB user.
 */

final class Target {

	/** @var array web_domain record from the API */
	public $site;
	/** @var string php CLI binary matching the site's PHP version */
	public $php = '/usr/bin/php';
	/** @var array name, user, pass of the website database (may be empty) */
	public $db = array();

	public function __construct(array $site, $php_cli, array $db = array()) {
		$this->site = $site;
		if($php_cli !== '' && is_executable($php_cli)) $this->php = $php_cli;
		$this->db = $db;
	}

	public function docroot()    { return rtrim($this->site['document_root'], '/'); }
	public function webDir()     { return $this->docroot().'/web'; }
	public function privateDir() { return $this->docroot().'/private'; }
	public function user()       { return $this->site['system_user']; }
	public function group()      { return $this->site['system_group']; }
	public function domain()     { return $this->site['domain']; }

	/** command line that runs $cmd as the website user, optionally in $cwd */
	public function asUser($cmd, $cwd = null) {
		if($cwd !== null) $cmd = 'cd '.Shell::q($cwd).' && '.$cmd;
		return 'sudo -n -H -u '.Shell::q($this->user()).' bash -c '.Shell::q($cmd);
	}

	public function runAsUser($cmd, $cwd = null, $stdin = null) {
		return Shell::run($this->asUser($cmd, $cwd), false, array(), $stdin);
	}

	public function mustRunAsUser($cmd, $what, $cwd = null, $stdin = null) {
		return Shell::mustRun($this->asUser($cmd, $cwd), $what, false, array(), $stdin);
	}

	/** php CLI of the site as the site user */
	public function php($args, $cwd = null, $ini = '') {
		return $this->asUser(Shell::q($this->php).($ini !== '' ? ' '.$ini : '').' '.$args, $cwd);
	}

	/** read a file inside the site as the website user (symlinks can't lead to root-only files) */
	public function readFile($path) {
		list($code, $out) = $this->runAsUser('cat -- '.Shell::q($path).' 2>/dev/null');
		return $code === 0 ? implode("\n", $out)."\n" : null;
	}

	public function fileExists($path) {
		list($code) = $this->runAsUser('test -f '.Shell::q($path));
		return $code === 0;
	}

	/** write a file as the website user; the content goes over stdin (no temp file, no process list) */
	public function writeFile($path, $content, $mode = '0640') {
		$this->mustRunAsUser('umask 077 && cat > '.Shell::q($path).' && chmod '.$mode.' '.Shell::q($path), 'Schreiben von '.$path, null, $content);
	}

	/**
	 * Run SQL in the website database as its own DB user.
	 * @return string[] result rows (tab separated)
	 */
	public function sql($sql) {
		if(empty($this->db['name'])) throw new MigrateError('Keine Datenbank für diese Website.');
		return Shell::mustRun('mysql -h localhost -N -B -u "$DB_USER" -D "$DB_NAME"', 'SQL auf '.$this->db['name'], false,
			array('MYSQL_PWD' => $this->db['pass'], 'DB_USER' => $this->db['user'], 'DB_NAME' => $this->db['name']), $sql);
	}

	/**
	 * A directory inside the site that root is about to write into (rsync, chmod):
	 * must be a real directory below the document root, not a symlink planted by the site user.
	 */
	public function assertOwnDir($dir) {
		$real = realpath($dir);
		if(is_link($dir) || $real === false || $real !== rtrim($dir, '/') || strpos($real.'/', $this->docroot().'/') !== 0) {
			throw new MigrateError($dir.' ist kein echtes Verzeichnis der Website (Symlink?) – abgebrochen.');
		}
	}
}
