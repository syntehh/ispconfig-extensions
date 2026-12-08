<?php
/**
 * ISPConfig extension "deploy": panel side functions (used by the pages, the
 * AJAX endpoint and the token API).
 */

require_once __DIR__.'/deploy_common.inc.php';
require_once __DIR__.'/deploy_archive.inc.php';
require_once __DIR__.'/deploy_detect.inc.php';

class deploy_panel_error extends Exception {}

class deploy_panel {

	/* ---------------- translation ---------------- */

	private static $lang = null;

	/** German text is the key; en.lng maps it to English */
	public static function t($text, $repl = array()) {
		if(self::$lang === null) {
			self::$lang = array();
			$l = isset($_SESSION['s']['language']) ? $_SESSION['s']['language'] : 'de';
			if($l !== 'de' && preg_match('/^[a-z]{2}$/', $l)) {
				$f = __DIR__.'/lang/'.$l.'.lng';
				if(!is_file($f)) $f = __DIR__.'/lang/en.lng';
				$wb = array();
				include $f;
				self::$lang = $wb;
			}
		}
		$s = isset(self::$lang[$text]) && self::$lang[$text] !== '' ? self::$lang[$text] : $text;
		return $repl ? strtr($s, $repl) : $s;
	}

	public static function lang_table() {
		self::t('');
		return self::$lang;
	}

	/* ---------------- sites and settings ---------------- */

	public static function settings($server_id) {
		global $app;
		$row = $app->db->queryOneRecord("SELECT * FROM deploy_server WHERE server_id = ?", $server_id);
		$s = deploy_common::settings($row);
		$s['enabled'] = $row ? $row['enabled'] : 'y';
		$s['runner_seen'] = $row ? (int)$row['runner_seen'] : 0;
		$s['runner_info'] = $row ? $row['runner_info'] : '';
		return $s;
	}

	public static function default_site_row($domain_id, $server_id) {
		return array(
			'domain_id' => $domain_id, 'server_id' => $server_id, 'profile' => '',
			'persistent' => "error\nstats", 'hook_build' => '', 'hook_before' => '', 'hook_after' => '', 'hook_finally' => '',
			'keep_releases' => 0, 'snapshot' => 'y', 'default_mode' => 'replace', 'subdir' => '', 'rollback_after_hooks' => 'n',
			'git_url' => '', 'git_branch' => 'main', 'git_poll' => 'n', 'git_last_sha' => '', 'git_last_check' => 0, 'git_check_error' => '',
			'git_public_key' => '', 'webhook_secret' => '', 'api_token_hash' => null, 'api_token_hint' => '', 'api_token_created' => 0, 'api_token_used' => 0,
			'active_release_id' => 0, 'updated' => 0,
		);
	}

	/** website + deploy settings; creates the settings row on first use */
	public static function site($domain_id) {
		global $app;
		$w = $app->db->queryOneRecord("SELECT domain_id, domain, server_id, type, system_user, system_group, document_root, server_php_id, active, `ssl`, sys_userid, sys_groupid, hd_quota, directive_snippets_id FROM web_domain WHERE domain_id = ?", (int)$domain_id);
		if(!$w || $w['type'] !== 'vhost') throw new deploy_panel_error(self::t('Website nicht gefunden.'));
		$cfg = $app->db->queryOneRecord("SELECT * FROM deploy_site WHERE domain_id = ?", $w['domain_id']);
		if(!$cfg) {
			$d = self::default_site_row($w['domain_id'], $w['server_id']);
			$app->db->query("INSERT IGNORE INTO deploy_site (domain_id, server_id, persistent, updated) VALUES (?, ?, ?, ?)", $d['domain_id'], $d['server_id'], $d['persistent'], time());
			$cfg = $app->db->queryOneRecord("SELECT * FROM deploy_site WHERE domain_id = ?", $w['domain_id']);
		}
		$w['cfg'] = $cfg;
		$w['php_version'] = self::site_php_version($w);
		return $w;
	}

	/** PHP version of the site as far as the panel knows it (for the preview) */
	public static function site_php_version($w) {
		global $app;
		if((int)$w['server_php_id'] > 0) {
			$sp = $app->db->queryOneRecord("SELECT name, php_cli_binary, php_fpm_init_script FROM server_php WHERE server_php_id = ?", $w['server_php_id']);
			if($sp) {
				foreach(array($sp['php_cli_binary'], $sp['php_fpm_init_script'], $sp['name']) as $s) {
					if(preg_match('/(\d+\.\d+)/', (string)$s, $m)) return $m[1].'.0';
				}
			}
			return '';
		}
		// default PHP of the server: in a standard setup the same version as the panel's PHP
		return PHP_VERSION;
	}

