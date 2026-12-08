<?php

/**
 * ISPConfig extension "sslimport": certificate analysis.
 *
 * Takes uploaded files (PEM, DER, PKCS#12, PKCS#7, ZIP) and builds the three
 * values ISPConfig needs in the SSL tab of a website: private key, certificate
 * and CA bundle. Pure PHP + ext-openssl, no ISPConfig dependencies, so the same
 * class is used by the AJAX endpoint, the save-time check and the unit tests.
 *
 * All messages are returned as codes with parameters; the panel translates them.
 */
class sslimport_cert {

	// limits
	public $max_files = 20;
	public $max_file_bytes = 1048576;        // 1 MB per file (also per ZIP entry)
	public $max_total_bytes = 4194304;       // 4 MB in total after unpacking
	public $max_zip_entries = 50;
	public $max_chain = 10;
	public $max_certs = 200;
	public $max_keys = 20;
	/** highest PBKDF2/PKCS#12 iteration count accepted (the cost is chosen by the file) */
	public $max_kdf_iterations = 2000000;

	// AIA (fetching missing intermediate certificates)
	public $aia_enabled = true;
	public $aia_allow_private = false;       // allow fetching from private/loopback addresses
	public $aia_max_fetches = 4;
	public $aia_timeout = 6;
	public $aia_max_bytes = 102400;
	public $aia_total_seconds = 15;          // overall time budget for all AIA downloads of one analysis
	public $aia_ports = array(80, 443);
	/** @var array addresses AIA must never contact (panel and ISPConfig servers; filled by the panel) */
	public $aia_deny_ips = array();
	/** @var callable|null fn(string $url): string|false  (tests replace the network) */
	public $aia_fetcher = null;

	// trust store for the "publicly trusted" check
	public $ca_file = null;
	public $ca_dir = null;

	public $openssl_bin = 'openssl';
	public $openssl_timeout = 15;            // seconds for the openssl CLI (legacy PFX)
	public $tmp_dir = null;
	public $now = null;                      // unix time, tests may fix it
	public $expire_warn_days = 14;

	private $errors = array();
	private $warnings = array();
	private $notes = array();
	private $files_info = array();
	private $need_password = false;
	private $password_wrong = false;

	/** @var array pool of certificates: fp => array(cert, pem, parsed, source, file) */
	private $certs = array();
	/** @var array list of keys: array(key, pem, file, details) */
	private $keys = array();
	/** @var array list of CSRs: array(pem, pubkey, file) */
	private $csrs = array();
	private $total_bytes = 0;
	private $aia_fetches = 0;
	private $aia_deadline = 0;
	/** password problems; errors only if no usable result is found without the locked file */
	private $pw_problems = array();
	private $tmp_files = array();
	private $limit_warned = array();

	public function __construct() {
		$loc = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : array();
		foreach(array('/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', isset($loc['default_cert_file']) ? $loc['default_cert_file'] : '') as $f) {
			if($f != '' && is_readable($f)) { $this->ca_file = $f; break; }
		}
		if(isset($loc['default_cert_dir']) && is_dir($loc['default_cert_dir'])) $this->ca_dir = $loc['default_cert_dir'];
		$this->tmp_dir = sys_get_temp_dir();
		// temp files may hold private keys: remove them even if the request dies
		register_shutdown_function(array($this, 'cleanup'));
	}

	public function cleanup() {
		foreach($this->tmp_files as $f => $x) { if(is_file($f)) @unlink($f); }
		$this->tmp_files = array();
	}

	/* ------------------------------------------------------------------
	 * messages
	 * ------------------------------------------------------------------ */

	private function err($code, $params = array()) { $this->errors[] = array('code' => $code, 'params' => $params); }
	private function warn($code, $params = array()) { $this->warnings[] = array('code' => $code, 'params' => $params); }
	private function note($code, $params = array()) { $this->notes[] = array('code' => $code, 'params' => $params); }

	private function reset() {
		$this->errors = $this->warnings = $this->notes = $this->files_info = array();
		$this->certs = $this->keys = $this->csrs = array();
		$this->need_password = $this->password_wrong = false;
		$this->total_bytes = 0;
		$this->aia_fetches = 0;
		$this->aia_deadline = 0;
		$this->pw_problems = array();
		$this->limit_warned = array();
		while(openssl_error_string() !== false);
	}

	private function now() { return $this->now === null ? time() : $this->now; }

	/* ------------------------------------------------------------------
	 * public API
	 * ------------------------------------------------------------------ */

	/**
	 * Analyse uploaded files.
	 *
	 * @param array  $files     list of array('name' => string, 'data' => string)
	 * @param string $password  password for PKCS#12 / encrypted keys ('' = none)
	 * @param array  $domains   list of array('name' => 'example.com', 'kind' => 'main|www|alias|alias_www|subdomain|wildcard')
	 * @param array  $existing  array('key' => PEM from the form, 'csr' => PEM from the form)
	 * @return array result, see README / build_result()
	 */
	public function analyze($files, $password = '', $domains = array(), $existing = array()) {
		$this->reset();

		if(!is_array($files) || count($files) == 0) {
			$this->err('err_no_files');
			return $this->build_result(null, null, array(), $domains, null);
		}
		if(count($files) > $this->max_files) {
			$this->err('err_too_many_files', array($this->max_files));
			return $this->build_result(null, null, array(), $domains, null);
		}

		// CSR from the form: lets the result keep it when it belongs to the certificate
		if(!empty($existing['csr']) && trim($existing['csr']) != '') {
			foreach($this->pem_blocks($existing['csr']) as $b) {
				if($b['label'] != 'CERTIFICATE REQUEST' && $b['label'] != 'NEW CERTIFICATE REQUEST') continue;
				$pem = '-----BEGIN CERTIFICATE REQUEST-----'."\n".chunk_split($b['body'], 64, "\n").'-----END CERTIFICATE REQUEST-----'."\n";
				$pub = @openssl_csr_get_public_key($pem);
				if($pub !== false) $this->csrs[] = array('pem' => $pem, 'pub' => $this->pubkey_pem($pub), 'file' => '', 'existing' => true);
				break;
			}
			while(openssl_error_string() !== false);
		}

		foreach($files as $f) {
			$name = isset($f['name']) ? $this->clean_name($f['name']) : 'file';
			$data = isset($f['data']) ? (string)$f['data'] : '';
			$this->ingest($name, $data, $password, 0);
		}

		if(count($this->certs) == 0) {
			$this->flush_pw_problems();
			if(count($this->keys) == 0 && count($this->csrs) == 0 && !$this->need_password) $this->err('err_nothing_found');
			elseif(!$this->need_password) $this->err('err_no_certificate');
			return $this->build_result(null, null, array(), $domains, null);
		}

		// choose the server certificate
		list($leaf_fp, $key, $key_source) = $this->select_leaf($existing, $domains);
		if($leaf_fp === null) {
			$this->flush_pw_problems();
			return $this->build_result(null, null, array(), $domains, null);
		}

		if($key !== null) {
			// a complete pair was found without the locked file: report it, do not block
			foreach($this->pw_problems as $pp) $this->warn('warn_locked_ignored', $pp['params']);
			$this->pw_problems = array();
			$this->need_password = $this->password_wrong = false;
		} else {
			$this->flush_pw_problems();
		}
		$chain = $this->build_chain($leaf_fp);
		return $this->build_result($leaf_fp, $key, $chain, $domains, $key_source);
	}

	private function flush_pw_problems() {
		foreach($this->pw_problems as $pp) $this->errors[] = $pp;
		$this->pw_problems = array();
	}

