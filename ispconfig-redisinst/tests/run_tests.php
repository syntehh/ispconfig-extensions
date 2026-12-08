<?php
/**
 * Unit tests of the server side helper (no ISPConfig and no systemd needed):
 *   php tests/run_tests.php
 *
 * The helper turns a database record into a Redis configuration and a systemd unit that
 * run as the website user. The last part starts a real redis-server with the rendered
 * configuration when one is installed; without it that part is skipped and says so.
 */
error_reporting(E_ALL);
require dirname(__DIR__).'/lib/redisinst_manager.inc.php';

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}

// what the helper asks ISPConfig: the rules for website users of the core
class fake_system {
	public $existing = array('web5');
	public function is_allowed_user($u, $check_id = true, $restrict_names = false) { return (bool)preg_match('/^web\d+$/D', (string)$u); }
	public function is_allowed_group($g, $check_id = true, $restrict_names = false) { return (bool)preg_match('/^client\d+$/D', (string)$g); }
	public function is_user($u) { return in_array($u, $this->existing, true); }
}
$app = new stdClass();
$app->system = new fake_system();

$m = new redisinst_manager();
$rec = array('instance_id' => '7', 'parent_domain_id' => '3', 'maxmemory' => '64', 'db_count' => '16', 'maxmemory_policy' => 'allkeys-lru',
	'persistence' => 'none', 'password' => 'Abcdefgh12345678', 'active' => 'y');
function with($rec, $k, $v) { $rec[$k] = $v; return $rec; }

// ---- record of the panel
$i = $m->normalize_instance($rec);
ok($i === array('instance_id' => 7, 'parent_domain_id' => 3, 'maxmemory' => 64, 'db_count' => 16, 'maxmemory_policy' => 'allkeys-lru', 'persistence' => 'none', 'password' => 'Abcdefgh12345678', 'active' => 'y'),
	'valid record: numbers as numbers, nothing else passes through');
ok(!isset($m->normalize_instance($rec + array('extra' => "x\ny"))['extra']), 'unknown fields are dropped');
foreach(array(8, 64, 262144) as $v) ok(is_array($m->normalize_instance(with($rec, 'maxmemory', $v))), "memory $v MB");
foreach(array(0, 7, 262145, -1, 'x', '') as $v) ok(is_string($m->normalize_instance(with($rec, 'maxmemory', $v))), 'memory refused: '.json_encode($v));
foreach(array(1, 16, 64) as $v) ok(is_array($m->normalize_instance(with($rec, 'db_count', $v))), "$v databases");
foreach(array(0, 65, -3, 'x') as $v) ok(is_string($m->normalize_instance(with($rec, 'db_count', $v))), 'number of databases refused: '.json_encode($v));
foreach(redisinst_manager::$policies as $p) ok(is_array($m->normalize_instance(with($rec, 'maxmemory_policy', $p))), "policy $p");
foreach(array('', 'lru', 'ALLKEYS-LRU', 'allkeys-lru ', "allkeys-lru\nrename-command AUTH x", 'noeviction # x') as $p) ok(is_string($m->normalize_instance(with($rec, 'maxmemory_policy', $p))), 'policy refused: '.json_encode($p));
foreach(redisinst_manager::$persistence_modes as $p) ok(is_array($m->normalize_instance(with($rec, 'persistence', $p))), "persistence $p");
foreach(array('', 'both', 'RDB', "rdb\ndir /etc") as $p) ok(is_string($m->normalize_instance(with($rec, 'persistence', $p))), 'persistence refused: '.json_encode($p));
foreach(array(str_repeat('a', 16), str_repeat('Z9', 32)) as $p) ok(is_array($m->normalize_instance(with($rec, 'password', $p))), 'password with '.strlen($p).' characters');
foreach(array('', str_repeat('a', 15), str_repeat('a', 65), 'Abcdefgh 12345678', 'Abcdefgh"12345678', "Abcdefgh12345678\nrename-command AUTH x", "Abcdefgh\n12345678", 'Abcdefgh12345678#', 'Äbcdefgh12345678', 'Abcdefgh-12345678') as $p)
	ok(is_string($m->normalize_instance(with($rec, 'password', $p))), 'password refused: '.json_encode($p));
ok($m->normalize_instance(with($rec, 'active', 'n'))['active'] === 'n' && $m->normalize_instance(with($rec, 'active', 'x'))['active'] === 'n', 'active is y or n');
foreach(array(0, -1, 'x', '') as $v) ok(is_string($m->normalize_instance(with($rec, 'instance_id', $v))), 'instance id refused: '.json_encode($v));
ok(is_string($m->normalize_instance(with($rec, 'parent_domain_id', 0))), 'an instance needs a website');

