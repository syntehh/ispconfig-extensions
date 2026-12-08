<?php

/*
 * ISPConfig extension "container" - Docker Compose deployments
 *
 * Parses a user supplied docker-compose.yml, resolves the ISPConfig variables
 * (${PROXY_PORT}, ${PORT}..${PORT5}, ${DOMAIN}), validates every option
 * against a whitelist and builds a hardened compose file that the server
 * runs with "docker compose".
 *
 * Interpolation is done here and every "$" of the result is escaped as "$$",
 * so docker compose never interpolates anything itself: a value can not
 * smuggle a host path or port past the validation through a variable.
 *
 * Installed in interface/lib/classes and server/lib/classes, the panel uses
 * it for validation (dry run), the server to build the real file.
 */

require_once __DIR__.'/container_yaml/autoload.php';

class container_compose {

	const MAX_SIZE = 65536;
	const MAX_SERVICES = 20;
	const MAX_NODES = 20000;

	/** Port variables the panel assigns host ports for */
	public static $port_vars = array('PROXY_PORT', 'PORT', 'PORT2', 'PORT3', 'PORT4', 'PORT5');

	private static $messages = array(
		'ports_full'       => 'No free host port left in the range %d-%d.',
		'too_large'        => 'The compose file is too large (max. 64 KB).',
		'yaml'             => 'YAML error: %s',
		'not_map'          => 'The compose file must be a YAML mapping with a "services" section.',
		'too_complex'      => 'The compose file is too complex (too many elements after resolving anchors).',
		'top_key'          => 'Top-level option "%s" is not supported.',
		'no_services'      => 'No services defined.',
		'too_many'         => 'Too many services (max. %d).',
		'svc_name'         => 'Invalid service name "%s".',
		'svc_map'          => 'Service "%s" must be a mapping.',
		'key_forbidden'    => 'Service "%s": option "%s" is not allowed.',
		'key_unknown'      => 'Service "%s": option "%s" is not supported.',
		'build'            => 'Service "%s": "build" is not supported, use a ready-made image.',
		'image'            => 'Service "%s": a valid "image" is required.',
		'var_unknown'      => 'Unknown variable ${%s}. Available: ${PROXY_PORT}, ${PORT}, ${PORT2} ... ${PORT5}, ${DOMAIN}.',
		'var_required'     => 'Variable ${%s}: %s',
		'var_syntax'       => 'Invalid variable syntax: %s',
		'env'              => 'Service "%s": invalid environment entry "%s".',
		'port_syntax'      => 'Service "%s": invalid port "%s".',
		'port_nohost'      => 'Service "%s": port "%s" needs a host port, e.g. "127.0.0.1:${PORT}:%s".',
		'port_host'        => 'Service "%s": fixed host port %s is not possible, the host ports are assigned by the panel. Use a variable, e.g. "127.0.0.1:${PORT}:%s" (${PROXY_PORT} = forwarded to the domain, ${PORT} ... ${PORT5} = further ports).',
		'port_ip'          => 'Service "%s": host IP %s is not allowed, use 127.0.0.1.',
		'port_dup'         => 'Host port %s is used twice.',
		'vol_syntax'       => 'Service "%s": invalid volume "%s".',
		'vol_abs'          => 'Service "%s": absolute host path "%s" is not allowed, use a relative path like "./data".',
		'vol_type'         => 'Service "%s": volume type "%s" is not supported.',
		'vol_target'       => 'Service "%s": invalid volume target "%s".',
		'topvol'           => 'Volume "%s": option "%s" is not supported (volumes are stored in the website directory).',
		'net_name'         => 'Invalid network name "%s".',
		'net_opt'          => 'Network "%s": option "%s" is not supported.',
		'net_unknown'      => 'Service "%s": network "%s" is not defined.',
		'restart'          => 'Service "%s": invalid restart policy "%s".',
		'user_forced'      => 'Service "%s": "user" can not be set while "Run as website user" is enabled.',
		'mem'              => 'Service "%s": invalid memory value "%s".',
		'cpu'              => 'Service "%s": invalid CPU value "%s".',
		'mem_max'          => 'Service "%s": max. %d MB memory per container allowed.',
		'cpu_max'          => 'Service "%s": max. %d %% CPU per container allowed.',
		'replicas'         => 'Service "%s": only one replica is supported.',
		'host_gateway'     => 'Service "%s": "host-gateway" is not enabled on this server.',
		'dep_unknown'      => 'Service "%s": unknown service "%s" in %s.',
		'type'             => 'Service "%s": option "%s" has an invalid format.',
		'cfg_name'         => 'Invalid config name "%s".',
		'cfg_opt'          => 'Config "%s": option "%s" is not supported, only "content" (inline content) is possible. Files can be mounted as volume, e.g. "./file.conf:/target/file.conf:ro".',
		'cfg_content'      => 'Config "%s": "content" is required and must be text.',
		'cfg_unknown'      => 'Service "%s": config "%s" is not defined in the top-level "configs" section.',
		'cfg_syntax'       => 'Service "%s": invalid configs entry "%s".',
	);