	/* ---------------- uploads ---------------- */

	public static function upload_dir($upload_id) {
		if(!preg_match('/^[a-f0-9]{32}$/', $upload_id)) throw new deploy_panel_error('Ungültige Upload-ID.');
		return deploy_common::SPOOL.'/uploads/'.$upload_id;
	}

	public static function chunk_size($settings) {
		$cs = max(1, (int)$settings['chunk_size_mb']) * 1048576;
		// below post_max_size of the panel's PHP, with some room for headers
		$pm = self::ini_bytes(ini_get('post_max_size'));
		if($pm > 0) $cs = min($cs, max(262144, $pm - 65536));
		return $cs;
	}

	public static function ini_bytes($v) {
		$v = trim((string)$v);
		if($v === '' || $v === '0') return 0;
		$n = (float)$v;
		switch(strtolower(substr($v, -1))) {
			case 'g': $n *= 1024;
			case 'm': $n *= 1024;
			case 'k': $n *= 1024;
		}
		return (int)$n;
	}

	public static function upload_start($site, $filename, $size, $origin, $user, $resume_id = '', $sha256 = '') {
		global $app;
		$settings = self::settings($site['server_id']);
		$filename = basename(str_replace('\\', '/', (string)$filename));
		$filename = preg_replace('/[\x00-\x1f\x7f]/', '', $filename);
		if($filename === '' || !preg_match('/\.(zip|tar\.gz|tgz)$/i', $filename)) throw new deploy_panel_error(self::t('Nur .zip, .tar.gz und .tgz sind erlaubt.'));
		$size = (int)$size;
		if($size <= 0) throw new deploy_panel_error(self::t('Die Datei ist leer.'));
		if($size > $settings['max_upload_mb'] * 1048576) throw new deploy_panel_error(self::t('Die Datei ist größer als {max} MB.', array('{max}' => $settings['max_upload_mb'])));
		if($sha256 !== '' && !preg_match('/^[a-f0-9]{64}$/', $sha256)) throw new deploy_panel_error('Ungültige SHA-256-Prüfsumme.');
		if($resume_id !== '' && preg_match('/^[a-f0-9]{32}$/', $resume_id)) {
			$up = $app->db->queryOneRecord("SELECT * FROM deploy_upload WHERE upload_id = ?", $resume_id);
			if($up && (int)$up['domain_id'] === (int)$site['domain_id'] && $up['status'] === 'uploading' && (int)$up['size'] === $size && $up['filename'] === $filename && is_dir(self::upload_dir($resume_id))) {
				return array('upload_id' => $resume_id, 'chunk_size' => (int)$up['chunk_size'], 'chunks' => (int)$up['chunks'], 'received' => self::received_chunks($resume_id, (int)$up['chunks']));
			}
		}
		// free space for the upload (and the copy while unpacking)
		$free = @disk_free_space(deploy_common::SPOOL);
		if($free !== false && $free < $size * 1.2) throw new deploy_panel_error(self::t('Nicht genug Plattenplatz für den Upload.'));
		$chunk = self::chunk_size($settings);
		$chunks = (int)ceil($size / $chunk);
		$id = bin2hex(random_bytes(16));
		$dir = self::upload_dir($id);
		if(!@mkdir($dir, 0700)) throw new deploy_panel_error(self::t('Upload-Verzeichnis kann nicht angelegt werden (Runner schon gelaufen?).'));
		$app->db->query("INSERT INTO deploy_upload (upload_id, domain_id, server_id, filename, size, sha256, chunk_size, chunks, status, origin, created_by, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'uploading', ?, ?, ?, ?)",
			$id, $site['domain_id'], $site['server_id'], mb_substr($filename, 0, 250), $size, $sha256, $chunk, $chunks, $origin, $user, time(), time());
		return array('upload_id' => $id, 'chunk_size' => $chunk, 'chunks' => $chunks, 'received' => array());
	}

	public static function received_chunks($upload_id, $chunks) {
		$dir = self::upload_dir($upload_id);
		$r = array();
		for($i = 0; $i < $chunks; $i++) if(is_file($dir.'/c'.$i)) $r[] = $i;
		return $r;
	}

