<?php
/**
 * Unit tests of the version catalog and the server parameters (no ISPConfig and no Docker
 * needed):  php tests/run_tests.php
 *
 * A customer can type server parameters for the own database container. parse_settings() is
 * the only gate between that text and the command line of mysqld / postgres.
 */
error_reporting(E_ALL);
require dirname(__DIR__).'/lib/dbversions_catalog.inc.php';

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}
$C = 'dbversions_catalog';

// ---- catalog
$versions = $C::versions();
ok(count($versions) >= 6, 'catalog has versions');
$by_engine = array();
foreach($versions as $key => $v) {
	ok(in_array($v['engine'], array('mysql', 'mariadb', 'pgsql'), true) && $C::get($key) === $v, "$key: engine known, found by key");
	ok($C::valid_version($v['engine'], $v['version']) && $C::make_key($v['engine'], $v['version']) === $key, "$key: version valid, key built from engine and version");
	ok(trim($v['label']) !== '', "$key: label");
	// only the official images, the tag is the version: nothing of the input reaches the name
	$img = array('mysql' => 'mysql:'.$v['version'], 'mariadb' => 'mariadb:'.$v['version'], 'pgsql' => 'postgres:'.$v['version'].'-alpine');
	ok($v['image'] === $img[$v['engine']], "$key: official image with the version as tag (".$v['image'].')');
	$by_engine[$v['engine']][] = $key;
	foreach($C::upgrade_targets($key) as $t) {
		$tv = $C::get($t);
		ok($tv && $tv['engine'] === $v['engine'] && version_compare($C::cmp_version($tv), $C::cmp_version($v), '>'), "$key: upgrade to $t is a newer version of the same engine");
		if($v['engine'] === 'pgsql') ok($C::series($tv) === $C::series($v), "$key: PostgreSQL stays inside its major version ($t)");
	}
	ok(!in_array($key, $C::upgrade_targets($key), true), "$key: no upgrade to itself");
}
ok(count($by_engine) === 3, 'MySQL, MariaDB and PostgreSQL offered');
ok($C::get('gibtesnicht') === null || $C::get('gibtesnicht') === false, 'unknown key');
// The form trims the input before this check (version_list.php); a trailing line break is
// therefore not a case of its own here.
foreach(array('latest', '', '11.8; rm -rf /', '../11', '11.8 ', ' 11.8', "11.8\n11.9", '11.8:evil', '11.8@sha256', '11', '4.1', '9.9', 'v11', '11.8.1.2', '11.x', str_repeat('1', 40)) as $bad) ok(!$C::valid_version('mariadb', $bad), 'version rejected: '.json_encode($bad));
ok(!$C::valid_version('oracle', '19'), 'unknown engine');
ok($C::container_port('mysql') === 3306 && $C::container_port('mariadb') === 3306 && $C::container_port('pgsql') === 5432, 'port in the container');
$defaults = $C::default_versions();
ok(count($defaults) >= 3, 'versions offered by default');
foreach($defaults as $key) { $d = $C::get($key); ok($d !== null && !$d['custom'] && ($d['eol'] === '' || $d['eol'] >= date('Y-m')), "$key: offered by default, still supported by the vendor"); }
foreach(array('mysql', 'mariadb', 'pgsql') as $engine) ok(count(array_filter($defaults, function($k) use ($engine) { return strpos($k, $engine.'-') === 0; })) >= 1, "a default version of $engine");
ok(!$C::is_container_type('mysql') && !$C::is_container_type('postgresql') && !$C::is_container_type('') && !$C::is_container_type('mysql-') && !$C::is_container_type('mysql-x'), 'the system databases are no container types');
ok($C::is_container_type('mariadb-11.8') && $C::is_container_type('pgsql-16.8') && $C::is_container_type('mysql-8.0.28'), 'container types, also exact versions that are not loaded');
foreach(array('5.5', '5.7', '8.0', '8.4', '9.7') as $mv) ok($C::get('mysql-'.$mv) !== null, "MySQL $mv in the list");
ok(strpos($C::get('mysql-9.5')['label'], 'Innovation') !== false && strpos($C::get('mysql-8.4')['label'], 'LTS') !== false && strpos($C::get('mysql-8.4')['label'], 'Innovation') === false, 'labels: LTS and Innovation');
ok($C::get('mariadb-11.8')['image'] === 'mariadb:11.8' && $C::get('pgsql-17')['image'] === 'postgres:17-alpine' && strpos($C::get('mysql-8.4')['image'], ':8.4') !== false, 'image of a version');

