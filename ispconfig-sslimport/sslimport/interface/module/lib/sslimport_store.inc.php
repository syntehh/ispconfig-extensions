<?php

/**
 * ISPConfig extension "sslimport": certificate store.
 *
 * Certificates (with key and bundle) are kept once in sslimport_cert. Websites can be assigned to
 * a stored certificate (sslimport_assign); replacing the stored certificate writes the new one into
 * every assigned website through the datalog. A website leaves the assignment as soon as its
 * certificate is changed in another way (applied_fingerprint no longer matches).
 *
 * Access follows the usual ISPConfig record permissions (sys_userid/sys_groupid + getAuthSQL).
 */

require_once __DIR__.'/sslimport_panel.inc.php';

/** sha256 fingerprint (hex, lower case) of the first certificate in a PEM text, '' if none */
function sslimport_fingerprint($pem) {
	if(!is_string($pem) || strpos($pem, 'BEGIN CERTIFICATE') === false) return '';
	if(!preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $m)) return '';
	$c = @openssl_x509_read($m[0]);
	while(openssl_error_string() !== false);
	return $c ? strtolower(openssl_x509_fingerprint($c, 'sha256')) : '';
}

/**
 * Check a key/certificate/bundle triple and extract the data stored with it.
 * @return array data for sslimport_cert, or array('errors' => [...])
 */
function sslimport_store_check($key, $cert, $bundle) {
	$v = sslimport_analyzer()->validate_fields($key, $cert, $bundle);
	$errors = array();
	foreach($v['errors'] as $e) $errors[] = sslimport_t($e['code'], $e['params']);
	if(trim($key) === '') $errors[] = sslimport_t('err_no_key');
	if(trim($cert) === '') $errors[] = sslimport_t('err_field_cert_invalid');
	if(count($errors)) return array('errors' => array_values(array_unique($errors)));

	$c = openssl_x509_read(preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $cert, $m) ? $m[0] : $cert);
	$p = openssl_x509_parse($c, false);
	$a = new sslimport_cert();
	$pub = openssl_pkey_get_details(openssl_pkey_get_public($c));
	$types = array(OPENSSL_KEYTYPE_RSA => 'RSA', OPENSSL_KEYTYPE_EC => 'ECDSA');
	$cn = isset($p['subject']['commonName']) ? implode(', ', (array)$p['subject']['commonName']) : '';
	$issuer = array();
	foreach(array('commonName', 'organizationName') as $f) if(isset($p['issuer'][$f])) $issuer[] = implode(', ', (array)$p['issuer'][$f]);
	while(openssl_error_string() !== false);
	return array(
		'privkey' => str_replace(array("\r\n", "\r"), "\n", trim($key))."\n",
		'cert' => str_replace(array("\r\n", "\r"), "\n", trim($cert))."\n",
		'bundle' => trim($bundle) === '' ? '' : str_replace(array("\r\n", "\r"), "\n", trim($bundle))."\n",
		'fingerprint' => strtolower(openssl_x509_fingerprint($c, 'sha256')),
		'common_name' => mb_substr($cn, 0, 255),
		'sans' => implode(',', $a->san_names($p)),
		'issuer' => mb_substr(implode(', ', $issuer), 0, 255),
		'key_type' => (isset($types[$pub['type']]) ? $types[$pub['type']] : 'other').(isset($pub['bits']) ? ' '.$pub['bits'] : ''),
		'valid_from' => (int)$p['validFrom_time_t'],
		'valid_to' => (int)$p['validTo_time_t'],
	);
}

function sslimport_auth($perm, $table = '') {
	global $app;
	$app->uses('tform');
	return $app->tform->getAuthSQL($perm, $table);
}

/* ---------------------------------------------------------------- owners */

/**
 * Groups a new stored certificate may belong to: admin all clients (and itself), reseller itself
 * and its clients, client only its own group.
 * @return array list of array('groupid', 'name')
 */
