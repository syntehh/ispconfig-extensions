<?php

/*
 * ISPConfig extension "container"
 *
 * Parser and validator for the container definition fields. The same file is
 * installed into the interface (interface/lib/classes) and the server
 * (server/lib/classes), so the panel validates with exactly the rules the
 * server applies. Pure PHP, no dependencies on either side.
 */

class container_spec {

	const MAX_PORTS = 20;
	const MAX_ENV = 200;
	const MAX_VOLUMES = 20;

	/** English default messages; the panel can override them with set_messages() */
	private static $messages = array(
		'ports_too_many'  => 'Too many port mappings (max. %d).',
		'ports_invalid'   => 'Invalid port line: %s',
		'ports_range'     => 'Port out of range: %s',
		'ports_duplicate' => 'Duplicate container port: %s',
		'hostport_range'  => 'Host port %d is outside of the allowed range %d-%d.',
		'hostport_used'   => 'Host port %d is already in use.',
		'hostport_full'   => 'No free host port left in the range %d-%d.',
		'env_too_many'    => 'Too many environment variables (max. %d).',
		'env_invalid'     => 'Invalid environment line (KEY=VALUE expected): %s',
		'env_name'        => 'Invalid environment variable name: %s',
		'env_value'       => 'Invalid character in value of %s',
		'vol_too_many'    => 'Too many volumes (max. %d).',
		'vol_invalid'     => 'Invalid volume line (SOURCE:TARGET[:ro] expected): %s',
		'vol_mode'        => 'Invalid volume mode (ro or rw): %s',
		'vol_absolute'    => 'Absolute host paths are not allowed, use a path relative to the container data directory: %s',
		'vol_source'      => 'Invalid volume source: %s',
		'vol_target'      => 'Invalid volume target (absolute path in the container expected): %s',
		'vol_duplicate'   => 'Duplicate volume target: %s',
		'cmd_json'        => 'Invalid JSON array in command.',
		'cmd_strings'     => 'Command array may only contain strings.',
		'cmd_quote'       => 'Unterminated quote in command.',
		'cmd_too_many'    => 'Too many command arguments.',
	);

	/** Overrides messages, e.g. from the panel language file (keys spec_<name>) */
	public static function set_messages(array $wb) {
		foreach(self::$messages as $k => $v) {
			if(isset($wb['spec_'.$k]) && $wb['spec_'.$k] !== '') self::$messages[$k] = $wb['spec_'.$k];
		}
	}

	private static function msg($key) {
		$args = func_get_args();
		array_shift($args);
		return vsprintf(self::$messages[$key], $args);
	}

	/** Name of the container inside its website (DNS alias in the website network). */
	public static function valid_name($name) {
		return (bool)preg_match('/^[a-z0-9][a-z0-9_.-]{0,62}$/D', (string)$name);
	}

	/**
	 * Docker image reference: [registry[:port]/]path[:tag][@sha256:digest]
	 */
	public static function valid_image($image) {
		$image = (string)$image;
		if($image === '' || strlen($image) > 255) return false;
		$re = '~^'
			.'(?:(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?)(?:\.(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?))*(?::[0-9]{1,5})?/)?'
			.'[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*'
			.'(?:/[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*)*'
			.'(?::[A-Za-z0-9_][A-Za-z0-9_.-]{0,127})?'
			.'(?:@sha256:[a-f0-9]{64})?'
			.'$~D';
		return (bool)preg_match($re, $image);
	}

	/** Registry host part of an image reference, '' for Docker Hub. */
	public static function image_registry_host($image) {
		$first = explode('/', (string)$image, 2);
		if(count($first) < 2) return '';
		$h = $first[0];
		if(strpos($h, '.') !== false || strpos($h, ':') !== false || $h === 'localhost') return strtolower($h);
		return '';
	}

