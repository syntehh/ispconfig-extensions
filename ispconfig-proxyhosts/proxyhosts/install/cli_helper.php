<?php
/**
 * ISPConfig extension "proxyhosts" - helper for install.sh (runs as root)
 *
 *   php cli_helper.php install
 *   php cli_helper.php update
 *   php cli_helper.php uninstall [--force]
 *   php cli_helper.php usage            (prints the proxy hosts / websites using the extension)
 *
 * Calls the same functions of the ISPConfig 3.3 extension framework as `ispc extension ...`,
 * but needs no package from repo.ispconfig.com and works around three problems of 3.3.2p1:
 *   1. the ISPConfig DB user has no DDL rights, the framework runs the install SQL with it
 *      -> CREATE, ALTER, DROP, INDEX are granted for the duration of the run and revoked afterwards
 *   2. LOGLEVEL_INFO is not defined in the server config -> fatal error under PHP 8
 *   3. the master grants are never applied right away (operator precedence of !include(...) || ...)
 *      -> the rights of master_grants.list are granted to all ispcsrv* users here
 */

if(php_sapi_name() !== 'cli') die("CLI only\n");
if(function_exists('posix_getuid') && posix_getuid() !== 0) die("Run as root\n");

$NAME = 'proxyhosts';
$action = isset($argv[1]) ? $argv[1] : '';
$force = in_array('--force', $argv, true);

chdir('/usr/local/ispconfig/server/cli');
require '../lib/config.inc.php';
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', LOGLEVEL_DEBUG);
require '../lib/app.inc.php';
$app->setCaller('server');
$app->uses('extension_installer');
$app->load('extension_installer_base');

/** mysqli connection as MySQL root (mysql_clientdb.conf or socket auth of root). */
function ph_root_link() {
	global $conf;
	mysqli_report(MYSQLI_REPORT_OFF);
	$clientdb_host = 'localhost'; $clientdb_user = ''; $clientdb_password = '';
	$f = '/usr/local/ispconfig/server/lib/mysql_clientdb.conf';
	if(is_readable($f)) include $f;
	$link = null;
	if($clientdb_user !== '') {
		$link = @new mysqli($clientdb_host, $clientdb_user, $clientdb_password);
		if($link->connect_error) $link = null;
	}
	if(!$link) {
		// unix socket authentication of root
		$link = @new mysqli('localhost', 'root', '');
		if($link->connect_error) $link = null;
	}
	return $link;
}

function ph_is_master() {
	global $conf;
	return empty($conf['dbmaster_host']) || ($conf['dbmaster_host'] === $conf['db_host'] && $conf['dbmaster_database'] === $conf['db_database']);
}

function ph_ddl($grant) {
	global $conf;
	$link = ph_root_link();
	if(!$link) {
		echo "Warning: no MySQL root access (mysql_clientdb.conf / socket). The install SQL may fail with 'CREATE command denied'.\n";
		return false;
	}
	$db = '`'.str_replace('`', '``', $conf['db_database']).'`';
	// find the real host part of the ISPConfig user
	$res = $link->query("SELECT Host FROM mysql.user WHERE User = '".$link->real_escape_string($conf['db_user'])."'");
	$hosts = array();
	if($res) { while($r = $res->fetch_assoc()) $hosts[] = $r['Host']; $res->free(); }
	if(empty($hosts)) $hosts = array('localhost');
	foreach($hosts as $h) {
		$acc = "'".$link->real_escape_string($conf['db_user'])."'@'".$link->real_escape_string($h)."'";
		if($grant) $link->query("GRANT CREATE, ALTER, DROP, INDEX ON $db.* TO $acc");
		else $link->query("REVOKE CREATE, ALTER, DROP, INDEX ON $db.* FROM $acc");
	}
	$link->query('FLUSH PRIVILEGES');
	if(!$grant) {
		// make sure the DDL rights are really gone again
		foreach($hosts as $h) {
			$res = $link->query("SHOW GRANTS FOR '".$link->real_escape_string($conf['db_user'])."'@'".$link->real_escape_string($h)."'");
			if($res) {
				while($r = $res->fetch_row()) {
					if(preg_match('/GRANT\s.*\b(CREATE|ALTER|DROP|INDEX)\b.*\sON\s/i', $r[0]) && stripos($r[0], 'ALL PRIVILEGES') === false) {
						echo "WARNING: the ISPConfig DB user ".$conf['db_user']."@".$h." still has DDL rights: ".$r[0]."\n";
						echo "         Remove them by hand: REVOKE CREATE, ALTER, DROP, INDEX ON ".$conf['db_database'].".* FROM ...\n";
					}
				}
				$res->free();
			}
		}
	}
	$link->close();
	return true;
}