	/**
	 * Check the three text fields of the SSL tab before saving.
	 * Only blocking problems are returned as errors.
	 *
	 * @return array array('errors' => [...], 'warnings' => [...], 'key' => normalized key or null)
	 */
	public function validate_fields($key_pem, $cert_pem, $bundle_pem) {
		$this->reset();
		$key_pem = $this->nl($key_pem);
		$cert_pem = $this->nl($cert_pem);
		$bundle_pem = $this->nl($bundle_pem);

		// certificate field: one or more CERTIFICATE blocks, nothing else
		$blocks = $this->pem_blocks($cert_pem);
		$cert_blocks = array();
		foreach($blocks as $b) {
			if($b['label'] == 'CERTIFICATE') $cert_blocks[] = $b;
			elseif($this->is_cert_label($b['label'])) $this->err('err_field_label', array($b['label']));
			else { $this->err('err_field_cert_foreign', array($b['label'])); }
		}
		if(trim($cert_pem) != '' && count($blocks) == 0) $this->err('err_field_cert_invalid');
		$leaf = null;
		if(count($cert_blocks) > 0) {
			$leaf = @openssl_x509_read($this->normalize_cert_block($cert_blocks[0]['pem']));
			if($leaf === false) $this->err('err_field_cert_invalid');
		}

		// bundle field: only certificates
		if(trim($bundle_pem) != '') {
			$bblocks = $this->pem_blocks($bundle_pem);
			if(count($bblocks) == 0) $this->err('err_field_bundle_invalid');
			foreach($bblocks as $b) {
				if(!$this->is_cert_label($b['label'])) { $this->err('err_field_bundle_foreign', array($b['label'])); continue; }
				if($b['label'] != 'CERTIFICATE') { $this->err('err_field_label', array($b['label'])); continue; }
				if(@openssl_x509_read($this->normalize_cert_block($b['pem'])) === false) $this->err('err_field_bundle_invalid');
			}
		}

		// key field
		$key = null;
		$normalized_key = null;
		if(trim($key_pem) != '') {
			$kblocks = $this->pem_blocks($key_pem);
			$kb = null;
			foreach($kblocks as $b) {
				if($this->is_key_label($b['label'])) { $kb = $b; break; }
			}
			if($kb === null) {
				$this->err('err_field_key_invalid');
			} elseif($this->is_encrypted_key_block($kb)) {
				$this->err('err_field_key_encrypted');
			} else {
				$key = @openssl_pkey_get_private($kb['pem']);
				if($key === false) $this->err('err_field_key_invalid');
				else $normalized_key = $kb['pem'];
			}
		}

		if($leaf && $key && !openssl_x509_check_private_key($leaf, $key)) {
			$this->err('err_key_mismatch_existing');
		}

		if($leaf) {
			$p = openssl_x509_parse($leaf);
			if($p && isset($p['validTo_time_t']) && $p['validTo_time_t'] < $this->now()) {
				$this->err('err_expired', array(gmdate('Y-m-d', $p['validTo_time_t'])));
			}
			if($p && stripos($this->san_string($p), '.acme.invalid') !== false) $this->err('err_acme_invalid');
		}

		while(openssl_error_string() !== false);
		return array('errors' => $this->errors, 'warnings' => $this->warnings, 'key' => $normalized_key);
	}

	/* ------------------------------------------------------------------
	 * reading files
	 * ------------------------------------------------------------------ */

	private function clean_name($name) {
		$name = basename(str_replace('\\', '/', (string)$name));
		$name = preg_replace('/[\x00-\x1f\x7f]/', '', $name);
		if(function_exists('mb_substr')) $name = mb_substr($name, 0, 120, 'UTF-8');
		else $name = substr($name, 0, 120);
		return $name == '' ? 'file' : $name;
	}

	private function add_file_info($name, $kind, $detail = '', $count = 0) {
		$this->files_info[] = array('name' => $name, 'kind' => $kind, 'detail' => $detail, 'count' => $count);
	}

	/**
	 * Detect the format of one file and collect certificates, keys and CSRs.
	 */
	private function ingest($name, $data, $password, $depth) {
		$len = strlen($data);
		if($len == 0) { $this->add_file_info($name, 'empty'); $this->warn('warn_file_empty', array($name)); return; }
		if($len > $this->max_file_bytes) { $this->add_file_info($name, 'too_large'); $this->err('err_file_too_large', array($name, $this->max_file_bytes)); return; }
		$this->total_bytes += $len;
		if($this->total_bytes > $this->max_total_bytes) { $this->add_file_info($name, 'too_large'); $this->err('err_total_too_large', array($this->max_total_bytes)); return; }

		// ZIP
		if(substr($data, 0, 4) === "PK\x03\x04" || substr($data, 0, 4) === "PK\x05\x06") {
			if($depth > 0) { $this->add_file_info($name, 'ignored', 'nested_zip'); $this->warn('warn_nested_zip', array($name)); return; }
			$this->ingest_zip($name, $data, $password);
			return;
		}

		// strip UTF-8 BOM / UTF-16 (Windows exports)
		if(substr($data, 0, 3) === "\xEF\xBB\xBF") $data = substr($data, 3);
		if(substr($data, 0, 2) === "\xFF\xFE" || substr($data, 0, 2) === "\xFE\xFF") {
			$conv = function_exists('mb_convert_encoding') ? @mb_convert_encoding($data, 'UTF-8', 'UTF-16') : false;
			if($conv !== false && strpos($conv, '-----BEGIN') !== false) $data = $conv;
		}

		// PEM text
		if(strpos($data, '-----BEGIN ') !== false) {
			$this->ingest_pem($name, $data, $password);
			return;
		}

		// base64 without PEM header (some Windows .cer exports)
		$trim = trim($data);
		if($trim !== '' && strlen($trim) < 200000 && preg_match('/^[A-Za-z0-9+\/=\r\n\t ]+$/', $trim)) {
			$bin = base64_decode(preg_replace('/\s+/', '', $trim), true);
			if($bin !== false && strlen($bin) > 64 && ord($bin[0]) == 0x30) {
				$this->ingest_der($name, $bin, $password);
				return;
			}
		}

		// binary DER / PKCS#12
		if(ord($data[0]) == 0x30) {
			$this->ingest_der($name, $data, $password);
			return;
		}

		$this->add_file_info($name, 'unknown');
		$this->warn('warn_file_unknown', array($name));
	}

	private function ingest_zip($name, $data, $password) {
		if(!class_exists('ZipArchive')) { $this->add_file_info($name, 'zip'); $this->err('err_zip_unsupported'); return; }
		$tmp = $this->tmpfile('zip', $data);
		if($tmp === false) { $this->err('err_internal'); return; }
		$zip = new ZipArchive();
		$res = $zip->open($tmp);
		if($res !== true) { $this->rm_tmp($tmp); $this->add_file_info($name, 'zip'); $this->err('err_zip_invalid', array($name)); return; }

		$count = $zip->numFiles;
		$this->add_file_info($name, 'zip', '', $count);
		if($count > $this->max_zip_entries) {
			$this->err('err_zip_too_many', array($name, $this->max_zip_entries));
			$zip->close(); $this->rm_tmp($tmp); return;
		}
		$used = 0;
		$entries = array();
		for($i = 0; $i < $count; $i++) {
			$st = $zip->statIndex($i);
			if(!$st) continue;
			$ename = $st['name'];
			if(substr($ename, -1) == '/') continue;                                // directory
			if(strpos($ename, '__MACOSX/') === 0 || strpos(basename($ename), '._') === 0 || basename($ename) == '.DS_Store') continue;
			if(!preg_match('/\.(pem|crt|cer|cert|der|key|ca|ca-bundle|bundle|chain|p7b|p7c|p7|pfx|p12|csr|req|txt|zip)$/i', $ename) && strpos(basename($ename), '.') !== false) {
				$this->add_file_info($name.' › '.$this->clean_name($ename), 'ignored', 'extension');
				continue;
			}
			if($st['size'] > $this->max_file_bytes) {
				$this->add_file_info($name.' › '.$this->clean_name($ename), 'too_large');
				$this->err('err_file_too_large', array($this->clean_name($ename), $this->max_file_bytes));
				continue;
			}
			// read with a hard limit, the size field in the archive may lie
			$fp = $zip->getStream($ename);
			if(!$fp) continue;
			$content = '';
			while(!feof($fp) && strlen($content) <= $this->max_file_bytes) {
				$chunk = fread($fp, 65536);
				if($chunk === false || $chunk === '') break;
				$content .= $chunk;
			}
			fclose($fp);
			if(strlen($content) > $this->max_file_bytes) {
				$this->err('err_file_too_large', array($this->clean_name($ename), $this->max_file_bytes));
				continue;
			}
			$used++;
			$entries[] = array($name.' › '.$this->clean_name($ename), $content);
		}
		$zip->close();
		$this->rm_tmp($tmp); // may contain a plain private key
		foreach($entries as $en) $this->ingest($en[0], $en[1], $password, 1);
		if($used == 0) $this->warn('warn_zip_empty', array($name));
	}

	/**
	 * Split a text into PEM blocks.
	 * @return array list of array('label' => 'CERTIFICATE', 'pem' => '-----BEGIN ...-----END ...-----', 'body' => inner text)
	 */
	public function pem_blocks($text) {
		$text = $this->nl($text);
		$out = array();
		if(preg_match_all('/-----BEGIN ([A-Z0-9 ]{1,40})-----\n?(.*?)\n?-----END \1-----/s', $text, $m, PREG_SET_ORDER)) {
			foreach($m as $x) {
				$lines = array();
				foreach(explode("\n", $x[2]) as $l) { $l = trim($l); if($l !== '') $lines[] = $l; }
				// keep RFC 1421 headers (Proc-Type/DEK-Info) separated by a blank line
				$body = array(); $headers = array();
				foreach($lines as $l) {
					if(strpos($l, ':') !== false && count($body) == 0) $headers[] = $l; else $body[] = $l;
				}
				$inner = (count($headers) ? implode("\n", $headers)."\n\n" : '').implode("\n", $body);
				$out[] = array(
					'label' => $x[1],
					'pem' => '-----BEGIN '.$x[1]."-----\n".$inner."\n-----END ".$x[1].'-----'."\n",
					'body' => implode('', $body),
					'headers' => $headers
				);
			}
		}
		return $out;
	}

