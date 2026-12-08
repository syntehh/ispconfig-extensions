<?php
/**
 * Unit tests of the catalog, the forwarding block and the compose files (no ISPConfig and no
 * Docker needed):  php tests/run_tests.php
 *
 * The installer copies the catalog next to the panel class and next to the server classes
 * (install/file.list); both load it from their own folder. The tests put the files side by
 * side into one temporary directory, so every class finds the catalog as it does on a server.
 */
error_reporting(E_ALL);

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().'/appinstaller-tests-'.getmypid();
function rm_tree($dir) {
	if(!is_dir($dir)) return;
	foreach(scandir($dir) as $f) {
		if($f == '.' || $f == '..') continue;
		is_dir("$dir/$f") ? rm_tree("$dir/$f") : unlink("$dir/$f");
	}
	rmdir($dir);
}
register_shutdown_function('rm_tree', $tmp);
mkdir("$tmp/apps", 0700, true);
copy("$root/lib/appinstaller_catalog.inc.php", "$tmp/appinstaller_catalog.inc.php");
copy("$root/interface/web/lib/appinstaller_panel.inc.php", "$tmp/appinstaller_panel.inc.php");
foreach(glob("$root/server/lib/*.inc.php") as $f) copy($f, "$tmp/".basename($f));
foreach(glob("$root/server/lib/apps/*.inc.php") as $f) copy($f, "$tmp/apps/".basename($f));

require "$tmp/appinstaller_panel.inc.php";
$C = 'appinstaller_catalog';
$P = 'appinstaller_panel';

/** what ISPConfig 3.3.3 refuses in the nginx directives of a website (security/nginx_directives.blacklist) */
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
function braces_balanced($conf) {
	return substr_count($conf, '{') === substr_count($conf, '}');
}

// ---------------------------------------------------------------- catalog: every entry is complete
$apps = $C::apps();
$cats = $C::categories();
ok(count($apps) >= 16, 'catalog has its apps');
$field_names = array('site_title', 'admin_user', 'admin_email', 'admin_password', 'language');
foreach($apps as $key => $a) {
	ok(preg_match('/^[a-z0-9_]{2,32}$/D', $key) === 1 && $a['key'] === $key, "$key: key");
	ok(trim($a['name']) !== '' && isset($cats[$a['category']]), "$key: name and category");
	ok(in_array($a['kind'], array('program', 'container', 'service'), true), "$key: kind");
	ok(trim($C::text($a, 'desc', 'de')) !== '' && trim($C::text($a, 'desc', 'en')) !== '', "$key: description in both languages");
	ok(!array_diff($a['fields'], $field_names), "$key: only known form fields");
	ok(preg_match('~^https://~', $a['homepage']) === 1, "$key: homepage is https");
	if($C::is_docker($a)) {
		ok(is_file("$root/server/lib/apps/$key.inc.php"), "$key: recipe file exists");
		ok(!empty($a['images']) && intval($a['memory_mb']) >= 64, "$key: images and memory limit");
	}
	foreach($a['versions'] as $v) ok(is_string($v) && preg_match('/^[0-9][0-9A-Za-z._-]{0,20}$/D', $v) === 1, "$key: version $v is an image tag");
	ok(count($a['versions']) === count(array_unique($a['versions'])), "$key: versions unique");
	foreach($a['proxy_locations'] as $path => $name) {
		ok(!empty($a['proxy']) && isset($a['extra_ports'][$name]), "$key: location $path names a port of the app");
	}
}
ok($C::get('odoo')['versions'][0] === '20.0', 'odoo: default version is the first one');
ok($C::get('gibtesnicht') === null || $C::get('gibtesnicht') === false, 'unknown app');

