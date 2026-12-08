<?php

/**
 * ISPConfig extension "sslimport": panel helpers (permissions, domains, texts, settings).
 * Used by ajax.php and the interface plugin.
 */

require_once __DIR__.'/sslimport_cert.inc.php';

define('SSLIMPORT_VERSION', '1.1.1');

/**
 * Settings. Defaults can be overridden in /usr/local/ispconfig/interface/lib/sslimport.conf.php
 * (returns an array, survives updates), e.g. <?php return array('aia_enabled' => false);
 */
function sslimport_config() {
	static $cfg = null;
	if($cfg !== null) return $cfg;
	$cfg = array(
		'aia_enabled' => true,            // fetch missing intermediate certificates from the URL in the certificate
		'aia_allow_private' => false,     // allow AIA downloads from private addresses (internal CA in the LAN)
		'aia_ports' => array(80, 443),    // ports AIA downloads may use
		'max_files' => 20,
		'max_file_bytes' => 1048576,
		'expire_warn_days' => 14,
	);
	$local = ISPC_ROOT_PATH.'/lib/sslimport.conf.php';
	if(is_file($local) && is_readable($local)) {
		$over = include $local;
		if(is_array($over)) foreach($over as $k => $v) if(array_key_exists($k, $cfg)) $cfg[$k] = $v;
	}
	return $cfg;
}

function sslimport_analyzer() {
	global $conf;
	$cfg = sslimport_config();
	$a = new sslimport_cert();
	$a->aia_enabled = (bool)$cfg['aia_enabled'];
	$a->aia_allow_private = (bool)$cfg['aia_allow_private'];
	$a->aia_ports = array_values(array_filter(array_map('intval', (array)$cfg['aia_ports'])));
	$a->max_files = (int)$cfg['max_files'];
	$a->max_file_bytes = (int)$cfg['max_file_bytes'];
	$a->expire_warn_days = (int)$cfg['expire_warn_days'];
	if(!empty($conf['temppath']) && is_dir($conf['temppath']) && is_writable($conf['temppath'])) $a->tmp_dir = $conf['temppath'];
	$a->aia_deny_ips = sslimport_own_ips();
	return $a;
}

/** addresses of the panel and all ISPConfig servers: AIA downloads must never reach them */
function sslimport_own_ips() {
	global $app;
	$ips = array('127.0.0.1', '::1');
	if(!empty($_SERVER['SERVER_ADDR'])) $ips[] = $_SERVER['SERVER_ADDR'];
	$host = @gethostname();
	if($host) { $l = @gethostbynamel($host); if(is_array($l)) $ips = array_merge($ips, $l); }
	$recs = $app->db->queryAllRecords("SELECT ip_address FROM server_ip");
	if(is_array($recs)) foreach($recs as $r) if($r['ip_address'] != '' && $r['ip_address'] != '*') $ips[] = $r['ip_address'];
	$servers = $app->db->queryAllRecords("SELECT server_name FROM server");
	if(is_array($servers)) foreach($servers as $sv) { $l = @gethostbynamel($sv['server_name']); if(is_array($l)) $ips = array_merge($ips, $l); }
	return array_values(array_unique($ips));
}

/* ---------------------------------------------------------------- texts */

function sslimport_lang() {
	static $wb = null;
	if($wb !== null) return $wb;
	$lang = isset($_SESSION['s']['language']) ? preg_replace('/[^a-z_]/', '', $_SESSION['s']['language']) : 'en';
	$wb = array();
	include __DIR__.'/lang/en_sslimport.lng';
	$en = $wb;
	$wb = array();
	if($lang != 'en' && is_file(__DIR__.'/lang/'.$lang.'_sslimport.lng')) include __DIR__.'/lang/'.$lang.'_sslimport.lng';
	$wb = array_merge($en, $wb);
	return $wb;
}

function sslimport_t($code, $params = array()) {
	$wb = sslimport_lang();
	$txt = isset($wb[$code]) ? $wb[$code] : $code;
	if(count($params)) {
		$params = array_map(function($p) { return is_scalar($p) ? (string)$p : json_encode($p); }, $params);
		$out = @vsprintf($txt, $params);
		if($out !== false && $out !== '') $txt = $out;
	}
	return $txt;
}

/** convert message codes of an analysis result into texts (plain text, the browser inserts them as text nodes) */
function sslimport_translate($res) {
	foreach(array('errors', 'warnings', 'notes') as $k) {
		$list = array();
		foreach($res[$k] as $m) $list[] = sslimport_t($m['code'], $m['params']);
		$res[$k] = array_values(array_unique($list));
	}
	foreach($res['checks'] as $i => $c) {
		$res['checks'][$i]['text'] = sslimport_t($c['code'], $c['params']);
		unset($res['checks'][$i]['params']);
	}
	foreach($res['files'] as $i => $f) {
		$res['files'][$i]['kind_text'] = sslimport_t('kind_'.$f['kind']);
	}
	foreach($res['coverage'] as $i => $c) {
		$res['coverage'][$i]['kind_text'] = sslimport_t('dkind_'.$c['kind']);
	}
	foreach($res['chain'] as $i => $c) {
		$res['chain'][$i]['role_text'] = sslimport_t('role_'.$c['role']);
		$res['chain'][$i]['source_text'] = sslimport_t('source_'.$c['source']);
	}
	return $res;
}