	private static function get_upload($site, $upload_id) {
		global $app;
		$up = $app->db->queryOneRecord("SELECT * FROM deploy_upload WHERE upload_id = ?", (string)$upload_id);
		if(!$up || (int)$up['domain_id'] !== (int)$site['domain_id']) throw new deploy_panel_error(self::t('Upload nicht gefunden.'));
		return $up;
	}

	/** store one chunk from php://input; $sha = sha256 of the chunk (optional) */
	public static function upload_chunk($site, $upload_id, $index, $sha = '') {
		global $app;
		$up = self::get_upload($site, $upload_id);
		if($up['status'] !== 'uploading') throw new deploy_panel_error(self::t('Upload ist bereits abgeschlossen.'));
		$index = (int)$index;
		$chunks = (int)$up['chunks'];
		if($index < 0 || $index >= $chunks) throw new deploy_panel_error('Ungültiger Index.');
		$expect = ($index < $chunks - 1) ? (int)$up['chunk_size'] : (int)$up['size'] - ($chunks - 1) * (int)$up['chunk_size'];
		$dir = self::upload_dir($upload_id);
		$part = $dir.'/c'.$index.'.part'.bin2hex(random_bytes(4));
		$in = fopen('php://input', 'rb');
		$out = fopen($part, 'xb');
		if(!$in || !$out) throw new deploy_panel_error('Chunk kann nicht gespeichert werden.');
		$n = 0;
		$ctx = hash_init('sha256');
		while(!feof($in)) {
			$buf = fread($in, 262144);
			if($buf === false) break;
			$n += strlen($buf);
			if($n > $expect) { fclose($out); @unlink($part); throw new deploy_panel_error('Chunk ist zu groß.'); }
			hash_update($ctx, $buf);
			if(fwrite($out, $buf) !== strlen($buf)) { fclose($out); @unlink($part); throw new deploy_panel_error(self::t('Schreibfehler (Platte voll?).')); }
		}
		fclose($out);
		if($n !== $expect) { @unlink($part); throw new deploy_panel_error(self::t('Chunk unvollständig ({n} von {e} Bytes).', array('{n}' => $n, '{e}' => $expect))); }
		$digest = hash_final($ctx);
		if($sha !== '' && !hash_equals($digest, strtolower($sha))) { @unlink($part); throw new deploy_panel_error(self::t('Prüfsumme des Chunks stimmt nicht.')); }
		rename($part, $dir.'/c'.$index);
		$app->db->query("UPDATE deploy_upload SET updated = ? WHERE upload_id = ?", time(), $upload_id);
		return array('index' => $index, 'received' => count(self::received_chunks($upload_id, $chunks)), 'chunks' => $chunks);
	}

	public static function upload_finish($site, $upload_id, $sha256 = '') {
		global $app;
		$up = self::get_upload($site, $upload_id);
		if($up['status'] === 'complete') return self::upload_info($up);
		if($up['status'] !== 'uploading') throw new deploy_panel_error(self::t('Upload ist nicht mehr verfügbar.'));
		$dir = self::upload_dir($upload_id);
		$chunks = (int)$up['chunks'];
		$missing = array_diff(range(0, $chunks - 1), self::received_chunks($upload_id, $chunks));
		if($missing) throw new deploy_panel_error(self::t('Es fehlen noch {n} Teile.', array('{n}' => count($missing))));
		$data = $dir.'/data';
		@unlink($data);
		$out = fopen($data, 'xb');
		$ctx = hash_init('sha256');
		for($i = 0; $i < $chunks; $i++) {
			$in = fopen($dir.'/c'.$i, 'rb');
			while(!feof($in)) {
				$buf = fread($in, 1048576);
				if($buf === false || $buf === '') break;
				hash_update($ctx, $buf);
				if(fwrite($out, $buf) !== strlen($buf)) { fclose($in); fclose($out); @unlink($data); throw new deploy_panel_error(self::t('Schreibfehler (Platte voll?).')); }
			}
			fclose($in);
		}
		fclose($out);
		clearstatcache();
		if(filesize($data) !== (int)$up['size']) { @unlink($data); throw new deploy_panel_error('Größe stimmt nicht.'); }
		$digest = hash_final($ctx);
		$want = $sha256 !== '' ? strtolower($sha256) : $up['sha256'];
		if($want !== '' && !hash_equals($want, $digest)) { @unlink($data); throw new deploy_panel_error(self::t('SHA-256-Prüfsumme stimmt nicht.')); }
		for($i = 0; $i < $chunks; $i++) @unlink($dir.'/c'.$i);
		if(deploy_archive::detect_type($data) === false) {
			$app->db->query("UPDATE deploy_upload SET status = 'failed', updated = ? WHERE upload_id = ?", time(), $upload_id);
			throw new deploy_panel_error(self::t('Die Datei ist kein ZIP- oder tar.gz-Archiv.'));
		}
		$app->db->query("UPDATE deploy_upload SET status = 'complete', sha256 = ?, updated = ? WHERE upload_id = ?", $digest, time(), $upload_id);
		$up['status'] = 'complete'; $up['sha256'] = $digest;
		return self::upload_info($up);
	}