// ---------------------------------------------------------------- ports
$odoo = $C::get('odoo');
$vw = $C::get('vaultwarden');
$map = $C::port_map($odoo, 25000);
ok($map['web'][0] === 25000 && $map['websocket'][0] === 25001 && intval($map['websocket'][1]) === 8072, 'odoo: web on the base port, websocket on the next');
ok($C::port_count($odoo) === 2 && $C::port_count($vw) === 1, 'port count');
ok($C::proxy_locations($odoo, 25000) === array('/websocket' => 25001), 'odoo: /websocket goes to the second port');
ok($C::proxy_locations($vw, 25000) === array(), 'app with one port: no further locations');
$fake = array('proxy' => true, 'extra_ports' => array('ws' => 9000), 'proxy_locations' => array('/ok/sub' => 'ws', 'noslash' => 'ws', '/a b' => 'ws', '/a;b' => 'ws', "/a\n" => 'ws', '/x{' => 'ws', '/gone' => 'missing'));
ok($C::proxy_locations($fake, 100) === array('/ok/sub' => 101), 'locations: only plain paths with a known port name');
$fake['proxy'] = false;
ok($C::proxy_locations($fake, 100) === array(), 'locations: none without forwarding');
foreach($apps as $key => $a) {
	if(!$C::is_docker($a)) continue;
	$hosts = array();
	foreach($C::port_map($a, 30000) as $p) $hosts[] = $p[0];
	sort($hosts);
	ok($hosts === range(30000, 30000 + $C::port_count($a) - 1), "$key: ports are consecutive from the base port");
	// container and dbversions keep four ports per app free when they share a range
	ok($C::port_count($a) <= 4, "$key: at most four ports");
}

// ---------------------------------------------------------------- validation of the form
function errs($app, $p) { return appinstaller_catalog::validate_params($app, $p); }
$wp = $C::get('wordpress');
$good_wp = array('site_title' => 'Mein Blog', 'admin_user' => 'chef', 'admin_email' => 'a@example.org', 'language' => 'de', 'admin_password' => '');
ok(errs($wp, $good_wp) === array(), 'wordpress: valid input');
ok(in_array('err_site_title', errs($wp, array('site_title' => '  ') + $good_wp)), 'empty title');
foreach(array('a<b', 'a"b', 'a`b', 'a$b', 'a\\b', "a\nb", str_repeat('x', 101)) as $t) ok(in_array('err_site_title_chars', errs($wp, array('site_title' => $t) + $good_wp)), 'title rejected: '.json_encode($t));
ok(errs($wp, array('site_title' => 'Müller & Söhne GmbH') + $good_wp) === array(), 'title with umlauts and ampersand');
foreach(array('ab', '1abc', 'a b', 'a;b', str_repeat('a', 33), '') as $u) ok(in_array('err_admin_user', errs($wp, array('admin_user' => $u) + $good_wp)), 'user rejected: '.json_encode($u));
ok(errs($wp, array('admin_user' => 'admin') + $good_wp) === array(), 'wordpress: admin is allowed as user name');
ok(in_array('err_admin_user_reserved', errs($C::get('gitea'), array('site_title' => 'x', 'admin_user' => 'Admin', 'admin_email' => 'a@example.org'))), 'gitea: admin is reserved');
foreach(array('', 'a', 'a@', 'a b@example.org', str_repeat('a', 120).'@example.org') as $e) ok(in_array('err_admin_email', errs($wp, array('admin_email' => $e) + $good_wp)), 'e-mail rejected: '.json_encode(substr($e, 0, 20)));
ok(in_array('err_language', errs($wp, array('language' => 'fr') + $good_wp)), 'unknown language');
// passwords
$pw = function($p) use ($wp, $good_wp) { return errs($wp, array('admin_password' => $p) + $good_wp); };
ok($pw('') === array(), 'empty password = generated');
ok($pw('Abcdefgh1234') === array(), 'password with 12 characters');
ok(in_array('err_password_length', $pw('Abcdefgh123')) && in_array('err_password_length', $pw(str_repeat('Ab1', 22))), 'password length 12 to 64');
foreach(array("Abcdefgh1234'", 'Abcdefgh1234"', 'Abcdefgh1234`', 'Abcdefgh1234$', 'Abcdefgh1234\\', 'Abcdefgh 1234', 'Äbcdefgh12345') as $bad) ok(in_array('err_password_chars', $pw($bad)), 'password characters rejected: '.$bad);
ok(in_array('err_password_classes', $pw('abcdefgh1234')) && in_array('err_password_classes', $pw('ABCDEFGH1234')) && in_array('err_password_classes', $pw('Abcdefghijkl')), 'password needs lower, upper and digit');
// versions
$good_odoo = array('site_title' => 'X GmbH', 'admin_email' => 'a@example.org', 'language' => 'de', 'admin_password' => '');
foreach($odoo['versions'] as $v) ok(errs($odoo, array('version' => $v) + $good_odoo) === array(), "odoo: version $v accepted");
foreach(array('17.0', 'latest', '20.0 ', '20', '', 20.0) as $v) ok(in_array('err_version', errs($odoo, array('version' => $v) + $good_odoo)), 'odoo: version rejected: '.json_encode($v));
ok(in_array('err_version', errs($odoo, $good_odoo)), 'odoo: version missing');
ok(!in_array('err_version', errs($wp, $good_wp)), 'app without versions asks for none');

