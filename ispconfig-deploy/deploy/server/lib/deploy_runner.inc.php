<?php
/**
 * ISPConfig extension "deploy": the runner (root).
 *
 * Started every minute by cron, keeps polling the job table for ~55 seconds so
 * that a job starts within a second. Jobs run one after another. root only
 * orchestrates: everything that reads archive content or writes into the
 * website runs as the website user (deploy_exec::run_as).
 */

class deploy_runner {

	const LOG_CAP = 2000000;
	// readable for the website users (/usr/local/ispconfig is not)
	const HELPER = '/usr/local/lib/ispconfig-deploy/deploy_helper.php';

	public $app;
	public $db;
	public $server_id;
	public $settings;
	public $verbose = false;

	private $job = null;
	private $logbuf = '';
	private $logsize = 0;
	private $log_truncated = false;
	private $tail = array();
	private $lastflush = 0;
	private $warnings = array();
	private $after_error_note = '';

	public function __construct($app, $conf) {
		$this->app = $app;
		$this->db = $app->dbmaster;
		$this->server_id = (int)$conf['server_id'];
		$this->load_settings();
	}

	public function load_settings() {
		$row = $this->db->queryOneRecord("SELECT * FROM deploy_server WHERE server_id = ?", $this->server_id);
		if(!$row) {
			$this->db->query("INSERT IGNORE INTO deploy_server (server_id, api_nets) VALUES (?, ?)", $this->server_id, deploy_common::default_settings()['api_nets']);
			$row = $this->db->queryOneRecord("SELECT * FROM deploy_server WHERE server_id = ?", $this->server_id);
		}
		$this->settings = deploy_common::settings($row);
		$this->settings['enabled'] = isset($row['enabled']) ? $row['enabled'] : 'y';
	}

	/* ================================================================== */
	/* main loop                                                          */
	/* ================================================================== */