	private static function upload_info($up) {
		return array('upload_id' => $up['upload_id'], 'filename' => $up['filename'], 'size' => (int)$up['size'], 'sha256' => $up['sha256'], 'status' => $up['status']);
	}

	public static function upload_path($site, $upload_id) {
		$up = self::get_upload($site, $upload_id);
		if($up['status'] !== 'complete') throw new deploy_panel_error(self::t('Upload ist nicht vollständig.'));
		return array(self::upload_dir($upload_id).'/data', $up['filename']);
	}

	/* ---------------- inbox ---------------- */

	public static function inbox_files() {
		$dir = deploy_common::SPOOL.'/inbox';
		$out = array();
		foreach((array)@scandir($dir) as $f) {
			if($f === '' || $f[0] === '.' || !preg_match('/\.(zip|tar\.gz|tgz)$/i', $f)) continue;
			$p = $dir.'/'.$f;
			if(is_link($p) || !is_file($p)) continue;
			$out[] = array('name' => $f, 'size' => filesize($p), 'mtime' => filemtime($p), 'readable' => is_readable($p));
		}
		usort($out, function($a, $b) { return $b['mtime'] - $a['mtime']; });
		return $out;
	}

	public static function inbox_path($name) {
		$f = basename((string)$name);
		if($f === '' || $f[0] === '.' || !preg_match('/\.(zip|tar\.gz|tgz)$/i', $f)) throw new deploy_panel_error(self::t('Ungültige Inbox-Datei.'));
		$p = deploy_common::SPOOL.'/inbox/'.$f;
		if(is_link($p) || !is_file($p)) throw new deploy_panel_error(self::t('Inbox-Datei nicht gefunden.'));
		if(!is_readable($p)) throw new deploy_panel_error(self::t('Inbox-Datei ist für das Panel nicht lesbar (Rechte: chgrp ispconfig, chmod 640).'));
		return $p;
	}

	/* ---------------- preview ---------------- */

	public static function preview($site, $path, $name) {
		$settings = self::settings($site['server_id']);
		$scan = deploy_archive::scan($path, deploy_common::archive_limits($settings));
		$out = array(
			'name' => $name, 'type' => $scan['type'], 'packed_size' => $scan['packed_size'], 'files' => $scan['files'], 'dirs' => $scan['dirs'],
			'total_size' => $scan['total_size'], 'errors' => $scan['errors'], 'warnings' => $scan['warnings'],
			'top' => array_slice($scan['top'], 0, 50), 'strip_candidate' => $scan['strip_candidate'], 'sample' => array_slice($scan['sample'], 0, 200),
			'largest' => $scan['largest'],
		);
		if(empty($scan['errors'])) {
			$views = array();
			foreach(array_unique(array('', $scan['strip_candidate'])) as $root) {
				$v = deploy_archive::view($scan, $root);
				$det = deploy_detect::detect($v['paths'], $v['probes'], $scan['has_php'], $site['php_version']);
				$views[$root === '' ? '_root' : $root] = array('detect' => $det, 'sql' => $v['sql']);
			}
			$out['views'] = $views;
		}
		return $out;
	}

	/* ---------------- jobs ---------------- */

	public static function create_job($site, $type, $source, $options, $user, $trigger = 'panel', $label = '') {
		global $app;
		if(!in_array($type, deploy_common::job_types(), true)) throw new deploy_panel_error('Ungültiger Job-Typ.');
		$settings = self::settings($site['server_id']);
		if($settings['enabled'] !== 'y') throw new deploy_panel_error(self::t('Deployment ist auf diesem Server deaktiviert.'));
		if(in_array($type, array('deploy', 'rollback'))) {
			$busy = $app->db->queryOneRecord("SELECT job_id, status FROM deploy_job WHERE domain_id = ? AND type IN ('deploy','rollback') AND status IN ('queued','running') ORDER BY job_id LIMIT 1", $site['domain_id']);
			if($busy && $trigger !== 'api' && $trigger !== 'webhook') throw new deploy_panel_error(self::t('Für diese Website läuft bereits Job #{id}.', array('{id}' => $busy['job_id'])));
		}
		$app->db->query("INSERT INTO deploy_job (domain_id, server_id, type, source, label, status, options, created_by, trigger_type, created) VALUES (?, ?, ?, ?, ?, 'queued', ?, ?, ?, ?)",
			$site['domain_id'], $site['server_id'], $type, $source, mb_substr((string)$label, 0, 250), json_encode($options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), mb_substr((string)$user, 0, 64), $trigger, time());
		return (int)$app->db->insertID();
	}