	public static function set_messages(array $wb) {
		foreach(self::$messages as $k => $v) {
			if(isset($wb['compose_'.$k]) && $wb['compose_'.$k] !== '') self::$messages[$k] = $wb['compose_'.$k];
		}
	}

	private static function msg($key) {
		$args = func_get_args();
		array_shift($args);
		return vsprintf(self::$messages[$key], $args);
	}

	/* ------------------------------------------------------------------ */
	/* Variables                                                           */
	/* ------------------------------------------------------------------ */

	/** Port variables referenced in the raw compose text, in canonical order */
	public static function port_vars_used($yaml) {
		$used = array();
		$re = '/(?<!\$)\$(?:\{(PROXY_PORT|PORT[2-5]?)(?:[:?+-][^}]*)?\}|(PROXY_PORT|PORT[2-5]?)(?![A-Za-z0-9_]))/';
		if(preg_match_all($re, (string)$yaml, $m, PREG_SET_ORDER)) {
			foreach($m as $x) $used[$x[1] !== '' ? $x[1] : $x[2]] = true;
		}
		$out = array();
		foreach(self::$port_vars as $v) if(isset($used[$v])) $out[] = $v;
		return $out;
	}

	/** "PROXY_PORT=20005\nPORT=20006" <-> array */
	public static function parse_port_map($text) {
		$out = array();
		foreach(preg_split('/\r?\n/', (string)$text) as $line) {
			if(preg_match('/^(PROXY_PORT|PORT[2-5]?)=([0-9]{1,5})$/D', trim($line), $m)) $out[$m[1]] = intval($m[2]);
		}
		return $out;
	}

	public static function format_port_map($map) {
		$lines = array();
		foreach(self::$port_vars as $v) if(isset($map[$v])) $lines[] = $v.'='.intval($map[$v]);
		return implode("\n", $lines);
	}

	/**
	 * Assigns host ports to the used variables. Keeps the previous port of a
	 * variable when it is still free and inside the range.
	 */
	public static function allocate($vars, $previous, $used_ports, $min, $max, &$errors) {
		$taken = array();
		foreach($used_ports as $p) $taken[intval($p)] = true;
		$res = array();
		foreach($vars as $v) {
			if(isset($previous[$v]) && $previous[$v] >= $min && $previous[$v] <= $max && !isset($taken[$previous[$v]])) {
				$res[$v] = $previous[$v];
				$taken[$previous[$v]] = true;
			}
		}
		$next = intval($min);
		foreach($vars as $v) {
			if(isset($res[$v])) continue;
			while($next <= $max && isset($taken[$next])) $next++;
			if($next > $max) {
				$errors[] = self::msg('ports_full', $min, $max);
				break;
			}
			$res[$v] = $next;
			$taken[$next] = true;
		}
		return $res;
	}

	/** Compose style interpolation with only our variables */
	public static function interpolate($s, $vars, &$errors) {
		return preg_replace_callback('/\$(\$|\{([^}]*)\}|([A-Za-z_][A-Za-z0-9_]*))/', function($m) use ($vars, &$errors) {
			if($m[1] === '$') return '$';
			if(isset($m[3]) && $m[3] !== '') {
				if(array_key_exists($m[3], $vars)) return (string)$vars[$m[3]];
				$errors[] = self::msg('var_unknown', $m[3]);
				return '';
			}
			if(!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(?:(:-|-|:\?|\?|:\+|\+)(.*))?$/s', $m[2], $p)) {
				$errors[] = self::msg('var_syntax', $m[0]);
				return '';
			}
			$name = $p[1];
			$op = isset($p[2]) ? $p[2] : '';
			$arg = isset($p[3]) ? $p[3] : '';
			$set = array_key_exists($name, $vars);
			$nonempty = $set && (string)$vars[$name] !== '';
			switch($op) {
				case '':   if($set) return (string)$vars[$name]; $errors[] = self::msg('var_unknown', $name); return '';
				case ':-': return $nonempty ? (string)$vars[$name] : $arg;
				case '-':  return $set ? (string)$vars[$name] : $arg;
				case ':?': if($nonempty) return (string)$vars[$name]; $errors[] = self::msg('var_required', $name, $arg); return '';
				case '?':  if($set) return (string)$vars[$name]; $errors[] = self::msg('var_required', $name, $arg); return '';
				case ':+': return $nonempty ? $arg : '';
				case '+':  return $set ? $arg : '';
			}
			return '';
		}, $s);
	}