// upgrade paths
$t = $C::upgrade_targets('mysql-5.7');
ok(in_array('mysql-8.0', $t, true) && !in_array('mysql-8.4', $t, true) && !in_array('mysql-5.6', $t, true), 'MySQL 5.7: to 8.0, not past it, not down');
$t = $C::upgrade_targets('mysql-8.0');
ok(in_array('mysql-8.4', $t, true) && !in_array('mysql-9.0', $t, true), 'MySQL 8.0: up to 8.4, not past the next LTS');
$t = $C::upgrade_targets('mariadb-10.6');
ok(in_array('mariadb-10.11', $t, true) && in_array('mariadb-11.8', $t, true) && !in_array('mariadb-10.5', $t, true) && !in_array('mysql-8.4', $t, true), 'MariaDB 10.6: every newer MariaDB, no other engine');
ok($C::upgrade_targets('pgsql-16') === array() && $C::upgrade_targets('gibtesnicht') === array(), 'PostgreSQL 16 (rolling) has no target, unknown version neither');

// versions of the admin (exact versions)
$C::load_custom(array(
	array('engine' => 'pgsql', 'version' => '16.4', 'label' => '', 'eol' => ''),
	array('engine' => 'pgsql', 'version' => '16.8', 'label' => 'Postgres 16.8 (Kunde X)', 'eol' => '2028-11'),
	array('engine' => 'mysql', 'version' => '8.0.28', 'label' => '', 'eol' => ''),
	array('engine' => 'mariadb', 'version' => '11.8', 'label' => 'doppelt', 'eol' => ''),          // exists already
	array('engine' => 'mariadb', 'version' => '10.11.999', 'label' => '', 'eol' => ''),            // key too long
	array('engine' => 'mariadb', 'version' => 'latest', 'label' => '', 'eol' => ''),
	array('engine' => 'oracle', 'version' => '19', 'label' => '', 'eol' => ''),
));
ok(array_keys($C::$custom) === array('pgsql-16.4', 'pgsql-16.8', 'mysql-8.0.28'), 'own versions: invalid, too long and existing ones are skipped ('.implode(',', array_keys($C::$custom)).')');
ok($C::get('pgsql-16.8')['label'] === 'Postgres 16.8 (Kunde X)' && $C::get('pgsql-16.8')['custom'] === true && $C::get('pgsql-16.8')['image'] === 'postgres:16.8-alpine' && $C::get('mariadb-11.8')['custom'] === false, 'own version: label, image, built-in one stays');
ok($C::upgrade_targets('pgsql-16.4') === array('pgsql-16', 'pgsql-16.8') || $C::upgrade_targets('pgsql-16.4') === array('pgsql-16.8', 'pgsql-16'), 'PostgreSQL 16.4: to 16.8 or the rolling 16, never to 17 ('.implode(',', $C::upgrade_targets('pgsql-16.4')).')');
ok($C::upgrade_targets('pgsql-16.8') === array('pgsql-16') && !in_array('pgsql-16.4', $C::upgrade_targets('pgsql-16.8'), true), 'PostgreSQL 16.8: only to the rolling 16');
ok($C::cmp_version($C::get('mysql-8.0')) === '8.0.9999' && $C::cmp_version($C::get('mysql-8.0.28')) === '8.0.28' && $C::cmp_version($C::get('pgsql-16')) === '16.9999' && $C::cmp_version($C::get('pgsql-16.4')) === '16.4', 'a rolling tag counts as the newest patch');
ok(in_array('mysql-8.0', $C::upgrade_targets('mysql-8.0.28'), true) && in_array('mysql-8.4', $C::upgrade_targets('mysql-8.0.28'), true) && !in_array('mysql-8.0.28', $C::upgrade_targets('mysql-8.0'), true), 'MySQL 8.0.28: to the rolling 8.0, not back');
// a parameter with a version limit follows the exact version
list($a, $e) = array(null, null);
$e = array(); $a = $C::parse_settings('mysql-8.0.28', '--innodb-redo-log-capacity=512M', 0, $e);
ok($a === array() && count($e) === 1, 'innodb-redo-log-capacity does not exist in MySQL 8.0.28');
$e = array(); $a = $C::parse_settings('mysql-8.0', '--innodb-redo-log-capacity=512M', 0, $e);
ok($a === array('--innodb-redo-log-capacity=512M') && $e === array(), 'innodb-redo-log-capacity exists in the rolling 8.0');
$e = array(); $a = $C::parse_settings('mysql-8.4', '--query-cache-size=64M', 0, $e);
ok($a === array() && count($e) === 1 && strpos($e[0], 'gibt es bei') !== false, 'the query cache is gone in MySQL 8.4, the message says so');
$e = array(); $a = $C::parse_settings('mysql-5.7', '--query-cache-size=64M', 0, $e);
ok($a === array('--query-cache-size=64M'), 'the query cache exists in MySQL 5.7');
$e = array(); $a = $C::parse_settings('pgsql-13', '--idle-session-timeout=1h', 0, $e);
ok($a === array() && count($e) === 1, 'idle-session-timeout does not exist before PostgreSQL 14');
$e = array(); $a = $C::parse_settings('pgsql-14', '--idle-session-timeout=1h', 0, $e);
ok($a === array('--idle-session-timeout=1h'), 'idle-session-timeout exists from PostgreSQL 14');