// ---------------------------------------------------------------- generated passwords and secrets
$all_ok = true; $special_ok = true;
for($i = 0; $i < 200; $i++) {
	$g = $C::generate_password();
	if(strlen($g) !== 20 || $pw($g) !== array()) $all_ok = false;
	$s = $C::generate_password(20, true);
	if(strlen($s) !== 20 || $pw($s) !== array() || !preg_match('/[^a-zA-Z0-9]/', $s)) $special_ok = false;
}
ok($all_ok, 'generated passwords pass the own rules');
ok($special_ok, 'generated passwords with special characters pass the own rules');
ok(preg_match('/^[0-9a-f]{48}$/', $C::generate_secret()) === 1 && preg_match('/^[0-9a-f]{32}$/', $C::generate_secret(32)) === 1, 'secrets are hex of the asked length');
ok($C::generate_secret() !== $C::generate_secret(), 'secrets differ');

// ---------------------------------------------------------------- install path
ok($C::normalize_path('') === '' && $C::normalize_path('/') === '' && $C::normalize_path(' / ') === '', 'path: web root');
ok($C::normalize_path('shop') === '/shop' && $C::normalize_path('/shop/') === '/shop' && $C::normalize_path('a/b/c') === '/a/b/c', 'path: up to three levels');
foreach(array('a/b/c/d', 'Shop', '../x', 'a/../b', 'a//b', '-a', 'a b', 'a;b', 'a.b', str_repeat('a', 65), 'error', 'stats/x', 'cgi-bin', 'phpmyadmin', 'webmail', 'well-known') as $bad) ok($C::normalize_path($bad) === false, 'path rejected: '.$bad);

// ---------------------------------------------------------------- nginx blocks of the programs
$n_nginx = 0;
foreach($apps as $key => $a) {
	foreach(array('' => 'web root', '/sub' => 'sub folder') as $path => $what) {
		$conf = $C::nginx_directives($a, $path);
		if($conf === '') continue;
		$n_nginx++;
		ok(blocked_directives($conf) === array(), "$key ($what): nothing ISPConfig 3.3.3 refuses (".implode(',', blocked_directives($conf)).')');
		ok(strpos($conf, '<tmpl') === false && strpos($conf, '{ERRORPAGES}') === false && strpos($conf, '{PATH}') === false, "$key ($what): no placeholder left");
		ok(braces_balanced($conf), "$key ($what): braces balanced");
		if(strpos($conf, 'fastcgi_pass') !== false) ok(strpos($conf, 'fastcgi_param SCRIPT_FILENAME') !== false, "$key ($what): PHP location sets SCRIPT_FILENAME");
	}
}
ok($n_nginx >= 8, 'nginx blocks found');
ok(blocked_directives("include /etc/nginx/x;\n  error_log /tmp/x;\naccess_log off;\naccess_log /tmp/y;\nfastcgi_temp_path /tmp;\n# include y;") === array('include', 'error_log', 'access_log', 'fastcgi_temp_path'), 'the check itself finds what is refused');
ok(blocked_directives($C::fastcgi_params('    ')) === array() && substr_count($C::fastcgi_params(), 'fastcgi_param ') >= 15, 'fastcgi parameters written out');
ok(blocked_directives($C::error_page_locations()) === array() && braces_balanced($C::error_page_locations()), 'error page locations');