function sslimport_owner_options() {
	global $app;
	if($app->auth->is_admin()) {
		$rows = $app->db->queryAllRecords("SELECT sys_group.groupid, sys_group.name, client.company_name, client.contact_name FROM sys_group LEFT JOIN client ON client.client_id = sys_group.client_id ORDER BY sys_group.client_id, sys_group.name");
	} else {
		$groups = array_filter(array_map('intval', explode(',', (string)$_SESSION['s']['user']['groups'])));
		$groups[] = (int)$_SESSION['s']['user']['default_group'];
		$groups = array_values(array_unique(array_filter($groups)));
		if(!count($groups)) return array();
		if(!$app->auth->has_clients($_SESSION['s']['user']['userid'])) $groups = array((int)$_SESSION['s']['user']['default_group']);
		$rows = $app->db->queryAllRecords("SELECT sys_group.groupid, sys_group.name, client.company_name, client.contact_name FROM sys_group LEFT JOIN client ON client.client_id = sys_group.client_id WHERE sys_group.groupid IN (".implode(',', array_map('intval', $groups)).")");
	}
	$out = array();
	if(is_array($rows)) foreach($rows as $r) {
		$label = $r['name'];
		$extra = trim($r['company_name'] != '' ? $r['company_name'] : (string)$r['contact_name']);
		if($extra !== '' && $extra != $label) $label .= ' – '.$extra;
		$out[] = array('groupid' => (int)$r['groupid'], 'name' => $label);
	}
	return $out;
}

function sslimport_owner_allowed($groupid) {
	foreach(sslimport_owner_options() as $o) if($o['groupid'] == $groupid) return true;
	return false;
}

/** owner user of a group: the client's panel user, otherwise the current user */
function sslimport_owner_user($groupid) {
	global $app;
	$u = $app->db->queryOneRecord("SELECT userid FROM sys_user WHERE default_group = ? ORDER BY userid LIMIT 1", $groupid);
	return $u ? (int)$u['userid'] : (int)$_SESSION['s']['user']['userid'];
}

/* ---------------------------------------------------------------- store records */

function sslimport_store_get($id, $perm = 'r') {
	global $app;
	$rec = $app->db->queryOneRecord("SELECT * FROM sslimport_cert WHERE sslimport_cert_id = ? AND ".sslimport_auth($perm), $app->functions->intval($id));
	return $rec ? $rec : false;
}

/** stored certificates visible to the user, with the websites assigned to them */
function sslimport_store_list() {
	global $app;
	$rows = $app->db->queryAllRecords("SELECT c.*, g.name AS owner_name FROM sslimport_cert c LEFT JOIN sys_group g ON g.groupid = c.sys_groupid WHERE ".sslimport_auth('r', 'c')." ORDER BY c.name, c.sslimport_cert_id");
	if(!is_array($rows)) return array();
	foreach($rows as $i => $r) {
		unset($rows[$i]['privkey']);
		$rows[$i]['websites'] = sslimport_store_assigned($r['sslimport_cert_id'], true);
	}
	return $rows;
}

/**
 * websites assigned to a stored certificate. A website whose certificate was changed in another way
 * (fingerprint differs) has left the assignment; it is removed here.
 */
function sslimport_store_assigned($cert_id, $only_visible = false) {
	global $app;
	$sql = "SELECT a.domain_id, a.applied_fingerprint, w.domain, w.ssl_cert, w.ssl_letsencrypt, w.`ssl` FROM sslimport_assign a LEFT JOIN web_domain w ON w.domain_id = a.domain_id WHERE a.sslimport_cert_id = ?";
	$rows = $app->db->queryAllRecords($sql, $cert_id);
	$out = array();
	if(is_array($rows)) foreach($rows as $r) {
		// website deleted, Let's Encrypt switched on or certificate replaced in another way: assignment ends
		if($r['domain'] === null || $r['ssl_letsencrypt'] == 'y' || sslimport_fingerprint($r['ssl_cert']) !== $r['applied_fingerprint']) {
			$app->db->query("DELETE FROM sslimport_assign WHERE domain_id = ? AND sslimport_cert_id = ?", $r['domain_id'], $cert_id);
			continue;
		}
		if($only_visible && !sslimport_get_web($r['domain_id'], 'r')) {
			$out[] = array('domain_id' => 0, 'domain' => '', 'hidden' => true);
			continue;
		}
		$out[] = array('domain_id' => (int)$r['domain_id'], 'domain' => $r['domain'], 'ssl' => $r['ssl'], 'hidden' => false);
	}
	return $out;
}

