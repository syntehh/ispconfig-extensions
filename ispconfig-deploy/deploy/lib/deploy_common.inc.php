<?php
/**
 * ISPConfig extension "deploy": shared constants and helpers (panel + server).
 */

class deploy_common {

	const VERSION = '1.0.1';
	const BASE = '/var/lib/ispconfig-deploy';
	const SPOOL = '/var/lib/ispconfig-deploy/spool';
	const SITES = '/var/lib/ispconfig-deploy/sites';
	const PHASES = array('build', 'before', 'after', 'finally');

	public static function default_settings() {
		return array(
			'chunk_size_mb' => 4,
			'max_upload_mb' => 5120,
			'keep_releases' => 3,
			'timeout_unpack' => 1800,
			'timeout_hook' => 1800,
			'timeout_git' => 600,
			'git_poll_minutes' => 5,
			'api_nets' => "127.0.0.0/8\n10.0.0.0/8\n172.16.0.0/12\n192.168.0.0/16\n::1/128",
			'trusted_proxies' => '127.0.0.1',
			'url_allow_private' => 'n',
			'log_retention_days' => 90,
			'mail_on_failure' => 'y',
			'max_entries' => 200000,
			'max_total_mb' => 5120,
			'max_ratio' => 200,
		);
	}

	/** server settings row (deploy_server) merged over the defaults */
	public static function settings($row) {
		$s = self::default_settings();
		if(is_array($row)) {
			foreach($s as $k => $v) {
				// an empty list is a valid setting ("nobody"), an empty number is not
				$empty_ok = in_array($k, array('api_nets', 'trusted_proxies'), true);
				if(isset($row[$k]) && ($row[$k] !== '' || $empty_ok)) $s[$k] = $row[$k];
			}
		}
		foreach(array('chunk_size_mb', 'max_upload_mb', 'keep_releases', 'timeout_unpack', 'timeout_hook', 'timeout_git', 'git_poll_minutes', 'log_retention_days', 'max_entries', 'max_total_mb', 'max_ratio') as $k) {
			$s[$k] = (int)$s[$k];
		}
		return $s;
	}

	public static function archive_limits($settings) {
		return array(
			'max_entries' => max(100, (int)$settings['max_entries']),
			'max_total_size' => max(1, (int)$settings['max_total_mb']) * 1048576,
			'max_ratio' => max(10, (int)$settings['max_ratio']),
			'max_path_length' => 3000,
		);
	}

	/**
	 * Persistent paths: one relative path per line, relative to web/. "#" starts
	 * a comment. Returns array(paths, errors).
	 */
	public static function parse_paths($text) {
		$paths = array(); $errors = array();
		foreach(preg_split('/\r\n|\r|\n/', (string)$text) as $n => $line) {
			$line = trim($line);
			if($line === '' || substr($line, 0, 1) === '#') continue;
			$p = trim(str_replace('\\', '/', $line), '/');
			$p = preg_replace('#/+#', '/', $p);
			if($p === '' || $p === '.') { $errors[] = 'Zeile '.($n + 1).': leerer Pfad'; continue; }
			if(preg_match('#(^|/)\.\.(/|$)#', $p)) { $errors[] = 'Zeile '.($n + 1).': ".." ist nicht erlaubt'; continue; }
			if(preg_match('/[\x00-\x1f\x7f*?\[\]]/', $p)) { $errors[] = 'Zeile '.($n + 1).': Platzhalter und Steuerzeichen sind nicht erlaubt'; continue; }
			if(strlen($p) > 500) { $errors[] = 'Zeile '.($n + 1).': Pfad zu lang'; continue; }
			$paths[$p] = $p;
		}
		return array(array_values($paths), $errors);
	}

	/** hook commands: one per line, blank lines and "#" comments are skipped */
	public static function parse_hooks($text) {
		$cmds = array();
		foreach(preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
			$t = trim($line);
			if($t === '' || substr($t, 0, 1) === '#') continue;
			$cmds[] = $t;
		}
		return $cmds;
	}

