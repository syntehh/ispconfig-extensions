<?php
/*
 * ispc-migrate - create a Redis instance (redisinst extension) for a website.
 *
 * The redisinst extension has no remote API, so this helper runs on the ISPConfig
 * master and writes the record through the datalog, exactly like the panel does.
 * The server plugin of redisinst then creates the systemd service.
 *
 * Usage: php redis_helper.php <domain_id> <maxmemory_mb>
 *        php redis_helper.php delete <instance_id>
 * Output: JSON {instance_id, password, socket_path, created}
 */

if(PHP_SAPI !== 'cli' || posix_getuid() != 0) { fwrite(STDERR, "root CLI only\n"); exit(1); }

$delete = isset($argv[1]) && $argv[1] === 'delete';
$domain_id = isset($argv[1]) ? intval($argv[1]) : 0;
$memory    = isset($argv[2]) ? intval($argv[2]) : 64;
if(!$delete && ($domain_id <= 0 || $memory < 8)) { fwrite(STDERR, "usage: redis_helper.php <domain_id> <maxmemory_mb>\n"); exit(1); }

chdir('/usr/local/ispconfig/server');
require '/usr/local/ispconfig/server/lib/config.inc.php';
require '/usr/local/ispconfig/server/lib/app.inc.php';
$app->setCaller('server');

function fail($msg) { fwrite(STDERR, $msg."\n"); exit(1); }

if(!$app->running_on_masterserver()) fail('Must run on the ISPConfig master server.');

$tables = $app->db->queryAllRecords("SHOW TABLES LIKE 'redisinst_instance'");
if(empty($tables)) fail('The redisinst extension is not installed.');

if($delete) {
	$id = isset($argv[2]) ? intval($argv[2]) : 0;
	$rec = $app->db->queryOneRecord("SELECT instance_id FROM redisinst_instance WHERE instance_id = ?", $id);
	if(is_array($rec)) $app->db->datalogDelete('redisinst_instance', 'instance_id', $id);
	echo json_encode(array('deleted' => is_array($rec)));
	exit(0);
}

$web = $app->db->queryOneRecord("SELECT domain_id, server_id, sys_userid, sys_groupid, document_root FROM web_domain WHERE domain_id = ? AND type = 'vhost'", $domain_id);
if(!is_array($web)) fail('Website '.$domain_id.' not found.');

// one instance per migrated website: reuse an existing one
$existing = $app->db->queryOneRecord("SELECT instance_id, password, socket_path FROM redisinst_instance WHERE parent_domain_id = ? ORDER BY instance_id", $domain_id);
if(is_array($existing)) {
	echo json_encode(array('instance_id' => (int)$existing['instance_id'], 'password' => $existing['password'], 'socket_path' => $existing['socket_path'], 'created' => false));
	exit(0);
}

$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
$pw = '';
for($i = 0; $i < 32; $i++) $pw .= $chars[random_int(0, strlen($chars) - 1)];

$id = $app->db->datalogInsert('redisinst_instance', array(
	'sys_userid'       => (int)$web['sys_userid'],
	'sys_groupid'      => (int)$web['sys_groupid'],
	'sys_perm_user'    => 'riud',
	'sys_perm_group'   => 'riud',
	'sys_perm_other'   => '',
	'server_id'        => (int)$web['server_id'],
	'parent_domain_id' => (int)$web['domain_id'],
	'description'      => 'ispc-migrate',
	'password'         => $pw,
	'maxmemory'        => $memory,
	'db_count'         => 4,
	'maxmemory_policy' => 'allkeys-lru',
	'persistence'      => 'none',
	'status'           => 'pending',
	'active'           => 'y',
), 'instance_id');

$socket = rtrim($web['document_root'], '/').'/private/redis/'.intval($id).'/redis.sock';
$app->db->query("UPDATE redisinst_instance SET socket_path = ? WHERE instance_id = ?", $socket, $id);

echo json_encode(array('instance_id' => (int)$id, 'password' => $pw, 'socket_path' => $socket, 'created' => true));