/** @return int|array new id or array('errors' => ...) */
function sslimport_store_create($key, $cert, $bundle, $name, $groupid) {
	global $app;
	$data = sslimport_store_check($key, $cert, $bundle);
	if(isset($data['errors'])) return $data;
	$groupid = (int)$groupid;
	if(!sslimport_owner_allowed($groupid)) return array('errors' => array(sslimport_t('err_no_permission')));
	$name = trim((string)$name);
	if($name === '') $name = $data['common_name'];
	$name = mb_substr(strip_tags($name), 0, 255);
	$dup = $app->db->queryOneRecord("SELECT sslimport_cert_id, name FROM sslimport_cert WHERE fingerprint = ? AND sys_groupid = ?", $data['fingerprint'], $groupid);
	if($dup) return array('errors' => array(sslimport_t('err_store_duplicate', array($dup['name']))));
	$now = time();
	$app->db->query("INSERT INTO sslimport_cert (sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other, name, cert, bundle, privkey, fingerprint, common_name, sans, issuer, key_type, valid_from, valid_to, created, updated) VALUES (?, ?, 'riud', 'riud', '', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
		sslimport_owner_user($groupid), $groupid, $name, $data['cert'], $data['bundle'], $data['privkey'], $data['fingerprint'], $data['common_name'], $data['sans'], $data['issuer'], $data['key_type'], $data['valid_from'], $data['valid_to'], $now, $now);
	return (int)$app->db->insertID();
}

function sslimport_store_rename($id, $name) {
	global $app;
	$rec = sslimport_store_get($id, 'u');
	if(!$rec) return array('errors' => array(sslimport_t('err_no_permission')));
	$name = mb_substr(strip_tags(trim((string)$name)), 0, 255);
	if($name === '') $name = $rec['common_name'];
	$app->db->query("UPDATE sslimport_cert SET name = ?, updated = ? WHERE sslimport_cert_id = ?", $name, time(), $rec['sslimport_cert_id']);
	return true;
}

/**
 * Replace the certificate of a store entry (renewal) and write it into every assigned website.
 * @return array('updated' => [domains], 'skipped' => [domains], 'names_lost' => [names]) or array('errors')
 */
function sslimport_store_replace($id, $key, $cert, $bundle) {
	global $app;
	$rec = sslimport_store_get($id, 'u');
	if(!$rec) return array('errors' => array(sslimport_t('err_no_permission')));
	$data = sslimport_store_check($key, $cert, $bundle);
	if(isset($data['errors'])) return $data;
	if($data['fingerprint'] === $rec['fingerprint']) return array('errors' => array(sslimport_t('err_store_same')));

	$old_names = array_filter(explode(',', (string)$rec['sans']));
	$new_names = array_filter(explode(',', $data['sans']));
	$a = new sslimport_cert();
	$lost = array();
	foreach($old_names as $n) if(!$a->name_covered($n, $new_names)) $lost[] = $n;

	$assigned = sslimport_store_assigned($rec['sslimport_cert_id']);
	$app->db->query("UPDATE sslimport_cert SET cert = ?, bundle = ?, privkey = ?, fingerprint = ?, common_name = ?, sans = ?, issuer = ?, key_type = ?, valid_from = ?, valid_to = ?, updated = ? WHERE sslimport_cert_id = ?",
		$data['cert'], $data['bundle'], $data['privkey'], $data['fingerprint'], $data['common_name'], $data['sans'], $data['issuer'], $data['key_type'], $data['valid_from'], $data['valid_to'], time(), $rec['sslimport_cert_id']);

	$updated = array();
	$key_changed = sslimport_pubkey($data['privkey']) !== sslimport_pubkey($rec['privkey']);
	foreach($assigned as $w) {
		$fields = array('ssl_cert' => $data['cert'], 'ssl_key' => $data['privkey'], 'ssl_bundle' => $data['bundle'], 'ssl_action' => 'save');
		if($key_changed) $fields['ssl_request'] = '';
		$app->db->datalogUpdate('web_domain', $fields, 'domain_id', $w['domain_id']);
		$app->db->query("UPDATE sslimport_assign SET applied_fingerprint = ? WHERE domain_id = ?", $data['fingerprint'], $w['domain_id']);
		$updated[] = $w['domain'];
	}
	return array('updated' => $updated, 'names_lost' => $lost);
}