// what the server driver reads from a version
$f18 = $C::features($C::get('pgsql-18')); $f17 = $C::features($C::get('pgsql-17')); $f96 = $C::features($C::get('pgsql-9.6'));
ok($f18['data_mount'] === '/var/lib/postgresql' && $f18['data_sub'] === '18/docker' && $f17['data_mount'] === '/var/lib/postgresql/data' && $f17['data_sub'] === '', 'PostgreSQL 18 keeps its data one level higher');
ok($f17['scram'] === true && $f96['scram'] === false, 'SCRAM from PostgreSQL 10');
$m84 = $C::features($C::get('mysql-8.4')); $m57 = $C::features($C::get('mysql-5.7')); $m97 = $C::features($C::get('mysql-9.7'));
ok($m84['native_flag'] === true && $m57['native_flag'] === false && $m97['native_flag'] === false && $m97['native'] === false && $m57['sha2'] === false && $m84['sha2'] === true, 'MySQL: password plugins by version');
$a118 = $C::features($C::get('mariadb-11.8')); $a103 = $C::features($C::get('mariadb-10.3'));
ok($a118['bin']['server'] === 'mariadbd' && $a103['bin']['server'] === 'mysqld' && $a118['env'] === 'MARIADB' && $a103['env'] === 'MYSQL', 'MariaDB: program names by version');

// ---- sizes
ok($C::to_bytes('256M') === 268435456.0 && $C::to_bytes('1G') === 1073741824.0 && $C::to_bytes('10') === 10.0 && $C::to_bytes(' 4 kb ') === 4096.0, 'sizes in bytes');
foreach(array('', 'x', '1.5G', '-1', '1X', '1 G B') as $bad) ok($C::to_bytes($bad) === null, 'size rejected: '.json_encode($bad));

// ---- server parameters
$maria = end($by_engine['mariadb']); $mysql = end($by_engine['mysql']); $pg = end($by_engine['pgsql']);
function parse($key, $text, $mem = 1024) { $e = array(); $a = dbversions_catalog::parse_settings($key, $text, $mem, $e); return array($a, $e); }

