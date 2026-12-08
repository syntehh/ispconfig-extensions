<?php
/**
 * appinstaller - base class of the Docker applications ("container" and "service").
 *
 * The compose file is generated from the recipe (trusted), written as JSON (valid YAML) to
 * /var/lib/ispconfig-appinstaller/apps/<id>/docker-compose.yml (root, 0600), and every service
 * gets the same hardening: website UID/GID, no capabilities, no-new-privileges, memory = swap
 * limit, CPU and PID limits, ports only on 127.0.0.1, log rotation.
 */

require_once __DIR__.'/appinstaller_core.inc.php';

abstract class appinstaller_container extends appinstaller_core {

	/**
	 * Service definitions. Keys per service:
	 *   image, command (array), environment (array), volumes (array "name:/path[:ro]"),
	 *   ports (array portname => container port), memory (MB), healthcheck (compose format),
	 *   depends_on (array), tmpfs (array), user ('web' default | 'image'), working_dir, entrypoint
	 */
	abstract public function services();

	/**
	 * After the images are pulled and before the containers start: one-off work that has to be
	 * finished before the app answers on its port (compose file and data directories exist).
	 */
	public function pre_up() {}

	/** after the containers are up and healthy: create the admin user etc. */
	public function post_up() {}

	/** HTTP path that answers once the app is ready (null = TCP check of the first port) */
	public function health_path() { return '/'; }

	public function startup_timeout() { return 300; }

	/** a hint for the panel (shown with the credentials) */
	public function hint() { return ''; }

	public function admin_url() {
		if(empty($this->def['proxy'])) return '';
		return $this->url().$this->def['admin_path'];
	}

	public function project() {
		return 'ispc-app'.$this->id();
	}

	public function compose_file() {
		return self::app_dir($this->id()).'/docker-compose.yml';
	}

	public function data_dir() {
		return $this->private_dir().'/apps/'.$this->id();
	}

	public function ports() {
		return appinstaller_catalog::port_map($this->def, $this->inst['port']);
	}

	/** persistent secret, generated once and kept in state.json */
	public function secret($name, $length = 48) {
		if(!isset($this->state['secrets'])) $this->state['secrets'] = array();
		if(empty($this->state['secrets'][$name])) {
			if(isset($this->cred['secrets'][$name])) $this->state['secrets'][$name] = $this->cred['secrets'][$name];
			else $this->state['secrets'][$name] = appinstaller_catalog::generate_secret($length);
		}
		return $this->state['secrets'][$name];
	}

	/** the admin password: from the panel at install time, then kept in the state file */
	public function admin_password() {
		if(!empty($this->cred['admin_password'])) $this->state['secrets']['admin_password'] = $this->cred['admin_password'];
		return isset($this->state['secrets']['admin_password']) ? $this->state['secrets']['admin_password'] : '';
	}

	/* ================================================================ compose */

	public static function esc($v) {
		return str_replace('$', '$$', (string)$v);
	}