	private function is_cert_label($label) { return in_array($label, array('CERTIFICATE', 'X509 CERTIFICATE', 'TRUSTED CERTIFICATE'), true); }
	private function is_key_label($label) { return in_array($label, array('PRIVATE KEY', 'RSA PRIVATE KEY', 'EC PRIVATE KEY', 'ENCRYPTED PRIVATE KEY'), true); }

	private function is_encrypted_key_block($b) {
		if($b['label'] == 'ENCRYPTED PRIVATE KEY') return true;
		foreach($b['headers'] as $h) if(stripos($h, 'ENCRYPTED') !== false) return true;
		return false;
	}

	private function normalize_cert_block($pem) {
		// TRUSTED/X509 CERTIFICATE -> plain CERTIFICATE for openssl_x509_read
		return preg_replace('/-----(BEGIN|END) (X509 |TRUSTED )CERTIFICATE-----/', '-----$1 CERTIFICATE-----', $pem);
	}

	private function ingest_pem($name, $data, $password) {
		$blocks = $this->pem_blocks($data);
		if(count($blocks) == 0) { $this->add_file_info($name, 'unknown'); $this->warn('warn_file_unknown', array($name)); return; }
		$found = array();
		foreach($blocks as $b) {
			$label = $b['label'];
			if($this->is_cert_label($label)) {
				$c = @openssl_x509_read($this->normalize_cert_block($b['pem']));
				if($c === false) { $this->warn('warn_block_invalid', array($name, $label)); continue; }
				$this->add_cert($c, 'upload', $name);
				$found['cert'] = (isset($found['cert']) ? $found['cert'] : 0) + 1;
			} elseif($this->is_key_label($label)) {
				if($this->add_key_pem($b, $password, $name)) $found['key'] = (isset($found['key']) ? $found['key'] : 0) + 1;
			} elseif($label == 'CERTIFICATE REQUEST' || $label == 'NEW CERTIFICATE REQUEST') {
				$pem = '-----BEGIN CERTIFICATE REQUEST-----'."\n".chunk_split($b['body'], 64, "\n").'-----END CERTIFICATE REQUEST-----'."\n";
				$pub = @openssl_csr_get_public_key($pem);
				if($pub === false) { $this->warn('warn_block_invalid', array($name, $label)); continue; }
				$this->csrs[] = array('pem' => $pem, 'pub' => $this->pubkey_pem($pub), 'file' => $name);
				$found['csr'] = (isset($found['csr']) ? $found['csr'] : 0) + 1;
			} elseif($label == 'PKCS7' || $label == 'CERTIFICATE CHAIN') {
				$n = $this->ingest_pkcs7('-----BEGIN PKCS7-----'."\n".chunk_split($b['body'], 64, "\n").'-----END PKCS7-----'."\n", $name);
				if($n > 0) $found['cert'] = (isset($found['cert']) ? $found['cert'] : 0) + $n;
				else $this->warn('warn_block_invalid', array($name, $label));
			} elseif($label == 'EC PARAMETERS' || $label == 'DH PARAMETERS' || $label == 'PUBLIC KEY' || $label == 'X509 CRL') {
				continue; // harmless, ignore
			} else {
				$this->warn('warn_block_unknown', array($name, $label));
			}
		}
		$kinds = array_keys($found);
		$this->add_file_info($name, count($kinds) == 1 ? $kinds[0] : (count($kinds) == 0 ? 'unknown' : 'mixed'), implode(',', array_map(function($k) use ($found) { return $k.':'.$found[$k]; }, $kinds)), array_sum($found));
	}

	/**
	 * DER: certificate, PKCS#12, private key, PKCS#7 or CSR.
	 */
	private function ingest_der($name, $bin, $password) {
		$b64 = chunk_split(base64_encode($bin), 64, "\n");

		// PKCS#12 first (structure sniff), it may need a password
		if($this->looks_like_pkcs12($bin) || preg_match('/\.(pfx|p12)$/i', $name)) {
			if($this->ingest_pkcs12($name, $bin, $password)) return;
			if($this->looks_like_pkcs12($bin)) return; // error/password state already recorded
		}

		$c = @openssl_x509_read("-----BEGIN CERTIFICATE-----\n".$b64."-----END CERTIFICATE-----\n");
		if($c !== false) {
			$this->add_cert($c, 'upload', $name);
			$this->add_file_info($name, 'cert', 'der', 1);
			return;
		}
		while(openssl_error_string() !== false);

		foreach(array('PRIVATE KEY', 'RSA PRIVATE KEY', 'EC PRIVATE KEY') as $label) {
			$k = @openssl_pkey_get_private("-----BEGIN $label-----\n".$b64."-----END $label-----\n");
			if($k !== false) {
				$this->add_key_object($k, $name, true);
				$this->add_file_info($name, 'key', 'der', 1);
				return;
			}
		}
		while(openssl_error_string() !== false);

		// encrypted PKCS#8 in DER
		if($this->looks_like_encrypted_pkcs8($bin)) {
			$blk = array('label' => 'ENCRYPTED PRIVATE KEY', 'pem' => "-----BEGIN ENCRYPTED PRIVATE KEY-----\n".$b64."-----END ENCRYPTED PRIVATE KEY-----\n", 'body' => '', 'headers' => array());
			if($this->add_key_pem($blk, $password, $name)) $this->add_file_info($name, 'key', 'der', 1);
			else $this->add_file_info($name, 'key', 'locked', 0);
			return;
		}

		$n = $this->ingest_pkcs7("-----BEGIN PKCS7-----\n".$b64."-----END PKCS7-----\n", $name);
		if($n > 0) { $this->add_file_info($name, 'cert', 'pkcs7', $n); return; }

		$csr = "-----BEGIN CERTIFICATE REQUEST-----\n".$b64."-----END CERTIFICATE REQUEST-----\n";
		$pub = @openssl_csr_get_public_key($csr);
		if($pub !== false) {
			$this->csrs[] = array('pem' => $csr, 'pub' => $this->pubkey_pem($pub), 'file' => $name);
			$this->add_file_info($name, 'csr', 'der', 1);
			return;
		}
		while(openssl_error_string() !== false);

		$this->add_file_info($name, 'unknown');
		$this->warn('warn_file_unknown', array($name));
	}

	/** PFX ::= SEQUENCE { version INTEGER (3), authSafe ContentInfo (OID pkcs7-data or signedData) ... } */
	public function looks_like_pkcs12($bin) {
		$p = $this->asn1_skip_header($bin, 0);
		if($p === false) return false;
		if(substr($bin, $p, 3) !== "\x02\x01\x03") return false;
		$q = $this->asn1_skip_header($bin, $p + 3);
		if($q === false) return false;
		// OID 1.2.840.113549.1.7.1 (data) or .7.2 (signedData)
		return substr($bin, $q, 10) === "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x07";
	}

	/** EncryptedPrivateKeyInfo ::= SEQUENCE { SEQUENCE { OID pbes2|pbeWith... } OCTET STRING } */
	private function looks_like_encrypted_pkcs8($bin) {
		$p = $this->asn1_skip_header($bin, 0);
		if($p === false) return false;
		$q = $this->asn1_skip_header($bin, $p);
		if($q === false) return false;
		// OIDs under 1.2.840.113549.1.5 (PKCS#5) or 1.2.840.113549.1.12 (PKCS#12 PBE)
		$oid = substr($bin, $q, 10);
		return $oid === "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x05" || substr($bin, $q, 11) === "\x06\x0A\x2A\x86\x48\x86\xF7\x0D\x01\x0C\x01";
	}

