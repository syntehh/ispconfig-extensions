<?php
/**
 * ISPConfig extension "proxyhosts" - shared library
 *
 * Validation of proxy host data and generation of the nginx configuration.
 * Used identically by the panel (interface) and the server plugin, so that the
 * server never writes anything the panel would not have accepted.
 *
 * Pure PHP, no ISPConfig dependencies. All functions are static methods of
 * class proxyhosts_conf.
 */

class proxyhosts_conf {

	const VERSION = '1.0.0';

	/** Directory with the files written by the server plugin (htpasswd, includes of websites). */
	const ETC_DIR = '/etc/nginx/ispconfig-proxyhosts';

	/** Locations of the ISPConfig vhost template that would hide the backend in a proxy host. */
	public static $template_locations_to_delete = array(
		'= /favicon.ico',
		'= /robots.txt',
		'/stats/',
		'^~ /awstats-icon',
	);

	/** Path prefixes that belong to ISPConfig itself and may not be used as proxy location. */
	public static $reserved_paths = array(
		'/.well-known/acme-challenge',
		'/stats',
		'/awstats-icon',
		'/error/',
		'/cgi-bin',
	);

	/** Default static file extensions for "Assets cachen". */
	const ASSET_REGEX = '\.(?:css|js|mjs|map|jpe?g|png|gif|webp|avif|ico|svg|woff2?|ttf|otf|eot)$';

	const MAX_LOCATIONS = 50;
	const MAX_USERS = 50;
	const MAX_RULES = 100;
	const MAX_DOMAINS = 50;
	const MAX_ADVANCED = 20000;

	// ------------------------------------------------------------------ basic validators

	/**
	 * Normalizes and validates a domain name (ASCII / punycode). Accepts a leading "*." wildcard
	 * only when $allow_wildcard is true. Returns the normalized name or false.
	 */
	public static function normalize_domain($domain, $allow_wildcard = false) {
		if(!is_string($domain)) return false;
		$domain = strtolower(trim($domain));
		$domain = rtrim($domain, '.');
		if($domain === '' || strlen($domain) > 253) return false;
		$wildcard = false;
		if(substr($domain, 0, 2) === '*.') {
			if(!$allow_wildcard) return false;
			$wildcard = true;
			$domain = substr($domain, 2);
		}
		$labels = explode('.', $domain);
		if(count($labels) < 2) return false;
		foreach($labels as $label) {
			if(!preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/D', $label)) return false;
		}
		// TLD must not be numeric only (rules out IP addresses)
		if(preg_match('/^[0-9]+$/D', end($labels))) return false;
		return ($wildcard ? '*.' : '').$domain;
	}

	/** True if $ip is a syntactically valid IPv4 or IPv6 address. */
	public static function is_ip($ip) {
		return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false;
	}

	/**
	 * Validates a target host: hostname, IPv4 or IPv6 (with or without brackets).
	 * Returns the normalized host (IPv6 without brackets, lower case) or false.
	 */
	public static function normalize_host($host) {
		if(!is_string($host)) return false;
		$host = strtolower(trim($host));
		if($host === '') return false;
		if($host[0] === '[' && substr($host, -1) === ']') $host = substr($host, 1, -1);
		if(filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) return $host;
		if(filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
			// no zone ids (fe80::1%eth0) - filter_var rejects them already
			return $host;
		}
		if($host === 'localhost') return $host;
		if(strlen($host) > 253) return false;
		$labels = explode('.', rtrim($host, '.'));
		$numeric = true;
		foreach($labels as $label) {
			if(!preg_match('/^(?!-)[a-z0-9_-]{1,63}(?<!-)$/D', $label)) return false;
			if(!preg_match('/^(0x[0-9a-f]*|[0-9]+)$/D', $label)) $numeric = false;
		}
		// shorthand/octal/hex/decimal IPv4 forms (127.1, 0177.0.0.1, 0x7f000001, 2130706433) are not host names;
		// resolvers interpret them differently, so only the canonical dotted form is accepted
		if($numeric) return false;
		return rtrim($host, '.');
	}

	/** Host as it has to be written into a URL (IPv6 in brackets). */
	public static function url_host($host) {
		return (strpos($host, ':') !== false) ? '['.$host.']' : $host;
	}

	public static function valid_port($port) {
		if(is_string($port) && !preg_match('/^[0-9]{1,5}$/D', trim($port))) return false;
		if(!is_int($port) && !is_string($port)) return false;
		$port = (int)$port;
		return ($port >= 1 && $port <= 65535) ? $port : false;
	}

	public static function valid_scheme($scheme) {
		$scheme = strtolower(trim((string)$scheme));
		return in_array($scheme, array('http', 'https'), true) ? $scheme : false;
	}

	/**
	 * Path of a location (prefix match). Must start with "/", no "..", no "//", only URL safe characters
	 * that need no quoting in nginx. Returns the path or false.
	 */
	public static function normalize_path($path) {
		if(!is_string($path)) return false;
		$path = trim($path);
		if($path === '' || $path[0] !== '/') return false;
		if(strlen($path) > 200) return false;
		if(!preg_match('#^/[A-Za-z0-9._~%@:+,=/-]*$#D', $path)) return false;
		if(strpos($path, '..') !== false || strpos($path, '//') !== false) return false;
		if(preg_match('/%(?![0-9A-Fa-f]{2})/', $path)) return false;
		return $path;
	}

	/** Optional path appended to a target ("http://host:port/path"). Empty string allowed. */
	public static function normalize_target_path($path) {
		if($path === null) return '';
		if(!is_string($path)) return false;
		$path = trim($path);
		if($path === '') return '';
		if($path[0] !== '/') $path = '/'.$path;
		return self::normalize_path($path);
	}

	/** True if the location path collides with a path ISPConfig serves itself. */
	public static function is_reserved_path($path) {
		// A location shadows an ISPConfig location if it is the same path or lies below it.
		// Shorter prefixes ("/.well-known/") are harmless: nginx prefers the longest prefix.
		$lpath = strtolower(rtrim($path, '/'));
		foreach(self::$reserved_paths as $reserved) {
			$r = strtolower(rtrim($reserved, '/'));
			if($lpath === $r || strpos($lpath, $r.'/') === 0) return true;
		}
		return false;
	}

	/** Username for basic auth: no ":" and no whitespace. */
	public static function valid_username($user) {
		return is_string($user) && preg_match('/^[A-Za-z0-9._@+-]{1,64}$/D', $user);
	}

	/** IPv4/IPv6 address or network in CIDR notation. Returns normalized string or false. */
	public static function normalize_cidr($addr) {
		if(!is_string($addr)) return false;
		$addr = strtolower(trim($addr));
		if($addr === '') return false;
		if(strpos($addr, '/') !== false) {
			list($ip, $bits) = explode('/', $addr, 2);
			if(!preg_match('/^[0-9]{1,3}$/D', $bits)) return false;
			$bits = (int)$bits;
			if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
				if($bits > 32) return false;
			} elseif(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
				if($bits > 128) return false;
			} else {
				return false;
			}
			return $ip.'/'.$bits;
		}
		return self::is_ip($addr) ? $addr : false;
	}