	public static function job($job_id, $domain_id = 0, $offset = 0) {
		global $app;
		$j = $app->db->queryOneRecord("SELECT job_id, domain_id, type, source, label, status, phase, progress, result, release_id, created_by, trigger_type, created, started, finished, LENGTH(log) AS log_len FROM deploy_job WHERE job_id = ?", (int)$job_id);
		if(!$j || ($domain_id && (int)$j['domain_id'] !== (int)$domain_id)) throw new deploy_panel_error(self::t('Job nicht gefunden.'));
		$offset = max(0, (int)$offset);
		$j['log'] = '';
		if($j['log_len'] > $offset) {
			$r = $app->db->queryOneRecord("SELECT SUBSTRING(log, ?, 400000) AS part FROM deploy_job WHERE job_id = ?", $offset + 1, $j['job_id']);
			$j['log'] = (string)$r['part'];
		}
		$j['log_offset'] = $offset + strlen($j['log']);
		$j['result'] = json_decode((string)$j['result'], true);
		foreach(array('job_id', 'domain_id', 'release_id', 'created', 'started', 'finished', 'log_len') as $k) $j[$k] = (int)$j[$k];
		return $j;
	}

	public static function jobs($domain_id, $limit = 30) {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT job_id, type, source, label, status, phase, progress, release_id, created_by, trigger_type, created, started, finished FROM deploy_job WHERE domain_id = ? ORDER BY job_id DESC LIMIT ".(int)$limit, $domain_id);
		return $rows ?: array();
	}

	public static function releases($domain_id) {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT release_id, job_id, name, source, label, git_sha, mode, root_subdir, target_subdir, files, bytes, created, created_by, active FROM deploy_release WHERE domain_id = ? AND deleted = 0 ORDER BY created DESC, release_id DESC", $domain_id);
		return $rows ?: array();
	}

	public static function databases($domain_id) {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT d.database_id, d.database_name, d.type, d.active, u.database_user FROM web_database d LEFT JOIN web_database_user u ON u.database_user_id = d.database_user_id WHERE d.parent_domain_id = ? ORDER BY d.database_name", $domain_id);
		return $rows ?: array();
	}

	/* ---------------- new database ---------------- */