function ph_apply_master_grants($revoke = false) {
	global $conf, $NAME;
	if(!ph_is_master()) return;
	$file = '/usr/local/ispconfig/extensions/'.$NAME.'/install/master_grants.list';
	if(!is_file($file)) return;
	$link = ph_root_link();
	if(!$link) return;
	$users = array();
	$res = $link->query("SELECT User, Host FROM mysql.user WHERE User LIKE 'ispcsrv%'");
	if($res) { while($r = $res->fetch_assoc()) $users[] = $r; $res->free(); }
	$db = '`'.str_replace('`', '``', $conf['db_database']).'`';
	foreach(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
		$line = trim($line);
		if($line === '' || $line[0] === '#') continue;
		if(!preg_match('/^('.$NAME.'_[a-z0-9_]+):((?:SELECT|INSERT|UPDATE|DELETE)(?:,(?:SELECT|INSERT|UPDATE|DELETE))*)$/i', $line, $m)) continue;
		foreach($users as $u) {
			$acc = "'".$link->real_escape_string($u['User'])."'@'".$link->real_escape_string($u['Host'])."'";
			if($revoke) $link->query('REVOKE '.strtoupper($m[2])." ON $db.`".$m[1]."` FROM $acc");
			else $link->query('GRANT '.strtoupper($m[2])." ON $db.`".$m[1]."` TO $acc");
		}
	}
	$link->close();
	if(!empty($users)) echo ($revoke ? 'Revoked' : 'Granted').' master database rights for '.count($users)." slave server user(s).\n";
}

function ph_errors($ei) {
	$err = $ei->getErrors();
	foreach($err as $e) echo "Error: $e\n";
	return empty($err);
}

/** Proxy hosts and websites that still use the extension (master database). */
function ph_usage() {
	global $app;
	$rows = @$app->dbmaster->queryAllRecords("SELECT h.mode, w.domain FROM proxyhosts_host h LEFT JOIN web_domain w ON w.domain_id = h.domain_id ORDER BY h.mode, w.domain");
	$rows = is_array($rows) ? $rows : array();
	// websites that still carry generated directives without a record (after uninstall --force + reinstall)
	$more = @$app->dbmaster->queryAllRecords("SELECT domain FROM web_domain WHERE (nginx_directives LIKE '%ispconfig-proxyhosts%' OR nginx_directives LIKE '%proxyhosts\\_connection\\_upgrade%' OR folder_directive_snippets LIKE '%.proxyhosts:%') ORDER BY domain");
	$known = array();
	foreach($rows as $r) $known[$r['domain']] = true;
	foreach((array)$more as $m) if(!isset($known[$m['domain']])) $rows[] = array('mode' => 'directives', 'domain' => $m['domain']);
	return $rows;
}

/** The internal directive snippets: the single one of 1.0.0 and the per website ones ("... #<domain_id>"). */
function ph_internal_snippets() {
	global $app;
	$name = 'proxyhosts: Reverse-Proxy-Locations (intern)';
	$rows = $app->dbmaster->queryAllRecords("SELECT directive_snippets_id, name FROM directive_snippets WHERE type = 'nginx' AND (name = ? OR name LIKE ?)", $name, $name.' #%');
	return is_array($rows) ? $rows : array();
}

/** Removes the internal directive snippets and the folder snippet lines (master only, datalog). */
function ph_remove_snippet() {
	global $app;
	if(!ph_is_master()) return;
	$snips = ph_internal_snippets();
	if(empty($snips)) return;
	$sites = $app->dbmaster->queryAllRecords("SELECT domain_id, folder_directive_snippets FROM web_domain WHERE folder_directive_snippets LIKE ?", '%.proxyhosts:%');
	foreach((array)$sites as $s) {
		$lines = array();
		foreach(preg_split('/\r\n|\r|\n/', (string)$s['folder_directive_snippets']) as $l) {
			if(trim($l) === '' || strpos(trim($l), '.proxyhosts:') === 0) continue;
			$lines[] = trim($l);
		}
		$app->dbmaster->datalogUpdate('web_domain', array('folder_directive_snippets' => implode("\n", $lines)), 'domain_id', $s['domain_id']);
	}
	foreach($snips as $snip) $app->dbmaster->datalogDelete('directive_snippets', 'directive_snippets_id', (int)$snip['directive_snippets_id']);
	echo "Removed the internal directive snippets.\n";
}

/**
 * 1.0.0 used one directive snippet with <tmpl_var name='domain_id'> for all websites. ISPConfig
 * 3.3.3 no longer processes template tags in snippets, so the locations of every website with a
 * "Reverse Proxy" tab were silently dropped from its vhost. Give each of these websites its own
 * snippet with the id written out and remove the old one (master only, datalog: the web servers
 * rewrite the vhosts).
 */
