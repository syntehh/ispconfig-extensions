<?php
/**
 * ISPConfig extension "localca" - helpers shared by panel and server.
 * Works with any ISPConfig db object ($app->db in the panel, $app->dbmaster on the server).
 */

class localca_lib {

	const MAX_LEAF_DAYS = 825;     // Apple's limit for TLS server certificates (also for private CAs)
	const DEFAULT_LEAF_DAYS = 397;

	public static $defaults = array(
		'auto_new' => 'n',            // certificates for new websites without SSL
		'auto_redirect' => 'n',       // HTTP -> HTTPS redirect for automatically issued certificates
		'auto_from_id' => '0',        // only websites with a higher domain_id are issued automatically
		'leaf_days' => '397',
		'renew_days' => '30',
		'trust_servers' => 'y',       // install the CA into the trust store of every ISPConfig server
		'ca_request' => '',           // JSON: CA creation requested in the panel
		'ca_error' => '',
	);

	/* ---------------------------------------------------------------- settings */

	public static function settings($db) {
		$s = self::$defaults;
		$rows = $db->queryAllRecords('SELECT name, value FROM localca_setting');
		foreach((array)$rows as $r) $s[$r['name']] = (string)$r['value'];
		return $s;
	}

	public static function set_setting($db, $name, $value) {
		$db->query('INSERT INTO localca_setting (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', $name, (string)$value);
	}

	public static function active_ca($db) {
		$r = $db->queryOneRecord("SELECT * FROM localca_ca WHERE active = 'y' ORDER BY id DESC LIMIT 1");
		return $r ? $r : null;
	}

	/* ---------------------------------------------------------------- names */

	public static function ascii($name) {
		$name = strtolower(trim((string)$name));
		if($name !== '' && preg_match('/[^\x20-\x7e]/', $name) && function_exists('idn_to_ascii')) {
			$a = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
			if($a !== false) $name = $a;
		}
		return rtrim($name, '.');
	}

	public static function valid_dns_name($name, $allow_wildcard = false) {
		if($allow_wildcard && strpos($name, '*.') === 0) $name = substr($name, 2);
		if(strlen($name) > 253 || $name === '') return false;
		foreach(explode('.', $name) as $label) {
			if(!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label)) return false;
		}
		return true;
	}

	/** constraints from a text field: one domain per line / comma separated -> sorted unique list */
	public static function parse_constraints($text, &$invalid = array()) {
		$out = array();
		$invalid = array();
		foreach(preg_split('/[\s,;]+/', (string)$text) as $c) {
			$c = self::ascii(ltrim(trim($c), '*.'));
			if($c === '') continue;
			if(!self::valid_dns_name($c)) { $invalid[] = $c; continue; }
			$out[$c] = true;
		}
		$out = array_keys($out);
		sort($out);
		return $out;
	}

	public static function constraints_of($ca) {
		if(!$ca) return array();
		$c = json_decode((string)$ca['constraints'], true);
		return is_array($c) ? $c : array();
	}

	/** RFC 5280 dNSName constraint: the name itself or any name below it */
	public static function name_allowed($name, $constraints) {
		if(empty($constraints)) return true;
		$n = (strpos($name, '*.') === 0) ? substr($name, 2) : $name;
		foreach($constraints as $c) {
			if($n === $c || substr($n, -strlen($c) - 1) === '.'.$c) return true;
		}
		return false;
	}

	/** proposals for the name constraints: registrable part of the existing websites, local TLDs as a whole */
	public static function suggest_constraints($db) {
		$local = array('test', 'lan', 'local', 'internal', 'intern', 'home', 'localdomain', 'corp', 'example', 'invalid', 'localhost');
		$out = array();
		$rows = $db->queryAllRecords("SELECT domain FROM web_domain WHERE type IN ('vhost','vhostsubdomain','vhostalias','alias','subdomain')");
		foreach((array)$rows as $r) {
			$d = self::ascii($r['domain']);
			if(!self::valid_dns_name($d)) continue;
			$parts = explode('.', $d);
			$tld = end($parts);
			if(in_array($tld, $local) || $d == 'home.arpa' || substr($d, -10) == '.home.arpa') {
				$out[(substr($d, -10) == '.home.arpa' ? 'home.arpa' : $tld)] = true;
			} elseif(count($parts) >= 2) {
				$n = 2;
				// second level registries like co.uk, com.au, or.at
				if(count($parts) >= 3 && in_array($parts[count($parts) - 2], array('co', 'com', 'org', 'net', 'or', 'ac', 'gv', 'gov', 'edu'))) $n = 3;
				$out[implode('.', array_slice($parts, -$n))] = true;
			}
		}
		$out = array_keys($out);
		sort($out);
		return $out;
	}

	/**
	 * All host names of a website for its certificate: the domain, www / wildcard (auto subdomain),
	 * active alias domains and subdomains (with their auto subdomain).
	 * Returns array('names' => [...], 'skipped' => [...]) with names inside the constraints only.
	 */
	public static function website_names($db, $web, $constraints) {
		$names = array();
		$add = function($domain, $sub) use (&$names) {
			$d = localca_lib::ascii($domain);
			if(!localca_lib::valid_dns_name($d)) return;
			$names[$d] = true;
			if($sub == 'www') $names['www.'.$d] = true;
			elseif($sub == '*') $names['*.'.$d] = true;
		};
		$add($web['domain'], isset($web['subdomain']) ? $web['subdomain'] : 'none');
		if($web['type'] == 'vhost' || $web['type'] == 'vhostalias' || $web['type'] == 'vhostsubdomain') {
			$rows = $db->queryAllRecords("SELECT domain, subdomain, type FROM web_domain WHERE parent_domain_id = ? AND type IN ('alias','subdomain') AND active = 'y'", $web['domain_id']);
			foreach((array)$rows as $r) $add($r['domain'], $r['type'] == 'alias' ? $r['subdomain'] : 'none');
		}
		// a wildcard covers the www name of the same domain
		foreach(array_keys($names) as $n) {
			if(strpos($n, 'www.') === 0 && isset($names['*.'.substr($n, 4)])) unset($names[$n]);
		}
		$ok = array();
		$skipped = array();
		foreach(array_keys($names) as $n) {
			if(self::name_allowed($n, $constraints)) $ok[] = $n; else $skipped[] = $n;
		}
		// primary domain first, rest sorted
		$primary = self::ascii($web['domain']);
		usort($ok, function($a, $b) use ($primary) {
			if($a === $primary) return -1;
			if($b === $primary) return 1;
			return strcmp($a, $b);
		});
		sort($skipped);
		return array('names' => array_slice($ok, 0, 100), 'skipped' => $skipped);
	}

	public static function same_names($a, $b) {
		$a = (array)$a; $b = (array)$b;
		sort($a); sort($b);
		return $a === $b;
	}

	public static function fingerprint($pem, $algo = 'sha256') {
		$pem = trim((string)$pem);
		if($pem === '' || !function_exists('openssl_x509_fingerprint')) return '';
		// only the first certificate (ssl_cert may be followed by a chain)
		if(preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m)) $pem = $m[0];
		$fp = @openssl_x509_fingerprint($pem, $algo);
		return $fp ? strtoupper($fp) : '';
	}

	public static function format_fp($fp) {
		return implode(':', str_split(strtoupper((string)$fp), 2));
	}
}