list($a, $e) = parse($maria, "# comment\n\n--innodb-buffer-pool-size=256M\n--character_set_server = utf8mb4\n--sql-mode=\"STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION\"\n  --max-connections=200  ");
ok($e === array() && $a === array('--innodb-buffer-pool-size=256M', '--character-set-server=utf8mb4', '--sql-mode=STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION', '--max-connections=200'), 'valid lines: comments ignored, name normalised, quotes removed ('.implode(' | ', $e).')');
ok(parse($maria, '') === array(array(), array()) && parse($maria, "\n# only a comment\n") === array(array(), array()), 'no parameters');

// every example of the table is accepted where the parameter exists: the table is consistent
$n_examples = 0;
foreach(array($maria, $mysql, $pg) as $key) {
	foreach($C::directives_for($key) as $name => $d) {
		$line = ($d['type'] == 'flag') ? "--$name" : "--$name=".$d['example'];
		list($a, $e) = parse($key, $line, 0);
		ok($e === array() && count($a) === 1, "$key: example of --$name is accepted (".implode(' ', $e).')');
		$n_examples++;
	}
}
ok($n_examples >= 30, 'examples checked');

// what must never reach the command line of the server
$defs = $C::directive_definitions();
$dangerous = array('plugin-load=x.so', 'plugin-load-add=x.so', 'plugin-dir=/tmp', 'init-file=/etc/passwd', 'init-connect=DROP DATABASE x', 'secure-file-priv=', 'skip-grant-tables', 'datadir=/', 'user=root',
	'general-log-file=/var/www/x.php', 'slow-query-log-file=/var/www/x.php', 'log-error=/var/www/x.php', 'socket=/tmp/x', 'bind-address=0.0.0.0', 'port=3306', 'basedir=/', 'tmpdir=/', 'pid-file=/etc/x',
	'ssl-key=/etc/x', 'skip-networking', 'require-secure-transport=OFF', 'mysql-native-password=ON', 'log-bin-trust-function-creators=1', 'innodb-flush-method=x', 'default-authentication-plugin=x', 'skip-log-bin', 'server-id=1', 'general-log=1', 'defaults-file=/etc/x', 'defaults-extra-file=/etc/x', 'log-bin=/x', 'relay-log=/x', 'innodb-data-home-dir=/', 'lc-messages-dir=/', 'character-sets-dir=/',
	'config-file=/etc/x', 'hba-file=/etc/x', 'data-directory=/', 'unix-socket-directories=/tmp', 'listen-addresses=*', 'ssl-cert-file=/x', 'archive-command=id', 'restore-command=id', 'ssl-passphrase-command=id', 'dynamic-library-path=/tmp', 'local-preload-libraries=x', 'session-preload-libraries=x', 'log-directory=/', 'log-filename=x', 'logging-collector=on', 'password-encryption=md5', 'ssl=off', 'fsync=off', 'external-pid-file=/x', 'ident-file=/x', 'krb-server-keyfile=/x', 'c=archive_command=id');