	/**
	 * Highest key derivation iteration count in a DER structure (PKCS#12 MacData, PBES2/PBKDF2 and
	 * PKCS#12 PBE parameters all have the form SEQUENCE { OCTET STRING salt, INTEGER iterations ... }).
	 * Walks constructed values and OCTET STRINGs that contain DER (the unencrypted parts of a PFX).
	 */
	public function max_iterations($der, $depth = 0, &$budget = null) {
		if($budget === null) $budget = 20000;
		$max = 0;
		$pos = 0; $len = strlen($der);
		$children = array();
		while($pos < $len && $budget-- > 0) {
			$h = $this->asn1_header($der, $pos);
			if($h === false) return $max;
			list($tag, $start, $clen) = $h;
			$children[] = array($tag, substr($der, $start, min($clen, 16)), $clen);
			if($depth < 12) {
				if(($tag & 0x20) == 0x20) {
					$max = max($max, $this->max_iterations(substr($der, $start, $clen), $depth + 1, $budget));
				} elseif($tag == 0x04 && $clen > 2 && ord($der[$start]) == 0x30) {
					$max = max($max, $this->max_iterations(substr($der, $start, $clen), $depth + 1, $budget));
				}
			}
			$pos = $start + $clen;
		}
		// this level: an OCTET STRING (salt) directly followed by an INTEGER
		for($i = 0; $i + 1 < count($children); $i++) {
			if($children[$i][0] == 0x04 && $children[$i][2] >= 4 && $children[$i][2] <= 64 && $children[$i + 1][0] == 0x02) {
				$ib = $children[$i + 1][1]; $il = $children[$i + 1][2];
				if($il > 6) return PHP_INT_MAX;
				$v = 0; for($j = 0; $j < $il; $j++) $v = ($v << 8) | ord($ib[$j]);
				$max = max($max, $v);
			}
		}
		return $max;
	}

	/** tag, content offset, content length; false on malformed input */
	private function asn1_header($der, $pos) {
		$len = strlen($der);
		if($pos + 2 > $len) return false;
		$tag = ord($der[$pos]);
		if(($tag & 0x1f) == 0x1f) return false;
		$l = ord($der[$pos + 1]);
		$p = $pos + 2;
		if($l == 0x80) return false; // indefinite length (BER) not walked
		if($l > 0x80) {
			$n = $l & 0x7f;
			if($n > 4 || $p + $n > $len) return false;
			$l = 0; for($i = 0; $i < $n; $i++) $l = ($l << 8) | ord($der[$p + $i]);
			$p += $n;
		}
		if($p + $l > $len) return false;
		return array($tag, $p, $l);
	}

	/** returns the offset of the content of the SEQUENCE starting at $off, false if none */
	private function asn1_skip_header($bin, $off) {
		if(strlen($bin) < $off + 2 || ord($bin[$off]) != 0x30) return false;
		$l = ord($bin[$off + 1]);
		if($l < 0x80) return $off + 2;
		$n = $l & 0x7f;
		if($n < 1 || $n > 4 || strlen($bin) < $off + 2 + $n) return false;
		return $off + 2 + $n;
	}

	private function ingest_pkcs7($pem, $name) {
		$certs = array();
		if(!function_exists('openssl_pkcs7_read') || !@openssl_pkcs7_read($pem, $certs)) {
			while(openssl_error_string() !== false);
			return 0;
		}
		$n = 0;
		foreach($certs as $cpem) {
			$c = @openssl_x509_read($cpem);
			if($c !== false) { $this->add_cert($c, 'upload', $name); $n++; }
		}
		return $n;
	}

	private function password_problem($code, $file) {
		$this->need_password = true;
		if(substr($code, -6) == '_wrong') $this->password_wrong = true;
		$this->pw_problems[] = array('code' => $code, 'params' => array($file));
	}

	private function ingest_pkcs12($name, $bin, $password) {
		$it = $this->max_iterations($bin);
		if($it > $this->max_kdf_iterations) {
			$this->add_file_info($name, 'pkcs12', 'invalid', 0);
			$this->err('err_kdf_iterations', array($name, $it));
			return true;
		}
		$out = array();
		$ok = @openssl_pkcs12_read($bin, $out, (string)$password);
		$err = '';
		while(($e = openssl_error_string()) !== false) $err .= $e.' ';
		if(!$ok) {
			// OpenSSL 3 without legacy provider: RC2/3DES-encrypted PFX (Windows, older exports) -> CLI with -legacy
			$cli = $this->pkcs12_cli($bin, (string)$password);
			if($cli['status'] == 'ok') {
				$out = $cli['out'];
				$ok = true;
				$this->note('note_pfx_legacy', array($name));
			} elseif($cli['status'] == 'password' || ($cli['status'] != 'ok' && stripos($err, 'mac verify') !== false)) {
				$this->add_file_info($name, 'pkcs12', 'locked', 0);
				$this->password_problem((string)$password === '' ? 'err_password_required' : 'err_password_wrong', $name);
				return true;
			} else {
				$this->add_file_info($name, 'pkcs12', 'invalid', 0);
				$this->err('err_pkcs12_invalid', array($name));
				return true;
			}
		}

		$n = 0;
		if(!empty($out['cert'])) {
			$c = @openssl_x509_read($out['cert']);
			if($c !== false) { $this->add_cert($c, 'upload', $name); $n++; }
		}
		if(!empty($out['extracerts']) && is_array($out['extracerts'])) {
			foreach($out['extracerts'] as $cpem) {
				$c = @openssl_x509_read($cpem);
				if($c !== false) { $this->add_cert($c, 'upload', $name); $n++; }
			}
		}
		if(!empty($out['pkey'])) {
			$k = @openssl_pkey_get_private($out['pkey']);
			if($k !== false) { $this->add_key_object($k, $name, true); $n++; }
		}
		while(openssl_error_string() !== false);
		$this->add_file_info($name, 'pkcs12', '', $n);
		return true;
	}

	/**
	 * openssl pkcs12 on the command line, password over stdin, no shell.
	 * @return array('status' => ok|password|error|unavailable, 'out' => array(cert, pkey, extracerts))
	 */
	private function pkcs12_cli($bin, $password) {
		if(!function_exists('proc_open')) return array('status' => 'unavailable');
		$tmp = $this->tmpfile('p12', $bin);
		if($tmp === false) return array('status' => 'error');
		$result = array('status' => 'error');
		foreach(array(array('-legacy'), array()) as $extra) {
			$cmd = array_merge(array($this->openssl_bin, 'pkcs12', '-in', $tmp, '-passin', 'stdin', '-nodes'), $extra);
			$r = $this->run($cmd, $password."\n");
			if($r === false) { $result = array('status' => 'unavailable'); break; }
			if($r['code'] === 0 && strpos($r['out'], '-----BEGIN') !== false) {
				$certs = array(); $pkey = '';
				foreach($this->pem_blocks($r['out']) as $b) {
					if($this->is_cert_label($b['label'])) $certs[] = $this->normalize_cert_block($b['pem']);
					elseif($this->is_key_label($b['label']) && $pkey == '') $pkey = $b['pem'];
				}
				// the leaf comes with the key; the order of the CLI output is not guaranteed, select_leaf() sorts it out
				$result = array('status' => 'ok', 'out' => array('cert' => '', 'pkey' => $pkey, 'extracerts' => $certs));
				break;
			}
			if(stripos($r['err'], 'mac verify') !== false || stripos($r['err'], 'invalid password') !== false) { $result = array('status' => 'password'); break; }
			if(stripos($r['err'], 'unknown option') !== false && count($extra)) continue; // old openssl without -legacy
		}
		$this->rm_tmp($tmp);
		return $result;
	}

	private function run($cmd, $stdin) {
		$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$env = array('PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C');
		$p = @proc_open($cmd, $spec, $pipes, null, $env);
		if(!is_resource($p)) return false;
		fwrite($pipes[0], $stdin);
		fclose($pipes[0]);
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$out = ''; $err = '';
		$deadline = microtime(true) + $this->openssl_timeout;
		$killed = false;
		while(true) {
			$r = array($pipes[1], $pipes[2]); $w = null; $e = null;
			$left = $deadline - microtime(true);
			if($left <= 0) { proc_terminate($p, 9); $killed = true; break; }
			if(@stream_select($r, $w, $e, 0, (int)min(200000, $left * 1000000)) === false) break;
			foreach($r as $pipe) {
				$chunk = fread($pipe, 65536);
				if($pipe === $pipes[1]) $out .= $chunk; else $err .= $chunk;
			}
			if(feof($pipes[1]) && feof($pipes[2])) break;
			if(strlen($out) > 8388608) { proc_terminate($p, 9); $killed = true; break; }
		}
		fclose($pipes[1]); fclose($pipes[2]);
		$code = proc_close($p);
		if($killed) return array('code' => -1, 'out' => '', 'err' => 'timeout');
		return array('code' => $code, 'out' => $out, 'err' => $err);
	}

	private function tmpfile($prefix, $data) {
		$f = @tempnam($this->tmp_dir, 'sslimport-'.$prefix.'-');
		if($f === false) return false;
		@chmod($f, 0600);
		$this->tmp_files[$f] = true;
		if(@file_put_contents($f, $data) === false) { $this->rm_tmp($f); return false; }
		return $f;
	}

	private function rm_tmp($f) {
		@unlink($f);
		unset($this->tmp_files[$f]);
	}