// ---------------------------------------------------------------- forwarding block of the website
$d = $P::proxy_directives(25010);
ok(preg_match_all('/^location \^~ (\S+) \{$/m', $d, $m) === 1 && $m[1] === array('/'), 'forwarding: one location, for the whole website');
ok(substr_count($d, '##delete##') >= 3, 'forwarding: removes the template locations that would answer instead');
ok(strpos($d, 'proxy_pass http://127.0.0.1:25010;') !== false, 'forwarding: to the port on 127.0.0.1');
ok(blocked_directives($d) === array() && braces_balanced($d), 'forwarding: nothing ISPConfig 3.3.3 refuses');
foreach(array('proxy_set_header Host $host;', 'proxy_set_header X-Forwarded-Proto $scheme;', 'proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;', 'proxy_set_header Upgrade $http_upgrade;', 'proxy_http_version 1.1;') as $h) ok(strpos($d, $h) !== false, "forwarding: $h");
ok($P::has_root_location($d), 'forwarding: is itself a root location');
ok(strpos($P::proxy_directives('25010; evil'), 'evil') === false, 'forwarding: the port is an integer');
foreach($apps as $key => $a) {
	if(empty($a['proxy'])) continue;
	$da = $P::proxy_directives(25010, $a);
	if(empty($a['proxy_locations'])) ok($da === $d, "$key: the standard block");
	else ok($da !== $d && blocked_directives($da) === array() && braces_balanced($da), "$key: own block is valid");
}
$do = $P::proxy_directives(25010, $odoo);
ok(strpos($do, "location ^~ /websocket {\n    proxy_pass http://127.0.0.1:25011;") !== false && strpos($do, "location ^~ / {\n    proxy_pass http://127.0.0.1:25010;") !== false, 'odoo: /websocket to the second port, the rest to the first');
ok(strpos($do, 'location ^~ /websocket') < strpos($do, 'location ^~ / {'), 'odoo: /websocket stands before /');

// has_root_location: a second "location /" would make nginx refuse the vhost
foreach(array("location / {\n}", "  location / {", "location ^~ / {", "location\t/\t{", "x;\nlocation / { try_files \$uri =404; }") as $s) ok($P::has_root_location($s), 'root location found: '.json_encode($s));
foreach(array('', "location /api {", "location = / {", "location ~ / {", "# location / {", "location /shop/ {", "location ^~ /websocket {") as $s) ok(!$P::has_root_location($s), 'no root location: '.json_encode($s));

// block markers
$b7 = $P::block(7, "a;\nb;\n");
ok($b7 === "# appinstaller:begin 7\na;\nb;\n# appinstaller:end 7", 'block: markers with the id');
ok($P::strip_block($b7, 7) === '', 'block: removed completely');
$text = "own 1;\n".$b7."\nown 2;\n".$P::block(70, 'c;')."\nown 3;";
$s = $P::strip_block($text, 7);
ok(strpos($s, 'appinstaller:begin 7' . "\n") === false && strpos($s, 'a;') === false && strpos($s, 'appinstaller:begin 70') !== false && strpos($s, 'own 1;') !== false && strpos($s, 'own 2;') !== false && strpos($s, 'own 3;') !== false, 'block: only the block of this app goes, id 7 does not touch id 70');
ok($P::strip_block($s, 7) === $s, 'block: removing twice changes nothing');
ok($P::strip_block($text, 8) === $text, 'block: unknown id changes nothing');
ok($P::strip_block(str_replace("\n", "\r\n", $text), 7) === str_replace("\n", "\r\n", $s), 'block: Windows line ends');
ok($P::strip_block($P::block(7, 'x', ';'), 7, ';') === '' && $P::strip_block($P::block(7, 'x', ';'), 7, '#') !== '', 'block: comment sign of the config language');
ok($P::strip_block("own;\n".$P::block(7, $do), 7) === 'own;', 'block: the whole odoo block with both locations goes');

// ---------------------------------------------------------------- compose files of all container apps
require "$tmp/appinstaller_container.inc.php";
class fake_db { public $cpus = null; public function queryOneRecord() { return $this->cpus === null ? null : array('container_cpus' => $this->cpus); } }
$app = new stdClass();
$app->dbmaster = new fake_db();
$app->db = $app->dbmaster;

$pwent = posix_getpwnam('nobody');
$grent = posix_getgrgid($pwent['gid']);
$web = array('domain_id' => 5, 'domain' => 'app.example.org', 'ssl' => 'y', 'document_root' => '/var/www/clients/client1/web5', 'system_user' => 'nobody', 'system_group' => $grent['name'], 'web_folder' => '', 'type' => 'vhost', 'server_id' => 1);
function make($key, $params = array(), $port = 26000) {
	global $web, $tmp;
	require_once "$tmp/apps/$key.inc.php";
	$class = 'appinstaller_app_'.$key;
	$inst = array('id' => 990001, 'app_key' => $key, 'server_id' => 1, 'parent_domain_id' => 5, 'port' => $port, 'install_path' => '',
		'params' => json_encode($params + array('admin_email' => 'a@example.org', 'admin_user' => 'chef', 'site_title' => 'Test', 'language' => 'de', 'lang_ui' => 'de')),
		'credentials' => json_encode(array('admin_password' => 'Geheim-Pw12345x')), 'kind' => 'container', 'run_state' => 'running', 'created' => 1700000000);
	return new $class($inst, $web);
}
function prop($obj, $name) { $r = new ReflectionProperty('appinstaller_core', $name); $r->setAccessible(true); return $r->getValue($obj); }
function strings_of($v) { $out = array(); array_walk_recursive($v, function($x) use (&$out) { if(is_string($x)) $out[] = $x; }); return $out; }