	/**
	 * Create a database user and a database through the datalog, like the
	 * forms of the core do. Returns database_id, name, user, password.
	 */
	public static function new_database($site, $name, $user_name) {
		global $app;
		$app->uses('getconf,tools_sites');
		$global = $app->getconf->get_global_config('sites');
		$name = strtolower(trim((string)$name));
		$user_name = strtolower(trim((string)$user_name));
		if(!preg_match('/^[a-z0-9_]{1,40}$/', $name)) throw new deploy_panel_error(self::t('Datenbankname: nur a-z, 0-9 und _ erlaubt.'));
		if($user_name === '') $user_name = $name;
		if(!preg_match('/^[a-z0-9_]{1,30}$/', $user_name)) throw new deploy_panel_error(self::t('Datenbank-Benutzer: nur a-z, 0-9 und _ erlaubt.'));
		$ctx = array('parent_domain_id' => $site['domain_id'], 'sys_groupid' => $site['sys_groupid']);
		$db_prefix = $app->tools_sites->replacePrefix($global['dbname_prefix'], $ctx);
		$user_prefix = $app->tools_sites->replacePrefix($global['dbuser_prefix'], $ctx);
		$full_name = substr($db_prefix.$name, 0, 64);
		$full_user = substr($user_prefix.$user_name, 0, 32);
		if($app->db->queryOneRecord("SELECT database_id FROM web_database WHERE database_name = ? AND server_id = ?", $full_name, $site['server_id'])) throw new deploy_panel_error(self::t('Datenbank {n} gibt es schon.', array('{n}' => $full_name)));
		if($app->db->queryOneRecord("SELECT database_user_id FROM web_database_user WHERE database_user = ?", $full_user)) throw new deploy_panel_error(self::t('Datenbank-Benutzer {n} gibt es schon.', array('{n}' => $full_user)));
		$server = $app->db->queryOneRecord("SELECT db_server FROM server WHERE server_id = ?", $site['server_id']);
		if(!$server || (int)$server['db_server'] !== 1) throw new deploy_panel_error(self::t('Auf dem Server der Website läuft kein Datenbankserver.'));
		$password = self::random_password();
		$app->uses('crypt');
		$user_rec = array(
			'sys_userid' => $site['sys_userid'], 'sys_groupid' => $site['sys_groupid'], 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
			'server_id' => 0, 'database_user' => $full_user, 'database_user_prefix' => $user_prefix,
			'database_password' => $app->db->getPasswordHash($password),
			'database_password_sha2' => $app->db->getPasswordHash($password, 'caching_sha2_password'),
			'database_password_postgres' => method_exists($app->crypt, 'postgres_scram_sha_256') ? $app->crypt->postgres_scram_sha_256($password) : '',
			'database_password_mongo' => '',
		);
		$user_id = $app->db->datalogInsert('web_database_user', $user_rec, 'database_user_id');
		if(!$user_id) throw new deploy_panel_error('Datenbank-Benutzer konnte nicht angelegt werden.');
		$db_rec = array(
			'sys_userid' => $site['sys_userid'], 'sys_groupid' => $site['sys_groupid'], 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
			'server_id' => $site['server_id'], 'parent_domain_id' => $site['domain_id'], 'type' => 'mysql',
			'database_name' => $full_name, 'database_name_prefix' => $db_prefix, 'database_quota' => -1, 'quota_exceeded' => 'n',
			'database_user_id' => $user_id, 'database_ro_user_id' => 0, 'database_charset' => 'utf8mb4',
			'remote_access' => 'n', 'remote_ips' => '', 'backup_interval' => 'none', 'backup_copies' => 1, 'active' => 'y',
		);
		$db_id = $app->db->datalogInsert('web_database', $db_rec, 'database_id');
		if(!$db_id) throw new deploy_panel_error('Datenbank konnte nicht angelegt werden.');
		return array('database_id' => (int)$db_id, 'name' => $full_name, 'user' => $full_user, 'password' => $password);
	}

	public static function random_password($len = 24) {
		$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
		$pw = '';
		for($i = 0; $i < $len; $i++) $pw .= $chars[random_int(0, strlen($chars) - 1)];
		return $pw;
	}

	/* ---------------- deploy request (panel and API) ---------------- */

