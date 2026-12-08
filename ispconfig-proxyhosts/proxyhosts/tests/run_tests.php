<?php
/**
 * Unit tests of the shared library (no ISPConfig needed):  php tests/run_tests.php
 */
require __DIR__.'/../lib/proxyhosts_conf.inc.php';

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}
function has_err($errors, $key) {
	foreach($errors as $e) if($e[0] === $key) return true;
	return false;
}
$C = 'proxyhosts_conf';

// ---- domains
ok($C::normalize_domain('Example.DE') === 'example.de', 'domain lower');
ok($C::normalize_domain('xn--mller-kva.de') === 'xn--mller-kva.de', 'punycode');
ok($C::normalize_domain('*.example.de') === false, 'wildcard not allowed by default');
ok($C::normalize_domain('*.example.de', true) === '*.example.de', 'wildcard allowed');
ok($C::normalize_domain('192.168.1.1') === false, 'ip is no domain');
ok($C::normalize_domain('localhost') === false, 'single label');
ok($C::normalize_domain('-a.de') === false, 'leading hyphen');
ok($C::normalize_domain('a..de') === false, 'empty label');
ok($C::normalize_domain("a.de\n") === 'a.de', 'trim');
ok($C::normalize_domain("a.de;x") === false, 'semicolon');
ok($C::normalize_domain(str_repeat('a', 64).'.de') === false, 'label too long');

$s = $C::split_domains(array('example.de', 'www.example.de', 'shop.example.de'));
ok($s['domain'] === 'example.de' && $s['subdomain'] === 'www' && $s['aliases'] === array('shop.example.de') && !$s['errors'], 'split www');
$s = $C::split_domains(array('www.example.de', 'example.de'));
ok($s['domain'] === 'example.de' && $s['subdomain'] === 'www' && !$s['aliases'], 'split www first');
$s = $C::split_domains(array('example.de', '*.example.de', 'a.example.de', 'other.de'));
ok($s['domain'] === 'example.de' && $s['subdomain'] === '*' && $s['aliases'] === array('other.de'), 'split wildcard covers one level');
$s = $C::split_domains(array('*.example.de'));
ok($s['domain'] === 'example.de' && $s['subdomain'] === '*', 'split only wildcard');
$s = $C::split_domains(array('example.de', '*.other.de'));
ok(has_err($s['errors'], 'err_wildcard_alias'), 'wildcard alias rejected');
$s = $C::split_domains(array());
ok(has_err($s['errors'], 'err_domain_missing'), 'no domain');
$s = $C::split_domains(array('ex ample.de'));
ok(has_err($s['errors'], 'err_domain'), 'bad domain');
ok($C::join_domains('example.de', 'www', array('a.de')) === array('example.de', 'www.example.de', 'a.de'), 'join');

// ---- hosts, ports, paths
ok($C::normalize_host('[::1]') === '::1', 'ipv6 brackets');
ok($C::normalize_host('192.168.1.5') === '192.168.1.5', 'ipv4');
ok($C::normalize_host('odoo_app') === 'odoo_app', 'underscore host');
ok($C::normalize_host('a b') === false, 'space host');
ok($C::normalize_host('a;b') === false, 'semicolon host');
ok($C::normalize_host('host/x') === false, 'slash host');
ok($C::normalize_host('fe80::1%eth0') === false, 'zone id');
ok($C::url_host('::1') === '[::1]', 'url host v6');
foreach(array('127.1', '0177.0.0.1', '0x7f000001', '2130706433', '1.2.3') as $h) ok($C::normalize_host($h) === false, "numeric host form $h");
ok($C::normalize_host('1.example') === '1.example' && $C::normalize_host('host1') === 'host1', 'host with digits ok');
ok($C::valid_port('8080') === 8080 && $C::valid_port(0) === false && $C::valid_port('65536') === false && $C::valid_port('80a') === false, 'ports');
ok($C::normalize_path('/api/') === '/api/', 'path');
ok($C::normalize_path('api') === false, 'path relative');
ok($C::normalize_path('/a b') === false, 'path space');
ok($C::normalize_path('/a/../b') === false, 'path dotdot');
ok($C::normalize_path('/a;b') === false, 'path semicolon');
ok($C::normalize_path('/a{b}') === false, 'path brace');
ok($C::normalize_path('/a%2') === false, 'path bad percent');
ok($C::normalize_path('/a%20b') === '/a%20b', 'path percent');
ok($C::is_reserved_path('/.well-known/acme-challenge/x'), 'reserved acme');
ok($C::is_reserved_path('/stats/'), 'reserved stats');
ok($C::is_reserved_path('/stats'), 'reserved stats no slash');
ok(!$C::is_reserved_path('/statistics'), 'not reserved statistics');
ok(!$C::is_reserved_path('/.well-known/'), 'well-known prefix ok');
ok($C::normalize_cidr('10.0.0.0/8') === '10.0.0.0/8' && $C::normalize_cidr('10.0.0.0/33') === false && $C::normalize_cidr('2001:db8::/32') === '2001:db8::/32' && $C::normalize_cidr('all') === false, 'cidr');