	public function run_cron($seconds = 55) {
		$this->ensure_base_dirs();
		$lock = fopen(deploy_common::BASE.'/runner.lock', 'c');
		if(!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return; // another runner is active
		$start = time();
		// we hold the lock: jobs still marked as running belong to a runner that died
		$stale = $this->db->queryAllRecords("SELECT job_id FROM deploy_job WHERE server_id = ? AND status = 'running'", $this->server_id);
		foreach($stale as $s) {
			$this->db->query("UPDATE deploy_job SET status = 'failed', finished = ?, phase = 'abgebrochen', log = CONCAT(IFNULL(log,''), ?) WHERE job_id = ?", time(), "\n[Runner wurde unterbrochen, Job abgebrochen]\n", $s['job_id']);
		}
		$this->maintenance();
		$code_stamp = $this->code_stamp();
		while(time() - $start < $seconds) {
			// after an update of the extension, leave the loop: the next cron run starts with the new code
			if($this->code_stamp() !== $code_stamp) break;
			$job = $this->db->queryOneRecord("SELECT * FROM deploy_job WHERE server_id = ? AND status = 'queued' ORDER BY job_id ASC LIMIT 1", $this->server_id);
			if($job) {
				$this->run_job($job);
				continue;
			}
			usleep(800000);
		}
		flock($lock, LOCK_UN);
		fclose($lock);
	}

	private function code_stamp() {
		clearstatcache();
		$m = 0;
		foreach(glob('/usr/local/ispconfig/extensions/deploy/{server,server/lib,lib}/*.php', GLOB_BRACE) as $f) $m = max($m, (int)@filemtime($f));
		return $m;
	}

	public function run_job($job) {
		// claim it (the panel may have cancelled it in the meantime)
		$this->db->query("UPDATE deploy_job SET status = 'running', started = ?, phase = 'start' WHERE job_id = ? AND status = 'queued'", time(), $job['job_id']);
		$check = $this->db->queryOneRecord("SELECT status FROM deploy_job WHERE job_id = ?", $job['job_id']);
		if(!$check || $check['status'] !== 'running') return;
		$this->job = $job;
		$this->job['options_arr'] = json_decode((string)$job['options'], true) ?: array();
		$this->logbuf = ''; $this->logsize = strlen((string)$job['log']); $this->log_truncated = false; $this->tail = array(); $this->warnings = array(); $this->after_error_note = '';
		$this->lastflush = microtime(true);
		$result = array();
		$ok = false;
		try {
			$this->load_settings();
			$type = $job['type'];
			$this->log('Job #'.$job['job_id'].' ('.$type.') gestartet, Runner '.deploy_common::VERSION);
			switch($type) {
				case 'deploy': $result = $this->job_deploy(); break;
				case 'rollback': $result = $this->job_rollback(); break;
				case 'fetch': $result = $this->job_fetch(); break;
				case 'keygen': $result = $this->job_keygen(); break;
				case 'export': $result = $this->job_export(); break;
				default: throw new deploy_job_error('Unbekannter Job-Typ: '.$type);
			}
			$ok = true;
		} catch(Throwable $e) {
			$this->log('FEHLER: '.$e->getMessage());
			if(!($e instanceof deploy_job_error)) $this->log('  in '.basename($e->getFile()).':'.$e->getLine());
			if($this->after_error_note !== '') $this->log($this->after_error_note);
			$result['error'] = $e->getMessage();
		}
		if($this->warnings) $result['warnings'] = array_values(array_unique($this->warnings));
		$this->log($ok ? 'Fertig.' : 'Abgebrochen.');
		$this->flush_log(true);
		// remove secrets from the options
		$opts = $this->job['options_arr'];
		if(isset($opts['db']['password'])) $opts['db']['password'] = '';
		$this->db->query("UPDATE deploy_job SET status = ?, finished = ?, phase = ?, result = ?, options = ? WHERE job_id = ?",
			$ok ? 'success' : 'failed', time(), $ok ? 'fertig' : $this->current_phase_name(), json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), json_encode($opts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $job['job_id']);
		if(!$ok && in_array($job['type'], array('deploy', 'rollback')) && $this->settings['mail_on_failure'] === 'y') {
			$this->mail_failure($job, isset($result['error']) ? $result['error'] : '');
		}
		$this->job = null;
	}

	private $phase_name = '';
	private function phase($name, $progress = '') {
		$this->phase_name = $name;
		$this->db->query("UPDATE deploy_job SET phase = ?, progress = ? WHERE job_id = ?", $name, $progress, $this->job['job_id']);
	}
	private function progress($text) {
		$this->db->query("UPDATE deploy_job SET progress = ? WHERE job_id = ?", $text, $this->job['job_id']);
	}
	private function current_phase_name() {
		return $this->phase_name !== '' ? $this->phase_name : 'start';
	}

	/* ================================================================== */
	/* logging                                                            */
	/* ================================================================== */

	public function log($msg, $raw = false) {
		$line = $raw ? $msg : '['.date('H:i:s').'] '.$msg;
		if($this->verbose) echo $line."\n";
		if($this->job === null) return;
		if($this->logsize + strlen($this->logbuf) + strlen($line) > self::LOG_CAP) {
			if(!$this->log_truncated) {
				$this->log_truncated = true;
				$this->logbuf .= "[… Log gekürzt, die letzten Zeilen folgen am Ende …]\n";
			}
			$this->tail[] = $line;
			if(count($this->tail) > 300) array_shift($this->tail);
		} else {
			$this->logbuf .= $line."\n";
		}
		if(microtime(true) - $this->lastflush > 1) $this->flush_log();
	}

	private function warn($msg) {
		$this->warnings[] = $msg;
		$this->log('Warnung: '.$msg);
	}

	private function flush_log($final = false) {
		if($this->job === null) return;
		$add = $this->logbuf;
		if($final && $this->tail) $add .= implode("\n", $this->tail)."\n";
		if($add !== '') {
			$this->db->query("UPDATE deploy_job SET log = CONCAT(IFNULL(log,''), ?) WHERE job_id = ?", $add, $this->job['job_id']);
			$this->logsize += strlen($this->logbuf);
			$this->logbuf = '';
			if($final) $this->tail = array();
		}
		$this->lastflush = microtime(true);
	}

	/* ================================================================== */
	/* site and directories                                               */
	/* ================================================================== */

	public function ensure_base_dirs() {
		$ispc = posix_getpwnam('ispconfig');
		$ispc_uid = $ispc ? $ispc['uid'] : 0;
		$ispc_gid = $ispc ? $ispc['gid'] : 0;
		$dirs = array(
			array(deploy_common::BASE, 0711, 0, 0),
			array(deploy_common::SITES, 0711, 0, 0),
			array(deploy_common::SPOOL, 0711, 0, 0),
			array(deploy_common::SPOOL.'/uploads', 0700, $ispc_uid, $ispc_gid),
			array(deploy_common::SPOOL.'/exports', 0700, $ispc_uid, $ispc_gid),
			array(deploy_common::SPOOL.'/inbox', 02770, 0, $ispc_gid),
		);
		foreach($dirs as $d) {
			list($path, $mode, $uid, $gid) = $d;
			if(is_link($path)) throw new Exception('Symlink an Stelle von '.$path);
			if(!is_dir($path)) mkdir($path, $mode);
			chown($path, $uid);
			chgrp($path, $gid);
			chmod($path, $mode);
		}
	}

	/** website data from ISPConfig, with uid/gid and paths */
	public function site_info($domain_id) {
		$w = $this->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ?", $domain_id);
		if(!$w) throw new deploy_job_error('Website #'.$domain_id.' existiert nicht (mehr).');
		if($w['type'] !== 'vhost') throw new deploy_job_error('Deployment ist nur für Websites (vhost) möglich.');
		if((int)$w['server_id'] !== $this->server_id) throw new deploy_job_error('Die Website liegt auf einem anderen Server.');
		$pw = posix_getpwnam($w['system_user']);
		$gr = posix_getgrnam($w['system_group']);
		if(!$pw || !$gr) throw new deploy_job_error('Website-Benutzer '.$w['system_user'].' existiert auf dem Server noch nicht.');
		if($pw['uid'] < 1000 || $gr['gid'] < 1000) throw new deploy_job_error('Website-Benutzer mit System-UID wird nicht unterstützt.');
		$docroot = rtrim($w['document_root'], '/');
		if($docroot === '' || !is_dir($docroot.'/web') || is_link($docroot.'/web')) throw new deploy_job_error('web-Ordner der Website fehlt: '.$docroot.'/web');
		$php = '/usr/bin/php';
		$php_name = 'Standard';
		if((int)$w['server_php_id'] > 0) {
			$sp = $this->db->queryOneRecord("SELECT * FROM server_php WHERE server_php_id = ?", $w['server_php_id']);
			if($sp && !empty($sp['php_cli_binary']) && is_executable($sp['php_cli_binary'])) { $php = $sp['php_cli_binary']; $php_name = $sp['name']; }
		}
		$site_row = $this->db->queryOneRecord("SELECT * FROM deploy_site WHERE domain_id = ?", $domain_id);
		if(!$site_row) {
			$this->db->query("INSERT IGNORE INTO deploy_site (domain_id, server_id, persistent, updated) VALUES (?, ?, ?, ?)", $domain_id, $this->server_id, "error\nstats", time());
			$site_row = $this->db->queryOneRecord("SELECT * FROM deploy_site WHERE domain_id = ?", $domain_id);
		}
		$home = is_dir($docroot.'/tmp') ? $docroot.'/tmp' : $docroot;
		return array(
			'domain_id' => (int)$domain_id,
			'domain' => $w['domain'],
			'docroot' => $docroot,
			'web' => $docroot.'/web',
			'user' => array($pw['uid'], $gr['gid'], $home),
			'username' => $w['system_user'],
			'group' => $w['system_group'],
			'hd_quota' => (int)$w['hd_quota'],
			'php' => $php,
			'php_name' => $php_name,
			'ssl' => ($w['ssl'] === 'y'),
			'dir' => deploy_common::site_dir($domain_id),
			'cfg' => $site_row,
		);
	}

	/** SITES/web<ID> (root 0711) with releases/, incoming/, ssh/ owned by the website user */
	private function ensure_site_dirs($site) {
		$dir = $site['dir'];
		if(is_link($dir)) throw new Exception('Symlink an Stelle von '.$dir);
		if(!is_dir($dir)) mkdir($dir, 0711);
		chown($dir, 0); chgrp($dir, 0); chmod($dir, 0711);
		list($uid, $gid) = $site['user'];
		foreach(array('releases', 'incoming', 'ssh') as $sub) {
			$p = $dir.'/'.$sub;
			// the parent belongs to root, so nobody else can put a link here
			if(is_link($p)) unlink($p);
			if(!is_dir($p)) mkdir($p, 0700);
			lchown($p, $uid); lchgrp($p, $gid); chmod($p, 0700);
		}
	}

	/** run the helper as the website user, returns the decoded result */
	private function helper($site, $args, $timeout, $progress = null, $env = array()) {
		$result = null; $error = null;
		$argv = array_merge(array('/usr/bin/php', '-d', 'memory_limit=1024M', '-d', 'display_errors=stderr', self::HELPER), $args);
		list($code, $timed_out) = deploy_exec::run_as($site['user'], $argv, $site['dir'], $env, $timeout, function($line, $stream) use (&$result, &$error, $progress) {
			if($line === null) return;
			if($stream == 1 && strncmp($line, 'R ', 2) === 0) { $result = json_decode(substr($line, 2), true); return; }
			if($stream == 1 && strncmp($line, 'E ', 2) === 0) { $error = substr($line, 2); return; }
			if($stream == 1 && strncmp($line, 'P ', 2) === 0) { if($progress) call_user_func($progress, substr($line, 2)); return; }
			if(trim($line) !== '') $this->log('  '.$line);
		});
		if($timed_out) throw new deploy_job_error('Zeitlimit überschritten ('.$timeout.' s).');
		if($error !== null) throw new deploy_job_error($error);
		if($code !== 0 || !is_array($result)) throw new deploy_job_error('Hilfsprozess fehlgeschlagen (Exit '.$code.').');
		return $result;
	}

	private function user_cmd($site, $argv, $cwd, $timeout, $quiet = false) {
		$out = array();
		list($code, $timed_out) = deploy_exec::run_as($site['user'], $argv, $cwd, array(), $timeout, function($line, $stream) use (&$out, $quiet) {
			if($line === null) return;
			$out[] = $line;
			if(!$quiet && trim($line) !== '') $this->log('  '.$line);
		});
		if($timed_out) throw new deploy_job_error('Zeitlimit überschritten: '.basename($argv[0]));
		return array($code, $out);
	}

	/* ================================================================== */
	/* deploy                                                             */
	/* ================================================================== */

	private function job_deploy() {
		$job = $this->job;
		$o = $job['options_arr'];
		$site = $this->site_info($job['domain_id']);
		$cfg = $site['cfg'];
		$this->ensure_site_dirs($site);
		$this->log('Website '.$site['domain'].' ('.$site['username'].'), PHP: '.$site['php_name'].' ('.$site['php'].')');

		$mode = (isset($o['mode']) && $o['mode'] === 'merge') ? 'merge' : 'replace';
		$subdir = deploy_common::valid_subdir(isset($o['subdir']) ? $o['subdir'] : $cfg['subdir']);
		if($subdir === false) throw new deploy_job_error('Ungültiger Zielordner.');
		$target = $site['web'].($subdir !== '' ? '/'.$subdir : '');
		$run_hooks = !isset($o['hooks']) || $o['hooks'];
		$source = $job['source'];
		$this->log('Quelle: '.$source.', Modus: '.($mode === 'replace' ? 'Ersetzen' : 'Zusammenführen').', Ziel: web/'.$subdir);

		$name = deploy_common::release_name($job['job_id']);
		$rel = $site['dir'].'/releases/'.$name;
		$tree = $rel.'/tree';
		$synced = false;
		$release_id = 0;
		$archive = '';
		$prev = $this->db->queryOneRecord("SELECT * FROM deploy_release WHERE domain_id = ? AND active = 1 AND deleted = 0", $site['domain_id']);
		$git_sha = '';

		try {
			// ---------- get the content ----------
			$this->phase('vorbereiten');
			list($c) = $this->user_cmd($site, array('/bin/mkdir', '-m', '0700', $rel, $tree), $site['dir'], 30);
			if($c !== 0) throw new deploy_job_error('Release-Verzeichnis kann nicht angelegt werden.');
			$root_sub = '';

			if($source === 'git') {
				$this->phase('git');
				$git_sha = $this->git_clone($site, $tree);
				$root = $tree;
				if(!empty($o['label'])) $label = $o['label'];
			} else {
				$archive = $this->take_archive($site, $o);
				$this->phase('prüfen');
				$limits = deploy_common::archive_limits($this->settings);
				$scan = $this->helper($site, array('scan', $archive, json_encode($limits)), $this->settings['timeout_unpack']);
				if(!empty($scan['errors'])) {
					foreach(array_slice($scan['errors'], 0, 10) as $e) $this->log('  '.$e);
					throw new deploy_job_error('Archiv abgewiesen: '.$scan['errors'][0]);
				}
				$this->log('Archiv: '.$scan['files'].' Dateien, entpackt '.deploy_archive::human($scan['total_size']).' (gepackt '.deploy_archive::human($scan['packed_size']).')');
				foreach($scan['warnings'] as $w) $this->log('  '.$w);
				$strip = isset($o['strip']) ? (string)$o['strip'] : 'auto';
				if($strip === 'auto') $strip = $scan['strip_candidate'];
				if($strip !== '' && !in_array($strip, $scan['top'], true)) throw new deploy_job_error('Ordner-Ebene "'.$strip.'" gibt es im Archiv nicht.');
				$root_sub = $strip;
				if($strip !== '') $this->log('Oberste Ordner-Ebene "'.$strip.'" wird entfernt.');

				// space: quota of the website user and disk
				$need = (int)($scan['total_size'] * ($prev ? 1.1 : 2.0)) + 10485760;
				$free_quota = $this->quota_free($site);
				$free_disk = (float)@disk_free_space(deploy_common::SITES);
				if($free_quota !== null) $this->log('Freie Quota: '.deploy_archive::human($free_quota).', benötigt etwa '.deploy_archive::human($need));
				if($free_quota !== null && $free_quota < $need) throw new deploy_job_error('Nicht genug Quota frei: benötigt etwa '.deploy_archive::human($need).', frei '.deploy_archive::human($free_quota).'. Quota erhöhen oder weniger Releases behalten.');
				if($free_disk > 0 && $free_disk < $need) throw new deploy_job_error('Nicht genug Plattenplatz: benötigt etwa '.deploy_archive::human($need).', frei '.deploy_archive::human($free_disk).'.');

				$this->phase('entpacken', '0 von '.$scan['files'].' Dateien');
				$max_bytes = $limits['max_total_size'];
				if($free_quota !== null) $max_bytes = min($max_bytes, max(0, $free_quota));
				$total_files = $scan['files'];
				$stats = $this->helper($site, array('extract', $archive, $tree, json_encode($limits), (string)$max_bytes), $this->settings['timeout_unpack'], function($p) use ($total_files) {
					list($f, $b) = array_map('floatval', explode(' ', $p.' 0'));
					$this->progress((int)$f.' von '.$total_files.' Dateien, '.deploy_archive::human($b));
				});
				$this->log('Entpackt: '.$stats['files'].' Dateien, '.deploy_archive::human($stats['bytes']));
				$root = $tree.($root_sub !== '' ? '/'.$root_sub : '');
				// archive is not needed anymore
				$this->user_cmd($site, array('/bin/rm', '-f', $archive), $site['dir'], 60, true);
				$archive = '';
			}
			if(!is_dir($root)) throw new deploy_job_error('Inhalt fehlt nach dem Entpacken.');

			// ---------- inspect ----------
			$this->phase('analysieren');
			$tinfo = $this->helper($site, array('tree', $root), 600);
			if(!empty($tinfo['bad'])) {
				foreach(array_slice($tinfo['bad'], 0, 10) as $b) $this->log('  '.$b);
				throw new deploy_job_error('Symlinks oder Sonderdateien im Inhalt (z. B. '.$tinfo['bad'][0].'). Diese werden aus Sicherheitsgründen nicht ausgeliefert.');
			}
			$det = deploy_detect::detect($tinfo['paths'], $tinfo['probes'], $tinfo['has_php'], $this->php_version($site));
			$this->log('Erkannt: '.$det['label'].' ('.$det['reason'].'), eingestelltes Profil: '.($cfg['profile'] !== '' ? deploy_detect::profile($cfg['profile'])['label'] : 'keins'));
			foreach($det['warnings'] as $w) $this->warn($w);
			if($source === 'git') $this->helper($site, array('normalize', $root), 600);

			// SQL dump chosen for import: take it out of the tree, it must never become public
			$dump = '';
			$db_opt = isset($o['db']) && is_array($o['db']) ? $o['db'] : array('action' => 'none');
			if($db_opt['action'] !== 'none' && !empty($db_opt['file'])) {
				$f = basename($db_opt['file']);
				if(!preg_match('/^[^\/\0]+\.sql(\.gz)?$/i', $f) || !is_file($root.'/'.$f) || is_link($root.'/'.$f)) throw new deploy_job_error('SQL-Datei '.$f.' fehlt im Inhalt.');
				$dump = $rel.'/import-'.(substr($f, -3) === '.gz' ? 'dump.sql.gz' : 'dump.sql');
				list($c) = $this->user_cmd($site, array('/bin/mv', '-n', '--', $root.'/'.$f, $dump), $site['dir'], 60);
				if($c !== 0) throw new deploy_job_error('SQL-Datei kann nicht verschoben werden.');
				$this->log('SQL-Datei '.$f.' wird importiert und nicht ausgeliefert.');
			}
			foreach($tinfo['sql'] as $f => $s) {
				if($dump === '' || basename($db_opt['file']) !== $f) $this->warn('SQL-Datei '.$f.' im Hauptverzeichnis wird nicht ausgeliefert (geschützt).');
			}

			$hooks = $this->site_hooks($cfg);
			$ctx = array('site' => $site, 'release' => $root, 'target' => $target, 'source' => $source, 'label' => isset($o['label']) ? $o['label'] : '', 'git_sha' => $git_sha);

			// ---------- phase build (in the release) ----------
			if($run_hooks && $hooks['build']) {
				$this->phase('hooks: vorbereiten');
				$this->run_hooks('build', $hooks['build'], $root, $ctx);
				$tinfo2 = $this->helper($site, array('tree', $root), 600);
				if(!empty($tinfo2['bad'])) throw new deploy_job_error('Nach "Vorbereiten" enthält das Release Symlinks: '.$tinfo2['bad'][0]);
			}

			// ---------- release record, dedupe ----------
			$files = isset($tinfo2) ? $tinfo2['files'] : $tinfo['files'];
			$bytes = isset($tinfo2) ? $tinfo2['bytes'] : $tinfo['bytes'];
			$label = isset($label) ? $label : (isset($o['label']) ? $o['label'] : '');
			if($source === 'git' && $label === '') $label = $cfg['git_branch'].'@'.substr($git_sha, 0, 8);
			if($prev && $prev['mode'] !== 'merge') {
				$prev_root = $site['dir'].'/releases/'.$prev['name'].'/tree'.($prev['root_subdir'] !== '' ? '/'.$prev['root_subdir'] : '');
				if(is_dir($prev_root)) {
					$d = $this->helper($site, array('dedupe', $root, $prev_root), 1800);
					if($d['saved'] > 0) $this->log('Gleiche Dateien wie im vorigen Release verlinkt: '.deploy_archive::human($d['saved']).' gespart.');
				}
			}

			// ---------- snapshot of the current state on the first deploy ----------
			if($cfg['snapshot'] === 'y' && (!$prev || $prev['mode'] === 'merge') && is_dir($target)) {
				$this->phase('sichern');
				$this->snapshot($site, $target, $subdir, $job);
			}

			// ---------- new database: wait until the server created it ----------
			if($db_opt['action'] !== 'none' && $dump !== '') {
				$this->phase('datenbank');
				$dbinfo = $this->db_target($site, $db_opt);
			}

			$this->db->query("INSERT INTO deploy_release (domain_id, server_id, job_id, name, source, label, git_sha, mode, root_subdir, target_subdir, files, bytes, created, created_by, active, deleted) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0)",
				$site['domain_id'], $this->server_id, $job['job_id'], $name, $source, mb_substr($label, 0, 250), $git_sha, $mode, $root_sub, $subdir, $files, $bytes, time(), $job['created_by']);
			$release_id = (int)$this->db->insertID();
			$this->db->query("UPDATE deploy_job SET release_id = ?, label = ? WHERE job_id = ?", $release_id, mb_substr($label, 0, 250), $job['job_id']);

			// ---------- go live ----------
			$before_started = false;
			$error = null;
			try {
				if(!is_dir($target)) {
					list($c) = $this->user_cmd($site, array('/bin/mkdir', '-p', '-m', '0755', '--', $target), $site['web'], 30);
					if($c !== 0) throw new deploy_job_error('Zielordner kann nicht angelegt werden.');
				}
				if($run_hooks && $hooks['before']) {
					$before_started = true;
					$this->phase('hooks: vor dem Sync');
					$this->run_hooks('before', $hooks['before'], $target, $ctx);
				}
				$this->phase('synchronisieren');
				$synced = true;
				$this->sync($site, $root, $target, $subdir, $mode === 'replace');
				$this->seed($site, $root, $target, $subdir);
				$this->mark_active($site, $release_id);

				if(isset($dbinfo)) {
					$this->phase('datenbank-import');
					$this->db_import($site, $dbinfo, $dump);
					if(!empty($o['write_config']) && $db_opt['action'] === 'new') {
						$this->write_config($site, $cfg, $target, $dbinfo);
					}
				}
				if($run_hooks && $hooks['after']) {
					$this->phase('hooks: nach dem Sync');
					$this->run_hooks('after', $hooks['after'], $target, $ctx);
				}
			} catch(Throwable $e) {
				$error = $e;
			}
			if($run_hooks && ($before_started || $synced) && $hooks['finally']) {
				$ph = $this->phase_name;
				$this->phase('hooks: abschließend');
				try {
					$this->run_hooks('finally', $hooks['finally'], $target, $ctx);
				} catch(Throwable $e2) {
					if(!$error) $error = $e2;
					else $this->log('Auch "abschließend" ist fehlgeschlagen: '.$e2->getMessage());
				}
				if($error) $this->phase_name = $ph;
			}
			if($error) throw $error;

			if($source === 'git' && $git_sha !== '') {
				$this->db->query("UPDATE deploy_site SET git_last_sha = ? WHERE domain_id = ?", $git_sha, $site['domain_id']);
			}
			if(!empty($o['inbox_file']) && $source === 'inbox') {
				$f = deploy_common::SPOOL.'/inbox/'.basename((string)$o['inbox_file']);
				if(is_file($f) && !is_link($f) && !empty($o['inbox_delete'])) { @unlink($f); $this->log('Inbox-Datei gelöscht.'); }
			}
			$this->cleanup_releases($site);
			return array('release_id' => $release_id, 'release' => $name, 'detected' => $det['profile'], 'files' => $files, 'bytes' => $bytes, 'git_sha' => $git_sha);
		} catch(Throwable $e) {
			if($archive !== '' && file_exists($archive)) $this->user_cmd($site, array('/bin/rm', '-f', $archive), $site['dir'], 60, true);
			if(!$synced) {
				// never went live: the release is useless
				if(is_dir($rel)) $this->remove_release_dir($site, $name);
				if($release_id) $this->db->query("UPDATE deploy_release SET deleted = 1 WHERE release_id = ?", $release_id);
			} else {
				$this->after_error_note = 'Der web-Ordner enthält bereits den neuen Stand. Bei Bedarf im Verlauf zurückrollen.';
			}
			if($git_sha !== '' && $source === 'git') {
				// remember the failed sha, so polling does not retry it every few minutes
				$this->db->query("UPDATE deploy_site SET git_last_sha = ? WHERE domain_id = ?", $git_sha, $site['domain_id']);
			}
			throw $e;
		}
	}

	/** move the uploaded / inbox archive into the site's incoming dir */
	private function take_archive($site, $o) {
		list($uid, $gid) = $site['user'];
		$dest = $site['dir'].'/incoming/job-'.(int)$this->job['job_id'].'.archive';
		if(!empty($o['upload_id'])) {
			$uid_s = (string)$o['upload_id'];
			if(!preg_match('/^[a-f0-9]{32}$/', $uid_s)) throw new deploy_job_error('Ungültige Upload-ID.');
			$up = $this->db->queryOneRecord("SELECT * FROM deploy_upload WHERE upload_id = ?", $uid_s);
			if(!$up || (int)$up['domain_id'] !== $site['domain_id']) throw new deploy_job_error('Upload gehört nicht zu dieser Website.');
			if($up['status'] !== 'complete') throw new deploy_job_error('Upload ist nicht vollständig (Status '.$up['status'].').');
			$src = deploy_common::SPOOL.'/uploads/'.$uid_s.'/data';
			$this->log('Upload: '.$up['filename'].' ('.deploy_archive::human($up['size']).')');
			$this->db->query("UPDATE deploy_upload SET status = 'consumed', updated = ? WHERE upload_id = ?", time(), $uid_s);
		} elseif(!empty($o['inbox_file'])) {
			$f = basename((string)$o['inbox_file']);
			if($f === '' || $f[0] === '.' || !preg_match('/\.(zip|tar\.gz|tgz)$/i', $f)) throw new deploy_job_error('Ungültige Inbox-Datei.');
			$src = deploy_common::SPOOL.'/inbox/'.$f;
			if(is_link($src) || !is_file($src)) throw new deploy_job_error('Inbox-Datei '.$f.' fehlt.');
			$this->log('Inbox-Datei: '.$f.' ('.deploy_archive::human(filesize($src)).')');
			// copy: the inbox file stays until the deploy succeeded
			$in = fopen($src, 'rb');
			$fst = fstat($in);
			if(($fst['mode'] & 0170000) != 0100000) throw new deploy_job_error('Inbox-Datei ist keine normale Datei.');
			$tmp = deploy_common::SPOOL.'/inbox/.job-'.(int)$this->job['job_id'];
			@unlink($tmp);
			$out = fopen($tmp, 'xb');
			if(!$out || stream_copy_to_stream($in, $out) === false) throw new deploy_job_error('Inbox-Datei kann nicht kopiert werden (Platz?).');
			fclose($in); fclose($out);
			$src = $tmp;
		} else {
			throw new deploy_job_error('Kein Archiv angegeben.');
		}
		if(is_link($src) || !is_file($src)) throw new deploy_job_error('Archivdatei fehlt.');
		// set owner and mode while the file is still in a root controlled directory, then move it
		chown($src, $uid); chgrp($src, $gid); chmod($src, 0600);
		if(is_link($dest)) unlink($dest);
		if(!rename($src, $dest)) {
			@unlink($src);
			throw new deploy_job_error('Archiv kann nicht übernommen werden.');
		}
		if(!empty($o['upload_id'])) @rmdir(deploy_common::SPOOL.'/uploads/'.$o['upload_id']);
		return $dest;
	}

	private function quota_free($site) {
		if($site['hd_quota'] <= 0) return null;
		list($code, $out) = array(1, array());
		try {
			$res = deploy_exec::run_root(array('quota', '-w', '-u', $site['username']), '/', array(), 30, function($line) use (&$out) { if($line !== null) $out[] = $line; });
			$code = $res[0];
		} catch(Throwable $e) {
			return null;
		}
		foreach($out as $line) {
			// "  /dev/sda1  12345*  2048000  2048000  ..."
			if(preg_match('/^\s*\S+\s+(\d+)\*?\s+(\d+)\s+(\d+)/', $line, $m)) {
				$used = (float)$m[1] * 1024;
				$limit = (float)($m[3] > 0 ? $m[3] : $m[2]) * 1024;
				if($limit <= 0) return null;
				return max(0, $limit - $used);
			}
		}
		return null; // no quota information (quota not enabled on this file system)
	}

	private function php_version($site) {
		static $cache = array();
		if(isset($cache[$site['php']])) return $cache[$site['php']];
		$v = '';
		try {
			deploy_exec::run_root(array($site['php'], '-n', '-r', 'echo PHP_VERSION;'), '/', array(), 20, function($line) use (&$v) { if($line !== null && $v === '') $v = trim($line); });
		} catch(Throwable $e) {}
		return $cache[$site['php']] = $v;
	}

	/* ---------------- hooks ---------------- */

	private function site_hooks($cfg) {
		$h = array();
		foreach(deploy_common::PHASES as $p) $h[$p] = deploy_common::parse_hooks(isset($cfg['hook_'.$p]) ? $cfg['hook_'.$p] : '');
		return $h;
	}

	private function composer_bin() {
		foreach(array('/usr/local/bin/composer', '/usr/bin/composer') as $c) if(is_file($c)) return $c;
		return '';
	}

	private function run_hooks($phase, $cmds, $cwd, $ctx) {
		$site = $ctx['site'];
		$composer = $this->composer_bin();
		$composer_cmd = $composer !== '' ? escapeshellarg($site['php']).' '.escapeshellarg($composer) : 'composer';
		$repl = array(
			'{PHP}' => escapeshellarg($site['php']),
			'{COMPOSER}' => $composer_cmd,
			'{WEB}' => escapeshellarg($ctx['target']),
			'{RELEASE}' => escapeshellarg($ctx['release']),
		);
		$env = array(
			'DEPLOY_PHP' => $site['php'],
			'DEPLOY_COMPOSER' => $composer,
			'DEPLOY_WEB' => $ctx['target'],
			'DEPLOY_RELEASE' => $ctx['release'],
			'DEPLOY_JOB_ID' => (string)$this->job['job_id'],
			'DEPLOY_SOURCE' => $ctx['source'],
			'DEPLOY_LABEL' => (string)$ctx['label'],
			'DEPLOY_DOMAIN' => $site['domain'],
			'DEPLOY_PHASE' => $phase,
			'DEPLOY_GIT_SHA' => (string)$ctx['git_sha'],
			'COMPOSER_HOME' => is_dir($site['docroot'].'/.composer') ? $site['docroot'].'/.composer' : $site['user'][2].'/.composer',
			'COMPOSER_NO_INTERACTION' => '1',
			'COMPOSER_CACHE_DIR' => $site['user'][2].'/.composer-cache',
		);
		foreach($cmds as $cmd) {
			$ignore = false;
			if(substr($cmd, 0, 1) === '-') { $ignore = true; $cmd = ltrim(substr($cmd, 1)); }
			$real = strtr($cmd, $repl);
			$this->log('$ '.$cmd);
			$t0 = microtime(true);
			list($code, $timed_out) = deploy_exec::run_as($site['user'], array('/bin/bash', '-o', 'pipefail', '-c', $real), $cwd, $env, $this->settings['timeout_hook'], function($line, $stream) {
				if($line === null) { if(microtime(true) - $this->lastflush > 1) $this->flush_log(); return; }
				$this->log('  │ '.$line, false);
			});
			$dur = round(microtime(true) - $t0, 1);
			if($timed_out) $msg = 'Zeitlimit von '.$this->settings['timeout_hook'].' s überschritten';
			else $msg = 'Exit-Code '.$code;
			if($code !== 0) {
				if($ignore) { $this->log('  → '.$msg.' (ignoriert, '.$dur.' s)'); continue; }
				throw new deploy_job_error('Hook fehlgeschlagen ('.$msg.'): '.$cmd);
			}
			$this->log('  → ok ('.$dur.' s)');
		}
	}

	/* ---------------- sync ---------------- */

	/** persistent paths of the site relative to the target dir */
	private function persistent_for_target($cfg, $subdir) {
		list($paths) = deploy_common::parse_paths($cfg['persistent']);
		$out = array();
		foreach($paths as $p) {
			if($subdir === '') { $out[] = $p; continue; }
			if($p === $subdir) continue; // the whole target is persistent: nonsense, ignore
			if(strncmp($p, $subdir.'/', strlen($subdir) + 1) === 0) $out[] = substr($p, strlen($subdir) + 1);
		}
		return $out;
	}

	private function sync_excludes($persistent) {
		$ex = array();
		foreach($persistent as $p) $ex[] = '--exclude=/'.$p;
		// never publish SQL dumps from the release root, and keep .git out of the web
		foreach(array('/*.sql', '/*.sql.gz', '/.git') as $p) $ex[] = '--exclude='.$p;
		return $ex;
	}

	private function sync($site, $root, $target, $subdir, $delete) {
		$persistent = $this->persistent_for_target($site['cfg'], $subdir);
		if($persistent) $this->log('Persistente Pfade (werden nie gelöscht/überschrieben): '.implode(', ', $persistent));
		// compare by content (-c), not size + mtime: two builds often have files with equal size and
		// equal timestamps (zip has 2 s resolution, reproducible builds use fixed times). No -t: files that
		// change get the current time, so OPcache sees them as changed; unchanged files stay untouched.
		$argv = array('/usr/bin/rsync', '-rl', '-c', '--stats', '--human-readable');
		if($delete) $argv[] = '--delete';
		$argv = array_merge($argv, $this->sync_excludes($persistent), array('--', rtrim($root, '/').'/', rtrim($target, '/').'/'));
		$this->log('rsync '.($delete ? 'mit --delete ' : '').'nach web/'.$subdir);
		$stats = array();
		list($code) = deploy_exec::run_as($site['user'], $argv, $site['dir'], array(), $this->settings['timeout_unpack'], function($line, $stream) use (&$stats) {
			if($line === null) return;
			if($stream == 2) { $this->log('  rsync: '.$line); return; }
			if(preg_match('/^(Number of (regular )?files transferred|Number of deleted files|Total transferred file size)/', $line)) $stats[] = trim($line);
		});
		foreach($stats as $s) $this->log('  '.$s);
		if($code !== 0) throw new deploy_job_error('rsync fehlgeschlagen (Exit '.$code.'). Der web-Ordner ist eventuell nur teilweise aktualisiert.');
	}

	/** copy files of persistent paths that do not exist yet (initial content) */
	private function seed($site, $root, $target, $subdir) {
		foreach($this->persistent_for_target($site['cfg'], $subdir) as $p) {
			$src = $root.'/'.$p;
			if(is_link($src) || !file_exists($src)) continue;
			if(is_dir($src)) {
				$argv = array('/usr/bin/rsync', '-rl', '--ignore-existing', '--mkpath', '--', $src.'/', $target.'/'.$p.'/');
			} else {
				if(file_exists($target.'/'.$p) || is_link($target.'/'.$p)) continue;
				$argv = array('/usr/bin/rsync', '-l', '--ignore-existing', '--mkpath', '--', $src, $target.'/'.$p);
			}
			list($code) = deploy_exec::run_as($site['user'], $argv, $site['dir'], array(), 1800, function($line) { if($line !== null && trim($line) !== '') $this->log('  rsync: '.$line); });
			if($code !== 0) throw new deploy_job_error('Persistenter Pfad '.$p.' konnte nicht befüllt werden.');
			$this->log('Persistenter Pfad '.$p.': fehlende Dateien ergänzt, vorhandene unverändert.');
		}
	}

	private function snapshot($site, $target, $subdir, $job) {
		$name = deploy_common::release_name($job['job_id']).'-ausgangsstand';
		$rel = $site['dir'].'/releases/'.$name;
		list($c) = $this->user_cmd($site, array('/bin/mkdir', '-m', '0700', $rel, $rel.'/tree'), $site['dir'], 30);
		if($c !== 0) { $this->warn('Ausgangsstand konnte nicht gesichert werden.'); return; }
		$persistent = $this->persistent_for_target($site['cfg'], $subdir);
		$argv = array_merge(array('/usr/bin/rsync', '-rlt', '-O', '--no-links'), $this->sync_excludes($persistent), array('--', rtrim($target, '/').'/', $rel.'/tree/'));
		$errors = 0;
		list($code) = deploy_exec::run_as($site['user'], $argv, $site['dir'], array(), $this->settings['timeout_unpack'], function($line, $stream) use (&$errors) {
			if($line !== null && $stream == 2) { $errors++; if($errors <= 5) $this->log('  rsync: '.$line); }
		});
		if($code !== 0 && $code != 23 && $code != 24) {
			$this->remove_release_dir($site, $name);
			$this->warn('Ausgangsstand konnte nicht gesichert werden (rsync Exit '.$code.').');
			return;
		}
		$t = $this->helper($site, array('tree', $rel.'/tree'), 600);
		$this->db->query("INSERT INTO deploy_release (domain_id, server_id, job_id, name, source, label, mode, root_subdir, target_subdir, files, bytes, created, created_by, active, deleted) VALUES (?, ?, ?, ?, 'snapshot', ?, 'snapshot', '', ?, ?, ?, ?, ?, 0, 0)",
			$site['domain_id'], $this->server_id, $job['job_id'], $name, 'Stand vor Job #'.$job['job_id'], $subdir, $t['files'], $t['bytes'], time() - 1, $job['created_by']);
		$this->log('Ausgangsstand gesichert: '.$t['files'].' Dateien, '.deploy_archive::human($t['bytes']).($code ? ' (einzelne Dateien waren nicht lesbar)' : '').'.');
	}

	private function mark_active($site, $release_id) {
		$this->db->query("UPDATE deploy_release SET active = 0 WHERE domain_id = ?", $site['domain_id']);
		$this->db->query("UPDATE deploy_release SET active = 1 WHERE release_id = ?", $release_id);
		$this->db->query("UPDATE deploy_site SET active_release_id = ? WHERE domain_id = ?", $release_id, $site['domain_id']);
	}

	private function remove_release_dir($site, $name) {
		if(!preg_match('/^[0-9]{8}-[0-9]{6}-[0-9]+(-ausgangsstand)?$/', $name)) return;
		$path = $site['dir'].'/releases/'.$name;
		if(!is_dir($path) || is_link($path)) return;
		$this->user_cmd($site, array('/bin/rm', '-rf', '--', $path), $site['dir'], 1800, true);
		if(is_dir($path)) {
			// files the user cannot delete (should not happen): as root, rm does not follow links
			deploy_exec::run_root(array('/bin/rm', '-rf', '--one-file-system', '--', $path), '/', array(), 1800);
		}
	}

	private function cleanup_releases($site) {
		$keep = (int)$site['cfg']['keep_releases'] > 0 ? (int)$site['cfg']['keep_releases'] : (int)$this->settings['keep_releases'];
		$keep = max(1, $keep);
		$rels = $this->db->queryAllRecords("SELECT * FROM deploy_release WHERE domain_id = ? AND deleted = 0 ORDER BY created DESC, release_id DESC", $site['domain_id']);
		$n = 0;
		foreach($rels as $r) {
			$n++;
			if($r['active'] || $n <= $keep) continue;
			$this->remove_release_dir($site, $r['name']);
			$this->db->query("UPDATE deploy_release SET deleted = 1 WHERE release_id = ?", $r['release_id']);
			$this->log('Altes Release '.$r['name'].' entfernt.');
		}
	}

	/* ---------------- database ---------------- */

	private function mysql_root() {
		$clientdb_host = ''; $clientdb_user = ''; $clientdb_password = '';
		$f = '/usr/local/ispconfig/server/lib/mysql_clientdb.conf';
		if(!is_readable($f)) throw new deploy_job_error('MySQL-Root-Zugang (mysql_clientdb.conf) fehlt.');
		include $f;
		mysqli_report(MYSQLI_REPORT_OFF);
		$link = @new mysqli($clientdb_host, $clientdb_user, $clientdb_password);
		if($link->connect_error) throw new deploy_job_error('Verbindung als MySQL-Root fehlgeschlagen: '.$link->connect_error);
		return $link;
	}

	/** resolve the target database of the import, wait for a new one */
	private function db_target($site, $opt) {
		$dbid = (int)$opt['database_id'];
		$deadline = time() + 300;
		$link = $this->mysql_root();
		while(true) {
			$d = $this->db->queryOneRecord("SELECT * FROM web_database WHERE database_id = ?", $dbid);
			if(!$d) throw new deploy_job_error('Datenbank #'.$dbid.' gibt es nicht.');
			if((int)$d['parent_domain_id'] !== $site['domain_id']) throw new deploy_job_error('Die Datenbank gehört nicht zu dieser Website.');
			if($d['type'] !== 'mysql') throw new deploy_job_error('Import nur in MySQL/MariaDB-Datenbanken des Systems (Typ '.$d['type'].' wird nicht unterstützt).');
			if((int)$d['server_id'] !== $this->server_id) throw new deploy_job_error('Die Datenbank liegt auf einem anderen Server.');
			$name = $d['database_name'];
			if(!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) throw new deploy_job_error('Ungültiger Datenbankname.');
			$res = $link->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '".$link->real_escape_string($name)."'");
			if($res && $res->num_rows > 0) break;
			if(time() > $deadline) throw new deploy_job_error('Datenbank '.$name.' wurde nicht innerhalb von 5 Minuten angelegt (server.php läuft?).');
			$this->progress('warte auf das Anlegen der Datenbank '.$name);
			sleep(3);
		}
		$link->close();
		$user = '';
		if((int)$d['database_user_id'] > 0) {
			$u = $this->db->queryOneRecord("SELECT database_user FROM web_database_user WHERE database_user_id = ?", $d['database_user_id']);
			if($u) $user = $u['database_user'];
		}
		$this->log('Datenbank: '.$name.($user !== '' ? ' (Benutzer '.$user.')' : ''));
		return array('id' => $dbid, 'name' => $name, 'user' => $user, 'password' => isset($opt['password']) ? (string)$opt['password'] : '');
	}

	private function db_import($site, $dbinfo, $dump) {
		$link = $this->mysql_root();
		$tmp_user = 'ispcdeploy_'.(int)$this->job['job_id'];
		$tmp_pass = bin2hex(random_bytes(20));
		$q = function($s) use ($link) { return $link->real_escape_string($s); };
		$link->query("DROP USER IF EXISTS '".$tmp_user."'@'localhost'");
		if(!$link->query("CREATE USER '".$tmp_user."'@'localhost' IDENTIFIED BY '".$q($tmp_pass)."'")) throw new deploy_job_error('Temporärer Import-Benutzer kann nicht angelegt werden: '.$link->error);
		$cnf = $site['dir'].'/import-'.(int)$this->job['job_id'].'.cnf';
		try {
			if(!$link->query("GRANT ALL PRIVILEGES ON `".str_replace('`', '', $dbinfo['name'])."`.* TO '".$tmp_user."'@'localhost'")) throw new deploy_job_error('Rechte für den Import-Benutzer: '.$link->error);
			$socket = ini_get('mysqli.default_socket') ?: '/run/mysqld/mysqld.sock';
			if(!file_exists($socket)) $socket = '/var/run/mysqld/mysqld.sock';
			$content = "[client]\nuser=".$tmp_user."\npassword=\"".$tmp_pass."\"\nhost=localhost\nsocket=".$socket."\ndefault-character-set=utf8mb4\n";
			// the site dir belongs to root: write there, then hand the file to the website user
			if(is_link($cnf)) unlink($cnf);
			file_put_contents($cnf, $content);
			chmod($cnf, 0600);
			lchown($cnf, $site['user'][0]); lchgrp($cnf, $site['user'][1]);
			$gz = (substr($dump, -3) === '.gz');
			$filter = 'sed -E -e '.escapeshellarg('/^(USE|CREATE DATABASE) /Id').' -e '.escapeshellarg('s/DEFINER *= *`[^`]*`@`[^`]*`//g').' -e '.escapeshellarg('s/DEFINER *= *[A-Za-z0-9_.%-]+@[A-Za-z0-9_.%-]+//g');
			$script = ($gz ? 'gzip -dc -- "$1"' : 'cat -- "$1"').' | '.$filter.' | mysql --defaults-extra-file="$2" --database="$3" --show-warnings';
			// no root connection may be open while code runs as the website user
			$link->close();
			$link = null;
			$this->log('Importiere SQL-Datei (USE/CREATE DATABASE und DEFINER werden entfernt) …');
			$t0 = microtime(true);
			list($code, $timed_out) = deploy_exec::run_as($site['user'], array('/bin/bash', '-o', 'pipefail', '-c', $script, 'import', $dump, $cnf, $dbinfo['name']), $site['dir'], array(), $this->settings['timeout_hook'], function($line) {
				if($line !== null && trim($line) !== '') $this->log('  mysql: '.$line);
			});
			if($timed_out) throw new deploy_job_error('Datenbank-Import: Zeitlimit überschritten.');
			if($code !== 0) throw new deploy_job_error('Datenbank-Import fehlgeschlagen (Exit '.$code.').');
			$this->log('Import fertig ('.round(microtime(true) - $t0, 1).' s).');
		} finally {
			@unlink($cnf);
			if($link === null) $link = $this->mysql_root();
			$link->query("DROP USER IF EXISTS '".$tmp_user."'@'localhost'");
			$link->close();
			$this->user_cmd($site, array('/bin/rm', '-f', '--', $dump), $site['dir'], 60, true);
		}
	}

	private function write_config($site, $cfg, $target, $dbinfo) {
		$profile = deploy_detect::profile($cfg['profile']);
		if($profile['config'] === '' || $dbinfo['user'] === '' || $dbinfo['password'] === '') {
			$this->log('Keine Konfigurationsdatei geschrieben (Profil ohne Vorlage oder kein neuer Benutzer).');
			return;
		}
		$url = ($site['ssl'] ? 'https://' : 'http://').$site['domain'];
		$env = array('DEPLOY_CONFIG' => json_encode(array('db' => array('name' => $dbinfo['name'], 'user' => $dbinfo['user'], 'password' => $dbinfo['password'], 'host' => 'localhost', 'port' => 3306), 'url' => $url)));
		$res = null;
		$argv = array('/usr/bin/php', self::HELPER, 'config', $profile['config'], $target);
		list($code) = deploy_exec::run_as($site['user'], $argv, $site['dir'], $env, 60, function($line) use (&$res) {
			if($line === null) return;
			if(strncmp($line, 'R ', 2) === 0) $res = json_decode(substr($line, 2), true);
			elseif(strncmp($line, 'E ', 2) === 0) $this->warn('Konfiguration: '.substr($line, 2));
		});
		if(is_array($res)) {
			if($res['written']) $this->log('Konfiguration geschrieben: '.$res['file']);
			else $this->log('Konfiguration '.$res['file'].' nicht geschrieben: '.$res['reason']);
		}
	}

	/* ================================================================== */
	/* rollback                                                           */
	/* ================================================================== */

	private function job_rollback() {
		$o = $this->job['options_arr'];
		$site = $this->site_info($this->job['domain_id']);
		$this->ensure_site_dirs($site);
		$r = $this->db->queryOneRecord("SELECT * FROM deploy_release WHERE release_id = ? AND domain_id = ?", (int)$o['release_id'], $site['domain_id']);
		if(!$r || $r['deleted']) throw new deploy_job_error('Release gibt es nicht mehr.');
		if($r['mode'] === 'merge') throw new deploy_job_error('Ein Release im Modus "Zusammenführen" enthält nicht den ganzen Stand und kann nicht zurückgespielt werden.');
		$root = $site['dir'].'/releases/'.$r['name'].'/tree'.($r['root_subdir'] !== '' ? '/'.$r['root_subdir'] : '');
		if(!is_dir($root)) throw new deploy_job_error('Verzeichnis des Releases fehlt.');
		$subdir = deploy_common::valid_subdir($r['target_subdir']);
		$target = $site['web'].($subdir !== '' ? '/'.$subdir : '');
		$this->log('Rollback auf '.$r['name'].($r['label'] !== '' ? ' ('.$r['label'].')' : '').' nach web/'.$subdir);
		$t = $this->helper($site, array('tree', $root), 600);
		if(!empty($t['bad'])) throw new deploy_job_error('Release enthält Symlinks: '.$t['bad'][0]);
		$hooks = $this->site_hooks($site['cfg']);
		$ctx = array('site' => $site, 'release' => $root, 'target' => $target, 'source' => 'rollback', 'label' => $r['label'], 'git_sha' => $r['git_sha']);
		$run_after = !empty($o['after_hooks']);
		$error = null; $started = false;
		try {
			if($hooks['before']) { $started = true; $this->phase('hooks: vor dem Sync'); $this->run_hooks('before', $hooks['before'], $target, $ctx); }
			$this->phase('synchronisieren');
			$started = true;
			$this->sync($site, $root, $target, $subdir, true);
			$this->mark_active($site, $r['release_id']);
			if($run_after && $hooks['after']) { $this->phase('hooks: nach dem Sync'); $this->run_hooks('after', $hooks['after'], $target, $ctx); }
		} catch(Throwable $e) { $error = $e; }
		if($started && $hooks['finally']) {
			try { $this->phase('hooks: abschließend'); $this->run_hooks('finally', $hooks['finally'], $target, $ctx); }
			catch(Throwable $e2) { if(!$error) $error = $e2; }
		}
		if($error) throw $error;
		$this->db->query("UPDATE deploy_job SET release_id = ?, label = ? WHERE job_id = ?", $r['release_id'], mb_substr('Rollback auf '.$r['name'], 0, 250), $this->job['job_id']);
		$this->log('Hinweis: Datenbank-Migrationen werden durch einen Rollback nicht zurückgesetzt.');
		return array('release_id' => (int)$r['release_id'], 'release' => $r['name']);
	}

	/* ================================================================== */
	/* fetch (URL import)                                                 */
	/* ================================================================== */

	private function job_fetch() {
		$o = $this->job['options_arr'];
		$url = trim((string)$o['url']);
		$this->ensure_base_dirs();
		$site = $this->site_info($this->job['domain_id']);
		$upload_id = bin2hex(random_bytes(16));
		$dir = deploy_common::SPOOL.'/uploads/'.$upload_id;
		$ispc = posix_getpwnam('ispconfig');
		mkdir($dir, 0700);
		$file = $dir.'/data';
		$max = $this->settings['max_upload_mb'] * 1048576;
		$this->phase('herunterladen');
		$this->log('Lade '.$this->redact_url($url));
		$fh = fopen($file, 'xb');
		$redirects = 0;
		$final_name = '';
		while(true) {
			$p = parse_url($url);
			if(!$p || !isset($p['scheme']) || strtolower($p['scheme']) !== 'https' || empty($p['host'])) throw new deploy_job_error('Nur https-URLs sind erlaubt.');
			$host = $p['host'];
			$port = isset($p['port']) ? (int)$p['port'] : 443;
			$ips = $this->resolve($host);
			if(!$ips) throw new deploy_job_error('Host '.$host.' kann nicht aufgelöst werden.');
			if($this->settings['url_allow_private'] !== 'y') {
				foreach($ips as $ip) if(deploy_common::is_private_ip($ip)) throw new deploy_job_error('Host '.$host.' zeigt auf eine interne Adresse ('.$ip.'). Interne Ziele sind in den Server-Einstellungen gesperrt.');
			}
			ftruncate($fh, 0); rewind($fh);
			$ch = curl_init($url);
			$size = 0;
			curl_setopt_array($ch, array(
				CURLOPT_FILE => $fh,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_TIMEOUT => $this->settings['timeout_unpack'],
				CURLOPT_USERAGENT => 'ISPConfig-Deploy/'.deploy_common::VERSION,
				CURLOPT_RESOLVE => array($host.':'.$port.':'.(strpos($ips[0], ':') !== false ? '['.$ips[0].']' : $ips[0])),
				CURLOPT_NOPROGRESS => false,
				CURLOPT_XFERINFOFUNCTION => function($ch, $dl_total, $dl_now) use ($max, &$size) {
					$size = $dl_now;
					if($dl_now > $max || $dl_total > $max) return 1;
					static $last = 0;
					if(time() - $last >= 1) { $last = time(); $this->progress(deploy_archive::human($dl_now).($dl_total > 0 ? ' von '.deploy_archive::human($dl_total) : '')); }
					return 0;
				},
			));
			$ok = curl_exec($ch);
			$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			$loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
			$err = curl_error($ch);
			if(PHP_VERSION_ID < 80000) curl_close($ch); // no-op since PHP 8.0, deprecated in 8.5
			if(!$ok) {
				if($size > $max) throw new deploy_job_error('Datei größer als '.$this->settings['max_upload_mb'].' MB.');
				throw new deploy_job_error('Download fehlgeschlagen: '.$err);
			}
			if($code >= 300 && $code < 400 && $loc !== '') {
				if(++$redirects > 5) throw new deploy_job_error('Zu viele Weiterleitungen.');
				$this->log('Weiterleitung nach '.$this->redact_url($loc));
				$url = $loc;
				continue;
			}
			if($code !== 200) throw new deploy_job_error('Server antwortet mit HTTP '.$code.'.');
			$final_name = basename(parse_url($url, PHP_URL_PATH) ?: 'download');
			break;
		}
		fclose($fh);
		$size = filesize($file);
		$type = deploy_archive::detect_type($file);
		if($type === false) { @unlink($file); @rmdir($dir); throw new deploy_job_error('Die heruntergeladene Datei ist kein ZIP- oder tar.gz-Archiv.'); }
		if(!preg_match('/\.(zip|tar\.gz|tgz)$/i', $final_name)) $final_name .= ($type === 'zip' ? '.zip' : '.tar.gz');
		chown($dir, $ispc['uid']); chgrp($dir, $ispc['gid']);
		chown($file, $ispc['uid']); chgrp($file, $ispc['gid']); chmod($file, 0600);
		$this->db->query("INSERT INTO deploy_upload (upload_id, domain_id, server_id, filename, size, sha256, chunk_size, chunks, status, origin, created_by, created, updated) VALUES (?, ?, ?, ?, ?, ?, 0, 0, 'complete', 'url', ?, ?, ?)",
			$upload_id, $site['domain_id'], $this->server_id, mb_substr($final_name, 0, 250), $size, hash_file('sha256', $file), $this->job['created_by'], time(), time());
		$this->log('Heruntergeladen: '.$final_name.' ('.deploy_archive::human($size).')');
		return array('upload_id' => $upload_id, 'filename' => $final_name, 'size' => $size);
	}

	private function resolve($host) {
		if(filter_var($host, FILTER_VALIDATE_IP)) return array($host);
		$h = trim($host, '[]');
		if(filter_var($h, FILTER_VALIDATE_IP)) return array($h);
		$ips = array();
		$recs = @dns_get_record($host, DNS_A + DNS_AAAA);
		if(is_array($recs)) foreach($recs as $r) {
			if(isset($r['ip'])) $ips[] = $r['ip'];
			if(isset($r['ipv6'])) $ips[] = $r['ipv6'];
		}
		if(!$ips) { $g = @gethostbynamel($host); if($g) $ips = $g; }
		// prefer IPv4 (servers without IPv6)
		usort($ips, function($a, $b) { return (strpos($a, ':') !== false) - (strpos($b, ':') !== false); });
		return $ips;
	}

	private function redact_url($url) {
		return preg_replace('#//[^/@]*@#', '//***@', $url);
	}

	/* ================================================================== */
	/* git                                                                */
	/* ================================================================== */

	public static function valid_git_url($url) {
		$url = trim((string)$url);
		if($url === '' || strlen($url) > 500 || $url[0] === '-' || preg_match('/[\s\x00-\x1f]/', $url)) return false;
		if(preg_match('#^https://[^/\s]+/.+#i', $url)) return true;
		if(preg_match('#^ssh://[^/\s]+/.+#i', $url)) return true;
		if(preg_match('#^[A-Za-z0-9._\-]+@[A-Za-z0-9.\-]+:[A-Za-z0-9._~/\-]+$#', $url)) return true; // git@github.com:org/repo.git
		return false;
	}

	private function git_env($site, &$cleanup) {
		$env = array('GIT_TERMINAL_PROMPT' => '0', 'GIT_ASKPASS' => '/bin/true');
		$key = $site['dir'].'/keys/deploy_key';
		$known = $site['dir'].'/ssh/known_hosts';
		$ssh = 'ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile='.escapeshellarg($known);
		if(is_file($key) && !is_link($key)) {
			// copy of the key for this job, in the root owned site dir so nobody can replace it
			$tmp = $site['dir'].'/gitkey-'.(int)$this->job['job_id'];
			if(is_link($tmp)) unlink($tmp);
			copy($key, $tmp);
			chmod($tmp, 0600);
			lchown($tmp, $site['user'][0]); lchgrp($tmp, $site['user'][1]);
			$ssh .= ' -o IdentitiesOnly=yes -i '.escapeshellarg($tmp);
			$cleanup[] = $tmp;
		}
		$env['GIT_SSH_COMMAND'] = $ssh;
		return $env;
	}

	private function git_clone($site, $tree) {
		$cfg = $site['cfg'];
		if(!self::valid_git_url($cfg['git_url'])) throw new deploy_job_error('Keine gültige Git-URL eingetragen.');
		$branch = $cfg['git_branch'] !== '' ? $cfg['git_branch'] : 'main';
		if(!preg_match('#^[A-Za-z0-9._/\-]{1,200}$#', $branch) || $branch[0] === '-' || preg_match('#(^|/)\.\.?(/|$)|\.\.#', $branch)) throw new deploy_job_error('Ungültiger Branch-Name.');
		$cleanup = array();
		try {
			$env = $this->git_env($site, $cleanup);
			$this->log('git clone '.$this->redact_url($cfg['git_url']).' (Branch '.$branch.')');
			$argv = array('/usr/bin/git', '-c', 'protocol.file.allow=never', '-c', 'protocol.ext.allow=never', '-c', 'core.symlinks=true', '-c', 'advice.detachedHead=false',
				'clone', '--depth', '1', '--single-branch', '--branch', $branch, '--no-tags', '--', $cfg['git_url'], $tree);
			list($code, $timed_out) = deploy_exec::run_as($site['user'], $argv, $site['dir'], $env, $this->settings['timeout_git'], function($line) {
				if($line !== null && trim($line) !== '') $this->log('  git: '.$this->redact_url($line));
			});
			if($timed_out) throw new deploy_job_error('git clone: Zeitlimit überschritten.');
			if($code !== 0) throw new deploy_job_error('git clone fehlgeschlagen (Exit '.$code.'). Zugang (Deploy-Key) und Branch prüfen.');
			$sha = '';
			deploy_exec::run_as($site['user'], array('/usr/bin/git', '-C', $tree, 'rev-parse', 'HEAD'), $site['dir'], $env, 30, function($line) use (&$sha) { if($line !== null && $sha === '' && preg_match('/^[0-9a-f]{40,64}$/', trim($line))) $sha = trim($line); });
			$this->user_cmd($site, array('/bin/rm', '-rf', '--', $tree.'/.git'), $site['dir'], 600, true);
			$this->log('Commit '.$sha);
			return $sha;
		} finally {
			foreach($cleanup as $f) @unlink($f);
		}
	}

	/** remote head of the branch, '' on error (message in $error) */
	public function git_remote_sha($site, &$error) {
		$cfg = $site['cfg'];
		$error = '';
		if(!self::valid_git_url($cfg['git_url'])) { $error = 'Keine gültige Git-URL'; return ''; }
		$branch = $cfg['git_branch'] !== '' ? $cfg['git_branch'] : 'main';
		if(!preg_match('#^[A-Za-z0-9._/\-]{1,200}$#', $branch) || $branch[0] === '-' || strpos($branch, '..') !== false) { $error = 'Ungültiger Branch'; return ''; }
		$cleanup = array();
		$this->ensure_site_dirs($site);
		try {
			$env = $this->git_env($site, $cleanup);
			$out = array();
			list($code) = deploy_exec::run_as($site['user'], array('/usr/bin/git', '-c', 'protocol.file.allow=never', '-c', 'protocol.ext.allow=never', 'ls-remote', '--', $cfg['git_url'], 'refs/heads/'.$branch), $site['dir'], $env, 60, function($line) use (&$out) { if($line !== null) $out[] = $line; });
			foreach($out as $l) if(preg_match('/^([0-9a-f]{40,64})\s+refs\/heads\//', $l, $m)) return $m[1];
			$error = $code === 0 ? 'Branch '.$branch.' nicht gefunden' : mb_substr(trim(implode(' ', array_slice($out, -2))), 0, 400);
			return '';
		} finally {
			foreach($cleanup as $f) @unlink($f);
		}
	}

	private function job_keygen() {
		$site = $this->site_info($this->job['domain_id']);
		$this->ensure_site_dirs($site);
		$kdir = $site['dir'].'/keys';
		if(is_link($kdir)) unlink($kdir);
		if(!is_dir($kdir)) mkdir($kdir, 0700);
		chown($kdir, 0); chmod($kdir, 0700);
		@unlink($kdir.'/deploy_key'); @unlink($kdir.'/deploy_key.pub');
		list($code) = deploy_exec::run_root(array('ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'deploy@'.$site['domain'], '-f', $kdir.'/deploy_key'), '/', array(), 30);
		if($code !== 0 || !is_file($kdir.'/deploy_key.pub')) throw new deploy_job_error('ssh-keygen fehlgeschlagen.');
		chmod($kdir.'/deploy_key', 0600);
		$pub = trim(file_get_contents($kdir.'/deploy_key.pub'));
		$this->db->query("UPDATE deploy_site SET git_public_key = ? WHERE domain_id = ?", $pub, $site['domain_id']);
		$this->log('Neuer Deploy-Key erzeugt.');
		return array('public_key' => $pub);
	}

	/* ================================================================== */
	/* export                                                             */
	/* ================================================================== */

	private function job_export() {
		$o = $this->job['options_arr'];
		$site = $this->site_info($this->job['domain_id']);
		$this->ensure_site_dirs($site);
		$this->ensure_base_dirs();
		$r = $this->db->queryOneRecord("SELECT * FROM deploy_release WHERE release_id = ? AND domain_id = ? AND deleted = 0", (int)$o['release_id'], $site['domain_id']);
		if(!$r) throw new deploy_job_error('Release gibt es nicht mehr.');
		$root = $site['dir'].'/releases/'.$r['name'].'/tree'.($r['root_subdir'] !== '' ? '/'.$r['root_subdir'] : '');
		$tmp = $site['dir'].'/incoming/export-'.(int)$this->job['job_id'].'.zip';
		$this->phase('packen');
		$res = $this->helper($site, array('zip', $root, $tmp), 3600);
		// copy safely: must be a regular file, the inode we open must be the one we checked
		$st = @lstat($tmp);
		if(!$st || ($st['mode'] & 0170000) != 0100000) throw new deploy_job_error('Export-Datei fehlt.');
		$in = fopen($tmp, 'rb');
		$fst = fstat($in);
		if($fst['ino'] != $st['ino'] || $fst['dev'] != $st['dev']) throw new deploy_job_error('Export-Datei wurde verändert.');
		$ispc = posix_getpwnam('ispconfig');
		$out_name = (int)$this->job['job_id'].'.zip';
		$out_path = deploy_common::SPOOL.'/exports/'.$out_name;
		$out = fopen($out_path, 'xb');
		stream_copy_to_stream($in, $out);
		fclose($in); fclose($out);
		chown($out_path, $ispc['uid']); chgrp($out_path, $ispc['gid']); chmod($out_path, 0600);
		$this->user_cmd($site, array('/bin/rm', '-f', '--', $tmp), $site['dir'], 60, true);
		$this->log('ZIP erstellt: '.$res['files'].' Dateien, '.deploy_archive::human(filesize($out_path)));
		return array('file' => $out_name, 'size' => filesize($out_path), 'name' => $site['domain'].'-'.$r['name'].'.zip');
	}

	/* ================================================================== */
	/* maintenance: git polling, cleanup                                  */
	/* ================================================================== */

	public function maintenance() {
		$this->db->query("UPDATE deploy_server SET runner_seen = ?, runner_info = ? WHERE server_id = ?", time(), 'deploy '.deploy_common::VERSION.', PHP '.PHP_VERSION, $this->server_id);
		$this->load_settings();
		// git polling
		$sites = $this->db->queryAllRecords("SELECT s.* FROM deploy_site s JOIN web_domain w ON w.domain_id = s.domain_id WHERE s.server_id = ? AND s.git_poll = 'y' AND s.git_url != '' AND w.active = 'y'", $this->server_id);
		$interval = max(1, $this->settings['git_poll_minutes']) * 60;
		foreach($sites as $s) {
			if(time() - (int)$s['git_last_check'] < $interval - 5) continue;
			$busy = $this->db->queryOneRecord("SELECT job_id FROM deploy_job WHERE domain_id = ? AND status IN ('queued','running') LIMIT 1", $s['domain_id']);
			if($busy) continue;
			try {
				$site = $this->site_info($s['domain_id']);
				$err = '';
				$sha = $this->git_remote_sha($site, $err);
				$this->db->query("UPDATE deploy_site SET git_last_check = ?, git_check_error = ? WHERE domain_id = ?", time(), $err, $s['domain_id']);
				if($sha !== '' && $sha !== $s['git_last_sha']) {
					$this->db->query("INSERT INTO deploy_job (domain_id, server_id, type, source, label, status, options, created_by, trigger_type, created) VALUES (?, ?, 'deploy', 'git', '', 'queued', ?, 'git-polling', 'poll', ?)",
						$s['domain_id'], $this->server_id, json_encode(array('mode' => $s['default_mode'], 'subdir' => $s['subdir'], 'hooks' => true, 'remote_sha' => $sha)), time());
				}
			} catch(Throwable $e) {
				$this->db->query("UPDATE deploy_site SET git_last_check = ?, git_check_error = ? WHERE domain_id = ?", time(), mb_substr($e->getMessage(), 0, 400), $s['domain_id']);
			}
		}
		// cleanup once per hour is enough
		$stamp = deploy_common::BASE.'/last_cleanup';
		if(is_file($stamp) && time() - filemtime($stamp) < 3600) return;
		touch($stamp);
		$this->cleanup();
	}

	public function cleanup() {
		// unfinished or unused uploads after 24 h
		$old = $this->db->queryAllRecords("SELECT upload_id FROM deploy_upload WHERE server_id = ? AND status != 'consumed' AND updated < ?", $this->server_id, time() - 86400);
		foreach($old as $u) {
			$this->rm_spool('uploads', $u['upload_id']);
			$this->db->query("DELETE FROM deploy_upload WHERE upload_id = ?", $u['upload_id']);
		}
		$this->db->query("DELETE FROM deploy_upload WHERE server_id = ? AND status = 'consumed' AND updated < ?", $this->server_id, time() - 86400);
		// upload dirs without a row
		foreach((array)@scandir(deploy_common::SPOOL.'/uploads') as $d) {
			if(!preg_match('/^[a-f0-9]{32}$/', $d)) continue;
			if(!$this->db->queryOneRecord("SELECT upload_id FROM deploy_upload WHERE upload_id = ?", $d) && filemtime(deploy_common::SPOOL.'/uploads/'.$d) < time() - 3600) $this->rm_spool('uploads', $d);
		}
		// exports after 2 h
		foreach((array)@scandir(deploy_common::SPOOL.'/exports') as $f) {
			$p = deploy_common::SPOOL.'/exports/'.$f;
			if(preg_match('/^\d+\.zip$/', $f) && is_file($p) && filemtime($p) < time() - 7200) @unlink($p);
		}
		// old jobs: keep the ones a release still refers to, without log
		$days = max(1, $this->settings['log_retention_days']);
		$limit = time() - $days * 86400;
		$this->db->query("DELETE j FROM deploy_job j LEFT JOIN deploy_release r ON r.job_id = j.job_id AND r.deleted = 0 WHERE j.server_id = ? AND j.status IN ('success','failed','cancelled') AND j.finished < ? AND r.release_id IS NULL", $this->server_id, $limit);
		$this->db->query("UPDATE deploy_job SET log = '' WHERE server_id = ? AND finished < ? AND status IN ('success','failed','cancelled')", $this->server_id, $limit);
		// websites that were deleted in ISPConfig; release dirs without a record (e.g. after a reinstall)
		foreach((array)@scandir(deploy_common::SITES) as $d) {
			if(!preg_match('/^web(\d+)$/', $d, $m)) continue;
			$id = (int)$m[1];
			if($this->db->queryOneRecord("SELECT domain_id FROM web_domain WHERE domain_id = ?", $id)) {
				$known = array();
				foreach((array)$this->db->queryAllRecords("SELECT name FROM deploy_release WHERE domain_id = ? AND deleted = 0", $id) as $r) $known[$r['name']] = true;
				$rdir = deploy_common::SITES.'/'.$d.'/releases';
				$orphans = array();
				foreach((array)@scandir($rdir) as $rn) {
					if(!preg_match('/^[0-9]{8}-[0-9]{6}-[0-9]+(-ausgangsstand)?$/', $rn) || isset($known[$rn])) continue;
					if(@filemtime($rdir.'/'.$rn) > time() - 3600) continue;
					$orphans[] = $rn;
				}
				if($orphans) {
					try {
						$site = $this->site_info($id);
						foreach($orphans as $rn) $this->remove_release_dir($site, $rn);
					} catch(Throwable $e) {}
				}
				continue;
			}
			deploy_exec::run_root(array('/bin/rm', '-rf', '--one-file-system', '--', deploy_common::SITES.'/'.$d), '/', array(), 3600);
			$this->db->query("DELETE FROM deploy_release WHERE domain_id = ?", $id);
			$this->db->query("DELETE FROM deploy_site WHERE domain_id = ?", $id);
			$this->db->query("DELETE FROM deploy_job WHERE domain_id = ?", $id);
			$this->db->query("DELETE FROM deploy_upload WHERE domain_id = ?", $id);
		}
	}

	private function rm_spool($sub, $name) {
		if(!preg_match('/^[a-f0-9]{32}$/', $name)) return;
		$p = deploy_common::SPOOL.'/'.$sub.'/'.$name;
		if(is_dir($p) && !is_link($p)) deploy_exec::run_root(array('/bin/rm', '-rf', '--one-file-system', '--', $p), '/', array(), 600);
	}

	/* ---------------- mail ---------------- */

	private function mail_failure($job, $error) {
		try {
			$this->app->uses('getconf');
			$mailcfg = $this->app->getconf->get_global_config('mail');
			$to = isset($mailcfg['admin_mail']) ? trim($mailcfg['admin_mail']) : '';
			if($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
			$w = $this->db->queryOneRecord("SELECT domain FROM web_domain WHERE domain_id = ?", $job['domain_id']);
			$domain = $w ? $w['domain'] : '#'.$job['domain_id'];
			$row = $this->db->queryOneRecord("SELECT log, phase FROM deploy_job WHERE job_id = ?", $job['job_id']);
			$lines = array_slice(explode("\n", trim((string)$row['log'])), -40);
			$from = isset($mailcfg['admin_mail']) ? $mailcfg['admin_mail'] : 'root@localhost';
			$subject = '=?UTF-8?B?'.base64_encode('Deployment fehlgeschlagen: '.$domain.' (Job #'.$job['job_id'].')').'?=';
			$body = "Das Deployment für $domain ist fehlgeschlagen.\n\nPhase: ".$row['phase']."\nFehler: $error\nAuslöser: ".$job['trigger_type'].' ('.$job['created_by'].")\n\nLetzte Zeilen des Logs:\n\n".implode("\n", $lines)."\n";
			@mail($to, $subject, $body, "From: $from\r\nContent-Type: text/plain; charset=UTF-8\r\nX-Mailer: ISPConfig Deploy");
			$this->log('Benachrichtigung an '.$to.' gesendet.');
			$this->flush_log();
		} catch(Throwable $e) {
		}
	}
}

class deploy_job_error extends Exception {}