	/**
	 * Validate the options of a deploy and create the job.
	 * $in: source, upload_id|inbox_file, strip, mode, subdir, hooks, label,
	 *      db_action (none|existing|new), db_file, database_id, db_name, db_user, write_config
	 */
	public static function request_deploy($site, $in, $user, $trigger) {
		global $app;
		$cfg = $site['cfg'];
		$source = isset($in['source']) ? (string)$in['source'] : '';
		$o = array();
		if(in_array($source, array('upload', 'url', 'api'), true)) {
			$up = self::get_upload($site, isset($in['upload_id']) ? $in['upload_id'] : '');
			if($up['status'] !== 'complete') throw new deploy_panel_error(self::t('Upload ist nicht vollständig.'));
			$o['upload_id'] = $up['upload_id'];
			$label = $up['filename'];
		} elseif($source === 'inbox') {
			self::inbox_path(isset($in['inbox_file']) ? $in['inbox_file'] : '');
			$o['inbox_file'] = basename($in['inbox_file']);
			$o['inbox_delete'] = !empty($in['inbox_delete']);
			$label = $o['inbox_file'];
		} elseif($source === 'git') {
			if($cfg['git_url'] === '') throw new deploy_panel_error(self::t('Für diese Website ist kein Git-Repository eingetragen.'));
			$label = '';
		} else {
			throw new deploy_panel_error('Ungültige Quelle.');
		}
		$o['strip'] = isset($in['strip']) ? (string)$in['strip'] : 'auto';
		if($o['strip'] !== 'auto' && $o['strip'] !== '' && (strpos($o['strip'], '/') !== false || $o['strip'] === '..')) throw new deploy_panel_error('Ungültige Ordner-Ebene.');
		$o['mode'] = (isset($in['mode']) && $in['mode'] === 'merge') ? 'merge' : (isset($in['mode']) ? 'replace' : $cfg['default_mode']);
		$sub = deploy_common::valid_subdir(isset($in['subdir']) ? $in['subdir'] : $cfg['subdir']);
		if($sub === false) throw new deploy_panel_error(self::t('Ungültiger Zielordner.'));
		$o['subdir'] = $sub;
		$o['hooks'] = !isset($in['hooks']) || (bool)$in['hooks'];
		if(!empty($in['label'])) $label = mb_substr(trim((string)$in['label']), 0, 200);
		$o['label'] = $label;
		$created = null;
		$db_action = isset($in['db_action']) ? (string)$in['db_action'] : 'none';
		if($db_action !== 'none') {
			if(!in_array($db_action, array('existing', 'new'), true)) throw new deploy_panel_error('Ungültige Datenbank-Option.');
			if($source === 'git' && empty($in['db_file'])) throw new deploy_panel_error(self::t('SQL-Datei angeben.'));
			$file = basename((string)(isset($in['db_file']) ? $in['db_file'] : ''));
			if(!preg_match('/\.sql(\.gz)?$/i', $file)) throw new deploy_panel_error(self::t('SQL-Datei angeben.'));
			if($db_action === 'existing') {
				$d = $app->db->queryOneRecord("SELECT database_id, type FROM web_database WHERE database_id = ? AND parent_domain_id = ?", (int)$in['database_id'], $site['domain_id']);
				if(!$d) throw new deploy_panel_error(self::t('Datenbank gehört nicht zu dieser Website.'));
				if($d['type'] !== 'mysql') throw new deploy_panel_error(self::t('Import nur in MySQL/MariaDB-Datenbanken des Systems.'));
				$o['db'] = array('action' => 'existing', 'database_id' => (int)$d['database_id'], 'file' => $file);
			} else {
				$created = self::new_database($site, isset($in['db_name']) ? $in['db_name'] : '', isset($in['db_user']) ? $in['db_user'] : '');
				$o['db'] = array('action' => 'new', 'database_id' => $created['database_id'], 'file' => $file, 'password' => $created['password']);
				$o['write_config'] = !empty($in['write_config']);
			}
		}
		$job_id = self::create_job($site, 'deploy', $source, $o, $user, $trigger, $label);
		$res = array('job_id' => $job_id);
		if($created) $res['database'] = array('name' => $created['name'], 'user' => $created['user'], 'password' => $created['password']);
		return $res;
	}

	/* ---------------- site settings ---------------- */

	public static function save_settings($site, $in) {
		global $app;
		$profiles = deploy_detect::profiles();
		$profile = isset($in['profile']) ? (string)$in['profile'] : '';
		if($profile !== '' && !isset($profiles[$profile])) throw new deploy_panel_error('Ungültiges Profil.');
		list($paths, $errors) = deploy_common::parse_paths(isset($in['persistent']) ? $in['persistent'] : '');
		if($errors) throw new deploy_panel_error(self::t('Persistente Pfade').': '.implode('; ', $errors));
		$sub = deploy_common::valid_subdir(isset($in['subdir']) ? $in['subdir'] : '');
		if($sub === false) throw new deploy_panel_error(self::t('Ungültiger Zielordner.'));
		$keep = (int)(isset($in['keep_releases']) ? $in['keep_releases'] : 0);
		if($keep < 0 || $keep > 50) throw new deploy_panel_error(self::t('Anzahl Releases: 0 bis 50 (0 = Server-Standard).'));
		$hooks = array();
		foreach(deploy_common::PHASES as $p) {
			$h = isset($in['hook_'.$p]) ? str_replace("\r\n", "\n", (string)$in['hook_'.$p]) : '';
			if(strlen($h) > 20000) throw new deploy_panel_error('Hook zu lang.');
			$hooks[$p] = trim($h);
		}
		$app->db->query("UPDATE deploy_site SET profile = ?, persistent = ?, hook_build = ?, hook_before = ?, hook_after = ?, hook_finally = ?, keep_releases = ?, snapshot = ?, default_mode = ?, subdir = ?, rollback_after_hooks = ?, updated = ? WHERE domain_id = ?",
			$profile, implode("\n", $paths), $hooks['build'], $hooks['before'], $hooks['after'], $hooks['finally'], $keep,
			!empty($in['snapshot']) ? 'y' : 'n', (isset($in['default_mode']) && $in['default_mode'] === 'merge') ? 'merge' : 'replace', $sub,
			!empty($in['rollback_after_hooks']) ? 'y' : 'n', time(), $site['domain_id']);
	}

