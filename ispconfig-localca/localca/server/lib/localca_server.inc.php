<?php
/**
 * ISPConfig extension "localca" - server side (root).
 *
 * On the master (the server whose local database is the master database):
 *   - creates the CA (key: /var/lib/ispconfig-localca/ca.key, root 0600, never in the database)
 *   - issues, renews and re-issues website certificates and hands them to ISPConfig through the
 *     datalog (web_domain ssl_cert / ssl_key / ssl_action = save), exactly like a manually entered certificate
 * On every server:
 *   - installs the active CA certificate into the system trust store (PHP/curl of the apps trust it)
 */

require_once __DIR__.'/localca_lib.inc.php';

class localca_exception extends Exception {}

class localca_server {

	const DIR = '/var/lib/ispconfig-localca';
	const TRUST_PREFIX = 'ispconfig-localca-';

	private $db;        // master database
	private $settings;

	public function __construct() {
		global $app;
		$this->db = $app->dbmaster;
	}

	public static function is_master() {
		global $app;
		return isset($app->dbmaster) && $app->dbmaster === $app->db;
	}

	private function log($msg, $level = LOGLEVEL_DEBUG) {
		global $app;
		$app->log('localca: '.$msg, $level);
	}

	/* ------------------------------------------------------------ entry point */

	public function run() {
		$this->settings = localca_lib::settings($this->db);
		if(self::is_master()) {
			$fp = $this->lock();
			if(!$fp) return;
			try {
				$this->handle_ca_request();
				$this->process_certs();
			} finally {
				flock($fp, LOCK_UN);
				fclose($fp);
			}
		}
		$this->sync_trust_store();
	}

	private function lock() {
		if(!is_dir(self::DIR)) { mkdir(self::DIR, 0700, true); }
		chmod(self::DIR, 0700);
		$fp = fopen(self::DIR.'/run.lock', 'c');
		if(!$fp || !flock($fp, LOCK_EX | LOCK_NB)) return null;
		return $fp;
	}

	/* ------------------------------------------------------------ openssl */

	/** temporary openssl config (root-only directory) */
	private function openssl_config($sections) {
		$dir = self::DIR.'/tmp';
		if(!is_dir($dir)) mkdir($dir, 0700, true);
		chmod($dir, 0700);
		$file = $dir.'/openssl-'.bin2hex(random_bytes(6)).'.cnf';
		$txt = "[ req ]\ndistinguished_name = req_dn\nprompt = no\n\n[ req_dn ]\n\n";
		foreach($sections as $name => $lines) {
			$txt .= "[ ".$name." ]\n".implode("\n", $lines)."\n\n";
		}
		file_put_contents($file, $txt);
		chmod($file, 0600);
		return $file;
	}

	private function openssl_errors() {
		$e = array();
		while(($m = openssl_error_string()) !== false) $e[] = $m;
		return implode('; ', array_slice($e, 0, 5));
	}

	private function random_serial() {
		return random_int(1 << 40, PHP_INT_MAX);
	}

	/* ------------------------------------------------------------ CA */

	private function handle_ca_request() {
		$req = json_decode((string)$this->settings['ca_request'], true);
		if(!is_array($req)) return;
		localca_lib::set_setting($this->db, 'ca_request', '');
		localca_lib::set_setting($this->db, 'ca_error', '');
		try {
			$old = localca_lib::active_ca($this->db);
			if($old && empty($req['replace'])) throw new localca_exception('A CA already exists.');
			$id = $this->create_ca($req);
			if($old) {
				$this->db->query("UPDATE localca_ca SET active = 'n' WHERE id <> ?", $id);
				// every certificate of the old CA is issued again by the new one
				$this->db->query("UPDATE localca_cert SET state = 'requested', reason = 'new_ca', updated = ? WHERE state IN ('issued','failed')", time());
				// the old key is not needed any more (nothing is signed with it again): remove it
				foreach(glob(self::DIR.'/ca-*.key') as $f) {
					if($f !== self::DIR.'/ca-'.$id.'.key') { file_put_contents($f, str_repeat("\0", filesize($f))); unlink($f); }
				}
				$this->log('new CA '.$id.' replaces CA '.$old['id'], LOGLEVEL_WARN);
			}
		} catch(Throwable $e) {
			localca_lib::set_setting($this->db, 'ca_error', mb_substr($e->getMessage(), 0, 1000));
			$this->log('CA creation failed: '.$e->getMessage(), LOGLEVEL_WARN);
		}
	}