	/* ------------------------------------------------------------------
	 * certificates and keys
	 * ------------------------------------------------------------------ */

	private function add_cert($c, $source, $file) {
		$fp = openssl_x509_fingerprint($c, 'sha256');
		if(isset($this->certs[$fp])) {
			if(!in_array($file, $this->certs[$fp]['files'])) $this->certs[$fp]['files'][] = $file;
			return $fp;
		}
		if(count($this->certs) >= $this->max_certs) {
			if(empty($this->limit_warned['certs'])) { $this->limit_warned['certs'] = true; $this->warn('warn_too_many_certs', array($this->max_certs)); }
			return $fp;
		}
		$pem = '';
		openssl_x509_export($c, $pem);
		$parsed = openssl_x509_parse($c, false);
		$this->certs[$fp] = array(
			'cert' => $c,
			'pem' => $pem,
			'parsed' => $parsed,
			'source' => $source,
			'files' => array($file),
			'subject_key' => serialize($this->dn_array($parsed, 'subject')),
			'issuer_key' => serialize($this->dn_array($parsed, 'issuer')),
			'is_ca' => $this->is_ca($parsed),
			'self_signed' => $this->is_self_signed($c, $parsed),
			'pub' => $this->pubkey_pem(openssl_pkey_get_public($c)),
		);
		return $fp;
	}

	private function dn_array($parsed, $field) {
		$dn = isset($parsed[$field]) ? $parsed[$field] : array();
		if(!is_array($dn)) return array();
		ksort($dn);
		return $dn;
	}

	private function is_ca($parsed) {
		$bc = isset($parsed['extensions']['basicConstraints']) ? $parsed['extensions']['basicConstraints'] : '';
		return stripos($bc, 'CA:TRUE') !== false;
	}

	private function is_self_signed($c, $parsed) {
		if(serialize($this->dn_array($parsed, 'subject')) !== serialize($this->dn_array($parsed, 'issuer'))) return false;
		$pub = openssl_pkey_get_public($c);
		if($pub === false) return false;
		$r = function_exists('openssl_x509_verify') ? openssl_x509_verify($c, $pub) : 1;
		while(openssl_error_string() !== false);
		return $r === 1;
	}

	private function pubkey_pem($pub) {
		if($pub === false || $pub === null) return '';
		$d = openssl_pkey_get_details($pub);
		return isset($d['key']) ? $d['key'] : '';
	}