// services that keep the user of their image (they cannot run with the UID of the website):
// a new entry here is a decision, not an oversight
$image_user_allowed = array('opensearch/opensearch');
$image_user_found = array();
$data_prefix = '/var/www/clients/client1/web5/private/apps/990001/';
$n_docker = 0;
foreach($apps as $key => $a) {
	if(!$C::is_docker($a)) continue;
	$n_docker++;
	$o = make($key);
	$c = $o->build_compose();
	ok($c['name'] === 'ispc-app990001' && $c['networks']['default']['name'] === 'ispc-app990001', "$key: project and network carry the id");
	$mem = 0; $host_ports = array(); $repos = array();
	foreach($c['services'] as $sname => $s) {
		$t = "$key/$sname";
		$mem += intval($s['mem_limit']);
		$repos[] = preg_replace('/[:@].*$/', '', $s['image']);
		ok($s['cap_drop'] === array('ALL') && $s['security_opt'] === array('no-new-privileges:true'), "$t: no capabilities, no new privileges");
		ok(!array_intersect(array_keys($s), array('privileged', 'cap_add', 'devices', 'network_mode', 'pid', 'ipc', 'userns_mode', 'extra_hosts')), "$t: no key that opens the host");
		ok(preg_match('/^[1-9][0-9]*m$/', $s['mem_limit']) === 1 && $s['memswap_limit'] === $s['mem_limit'] && $s['pids_limit'] > 0 && $s['cpus'] > 0, "$t: memory, swap, process and CPU limits");
		ok($s['restart'] === 'unless-stopped' && $s['logging']['options']['max-size'] === '10m', "$t: restart policy and log size");
		ok($s['labels']['ispconfig.appinstaller'] === '990001' && $s['container_name'] === "ispc-app990001-$sname", "$t: label and name carry the id");
		if(isset($s['user'])) ok($s['user'] === $pwent['uid'].':'.$pwent['gid'], "$t: runs as the user of the website");
		else $image_user_found[] = $t;
		foreach(isset($s['ports']) ? $s['ports'] : array() as $p) {
			ok(preg_match('/^127\.0\.0\.1:(\d+):\d+$/', $p, $m) === 1, "$t: port $p only on 127.0.0.1");
			if(isset($m[1])) $host_ports[] = intval($m[1]);
		}
		foreach(isset($s['volumes']) ? $s['volumes'] : array() as $v) {
			$src = explode(':', $v)[0];
			ok(strpos($src, $data_prefix) === 0 || (isset($c['volumes'][$src]) && strpos($c['volumes'][$src]['name'], 'ispc-app990001-') === 0), "$t: volume $src is the data folder of the app or a volume of the app");
			ok(strpos($v, 'docker.sock') === false && strpos($v, '..') === false, "$t: volume $v");
		}
		// compose replaces $VAR in every value: a single $ must not be left
		$left = false;
		foreach(strings_of(array_intersect_key($s, array_flip(array('command', 'entrypoint', 'environment', 'healthcheck')))) as $str) if(strpos(str_replace('$$', '', $str), '$') !== false) $left = true;
		ok(!$left, "$t: every \$ is escaped for compose");
		// command lines are visible to every user of the host
		$secrets = array_filter(array_merge(array_values((array)(isset(prop($o, 'state')['secrets']) ? prop($o, 'state')['secrets'] : array())), array('Geheim-Pw12345x')), function($x) { return strlen($x) >= 8; });
		$cmdline = implode("\n", strings_of(array_intersect_key($s, array_flip(array('command', 'entrypoint')))));
		$leak = false;
		foreach($secrets as $sec) if(strpos($cmdline, $sec) !== false) $leak = true;
		ok(!$leak, "$t: no secret on a command line");
	}
	sort($host_ports);
	$expected = array(); foreach($C::port_map($a, 26000) as $p) $expected[] = $p[0];
	sort($expected);
	ok($host_ports === $expected, "$key: publishes exactly the ports of the catalog");
	ok($mem === intval($a['memory_mb']), "$key: memory of the services ($mem MB) equals the limit in the catalog (".$a['memory_mb'].' MB)');
	$cat_repos = array_map(function($i) { return preg_replace('/[:@].*$/', '', $i); }, $a['images']);
	sort($repos); sort($cat_repos);
	ok(array_values(array_unique($repos)) === array_values(array_unique($cat_repos)), "$key: images of the catalog are the images of the compose file");
}
ok($n_docker >= 8, 'all container apps built');
sort($image_user_found);
ok($image_user_found === $image_user_allowed, 'services with the user of their image: '.implode(', ', $image_user_found));