	// ------------------------------------------------------------------ address classification

	/**
	 * True if $ip is a public unicast address (not private, loopback, link local, CGNAT, ULA,
	 * multicast, documentation, benchmarking, reserved, IPv4 mapped/compatible, 6to4/Teredo/NAT64
	 * with an embedded non public address).
	 */
	public static function ip_is_public($ip) {
		if(!self::is_ip($ip)) return false;
		if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
			return self::ipv4_is_public($ip);
		}
		$bin = inet_pton($ip);
		if($bin === false || strlen($bin) !== 16) return false;
		$hex = bin2hex($bin);
		// IPv4 mapped ::ffff:0:0/96 and IPv4 compatible ::/96
		if(substr($hex, 0, 24) === '00000000000000000000ffff' || substr($hex, 0, 24) === '000000000000000000000000') {
			return false;
		}
		// NAT64 64:ff9b::/96 -> check embedded IPv4
		if(substr($hex, 0, 24) === '0064ff9b0000000000000000') {
			return self::ipv4_is_public(inet_ntop(substr($bin, 12, 4)));
		}
		// 6to4 2002::/16 -> embedded IPv4 in bits 16..47
		if(substr($hex, 0, 4) === '2002') {
			return self::ipv4_is_public(inet_ntop(substr($bin, 2, 4)));
		}
		// Teredo 2001::/32 - never treat as public target
		if(substr($hex, 0, 8) === '20010000') return false;
		$blocked = array(
			'::1/128', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8', '2001:db8::/32', '2001:10::/28', '2001:20::/28',
			'100::/64', '2001:2::/48',
		);
		foreach($blocked as $net) {
			if(self::ip_in_cidr($ip, $net)) return false;
		}
		// only global unicast 2000::/3 is public
		return self::ip_in_cidr($ip, '2000::/3');
	}

	private static function ipv4_is_public($ip) {
		if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return false;
		$blocked = array(
			'0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
			'192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
			'203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
		);
		foreach($blocked as $net) {
			if(self::ip_in_cidr($ip, $net)) return false;
		}
		return true;
	}

	/** True if $ip lies in $cidr (both families, a plain address counts as /32 or /128). */
	public static function ip_in_cidr($ip, $cidr) {
		if(strpos($cidr, '/') === false) {
			$cidr .= (strpos($cidr, ':') !== false) ? '/128' : '/32';
		}
		list($net, $bits) = explode('/', $cidr, 2);
		$ip_bin = @inet_pton($ip);
		$net_bin = @inet_pton($net);
		if($ip_bin === false || $net_bin === false || strlen($ip_bin) !== strlen($net_bin)) return false;
		$bits = (int)$bits;
		$bytes = intdiv($bits, 8);
		$rest = $bits % 8;
		if($bytes > 0 && substr($ip_bin, 0, $bytes) !== substr($net_bin, 0, $bytes)) return false;
		if($rest > 0) {
			$mask = chr((0xff << (8 - $rest)) & 0xff);
			if((substr($ip_bin, $bytes, 1) & $mask) !== (substr($net_bin, $bytes, 1) & $mask)) return false;
		}
		return true;
	}

	/**
	 * Resolves a host to its IP addresses (A and AAAA). An IP address resolves to itself.
	 * Returns an array (possibly empty).
	 */
	public static function resolve_host($host) {
		if(self::is_ip($host)) return array($host);
		if($host === 'localhost') return array('127.0.0.1', '::1');
		$ips = array();
		$records = @dns_get_record($host.'.', DNS_A + DNS_AAAA);
		if(is_array($records)) {
			foreach($records as $r) {
				if(isset($r['ip'])) $ips[] = $r['ip'];
				if(isset($r['ipv6'])) $ips[] = $r['ipv6'];
			}
		}
		// /etc/hosts and other NSS sources (nginx resolves through them when it loads the configuration),
		// also numeric forms like 127.1 or 2130706433 that inet_aton accepts
		$v4 = @gethostbynamel($host);
		if(is_array($v4)) $ips = array_merge($ips, $v4);
		return array_values(array_unique($ips));
	}

	/**
	 * Parses the admin allow list for non admin targets. One entry per line:
	 *   192.168.10.0/24          network, every port
	 *   192.168.10.5:8000-8099   address or network with port range
	 *   app.lan:443              host name with port (matched literally, not resolved)
	 * Returns a list of array('net' => cidr|null, 'host' => name|null, 'pmin' => int, 'pmax' => int)
	 * and fills $errors with invalid lines.
	 */
	public static function parse_allowlist($text, &$errors = array()) {
		$out = array();
		$lines = preg_split('/\r\n|\r|\n/', (string)$text);
		foreach($lines as $n => $line) {
			$line = trim(preg_replace('/#.*$/', '', $line));
			if($line === '') continue;
			$pmin = 1; $pmax = 65535;
			$addr = $line;
			// port part: IPv6 networks are written as [addr/bits]:port
			if(preg_match('/^\[([^\]]+)\](?::([0-9]{1,5})(?:-([0-9]{1,5}))?)?$/D', $line, $m)) {
				$addr = $m[1];
				if(isset($m[2]) && $m[2] !== '') { $pmin = (int)$m[2]; $pmax = (isset($m[3]) && $m[3] !== '') ? (int)$m[3] : $pmin; }
			} elseif(substr_count($line, ':') === 1 && preg_match('/^([^:]+):([0-9]{1,5})(?:-([0-9]{1,5}))?$/D', $line, $m)) {
				$addr = $m[1];
				$pmin = (int)$m[2];
				$pmax = (isset($m[3]) && $m[3] !== '') ? (int)$m[3] : $pmin;
			}
			if($pmin < 1 || $pmax > 65535 || $pmin > $pmax) { $errors[] = $line; continue; }
			$cidr = self::normalize_cidr($addr);
			if($cidr !== false) {
				$out[] = array('net' => $cidr, 'host' => null, 'pmin' => $pmin, 'pmax' => $pmax);
				continue;
			}
			$host = self::normalize_host($addr);
			if($host !== false) {
				$out[] = array('net' => null, 'host' => $host, 'pmin' => $pmin, 'pmax' => $pmax);
				continue;
			}
			$errors[] = $line;
		}
		return $out;
	}

	/**
	 * Decides whether a non admin user may use the target host:port.
	 *
	 * $policy = array(
	 *   'allowlist' => parse_allowlist() result,
	 *   'owned_local_ports' => array of ports on the loopback interface that belong to the user
	 *                          (containers of the user's websites),
	 *   'resolver' => optional callable($host) returning IPs (tests)
	 * )
	 *
	 * Returns array(true, '') or array(false, reason_key).
	 */
	public static function check_target_policy($host, $port, $policy) {
		$port = (int)$port;
		$allowlist = isset($policy['allowlist']) ? $policy['allowlist'] : array();
		// 1. host names listed literally
		foreach($allowlist as $e) {
			if($e['host'] !== null && $e['host'] === $host && $port >= $e['pmin'] && $port <= $e['pmax']) return array(true, '');
		}
		// Host names are only allowed when the admin lists them literally: nginx resolves a name again on every
		// reload, so a name that resolves to a public address today could point to an internal one tomorrow
		// (DNS rebinding). IP addresses are checked once and stay what they are.
		if(!self::is_ip($host)) return array(false, 'target_name_not_allowed');
		$resolver = (isset($policy['resolver']) && is_callable($policy['resolver'])) ? $policy['resolver'] : array(__CLASS__, 'resolve_host');
		$ips = call_user_func($resolver, $host);
		if(empty($ips)) return array(false, 'target_unresolvable');
		$owned = isset($policy['owned_local_ports']) ? array_map('intval', $policy['owned_local_ports']) : array();
		foreach($ips as $ip) {
			$ok = false;
			if(self::ip_is_public($ip)) $ok = true;
			if(!$ok && in_array($port, $owned, true) && (self::ip_in_cidr($ip, '127.0.0.0/8') || $ip === '::1')) $ok = true;
			if(!$ok) {
				foreach($allowlist as $e) {
					if($e['net'] !== null && self::ip_in_cidr($ip, $e['net']) && $port >= $e['pmin'] && $port <= $e['pmax']) { $ok = true; break; }
				}
			}
			// every address the name resolves to must be allowed, otherwise a DNS answer could switch to an internal one
			if(!$ok) return array(false, 'target_not_allowed');
		}
		return array(true, '');
	}

	// ------------------------------------------------------------------ record validation

	/**
	 * Validates the proxy settings of a record (the part that ends up in the nginx config).
	 * $in is an array as posted by the panel (decoded JSON), $mode 'host' or 'site'.
	 * $opts: 'is_admin' (bool), 'policy' (see check_target_policy), 'check_policy' (bool, default !is_admin),
	 *        'existing_users' (array user => hash) to keep hashes for users posted without password,
	 *        'hash_password' (callable) - defaults to password_hash bcrypt.
	 * Returns array($clean, $errors) where $errors is a list of array(key, param).
	 */
	public static function validate_settings($in, $mode, $opts = array()) {
		$errors = array();
		$is_admin = !empty($opts['is_admin']);
		$check_policy = isset($opts['check_policy']) ? (bool)$opts['check_policy'] : !$is_admin;
		$policy = isset($opts['policy']) ? $opts['policy'] : array();
		$clean = array();

		$yn = function($v) { return ($v === true || $v === 'y' || $v === 1 || $v === '1' || $v === 'on') ? 'y' : 'n'; };

		if($mode === 'host') {
			$scheme = self::valid_scheme(isset($in['forward_scheme']) ? $in['forward_scheme'] : 'http');
			if($scheme === false) $errors[] = array('err_scheme', '');
			$host = self::normalize_host(isset($in['forward_host']) ? $in['forward_host'] : '');
			if($host === false) $errors[] = array('err_forward_host', '');
			$port = self::valid_port(isset($in['forward_port']) ? $in['forward_port'] : '');
			if($port === false) $errors[] = array('err_forward_port', '');
			if($scheme !== false && $host !== false && $port !== false && $check_policy) {
				list($ok, $why) = self::check_target_policy($host, $port, $policy);
				if(!$ok) $errors[] = array('err_'.$why, $host.':'.$port);
			}
			$clean['forward_scheme'] = $scheme ?: 'http';
			$clean['forward_host'] = $host ?: '';
			$clean['forward_port'] = $port ?: 0;
			$clean['websockets'] = $yn(isset($in['websockets']) ? $in['websockets'] : 'n');
			$clean['cache_assets'] = $yn(isset($in['cache_assets']) ? $in['cache_assets'] : 'n');
			$clean['block_exploits'] = $yn(isset($in['block_exploits']) ? $in['block_exploits'] : 'n');
			$clean['hsts'] = $yn(isset($in['hsts']) ? $in['hsts'] : 'n');
			$clean['hsts_subdomains'] = $yn(isset($in['hsts_subdomains']) ? $in['hsts_subdomains'] : 'n');
			$mb = isset($in['max_body_mb']) ? $in['max_body_mb'] : 2000;
			if(!is_numeric($mb) || (int)$mb < 0 || (int)$mb > 102400 || (string)(int)$mb !== trim((string)$mb)) {
				$errors[] = array('err_max_body', '');
				$mb = 2000;
			}
			$clean['max_body_mb'] = (int)$mb;
			$clean['pass_auth'] = $yn(isset($in['pass_auth']) ? $in['pass_auth'] : 'n');

			// access
			$clean['auth_realm'] = isset($in['auth_realm']) ? trim((string)$in['auth_realm']) : '';
			if($clean['auth_realm'] === '') $clean['auth_realm'] = 'Restricted';
			if(!preg_match('/^[\p{L}\p{N} ._,:()\-]{1,64}$/uD', $clean['auth_realm'])) {
				$errors[] = array('err_auth_realm', '');
				$clean['auth_realm'] = 'Restricted';
			}
			list($users, $uerr) = self::validate_users(isset($in['auth_users']) ? $in['auth_users'] : array(), $opts);
			$errors = array_merge($errors, $uerr);
			$clean['auth_users'] = $users;
			list($rules, $rerr) = self::validate_rules(isset($in['access_rules']) ? $in['access_rules'] : array());
			$errors = array_merge($errors, $rerr);
			$clean['access_rules'] = $rules;
			$clean['access_default'] = (isset($in['access_default']) && $in['access_default'] === 'deny') ? 'deny' : 'allow';
			$clean['satisfy'] = (isset($in['satisfy']) && $in['satisfy'] === 'any') ? 'any' : 'all';
			if($clean['access_default'] === 'deny' && empty($rules) && empty($users)) {
				$errors[] = array('err_deny_all_nothing_allowed', '');
			}

			$advanced = isset($in['advanced']) ? str_replace(array("\r\n", "\r"), "\n", (string)$in['advanced']) : '';
			if(trim($advanced) !== '' && !$is_admin) {
				$errors[] = array('err_advanced_admin_only', '');
				$advanced = '';
			}
			if(strlen($advanced) > self::MAX_ADVANCED) $errors[] = array('err_advanced_too_long', '');
			if($advanced !== '' && !self::braces_balanced($advanced)) $errors[] = array('err_advanced_braces', '');
			if($advanced !== '' && preg_match('/^\s*server\s*\{/mi', $advanced)) $errors[] = array('err_advanced_server', '');
			$clean['advanced'] = trim($advanced) === '' ? '' : rtrim($advanced);
		}

		list($locations, $lerr) = self::validate_locations(isset($in['locations']) ? $in['locations'] : array(), $mode, $check_policy, $policy);
		$errors = array_merge($errors, $lerr);
		$clean['locations'] = $locations;
		if($mode === 'site' && empty($locations)) {
			// allowed: an empty list removes the include
		}
		return array($clean, $errors);
	}

	public static function validate_users($users, $opts = array()) {
		$errors = array();
		$out = array();
		if(!is_array($users)) return array(array(), array(array('err_users', '')));
		if(count($users) > self::MAX_USERS) $errors[] = array('err_too_many_users', (string)self::MAX_USERS);
		$existing = isset($opts['existing_users']) && is_array($opts['existing_users']) ? $opts['existing_users'] : array();
		$hasher = isset($opts['hash_password']) && is_callable($opts['hash_password']) ? $opts['hash_password'] : function($pw) { return password_hash($pw, PASSWORD_BCRYPT); };
		$seen = array();
		foreach(array_slice($users, 0, self::MAX_USERS) as $u) {
			if(!is_array($u)) { $errors[] = array('err_users', ''); continue; }
			$name = isset($u['user']) ? trim((string)$u['user']) : '';
			if($name === '' ) continue;
			if(!self::valid_username($name)) { $errors[] = array('err_username', $name); continue; }
			if(isset($seen[strtolower($name)])) { $errors[] = array('err_username_duplicate', $name); continue; }
			$seen[strtolower($name)] = true;
			$pw = isset($u['password']) ? (string)$u['password'] : '';
			if($pw !== '') {
				if(strlen($pw) < 8 || strlen($pw) > 72) { $errors[] = array('err_password_length', $name); continue; }
				$hash = call_user_func($hasher, $pw);
			} elseif(isset($u['hash']) && is_string($u['hash']) && self::valid_hash($u['hash'])) {
				// a hash that was stored before (server side regeneration)
				$hash = $u['hash'];
			} elseif(isset($existing[$name])) {
				$hash = $existing[$name];
			} else {
				$errors[] = array('err_password_missing', $name);
				continue;
			}
			$out[] = array('user' => $name, 'hash' => $hash);
		}
		return array($out, $errors);
	}

	/** bcrypt ($2y$/$2b$) or apr1 hashes only - never plain text, never characters that break the file. */
	public static function valid_hash($hash) {
		return is_string($hash) && (preg_match('#^\$2[aby]\$[0-9]{2}\$[./A-Za-z0-9]{53}$#D', $hash) || preg_match('#^\$apr1\$[./A-Za-z0-9]{1,8}\$[./A-Za-z0-9]{22}$#D', $hash));
	}

	public static function validate_rules($rules) {
		$errors = array();
		$out = array();
		if(!is_array($rules)) return array(array(), array(array('err_rules', '')));
		if(count($rules) > self::MAX_RULES) $errors[] = array('err_too_many_rules', (string)self::MAX_RULES);
		foreach(array_slice($rules, 0, self::MAX_RULES) as $r) {
			if(!is_array($r)) { $errors[] = array('err_rules', ''); continue; }
			$addr = isset($r['addr']) ? trim((string)$r['addr']) : '';
			if($addr === '') continue;
			$action = (isset($r['action']) && $r['action'] === 'deny') ? 'deny' : 'allow';
			$cidr = self::normalize_cidr($addr);
			if($cidr === false) { $errors[] = array('err_rule_addr', $addr); continue; }
			$out[] = array('action' => $action, 'addr' => $cidr);
		}
		return array($out, $errors);
	}

	public static function validate_locations($locations, $mode, $check_policy, $policy) {
		$errors = array();
		$out = array();
		if(!is_array($locations)) return array(array(), array(array('err_locations', '')));
		if(count($locations) > self::MAX_LOCATIONS) $errors[] = array('err_too_many_locations', (string)self::MAX_LOCATIONS);
		$seen = array();
		foreach(array_slice($locations, 0, self::MAX_LOCATIONS) as $l) {
			if(!is_array($l)) { $errors[] = array('err_locations', ''); continue; }
			$raw_path = isset($l['path']) ? trim((string)$l['path']) : '';
			$raw_host = isset($l['host']) ? trim((string)$l['host']) : '';
			if($raw_path === '' && $raw_host === '') continue; // empty row
			$path = self::normalize_path($raw_path);
			if($path === false) { $errors[] = array('err_location_path', $raw_path); continue; }
			if($path === '/') { $errors[] = array($mode === 'site' ? 'err_location_root_site' : 'err_location_root', $path); continue; }
			if(self::is_reserved_path($path)) { $errors[] = array('err_location_reserved', $path); continue; }
			if(isset($seen[$path])) { $errors[] = array('err_location_duplicate', $path); continue; }
			$seen[$path] = true;
			$scheme = self::valid_scheme(isset($l['scheme']) ? $l['scheme'] : 'http');
			$host = self::normalize_host($raw_host);
			$port = self::valid_port(isset($l['port']) ? $l['port'] : '');
			$tpath = self::normalize_target_path(isset($l['target_path']) ? $l['target_path'] : '');
			if($scheme === false || $host === false || $port === false || $tpath === false) {
				$errors[] = array('err_location_target', $path);
				continue;
			}
			if($check_policy) {
				list($ok, $why) = self::check_target_policy($host, $port, $policy);
				if(!$ok) { $errors[] = array('err_'.$why, $host.':'.$port); continue; }
			}
			$ws = isset($l['websockets']) ? $l['websockets'] : 'n';
			$out[] = array(
				'path' => $path,
				'scheme' => $scheme,
				'host' => $host,
				'port' => $port,
				'target_path' => $tpath,
				'websockets' => ($ws === true || $ws === 'y' || $ws === '1' || $ws === 1) ? 'y' : 'n',
			);
		}
		return array($out, $errors);
	}

	/** Rough check for admin directives: braces balanced outside quotes and comments. */
	public static function braces_balanced($text) {
		$depth = 0;
		$len = strlen($text);
		$quote = '';
		for($i = 0; $i < $len; $i++) {
			$c = $text[$i];
			if($quote !== '') {
				if($c === '\\') { $i++; continue; }
				if($c === $quote) $quote = '';
				continue;
			}
			if($c === '#') { while($i < $len && $text[$i] !== "\n") $i++; continue; }
			if($c === '"' || $c === "'") { $quote = $c; continue; }
			if($c === '{') $depth++;
			if($c === '}') { $depth--; if($depth < 0) return false; }
		}
		return $depth === 0 && $quote === '';
	}

	/**
	 * Names of the directives at the top level of the admin text (not inside nested blocks), plus the
	 * header names of proxy_set_header / add_header. Used to leave out generated directives the admin
	 * redefines - a second proxy_read_timeout in the same location would make nginx refuse the config.
	 */
	public static function advanced_overrides($text) {
		$out = array('directives' => array(), 'proxy_headers' => array(), 'add_headers' => array());
		$depth = 0;
		foreach(preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
			$t = trim(preg_replace('/(^|\s)#.*$/', '', $line));
			if($t === '') continue;
			if($depth === 0 && preg_match('/^([a-z_][a-z0-9_]*)\s*(.*)$/i', $t, $m)) {
				$name = strtolower($m[1]);
				$out['directives'][$name] = true;
				if(($name === 'proxy_set_header' || $name === 'add_header') && preg_match('/^"?([A-Za-z0-9_-]+)"?/', $m[2], $h)) {
					$out[$name === 'proxy_set_header' ? 'proxy_headers' : 'add_headers'][strtolower($h[1])] = true;
				}
			}
			$depth += substr_count($t, '{') - substr_count($t, '}');
			if($depth < 0) $depth = 0;
		}
		return $out;
	}

	// ------------------------------------------------------------------ JSON helpers (DB columns)

	public static function json_list($json) {
		if(is_array($json)) return $json;
		if(!is_string($json) || $json === '') return array();
		$v = json_decode($json, true);
		return is_array($v) ? $v : array();
	}

	public static function to_json($v) {
		return json_encode(array_values($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	/** Builds the settings array from a DB row of proxyhosts_host (JSON columns decoded). */
	public static function row_to_settings($row) {
		$s = $row;
		$s['locations'] = self::json_list(isset($row['locations']) ? $row['locations'] : '');
		$s['auth_users'] = self::json_list(isset($row['auth_users']) ? $row['auth_users'] : '');
		$s['access_rules'] = self::json_list(isset($row['access_rules']) ? $row['access_rules'] : '');
		return $s;
	}

	// ------------------------------------------------------------------ nginx generation

	public static function htpasswd_path($domain_id) {
		return self::ETC_DIR.'/htpasswd/'.(int)$domain_id;
	}

	public static function site_include_path($domain_id) {
		return self::ETC_DIR.'/sites/'.(int)$domain_id.'.conf';
	}

	/** Content of the htpasswd file. Only validated users and hashes. */
	public static function htpasswd_content($users) {
		$out = '';
		foreach($users as $u) {
			if(!isset($u['user'], $u['hash']) || !self::valid_username($u['user']) || !self::valid_hash($u['hash'])) continue;
			$out .= $u['user'].':'.$u['hash']."\n";
		}
		return $out;
	}

	private static function proxy_lines($scheme, $host, $port, $target_path, $websockets, $indent, $strip_auth, $over = null) {
		$lines = self::proxy_lines_raw($scheme, $host, $port, $target_path, $websockets, $indent, $strip_auth);
		if(!$over) return $lines;
		$single = array('proxy_http_version', 'proxy_read_timeout', 'proxy_send_timeout', 'proxy_ssl_server_name');
		$out = array();
		foreach($lines as $l) {
			$t = trim($l);
			$name = strtolower(strtok($t, " \t;"));
			if(in_array($name, $single, true) && isset($over['directives'][$name])) continue;
			if($name === 'proxy_set_header' && preg_match('/^proxy_set_header\s+([A-Za-z0-9_-]+)/', $t, $m) && isset($over['proxy_headers'][strtolower($m[1])])) continue;
			$out[] = $l;
		}
		return $out;
	}

	private static function proxy_lines_raw($scheme, $host, $port, $target_path, $websockets, $indent, $strip_auth) {
		$i = $indent;
		$url = $scheme.'://'.self::url_host($host).':'.(int)$port.$target_path;
		$l = array();
		$l[] = $i.'proxy_pass '.$url.';';
		$l[] = $i.'proxy_http_version 1.1;';
		$l[] = $i.'proxy_set_header Host $host;';
		$l[] = $i.'proxy_set_header X-Real-IP $remote_addr;';
		$l[] = $i.'proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;';
		$l[] = $i.'proxy_set_header X-Forwarded-Proto $scheme;';
		$l[] = $i.'proxy_set_header X-Forwarded-Host $host;';
		$l[] = $i.'proxy_set_header X-Forwarded-Port $server_port;';
		if($websockets === 'y') {
			$l[] = $i.'proxy_set_header Upgrade $http_upgrade;';
			$l[] = $i.'proxy_set_header Connection $proxyhosts_connection_upgrade;';
			$l[] = $i.'proxy_read_timeout 3600s;';
			$l[] = $i.'proxy_send_timeout 3600s;';
		}
		if($strip_auth) $l[] = $i.'proxy_set_header Authorization "";';
		if($scheme === 'https') {
			$l[] = $i.'proxy_ssl_server_name on;';
		}
		return $l;
	}

	private static function access_lines($s, $domain_id, $indent) {
		$l = array();
		$i = $indent;
		$rules = isset($s['access_rules']) ? $s['access_rules'] : array();
		$users = isset($s['auth_users']) ? $s['auth_users'] : array();
		$default = isset($s['access_default']) ? $s['access_default'] : 'allow';
		$has_ip = !empty($rules) || $default === 'deny';
		$has_auth = !empty($users);
		if($has_ip && $has_auth) $l[] = $i.'satisfy '.((isset($s['satisfy']) && $s['satisfy'] === 'any') ? 'any' : 'all').';';
		foreach($rules as $r) {
			$l[] = $i.($r['action'] === 'deny' ? 'deny' : 'allow').' '.$r['addr'].';';
		}
		if($has_ip) $l[] = $i.($default === 'deny' ? 'deny all;' : 'allow all;');
		if($has_auth) {
			$realm = str_replace(array('"', '\\'), '', isset($s['auth_realm']) ? $s['auth_realm'] : 'Restricted');
			$l[] = $i.'auth_basic "'.$realm.'";';
			$l[] = $i.'auth_basic_user_file '.self::htpasswd_path($domain_id).';';
		}
		return $l;
	}

	private static function hsts_line($s, $indent) {
		if(!isset($s['hsts']) || $s['hsts'] !== 'y' || empty($s['_ssl'])) return array();
		return array($indent.'add_header Strict-Transport-Security "max-age=63072000'.((isset($s['hsts_subdomains']) && $s['hsts_subdomains'] === 'y') ? '; includeSubDomains' : '').'" always;');
	}

	/**
	 * nginx directives of a proxy host (mode "host"), written into web_domain.nginx_directives.
	 * $s: validated settings; $domain_id: web_domain id; $ssl: true if the website has SSL enabled.
	 * The ISPConfig location merge removes the template locations listed with "##delete##".
	 */
	public static function host_directives($s, $domain_id, $ssl) {
		$s['_ssl'] = (bool)$ssl;
		$strip_auth = !empty($s['auth_users']) && (!isset($s['pass_auth']) || $s['pass_auth'] !== 'y');
		$o = array();
		$o[] = '# managed by ISPConfig extension proxyhosts - changes here are overwritten, use the proxy host form';
		$o[] = 'client_max_body_size '.((int)$s['max_body_mb'] > 0 ? (int)$s['max_body_mb'].'m' : '0').';';
		foreach(self::$template_locations_to_delete as $loc) {
			$o[] = 'location '.$loc.' { ##delete##';
			$o[] = '}';
		}
		$main = array();
		$main[] = 'location ^~ / {';
		$in = '    ';
		$main = array_merge($main, self::access_lines($s, $domain_id, $in));
		if(isset($s['block_exploits']) && $s['block_exploits'] === 'y') $main[] = $in.'include '.self::ETC_DIR.'/block-exploits.conf;';
		$over = (isset($s['advanced']) && trim($s['advanced']) !== '') ? self::advanced_overrides($s['advanced']) : null;
		$main = array_merge($main, self::proxy_lines($s['forward_scheme'], $s['forward_host'], $s['forward_port'], '', $s['websockets'], $in, $strip_auth, $over));
		if(!$over || !isset($over['add_headers']['strict-transport-security'])) $main = array_merge($main, self::hsts_line($s, $in));
		if(isset($s['cache_assets']) && $s['cache_assets'] === 'y') {
			$in2 = '        ';
			$main[] = $in.'location ~* '.self::ASSET_REGEX.' {';
			if(isset($s['block_exploits']) && $s['block_exploits'] === 'y') $main[] = $in2.'include '.self::ETC_DIR.'/block-exploits.conf;';
			$main[] = $in2.'proxy_pass '.$s['forward_scheme'].'://'.self::url_host($s['forward_host']).':'.(int)$s['forward_port'].';';
			$main[] = $in2.'proxy_cache proxyhosts_assets;';
			$main[] = $in2.'proxy_cache_key "$scheme$host$request_uri";';
			$main[] = $in2.'proxy_cache_valid 200 301 302 60m;';
			$main[] = $in2.'proxy_cache_use_stale error timeout updating http_500 http_502 http_503 http_504;';
			$main[] = $in2.'add_header X-Proxy-Cache $upstream_cache_status;';
			foreach(self::hsts_line($s, $in2) as $h) $main[] = $h;
			$main[] = $in.'}';
		}
		if(isset($s['advanced']) && trim($s['advanced']) !== '') {
			$main[] = $in.'# advanced (admin)';
			foreach(explode("\n", str_replace(array("\r\n", "\r"), "\n", $s['advanced'])) as $line) {
				$main[] = $in.rtrim($line);
			}
		}
		$main[] = '}';
		$o = array_merge($o, $main);
		foreach($s['locations'] as $loc) {
			$o[] = 'location ^~ '.$loc['path'].' {';
			$o = array_merge($o, self::access_lines($s, $domain_id, $in));
			if(isset($s['block_exploits']) && $s['block_exploits'] === 'y') $o[] = $in.'include '.self::ETC_DIR.'/block-exploits.conf;';
			$o = array_merge($o, self::proxy_lines($loc['scheme'], $loc['host'], $loc['port'], $loc['target_path'], $loc['websockets'], $in, $strip_auth));
			$o = array_merge($o, self::hsts_line($s, $in));
			$o[] = '}';
		}
		return implode("\n", $o)."\n";
	}

	/**
	 * Include file for a normal website (mode "site"): only the proxy locations.
	 * Written by the server plugin to site_include_path().
	 */
	public static function site_include($s, $domain_id) {
		$o = array();
		$o[] = '# ISPConfig extension proxyhosts - reverse proxy locations of website '.(int)$domain_id;
		$o[] = '# generated, do not edit - changes are overwritten';
		foreach($s['locations'] as $loc) {
			$o[] = 'location ^~ '.$loc['path'].' {';
			$o = array_merge($o, self::proxy_lines($loc['scheme'], $loc['host'], $loc['port'], $loc['target_path'], $loc['websockets'], '    ', false));
			$o[] = '}';
		}
		return implode("\n", $o)."\n";
	}

	/** Name of the internal directive snippets, followed by " #<domain_id>" (one per website). */
	const SNIPPET_NAME = 'proxyhosts: Reverse-Proxy-Locations (intern)';

	public static function snippet_name($domain_id) {
		return self::SNIPPET_NAME.' #'.(int)$domain_id;
	}

	/**
	 * Content of the directive snippet that includes the file of one website.
	 *
	 * One snippet per website with the id written out: up to 1.0.0 a single snippet with
	 * <tmpl_var name='domain_id'> served all websites, but ISPConfig 3.3.3 writes snippets into
	 * the vhost as text and no longer processes template tags. The include then matched no file
	 * (the [.] glob makes that no error for nginx) and the locations were silently gone.
	 */
	public static function snippet_content($domain_id) {
		return "include ".self::ETC_DIR."/sites/".(int)$domain_id."[.]conf;";
	}

	/** Folder used for the folder directive snippet line (ISPConfig creates it in web/). */
	const SNIPPET_FOLDER = '.proxyhosts';

	/**
	 * Adds or removes the line "<folder>:<snippet_id>" in a folder_directive_snippets value.
	 * Other lines of the admin stay untouched.
	 */
	public static function folder_snippets_set($value, $snippet_id, $enable) {
		$lines = preg_split('/\r\n|\r|\n/', (string)$value);
		$out = array();
		$prefix = self::SNIPPET_FOLDER.':';
		foreach($lines as $line) {
			$t = trim($line);
			if($t === '') continue;
			if(strpos($t, $prefix) === 0 || preg_match('#^/?'.preg_quote(self::SNIPPET_FOLDER, '#').'/?:#', $t)) continue;
			$out[] = $t;
		}
		if($enable) $out[] = $prefix.(int)$snippet_id;
		return implode("\n", $out);
	}

	// ------------------------------------------------------------------ reachability

	/**
	 * Connects to the target and sends a HEAD request for "/".
	 * Returns array('ok' => bool (TCP connect and HTTP answer), 'tcp' => bool, 'code' => int,
	 * 'ms' => int, 'error' => string). TLS certificates of the backend are not verified
	 * (same as nginx proxy_pass without proxy_ssl_verify).
	 */
	public static function probe($scheme, $host, $port, $timeout = 3.0, $host_header = '') {
		$res = array('ok' => false, 'tcp' => false, 'code' => 0, 'ms' => 0, 'error' => '');
		$scheme = self::valid_scheme($scheme);
		$host = self::normalize_host($host);
		$port = self::valid_port($port);
		if($scheme === false || $host === false || $port === false) { $res['error'] = 'invalid target'; return $res; }
		$start = microtime(true);
		$ctx = stream_context_create(array('ssl' => array(
			'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true,
			'SNI_enabled' => !self::is_ip($host), 'peer_name' => $host,
		)));
		$errno = 0; $errstr = '';
		$fp = @stream_socket_client('tcp://'.self::url_host($host).':'.$port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
		if(!$fp) {
			$res['ms'] = (int)round((microtime(true) - $start) * 1000);
			$res['error'] = $errstr !== '' ? $errstr : 'connection failed';
			return $res;
		}
		$res['tcp'] = true;
		stream_set_timeout($fp, (int)ceil($timeout));
		if($scheme === 'https') {
			$ok = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
			if(!$ok) {
				fclose($fp);
				$res['ms'] = (int)round((microtime(true) - $start) * 1000);
				$res['error'] = 'TLS handshake failed';
				return $res;
			}
		}
		$hh = ($host_header !== '' && self::normalize_domain($host_header) !== false) ? $host_header : self::url_host($host);
		@fwrite($fp, "HEAD / HTTP/1.1\r\nHost: ".$hh."\r\nUser-Agent: ISPConfig-proxyhosts/".self::VERSION."\r\nAccept: */*\r\nConnection: close\r\n\r\n");
		$line = @fgets($fp, 512);
		$meta = stream_get_meta_data($fp);
		fclose($fp);
		$res['ms'] = (int)round((microtime(true) - $start) * 1000);
		if($line !== false && preg_match('#^HTTP/[0-9.]+ ([0-9]{3})#', $line, $m)) {
			$res['code'] = (int)$m[1];
			$res['ok'] = true;
		} else {
			$res['error'] = !empty($meta['timed_out']) ? 'no HTTP answer (timeout)' : 'no HTTP answer';
		}
		return $res;
	}

	// ------------------------------------------------------------------ domain list (chips)

	/**
	 * Splits the domain chips of the form into the main domain, the ISPConfig "subdomain" setting
	 * and the alias domains.
	 *   example.de, www.example.de      -> example.de, subdomain www, no alias
	 *   example.de, *.example.de        -> example.de, subdomain *
	 *   app.example.de, app2.example.de -> app.example.de, alias app2.example.de
	 * Returns array('domain' => ..., 'subdomain' => 'none'|'www'|'*', 'aliases' => array(), 'errors' => array()).
	 */
	public static function split_domains($chips) {
		$res = array('domain' => '', 'subdomain' => 'none', 'aliases' => array(), 'errors' => array());
		if(!is_array($chips)) $chips = preg_split('/[\s,]+/', (string)$chips);
		$list = array();
		foreach($chips as $c) {
			if(!is_string($c) || trim($c) === '') continue;
			$d = self::normalize_domain($c, true);
			if($d === false) { $res['errors'][] = array('err_domain', trim($c)); continue; }
			if(!in_array($d, $list, true)) $list[] = $d;
		}
		if(empty($list)) { $res['errors'][] = array('err_domain_missing', ''); return $res; }
		if(count($list) > self::MAX_DOMAINS) { $res['errors'][] = array('err_too_many_domains', (string)self::MAX_DOMAINS); return $res; }
		$main = $list[0];
		if(substr($main, 0, 2) === '*.') {
			$main = substr($main, 2);
			$res['subdomain'] = '*';
			$list[0] = $main;
			if(count(array_keys($list, $main)) > 1) $list = array_values(array_unique($list));
		}
		if(strpos($main, 'www.') === 0 && in_array(substr($main, 4), $list, true)) {
			// "www.example.de, example.de" -> main example.de
			$main = substr($main, 4);
		}
		$res['domain'] = $main;
		foreach($list as $d) {
			if($d === $main) continue;
			if($d === 'www.'.$main) { if($res['subdomain'] === 'none') $res['subdomain'] = 'www'; continue; }
			if($d === '*.'.$main) { $res['subdomain'] = '*'; continue; }
			if(substr($d, 0, 2) === '*.') { $res['errors'][] = array('err_wildcard_alias', $d); continue; }
			if($res['subdomain'] === '*' && substr($d, -strlen('.'.$main)) === '.'.$main && strpos(substr($d, 0, -strlen('.'.$main)), '.') === false) {
				// covered by *.main already
				continue;
			}
			$res['aliases'][] = $d;
		}
		return $res;
	}

	/** Inverse of split_domains for display: main, www/*, aliases. */
	public static function join_domains($domain, $subdomain, $aliases) {
		$out = array($domain);
		if($subdomain === 'www') $out[] = 'www.'.$domain;
		if($subdomain === '*') $out[] = '*.'.$domain;
		foreach($aliases as $a) $out[] = $a;
		return $out;
	}
}