function ph_migrate_snippets() {
	global $app;
	if(!ph_is_master()) return;
	require_once '/usr/local/ispconfig/extensions/proxyhosts/lib/proxyhosts_conf.inc.php';
	$cols = array();
	foreach((array)$app->dbmaster->queryAllRecords('SHOW COLUMNS FROM directive_snippets') as $c) $cols[] = $c['Field'];
	$sites = $app->dbmaster->queryAllRecords("SELECT domain_id, folder_directive_snippets FROM web_domain WHERE folder_directive_snippets LIKE ?", '%.proxyhosts:%');
	$changed = 0;
	foreach((array)$sites as $s) {
		$id = (int)$s['domain_id'];
		$content = proxyhosts_conf::snippet_content($id);
		$rec = $app->dbmaster->queryOneRecord("SELECT directive_snippets_id, snippet FROM directive_snippets WHERE name = ? AND type = 'nginx'", proxyhosts_conf::snippet_name($id));
		if($rec) {
			$sid = (int)$rec['directive_snippets_id'];
			if($rec['snippet'] !== $content) $app->dbmaster->datalogUpdate('directive_snippets', array('snippet' => $content, 'active' => 'y', 'customer_viewable' => 'y'), 'directive_snippets_id', $sid);
		} else {
			$data = array(
				'sys_userid' => 1, 'sys_groupid' => 1, 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
				'name' => proxyhosts_conf::snippet_name($id), 'type' => 'nginx', 'snippet' => $content,
				'customer_viewable' => 'y', 'required_php_snippets' => '', 'active' => 'y', 'master_directive_snippets_id' => 0,
			);
			foreach(array_keys($data) as $k) if(!in_array($k, $cols, true)) unset($data[$k]);
			if(in_array('update_sites', $cols, true)) $data['update_sites'] = 'n';
			$sid = (int)$app->dbmaster->datalogInsert('directive_snippets', $data, 'directive_snippets_id');
		}
		if($sid < 1) { echo "WARNING: could not create the directive snippet for website ".$id."\n"; continue; }
		$folder = proxyhosts_conf::folder_snippets_set((string)$s['folder_directive_snippets'], $sid, true);
		if($folder !== (string)$s['folder_directive_snippets']) {
			$app->dbmaster->datalogUpdate('web_domain', array('folder_directive_snippets' => $folder), 'domain_id', $id);
			$changed++;
		}
	}
	$old = $app->dbmaster->queryOneRecord("SELECT directive_snippets_id FROM directive_snippets WHERE name = ? AND type = 'nginx'", proxyhosts_conf::SNIPPET_NAME);
	if($old) $app->dbmaster->datalogDelete('directive_snippets', 'directive_snippets_id', (int)$old['directive_snippets_id']);
	if($changed > 0 || $old) echo "Reverse proxy locations: ".$changed." website(s) switched to their own directive snippet".($old ? ", old shared snippet removed" : "").".\n";
}

$ei = $app->extension_installer;
$ok = true;

switch($action) {
	case 'install':
		ph_ddl(true);
		try {
			$ok = $ei->install_extension($NAME, null, false);
			$ok = ph_errors($ei) && $ok;
		} finally {
			ph_ddl(false);
		}
		if($ok) ph_apply_master_grants(false);
		if($ok) ph_migrate_snippets();
		$ei->scan_extensions();
		break;

	case 'update':
		ph_ddl(true);
		try {
			require_once '/usr/local/ispconfig/extensions/'.$NAME.'/install/installer.php';
			$cls = $NAME.'_installer';
			$inst = new $cls();
			$inst->update($NAME);
			$ok = $ei->run_sql_migrations($NAME);
			if($ok) $ok = $ei->register_master_grants($NAME);
			if($ok) $inst->enable($NAME);
			$ok = ph_errors($ei) && $ok;
		} finally {
			ph_ddl(false);
		}
		if($ok) ph_apply_master_grants(false);
		if($ok) ph_migrate_snippets();
		$ei->scan_extensions();
		break;

	case 'usage':
		foreach(ph_usage() as $r) echo $r['mode']."\t".$r['domain']."\n";
		break;

	case 'uninstall':
		$usage = ph_is_master() ? ph_usage() : array();
		if(!empty($usage) && !$force) {
			echo "These websites still use the extension:\n";
			foreach($usage as $r) echo '  '.($r['mode'] === 'host' ? 'proxy host ' : ($r['mode'] === 'site' ? 'locations  ' : 'directives ')).$r['domain']."\n";
			echo "Delete them first, or run uninstall --force: the websites stay as normal websites with their\n";
			echo "current nginx directives and the nginx support files under /etc/nginx/ispconfig-proxyhosts stay in place.\n";
			exit(2);
		}
		if(empty($usage)) ph_remove_snippet();
		ph_apply_master_grants(true);
		ph_ddl(true);
		try {
			$ok = $ei->uninstall_extension($NAME);
			$ok = ph_errors($ei) && $ok;
		} finally {
			ph_ddl(false);
		}
		$ei->scan_extensions();
		break;

	default:
		echo "usage: php cli_helper.php install|update|uninstall [--force]|usage\n";
		exit(1);
}
exit($ok ? 0 : 1);