	private function create_ca($req) {
		global $conf;
		$name = trim((string)$req['name']);
		if($name === '' || mb_strlen($name) > 64) throw new localca_exception('Invalid CA name.');
		$years = max(1, min(30, intval($req['years'])));
		$invalid = array();
		$constraints = localca_lib::parse_constraints(implode("\n", (array)$req['constraints']), $invalid);
		if(!empty($invalid)) throw new localca_exception('Invalid domains: '.implode(', ', $invalid));

		$ext = array(
			'basicConstraints = critical, CA:TRUE, pathlen:0',
			'keyUsage = critical, keyCertSign, cRLSign',
			'subjectKeyIdentifier = hash',
			'extendedKeyUsage = serverAuth',
		);
		if(!empty($constraints)) {
			$nc = array();
			foreach($constraints as $c) $nc[] = 'permitted;DNS:'.$c;
			// without an IP subtree IP addresses would not be constrained at all
			$nc[] = 'excluded;IP:0.0.0.0/0.0.0.0';
			$nc[] = 'excluded;IP:::/::';
			$ext[] = 'nameConstraints = critical, '.implode(', ', $nc);
		}
		$cnf = $this->openssl_config(array('v3_ca' => $ext));
		try {
			$key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072, 'config' => $cnf));
			if(!$key) throw new localca_exception('Key generation failed: '.$this->openssl_errors());
			$dn = array('commonName' => $name, 'organizationName' => mb_substr($name, 0, 64), 'organizationalUnitName' => 'ISPConfig localca');
			$csr = openssl_csr_new($dn, $key, array('digest_alg' => 'sha256', 'config' => $cnf));
			if(!$csr) throw new localca_exception('CSR failed: '.$this->openssl_errors());
			$days = intval($years * 365.25);
			$x509 = openssl_csr_sign($csr, null, $key, $days, array('digest_alg' => 'sha256', 'config' => $cnf, 'x509_extensions' => 'v3_ca'), $this->random_serial());
			if(!$x509) throw new localca_exception('Signing failed: '.$this->openssl_errors());
			openssl_x509_export($x509, $cert_pem);
			openssl_pkey_export($key, $key_pem, null, array('config' => $cnf));
		} finally {
			@unlink($cnf);
		}
		$info = openssl_x509_parse($cert_pem);

		$this->db->query('INSERT INTO localca_ca (name, cert, fingerprint, fingerprint_sha1, constraints, not_before, not_after, server_id, active, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			$name, $cert_pem, localca_lib::fingerprint($cert_pem), localca_lib::fingerprint($cert_pem, 'sha1'), json_encode($constraints),
			intval($info['validFrom_time_t']), intval($info['validTo_time_t']), intval($conf['server_id']), 'n', time());
		$id = intval($this->db->insertID());
		if($id <= 0) throw new localca_exception('Could not store the CA.');

		// key next to the record id; the record becomes active only after the key is on disk
		$keyfile = self::DIR.'/ca-'.$id.'.key';
		$old_umask = umask(0077);
		file_put_contents($keyfile.'.tmp', $key_pem);
		umask($old_umask);
		chmod($keyfile.'.tmp', 0600);
		rename($keyfile.'.tmp', $keyfile);
		file_put_contents(self::DIR.'/ca-'.$id.'.crt', $cert_pem);
		chmod(self::DIR.'/ca-'.$id.'.crt', 0644);
		$this->db->query("UPDATE localca_ca SET active = 'y' WHERE id = ?", $id);
		$this->log('CA '.$id.' created ('.$name.')', LOGLEVEL_WARN);
		return $id;
	}

	private function load_ca() {
		$ca = localca_lib::active_ca($this->db);
		if(!$ca) return null;
		$keyfile = self::DIR.'/ca-'.intval($ca['id']).'.key';
		if(!is_file($keyfile)) {
			$this->log('key of CA '.$ca['id'].' not found ('.$keyfile.')', LOGLEVEL_WARN);
			return null;
		}
		$ca['key_pem'] = file_get_contents($keyfile);
		$ca['constraint_list'] = localca_lib::constraints_of($ca);
		return $ca;
	}

	/* ------------------------------------------------------------ certificates */

	private function process_certs() {
		$ca = null;
		$now = time();
		$renew = max(1, intval($this->settings['renew_days'])) * 86400;

		// websites created after "automatically for new websites" was switched on
		if($this->settings['auto_new'] == 'y' && localca_lib::active_ca($this->db)) {
			$rows = $this->db->queryAllRecords("SELECT w.domain_id, w.domain FROM web_domain w LEFT JOIN localca_cert c ON c.domain_id = w.domain_id
				WHERE w.type IN ('vhost','vhostsubdomain','vhostalias') AND w.domain_id > ? AND w.`ssl` = 'n' AND w.ssl_letsencrypt = 'n' AND c.id IS NULL",
				intval($this->settings['auto_from_id']));
			$auto_ca = $rows ? $this->load_ca() : null;
			foreach((array)$rows as $r) {
				if(!$auto_ca) break;
				// only websites whose domain the CA may sign; the others simply stay without SSL
				$w = $this->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $r['domain_id']);
				if(!$w || !localca_lib::name_allowed(localca_lib::ascii($w['domain']), $auto_ca['constraint_list'])) continue;
				$this->db->query("INSERT IGNORE INTO localca_cert (domain_id, domain, state, reason, redirect, auto, requested, updated) VALUES (?, ?, 'requested', 'auto', ?, 'y', ?, ?)",
					$r['domain_id'], $r['domain'], $this->settings['auto_redirect'] == 'y' ? 'y' : 'n', $now, $now);
			}
		}

		$rows = $this->db->queryAllRecords("SELECT * FROM localca_cert WHERE state IN ('requested','issued') ORDER BY id");
		foreach((array)$rows as $row) {
			$web = $this->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $row['domain_id']);
			if(!$web) {
				$this->db->query('DELETE FROM localca_cert WHERE id = ?', $row['id']);
				continue;
			}
			if($row['state'] == 'issued') {
				// someone else took over the SSL of the website (Let's Encrypt, own certificate, SSL off)
				$fp = localca_lib::fingerprint($web['ssl_cert']);
				if($web['ssl'] != 'y' || $web['ssl_letsencrypt'] == 'y' || $fp !== $row['fingerprint']) {
					$this->db->query("UPDATE localca_cert SET state = 'replaced', updated = ? WHERE id = ?", $now, $row['id']);
					continue;
				}
				if(!$ca) $ca = $this->load_ca();
				if(!$ca) continue;
				$n = localca_lib::website_names($this->db, $web, $ca['constraint_list']);
				$reason = '';
				if(intval($row['ca_id']) != intval($ca['id'])) $reason = 'new_ca';
				elseif(!localca_lib::same_names($n['names'], json_decode((string)$row['names'], true))) $reason = 'names';
				elseif(intval($row['not_after']) - $now < $renew) $reason = 'renew';
				if($reason === '') continue;
				$row['reason'] = $reason;
			}
			if(!$ca) $ca = $this->load_ca();
			if(!$ca) continue;
			try {
				$this->issue($ca, $row, $web);
			} catch(Throwable $e) {
				$this->db->query("UPDATE localca_cert SET state = 'failed', message = ?, updated = ? WHERE id = ?", mb_substr($e->getMessage(), 0, 1000), $now, $row['id']);
				$this->log('certificate for '.$web['domain'].' failed: '.$e->getMessage(), LOGLEVEL_WARN);
			}
		}
	}

	private function issue($ca, $row, $web) {
		$n = localca_lib::website_names($this->db, $web, $ca['constraint_list']);
		if(empty($n['names']) || !in_array(localca_lib::ascii($web['domain']), $n['names'])) {
			throw new localca_exception('domain_not_allowed');
		}
		if(!in_array($web['type'], array('vhost', 'vhostsubdomain', 'vhostalias'))) throw new localca_exception('Not a website.');

		$days = max(1, min(localca_lib::MAX_LEAF_DAYS, intval($this->settings['leaf_days'])));
		// a certificate must not outlive its CA
		$days = max(1, min($days, intval((intval($ca['not_after']) - time()) / 86400) - 1));

		$alt = array();
		foreach(array_values($n['names']) as $i => $name) $alt[] = 'DNS.'.($i + 1).' = '.$name;
		$cnf = $this->openssl_config(array(
			'v3_leaf' => array(
				'basicConstraints = critical, CA:FALSE',
				'keyUsage = critical, digitalSignature, keyEncipherment',
				'extendedKeyUsage = serverAuth',
				'subjectKeyIdentifier = hash',
				'authorityKeyIdentifier = keyid',
				'subjectAltName = @alt_names',
			),
			'alt_names' => $alt,
		));
		try {
			$key = openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => $cnf));
			if(!$key) throw new localca_exception('Key generation failed: '.$this->openssl_errors());
			$cn = $n['names'][0];
			$csr = openssl_csr_new(array('commonName' => $cn), $key, array('digest_alg' => 'sha256', 'config' => $cnf));
			if(!$csr) throw new localca_exception('CSR failed: '.$this->openssl_errors());
			$x509 = openssl_csr_sign($csr, $ca['cert'], $ca['key_pem'], $days, array('digest_alg' => 'sha256', 'config' => $cnf, 'x509_extensions' => 'v3_leaf'), $this->random_serial());
			if(!$x509) throw new localca_exception('Signing failed: '.$this->openssl_errors());
			openssl_x509_export($x509, $cert_pem);
			openssl_pkey_export($key, $key_pem, null, array('config' => $cnf));
		} finally {
			@unlink($cnf);
		}
		$info = openssl_x509_parse($cert_pem);

		// hand it to ISPConfig like a manually entered certificate; the web server writes the files
		$update = array(
			'ssl' => 'y',
			'ssl_letsencrypt' => 'n',
			'ssl_domain' => $web['domain'],
			'ssl_request' => '',
			'ssl_cert' => $cert_pem,
			'ssl_key' => $key_pem,
			'ssl_bundle' => '',
			'ssl_action' => 'save',
		);
		$redirect_set = $row['redirect_set'];
		if($row['redirect'] == 'y' && $web['rewrite_to_https'] != 'y') {
			$update['rewrite_to_https'] = 'y';
			$redirect_set = 'y';
		}
		$this->db->datalogUpdate('web_domain', $update, 'domain_id', $web['domain_id']);

		$this->db->query("UPDATE localca_cert SET state = 'issued', domain = ?, reason = ?, names = ?, skipped = ?, ca_id = ?, serial = ?, fingerprint = ?, not_before = ?, not_after = ?, redirect_set = ?, message = '', updated = ? WHERE id = ?",
			$web['domain'], (string)$row['reason'], json_encode($n['names']), json_encode($n['skipped']), $ca['id'], strtoupper((string)$info['serialNumberHex']),
			localca_lib::fingerprint($cert_pem), intval($info['validFrom_time_t']), intval($info['validTo_time_t']), $redirect_set, time(), $row['id']);
		$this->log('certificate for '.$web['domain'].' issued ('.implode(', ', $n['names']).')', LOGLEVEL_DEBUG);
	}

	/* ------------------------------------------------------------ trust store */

	private function trust_dir() {
		if(is_dir('/usr/local/share/ca-certificates') && is_executable('/usr/sbin/update-ca-certificates')) {
			return array('/usr/local/share/ca-certificates', array('/usr/sbin/update-ca-certificates'));
		}
		if(is_dir('/etc/pki/ca-trust/source/anchors') && is_executable('/usr/bin/update-ca-trust')) {
			return array('/etc/pki/ca-trust/source/anchors', array('/usr/bin/update-ca-trust', 'extract'));
		}
		return null;
	}

	public function sync_trust_store($remove_all = false) {
		$t = $this->trust_dir();
		if(!$t) return;
		list($dir, $cmd) = $t;
		$want = array();
		if(!$remove_all && $this->settings['trust_servers'] == 'y') {
			$ca = localca_lib::active_ca($this->db);
			if($ca && trim((string)$ca['cert']) !== '') $want[self::TRUST_PREFIX.intval($ca['id']).'.crt'] = trim($ca['cert'])."\n";
		}
		$changed = false;
		foreach(glob($dir.'/'.self::TRUST_PREFIX.'*.crt') as $f) {
			if(!isset($want[basename($f)])) { unlink($f); $changed = true; }
		}
		foreach($want as $name => $pem) {
			$f = $dir.'/'.$name;
			if(!is_file($f) || file_get_contents($f) !== $pem) {
				file_put_contents($f, $pem);
				chmod($f, 0644);
				$changed = true;
			}
		}
		if($changed) {
			$p = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
			if(is_resource($p)) proc_close($p);
			$this->log('trust store updated', LOGLEVEL_DEBUG);
		}
	}
}
