<?php
/*
 * ispc-migrate - base class of the app adapters
 */

abstract class Adapter {

	/** @var array command line options */
	protected $opt;

	public function __construct(array $opt) {
		$this->opt = $opt;
	}

	abstract public function name();

	/**
	 * Inspect the source and return everything later steps need.
	 * Must contain 'db' => null | array(host, port, name, user, pass) and 'version'.
	 * Throws MigrateError when the path does not contain this app.
	 */
	abstract public function detect(Source $src);

	/** sub folder of web/ that becomes the document root ('' = web/ itself) */
	public function webFolder(array $info) { return ''; }

	public function phpIni(array $info) { return ''; }

	public function nginxDirectives(array $info) { return ''; }

	public function apacheDirectives(array $info) { return ''; }

	/**
	 * Key of the prepared configuration of the webpresets extension for this app ('' = none).
	 * When that snippet exists, the website gets it instead of nginxDirectives(), so the
	 * migrated site follows the maintained catalog like sites of the app installer.
	 */
	public function webpresetKey(array $info) { return ''; }

	/** the prepared snippet sets the document root sub folder itself (##subroot ...##) */
	public function webpresetSetsWebFolder(array $info) { return false; }

	/** rsync excludes for the app directory (relative to it, rsync syntax) */
	public function excludes(array $info) { return array(); }

	/**
	 * Additional directories to transfer, e.g. a data directory outside the app.
	 * @return array list of array('src' => absolute source path, 'dst' => absolute target path, 'excludes' => array)
	 */
	public function extraSyncs(array $info, Target $t) { return array(); }

	/**
	 * ISPConfig's own error pages (web/error/). Only possible when the app does not live
	 * directly in web/: there they would be extra files inside the app (Nextcloud's
	 * integrity check reports them as EXTRA_FILE).
	 */
	public function errorDocs(array $info) { return true; }

	/** wants a Redis instance (e.g. because the source uses Redis) */
	public function wantsRedis(array $info) { return false; }

	/** may remember state in $info for sourceMaintenanceOff() and configure() */
	public function sourceMaintenanceOn(Source $src, array &$info) {}

	public function sourceMaintenanceOff(Source $src, array $info) {}

	/**
	 * Configuration files of the app (rsync patterns relative to the app root) that the
	 * tool writes itself. rsync never copies them, so the copy never runs with the source's
	 * paths, database or Redis, not even for the duration of a sync. Their content comes
	 * from the source (read in detect()) and is written by configureDatabase()/configure().
	 */
	public function managedFiles(array $info) { return array(); }

	/**
	 * Before every sync: write the managed configuration files from the source's content
	 * with the target's database (and, where it applies, paths, Redis and maintenance on),
	 * so the copy can never use the source database or paths while files are transferred.
	 */
	public function configureDatabase(Target $t, array $info, array $ctx) {}

	/** warnings shown after the analysis */
	public function warnings(array $info) { return array(); }

	/**
	 * Adapt the copied app to the new environment.
	 * $ctx: url, scheme, db_name, db_user, db_pass, redis (null | instance_id, password, socket_path), old_host
	 */
	abstract public function configure(Target $t, array $info, array $ctx);

	/**
	 * The site URL changed after the migration (e.g. https after Let's Encrypt).
	 */
	public function switchUrl(Target $t, $old_url, array $ctx) {}

	/**
	 * Cron jobs for ISPConfig.
	 * @return array list of array('min','hour','mday','month','wday','command')
	 */
	public function crons(Target $t, array $info) { return array(); }

	/** text printed at the end (manual follow-ups) */
	public function notes(Target $t, array $info, array $ctx) { return array(); }

	/* ---------------------------------------------------------------- */

	/**
	 * Command line that runs $cmd on the source in the app directory as the owner
	 * of that directory (so caches written by the app keep the right owner).
	 */
	protected function srcAsOwner(Source $src, $cmd) {
		$p = Shell::q($src->path);
		return 'cd '.$p.' && OWNER=$(stat -c %U '.$p.') && '
			.'if [ "$(id -u)" = 0 ] && [ "$OWNER" != root ]; then runuser -u "$OWNER" -- bash -c '.Shell::q('cd '.Shell::q($src->path).' && '.$cmd).'; '
			.'else bash -c '.Shell::q($cmd).'; fi';
	}

	/**
	 * The parameters of /etc/nginx/fastcgi_params as directives. ISPConfig 3.3.3 and newer
	 * refuse "include" in the nginx directives of a website, so a PHP location of an
	 * adapter can't include that file like the ISPConfig template does.
	 */
	protected static function fastcgiParams($indent = '') {
		$params = array(
			'QUERY_STRING $query_string', 'REQUEST_METHOD $request_method', 'CONTENT_TYPE $content_type',
			'CONTENT_LENGTH $content_length', 'SCRIPT_NAME $fastcgi_script_name', 'REQUEST_URI $request_uri',
			'DOCUMENT_URI $document_uri', 'DOCUMENT_ROOT $document_root', 'SERVER_PROTOCOL $server_protocol',
			'REQUEST_SCHEME $scheme', 'HTTPS $https if_not_empty', 'GATEWAY_INTERFACE CGI/1.1',
			'SERVER_SOFTWARE nginx/$nginx_version', 'REMOTE_ADDR $remote_addr', 'REMOTE_PORT $remote_port',
			'REMOTE_USER $remote_user', 'SERVER_ADDR $server_addr', 'SERVER_PORT $server_port',
			'SERVER_NAME $server_name', 'REDIRECT_STATUS 200',
		);
		$lines = array();
		foreach($params as $p) $lines[] = $indent.'fastcgi_param '.$p.';';
		return implode("\n", $lines);
	}

	protected static function parseDbUrl($url) {
		$p = parse_url($url);
		if(!is_array($p) || empty($p['host'])) return null;
		return array(
			'host' => $p['host'],
			'port' => isset($p['port']) ? (int)$p['port'] : 3306,
			'name' => isset($p['path']) ? rawurldecode(ltrim($p['path'], '/')) : '',
			'user' => isset($p['user']) ? rawurldecode($p['user']) : '',
			'pass' => isset($p['pass']) ? rawurldecode($p['pass']) : '',
		);
	}
}