// ---- address classification
foreach(array('10.1.2.3', '127.0.0.1', '169.254.1.1', '172.16.5.5', '192.168.0.1', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', 'fc00::1', 'fe80::1', '::ffff:10.0.0.1', '::ffff:8.8.8.8', '64:ff9b::a00:1', '2002:a00:1::1', '2001:db8::1', '2001::1') as $ip) {
	ok(!$C::ip_is_public($ip), "not public $ip");
}
foreach(array('8.8.8.8', '1.1.1.1', '2a00:1450:4001::1', '64:ff9b::808:808', '2002:808:808::1') as $ip) {
	ok($C::ip_is_public($ip), "public $ip");
}
ok($C::ip_in_cidr('192.168.10.5', '192.168.10.0/24') && !$C::ip_in_cidr('192.168.11.5', '192.168.10.0/24'), 'in cidr v4');
ok($C::ip_in_cidr('2001:db8::5', '2001:db8::/32') && !$C::ip_in_cidr('10.0.0.1', '2001:db8::/32'), 'in cidr v6/mixed');

// ---- allow list and policy
$err = array();
$al = $C::parse_allowlist("192.168.10.0/24\n10.0.0.5:8000-8099 # comment\napp.lan:443\n[fd00::/8]:80\nbogus line\n10.0.0.1:99999", $err);
ok(count($al) === 4 && count($err) === 2, 'allowlist parse');
$resolver = function($h) {
	$map = array('public.test' => array('93.184.216.34'), 'mixed.test' => array('93.184.216.34', '10.0.0.9'), 'lan.test' => array('192.168.10.7'), 'localhost' => array('127.0.0.1'));
	return isset($map[$h]) ? $map[$h] : (proxyhosts_conf::is_ip($h) ? array($h) : array());
};
$pol = array('allowlist' => $al, 'owned_local_ports' => array(20001), 'resolver' => $resolver);
ok($C::check_target_policy('93.184.216.34', 443, $pol)[0], 'policy public ip');
ok($C::check_target_policy('public.test', 443, $pol)[1] === 'target_name_not_allowed', 'policy public name needs allow list (rebinding)');
ok(!$C::check_target_policy('mixed.test', 443, $pol)[0], 'policy mixed name -> no');
ok(!$C::check_target_policy('lan.test', 8080, $pol)[0], 'policy name in allowed net still needs literal entry');
ok($C::check_target_policy('192.168.10.200', 1, $pol)[0], 'policy allowlist net ip');
ok(!$C::check_target_policy('192.168.11.1', 80, $pol)[0], 'policy other lan no');
ok($C::check_target_policy('10.0.0.5', 8050, $pol)[0] && !$C::check_target_policy('10.0.0.5', 8100, $pol)[0], 'policy port range');
ok($C::check_target_policy('app.lan', 443, $pol)[0] && !$C::check_target_policy('app.lan', 80, $pol)[0], 'policy literal host');
ok($C::check_target_policy('127.0.0.1', 20001, $pol)[0] && !$C::check_target_policy('127.0.0.1', 20002, $pol)[0], 'policy own container port');
ok(!$C::check_target_policy('localhost', 20001, $pol)[0], 'policy localhost name -> use 127.0.0.1');
ok(!$C::check_target_policy('nx.test', 80, $pol)[0], 'policy unknown name');

// ---- validation
$hash = function($pw) { return '$2y$10$'.str_repeat('A', 53); };
$base = array('forward_scheme' => 'http', 'forward_host' => '10.0.0.5', 'forward_port' => '8050', 'websockets' => 'y', 'max_body_mb' => '100');
list($c, $e) = $C::validate_settings($base, 'host', array('is_admin' => false, 'policy' => $pol, 'hash_password' => $hash));
ok(!$e && $c['forward_port'] === 8050 && $c['websockets'] === 'y' && $c['max_body_mb'] === 100, 'valid host');
list($c, $e) = $C::validate_settings(array_merge($base, array('forward_host' => '192.168.99.1')), 'host', array('is_admin' => false, 'policy' => $pol));
ok(has_err($e, 'err_target_not_allowed'), 'client internal target rejected');
list($c, $e) = $C::validate_settings(array_merge($base, array('forward_host' => '192.168.99.1')), 'host', array('is_admin' => true, 'policy' => $pol));
ok(!$e, 'admin internal target ok');
list($c, $e) = $C::validate_settings(array_merge($base, array('advanced' => 'add_header X-A 1;')), 'host', array('is_admin' => false, 'policy' => $pol));
ok(has_err($e, 'err_advanced_admin_only'), 'client advanced rejected');
list($c, $e) = $C::validate_settings(array_merge($base, array('advanced' => "location /x { return 200; ")), 'host', array('is_admin' => true, 'policy' => $pol));
ok(has_err($e, 'err_advanced_braces'), 'advanced braces');
list($c, $e) = $C::validate_settings(array_merge($base, array('advanced' => "add_header X-Test \"a}b\";")), 'host', array('is_admin' => true, 'policy' => $pol));
ok(!$e, 'advanced brace in quotes ok');
list($c, $e) = $C::validate_settings(array_merge($base, array('max_body_mb' => '1e3')), 'host', array('is_admin' => true));
ok(has_err($e, 'err_max_body'), 'max body');
list($c, $e) = $C::validate_settings(array_merge($base, array('forward_host' => "1.2.3.4;\nlocation")), 'host', array('is_admin' => true));
ok(has_err($e, 'err_forward_host'), 'injection host');
list($c, $e) = $C::validate_settings(array_merge($base, array('auth_realm' => 'a"b')), 'host', array('is_admin' => true));
ok(has_err($e, 'err_auth_realm'), 'realm quote');
// users
list($c, $e) = $C::validate_settings(array_merge($base, array('auth_users' => array(array('user' => 'alice', 'password' => 'secret123')))), 'host', array('is_admin' => true, 'hash_password' => $hash));
ok(!$e && $c['auth_users'][0]['user'] === 'alice' && $C::valid_hash($c['auth_users'][0]['hash']), 'user hashed');
list($c, $e) = $C::validate_settings(array_merge($base, array('auth_users' => array(array('user' => 'alice', 'password' => '')))), 'host', array('is_admin' => true, 'existing_users' => array('alice' => '$2y$10$'.str_repeat('B', 53))));
ok(!$e && strpos($c['auth_users'][0]['hash'], 'BBB') !== false, 'user keeps hash');
list($c, $e) = $C::validate_settings(array_merge($base, array('auth_users' => array(array('user' => 'bob', 'password' => '')))), 'host', array('is_admin' => true));
ok(has_err($e, 'err_password_missing'), 'new user needs password');
list($c, $e) = $C::validate_settings(array_merge($base, array('auth_users' => array(array('user' => 'a:b', 'password' => 'secret123')))), 'host', array('is_admin' => true, 'hash_password' => $hash));
ok(has_err($e, 'err_username'), 'user colon');
list($c, $e) = $C::validate_settings(array_merge($base, array('auth_users' => array(array('user' => 'a', 'password' => 'short')))), 'host', array('is_admin' => true, 'hash_password' => $hash));
ok(has_err($e, 'err_password_length'), 'short password');
list($c, $e) = $C::validate_settings(array_merge($base, array('auth_users' => array(array('user' => 'x', 'hash' => "plain\nroot:x")))), 'host', array('is_admin' => true));
ok(has_err($e, 'err_password_missing'), 'forged hash rejected');
// rules
list($c, $e) = $C::validate_settings(array_merge($base, array('access_rules' => array(array('action' => 'allow', 'addr' => '192.168.0.0/16'), array('action' => 'deny', 'addr' => 'x')))), 'host', array('is_admin' => true));
ok(has_err($e, 'err_rule_addr'), 'bad rule');
list($c, $e) = $C::validate_settings(array_merge($base, array('access_default' => 'deny')), 'host', array('is_admin' => true));
ok(has_err($e, 'err_deny_all_nothing_allowed'), 'deny all without rules');
// locations
list($c, $e) = $C::validate_settings(array_merge($base, array('locations' => array(array('path' => '/api/', 'scheme' => 'http', 'host' => '10.0.0.5', 'port' => 8051, 'target_path' => '/v1/', 'websockets' => 'n')))), 'host', array('is_admin' => false, 'policy' => $pol));
ok(!$e && $c['locations'][0]['target_path'] === '/v1/', 'location ok');
list($c, $e) = $C::validate_settings(array('locations' => array(array('path' => '/', 'host' => '10.0.0.5', 'port' => 1))), 'site', array('is_admin' => true));
ok(has_err($e, 'err_location_root_site'), 'site root rejected');
list($c, $e) = $C::validate_settings(array('locations' => array(array('path' => '/stats/', 'host' => '10.0.0.5', 'port' => 1))), 'site', array('is_admin' => true));
ok(has_err($e, 'err_location_reserved'), 'reserved path');
list($c, $e) = $C::validate_settings(array('locations' => array(array('path' => '/a/', 'host' => '10.0.0.5', 'port' => 1), array('path' => '/a/', 'host' => '10.0.0.5', 'port' => 2))), 'site', array('is_admin' => true));
ok(has_err($e, 'err_location_duplicate'), 'duplicate path');
list($c, $e) = $C::validate_settings(array('locations' => array(array('path' => '/a/', 'host' => '', 'port' => ''))), 'site', array('is_admin' => true));
ok(has_err($e, 'err_location_target'), 'location target missing');
list($c, $e) = $C::validate_settings(array('locations' => array(array('path' => '', 'host' => ''))), 'site', array('is_admin' => true));
ok(!$e && !$c['locations'], 'empty row ignored');
list($c, $e) = $C::validate_settings(array('locations' => array(array('path' => '/a/', 'host' => '192.168.99.1', 'port' => 80))), 'site', array('is_admin' => false, 'policy' => $pol));
ok(has_err($e, 'err_target_not_allowed'), 'site location policy');

// ---- generation
$s = array_merge($base, array('forward_host' => '10.0.0.5', 'forward_port' => 8050, 'cache_assets' => 'y', 'block_exploits' => 'y', 'hsts' => 'y', 'hsts_subdomains' => 'y',
	'auth_users' => array(array('user' => 'alice', 'hash' => '$2y$10$'.str_repeat('A', 53))), 'auth_realm' => 'Intern', 'pass_auth' => 'n',
	'access_rules' => array(array('action' => 'allow', 'addr' => '192.168.0.0/16')), 'access_default' => 'deny', 'satisfy' => 'any',
	'locations' => array(array('path' => '/api/', 'scheme' => 'https', 'host' => '::1', 'port' => 9443, 'target_path' => '', 'websockets' => 'y')),
	'advanced' => 'add_header X-Admin 1;'));
list($clean, $e) = $C::validate_settings($s, 'host', array('is_admin' => true));
ok(!$e, 'gen validate');
$d = $C::host_directives($clean, 42, true);
ok(strpos($d, "location = /favicon.ico { ##delete##\n}") !== false, 'gen delete favicon');
ok(strpos($d, "location ^~ / {") !== false && strpos($d, 'proxy_pass http://10.0.0.5:8050;') !== false, 'gen main');
ok(strpos($d, 'satisfy any;') !== false && strpos($d, 'allow 192.168.0.0/16;') !== false && strpos($d, 'deny all;') !== false, 'gen access');
ok(strpos($d, 'auth_basic_user_file /etc/nginx/ispconfig-proxyhosts/htpasswd/42;') !== false && strpos($d, 'proxy_set_header Authorization "";') !== false, 'gen auth');
ok(strpos($d, 'Strict-Transport-Security "max-age=63072000; includeSubDomains" always;') !== false, 'gen hsts');
ok(strpos($d, 'proxy_cache proxyhosts_assets;') !== false, 'gen cache');
ok(strpos($d, 'include /etc/nginx/ispconfig-proxyhosts/block-exploits.conf;') !== false, 'gen exploits');
ok(strpos($d, 'location ^~ /api/ {') !== false && strpos($d, 'proxy_pass https://[::1]:9443;') !== false && strpos($d, 'proxy_ssl_server_name on;') !== false, 'gen location v6 https');
ok(strpos($d, 'Connection $proxyhosts_connection_upgrade') !== false, 'gen ws');
ok(strpos($d, '    add_header X-Admin 1;') !== false, 'gen advanced inside');
ok($C::braces_balanced($d), 'gen braces balanced');
// admin redefines single-value directives -> generated ones are left out (nginx would refuse duplicates)
$adv = array_merge($clean, array('advanced' => "proxy_read_timeout 7200s;\nproxy_set_header Host \$http_host;\nadd_header Strict-Transport-Security \"max-age=1\" always;\nlocation /inner {\n    proxy_read_timeout 5s;\n}"));
$d3 = $C::host_directives($adv, 42, true);
$main3 = substr($d3, strpos($d3, 'location ^~ / {'), strpos($d3, 'location ^~ /api/') - strpos($d3, 'location ^~ / {'));
ok(substr_count($main3, 'proxy_read_timeout 3600s;') === 0 && substr_count($main3, 'proxy_read_timeout 7200s;') === 1, 'advanced overrides read timeout');
ok(strpos($main3, 'proxy_set_header Host $host;') === false && strpos($main3, 'proxy_set_header X-Real-IP') !== false, 'advanced overrides Host header only');
$outer3 = substr($main3, 0, strpos($main3, 'location ~*'));
ok(substr_count($outer3, 'Strict-Transport-Security') === 0 && strpos($main3, 'max-age=1') !== false, 'advanced overrides hsts');
ok(strpos($d3, 'location ^~ /api/ {') !== false && strpos(substr($d3, strpos($d3, 'location ^~ /api/')), 'proxy_read_timeout 3600s;') !== false, 'locations keep their own timeouts');
$ov = $C::advanced_overrides("location /x {\n  proxy_send_timeout 1s;\n}\n# proxy_http_version 1.0;");
ok(!isset($ov['directives']['proxy_send_timeout']) && !isset($ov['directives']['proxy_http_version']), 'nested and commented directives ignored');
$d2 = $C::host_directives($clean, 42, false);
ok(strpos($d2, 'Strict-Transport-Security') === false, 'no hsts without ssl');
$inc = $C::site_include(array('locations' => $clean['locations']), 7);
ok(strpos($inc, 'location ^~ /api/ {') !== false && $C::braces_balanced($inc), 'site include');
ok($C::htpasswd_content(array(array('user' => 'alice', 'hash' => '$2y$10$'.str_repeat('A', 53)), array('user' => "evil\n", 'hash' => 'x'))) === 'alice:$2y$10$'.str_repeat('A', 53)."\n", 'htpasswd filters');
ok($C::folder_snippets_set("abc:5\n.proxyhosts:3", 9, true) === "abc:5\n.proxyhosts:9", 'folder set replace');
ok($C::folder_snippets_set("abc:5\n.proxyhosts:3", 9, false) === "abc:5", 'folder remove');
ok($C::folder_snippets_set("", 9, true) === ".proxyhosts:9", 'folder add');
ok($C::snippet_content(42) === 'include '.$C::ETC_DIR.'/sites/42[.]conf;', 'snippet includes the file of the website by id');
ok(strpos($C::snippet_content(42), '<tmpl') === false, 'snippet without template tags (ISPConfig 3.3.3 writes snippets as text)');
ok($C::snippet_content('7; evil') === 'include '.$C::ETC_DIR.'/sites/7[.]conf;', 'snippet id is an integer');
ok($C::snippet_name(42) === $C::SNIPPET_NAME.' #42', 'snippet name per website');

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