// ---- names and paths come from the number of the instance only
ok($m->unit_name(7) === 'ispconfig-redis-7.service' && $m->unit_name('7; rm -rf /') === 'ispconfig-redis-7.service' && $m->unit_name('../x') === 'ispconfig-redis-0.service', 'unit name');
ok($m->unit_file(7) === '/etc/systemd/system/ispconfig-redis-7.service' && $m->conf_file('7/../../etc/passwd') === '/etc/ispconfig-redis/7.conf', 'unit file and configuration file');
$parent = array('domain_id' => 3, 'type' => 'vhost', 'domain' => 'example.de', 'document_root' => '/var/www/clients/client1/web5', 'system_user' => 'web5', 'system_group' => 'client1');
ok($m->data_dir($parent, 7) === '/var/www/clients/client1/web5/private/redis/7' && $m->data_dir(with($parent, 'document_root', '/var/www/clients/client1/web5/'), '7/..') === '/var/www/clients/client1/web5/private/redis/7', 'data folder inside private/ of the website');
ok($m->socket_path($parent, 7) === '/var/www/clients/client1/web5/private/redis/7/redis.sock', 'socket in the data folder');

// ---- website that may host an instance
$tmp = sys_get_temp_dir().'/redisinst-test-'.getmypid();
mkdir($tmp.'/web5/private', 0700, true);
mkdir($tmp.'/web6', 0700, true);
mkdir($tmp.'/elsewhere', 0700, true);
symlink($tmp.'/elsewhere', $tmp.'/web6/private');
$p = with($parent, 'document_root', $tmp.'/web5');
ok($m->check_parent($p) === '', 'website with private/ and an existing user ('.$m->check_parent($p).')');
ok($m->check_parent(null) !== '' && $m->check_parent(array()) !== '' && $m->check_parent(with($p, 'domain_id', 0)) !== '', 'no website');
foreach(array('subdomain', 'alias', 'vhostsubdomain', 'vhostalias') as $t) ok($m->check_parent(with($p, 'type', $t)) !== '', "not for type $t");
foreach(array('', 'relative/path', $tmp.'/web5/../web5', $tmp.'/web 5', $tmp.'/web5;id', $tmp.'/web5$(id)', $tmp."/web5\n/x", '/') as $d) ok($m->check_parent(with($p, 'document_root', $d)) !== '', 'folder refused: '.json_encode($d));
ok($m->check_parent(with($p, 'document_root', $tmp.'/nix')) !== '', 'website without private/');
ok($m->check_parent(with($p, 'document_root', $tmp.'/web6')) !== '', 'private/ must not be a symlink');
foreach(array('root', 'www-data', 'web5; id', '', "web5\nUser=root") as $u) ok($m->check_parent(with($p, 'system_user', $u)) !== '', 'user refused: '.json_encode($u));
foreach(array('root', 'sudo', '', "client1\nGroup=root") as $g) ok($m->check_parent(with($p, 'system_group', $g)) !== '', 'group refused: '.json_encode($g));
ok($m->check_parent(with($p, 'system_user', 'web99')) !== '', 'user that does not exist yet');
$long = $tmp.'/'.str_repeat('a', 80);
mkdir($long.'/private', 0700, true);
ok($m->check_parent(with($p, 'document_root', $long)) !== '', 'path too long for a Unix socket');

// ---- Redis configuration
$data_dir = $m->data_dir($parent, 7); $socket = $m->socket_path($parent, 7);
$c = $m->render_config($i, $data_dir, $socket);
$lines = explode("\n", rtrim($c, "\n"));
ok(substr($c, -1) === "\n" && count($lines) === 26, 'configuration: 26 lines for an instance without persistence ('.count($lines).')');
foreach(array('daemonize no', 'port 0', 'unixsocket "'.$socket.'"', 'unixsocketperm 700', 'dir "'.$data_dir.'"', 'logfile ""', 'databases 16', 'maxclients 256', 'maxmemory 64mb', 'maxmemory-policy allkeys-lru',
		'requirepass Abcdefgh12345678', 'save ""', 'appendonly no', 'stop-writes-on-bgsave-error no') as $l) ok(in_array($l, $lines, true), "configuration has: $l");
ok(count(array_filter($lines, function($l) { return strpos($l, 'port ') === 0 || strpos($l, 'bind ') === 0 || strpos($l, 'tls-port') === 0; })) === 1, 'no TCP port, no bind: the socket is the only way in');
// commands that would let a customer leave the limits of the panel
foreach(array('CONFIG', 'DEBUG', 'MODULE', 'REPLICAOF', 'SLAVEOF', 'SYNC', 'PSYNC') as $cmd) ok(in_array('rename-command '.$cmd.' ""', $lines, true), "command $cmd is switched off");
foreach(array('include', 'loadmodule', 'aclfile', 'enable-debug-command', 'enable-module-command', 'enable-protected-configs') as $d)
	ok(count(array_filter($lines, function($l) use ($d) { return stripos($l, $d.' ') === 0; })) === 0, "configuration without $d");
