<?php
/**
 * Unit tests of the shared library (no ISPConfig needed):  php tests/run_tests.php
 *
 * The library decides which names go into a certificate and which domains the CA may sign.
 */
error_reporting(E_ALL);
require dirname(__DIR__).'/lib/localca_lib.inc.php';

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}
$L = 'localca_lib';

// ---- names
ok($L::ascii(' Example.DE. ') === 'example.de', 'name: lower case, trimmed, no final dot');
if(function_exists('idn_to_ascii')) ok($L::ascii('müller.de') === 'xn--mller-kva.de', 'name: umlaut domain as punycode');
foreach(array('example.de', 'a.b.c.example.de', 'xn--mller-kva.de', 'lan', 'a-b.de', '1.example.de') as $n) ok($L::valid_dns_name($n), "name ok: $n");
foreach(array('', '-a.de', 'a-.de', 'a..de', '.de', 'a_b.de', 'a b.de', 'a;b.de', 'Example.de', '*.example.de', 'a/b.de', str_repeat('a', 64).'.de', str_repeat('a.', 127).'de') as $n) ok(!$L::valid_dns_name($n), 'name rejected: '.json_encode(substr($n, 0, 24)));
ok($L::valid_dns_name('*.example.de', true) && !$L::valid_dns_name('*.*.example.de', true) && !$L::valid_dns_name('a.*.example.de', true), 'wildcard only as the first label and only where asked');

// ---- allowed domains of the CA (name constraints)
$inv = array();
ok($L::parse_constraints("firma.test, LAN;\n *.intern.example.de  firma.test", $inv) === array('firma.test', 'intern.example.de', 'lan') && $inv === array(), 'constraints: separators, wildcard prefix, duplicates, sorted');
$inv = array();
ok($L::parse_constraints('ok.de bad_name.de -x.de a..de', $inv) === array('ok.de') && $inv === array('bad_name.de', '-x.de', 'a..de'), 'constraints: invalid entries are reported, not kept');
ok($L::parse_constraints('') === array() && $L::parse_constraints(" ,; \n") === array(), 'constraints: empty');
ok($L::constraints_of(array('constraints' => '["a.de","lan"]')) === array('a.de', 'lan') && $L::constraints_of(null) === array() && $L::constraints_of(array('constraints' => 'broken')) === array(), 'constraints of a CA record');
$c = array('firma.test', 'lan');
foreach(array('firma.test', 'shop.firma.test', 'a.b.firma.test', '*.firma.test', '*.shop.firma.test', 'nas.lan', 'lan') as $n) ok($L::name_allowed($n, $c), "allowed: $n");
foreach(array('example.org', 'evilfirma.test', 'firma.test.evil.org', 'firma.testx', 'xlan', 'google.com', '*.test', 'test', 'rma.test') as $n) ok(!$L::name_allowed($n, $c), "not allowed: $n");
ok($L::name_allowed('anything.example', array()), 'no constraints: every name');

// ---- names of a website
class fake_db { public $rows = array(); public function queryAllRecords() { return $this->rows; } }
$db = new fake_db();
$web = array('domain_id' => 5, 'domain' => 'Shop.Firma.Test', 'subdomain' => 'www', 'type' => 'vhost');
$r = $L::website_names($db, $web, $c);
ok($r['names'] === array('shop.firma.test', 'www.shop.firma.test') && $r['skipped'] === array(), 'website: domain first, then www');
$db->rows = array(
	array('domain' => 'alias.firma.test', 'subdomain' => '*', 'type' => 'alias'),
	array('domain' => 'www.alias.firma.test', 'subdomain' => 'none', 'type' => 'alias'),
	array('domain' => 'fremd.example.org', 'subdomain' => 'www', 'type' => 'alias'),
	array('domain' => 'api.shop.firma.test', 'subdomain' => 'www', 'type' => 'subdomain'),
	array('domain' => 'bad_name.firma.test', 'subdomain' => 'none', 'type' => 'alias'),
);
$r = $L::website_names($db, $web, $c);
ok($r['names'] === array('shop.firma.test', '*.alias.firma.test', 'alias.firma.test', 'api.shop.firma.test', 'www.shop.firma.test'), 'website: aliases with their auto subdomain, subdomains without, a wildcard replaces www of the same domain ('.implode(' ', $r['names']).')');
ok($r['skipped'] === array('fremd.example.org', 'www.fremd.example.org'), 'website: names outside the allowed domains are left out and reported');
ok(!in_array('bad_name.firma.test', array_merge($r['names'], $r['skipped']), true), 'website: an invalid name never reaches the certificate');
$db->rows = array();
for($i = 0; $i < 150; $i++) $db->rows[] = array('domain' => "a$i.firma.test", 'subdomain' => 'none', 'type' => 'alias');
ok(count($L::website_names($db, $web, $c)['names']) === 100, 'website: at most 100 names in a certificate');
$db->rows = array();
ok($L::website_names($db, array('domain_id' => 6, 'domain' => 'x.example.org', 'subdomain' => 'none', 'type' => 'vhost'), $c) === array('names' => array(), 'skipped' => array('x.example.org')), 'website outside the allowed domains: no name');
ok($L::same_names(array('b', 'a'), array('a', 'b')) && !$L::same_names(array('a'), array('a', 'b')) && $L::same_names(array(), null), 'same names regardless of order');

// ---- fingerprints
ok($L::format_fp('ab12cd') === 'AB:12:CD' && $L::fingerprint('') === '' && $L::fingerprint('no certificate') === '', 'fingerprint: format, nothing for no certificate');
if(function_exists('openssl_pkey_new')) {
	$key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
	$make = function($cn) use ($key) { openssl_x509_export(openssl_csr_sign(openssl_csr_new(array('commonName' => $cn), $key), null, $key, 1), $pem); return $pem; };
	$a = $make('a.example'); $b = $make('b.example');
	$fa = $L::fingerprint($a);
	ok(preg_match('/^[0-9A-F]{64}$/', $fa) === 1 && preg_match('/^[0-9A-F]{40}$/', $L::fingerprint($a, 'sha1')) === 1, 'fingerprint: SHA-256 and SHA-1 in upper case');
	ok($L::fingerprint($a."\n".$b) === $fa && $L::fingerprint("  \n".$a) === $fa && $L::fingerprint($b) !== $fa, 'fingerprint: of the first certificate, a chain behind it does not count');
}

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