	public static function valid_registry_host($host) {
		return (bool)preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?)*(?::[0-9]{1,5})?$/D', (string)$host);
	}

	private static function lines($text) {
		$out = array();
		foreach(preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
			$line = trim($line);
			if($line === '' || $line[0] === '#') continue;
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * Ports field: one mapping per line
	 *   6379            container port, host port is assigned automatically
	 *   8080/tcp        with protocol (tcp|udp, default tcp)
	 *   20080:80        fixed host port (must be inside the server's port range)
	 * Returns array('items' => [ ['host'=>int,'container'=>int,'proto'=>str], ...], 'errors' => [...])
	 */
	public static function parse_ports($text) {
		$items = array();
		$errors = array();
		$seen = array();
		$lines = self::lines($text);
		if(count($lines) > self::MAX_PORTS) $errors[] = self::msg('ports_too_many', self::MAX_PORTS);
		foreach($lines as $line) {
			if(!preg_match('~^(?:([0-9]{1,5}):)?([0-9]{1,5})(?:/(tcp|udp))?$~iD', $line, $m)) {
				$errors[] = self::msg('ports_invalid', $line);
				continue;
			}
			$host = ($m[1] !== '') ? intval($m[1]) : 0;
			$cport = intval($m[2]);
			$proto = (isset($m[3]) && $m[3] !== '') ? strtolower($m[3]) : 'tcp';
			if($cport < 1 || $cport > 65535 || ($m[1] !== '' && ($host < 1 || $host > 65535))) {
				$errors[] = self::msg('ports_range', $line);
				continue;
			}
			$key = $cport.'/'.$proto;
			if(isset($seen[$key])) {
				$errors[] = self::msg('ports_duplicate', $key);
				continue;
			}
			$seen[$key] = true;
			$items[] = array('host' => $host, 'container' => $cport, 'proto' => $proto);
		}
		return array('items' => $items, 'errors' => $errors);
	}

	/** port_map field (computed by the panel): HOSTPORT:CONTAINERPORT/PROTO per line */
	public static function parse_port_map($text) {
		$items = array();
		foreach(self::lines($text) as $line) {
			if(preg_match('~^([0-9]{1,5}):([0-9]{1,5})/(tcp|udp)$~D', $line, $m)) {
				$h = intval($m[1]);
				$c = intval($m[2]);
				if($h >= 1 && $h <= 65535 && $c >= 1 && $c <= 65535) {
					$items[] = array('host' => $h, 'container' => $c, 'proto' => $m[3]);
				}
			}
		}
		return $items;
	}

	public static function format_port_map($items) {
		$out = array();
		foreach($items as $i) $out[] = intval($i['host']).':'.intval($i['container']).'/'.$i['proto'];
		return implode("\n", $out);
	}

	/**
	 * Assigns host ports.
	 * $requested   result items of parse_ports()
	 * $previous    items of the current port_map of this container (kept stable on edit)
	 * $used        host ports already used by other containers on the server
	 * Returns array('items' => [...], 'errors' => [...])
	 */
	public static function allocate_ports($requested, $previous, $used, $min, $max) {
		$min = intval($min);
		$max = intval($max);
		$errors = array();
		$taken = array();
		foreach($used as $p) $taken[intval($p)] = true;
		$prev = array();
		foreach($previous as $p) $prev[$p['container'].'/'.$p['proto']] = intval($p['host']);

		$result = array();
		// First pass: fixed host ports and ports kept from the previous mapping
		foreach($requested as $idx => $r) {
			$key = $r['container'].'/'.$r['proto'];
			$host = 0;
			if($r['host'] > 0) {
				$host = $r['host'];
				if($host < $min || $host > $max) {
					$errors[] = self::msg('hostport_range', $host, $min, $max);
					continue;
				}
				if(isset($taken[$host])) {
					$errors[] = self::msg('hostport_used', $host);
					continue;
				}
			} elseif(isset($prev[$key]) && $prev[$key] >= $min && $prev[$key] <= $max && !isset($taken[$prev[$key]])) {
				$host = $prev[$key];
			}
			if($host > 0) {
				$taken[$host] = true;
				$result[$idx] = array('host' => $host, 'container' => $r['container'], 'proto' => $r['proto']);
			}
		}
		// Second pass: free ports for the rest
		$next = $min;
		foreach($requested as $idx => $r) {
			if(isset($result[$idx]) || $r['host'] > 0) continue;
			while($next <= $max && isset($taken[$next])) $next++;
			if($next > $max) {
				$errors[] = self::msg('hostport_full', $min, $max);
				break;
			}
			$taken[$next] = true;
			$result[$idx] = array('host' => $next, 'container' => $r['container'], 'proto' => $r['proto']);
		}
		ksort($result);
		return array('items' => array_values($result), 'errors' => $errors);
	}

	/**
	 * Environment: KEY=VALUE per line, lines starting with # are comments.
	 * Returns array('items' => [KEY => VALUE], 'errors' => [...])
	 */
	public static function parse_env($text) {
		$items = array();
		$errors = array();
		$lines = self::lines($text);
		if(count($lines) > self::MAX_ENV) $errors[] = self::msg('env_too_many', self::MAX_ENV);
		foreach($lines as $line) {
			$pos = strpos($line, '=');
			if($pos === false) {
				$errors[] = self::msg('env_invalid', $line);
				continue;
			}
			$k = trim(substr($line, 0, $pos));
			$v = substr($line, $pos + 1);
			if(!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,127}$/D', $k)) {
				$errors[] = self::msg('env_name', $k);
				continue;
			}
			if(strpos($v, "\0") !== false) {
				$errors[] = self::msg('env_value', $k);
				continue;
			}
			$items[$k] = $v;
		}
		return array('items' => $items, 'errors' => $errors);
	}

	/**
	 * Volumes: SOURCE:TARGET[:ro|rw] per line
	 *   SOURCE relative path -> below <website>/private/containers/<name>/
	 *   SOURCE absolute path -> only if $allow_absolute (admin)
	 * Returns array('items' => [ ['source'=>, 'absolute'=>bool, 'target'=>, 'readonly'=>bool] ], 'errors' => [])
	 */
	public static function parse_volumes($text, $allow_absolute = false) {
		$items = array();
		$errors = array();
		$targets = array();
		$lines = self::lines($text);
		if(count($lines) > self::MAX_VOLUMES) $errors[] = self::msg('vol_too_many', self::MAX_VOLUMES);
		foreach($lines as $line) {
			$parts = explode(':', $line);
			if(count($parts) < 2 || count($parts) > 3) {
				$errors[] = self::msg('vol_invalid', $line);
				continue;
			}
			$src = trim($parts[0]);
			$dst = trim($parts[1]);
			$mode = isset($parts[2]) ? strtolower(trim($parts[2])) : 'rw';
			if($mode !== 'ro' && $mode !== 'rw') {
				$errors[] = self::msg('vol_mode', $line);
				continue;
			}
			$absolute = (substr($src, 0, 1) === '/');
			if($absolute && !$allow_absolute) {
				$errors[] = self::msg('vol_absolute', $line);
				continue;
			}
			if(!self::safe_path($src, $absolute) ) {
				$errors[] = self::msg('vol_source', $src);
				continue;
			}
			if(!self::safe_path($dst, true) || $dst === '/') {
				$errors[] = self::msg('vol_target', $dst);
				continue;
			}
			if(isset($targets[$dst])) {
				$errors[] = self::msg('vol_duplicate', $dst);
				continue;
			}
			$targets[$dst] = true;
			$items[] = array('source' => rtrim($src, '/'), 'absolute' => $absolute, 'target' => rtrim($dst, '/'), 'readonly' => ($mode === 'ro'));
		}
		return array('items' => $items, 'errors' => $errors);
	}

	/** Path without .. segments, without commas/colons/whitespace (they break --mount). */
	public static function safe_path($path, $absolute) {
		if($path === '' || strlen($path) > 1024) return false;
		if($absolute && substr($path, 0, 1) !== '/') return false;
		if(!$absolute && substr($path, 0, 1) === '/') return false;
		if(!preg_match('~^[A-Za-z0-9._@/+-]+$~D', $path)) return false;
		foreach(explode('/', $path) as $seg) {
			if($seg === '..' || $seg === '.') return false;
		}
		if(strpos($path, '//') !== false) return false;
		return true;
	}

	/**
	 * Command / arguments. Either a JSON array (exec form) or a string that is
	 * split like a shell would (quotes, no expansion).
	 * Returns array('items' => [...args], 'errors' => [...])
	 */
	public static function parse_command($text) {
		$text = trim((string)$text);
		if($text === '') return array('items' => array(), 'errors' => array());
		if(substr($text, 0, 1) === '[') {
			$arr = json_decode($text, true);
			if(!is_array($arr)) return array('items' => array(), 'errors' => array(self::msg('cmd_json')));
			foreach($arr as $a) {
				if(!is_string($a) && !is_numeric($a)) return array('items' => array(), 'errors' => array(self::msg('cmd_strings')));
			}
			return array('items' => array_map('strval', array_values($arr)), 'errors' => array());
		}
		$args = array();
		$cur = '';
		$has = false;
		$quote = '';
		$len = strlen($text);
		for($i = 0; $i < $len; $i++) {
			$c = $text[$i];
			if($quote !== '') {
				if($c === $quote) {
					$quote = '';
				} elseif($c === '\\' && $quote === '"' && $i + 1 < $len && ($text[$i + 1] === '"' || $text[$i + 1] === '\\')) {
					$cur .= $text[++$i];
				} else {
					$cur .= $c;
				}
				continue;
			}
			if($c === '"' || $c === "'") { $quote = $c; $has = true; continue; }
			if($c === '\\' && $i + 1 < $len) { $cur .= $text[++$i]; $has = true; continue; }
			if(ctype_space($c)) {
				if($has || $cur !== '') { $args[] = $cur; $cur = ''; $has = false; }
				continue;
			}
			$cur .= $c;
			$has = true;
		}
		if($quote !== '') return array('items' => array(), 'errors' => array(self::msg('cmd_quote')));
		if($has || $cur !== '') $args[] = $cur;
		if(count($args) > 200) return array('items' => array(), 'errors' => array(self::msg('cmd_too_many')));
		return array('items' => $args, 'errors' => array());
	}
}