$rdb = explode("\n", $m->render_config($m->normalize_instance(with($rec, 'persistence', 'rdb')), $data_dir, $socket));
ok(in_array('save 3600 1 300 100 60 10000', $rdb, true) && in_array('dbfilename dump.rdb', $rdb, true) && in_array('appendonly no', $rdb, true) && !in_array('save ""', $rdb, true), 'RDB: snapshots, no AOF');
$aof = explode("\n", $m->render_config($m->normalize_instance(with($rec, 'persistence', 'aof')), $data_dir, $socket));
ok(in_array('appendonly yes', $aof, true) && in_array('appendfsync everysec', $aof, true) && in_array('save ""', $aof, true), 'AOF: append only file, no snapshots');
foreach(array('rdb', 'aof') as $mode) ok(count(array_filter(explode("\n", $m->render_config($m->normalize_instance(with($rec, 'persistence', $mode)), $data_dir, $socket)), function($l) { return strpos($l, 'dir ') === 0 || strpos($l, 'dbfilename ') === 0 && strpos($l, '/') !== false; })) === 1, "$mode: files only in the data folder");
ok(substr_count($c, 'Abcdefgh12345678') === 1, 'the password stands in one line');

// ---- systemd unit
$u = $m->render_unit($i, $parent, $data_dir, '/usr/bin/redis-server');
$ul = explode("\n", rtrim($u, "\n"));
foreach(array('[Unit]', '[Service]', '[Install]', 'Type=simple', 'User=web5', 'Group=client1', 'UMask=0077', 'LoadCredential=redis.conf:/etc/ispconfig-redis/7.conf',
		'ExecStart=/bin/sh -c \'exec /usr/bin/redis-server "$$CREDENTIALS_DIRECTORY/redis.conf"\'', 'Restart=on-failure', 'TasksMax=64', 'MemoryAccounting=yes', 'MemoryHigh=80M', 'MemoryMax=112M',
		'NoNewPrivileges=yes', 'PrivateTmp=yes', 'PrivateDevices=yes', 'ProtectSystem=strict', 'ProtectHome=yes', 'ReadWritePaths='.$data_dir, 'ProtectKernelTunables=yes', 'ProtectKernelModules=yes',
		'ProtectControlGroups=yes', 'RestrictNamespaces=yes', 'RestrictSUIDSGID=yes', 'LockPersonality=yes', 'SystemCallArchitectures=native', 'RestrictAddressFamilies=AF_UNIX',
		'CapabilityBoundingSet=', 'AmbientCapabilities=', 'WantedBy=multi-user.target') as $l) ok(in_array($l, $ul, true), "unit has: $l");
ok(count(array_filter($ul, function($l) { return strpos($l, 'ReadWritePaths=') === 0; })) === 1, 'one writable path');
ok(count(array_filter($ul, function($l) { return (bool)preg_match('/^(ExecStartPre|ExecStartPost|ExecStop|ExecReload|Environment|EnvironmentFile|PermissionsStartOnly|SupplementaryGroups)=/', $l); })) === 0, 'no further commands, no environment');
ok(strpos($u, 'Abcdefgh12345678') === false, 'the password is not in the unit');
// the process cannot read the configuration on disk, systemd hands it a copy
ok(strpos($u, '/etc/ispconfig-redis/7.conf') === strpos($u, 'LoadCredential=') + strlen('LoadCredential=redis.conf:') && substr_count($u, '/etc/ispconfig-redis/') === 1, 'the configuration reaches the process as a credential only');
// memory: room for the fork of a snapshot
$mem = function($mb, $mode) use ($m, $rec, $parent, $data_dir) {
	$u = $m->render_unit($m->normalize_instance(with(with($rec, 'maxmemory', $mb), 'persistence', $mode)), $parent, $data_dir, '/usr/bin/redis-server');
	preg_match('/^MemoryHigh=(\d+)M$/m', $u, $h); preg_match('/^MemoryMax=(\d+)M$/m', $u, $x);
	return array((int)$h[1], (int)$x[1]);
};
ok($mem(64, 'none') === array(80, 112) && $mem(1024, 'none') === array(1280, 1312), 'memory limits without persistence');
ok($mem(64, 'rdb') === array(80, 192) && $mem(1024, 'aof') === array(1280, 2112), 'memory limits with persistence: twice the memory plus reserve');
foreach(array(8, 64, 500, 4096) as $mb) foreach(array('none', 'rdb', 'aof') as $mode) { list($h, $x) = $mem($mb, $mode); ok($h > $mb && $x > $h, "limits above maxmemory ($mb MB, $mode)"); }
// the domain is text of the panel
$evil = $m->render_unit($i, with($parent, 'domain', "exa mple.de\nExecStartPre=/bin/evil\n[Service]"), $data_dir, '/usr/bin/redis-server');
ok(count(explode("\n", $evil)) === count(explode("\n", $u)) && !preg_match('/^ExecStartPre=/m', $evil), 'a domain cannot add a line to the unit');
ok(in_array('Description=ISPConfig Redis instance 7 (example.de)', $ul, true), 'description with the domain');
// websites below /home need access to it
$uh = $m->render_unit($i, $parent, '/home/kunde/web5/private/redis/7', '/usr/bin/redis-server');
ok(strpos($uh, "\nProtectHome=no\n") !== false && strpos($u, "\nProtectHome=yes\n") !== false, 'ProtectHome only where the website is not below /home');
ok(strpos($m->render_unit($i, $parent, '/homepage/web5/private/redis/7', '/usr/bin/redis-server'), "\nProtectHome=yes\n") !== false, '/homepage is not /home');