	public static function valid_subdir($s) {
		$s = trim(str_replace('\\', '/', (string)$s), '/');
		if($s === '') return '';
		if(preg_match('#(^|/)\.\.?(/|$)#', $s) || preg_match('/[\x00-\x1f\x7f]/', $s) || strlen($s) > 200) return false;
		if(!preg_match('#^[A-Za-z0-9._\-/ ]+$#', $s)) return false;
		return $s;
	}

	/* ---------------- network ---------------- */

	public static function ip_in_cidr($ip, $cidr) {
		$cidr = trim($cidr);
		if($cidr === '') return false;
		if(strpos($cidr, '/') === false) $cidr .= (strpos($cidr, ':') !== false) ? '/128' : '/32';
		list($net, $bits) = explode('/', $cidr, 2);
		$ipb = @inet_pton($ip);
		$netb = @inet_pton($net);
		if($ipb === false || $netb === false || strlen($ipb) != strlen($netb)) {
			// IPv4-mapped IPv6 address against an IPv4 network
			if($ipb !== false && strlen($ipb) == 16 && $netb !== false && strlen($netb) == 4 && substr($ipb, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
				$ipb = substr($ipb, 12);
			} else {
				return false;
			}
		}
		$bits = (int)$bits;
		$max = strlen($ipb) * 8;
		if($bits < 0 || $bits > $max) return false;
		$bytes = intdiv($bits, 8);
		$rest = $bits % 8;
		if($bytes && substr($ipb, 0, $bytes) !== substr($netb, 0, $bytes)) return false;
		if($rest) {
			$mask = (0xff << (8 - $rest)) & 0xff;
			if((ord($ipb[$bytes]) & $mask) != (ord($netb[$bytes]) & $mask)) return false;
		}
		return true;
	}

	public static function ip_in_list($ip, $list) {
		foreach(preg_split('/[\s,]+/', (string)$list) as $cidr) {
			if($cidr !== '' && self::ip_in_cidr($ip, $cidr)) return true;
		}
		return false;
	}

	/** client IP; X-Forwarded-For is only trusted from the configured proxies */
	public static function client_ip($trusted_proxies) {
		$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
		if($ip !== '' && self::ip_in_list($ip, $trusted_proxies) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			$chain = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
			// walk from the right, skip further trusted proxies
			for($i = count($chain) - 1; $i >= 0; $i--) {
				if(filter_var($chain[$i], FILTER_VALIDATE_IP) === false) break;
				$ip = $chain[$i];
				if(!self::ip_in_list($ip, $trusted_proxies)) break;
			}
		}
		return $ip;
	}

	/** private, loopback, link-local and other non-public addresses */
	public static function is_private_ip($ip) {
		if(filter_var($ip, FILTER_VALIDATE_IP) === false) return true;
		if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return true;
		foreach(array('100.64.0.0/10', '169.254.0.0/16', '0.0.0.0/8', 'fc00::/7', 'fe80::/10', '::ffff:0:0/96') as $n) {
			if(self::ip_in_cidr($ip, $n)) return true;
		}
		return false;
	}

	/* ---------------- tokens ---------------- */

	public static function new_token($prefix = 'ispd_') {
		return $prefix.bin2hex(random_bytes(32));
	}

	public static function token_hash($token) {
		return hash('sha256', (string)$token);
	}

	public static function release_name($job_id) {
		return date('Ymd-His').'-'.(int)$job_id;
	}

	public static function site_dir($domain_id) {
		return self::SITES.'/web'.(int)$domain_id;
	}

	public static function job_types() {
		return array('deploy', 'rollback', 'fetch', 'keygen', 'export', 'git_check');
	}

	public static function source_labels() {
		return array('upload' => 'Upload', 'url' => 'URL', 'inbox' => 'Inbox', 'api' => 'API', 'git' => 'Git', 'rollback' => 'Rollback', 'snapshot' => 'Ausgangsstand');
	}
}