function sslimport_pubkey($key_pem) {
	$k = @openssl_pkey_get_private($key_pem);
	while(openssl_error_string() !== false);
	if(!$k) return '';
	$d = openssl_pkey_get_details($k);
	return isset($d['key']) ? $d['key'] : '';
}

/** delete a store entry; assigned websites keep their certificate, they just no longer follow renewals */
function sslimport_store_delete($id) {
	global $app;
	$rec = sslimport_store_get($id, 'd');
	if(!$rec) return array('errors' => array(sslimport_t('err_no_permission')));
	$app->db->query("DELETE FROM sslimport_assign WHERE sslimport_cert_id = ?", $rec['sslimport_cert_id']);
	$app->db->query("DELETE FROM sslimport_cert WHERE sslimport_cert_id = ?", $rec['sslimport_cert_id']);
	return true;
}

/**
 * Write a stored certificate into a website and let the website follow it.
 * @return array('ok' => true, 'warnings' => [...]) or array('errors' => [...])
 */
function sslimport_store_assign($id, $web_id, $enable_ssl = true, $disable_le = true) {
	global $app;
	$rec = sslimport_store_get($id, 'r');
	$web = sslimport_get_web($web_id);
	if(!$rec || !$web || !sslimport_user_may_ssl()) return array('errors' => array(sslimport_t('err_no_permission')));
	if($rec['valid_to'] < time()) return array('errors' => array(sslimport_t('err_expired', array(gmdate('Y-m-d', $rec['valid_to'])))));

	$warnings = array();
	$a = new sslimport_cert();
	$names = array_filter(explode(',', (string)$rec['sans']));
	if(!$a->name_covered($web['domain'], $names)) $warnings[] = sslimport_t('chk_domain_main_missing', array($web['domain']));

	$fields = array('ssl_cert' => $rec['cert'], 'ssl_key' => $rec['privkey'], 'ssl_bundle' => (string)$rec['bundle'], 'ssl_action' => 'save');
	if(sslimport_pubkey($web['ssl_key']) !== sslimport_pubkey($rec['privkey'])) $fields['ssl_request'] = '';
	$may_toggle = sslimport_may_toggle($web['domain_id']);
	if($web['ssl'] != 'y') {
		if($enable_ssl && $may_toggle && !sslimport_ssl_ip_conflict($web)) $fields['ssl'] = 'y';
		else $warnings[] = sslimport_t('warn_ssl_still_off');
	}
	if($web['ssl_letsencrypt'] == 'y') {
		if($disable_le && $may_toggle) $fields['ssl_letsencrypt'] = 'n';
		else $warnings[] = sslimport_t('warn_le_still_on');
	}
	$app->db->datalogUpdate('web_domain', $fields, 'domain_id', $web['domain_id']);
	sslimport_link($web['domain_id'], $rec['sslimport_cert_id'], $rec['fingerprint']);
	return array('ok' => true, 'warnings' => $warnings, 'domain' => $web['domain']);
}

function sslimport_link($web_id, $cert_id, $fingerprint) {
	global $app;
	$app->db->query("REPLACE INTO sslimport_assign (domain_id, sslimport_cert_id, applied_fingerprint, assigned) VALUES (?, ?, ?, ?)", (int)$web_id, (int)$cert_id, $fingerprint, time());
}

function sslimport_unlink($web_id) {
	global $app;
	$app->db->query("DELETE FROM sslimport_assign WHERE domain_id = ?", (int)$web_id);
}

