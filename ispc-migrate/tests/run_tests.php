<?php
/**
 * Unit tests of the adapters (no ISPConfig, no source server needed):  php tests/run_tests.php
 *
 * The migration itself needs two servers and is tested end to end. What can be checked here is
 * what the adapters hand to ISPConfig: nginx rules, PHP settings, web folder, snippet names.
 */
error_reporting(E_ALL);
$root = dirname(__DIR__);
require "$root/lib/Util.php";
require "$root/lib/Adapter.php";
foreach(glob("$root/adapters/*.php") as $f) require $f;

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}
/** what ISPConfig 3.3.3 refuses in the nginx directives of a website (panel and remote API) */
function blocked_directives($conf) {
	$found = array();
	foreach(preg_split('/\R/', (string)$conf) as $line) {
		$l = trim($line);
		if($l === '' || $l[0] == '#') continue;
		if(preg_match('/^(include|error_log|load_module|[a-z_]+_temp_path)\b/', $l, $m)) $found[] = $m[1];
		elseif(preg_match('/^access_log\s+(\S+)/', $l, $m) && rtrim($m[1], ';') !== 'off') $found[] = 'access_log';
	}
	return $found;
}
function call_static($class, $method, array $args) {
	$m = new ReflectionMethod($class, $method);
	$m->setAccessible(true);
	return $m->invokeArgs(null, $args);
}

$opt = array('skip-previews' => false, 'map-domain' => array(), 'web-folder' => 'htdocs', 'db-host' => '', 'db-name' => '', 'db-user' => '', 'db-pass' => '');
$adapters = array(
	'generic' => array(new GenericAdapter($opt), array()),
	'shopware' => array(new ShopwareAdapter($opt), array('app_env' => 'prod', 'channels_open' => array(), 'compiled_env' => false, 'db' => array(), 'env' => array(), 'env_contents' => '', 'old_host' => 'alt.example.org', 'redis_keys' => array(), 'redis_yaml' => false)),
	'nextcloud' => array(new NextcloudAdapter($opt), array('webroot' => '', 'datadir' => '/var/www/nc/data', 'data_inside' => true, 'dbtype' => 'mysql', 'uses_redis' => false, 'config_files' => array(), 'extra_configs' => array(), 'tableprefix' => 'oc_', 'sqlite_name' => '')),
);
foreach($adapters as $name => $x) {
	list($a, $info) = $x;
	ok($a->name() === $name, "$name: name");
	$conf = $a->nginxDirectives($info);
	ok(blocked_directives($conf) === array(), "$name: nginx rules without anything ISPConfig 3.3.3 refuses (".implode(',', blocked_directives($conf)).')');
	ok(substr_count($conf, '{') === substr_count($conf, '}') && strpos($conf, '<tmpl') === false, "$name: braces balanced, no template tags");
	foreach(preg_split('/\R/', trim($a->phpIni($info))) as $line) {
		if(trim($line) === '' || $line[0] == ';') continue;
		ok(preg_match('/^[a-z_.0-9]+\s*=\s*\S.*$/D', $line) === 1, "$name: php.ini line \"$line\"");
	}
	ok(strpos($a->webFolder($info), '..') === false && strpos($a->webFolder($info), '/') !== 0, "$name: web folder is relative");
	foreach($a->excludes($info) as $ex) ok(is_string($ex) && $ex !== '' && strpos($ex, '..') === false, "$name: exclude \"$ex\"");
}
list($sw, $sw_info) = $adapters['shopware'];
list($nc, $nc_info) = $adapters['nextcloud'];
list($ge, $ge_info) = $adapters['generic'];
ok($ge->webFolder($ge_info) === 'htdocs' && $ge->nginxDirectives($ge_info) === '' && $ge->webpresetKey($ge_info) === '', 'generic: web folder from the option, no rules, no snippet');
ok($sw->webFolder($sw_info) === 'public' && $sw->webpresetKey($sw_info) === 'shopware6' && $sw->webpresetSetsWebFolder($sw_info) === true, 'shopware: public/, snippet shopware6 sets the document root itself');
ok(strpos($sw->nginxDirectives($sw_info), 'try_files $uri /index.php$is_args$args;') !== false, 'shopware: front controller');
ok($nc->webpresetKey($nc_info) === 'nextcloud' && $nc->webpresetSetsWebFolder($nc_info) === false && $nc->errorDocs($nc_info) === false, 'nextcloud: snippet nextcloud, web folder stays, no error pages of ISPConfig');
$ncc = $nc->nginxDirectives($nc_info);
ok(preg_match('/location ~ \\\\\.mjs\$ \{/', $ncc) === 1 && strpos($ncc, 'text/javascript mjs') !== false, 'nextcloud: .mjs gets its type without include mime.types');
ok(strpos($ncc, 'fastcgi_param SCRIPT_FILENAME') !== false && strpos($ncc, 'fastcgi_params;') === false, 'nextcloud: FastCGI parameters written out');
ok(preg_match('~location \~ \^/\(\?:[a-z0-9|]*\bdata\b[a-z0-9|]*\)~', $ncc) === 1, 'nextcloud: the data folder is not served');
ok(preg_match('/memory_limit\s*=\s*(\d+)M/', $nc->phpIni($nc_info), $m) === 1 && intval($m[1]) >= 512, 'nextcloud: memory limit of at least 512M');

// ---- helpers
$fp = call_static('Adapter', 'fastcgiParams', array('    '));
ok(substr_count($fp, 'fastcgi_param ') >= 15 && blocked_directives($fp) === array() && strpos($fp, '    fastcgi_param ') === 0, 'FastCGI parameters: complete, indented, no include');
$db = call_static('Adapter', 'parseDbUrl', array('mysql://sh%40p:p%3Ass%2Fw@db.example.org:3307/shop%2Ddb?charset=utf8mb4'));
ok($db === array('host' => 'db.example.org', 'port' => 3307, 'name' => 'shop-db', 'user' => 'sh@p', 'pass' => 'p:ss/w'), 'DATABASE_URL: parts decoded');
ok(call_static('Adapter', 'parseDbUrl', array('mysql://u:p@localhost/db'))['port'] === 3306, 'DATABASE_URL: default port');
ok(call_static('Adapter', 'parseDbUrl', array('not a url')) === null && call_static('Adapter', 'parseDbUrl', array('')) === null, 'DATABASE_URL: no host -> nothing');
ok(Shell::q("a'b; rm -rf / \$(id) `id`") === "'a'\\''b; rm -rf / \$(id) `id`'" && Shell::q('') === "''", 'shell arguments are quoted as one word');

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