foreach($dangerous as $d) {
	$name = strtolower(explode('=', $d)[0]);
	foreach(array($maria, $mysql, $pg) as $key) {
		list($a, $e) = parse($key, "--$d");
		ok(!isset($defs[$name]) && $a === array() && count($e) === 1, "$key: --$name is refused");
	}
}
// a value must not carry a second option or anything a shell would read
foreach(array('--innodb-buffer-pool-size=256M --plugin-load=x.so', '--innodb-buffer-pool-size=256M;id', '--max-connections=10 20', '--max-connections=$(id)', '--max-connections=`id`', '--character-set-server=utf8mb4 --x',
		'--character-set-server=../x', '--collation-server=utf8mb4_general_ci;x', '--sql-mode=STRICT_TRANS_TABLES --init-file=/x', '--sql-mode=strict', '--max-connections=', '--max-connections', '--max-connections=-5',
		'--max-connections=1e9', 'max-connections=10', '-max-connections=10', '--=1', '-- max-connections=1', '--max connections=1', '--'.str_repeat('a', 600).'=1') as $bad) {
	list($a, $e) = parse($maria, $bad);
	ok($a === array() && count($e) >= 1, 'refused: '.substr($bad, 0, 60));
}
// every type refuses values outside its form
$bad_by_type = array(
	'size' => array('256MB', '1.5G', '-1', 'x', '1T', '256 M'), 'pgsize' => array('256M', '1.5GB', '-2', '1 GB', '1gb', 'x'), 'pgtime' => array('5 min', '1y', '-2', '1.5s', 'x'),
	'int' => array('1.5', '-1', '1e3', '0x10', 'x', '9999999999999'), 'float' => array('1,5', '-1', '1.', '.5', '1e3', 'x'), 'bool' => array('yes', 'no', '2', 'On', 'x'),
	'enum' => array('x', 'ON;', 'ON,OFF'), 'list' => array('x', 'pg_stat_statements,x', '/tmp/evil', 'pg_stat_statements;x'), 'charset' => array('UTF8', 'utf8-mb4', 'a', '../x', 'utf8 mb4'),
	'collation' => array('utf8mb4', 'UTF8_GENERAL_CI', 'utf8mb4_general ci', 'x_'), 'sqlmode' => array('strict_trans_tables', 'STRICT TRANS', 'A;B', 'A,,B', 'A,'), 'optswitch' => array('x', 'a=yes', 'mrr=on;x', 'mrr=on,', 'MRR=on'),
	'regex' => array('german', 'pg_catalog.', 'pg_catalog.x;y', 'public.german'),
);
$types_seen = array();
foreach(array($maria, $mysql, $pg) as $key) {
	foreach($C::directives_for($key) as $name => $d) {
		if($d['type'] == 'flag') { list($a, $e) = parse($key, "--$name=1", 0); ok($a === array() && count($e) === 1, "$key: the flag --$name takes no value"); $types_seen['flag'] = 1; continue; }
		ok(isset($bad_by_type[$d['type']]), "$key: --$name has a known type (".$d['type'].')');
		foreach($bad_by_type[$d['type']] as $bad) { list($a, $e) = parse($key, "--$name=$bad", 0); ok($a === array() && count($e) === 1, "$key: --$name=$bad is refused"); }
		$types_seen[$d['type']] = 1;
	}
}
ok(count($types_seen) === 14, 'all 14 types appear ('.implode(',', array_keys($types_seen)).')');
// limits of numbers
foreach(array('--max-connections=0', '--max-connections=10001', '--ft-min-word-len=85', '--thread-stack=1000', '--table-definition-cache=399') as $bad) { list($a, $e) = parse($maria, $bad, 0); ok($a === array() && count($e) === 1, "out of range: $bad"); }
foreach(array('--checkpoint-completion-target=1.1', '--autovacuum-vacuum-scale-factor=101', '--effective-io-concurrency=1001', '--max-locks-per-transaction=9') as $bad) { list($a, $e) = parse($pg, $bad, 0); ok($a === array() && count($e) === 1, "out of range: $bad"); }
foreach(array('--max-connections=1', '--max-connections=10000', '--ft-min-word-len=84') as $good) { list($a, $e) = parse($maria, $good, 0); ok($a === array($good) && $e === array(), "at the limit: $good"); }
// allowed on purpose, with a closed list of values
list($a, $e) = parse($pg, '--shared-preload-libraries=pg_stat_statements,auto_explain', 0);
ok($a === array('--shared-preload-libraries=pg_stat_statements,auto_explain') && $e === array(), 'the two libraries of the image may be preloaded');
list($a, $e) = parse($pg, '--default-transaction-isolation="read committed"', 0);
ok($a === array('--default-transaction-isolation=read committed'), 'a value with a blank stays one argument');
list($a, $e) = parse($maria, "--skip-name-resolve\n--local-infile=0", 0);
ok($a === array('--skip-name-resolve', '--local-infile=0') && $e === array(), 'flag without value');
// current behaviour, see README: an empty SQL mode cannot be set
list($a, $e) = parse($maria, '--sql-mode=""', 0);
ok($a === array() && count($e) === 1, 'an empty value is refused, also for --sql-mode');
list($a, $e) = parse($maria, '--sql-mode=NO_ENGINE_SUBSTITUTION', 0);
ok($a === array('--sql-mode=NO_ENGINE_SUBSTITUTION'), 'SQL mode without strict mode');