	private function add_key_pem($block, $password, $file) {
		if($this->is_encrypted_key_block($block)) {
			if($block['label'] == 'ENCRYPTED PRIVATE KEY') {
				$der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $block['pem']), true);
				$it = $der !== false ? $this->max_iterations($der) : 0;
				if($it > $this->max_kdf_iterations) { $this->err('err_kdf_iterations', array($file, $it)); return false; }
			}
			if((string)$password === '') {
				$this->password_problem('err_key_password_required', $file);
				return false;
			}
			$k = @openssl_pkey_get_private($block['pem'], (string)$password);
			while(openssl_error_string() !== false);
			if($k === false) {
				$this->password_problem('err_key_password_wrong', $file);
				return false;
			}
			$this->add_key_object($k, $file, true);
			$this->note('note_key_decrypted', array($file));
			return true;
		}
		$k = @openssl_pkey_get_private($block['pem']);
		while(openssl_error_string() !== false);
		if($k === false) {
			$this->warn('warn_block_invalid', array($file, $block['label']));
			return false;
		}
		$this->add_key_object($k, $file, false, $block['pem']);
		return true;
	}

	private function add_key_object($k, $file, $export, $pem = null) {
		$d = openssl_pkey_get_details($k);
		$pub = isset($d['key']) ? $d['key'] : '';
		foreach($this->keys as $existing) if($existing['pub'] === $pub) return; // same key twice
		if(count($this->keys) >= $this->max_keys) {
			if(empty($this->limit_warned['keys'])) { $this->limit_warned['keys'] = true; $this->warn('warn_too_many_keys', array($this->max_keys)); }
			return;
		}
		if($export || $pem === null) {
			$out = '';
			if(!@openssl_pkey_export($k, $out)) {
				// some builds need an explicit config file
				$cnf = $this->openssl_cnf();
				if($cnf) @openssl_pkey_export($k, $out, null, array('config' => $cnf));
			}
			while(openssl_error_string() !== false);
			$pem = $out;
		}
		if($pem == '') { $this->err('err_key_export'); return; }
		$this->keys[] = array('key' => $k, 'pem' => $pem, 'file' => $file, 'details' => $d, 'pub' => $pub);
	}

	private function openssl_cnf() {
		foreach(array('/etc/ssl/openssl.cnf', '/usr/lib/ssl/openssl.cnf', '/etc/pki/tls/openssl.cnf') as $f) if(is_readable($f)) return $f;
		return null;
	}

	/**
	 * Find the server certificate and its key.
	 * @return array(fp|null, key array|null, key_source 'upload'|'existing'|null)
	 */
	private function select_leaf($existing, $domains = array()) {
		$leaves = array();
		foreach($this->certs as $fp => $c) if(!$c['is_ca']) $leaves[$fp] = $c;
		if(count($leaves) == 0) {
			// only CA-flagged certificates: self-signed server certificates (OpenSSL sets CA:TRUE by default)
			// or certificates of a CA that are not leaves at all
			foreach($this->certs as $fp => $c) if(!$this->issues_another($fp)) $leaves[$fp] = $c;
		}

		// existing key from the form
		$existing_key = null;
		if(!empty($existing['key']) && trim($existing['key']) != '') {
			foreach($this->pem_blocks($existing['key']) as $b) {
				if($this->is_key_label($b['label']) && !$this->is_encrypted_key_block($b)) {
					$k = @openssl_pkey_get_private($b['pem']);
					if($k !== false) { $d = openssl_pkey_get_details($k); $existing_key = array('key' => $k, 'pem' => $b['pem'], 'file' => '', 'details' => $d, 'pub' => isset($d['key']) ? $d['key'] : ''); }
					break;
				}
			}
			while(openssl_error_string() !== false);
		}

		// match uploaded keys first, then the existing key. A certificate with its private key
		// is the server certificate even if it is marked as CA (self-signed with OpenSSL defaults).
		$candidates = array();
		foreach(array($leaves, $this->certs) as $pool) {
			foreach($pool as $fp => $c) {
				foreach($this->keys as $k) {
					if($c['pub'] !== '' && $c['pub'] === $k['pub'] && openssl_x509_check_private_key($c['cert'], $k['key'])) $candidates[] = array($fp, $k, 'upload');
				}
			}
			if(count($candidates)) break;
		}
		if(count($candidates) == 0 && $existing_key !== null) {
			foreach($this->certs as $fp => $c) {
				if($c['pub'] !== '' && $c['pub'] === $existing_key['pub'] && openssl_x509_check_private_key($c['cert'], $existing_key['key'])) $candidates[] = array($fp, $existing_key, 'existing');
			}
			if(count($candidates) > 0 && count($this->keys) > 0) {
				foreach($this->keys as $k) $this->warn('warn_uploaded_key_unused', array($k['file']));
			}
		}
		while(openssl_error_string() !== false);

		if(count($candidates) > 0) {
			// several matching pairs: the one for the website's domain, then the one valid longest (renewal)
			$main = '';
			foreach($domains as $d) if(isset($d['kind']) && $d['kind'] == 'main') $main = $d['name'];
			usort($candidates, function($a, $b) use ($main) {
				if($main !== '') {
					$ca = $this->name_covered($main, $this->san_names($this->certs[$a[0]]['parsed'])) ? 1 : 0;
					$cb = $this->name_covered($main, $this->san_names($this->certs[$b[0]]['parsed'])) ? 1 : 0;
					if($ca != $cb) return $cb - $ca;
				}
				return $this->certs[$b[0]]['parsed']['validTo_time_t'] - $this->certs[$a[0]]['parsed']['validTo_time_t'];
			});
			if(count($candidates) > 1) {
				$this->note('note_older_cert_ignored', array(count($candidates) - 1));
			}
			$fp = $candidates[0][0];
			// other leaf certificates not belonging to the key
			foreach($leaves as $lfp => $c) {
				$used = false;
				foreach($candidates as $cand) if($cand[0] == $lfp) $used = true;
				if(!$used) $this->warn('warn_foreign_leaf', array($this->cert_label($lfp)));
			}
			return array($fp, $candidates[0][1], $candidates[0][2]);
		}

		// no matching key
		if(count($this->keys) > 0 || $existing_key !== null) {
			$names = array();
			foreach($leaves as $fp => $c) $names[] = $this->cert_label($fp);
			if(count($this->keys) > 0) $this->err('err_key_mismatch', array(implode(', ', $names)));
			else $this->err('err_key_mismatch_existing_form', array(implode(', ', $names)));
			$fp = $this->pick_leaf_without_key($leaves);
			return array($fp, null, null);
		}

		if($this->need_password) return array(null, null, null); // a locked key may be the missing piece

		$only_ca = true;
		foreach($leaves as $c) if(!$c['is_ca']) $only_ca = false;
		if($only_ca && count($leaves) > 0) {
			foreach($leaves as $c) if(!$c['self_signed']) $only_ca = false;
		}
		if($only_ca) { $this->err('err_only_ca_certs'); return array(null, null, null); }

		$fp = $this->pick_leaf_without_key($leaves);
		$this->err('err_no_key');
		return array($fp, null, null);
	}

	private function pick_leaf_without_key($leaves) {
		if(count($leaves) == 1) { reset($leaves); return key($leaves); }
		// prefer the one that is not an issuer of others and valid longest
		$best = null;
		foreach($leaves as $fp => $c) {
			if($this->issues_another($fp)) continue;
			if($best === null || $c['parsed']['validTo_time_t'] > $this->certs[$best]['parsed']['validTo_time_t']) $best = $fp;
		}
		if($best === null) { reset($leaves); $best = key($leaves); }
		if(count($leaves) > 1) $this->warn('warn_multiple_leaves', array(count($leaves)));
		return $best;
	}

	private function issues_another($fp) {
		foreach($this->certs as $ofp => $o) {
			if($ofp != $fp && $o['issuer_key'] === $this->certs[$fp]['subject_key']) return true;
		}
		return false;
	}

	private function cert_label($fp) {
		$p = $this->certs[$fp]['parsed'];
		$cn = isset($p['subject']['commonName']) ? $p['subject']['commonName'] : (isset($p['name']) ? $p['name'] : '?');
		if(is_array($cn)) $cn = implode(', ', $cn);
		return $cn;
	}

	/* ------------------------------------------------------------------
	 * chain
	 * ------------------------------------------------------------------ */

	/**
	 * @return array array('intermediates' => [fp...], 'root' => fp|null, 'complete' => bool, 'missing_issuer' => string|null)
	 */
	private function build_chain($leaf_fp) {
		$chain = array();
		$root = null;
		$missing = null;
		$cur = $leaf_fp;
		$seen = array($leaf_fp => true);
		$complete = false;

		for($i = 0; $i < $this->max_chain; $i++) {
			if($this->certs[$cur]['self_signed']) { $complete = true; break; }
			$issuer = $this->find_issuer($cur, $seen);
			if($issuer === null && $this->aia_enabled) {
				if($this->fetch_aia($cur) > 0) $issuer = $this->find_issuer($cur, $seen);
			}
			if($issuer === null) {
				$missing = $this->dn_string($this->certs[$cur]['parsed'], 'issuer');
				break;
			}
			$seen[$issuer] = true;
			if($this->certs[$issuer]['self_signed']) { $root = $issuer; $complete = true; break; }
			$chain[] = $issuer;
			$cur = $issuer;
		}

		// unused uploaded certificates
		foreach($this->certs as $fp => $c) {
			if(isset($seen[$fp]) || $c['source'] != 'upload') continue;
			if(!$c['is_ca'] && $fp != $leaf_fp) continue; // foreign leaf certificates are reported in select_leaf()
			$this->note('note_cert_unused', array($this->cert_label($fp)));
		}
		if($root !== null) $this->note('note_root_dropped', array($this->cert_label($root)));

		return array('intermediates' => $chain, 'root' => $root, 'complete' => $complete, 'missing_issuer' => $missing);
	}

	private function find_issuer($fp, $seen) {
		$child = $this->certs[$fp];
		$cands = array();
		foreach($this->certs as $ofp => $o) {
			if(isset($seen[$ofp]) || $ofp == $fp) continue;
			if($o['subject_key'] !== $child['issuer_key']) continue;
			$pub = openssl_pkey_get_public($o['cert']);
			$ok = ($pub !== false && function_exists('openssl_x509_verify')) ? openssl_x509_verify($child['cert'], $pub) === 1 : true;
			while(openssl_error_string() !== false);
			if($ok) $cands[] = $ofp;
		}
		if(count($cands) == 0) return null;
		// cross-signed intermediates: prefer one that is valid now and lives longest, intermediates before roots
		$now = $this->now();
		usort($cands, function($a, $b) use ($now) {
			$pa = $this->certs[$a]['parsed']; $pb = $this->certs[$b]['parsed'];
			$va = ($pa['validFrom_time_t'] <= $now && $pa['validTo_time_t'] >= $now) ? 1 : 0;
			$vb = ($pb['validFrom_time_t'] <= $now && $pb['validTo_time_t'] >= $now) ? 1 : 0;
			if($va != $vb) return $vb - $va;
			$sa = $this->certs[$a]['self_signed'] ? 1 : 0; $sb = $this->certs[$b]['self_signed'] ? 1 : 0;
			if($sa != $sb) return $sa - $sb;
			return $pb['validTo_time_t'] - $pa['validTo_time_t'];
		});
		return $cands[0];
	}

	private function aia_urls($parsed) {
		$aia = isset($parsed['extensions']['authorityInfoAccess']) ? $parsed['extensions']['authorityInfoAccess'] : '';
		$urls = array();
		foreach(preg_split('/\r?\n/', $aia) as $line) {
			if(preg_match('/CA Issuers\s*-\s*URI:(\S+)/i', $line, $m)) $urls[] = trim($m[1]);
		}
		return $urls;
	}

	private function fetch_aia($fp) {
		$added = 0;
		if($this->aia_deadline == 0) $this->aia_deadline = microtime(true) + $this->aia_total_seconds;
		foreach($this->aia_urls($this->certs[$fp]['parsed']) as $url) {
			if($this->aia_fetches >= $this->aia_max_fetches || microtime(true) >= $this->aia_deadline) break;
			$this->aia_fetches++;
			$data = $this->aia_fetcher ? call_user_func($this->aia_fetcher, $url) : $this->http_get($url);
			if($data === false || $data === '') { $this->warn('warn_aia_failed', array($url)); continue; }
			$n = $this->certs_from_blob($data);
			if($n > 0) { $added += $n; $this->note('note_aia_fetched', array($url)); }
			else $this->warn('warn_aia_failed', array($url));
		}
		return $added;
	}

	/** certificates from an AIA download: DER, PEM or PKCS#7 */
	private function certs_from_blob($data) {
		$n = 0;
		if(strpos($data, '-----BEGIN') !== false) {
			foreach($this->pem_blocks($data) as $b) {
				if($this->is_cert_label($b['label'])) {
					$c = @openssl_x509_read($this->normalize_cert_block($b['pem']));
					if($c !== false) { $this->add_cert($c, 'aia', ''); $n++; }
				} elseif($b['label'] == 'PKCS7') {
					$certs = array();
					if(@openssl_pkcs7_read($b['pem'], $certs)) foreach($certs as $cp) { $c = @openssl_x509_read($cp); if($c !== false) { $this->add_cert($c, 'aia', ''); $n++; } }
				}
			}
		} elseif(strlen($data) > 0 && ord($data[0]) == 0x30) {
			$b64 = chunk_split(base64_encode($data), 64, "\n");
			$c = @openssl_x509_read("-----BEGIN CERTIFICATE-----\n".$b64."-----END CERTIFICATE-----\n");
			if($c !== false) { $this->add_cert($c, 'aia', ''); $n++; }
			else {
				$certs = array();
				if(function_exists('openssl_pkcs7_read') && @openssl_pkcs7_read("-----BEGIN PKCS7-----\n".$b64."-----END PKCS7-----\n", $certs)) {
					foreach($certs as $cp) { $c = @openssl_x509_read($cp); if($c !== false) { $this->add_cert($c, 'aia', ''); $n++; } }
				}
			}
		}
		while(openssl_error_string() !== false);
		return $n;
	}

	/**
	 * Small HTTP client for AIA URLs: http/https only, public addresses only (unless allowed),
	 * resolved address pinned, redirects followed manually and checked again, size and time limits.
	 */
	public function http_get($url, $redirects = 3) {
		if(!function_exists('curl_init')) return false;
		$timeout = $this->aia_timeout;
		if($this->aia_deadline > 0) {
			$left = $this->aia_deadline - microtime(true);
			if($left < 1) return false;
			$timeout = (int)max(1, min($timeout, floor($left)));
		}
		$parts = parse_url($url);
		if(!$parts || empty($parts['host']) || !isset($parts['scheme']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) return false;
		if(isset($parts['user']) || isset($parts['pass'])) return false;
		$scheme = strtolower($parts['scheme']);
		$host = strtolower(trim($parts['host'], '[]'));
		$port = isset($parts['port']) ? (int)$parts['port'] : ($scheme == 'https' ? 443 : 80);
		if(!in_array($port, $this->aia_ports, true)) return false;

		$ips = $this->resolve($host);
		if(count($ips) == 0) return false;
		$ip = null;
		foreach($ips as $cand) { if($this->is_denied_ip($cand)) return false; }
		foreach($ips as $cand) { if($this->aia_allow_private || $this->is_public_ip($cand)) { $ip = $cand; break; } }
		if($ip === null) return false;

		$buf = '';
		$max = $this->aia_max_bytes;
		$ch = curl_init();
		curl_setopt_array($ch, array(
			CURLOPT_URL => $url,
			CURLOPT_RESOLVE => array($host.':'.$port.':'.(strpos($ip, ':') !== false ? '['.$ip.']' : $ip)),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_USERAGENT => 'ISPConfig-sslimport/1.0',
			CURLOPT_HEADER => false,
			CURLOPT_NOPROXY => '*',
			CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$buf, $max) {
				$buf .= $chunk;
				return strlen($buf) > $max ? 0 : strlen($chunk);
			},
		));
		$ok = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		if(PHP_VERSION_ID < 80000) curl_close($ch); // no-op since PHP 8.0, deprecated in 8.5
		if(in_array($code, array(301, 302, 303, 307, 308)) && $location && $redirects > 0) {
			// each redirect counts against the download budget
			if($this->aia_fetches >= $this->aia_max_fetches) return false;
			$this->aia_fetches++;
			return $this->http_get($location, $redirects - 1);
		}
		if($ok === false || $code != 200 || strlen($buf) > $max) return false;
		return $buf;
	}

	private function resolve($host) {
		if(filter_var($host, FILTER_VALIDATE_IP)) return array($host);
		if(!preg_match('/^[a-z0-9.-]+$/', $host)) return array();
		$ips = array();
		$recs = @dns_get_record($host, DNS_A + DNS_AAAA);
		if(is_array($recs)) foreach($recs as $r) {
			if(isset($r['ip'])) $ips[] = $r['ip'];
			if(isset($r['ipv6'])) $ips[] = $r['ipv6'];
		}
		if(count($ips) == 0) {
			$a = @gethostbynamel($host);
			if(is_array($a)) $ips = $a;
		}
		// all addresses must be allowed, otherwise DNS answers could be mixed to reach internal hosts
		if(!$this->aia_allow_private) foreach($ips as $ip) if(!$this->is_public_ip($ip)) return array();
		return $ips;
	}

	/** addresses of the panel and the ISPConfig servers are never contacted, whatever the settings say */
	public function is_denied_ip($ip) {
		$bin = @inet_pton($ip);
		if($bin === false) return true;
		foreach($this->aia_deny_ips as $d) {
			$db = @inet_pton($d);
			if($db !== false && $db === $bin) return true;
		}
		return false;
	}

	public function is_public_ip($ip) {
		if(!filter_var($ip, FILTER_VALIDATE_IP)) return false;
		if(!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
		// ranges filter_var does not cover
		$v4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
		if($v4) {
			$l = ip2long($ip);
			foreach(array(array('100.64.0.0', 10), array('192.0.0.0', 24), array('198.18.0.0', 15), array('0.0.0.0', 8), array('127.0.0.0', 8), array('169.254.0.0', 16), array('224.0.0.0', 4), array('240.0.0.0', 4)) as $r) {
				$mask = -1 << (32 - $r[1]);
				if(($l & $mask) == (ip2long($r[0]) & $mask)) return false;
			}
		} else {
			$bin = inet_pton($ip);
			if($bin === false) return false;
			// IPv4-mapped and IPv4-compatible: judge the embedded IPv4 address
			if(substr($bin, 0, 12) === str_repeat("\0", 10)."\xff\xff") return $this->is_public_ip(inet_ntop(substr($bin, 12)));
			if(substr($bin, 0, 12) === str_repeat("\0", 12)) return $this->is_public_ip(inet_ntop(substr($bin, 12)));
			// 6to4 embeds an IPv4 address
			if(substr($bin, 0, 2) === "\x20\x02") return $this->is_public_ip(inet_ntop(substr($bin, 2, 4)));
			$first = ord($bin[0]);
			if($first == 0xff) return false;                                         // multicast
			if(($first & 0xfe) == 0xfc) return false;                                // unique local
			if($first == 0xfe && (ord($bin[1]) & 0xc0) == 0x80) return false;        // link local
			if($first == 0xfe && (ord($bin[1]) & 0xc0) == 0xc0) return false;        // site local (deprecated)
			if(substr($bin, 0, 4) === "\x20\x01\x00\x00") return false;            // Teredo
			if(substr($bin, 0, 4) === "\x00\x64\xff\x9b") return false;            // NAT64 (64:ff9b::/96, 64:ff9b:1::/48)
		}
		return true;
	}

	/* ------------------------------------------------------------------
	 * checks and result
	 * ------------------------------------------------------------------ */

	private function dn_string($parsed, $field) {
		$dn = isset($parsed[$field]) && is_array($parsed[$field]) ? $parsed[$field] : array();
		$parts = array();
		foreach(array('commonName', 'organizationName', 'countryName') as $k) {
			if(isset($dn[$k])) $parts[] = is_array($dn[$k]) ? implode(', ', $dn[$k]) : $dn[$k];
		}
		return implode(', ', $parts);
	}

	private function san_string($parsed) {
		return isset($parsed['extensions']['subjectAltName']) ? $parsed['extensions']['subjectAltName'] : '';
	}

	public function san_names($parsed) {
		$names = array();
		foreach(explode(',', $this->san_string($parsed)) as $p) {
			$p = trim($p);
			if(stripos($p, 'DNS:') === 0) $names[] = strtolower(trim(substr($p, 4)));
		}
		if(count($names) == 0 && isset($parsed['subject']['commonName'])) {
			$cn = $parsed['subject']['commonName'];
			foreach((array)$cn as $c) $names[] = strtolower($c);
		}
		return array_values(array_unique($names));
	}

	/** RFC 6125: wildcard only in the leftmost label, matches exactly one label */
	public function name_covered($name, $sans) {
		$name = strtolower(rtrim($name, '.'));
		foreach($sans as $san) {
			$san = strtolower(rtrim($san, '.'));
			if($san === $name) return true;
			if(substr($san, 0, 2) === '*.' && substr($name, 0, 2) !== '*.') {
				$suffix = substr($san, 1); // ".example.com"
				if(strlen($name) > strlen($suffix) && substr($name, -strlen($suffix)) === $suffix) {
					$label = substr($name, 0, -strlen($suffix));
					if($label !== '' && strpos($label, '.') === false) return true;
				}
			}
		}
		return false;
	}

	private function is_publicly_trusted($leaf_fp, $chain_fps) {
		if(!function_exists('openssl_x509_checkpurpose')) return null;
		$cainfo = array();
		if($this->ca_file) $cainfo[] = $this->ca_file;
		elseif($this->ca_dir) $cainfo[] = $this->ca_dir;
		else return null;
		$untrusted = null;
		if(count($chain_fps)) {
			$pem = '';
			foreach($chain_fps as $fp) $pem .= $this->certs[$fp]['pem'];
			$untrusted = $this->tmpfile('chain', $pem);
		}
		$r = $untrusted ? @openssl_x509_checkpurpose($this->certs[$leaf_fp]['cert'], X509_PURPOSE_SSL_SERVER, $cainfo, $untrusted)
			: @openssl_x509_checkpurpose($this->certs[$leaf_fp]['cert'], X509_PURPOSE_SSL_SERVER, $cainfo);
		if($untrusted) $this->rm_tmp($untrusted);
		while(openssl_error_string() !== false);
		if($r === -1) return null;
		return $r === true;
	}

	private function cert_summary($fp, $role) {
		$c = $this->certs[$fp];
		$p = $c['parsed'];
		$pub = openssl_pkey_get_public($c['cert']);
		$d = $pub ? openssl_pkey_get_details($pub) : array();
		return array(
			'role' => $role,
			'cn' => $this->cert_label($fp),
			'subject' => $this->dn_string($p, 'subject'),
			'issuer' => $this->dn_string($p, 'issuer'),
			'valid_from' => isset($p['validFrom_time_t']) ? gmdate('Y-m-d H:i', $p['validFrom_time_t']).' UTC' : '',
			'valid_to' => isset($p['validTo_time_t']) ? gmdate('Y-m-d H:i', $p['validTo_time_t']).' UTC' : '',
			'valid_to_ts' => isset($p['validTo_time_t']) ? (int)$p['validTo_time_t'] : 0,
			'source' => $c['source'],
			'files' => $c['files'],
			'fingerprint' => strtoupper(implode(':', str_split($fp, 2))),
			'key_type' => $this->key_type_name($d),
			'key_bits' => isset($d['bits']) ? (int)$d['bits'] : 0,
		);
	}

	private function key_type_name($d) {
		if(!isset($d['type'])) return '';
		switch($d['type']) {
			case OPENSSL_KEYTYPE_RSA: return 'RSA';
			case OPENSSL_KEYTYPE_EC: return 'ECDSA'.(isset($d['ec']['curve_name']) ? ' ('.$d['ec']['curve_name'].')' : '');
			case OPENSSL_KEYTYPE_DSA: return 'DSA';
		}
		if(defined('OPENSSL_KEYTYPE_ED25519') && $d['type'] == OPENSSL_KEYTYPE_ED25519) return 'Ed25519';
		return 'other';
	}

	private function build_result($leaf_fp, $key, $chain, $domains, $key_source) {
		$checks = array();
		$info = null;
		$chain_list = array();
		$coverage = array();
		$result = null;

		if($leaf_fp !== null) {
			$leaf = $this->certs[$leaf_fp];
			$p = $leaf['parsed'];
			$now = $this->now();
			$info = $this->cert_summary($leaf_fp, 'leaf');
			$info['sans'] = $this->san_names($p);
			$info['days_left'] = (int)floor(($p['validTo_time_t'] - $now) / 86400);
			$info['self_signed'] = $leaf['self_signed'];
			$info['serial'] = isset($p['serialNumberHex']) ? $p['serialNumberHex'] : '';

			// key
			if($key !== null) {
				$checks[] = array('id' => 'key', 'status' => 'ok', 'code' => $key_source == 'existing' ? 'chk_key_existing' : 'chk_key_upload', 'params' => array());
			} else {
				$checks[] = array('id' => 'key', 'status' => 'error', 'code' => 'chk_key_missing', 'params' => array());
			}

			// CSR (uploaded or from the form) belongs to the certificate?
			$csr_match = null;
			foreach($this->csrs as $csr) if($csr['pub'] === $leaf['pub'] && ($csr_match === null || !empty($csr_match['existing']))) $csr_match = $csr;

			// validity
			if($p['validTo_time_t'] < $now) {
				$this->err('err_expired', array(gmdate('Y-m-d', $p['validTo_time_t'])));
				$checks[] = array('id' => 'validity', 'status' => 'error', 'code' => 'chk_expired', 'params' => array(gmdate('Y-m-d', $p['validTo_time_t'])));
			} elseif($p['validFrom_time_t'] > $now) {
				$checks[] = array('id' => 'validity', 'status' => 'warn', 'code' => 'chk_not_yet_valid', 'params' => array(gmdate('Y-m-d H:i', $p['validFrom_time_t']).' UTC'));
			} elseif($info['days_left'] < $this->expire_warn_days) {
				$checks[] = array('id' => 'validity', 'status' => 'warn', 'code' => 'chk_expires_soon', 'params' => array($info['days_left'], gmdate('Y-m-d', $p['validTo_time_t'])));
			} else {
				$checks[] = array('id' => 'validity', 'status' => 'ok', 'code' => 'chk_valid', 'params' => array(gmdate('Y-m-d', $p['validTo_time_t']), $info['days_left']));
			}

			// chain
			$chain_list[] = $info;
			foreach($chain['intermediates'] as $fp) $chain_list[] = $this->cert_summary($fp, 'intermediate');
			if($chain['root'] !== null) $chain_list[] = $this->cert_summary($chain['root'], 'root');
			$trusted = $leaf['self_signed'] ? false : $this->is_publicly_trusted($leaf_fp, $chain['intermediates']);
			$info['trusted'] = $trusted;
			if($leaf['self_signed']) {
				$checks[] = array('id' => 'chain', 'status' => 'warn', 'code' => 'chk_self_signed', 'params' => array());
			} elseif($trusted === true) {
				$checks[] = array('id' => 'chain', 'status' => 'ok', 'code' => 'chk_chain_trusted', 'params' => array(count($chain['intermediates'])));
			} elseif($chain['missing_issuer'] !== null && count($chain['intermediates']) == 0) {
				$checks[] = array('id' => 'chain', 'status' => 'warn', 'code' => 'chk_chain_incomplete', 'params' => array($chain['missing_issuer']));
			} elseif($chain['missing_issuer'] !== null) {
				// ends at an issuer that is neither uploaded nor a known root: internal CA or a missing intermediate higher up
				$checks[] = array('id' => 'chain', 'status' => 'warn', 'code' => 'chk_chain_unknown_root', 'params' => array($chain['missing_issuer']));
			} elseif($chain['complete']) {
				$checks[] = array('id' => 'chain', 'status' => 'warn', 'code' => 'chk_chain_private', 'params' => array($chain['root'] !== null ? $this->cert_label($chain['root']) : ''));
			} else {
				$checks[] = array('id' => 'chain', 'status' => 'warn', 'code' => 'chk_chain_untrusted', 'params' => array());
			}

			// domains
			$sans = $info['sans'];
			$missing_main = array(); $missing_other = array();
			foreach($domains as $d) {
				if(!isset($d['name']) || $d['name'] === '') continue;
				$cov = $this->name_covered($d['name'], $sans);
				$coverage[] = array('name' => $d['name'], 'kind' => isset($d['kind']) ? $d['kind'] : 'main', 'covered' => $cov);
				if(!$cov) {
					if(isset($d['kind']) && $d['kind'] == 'main') $missing_main[] = $d['name'];
					else $missing_other[] = $d['name'];
				}
			}
			if(count($domains)) {
				if(count($missing_main)) $checks[] = array('id' => 'domains', 'status' => 'warn', 'code' => 'chk_domain_main_missing', 'params' => array(implode(', ', $missing_main)));
				if(count($missing_other)) $checks[] = array('id' => 'domains_other', 'status' => 'warn', 'code' => 'chk_domain_other_missing', 'params' => array(implode(', ', $missing_other)));
				if(!count($missing_main) && !count($missing_other)) $checks[] = array('id' => 'domains', 'status' => 'ok', 'code' => 'chk_domains_ok', 'params' => array(count($coverage)));
			}

			// purpose, key strength, misc
			$eku = isset($p['extensions']['extendedKeyUsage']) ? $p['extensions']['extendedKeyUsage'] : '';
			if($eku !== '' && stripos($eku, 'TLS Web Server Authentication') === false && stripos($eku, 'Any Extended Key Usage') === false) {
				$checks[] = array('id' => 'eku', 'status' => 'warn', 'code' => 'chk_no_server_auth', 'params' => array());
			}
			if($leaf['is_ca'] && !$leaf['self_signed']) $checks[] = array('id' => 'ca', 'status' => 'warn', 'code' => 'chk_leaf_is_ca', 'params' => array());
			if($info['key_type'] == 'RSA' && $info['key_bits'] > 0 && $info['key_bits'] < 2048) {
				$checks[] = array('id' => 'keysize', 'status' => 'warn', 'code' => 'chk_weak_key', 'params' => array($info['key_bits']));
			}
			$sig = isset($p['signatureTypeSN']) ? $p['signatureTypeSN'] : '';
			if(preg_match('/sha1|md5/i', $sig)) $checks[] = array('id' => 'sig', 'status' => 'warn', 'code' => 'chk_weak_signature', 'params' => array($sig));
			foreach($sans as $s) if(substr($s, -13) === '.acme.invalid') { $this->err('err_acme_invalid'); break; }
			if($csr_match !== null) $checks[] = array('id' => 'csr', 'status' => 'ok', 'code' => 'chk_csr_match', 'params' => array());

			// output for the form fields
			if($key !== null && count($this->errors) == 0) {
				$bundle = '';
				foreach($chain['intermediates'] as $fp) $bundle .= $this->certs[$fp]['pem'];
				$result = array(
					'key' => $this->nl(trim($key['pem']))."\n",
					'cert' => $this->nl(trim($leaf['pem']))."\n",
					'bundle' => $bundle,
					'csr' => $csr_match !== null ? $csr_match['pem'] : null,
					'key_source' => $key_source,
				);
			}
		}

		$status = count($this->errors) ? 'error' : 'ok';
		return array(
			'status' => $status,
			'need_password' => $this->need_password,
			'password_wrong' => $this->password_wrong,
			'errors' => $this->errors,
			'warnings' => $this->warnings,
			'notes' => $this->notes,
			'files' => $this->files_info,
			'info' => $info,
			'chain' => $chain_list,
			'coverage' => $coverage,
			'checks' => $checks,
			'result' => $result,
		);
	}

	private function nl($s) {
		return str_replace(array("\r\n", "\r"), "\n", (string)$s);
	}
}