// ---- the rendered configuration in a real server
$bin = $m->find_binary();
$cli = null;
foreach(array('/usr/bin/redis-cli', '/usr/local/bin/redis-cli', '/usr/bin/valkey-cli', '/usr/local/bin/valkey-cli') as $x) if(is_executable($x)) { $cli = $x; break; }
if($bin === false || $cli === null) {
	echo "skipped: redis-server or redis-cli is not installed, the configuration was not loaded into a real server\n";
} else {
	foreach(array('none', 'rdb', 'aof') as $mode) {
		$dir = $tmp.'/run-'.$mode;
		mkdir($dir, 0700);
		$sock = $dir.'/redis.sock';
		file_put_contents($dir.'/redis.conf', $m->render_config($m->normalize_instance(with($rec, 'persistence', $mode)), $dir, $sock));
		$proc = proc_open(array($bin, $dir.'/redis.conf'), array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $dir.'/out.log', 'w'), 2 => array('file', $dir.'/out.log', 'w')), $pipes, $dir);
		for($n = 0; $n < 100 && !file_exists($sock); $n++) usleep(50000);
		$q = function($args, $auth = true) use ($cli, $sock) {
			$cmd = array_merge(array($cli, '-s', $sock), $auth ? array('--no-auth-warning', '-a', 'Abcdefgh12345678') : array(), $args);
			$p = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pp);
			$o = stream_get_contents($pp[1]).stream_get_contents($pp[2]); fclose($pp[1]); fclose($pp[2]); proc_close($p);
			return trim($o);
		};
		ok(file_exists($sock), "$mode: the server starts with the configuration (".trim((string)@file_get_contents($dir.'/out.log')).')');
		if(file_exists($sock)) {
			ok((fileperms($sock) & 0777) === 0700, "$mode: socket only for the owner");
			ok(stripos($q(array('PING'), false), 'NOAUTH') !== false, "$mode: no access without the password");
			ok($q(array('PING')) === 'PONG' && $q(array('SET', 'k', 'v')) === 'OK' && $q(array('GET', 'k')) === 'v', "$mode: reading and writing with the password");
			foreach(array(array('CONFIG', 'GET', 'maxmemory'), array('CONFIG', 'SET', 'maxmemory', '0'), array('DEBUG', 'SLEEP', '0'), array('MODULE', 'LIST'), array('REPLICAOF', 'NO', 'ONE'), array('SLAVEOF', 'NO', 'ONE')) as $cmd)
				ok(stripos($q($cmd), 'unknown command') !== false, "$mode: ".implode(' ', $cmd).' is refused');
			ok(strpos($q(array('INFO', 'memory')), 'maxmemory:67108864') !== false && strpos($q(array('INFO', 'memory')), 'maxmemory_policy:allkeys-lru') !== false, "$mode: memory limit and policy are in force");
			ok(strpos($q(array('SELECT', '15')), 'OK') !== false && stripos($q(array('SELECT', '16')), 'ERR') !== false, "$mode: 16 databases");
			ok(strpos($q(array('INFO', 'server')), 'tcp_port:0') !== false, "$mode: no TCP port");
			ok(strpos($q(array('INFO', 'persistence')), 'aof_enabled:'.($mode == 'aof' ? '1' : '0')) !== false, "$mode: AOF ".($mode == 'aof' ? 'on' : 'off'));
			$q(array('SHUTDOWN', 'NOSAVE'));
		}
		for($n = 0; $n < 100 && proc_get_status($proc)['running']; $n++) usleep(50000);
		if(proc_get_status($proc)['running']) proc_terminate($proc, 9);
		proc_close($proc);
	}
}

exec('rm -rf '.escapeshellarg($tmp));
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