	public function build_compose() {
		$uid = $this->web_uid();
		$gid = $this->web_gid();
		$cpus = 2.0;
		global $app;
		$settings = $app->dbmaster->queryOneRecord('SELECT container_cpus FROM appinstaller_server WHERE server_id = ?', $this->inst['server_id']);
		if($settings && floatval($settings['container_cpus']) > 0) $cpus = floatval($settings['container_cpus']);

		$ports = $this->ports();
		$services = array();
		$named = array();
		foreach($this->services() as $name => $svc) {
			$s = array();
			$s['image'] = $svc['image'];
			$s['container_name'] = $this->project().'-'.$name;
			$s['restart'] = 'unless-stopped';
			if(!isset($svc['user']) || $svc['user'] == 'web') $s['user'] = $uid.':'.$gid;
			$s['cap_drop'] = array('ALL');
			$s['security_opt'] = array('no-new-privileges:true');
			$mem = isset($svc['memory']) ? intval($svc['memory']) : 512;
			$s['mem_limit'] = $mem.'m';
			$s['memswap_limit'] = $mem.'m';
			$s['cpus'] = $cpus;
			$s['pids_limit'] = isset($svc['pids']) ? intval($svc['pids']) : 1024;
			$s['logging'] = array('driver' => 'json-file', 'options' => array('max-size' => '10m', 'max-file' => '3'));
			$s['labels'] = array('ispconfig.appinstaller' => (string)$this->id(), 'ispconfig.website' => (string)$this->inst['parent_domain_id']);
			if(!empty($svc['command'])) $s['command'] = array_map(array(__CLASS__, 'esc'), $svc['command']);
			if(!empty($svc['entrypoint'])) $s['entrypoint'] = array_map(array(__CLASS__, 'esc'), $svc['entrypoint']);
			if(!empty($svc['working_dir'])) $s['working_dir'] = $svc['working_dir'];
			if(!empty($svc['environment'])) {
				$env = array();
				foreach($svc['environment'] as $k => $v) $env[$k] = self::esc($v);
				$s['environment'] = $env;
			}
			if(!empty($svc['volumes'])) {
				$vols = array();
				foreach($svc['volumes'] as $v) {
					$parts = explode(':', $v);
					if(count($parts) < 2 || !preg_match('/^@?[a-z0-9_-]+$/', $parts[0])) throw new appinstaller_exception('invalid volume '.$v);
					if($parts[0][0] == '@') {
						// named Docker volume (for images that cannot run with the website UID)
						$named[substr($parts[0], 1)] = array('name' => $this->project().'-'.substr($parts[0], 1), 'labels' => array('ispconfig.appinstaller' => (string)$this->id()));
						$vols[] = substr($parts[0], 1).':'.$parts[1].(isset($parts[2]) ? ':'.$parts[2] : '');
					} else {
						$vols[] = $this->data_dir().'/'.$parts[0].':'.$parts[1].(isset($parts[2]) ? ':'.$parts[2] : '');
					}
				}
				$s['volumes'] = $vols;
			}
			if(!empty($svc['tmpfs'])) $s['tmpfs'] = $svc['tmpfs'];
			if(!empty($svc['ports'])) {
				$p = array();
				foreach($svc['ports'] as $pname => $cport) {
					if(!isset($ports[$pname])) throw new appinstaller_exception('no host port for '.$pname);
					$p[] = '127.0.0.1:'.$ports[$pname][0].':'.intval($cport);
				}
				$s['ports'] = $p;
			}
			if(!empty($svc['healthcheck'])) {
				$hc = $svc['healthcheck'];
				if(isset($hc['test']) && is_array($hc['test'])) $hc['test'] = array_map(array(__CLASS__, 'esc'), $hc['test']);
				$s['healthcheck'] = $hc;
			}
			if(!empty($svc['depends_on'])) $s['depends_on'] = $svc['depends_on'];
			if(!empty($svc['shm_size'])) $s['shm_size'] = $svc['shm_size'];
			if(!empty($svc['ulimits'])) $s['ulimits'] = $svc['ulimits'];
			$services[$name] = $s;
		}
		$compose = array(
			'name' => $this->project(),
			'services' => $services,
			'networks' => array('default' => array('name' => $this->project())),
		);
		if(!empty($named)) $compose['volumes'] = $named;
		return $compose;
	}