	private static function walk_interpolate(&$node, $vars, &$errors, &$count) {
		if(++$count > self::MAX_NODES) return false;
		if(is_array($node)) {
			foreach($node as $k => &$v) {
				if(self::walk_interpolate($v, $vars, $errors, $count) === false) return false;
			}
			unset($v);
		} elseif(is_string($node)) {
			$node = self::interpolate($node, $vars, $errors);
		}
		return true;
	}

	private static function escape_dollar(&$node) {
		if(is_array($node)) {
			foreach($node as &$v) self::escape_dollar($v);
			unset($v);
		} elseif(is_string($node)) {
			$node = str_replace('$', '$$', $node);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Parse + build                                                       */
	/* ------------------------------------------------------------------ */

	public static function parse($yaml, &$errors) {
		$yaml = (string)$yaml;
		if(strlen($yaml) > self::MAX_SIZE) { $errors[] = self::msg('too_large'); return null; }
		try {
			$data = \Symfony\Component\Yaml\Yaml::parse($yaml);
		} catch(\Exception $e) {
			$errors[] = self::msg('yaml', $e->getMessage());
			return null;
		}
		if(!is_array($data) || !isset($data['services'])) { $errors[] = self::msg('not_map'); return null; }
		return $data;
	}

	/** YAML for display */
	public static function dump($compose) {
		return \Symfony\Component\Yaml\Yaml::dump($compose, 10, 2, \Symfony\Component\Yaml\Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | \Symfony\Component\Yaml\Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
	}

	private static function is_list($a) {
		return is_array($a) && ($a === array() || array_keys($a) === range(0, count($a) - 1));
	}

	private static function str_list($v) {
		if(is_string($v) || is_int($v)) return array((string)$v);
		if(!self::is_list($v)) return null;
		foreach($v as $x) if(!is_scalar($x)) return null;
		return array_map('strval', $v);
	}

	/** memory value -> MB, false on error */
	public static function to_mb($v) {
		if(is_int($v)) return (int)ceil($v / 1048576);
		if(!is_string($v) || !preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)\s*([bkmgt]?)i?b?\s*$/iD', $v, $m)) return false;
		$n = floatval($m[1]);
		switch(strtolower($m[2])) {
			case 'k': $n /= 1024; break;
			case 'g': $n *= 1024; break;
			case 't': $n *= 1048576; break;
			case 'b': case '': $n /= 1048576; break;
		}
		return (int)ceil($n);
	}

	private static function container_path_ok($p) {
		if(!is_string($p) || $p === '' || $p[0] !== '/' || strlen($p) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $p)) return false;
		foreach(explode('/', $p) as $seg) if($seg === '..') return false;
		return true;
	}

	/**
	 * Builds the hardened compose structure.
	 * $ctx: vars, data_dir, uid, gid, force_user, is_admin, bind_ip, host_ports,
	 *       web_network, mem_default, cpu_default, mem_max, cpu_max, pids_limit,
	 *       log_max_size, allow_host_gateway, labels
	 * Returns array(errors, compose, services, binds, images)
	 */
	public static function build($yaml, array $ctx) {
		$errors = array();
		$res = array('errors' => &$errors, 'compose' => null, 'services' => array(), 'binds' => array(), 'images' => array());

		$data = self::parse($yaml, $errors);
		if($data === null) return $res;

		$count = 0;
		if(self::walk_interpolate($data, $ctx['vars'], $errors, $count) === false) {
			$errors[] = self::msg('too_complex');
			return $res;
		}
		if(!empty($errors)) return $res;

		foreach($data as $k => $v) {
			if(!in_array($k, array('services', 'volumes', 'networks', 'configs', 'version', 'name'), true) && strpos((string)$k, 'x-') !== 0) {
				$errors[] = self::msg('top_key', $k);
			}
		}
		$services = $data['services'];
		if(!is_array($services) || empty($services) || self::is_list($services)) {
			$errors[] = self::msg('no_services');
			return $res;
		}
		if(count($services) > self::MAX_SERVICES) $errors[] = self::msg('too_many', self::MAX_SERVICES);

		// top-level volumes: only declarations, data always lives in the website
		$named = array();
		if(isset($data['volumes']) && is_array($data['volumes'])) {
			foreach($data['volumes'] as $vn => $vdef) {
				if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', (string)$vn)) { $errors[] = self::msg('vol_syntax', '-', $vn); continue; }
				$named[$vn] = true;
				if(is_array($vdef)) {
					foreach($vdef as $ok => $ov) {
						if($ok === 'labels' || $ok === 'name' || strpos($ok, 'x-') === 0) continue;
						if(($ok === 'driver' && ($ov === 'local' || $ov === null)) || ($ok === 'external' && !$ov) || ($ok === 'driver_opts' && empty($ov))) continue;
						$errors[] = self::msg('topvol', $vn, $ok);
					}
				}
			}
		}

		// top-level configs: only inline "content", written by the server to a
		// root owned file and bind mounted read-only. "file" (host path) and
		// "environment" (host environment) are not possible.
		$configs = array();
		if(isset($data['configs'])) {
			if(!is_array($data['configs']) || self::is_list($data['configs'])) $errors[] = self::msg('top_key', 'configs');
			else foreach($data['configs'] as $cn => $cdef) {
				if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', (string)$cn)) { $errors[] = self::msg('cfg_name', $cn); continue; }
				if(!is_array($cdef)) { $errors[] = self::msg('cfg_content', $cn); continue; }
				$ok = true;
				foreach($cdef as $ok_key => $ov) {
					if($ok_key === 'content' || $ok_key === 'name' || $ok_key === 'labels' || strpos((string)$ok_key, 'x-') === 0) continue;
					$errors[] = self::msg('cfg_opt', $cn, $ok_key);
					$ok = false;
				}
				if(!$ok) continue;
				if(!isset($cdef['content']) || !is_scalar($cdef['content'])) { $errors[] = self::msg('cfg_content', $cn); continue; }
				$c = is_bool($cdef['content']) ? ($cdef['content'] ? 'true' : 'false') : (string)$cdef['content'];
				$configs[(string)$cn] = array('content' => $c, 'file' => $cn.'-'.substr(sha1($c), 0, 12));
			}
		}
		$config_dir = isset($ctx['config_dir']) ? rtrim($ctx['config_dir'], '/') : '/var/lib/ispconfig-container/deployments/0/configs';
		$res['configs'] = array();

		// top-level networks
		$net_labels = array_merge(array('ispconfig.managed' => '1'), $ctx['labels']);
		$networks_out = array('default' => array('labels' => $net_labels));
		$net_names = array('default' => true);
		if(isset($data['networks']) && is_array($data['networks'])) {
			foreach($data['networks'] as $nn => $ndef) {
				if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', (string)$nn) || $nn === 'ispc_web') { $errors[] = self::msg('net_name', $nn); continue; }
				$out = array('driver' => 'bridge', 'labels' => $net_labels);
				if(is_array($ndef)) {
					foreach($ndef as $ok => $ov) {
						if($ok === 'internal') { $out['internal'] = (bool)$ov; continue; }
						if(in_array($ok, array('labels', 'attachable', 'enable_ipv6'), true) || strpos($ok, 'x-') === 0) continue;
						if($ok === 'driver' && ($ov === 'bridge' || $ov === null)) continue;
						$errors[] = self::msg('net_opt', $nn, $ok);
					}
				}
				$networks_out[$nn] = $out;
				$net_names[$nn] = true;
			}
		}
		$networks_out['ispc_web'] = array('external' => true, 'name' => $ctx['web_network']);

		$forbidden = array('privileged', 'cap_add', 'cap_drop', 'devices', 'device_cgroup_rules', 'pid', 'network_mode', 'security_opt',
			'sysctls', 'userns_mode', 'cgroup', 'cgroup_parent', 'isolation', 'runtime', 'storage_opt', 'oom_kill_disable', 'oom_score_adj',
			'group_add', 'mac_address', 'gpus', 'blkio_config', 'cpuset', 'cpu_quota', 'cpu_period', 'cpu_rt_runtime', 'cpu_rt_period',
			'credential_spec', 'external_links', 'secrets', 'uts', 'post_start', 'pre_stop', 'label_file', 'use_api_socket',
			'env_file', 'extends', 'provider', 'models', 'volume_driver', 'ulimits', 'ipc', 'memswap_limit', 'mem_swappiness');
		$passthrough = array('working_dir', 'hostname', 'domainname', 'stop_signal', 'stop_grace_period', 'tty', 'stdin_open', 'init',
			'read_only', 'profiles', 'platform', 'pull_policy', 'dns', 'dns_search', 'dns_opt', 'expose', 'tmpfs', 'healthcheck',
			'annotations', 'cpu_shares', 'shm_size', 'scale');
		// container_name is dropped: fixed names collide between customers,
		// docker compose names the containers ispc-deploy<ID>-<service>-1
		$ignored = array('logging', 'develop', 'mem_reservation', 'attach', 'container_name');

		$svc_names = array_keys($services);
		$out_services = array();
		$host_used = array();
		$allowed_ports = array();
		foreach($ctx['host_ports'] as $p) $allowed_ports[intval($p)] = true;

		foreach($services as $name => $svc) {
			$name = (string)$name;
			if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', $name)) { $errors[] = self::msg('svc_name', $name); continue; }
			if(!is_array($svc) || self::is_list($svc)) { $errors[] = self::msg('svc_map', $name); continue; }
			$o = array();

			foreach($svc as $key => $val) {
				$key = (string)$key;
				if(strpos($key, 'x-') === 0 || in_array($key, $ignored, true)) continue;
				if($key === 'build') { $errors[] = self::msg('build', $name); continue; }
				if($key === 'privileged' && !$val) continue;
				if($key === 'cap_drop') continue;
				if(in_array($key, $forbidden, true)) { $errors[] = self::msg('key_forbidden', $name, $key); continue; }
				if(in_array($key, $passthrough, true)) {
					if($key === 'scale' && intval($val) > 1) { $errors[] = self::msg('replicas', $name); continue; }
					if($key !== 'scale') $o[$key] = $val;
					continue;
				}
				switch($key) {
					case 'image':
					case 'environment': case 'ports': case 'volumes': case 'networks': case 'depends_on': case 'links':
					case 'volumes_from': case 'restart': case 'user': case 'labels': case 'extra_hosts':
					case 'mem_limit': case 'cpus': case 'deploy': case 'command': case 'entrypoint': case 'configs':
						break;
					default:
						$errors[] = self::msg('key_unknown', $name, $key);
				}
			}

			// image
			if(!isset($svc['image']) || !is_string($svc['image']) || !container_spec::valid_image($svc['image'])) {
				if(!isset($svc['build'])) $errors[] = self::msg('image', $name);
			} else {
				$o['image'] = $svc['image'];
				$res['images'][] = $svc['image'];
			}

			foreach(array('command', 'entrypoint') as $k) {
				if(!isset($svc[$k])) continue;
				if(is_string($svc[$k]) || self::str_list($svc[$k]) !== null) $o[$k] = is_string($svc[$k]) ? $svc[$k] : self::str_list($svc[$k]);
				elseif($svc[$k] !== null) $errors[] = self::msg('type', $name, $k);
			}

			// environment
			if(isset($svc['environment'])) {
				$env = array();
				$e = $svc['environment'];
				if(self::is_list($e)) {
					foreach($e as $line) {
						$line = (string)$line;
						$pos = strpos($line, '=');
						$k = $pos === false ? $line : substr($line, 0, $pos);
						if(!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,127}$/D', $k)) { $errors[] = self::msg('env', $name, $line); continue; }
						// "KEY" without value would read the host environment: set it empty
						$env[$k] = $pos === false ? '' : substr($line, $pos + 1);
					}
				} elseif(is_array($e)) {
					foreach($e as $k => $v) {
						if(!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,127}$/D', (string)$k) || is_array($v)) { $errors[] = self::msg('env', $name, $k); continue; }
						$env[(string)$k] = $v === null ? '' : (is_bool($v) ? ($v ? 'true' : 'false') : (string)$v);
					}
				} else {
					$errors[] = self::msg('type', $name, 'environment');
				}
				if(!empty($env)) $o['environment'] = $env;
			}

			// ports
			if(isset($svc['ports'])) {
				if(!self::is_list($svc['ports'])) { $errors[] = self::msg('type', $name, 'ports'); }
				else {
					$o['ports'] = array();
					foreach($svc['ports'] as $p) {
						$ip = null; $host = null; $target = null; $proto = 'tcp';
						if(is_array($p)) {
							$target = isset($p['target']) ? $p['target'] : null;
							$host = isset($p['published']) ? $p['published'] : null;
							$ip = isset($p['host_ip']) ? $p['host_ip'] : null;
							if(isset($p['protocol'])) $proto = strtolower($p['protocol']);
							$disp = json_encode($p);
						} else {
							$disp = (string)$p;
							$s = $disp;
							if(preg_match('~/(tcp|udp)$~iD', $s, $pm)) { $proto = strtolower($pm[1]); $s = substr($s, 0, -strlen($pm[0])); }
							$parts = explode(':', $s);
							if(count($parts) == 1) { $target = $parts[0]; }
							elseif(count($parts) == 2) { $host = $parts[0]; $target = $parts[1]; }
							elseif(count($parts) == 3) { $ip = $parts[0]; $host = $parts[1]; $target = $parts[2]; }
							else { $errors[] = self::msg('port_syntax', $name, $disp); continue; }
						}
						if(!preg_match('/^[0-9]{1,5}$/D', (string)$target) || intval($target) < 1 || intval($target) > 65535 || !in_array($proto, array('tcp', 'udp'), true)) {
							$errors[] = self::msg('port_syntax', $name, $disp); continue;
						}
						if($host === null || $host === '') { $errors[] = self::msg('port_nohost', $name, $disp, $target); continue; }
						if(!preg_match('/^[0-9]{1,5}$/D', (string)$host)) { $errors[] = self::msg('port_syntax', $name, $disp); continue; }
						$host = intval($host);
						if(!isset($allowed_ports[$host])) { $errors[] = self::msg('port_host', $name, $host, $target); continue; }
						if($ip === null || $ip === '') $ip = $ctx['bind_ip'];
						if($ip !== '127.0.0.1' && $ip !== $ctx['bind_ip']) { $errors[] = self::msg('port_ip', $name, $ip); continue; }
						$hk = $ip.':'.$host.'/'.$proto;
						if(isset($host_used[$hk])) { $errors[] = self::msg('port_dup', $host); continue; }
						$host_used[$hk] = true;
						$o['ports'][] = array('target' => intval($target), 'published' => (string)$host, 'host_ip' => $ip, 'protocol' => $proto, 'mode' => 'host');
					}
				}
			}

			// volumes -> bind mounts below the deployment data dir
			if(isset($svc['volumes'])) {
				if(!self::is_list($svc['volumes'])) { $errors[] = self::msg('type', $name, 'volumes'); }
				else {
					$o['volumes'] = array();
					foreach($svc['volumes'] as $v) {
						$m = self::volume($name, $v, $ctx, $named, $errors, $res['binds']);
						if($m !== null) $o['volumes'][] = $m;
					}
				}
			}

			// configs -> read-only bind mount of the generated file
			if(isset($svc['configs'])) {
				if(!self::is_list($svc['configs'])) { $errors[] = self::msg('type', $name, 'configs'); }
				else foreach($svc['configs'] as $ce) {
					$src = null; $target = null;
					if(is_string($ce)) { $src = $ce; }
					elseif(is_array($ce) && isset($ce['source']) && is_string($ce['source'])) {
						$src = $ce['source'];
						if(isset($ce['target'])) $target = $ce['target'];
						// uid, gid, mode: the file is root owned 0644 and read-only
					}
					if($src === null) { $errors[] = self::msg('cfg_syntax', $name, is_scalar($ce) ? $ce : json_encode($ce)); continue; }
					if(!isset($configs[$src])) { $errors[] = self::msg('cfg_unknown', $name, $src); continue; }
					if($target === null || $target === '') $target = '/'.$src;
					if(!self::container_path_ok($target)) { $errors[] = self::msg('vol_target', $name, is_scalar($target) ? $target : '?'); continue; }
					if(!isset($o['volumes'])) $o['volumes'] = array();
					$o['volumes'][] = array('type' => 'bind', 'source' => $config_dir.'/'.$configs[$src]['file'], 'target' => $target, 'read_only' => true, 'bind' => array('create_host_path' => false));
					$res['configs'][$configs[$src]['file']] = $configs[$src]['content'];
				}
			}

			// networks
			$nets = array();
			if(isset($svc['networks'])) {
				$n = $svc['networks'];
				if(self::is_list($n)) {
					foreach($n as $nn) $nets[(string)$nn] = null;
				} elseif(is_array($n)) {
					foreach($n as $nn => $nd) {
						$nets[(string)$nn] = null;
						if(is_array($nd) && isset($nd['aliases'])) {
							$al = self::str_list($nd['aliases']);
							if($al !== null) $nets[(string)$nn] = array('aliases' => $al);
						}
					}
				}
				foreach(array_keys($nets) as $nn) if(!isset($net_names[$nn])) { $errors[] = self::msg('net_unknown', $name, $nn); unset($nets[$nn]); }
			}
			if(empty($nets)) $nets['default'] = null;
			$nets['ispc_web'] = array('aliases' => array($name));
			$o['networks'] = $nets;

			// depends_on / links / volumes_from must reference services of this file
			if(isset($svc['depends_on'])) {
				$d = $svc['depends_on'];
				$deps = self::is_list($d) ? $d : (is_array($d) ? array_keys($d) : array());
				foreach($deps as $dn) if(!in_array((string)$dn, $svc_names, true)) $errors[] = self::msg('dep_unknown', $name, $dn, 'depends_on');
				$o['depends_on'] = $d;
			}
			if(isset($svc['links'])) {
				$l = self::str_list($svc['links']);
				if($l === null) $errors[] = self::msg('type', $name, 'links');
				else {
					foreach($l as $ln) { $t = explode(':', $ln); if(!in_array($t[0], $svc_names, true)) $errors[] = self::msg('dep_unknown', $name, $t[0], 'links'); }
					$o['links'] = $l;
				}
			}
			if(isset($svc['volumes_from'])) {
				$l = self::str_list($svc['volumes_from']);
				if($l === null) $errors[] = self::msg('type', $name, 'volumes_from');
				else {
					foreach($l as $ln) { $t = explode(':', $ln); if(!in_array($t[0], $svc_names, true)) $errors[] = self::msg('dep_unknown', $name, $t[0], 'volumes_from'); }
					$o['volumes_from'] = $l;
				}
			}

			// restart
			$restart = 'unless-stopped';
			if(isset($svc['restart'])) {
				$r = $svc['restart'] === false ? 'no' : (string)$svc['restart'];
				if(!preg_match('/^(no|always|unless-stopped|on-failure(:[0-9]{1,3})?)$/D', $r)) $errors[] = self::msg('restart', $name, $r);
				else $restart = $r;
			}
			$o['restart'] = $restart;

			// user
			if($ctx['force_user']) {
				if(isset($svc['user'])) $errors[] = self::msg('user_forced', $name);
				$o['user'] = intval($ctx['uid']).':'.intval($ctx['gid']);
				$o['cap_drop'] = array('ALL');
			} else {
				if(isset($svc['user'])) $o['user'] = (string)$svc['user'];
				$o['cap_drop'] = array('NET_RAW', 'MKNOD', 'AUDIT_WRITE', 'SYS_CHROOT', 'SETFCAP');
			}
			$o['security_opt'] = array('no-new-privileges:true');

			// labels
			$labels = array();
			if(isset($svc['labels'])) {
				$l = $svc['labels'];
				if(self::is_list($l)) {
					foreach($l as $line) { $pp = explode('=', (string)$line, 2); $labels[$pp[0]] = isset($pp[1]) ? $pp[1] : ''; }
				} elseif(is_array($l)) {
					foreach($l as $k => $v) $labels[(string)$k] = is_scalar($v) ? (string)$v : '';
				}
				foreach(array_keys($labels) as $k) {
					if(strpos($k, 'ispconfig.') === 0 || strpos($k, 'com.docker.') === 0 || !preg_match('/^[A-Za-z0-9._\/-]{1,255}$/D', $k)) unset($labels[$k]);
				}
			}
			$o['labels'] = array_merge($labels, array('ispconfig.managed' => '1'), $ctx['labels']);

			// extra hosts
			if(isset($svc['extra_hosts'])) {
				$eh = $svc['extra_hosts'];
				$list = array();
				if(self::is_list($eh)) {
					foreach($eh as $line) { $pp = preg_split('/[=:]/', (string)$line, 2); if(count($pp) == 2) $list[$pp[0]] = $pp[1]; }
				} elseif(is_array($eh)) {
					foreach($eh as $k => $v) $list[(string)$k] = is_scalar($v) ? (string)$v : '';
				}
				foreach($list as $h => $ipv) {
					if($ipv === 'host-gateway' && !$ctx['allow_host_gateway']) { $errors[] = self::msg('host_gateway', $name); break; }
				}
				$o['extra_hosts'] = $list;
			}

			// resources
			$mem = null; $cpu = null;
			$deploy = isset($svc['deploy']) && is_array($svc['deploy']) ? $svc['deploy'] : array();
			if(isset($deploy['replicas']) && intval($deploy['replicas']) > 1) $errors[] = self::msg('replicas', $name);
			if(isset($deploy['resources']['reservations']['devices'])) $errors[] = self::msg('key_forbidden', $name, 'deploy.resources.reservations.devices');
			$mv = isset($svc['mem_limit']) ? $svc['mem_limit'] : (isset($deploy['resources']['limits']['memory']) ? $deploy['resources']['limits']['memory'] : null);
			$cv = isset($svc['cpus']) ? $svc['cpus'] : (isset($deploy['resources']['limits']['cpus']) ? $deploy['resources']['limits']['cpus'] : null);
			if($mv !== null) { $mem = self::to_mb($mv); if($mem === false || $mem < 6) { $errors[] = self::msg('mem', $name, is_scalar($mv) ? $mv : '?'); $mem = null; } }
			if($cv !== null) { if(is_numeric($cv) && $cv > 0) $cpu = (int)round(floatval($cv) * 100); else { $errors[] = self::msg('cpu', $name, is_scalar($cv) ? $cv : '?'); } }
			if($mem === null) $mem = intval($ctx['mem_default']);
			if($cpu === null) $cpu = intval($ctx['cpu_default']);
			if($ctx['mem_max'] >= 0 && $mem > $ctx['mem_max']) $errors[] = self::msg('mem_max', $name, $ctx['mem_max']);
			if($ctx['cpu_max'] >= 0 && $cpu > $ctx['cpu_max']) $errors[] = self::msg('cpu_max', $name, $ctx['cpu_max']);
			$o['mem_limit'] = $mem.'m';
			$o['memswap_limit'] = $mem.'m';
			$o['cpus'] = sprintf('%.2F', max(1, $cpu) / 100);
			$o['pids_limit'] = intval($ctx['pids_limit']);
			$o['logging'] = array('driver' => 'json-file', 'options' => array('max-size' => $ctx['log_max_size'], 'max-file' => '3'));

			$out_services[$name] = $o;
			$res['services'][] = $name;
		}

		if(!empty($errors)) return $res;

		$compose = array('services' => $out_services, 'networks' => $networks_out);
		self::escape_dollar($compose);
		$res['compose'] = $compose;
		return $res;
	}

	/** One volume entry -> long syntax mount or null (error added) */
	private static function volume($svc, $v, $ctx, $named, &$errors, &$binds) {
		$readonly = false;
		$tmpfs = null;
		if(is_array($v)) {
			$type = isset($v['type']) ? $v['type'] : 'volume';
			$src = isset($v['source']) ? (string)$v['source'] : '';
			$target = isset($v['target']) ? $v['target'] : null;
			$readonly = !empty($v['read_only']);
			$disp = json_encode($v);
			if($type === 'tmpfs') {
				if(!self::container_path_ok($target)) { $errors[] = self::msg('vol_target', $svc, $target); return null; }
				$m = array('type' => 'tmpfs', 'target' => $target);
				if(isset($v['tmpfs']['size'])) $m['tmpfs'] = array('size' => $v['tmpfs']['size']);
				return $m;
			}
			if($type !== 'volume' && $type !== 'bind') { $errors[] = self::msg('vol_type', $svc, $type); return null; }
			if($type === 'bind' && $src === '') { $errors[] = self::msg('vol_syntax', $svc, $disp); return null; }
		} else {
			$disp = (string)$v;
			$parts = explode(':', $disp);
			if(count($parts) == 1) { $src = ''; $target = $parts[0]; }
			elseif(count($parts) == 2) { list($src, $target) = $parts; }
			elseif(count($parts) == 3) {
				list($src, $target, $mode) = $parts;
				foreach(explode(',', $mode) as $mo) {
					if($mo === 'ro') $readonly = true;
					elseif(!in_array($mo, array('rw', 'z', 'Z', 'nocopy', 'cached', 'delegated', 'consistent'), true)) { $errors[] = self::msg('vol_syntax', $svc, $disp); return null; }
				}
			} else { $errors[] = self::msg('vol_syntax', $svc, $disp); return null; }
		}
		if(!self::container_path_ok($target)) { $errors[] = self::msg('vol_target', $svc, $target); return null; }

		$data_dir = rtrim($ctx['data_dir'], '/');
		if($src === '') {
			// anonymous volume -> per service directory
			$rel = 'volumes/_anon/'.$svc.'-'.substr(md5($target), 0, 8);
			$file = false;
		} elseif($src[0] === '/') {
			if(empty($ctx['is_admin'])) { $errors[] = self::msg('vol_abs', $svc, $src); return null; }
			if(!container_spec::safe_path(rtrim($src, '/') === '' ? '/' : rtrim($src, '/'), true)) { $errors[] = self::msg('vol_syntax', $svc, $disp); return null; }
			return array('type' => 'bind', 'source' => $src, 'target' => $target, 'read_only' => $readonly, 'bind' => array('create_host_path' => false));
		} elseif($src[0] === '.' || $src[0] === '~') {
			if($src[0] === '~') { $errors[] = self::msg('vol_abs', $svc, $src); return null; }
			$rel = preg_replace('~^(\./)+~', '', $src);
			if($rel === '.' || $rel === './') $rel = '';
			$rel = rtrim($rel, '/');
			if($rel !== '' && !container_spec::safe_path($rel, false)) { $errors[] = self::msg('vol_syntax', $svc, $disp); return null; }
			// relative paths are relative to the deployment directory
			$file = ($rel !== '' && strpos(basename($rel), '.') !== false);
		} else {
			if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$/D', $src)) { $errors[] = self::msg('vol_syntax', $svc, $disp); return null; }
			$rel = 'volumes/'.$src;
			$file = false;
		}
		$binds[] = array('rel' => $rel, 'file' => $file);
		return array('type' => 'bind', 'source' => $data_dir.($rel !== '' ? '/'.$rel : ''), 'target' => $target, 'read_only' => $readonly, 'bind' => array('create_host_path' => false));
	}
}