list($a, $e) = parse($maria, "--max-connections=10\n--max_connections=20");
ok($a === array() && count($e) === 1, 'the same parameter twice (also with underscore) is an error');
list($a, $e) = parse($maria, "--max-connections=10\n--plugin-load=x.so");
ok($a === array() && count($e) === 1, 'one bad line: nothing is passed on');
list($a, $e) = parse($maria, implode("\n", array_fill(0, 101, '# x')));
ok($a === array() && count($e) === 1, 'at most 100 lines');
list($a, $e) = parse('gibtesnicht', '--max-connections=10');
ok($a === array() && count($e) === 1, 'unknown version');
// errors are shown in the panel: no markup from the input
list($a, $e) = parse($maria, '--<script>alert(1)</script>=1');
ok(strpos(implode(' ', $e), '<script') === false, 'error text carries no markup of the input');
list($a, $e) = parse($maria, 'x <b>bold</b>');
ok(strpos(implode(' ', $e), '<b>') === false, 'error text of a malformed line carries no markup');

// memory: the buffers must fit into the limit of the container
list($a, $e) = parse($maria, '--innodb-buffer-pool-size=2G', 1024);
ok($a === array() && count($e) === 1, 'buffer larger than the memory limit is refused');
list($a, $e) = parse($maria, '--innodb-buffer-pool-size=512M', 1024);
ok($e === array() && count($a) === 1, 'buffer inside the memory limit');
list($a, $e) = parse($maria, '--innodb-buffer-pool-size=2G', 0);
ok($e === array(), 'no memory limit: no check');
list($a, $e) = parse('mysql-5.7', "--innodb-buffer-pool-size=600M\n--query-cache-size=400M", 1024);
ok($a === array() && count($e) === 1, 'the buffers are added up');
list($a, $e) = parse('mysql-5.7', "--innodb-buffer-pool-size=600M\n--query-cache-size=300M", 1024);
ok($e === array() && count($a) === 2, 'the sum inside the limit');
list($a, $e) = parse($pg, '--shared-buffers=2GB', 1024);
ok($a === array() && count($e) === 1, 'PostgreSQL: shared_buffers larger than the limit');
list($a, $e) = parse($pg, "--shared-buffers=256MB\n--effective-cache-size=8GB", 1024);
ok($e === array() && count($a) === 2, 'PostgreSQL: effective_cache_size is an estimate, not memory');

// parameters of another engine
$only_mysql = null; $only_pg = null;
foreach($defs as $name => $d) {
	if($only_pg === null && isset($d['only']) && $d['only'] === array('pgsql')) $only_pg = array($name, $d);
}
if($only_pg) {
	list($a, $e) = parse($maria, '--'.$only_pg[0].'='.$only_pg[1]['example']);
	ok($a === array() && count($e) === 1, 'a PostgreSQL parameter on MariaDB is refused: --'.$only_pg[0]);
}
list($a, $e) = parse($pg, '--innodb-buffer-pool-size=256M');
ok($a === array() && count($e) === 1, 'a MySQL parameter on PostgreSQL is refused');
foreach($C::directives_for($pg) as $name => $d) ok(!isset($d['only']) || in_array('pgsql', $d['only'], true) || $name === 'max-connections', "postgres offers only its own parameters: $name");

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