/** texts the browser needs */
function sslimport_js_texts() {
	$wb = sslimport_lang();
	$out = array();
	foreach($wb as $k => $v) if(strpos($k, 'js_') === 0) $out[substr($k, 3)] = $v;
	return $out;
}

/* ---------------------------------------------------------------- permissions */

/** may the logged-in user change SSL settings at all (same rule as the SSL tab of the core form) */
function sslimport_user_may_ssl() {
	global $app;
	if($app->auth->is_admin()) return true;
	$client_group_id = $app->functions->intval($_SESSION['s']['user']['default_group']);
	$client = $app->db->queryOneRecord("SELECT limit_ssl FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?", $client_group_id);
	return is_array($client) && $client['limit_ssl'] == 'y';
}

/** website record if the user has the permission ('u' update, 'r' read), false otherwise */
function sslimport_get_web($web_id, $perm = 'u') {
	global $app;
	$web_id = $app->functions->intval($web_id);
	if($web_id < 1) return false;
	$app->uses('tform');
	$sql = "SELECT * FROM web_domain WHERE domain_id = ? AND type IN ('vhost','vhostsubdomain','vhostalias') AND ".$app->tform->getAuthSQL($perm == 'r' ? 'r' : 'u');
	$rec = $app->db->queryOneRecord($sql, $web_id);
	return is_array($rec) && !empty($rec) ? $rec : false;
}

/** host names the certificate should cover, same set as ISPConfig requests from Let's Encrypt (plus *.domain for wildcard sites) */
function sslimport_domains($web) {
	global $app;
	$out = array();
	$add = function($name, $kind) use (&$out) {
		$name = strtolower(trim($name));
		if($name === '') return;
		foreach($out as $d) if($d['name'] === $name) return;
		$out[] = array('name' => $name, 'kind' => $kind);
	};
	$domain = $web['domain'];
	$add($domain, 'main');
	if(substr($domain, 0, 4) != 'www.' && ($web['subdomain'] == 'www' || $web['subdomain'] == '*')) $add('www.'.$domain, 'www');
	if($web['subdomain'] == '*') $add('*.'.$domain, 'wildcard');

	if($web['type'] == 'vhost') {
		$subs = $app->db->queryAllRecords("SELECT domain FROM web_domain WHERE parent_domain_id = ? AND active = 'y' AND type = 'subdomain'", $web['domain_id']);
		if(is_array($subs)) foreach($subs as $s) $add($s['domain'], 'subdomain');
		$aliases = $app->db->queryAllRecords("SELECT domain, subdomain FROM web_domain WHERE parent_domain_id = ? AND active = 'y' AND type = 'alias'", $web['domain_id']);
		if(is_array($aliases)) foreach($aliases as $a) {
			$add($a['domain'], 'alias');
			if(substr($a['domain'], 0, 4) != 'www.' && ($a['subdomain'] == 'www' || $a['subdomain'] == '*')) $add('www.'.$a['domain'], 'alias_www');
			if($a['subdomain'] == '*') $add('*.'.$a['domain'], 'wildcard');
		}
	}
	return $out;
}

/** per-session token for the AJAX endpoint (the core CSRF tokens are single use) */
function sslimport_token() {
	if(empty($_SESSION['s']['sslimport_token'])) $_SESSION['s']['sslimport_token'] = bin2hex(random_bytes(24));
	return $_SESSION['s']['sslimport_token'];
}

function sslimport_check_token($token) {
	return !empty($_SESSION['s']['sslimport_token']) && is_string($token) && hash_equals($_SESSION['s']['sslimport_token'], $token);
}

/**
 * May the user change the SSL / Let's Encrypt switches of this website? They are fields of the
 * domain tab, which is read-only for plain clients on websites they do not own outright
 * (same rule as web_vhost_domain.tform.php + tform::isReadonlyTab()).
 */
function sslimport_may_toggle($web_id) {
	global $app;
	if($app->auth->is_admin()) return true;
	if(!sslimport_user_may_ssl()) return false;
	$app->uses('tform');
	$web = $app->db->queryOneRecord("SELECT domain_id, type, sys_userid FROM web_domain WHERE domain_id = ? AND ".$app->tform->getAuthSQL('u'), $app->functions->intval($web_id));
	if(!$web) return false;
	if($app->auth->has_clients($_SESSION['s']['user']['userid'])) return true;
	if($web['type'] != 'vhost') return true;
	if($web['sys_userid'] == $_SESSION['s']['user']['userid']) return true;
	return (bool)$app->db->queryOneRecord("SELECT domain_id FROM web_domain WHERE domain_id = ? AND ".$app->tform->getAuthSQL('riud'), $web['domain_id']);
}

/** may SSL be switched on for this site without a dedicated IP (SNI check of the core form) */
function sslimport_ssl_ip_conflict($web) {
	global $app;
	$app->uses('getconf');
	$web_config = $app->getconf->get_server_config($web['server_id'], 'web');
	if(isset($web_config['enable_sni']) && $web_config['enable_sni'] == 'y') return false;
	$tmp = $app->db->queryOneRecord("SELECT count(domain_id) as number FROM web_domain WHERE `ssl` = 'y' AND ip_address = ? AND domain_id != ?", $web['ip_address'], $web['domain_id']);
	return $tmp && $tmp['number'] > 0;
}