// CPU limit of the server settings
$app->dbmaster->cpus = '1.5';
$c = make('vaultwarden')->build_compose();
ok(reset($c['services'])['cpus'] === 1.5, 'CPU limit from the server settings');
$app->dbmaster->cpus = null;
ok(appinstaller_container::esc('a$b$$c') === 'a$$b$$$$c', 'esc doubles every $');

// ---------------------------------------------------------------- odoo
foreach(array('20.0', '19.0', '18.0') as $v) {
	$c = make('odoo', array('version' => $v))->build_compose();
	ok($c['services']['odoo']['image'] === "odoo:$v", "odoo: image of version $v");
}
foreach(array('latest', '', '20', '20.0; rm', null) as $v) {
	$c = make('odoo', $v === null ? array() : array('version' => $v))->build_compose();
	ok($c['services']['odoo']['image'] === 'odoo:20.0', 'odoo: no valid version stored -> default, never another tag: '.json_encode($v));
}
$o = make('odoo', array('version' => '20.0'));
$r = new ReflectionProperty('appinstaller_core', 'state'); $r->setAccessible(true);
$r->setValue($o, array('odoo_version' => '18.0'));
ok($o->version() === '18.0', 'odoo: the version of the first installation wins over the form value');
$o = make('odoo', array('version' => '19.0'));
$c = $o->build_compose();
$od = $c['services']['odoo']; $db = $c['services']['db'];
$sec = prop($o, 'state')['secrets'];
ok($od['ports'] === array('127.0.0.1:26000:8069', '127.0.0.1:26001:8072') && !isset($db['ports']), 'odoo: web and websocket published, the database not');
ok($db['environment']['POSTGRES_USER'] === 'postgres' && $db['environment']['POSTGRES_PASSWORD'] === $sec['pg_password'], 'odoo: database superuser is not the role of odoo');
ok($sec['pg_password'] !== $sec['db_password'] && !in_array($sec['pg_password'], $od['environment'], true), 'odoo: the odoo container does not know the superuser password');
ok($od['environment']['ODOO_DB_PASSWORD'] === $sec['db_password'] && $od['environment']['ODOO_MASTER_PASSWORD'] === $sec['master_password'] && strlen($sec['master_password']) >= 40, 'odoo: role and master password come from the environment');
$script = str_replace('$$', '$', $od['entrypoint'][2]);
foreach(array('list_db = False', 'db_user = odoo', 'db_name = odoo', 'proxy_mode = True', 'http_interface = 0.0.0.0', 'workers = 2', 'admin_passwd = $ODOO_MASTER_PASSWORD', 'db_password = $ODOO_DB_PASSWORD', 'umask 077', 'exec "$@"') as $line) ok(strpos($script, $line) !== false, "odoo: start script has \"$line\"");
ok(strpos($script, 'dbfilter') === false, 'odoo: no dbfilter (with it odoo asks the server for its databases)');
ok($od['command'] === array('odoo') && $od['depends_on']['db']['condition'] === 'service_healthy', 'odoo: starts the server after the database is healthy');
ok($o->health_path() === '/web/health' && $o->odoo_lang() === 'de_DE' && make('odoo', array('language' => 'en'))->odoo_lang() === 'en_US', 'odoo: health path and language');
ok(strpos(appinstaller_app_odoo::ADMIN_SCRIPT, "b64decode('B64')") !== false && strpos(appinstaller_app_odoo::ADMIN_SCRIPT, 'env.cr.commit()') !== false, 'odoo: administrator script takes its values base64 encoded and commits');
ok(strpos($o->hint(), 'private/apps/990001/addons') !== false, 'odoo: hint names the addons folder of this app');

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