/** store entry a website follows (only while its certificate is still the applied one) */
function sslimport_link_for_web($web_id) {
	global $app;
	$row = $app->db->queryOneRecord("SELECT a.applied_fingerprint, c.sslimport_cert_id, c.name, c.valid_to, c.fingerprint, w.ssl_cert, w.ssl_letsencrypt FROM sslimport_assign a JOIN sslimport_cert c ON c.sslimport_cert_id = a.sslimport_cert_id JOIN web_domain w ON w.domain_id = a.domain_id WHERE a.domain_id = ?", (int)$web_id);
	if(!$row) return null;
	if($row['ssl_letsencrypt'] == 'y' || sslimport_fingerprint($row['ssl_cert']) !== $row['applied_fingerprint']) return null;
	return array('id' => (int)$row['sslimport_cert_id'], 'name' => $row['name'], 'valid_to' => gmdate('Y-m-d', $row['valid_to']));
}

/* ---------------------------------------------------------------- sources for the SSL tab */

/**
 * Certificates the user can pick for a website: stored certificates and certificates of other
 * websites the user may read. Sorted: covering the website's domain first.
 */
function sslimport_sources_for_web($web) {
	global $app;
	$a = new sslimport_cert();
	$out = array();
	$store_fps = array();
	$now = time();
	$rows = $app->db->queryAllRecords("SELECT sslimport_cert_id, name, sans, valid_to, fingerprint FROM sslimport_cert WHERE ".sslimport_auth('r')." ORDER BY name");
	if(is_array($rows)) foreach($rows as $r) {
		$store_fps[$r['fingerprint']] = true;
		$out[] = array(
			'id' => 'store:'.$r['sslimport_cert_id'], 'group' => 'store', 'label' => $r['name'],
			'names' => $r['sans'], 'valid_to' => gmdate('Y-m-d', $r['valid_to']), 'expired' => $r['valid_to'] < $now,
			'covers' => $a->name_covered($web['domain'], array_filter(explode(',', (string)$r['sans']))),
		);
	}
	$webs = $app->db->queryAllRecords("SELECT domain_id, domain, ssl_cert FROM web_domain WHERE domain_id != ? AND type IN ('vhost','vhostsubdomain','vhostalias') AND ssl_cert != '' AND ssl_key != '' AND ".sslimport_auth('r')." ORDER BY domain", $web['domain_id']);
	if(is_array($webs)) foreach($webs as $w) {
		$c = @openssl_x509_read(preg_match('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $w['ssl_cert'], $m) ? $m[0] : '');
		while(openssl_error_string() !== false);
		if(!$c) continue;
		$fp = strtolower(openssl_x509_fingerprint($c, 'sha256'));
		if(isset($store_fps[$fp])) continue; // the store entry is the better choice
		$p = openssl_x509_parse($c, false);
		$names = $a->san_names($p);
		$out[] = array(
			'id' => 'web:'.$w['domain_id'], 'group' => 'web', 'label' => $w['domain'],
			'names' => implode(',', $names), 'valid_to' => gmdate('Y-m-d', $p['validTo_time_t']), 'expired' => $p['validTo_time_t'] < $now,
			'covers' => $a->name_covered($web['domain'], $names),
		);
	}
	usort($out, function($x, $y) {
		if($x['group'] != $y['group']) return $x['group'] == 'store' ? -1 : 1;
		if($x['covers'] != $y['covers']) return $x['covers'] ? -1 : 1;
		return strcasecmp($x['label'], $y['label']);
	});
	return $out;
}

/** key, certificate and bundle of a source, after the permission checks */
function sslimport_source_pems($source_id, $web) {
	global $app;
	if(preg_match('/^store:(\d+)$/', $source_id, $m)) {
		$rec = sslimport_store_get($m[1], 'r');
		if(!$rec) return false;
		return array('key' => $rec['privkey'], 'cert' => $rec['cert'], 'bundle' => (string)$rec['bundle'], 'store_id' => (int)$rec['sslimport_cert_id'], 'label' => $rec['name']);
	}
	if(preg_match('/^web:(\d+)$/', $source_id, $m)) {
		if((int)$m[1] == (int)$web['domain_id']) return false;
		$src = sslimport_get_web($m[1], 'r');
		if(!$src || trim($src['ssl_cert']) === '' || trim($src['ssl_key']) === '') return false;
		return array('key' => $src['ssl_key'], 'cert' => $src['ssl_cert'], 'bundle' => (string)$src['ssl_bundle'], 'store_id' => 0, 'label' => $src['domain']);
	}
	return false;
}