	public static function profile_defaults($key) {
		$p = deploy_detect::profile($key);
		return array(
			'persistent' => implode("\n", array_merge(array('error', 'stats'), $p['persistent'])),
			'hook_build' => $p['hooks']['build'], 'hook_before' => $p['hooks']['before'], 'hook_after' => $p['hooks']['after'], 'hook_finally' => $p['hooks']['finally'],
			'preset' => $p['preset'], 'docroot' => $p['docroot'], 'label' => $p['label'],
		);
	}

	/** web preset snippet (extension webpresets) that matches a profile, if installed */
	public static function preset_snippet($preset) {
		global $app;
		if($preset === '') return null;
		$t = $app->db->queryOneRecord("SHOW TABLES LIKE 'webpresets_snippet'");
		if(!$t) return null;
		$cols = $app->db->queryAllRecords("SHOW COLUMNS FROM webpresets_snippet");
		$names = array();
		foreach($cols as $c) $names[] = $c['Field'];
		$key_col = in_array('preset_key', $names) ? 'preset_key' : (in_array('catalog_key', $names) ? 'catalog_key' : (in_array('key', $names) ? 'key' : ''));
		if($key_col === '' || !in_array('directive_snippets_id', $names)) return null;
		$r = $app->db->queryOneRecord("SELECT w.directive_snippets_id, d.name FROM webpresets_snippet w JOIN directive_snippets d ON d.directive_snippets_id = w.directive_snippets_id WHERE w.`".$key_col."` = ?", $preset);
		return $r ?: null;
	}

	public static function save_git($site, $in) {
		global $app;
		$url = trim((string)(isset($in['git_url']) ? $in['git_url'] : ''));
		$branch = trim((string)(isset($in['git_branch']) ? $in['git_branch'] : 'main'));
		if($url !== '' && !self::valid_git_url($url)) throw new deploy_panel_error(self::t('Git-URL: erlaubt sind https://…, ssh://… und git@host:pfad.'));
		if($branch === '' ) $branch = 'main';
		if(!preg_match('#^[A-Za-z0-9._/\-]{1,200}$#', $branch) || $branch[0] === '-' || strpos($branch, '..') !== false) throw new deploy_panel_error(self::t('Ungültiger Branch-Name.'));
		$secret = $site['cfg']['webhook_secret'];
		if($secret === '') $secret = bin2hex(random_bytes(24));
		$changed = ($url !== $site['cfg']['git_url'] || $branch !== $site['cfg']['git_branch']);
		$app->db->query("UPDATE deploy_site SET git_url = ?, git_branch = ?, git_poll = ?, webhook_secret = ?, git_last_sha = IF(?, '', git_last_sha), git_check_error = '', updated = ? WHERE domain_id = ?",
			$url, $branch, !empty($in['git_poll']) ? 'y' : 'n', $secret, $changed ? 1 : 0, time(), $site['domain_id']);
	}

	public static function valid_git_url($url) {
		$url = trim((string)$url);
		if($url === '' || strlen($url) > 500 || $url[0] === '-' || preg_match('/[\s\x00-\x1f]/', $url)) return false;
		if(preg_match('#^https://[^/\s]+/.+#i', $url)) return true;
		if(preg_match('#^ssh://[^/\s]+/.+#i', $url)) return true;
		if(preg_match('#^[A-Za-z0-9._\-]+@[A-Za-z0-9.\-]+:[A-Za-z0-9._~/\-]+$#', $url)) return true;
		return false;
	}

	/* ---------------- API token ---------------- */

	public static function token_create($site) {
		global $app;
		$token = deploy_common::new_token();
		$app->db->query("UPDATE deploy_site SET api_token_hash = ?, api_token_hint = ?, api_token_created = ?, api_token_used = 0 WHERE domain_id = ?",
			deploy_common::token_hash($token), substr($token, 0, 9).'…'.substr($token, -4), time(), $site['domain_id']);
		return $token;
	}

	public static function token_revoke($site) {
		global $app;
		$app->db->query("UPDATE deploy_site SET api_token_hash = NULL, api_token_hint = '', api_token_created = 0 WHERE domain_id = ?", $site['domain_id']);
	}

	public static function site_by_token($token) {
		global $app;
		if(!preg_match('/^ispd_[a-f0-9]{64}$/', (string)$token)) return null;
		$r = $app->db->queryOneRecord("SELECT domain_id FROM deploy_site WHERE api_token_hash = ?", deploy_common::token_hash($token));
		if(!$r) return null;
		$app->db->query("UPDATE deploy_site SET api_token_used = ? WHERE domain_id = ?", time(), $r['domain_id']);
		return self::site($r['domain_id']);
	}
}