	public function write_compose() {
		$dir = self::app_dir($this->id());
		if(!is_dir($dir)) mkdir($dir, 0700, true);
		chmod($dir, 0700);
		$json = json_encode($this->build_compose(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
		$f = $this->compose_file();
		file_put_contents($f.'.tmp', "# generated by the ISPConfig appinstaller – do not edit\n".$json."\n");
		chmod($f.'.tmp', 0600);
		rename($f.'.tmp', $f);
	}

	/** docker compose with a clean environment and the root-owned project directory */
	public function compose(array $args, $opts = array()) {
		$dir = self::app_dir($this->id());
		$cmd = array_merge(array('docker', 'compose', '--project-name', $this->project(), '--project-directory', $dir, '-f', $this->compose_file()), $args);
		$env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C.UTF-8');
		foreach(array('HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'NO_PROXY', 'no_proxy', 'DOCKER_HOST') as $k) if(getenv($k) !== false && getenv($k) !== '') $env[$k] = getenv($k);
		$opts['cwd'] = $dir;
		$opts['env'] = $env;
		return $this->run($cmd, $opts);
	}

	public function compose_ok(array $args, $opts = array(), $error = 'docker compose') {
		list($rc, $out) = $this->compose($args, $opts);
		if($rc != 0) {
			$lines = array_values(array_filter(explode("\n", $this->mask($out)), 'trim'));
			throw new appinstaller_exception($error.': '.mb_substr(trim(implode(' | ', array_slice($lines, -3))), 0, 600));
		}
		return $out;
	}

	public function docker(array $args, $opts = array()) {
		$env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C.UTF-8');
		$opts['env'] = $env;
		return $this->run(array_merge(array('docker'), $args), $opts);
	}

	public function make_data_dirs() {
		$this->run_as_web_ok(array('mkdir', '-p', '-m', '0750', '--', $this->data_dir()), $this->private_dir());
		foreach($this->services() as $svc) {
			if(empty($svc['volumes'])) continue;
			foreach($svc['volumes'] as $v) {
				$name = explode(':', $v)[0];
				if($name[0] == '@') continue;
				$d = $this->data_dir().'/'.$name;
				if(is_link($d)) throw new appinstaller_exception('symlink '.$d);
				if(!is_dir($d)) $this->run_as_web_ok(array('mkdir', '-m', '0750', '--', $d), $this->data_dir());
			}
		}
	}

	public function check_ports() {
		$own = array();
		list($rc, $out) = $this->docker(array('ps', '--filter', 'label=ispconfig.appinstaller='.$this->id(), '--format', '{{.Ports}}'), array('quiet' => true, 'log' => false));
		foreach($this->ports() as $name => $pp) {
			if(strpos($out, ':'.$pp[0].'->') !== false) continue; // our own container
			$sock = @stream_socket_server('tcp://127.0.0.1:'.$pp[0], $errno, $errstr);
			if(!$sock) throw new appinstaller_exception($this->tr('Port ', 'Port ').$pp[0].$this->tr(' ist auf dem Server bereits belegt (anderer Dienst). Bitte den Port-Bereich des App-Installers anpassen.', ' is already in use on the server (other service). Please adjust the port range of the app installer.'));
			fclose($sock);
		}
	}

	/** docker compose pull. Registries answer with errors now and then (rate limit, 429): three attempts. */
	public function pull_images() {
		for($attempt = 1; ; $attempt++) {
			list($rc, $out) = $this->compose(array('pull', '--quiet'), array('timeout' => 1800));
			if($rc == 0) return;
			if($attempt >= 3) throw new appinstaller_exception('docker compose pull: '.mb_substr(trim(implode(' | ', array_slice(array_filter(explode("\n", $this->mask($out)), 'trim'), -2))), 0, 500));
			$this->log($this->tr('Registry-Fehler, neuer Versuch in ', 'Registry error, retrying in ').(15 * $attempt).'s');
			sleep(15 * $attempt);
		}
	}

	public function wait_healthy($timeout = null) {
		if($timeout === null) $timeout = $this->startup_timeout();
		$ports = $this->ports();
		$first = reset($ports);
		$port = isset($ports['web']) ? $ports['web'][0] : $first[0];
		$path = $this->health_path();
		$start = time();
		$last = '';
		$restarts = array();
		while(time() - $start < $timeout) {
			if($path === null) {
				$s = @fsockopen('127.0.0.1', $port, $en, $es, 2);
				if($s) { fclose($s); $this->log('Port '.$port.' ok'); return true; }
			} else {
				try {
					list($code, $body) = $this->http_get('http://127.0.0.1:'.$port.$path, 10, array('Host: '.$this->web['domain']), null, false);
					if($code > 0 && $code < 500) { $this->log('HTTP '.$code.' '.$path); return true; }
					$last = 'HTTP '.$code;
				} catch(Throwable $e) { $last = $e->getMessage(); }
			}
			// container crashed?
			list($rc, $out) = $this->compose(array('ps', '-a', '--format', '{{.Service}} {{.State}} {{.ExitCode}}'), array('quiet' => true, 'log' => false));
			foreach(explode("\n", trim($out)) as $line) {
				$p = explode(' ', trim($line));
				if(count($p) >= 2 && $p[1] == 'restarting') {
					$restarts[$p[0]] = isset($restarts[$p[0]]) ? $restarts[$p[0]] + 1 : 1;
				}
				if(count($p) >= 2 && ((in_array($p[1], array('exited', 'dead')) && isset($p[2]) && $p[2] != '0') || (isset($restarts[$p[0]]) && $restarts[$p[0]] >= 4))) {
					$this->compose(array('logs', '--no-color', '--tail', '25', $p[0]), array('timeout' => 30));
					throw new appinstaller_exception($this->tr('Der Container ', 'Container ').$p[0].$this->tr(' ist abgestürzt (siehe Protokoll).', ' crashed (see log).'));
				}
			}
			sleep(3);
		}
		$this->compose(array('logs', '--no-color', '--tail', '30'), array('timeout' => 30));
		throw new appinstaller_exception($this->tr('Die App ist nach ', 'The app did not respond within ').$timeout.$this->tr(' Sekunden nicht erreichbar (', ' seconds (').$last.')');
	}

	/* ================================================================ lifecycle */

	public function install() {
		$this->load_website();
		$this->state = array_merge($this->state, array(
			'app_key' => $this->def['key'], 'kind' => $this->def['kind'], 'domain_id' => intval($this->inst['parent_domain_id']),
			'docroot' => $this->docroot(), 'web_user' => $this->web_user(), 'port' => intval($this->inst['port'])));
		try {
			$this->step(3, 'Prüfe Docker', 'Checking Docker');
			list($rc, $out) = $this->docker(array('version', '--format', '{{.Server.Version}}'), array('quiet' => true, 'log' => false));
			if($rc != 0) throw new appinstaller_exception($this->tr('Docker läuft auf diesem Server nicht.', 'Docker is not running on this server.'));
			$this->log('Docker '.trim($out));
			$this->check_ports();
			$this->admin_password();

			$this->step(8, 'Lege die Datenverzeichnisse an', 'Creating data directories');
			$this->make_data_dirs();
			$this->write_compose();
			$this->save_state();

			$this->step(15, 'Lade die Images (kann einige Minuten dauern)', 'Pulling images (may take a few minutes)');
			$this->pull_images();

			$this->pre_up();

			$this->step(55, 'Starte die Container', 'Starting containers');
			$this->compose_ok(array('up', '-d', '--remove-orphans'), array('timeout' => 600), 'docker compose up');

			$this->step(65, 'Warte, bis die App bereit ist', 'Waiting for the app to become ready');
			$this->wait_healthy();

			$this->step(80, 'Richte die App ein', 'Configuring the app');
			$this->post_up();
			$this->verify_stable();

			$this->step(96, 'Abschluss', 'Finishing');
			$this->state['installed'] = time();
			$this->state['run_state'] = 'running';
			$this->save_state();
			$info = array('hint' => $this->hint());
			$this->status('running', 100, $this->tr('Läuft', 'Running'), array(
				'installed_version' => $this->image_version(), 'url' => empty($this->def['proxy']) ? '' : $this->url(), 'admin_url' => $this->admin_url(),
				'message' => '', 'finished' => time(), 'info' => json_encode($info)));
			$this->send_mail();
			$this->status('running');
		} catch(Throwable $e) {
			$msg = $e->getMessage();
			$this->log('!! '.$msg);
			if(!($e instanceof appinstaller_exception)) $this->log($e->getFile().':'.$e->getLine());
			// stop what was started, keep data for a retry
			if(is_file($this->compose_file())) { try { $this->compose(array('down', '--remove-orphans'), array('timeout' => 300)); } catch(Throwable $x) {} }
			$this->save_state();
			$this->status('failed', 0, $this->tr('Fehlgeschlagen', 'Failed'), array('message' => mb_substr($this->mask($msg), 0, 1000), 'finished' => time()));
		}
	}

	/** the containers must still be running (no restart loop) a few seconds after the setup */
	public function verify_stable($seconds = 15) {
		sleep($seconds);
		list($rc, $out) = $this->docker(array('ps', '-a', '--filter', 'label=ispconfig.appinstaller='.$this->id(), '--format', '{{.Names}}'), array('quiet' => true, 'log' => false));
		foreach(array_filter(explode("\n", trim($out))) as $name) {
			list($rc, $st) = $this->docker(array('inspect', '-f', '{{.State.Status}} {{.RestartCount}}', trim($name)), array('quiet' => true, 'log' => false));
			$p = explode(' ', trim($st));
			if(count($p) == 2 && ($p[0] != 'running' || intval($p[1]) > 0)) {
				$this->docker(array('logs', '--tail', '25', trim($name)), array('timeout' => 30));
				throw new appinstaller_exception($this->tr('Der Container ', 'Container ').trim($name).$this->tr(' startet immer wieder neu (siehe Protokoll).', ' keeps restarting (see log).'));
			}
		}
	}

	/** version label of the main image (label org.opencontainers.image.version) */
	public function image_version() {
		$svcs = $this->services();
		$first = reset($svcs);
		// the service with the web UI (or the first one) is the app
		foreach($svcs as $sv) if(!empty($sv['ports'])) { $first = $sv; break; }
		list($rc, $out) = $this->docker(array('image', 'inspect', '--format', '{{index .Config.Labels "org.opencontainers.image.version"}}', $first['image']), array('quiet' => true, 'log' => false));
		$v = trim($out);
		if($rc != 0 || $v === '' || $v == '<no value>') {
			$tag = substr(strrchr($first['image'], ':'), 1);
			return $tag ? $tag : '';
		}
		return mb_substr($v, 0, 60);
	}

	public function remove() {
		$this->log($this->tr('Entferne die Container', 'Removing containers'));
		if(is_file($this->compose_file())) {
			// -v removes named Docker volumes (only used by apps that cannot store data in the website)
			$args = array('down', '--remove-orphans', '--timeout', '30');
			if($this->inst['remove_data'] == 'y') $args[] = '--volumes';
			$this->compose($args, array('timeout' => 300));
		}
		// leftovers (e.g. compose file missing)
		list($rc, $out) = $this->docker(array('ps', '-aq', '--filter', 'label=ispconfig.appinstaller='.$this->id()), array('quiet' => true, 'log' => false));
		foreach(array_filter(explode("\n", trim($out))) as $cid) $this->docker(array('rm', '-f', trim($cid)), array('quiet' => true));
		$this->docker(array('network', 'rm', $this->project()), array('quiet' => true, 'log' => false));
		if($this->inst['remove_data'] == 'y') {
			try {
				$this->load_website();
				if(is_dir($this->data_dir())) {
					$this->log($this->tr('Lösche die Daten in ', 'Deleting data in ').substr($this->data_dir(), strlen($this->docroot()) + 1));
					$this->rm_as_web($this->data_dir());
				}
			} catch(Throwable $e) { $this->log($e->getMessage()); }
		}
	}

	public function action($name) {
		if(!is_file($this->compose_file())) throw new appinstaller_exception('compose file missing');
		$this->load_website();
		switch($name) {
			case 'start':
				$this->write_compose();
				$this->compose_ok(array('up', '-d', '--remove-orphans'), array('timeout' => 600));
				$this->state['run_state'] = 'running';
				break;
			case 'stop':
				$this->compose_ok(array('stop', '--timeout', '30'), array('timeout' => 300));
				$this->state['run_state'] = 'stopped';
				break;
			case 'restart':
				$this->write_compose();
				$this->compose_ok(array('up', '-d', '--remove-orphans'), array('timeout' => 600));
				$this->compose_ok(array('restart', '--timeout', '30'), array('timeout' => 300));
				$this->state['run_state'] = 'running';
				break;
			case 'update_url':
				// new address (HTTP/HTTPS, domain): the compose file is built from the current website
				$this->write_compose();
				if($this->inst['run_state'] != 'stopped') {
					$this->compose_ok(array('up', '-d', '--remove-orphans'), array('timeout' => 600));
					$this->wait_healthy();
				}
				break;
			case 'update':
				$this->status('updating', 10, $this->tr('Lade neue Images', 'Pulling new images'));
				$this->write_compose();
				$this->pull_images();
				$this->status('updating', 60, $this->tr('Erstelle die Container neu', 'Recreating containers'));
				$this->compose_ok(array('up', '-d', '--remove-orphans'), array('timeout' => 600));
				$this->wait_healthy();
				$this->state['run_state'] = 'running';
				$this->status('running', 100, $this->tr('Läuft', 'Running'), array('installed_version' => $this->image_version()));
				break;
		}
		$this->save_state();
	}

	/**
	 * Called every minute by the monitor: status, statistics, logs, self-healing.
	 */
	public function monitor($run_state, $stats = null) {
		global $app;
		if(!is_file($this->compose_file())) return;
		// An app that is being installed, updated or removed, or whose installation failed, is left
		// alone: the self-healing below would start its containers half set up (the compose file
		// exists from the first step of an installation on).
		$cur = $app->dbmaster->queryOneRecord('SELECT state FROM appinstaller_status WHERE instance_id = ?', $this->id());
		if(!$cur || in_array($cur['state'], array('installing', 'removing', 'updating', 'failed', 'queued'))) return;
		list($rc, $out) = $this->compose(array('ps', '-a', '--format', 'json'), array('quiet' => true, 'log' => false, 'timeout' => 60));
		$containers = array();
		foreach(explode("\n", trim($out)) as $line) {
			$j = json_decode(trim($line), true);
			if(!is_array($j)) continue;
			if(isset($j[0]) && is_array($j[0])) { foreach($j as $x) $containers[] = $x; } else $containers[] = $j;
		}
		$expected = array_keys($this->services());
		$running = array();
		$parts = array();
		foreach($containers as $c) {
			$svc = isset($c['Service']) ? $c['Service'] : '?';
			$st = isset($c['State']) ? $c['State'] : '?';
			$health = isset($c['Health']) && $c['Health'] !== '' ? ' ('.$c['Health'].')' : '';
			$parts[] = $svc.': '.$st.$health;
			if($st == 'running') $running[] = $svc;
		}
		$all_running = count(array_diff($expected, $running)) == 0;
		$healed = false;
		if($run_state == 'running' && !$all_running) {
			$last = isset($this->state['last_heal']) ? intval($this->state['last_heal']) : 0;
			if(time() - $last > 300) {
				$this->state['last_heal'] = time();
				$this->save_state();
				$this->load_website();
				$this->write_compose();
				$this->compose(array('up', '-d', '--remove-orphans'), array('timeout' => 600, 'quiet' => true, 'log' => false));
				$healed = true;
			}
		}
		if($run_state == 'stopped' && count($running) > 0) {
			$this->compose(array('stop', '--timeout', '30'), array('timeout' => 300, 'quiet' => true, 'log' => false));
		}
		// memory / cpu
		$mem = ''; $cpu = '';
		if(count($running)) {
			if($stats === null) {
				$stats = array();
				list($rc, $sout) = $this->docker(array('stats', '--no-stream', '--format', '{{.Name}}|{{.CPUPerc}}|{{.MemUsage}}'), array('quiet' => true, 'log' => false, 'timeout' => 60));
				foreach(explode("\n", trim($sout)) as $l) { $p = explode('|', $l); if(count($p) == 3) $stats[$p[0]] = array($p[1], $p[2]); }
			}
			$m = array();
			foreach($stats as $cname => $v) {
				if(strpos($cname, $this->project().'-') === 0) $m[] = substr($cname, strlen($this->project()) + 1).' '.trim(explode('/', $v[1])[0]).' · CPU '.$v[0];
			}
			$mem = implode(', ', $m);
		}
		list($rc, $logs) = $this->compose(array('logs', '--no-color', '--tail', '60'), array('quiet' => true, 'log' => false, 'timeout' => 60));
		$info_rec = $app->dbmaster->queryOneRecord('SELECT info, state FROM appinstaller_status WHERE instance_id = ?', $this->id());
		if(!$info_rec || in_array($info_rec['state'], array('installing', 'removing', 'updating', 'failed', 'queued'))) return;
		$info = json_decode((string)$info_rec['info'], true);
		if(!is_array($info)) $info = array();
		$info['containers'] = implode(', ', $parts).($healed ? ' – '.$this->tr('neu gestartet', 'restarted') : '');
		$info['mem'] = $mem;
		$state = $all_running ? 'running' : ($run_state == 'stopped' ? 'stopped' : 'running');
		if(!$all_running && $run_state == 'running' && !$healed) $state = 'stopped';
		$app->dbmaster->query('UPDATE appinstaller_status SET state = ?, info = ?, container_log = ?, updated = ? WHERE instance_id = ?',
			$state, json_encode($info), mb_substr($this->mask($logs), -30000), time(), $this->id());
	}

	/* ------------------------------------------------------------------ helpers for recipes */

	public function exec_in($service, array $cmd, $input = null, $timeout = 120) {
		$args = array('exec', '-T');
		$args[] = $service;
		$args = array_merge($args, $cmd);
		return $this->compose($args, array('input' => $input, 'timeout' => $timeout));
	}

	public function api($method, $path, $body = null, $headers = array()) {
		$ports = $this->ports();
		$port = isset($ports['web']) ? $ports['web'][0] : reset($ports)[0];
		$ch = curl_init('http://127.0.0.1:'.$port.$path);
		$h = array_merge(array('Host: '.$this->web['domain'], 'Accept: application/json'), $headers);
		if($body !== null) $h[] = 'Content-Type: application/json';
		curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => ''));
		if($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
		$resp = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$err = curl_error($ch);
		if(PHP_VERSION_ID < 80000) curl_close($ch); // no-op since PHP 8.0, deprecated in 8.5
		if($resp === false) throw new appinstaller_exception('API '.$path.': '.$err);
		return array($code, $resp);
	}

	public function scheme() {
		return $this->is_https() ? 'https' : 'http';
	}
}
