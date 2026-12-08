<?php
/**
 * Unit tests for sslimport_cert. Run: php tests/run_tests.php
 * Generates a small PKI with the openssl CLI in a temp directory.
 */

require __DIR__.'/../lib/sslimport_cert.inc.php';

$T = sys_get_temp_dir().'/sslimport-test-'.getmypid();
@mkdir($T, 0700, true);
register_shutdown_function(function() use ($T) { exec('rm -rf '.escapeshellarg($T)); });

$pass = 0; $fail = 0; $failed = array();
function ok($cond, $name, $extra = '') {
	global $pass, $fail, $failed;
	if($cond) { $pass++; echo "  ok   $name\n"; }
	else { $fail++; $failed[] = $name; echo "  FAIL $name".($extra !== '' ? "  -> $extra" : '')."\n"; }
}
function sh($cmd) {
	exec($cmd.' 2>&1', $out, $code);
	if($code !== 0) { fwrite(STDERR, "command failed: $cmd\n".implode("\n", $out)."\n"); exit(2); }
	return implode("\n", $out);
}
function codes($list) { return array_map(function($m) { return $m['code']; }, $list); }
function has_code($res, $code, $where = 'errors') { return in_array($code, codes($res[$where])); }
function check_status($res, $id) { foreach($res['checks'] as $c) if($c['id'] == $id) return $c['status'].':'.$c['code']; return null; }
function f($name) { global $T; return array('name' => basename($name), 'data' => file_get_contents("$T/$name")); }
function blob($name, $data) { return array('name' => $name, 'data' => $data); }
function an() {
	$a = new sslimport_cert();
	$a->aia_fetcher = function($url) { return false; }; // no network unless a test sets it
	return $a;
}

/* ------------------------------------------------------------------ PKI */
echo "Generating test PKI in $T\n";
chdir($T);
file_put_contents("$T/ca.ext", "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n");
file_put_contents("$T/int.ext", "basicConstraints=critical,CA:TRUE,pathlen:0\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid\n");
$leafext = function($sans, $aia = '') {
	return "basicConstraints=CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectAltName=$sans\n".($aia ? "authorityInfoAccess=caIssuers;URI:$aia\n" : '');
};

sh("openssl req -x509 -newkey rsa:2048 -nodes -keyout root.key -out root.pem -days 3650 -subj '/C=DE/O=Test Root Org/CN=Test Root CA' -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign'");
sh("openssl req -newkey rsa:2048 -nodes -keyout int.key -out int.csr -subj '/C=DE/O=Test Root Org/CN=Test Intermediate CA'");
sh("openssl x509 -req -in int.csr -CA root.pem -CAkey root.key -CAcreateserial -out int.pem -days 1825 -extfile int.ext");
// second level intermediate (chain of length 2)
sh("openssl req -newkey rsa:2048 -nodes -keyout int2.key -out int2.csr -subj '/C=DE/O=Test Root Org/CN=Test Issuing CA 2'");
file_put_contents("$T/int1.ext", "basicConstraints=critical,CA:TRUE,pathlen:1\nkeyUsage=critical,keyCertSign,cRLSign\n");
sh("openssl req -newkey rsa:2048 -nodes -keyout int1.key -out int1.csr -subj '/C=DE/O=Test Root Org/CN=Test Policy CA 1'");
sh("openssl x509 -req -in int1.csr -CA root.pem -CAkey root.key -CAcreateserial -out int1.pem -days 1825 -extfile int1.ext");
sh("openssl x509 -req -in int2.csr -CA int1.pem -CAkey int1.key -CAcreateserial -out int2.pem -days 1825 -extfile int.ext");

// leaf: example.test + www
file_put_contents("$T/leaf.ext", $leafext('DNS:example.test,DNS:www.example.test'));
sh("openssl req -newkey rsa:2048 -nodes -keyout leaf.key -out leaf.csr -subj '/CN=example.test'");
sh("openssl x509 -req -in leaf.csr -CA int.pem -CAkey int.key -CAcreateserial -out leaf.pem -days 90 -extfile leaf.ext");
// renewed leaf with the same key (longer validity)
sh("openssl x509 -req -in leaf.csr -CA int.pem -CAkey int.key -CAcreateserial -out leaf_renewed.pem -days 200 -extfile leaf.ext");
// wildcard leaf with AIA pointing to the intermediate
file_put_contents("$T/wild.ext", $leafext('DNS:*.example.test,DNS:example.test', 'http://aia.example.invalid/int.der'));
sh("openssl req -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout wild.key -out wild.csr -subj '/CN=*.example.test'");
sh("openssl x509 -req -in wild.csr -CA int.pem -CAkey int.key -CAcreateserial -out wild.pem -days 90 -extfile wild.ext");
sh("openssl x509 -in int.pem -outform DER -out int.der");
// leaf from the two-level chain
file_put_contents("$T/deep.ext", $leafext('DNS:deep.test'));
sh("openssl req -newkey rsa:2048 -nodes -keyout deep.key -out deep.csr -subj '/CN=deep.test'");
sh("openssl x509 -req -in deep.csr -CA int2.pem -CAkey int2.key -CAcreateserial -out deep.pem -days 90 -extfile deep.ext");
// other key
sh("openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out other.key");
// expired leaf (fixed dates in the past)
@mkdir("$T/ca_db"); file_put_contents("$T/ca_db/index.txt", ''); file_put_contents("$T/ca_db/serial", "1000\n");
file_put_contents("$T/ca.cnf", "[ca]\ndefault_ca=x\n[x]\ndir=$T/ca_db\ndatabase=\$dir/index.txt\nserial=\$dir/serial\nnew_certs_dir=\$dir\ndefault_md=sha256\npolicy=p\ncopy_extensions=none\n[p]\ncommonName=supplied\n[ext]\nbasicConstraints=CA:FALSE\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:example.test,DNS:www.example.test\n");
sh("openssl ca -batch -config ca.cnf -cert int.pem -keyfile int.key -in leaf.csr -out expired.pem -startdate 20200101000000Z -enddate 20200401000000Z -extensions ext -notext");
// self-signed
sh("openssl req -x509 -newkey rsa:2048 -nodes -keyout self.key -out self.pem -days 30 -subj '/CN=example.test' -addext 'subjectAltName=DNS:example.test'");
// client-auth only certificate
file_put_contents("$T/client.ext", "basicConstraints=CA:FALSE\nextendedKeyUsage=clientAuth\nsubjectAltName=DNS:example.test\n");
sh("openssl x509 -req -in leaf.csr -CA int.pem -CAkey int.key -CAcreateserial -out clientauth.pem -days 30 -extfile client.ext");
// weak key
sh("openssl req -newkey rsa:1024 -nodes -keyout weak.key -out weak.csr -subj '/CN=example.test'");
sh("openssl x509 -req -in weak.csr -CA int.pem -CAkey int.key -CAcreateserial -out weak.pem -days 30 -extfile leaf.ext");
// acme.invalid
file_put_contents("$T/acme.ext", $leafext('DNS:example.test,DNS:x.acme.invalid'));
sh("openssl x509 -req -in leaf.csr -CA int.pem -CAkey int.key -CAcreateserial -out acme.pem -days 30 -extfile acme.ext");

// formats
file_put_contents("$T/fullchain.pem", file_get_contents("$T/leaf.pem").file_get_contents("$T/int.pem"));
file_put_contents("$T/wrongorder.pem", file_get_contents("$T/root.pem").file_get_contents("$T/int.pem").file_get_contents("$T/leaf.pem"));
file_put_contents("$T/all_in_one.pem", file_get_contents("$T/leaf.key").file_get_contents("$T/int.pem").file_get_contents("$T/leaf.pem"));
sh("openssl x509 -in leaf.pem -outform DER -out leaf.der");
sh("openssl pkey -in leaf.key -outform DER -out leaf.key.der");
sh("openssl pkcs12 -export -in leaf.pem -inkey leaf.key -certfile int.pem -out modern.pfx -passout pass:Geheim123");
sh("openssl pkcs12 -export -legacy -in leaf.pem -inkey leaf.key -certfile int.pem -out legacy.pfx -passout pass:Geheim123");
sh("openssl pkcs12 -export -in leaf.pem -inkey leaf.key -out nopass.pfx -passout pass:");
sh("openssl pkcs8 -topk8 -in leaf.key -out leaf_enc.key -v2 aes-256-cbc -passout pass:Geheim123");
sh("openssl pkcs8 -topk8 -in leaf.key -outform DER -out leaf_enc.key.der -v2 aes-256-cbc -passout pass:Geheim123");
sh("openssl rsa -in leaf.key -traditional -aes256 -out leaf_legacy_enc.key -passout pass:Geheim123");
sh("openssl rsa -in leaf.key -traditional -out leaf_rsa.key");
sh("openssl crl2pkcs7 -nocrl -certfile leaf.pem -certfile int.pem -out chain.p7b");
sh("openssl crl2pkcs7 -nocrl -certfile leaf.pem -certfile int.pem -outform DER -out chain_der.p7b");
// Windows style: CRLF + BOM
file_put_contents("$T/crlf.crt", "\xEF\xBB\xBF".str_replace("\n", "\r\n", file_get_contents("$T/leaf.pem")));
// base64 without header
$der = file_get_contents("$T/leaf.der");
file_put_contents("$T/headerless.cer", chunk_split(base64_encode($der), 76, "\r\n"));
// ZIP like Sectigo/GoGetSSL deliveries
$z = new ZipArchive();
$z->open("$T/sectigo.zip", ZipArchive::CREATE);
$z->addFile("$T/leaf.pem", 'example_test.crt');
$z->addFromString('example_test.ca-bundle', file_get_contents("$T/int.pem").file_get_contents("$T/root.pem"));
$z->addFromString('__MACOSX/._example_test.crt', 'junk');
$z->addFromString('readme.html', '<html>hello</html>');
$z->close();
$z = new ZipArchive();
$z->open("$T/nested.zip", ZipArchive::CREATE);
$z->addFile("$T/sectigo.zip", 'inner.zip');
$z->addFile("$T/leaf.key", 'private.key');
$z->close();
$z = new ZipArchive();
$z->open("$T/bomb.zip", ZipArchive::CREATE);
$z->addFromString('big.pem', str_repeat("A", 3 * 1048576));
$z->close();

$domains = array(
	array('name' => 'example.test', 'kind' => 'main'),
	array('name' => 'www.example.test', 'kind' => 'www'),
);

/* ------------------------------------------------------------------ tests */
echo "\n[separate PEM files]\n";
$r = an()->analyze(array(f('leaf.pem'), f('int.pem'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok', 'status ok', json_encode($r['errors']));
ok($r['result'] && strpos($r['result']['cert'], 'BEGIN CERTIFICATE') !== false, 'cert filled');
ok($r['result'] && substr_count($r['result']['bundle'], 'BEGIN CERTIFICATE') == 1, 'bundle has the intermediate');
ok($r['result'] && strpos($r['result']['key'], 'PRIVATE KEY') !== false, 'key filled');
ok($r['result']['key_source'] == 'upload', 'key from upload');
ok(check_status($r, 'domains') == 'ok:chk_domains_ok', 'domains covered');
ok(check_status($r, 'chain') == 'warn:chk_chain_unknown_root', 'chain ends at unknown root', check_status($r, 'chain'));
$fullcert = openssl_x509_read($r['result']['cert']);
ok(openssl_x509_check_private_key($fullcert, $r['result']['key']), 'output key matches output cert');

echo "\n[trust store with the test root]\n";
$a = an(); $a->ca_file = "$T/root.pem";
$r = $a->analyze(array(f('leaf.pem'), f('int.pem'), f('leaf.key')), '', $domains);
ok(check_status($r, 'chain') == 'ok:chk_chain_trusted', 'trusted when root is in store', check_status($r, 'chain'));
$a = an(); $a->ca_file = "$T/root.pem";
$r = $a->analyze(array(f('leaf.pem'), f('leaf.key')), '', $domains);
ok(check_status($r, 'chain') == 'warn:chk_chain_incomplete', 'missing intermediate detected', check_status($r, 'chain'));
ok($r['status'] == 'ok' && $r['result']['bundle'] === '', 'still usable, empty bundle');

echo "\n[wrong order + root included]\n";
$r = an()->analyze(array(f('wrongorder.pem'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok', 'status ok');
$bundle_certs = $r['result'] ? (new sslimport_cert())->pem_blocks($r['result']['bundle']) : array();
ok(count($bundle_certs) == 1, 'root removed from bundle');
ok(has_code($r, 'note_root_dropped', 'notes'), 'note about dropped root');
ok(check_status($r, 'chain') == 'warn:chk_chain_private', 'complete chain to unknown root = private CA', check_status($r, 'chain'));
$leafout = openssl_x509_parse($r['result']['cert']);
ok($leafout['subject']['CN'] == 'example.test', 'leaf picked although last in file');

echo "\n[two intermediates, mixed order]\n";
$r = an()->analyze(array(blob('chain.pem', file_get_contents("$T/int1.pem").file_get_contents("$T/deep.pem").file_get_contents("$T/int2.pem")), f('deep.key')), '', array(array('name' => 'deep.test', 'kind' => 'main')));
$b = (new sslimport_cert())->pem_blocks($r['result']['bundle']);
$p0 = openssl_x509_parse($b[0]['pem']); $p1 = openssl_x509_parse($b[1]['pem']);
ok(count($b) == 2 && $p0['subject']['CN'] == 'Test Issuing CA 2' && $p1['subject']['CN'] == 'Test Policy CA 1', 'bundle sorted leaf->root');

echo "\n[all in one file]\n";
$r = an()->analyze(array(f('all_in_one.pem')), '', $domains);
ok($r['status'] == 'ok' && $r['result'] && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'key+chain+leaf in one file');

echo "\n[existing key from form]\n";
$r = an()->analyze(array(f('fullchain.pem')), '', $domains, array('key' => file_get_contents("$T/leaf.key")));
ok($r['status'] == 'ok' && $r['result']['key_source'] == 'existing', 'uses key from form');
ok(check_status($r, 'key') == 'ok:chk_key_existing', 'check says existing key');
$r = an()->analyze(array(f('fullchain.pem')), '', $domains, array('key' => file_get_contents("$T/other.key")));
ok($r['status'] == 'error' && has_code($r, 'err_key_mismatch_existing_form'), 'form key does not match -> error');
ok($r['result'] === null, 'nothing to fill on error');
$r = an()->analyze(array(f('fullchain.pem'), f('other.key')), '', $domains, array('key' => file_get_contents("$T/leaf.key")));
ok($r['status'] == 'ok' && has_code($r, 'warn_uploaded_key_unused', 'warnings'), 'wrong upload key, right form key -> warning');

echo "\n[CSR from ISPConfig]\n";
$r = an()->analyze(array(f('fullchain.pem'), f('leaf.csr')), '', $domains, array('key' => file_get_contents("$T/leaf.key")));
ok(check_status($r, 'csr') == 'ok:chk_csr_match', 'csr matches certificate');
$r = an()->analyze(array(f('fullchain.pem')), '', $domains, array('key' => file_get_contents("$T/leaf.key"), 'csr' => file_get_contents("$T/leaf.csr")));
ok($r['result']['csr'] !== null && check_status($r, 'csr') == 'ok:chk_csr_match', 'csr from form kept');
$r = an()->analyze(array(f('wild.pem'), f('wild.key')), '', array(), array('csr' => file_get_contents("$T/leaf.csr")));
ok($r['status'] == 'ok' && $r['result']['csr'] === null, 'old csr from form not kept for new key');

echo "\n[mismatch / missing key]\n";
$r = an()->analyze(array(f('fullchain.pem'), f('other.key')), '', $domains);
ok($r['status'] == 'error' && has_code($r, 'err_key_mismatch'), 'foreign key -> error');
$r = an()->analyze(array(f('fullchain.pem')), '', $domains);
ok($r['status'] == 'error' && has_code($r, 'err_no_key'), 'no key -> error');
ok($r['info'] && $r['info']['cn'] == 'example.test', 'info still shown without key');

echo "\n[DER]\n";
$r = an()->analyze(array(f('leaf.der'), f('leaf.key.der'), f('int.der')), '', $domains);
ok($r['status'] == 'ok' && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'DER cert + DER key + DER intermediate', json_encode(codes($r['errors'])));
ok(strpos($r['result']['key'], '-----BEGIN PRIVATE KEY-----') === 0, 'DER key exported as PEM');
$r = an()->analyze(array(f('headerless.cer'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok', 'base64 without header');
$r = an()->analyze(array(f('crlf.crt'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok' && strpos($r['result']['cert'], "\r") === false, 'CRLF + BOM normalized');
$r = an()->analyze(array(f('leaf_rsa.key'), f('leaf.pem')), '', $domains);
ok($r['status'] == 'ok' && strpos($r['result']['key'], 'BEGIN RSA PRIVATE KEY') !== false, 'traditional RSA key kept as is');

echo "\n[PKCS#12]\n";
$r = an()->analyze(array(f('modern.pfx')), 'Geheim123', $domains);
ok($r['status'] == 'ok' && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'modern PFX with chain', json_encode(codes($r['errors'])));
$r = an()->analyze(array(f('legacy.pfx')), 'Geheim123', $domains);
ok($r['status'] == 'ok' && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'legacy RC2 PFX via CLI fallback', json_encode($r['errors']));
ok(has_code($r, 'note_pfx_legacy', 'notes'), 'note about legacy PFX');
$r = an()->analyze(array(f('modern.pfx')), '', $domains);
ok($r['need_password'] && has_code($r, 'err_password_required') && !$r['password_wrong'], 'PFX without password -> asks');
$r = an()->analyze(array(f('modern.pfx')), 'falsch', $domains);
ok($r['need_password'] && $r['password_wrong'] && has_code($r, 'err_password_wrong'), 'PFX wrong password');
$r = an()->analyze(array(f('legacy.pfx')), 'falsch', $domains);
ok($r['password_wrong'], 'legacy PFX wrong password');
$r = an()->analyze(array(f('nopass.pfx')), '', $domains);
ok($r['status'] == 'ok', 'PFX with empty password');
$r = an()->analyze(array(blob('broken.pfx', substr(file_get_contents("$T/modern.pfx"), 0, 300))), 'Geheim123', $domains);
ok($r['status'] == 'error' && !$r['result'], 'truncated PFX rejected');

echo "\n[encrypted keys]\n";
$r = an()->analyze(array(f('fullchain.pem'), f('leaf_enc.key')), '', $domains);
ok($r['need_password'] && has_code($r, 'err_key_password_required'), 'encrypted PKCS#8 asks for password');
$r = an()->analyze(array(f('fullchain.pem'), f('leaf_enc.key')), 'Geheim123', $domains);
ok($r['status'] == 'ok' && strpos($r['result']['key'], 'ENCRYPTED') === false, 'encrypted PKCS#8 decrypted');
$r = an()->analyze(array(f('fullchain.pem'), f('leaf_legacy_enc.key')), 'Geheim123', $domains);
ok($r['status'] == 'ok' && strpos($r['result']['key'], 'Proc-Type') === false, 'legacy Proc-Type key decrypted');
$r = an()->analyze(array(f('fullchain.pem'), f('leaf_legacy_enc.key')), 'nope', $domains);
ok($r['password_wrong'] && has_code($r, 'err_key_password_wrong'), 'legacy encrypted key wrong password');
$r = an()->analyze(array(f('fullchain.pem'), f('leaf_enc.key.der')), 'Geheim123', $domains);
ok($r['status'] == 'ok', 'encrypted PKCS#8 in DER', json_encode(codes($r['errors'])));

echo "\n[PKCS#7]\n";
$r = an()->analyze(array(f('chain.p7b'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok' && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'PEM p7b');
$r = an()->analyze(array(f('chain_der.p7b'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok' && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'DER p7b');

echo "\n[ZIP]\n";
$r = an()->analyze(array(f('sectigo.zip'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok' && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'Sectigo-style ZIP (root dropped)', json_encode(codes($r['errors'])));
$ignored = array_filter($r['files'], function($x) { return $x['kind'] == 'ignored'; });
ok(count($ignored) == 1, 'readme.html ignored, __MACOSX skipped');
$r = an()->analyze(array(f('nested.zip')), '', $domains);
ok(has_code($r, 'warn_nested_zip', 'warnings'), 'nested ZIP not unpacked');
$r = an()->analyze(array(f('bomb.zip')), '', $domains);
ok(has_code($r, 'err_file_too_large'), 'oversized ZIP entry rejected');
$r = an()->analyze(array(blob('x.zip', "PK\x03\x04garbage")), '', $domains);
ok(has_code($r, 'err_zip_invalid'), 'broken ZIP');

echo "\n[selection]\n";
$r = an()->analyze(array(f('leaf.pem'), f('leaf_renewed.pem'), f('int.pem'), f('leaf.key')), '', $domains);
$p = openssl_x509_parse($r['result']['cert']);
ok($r['status'] == 'ok' && ($p['validTo_time_t'] - time()) > 150 * 86400, 'renewed certificate preferred');
ok(has_code($r, 'note_older_cert_ignored', 'notes'), 'note about older certificate');
$r = an()->analyze(array(f('leaf.pem'), f('weak.pem'), f('int.pem'), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok' && has_code($r, 'warn_foreign_leaf', 'warnings'), 'foreign certificate reported');
$r = an()->analyze(array(f('self.pem')), '', $domains);
ok(has_code($r, 'err_only_ca_certs'), 'self-signed CA cert without key -> only CA');
$r = an()->analyze(array(f('int.pem'), f('root.pem')), '', $domains);
ok(has_code($r, 'err_only_ca_certs') || has_code($r, 'err_no_key'), 'only CA certificates');

echo "\n[checks]\n";
$r = an()->analyze(array(f('expired.pem'), f('int.pem'), f('leaf.key')), '', $domains);
ok($r['status'] == 'error' && has_code($r, 'err_expired') && $r['result'] === null, 'expired -> error');
$r = an()->analyze(array(f('self.pem'), f('self.key')), '', $domains);
ok($r['status'] == 'ok' && check_status($r, 'chain') == 'warn:chk_self_signed', 'self-signed -> warning only', json_encode(codes($r['errors'])));
ok(check_status($r, 'ca') === null, 'no CA warning for self-signed');
$r = an()->analyze(array(f('clientauth.pem'), f('leaf.key')), '', $domains);
ok(check_status($r, 'eku') == 'warn:chk_no_server_auth', 'client auth EKU warning');
$r = an()->analyze(array(f('weak.pem'), f('weak.key')), '', $domains);
ok(check_status($r, 'keysize') == 'warn:chk_weak_key', 'RSA 1024 warning');
$r = an()->analyze(array(f('acme.pem'), f('leaf.key')), '', $domains);
ok($r['status'] == 'error' && has_code($r, 'err_acme_invalid'), 'acme.invalid rejected');
$a = an(); $a->now = time() + 85 * 86400;
$r = $a->analyze(array(f('leaf.pem'), f('leaf.key')), '', $domains);
ok(check_status($r, 'validity') == 'warn:chk_expires_soon', 'expires soon warning');

echo "\n[domains]\n";
$d2 = array(
	array('name' => 'example.test', 'kind' => 'main'),
	array('name' => 'www.example.test', 'kind' => 'www'),
	array('name' => 'alias.test', 'kind' => 'alias'),
	array('name' => 'shop.example.test', 'kind' => 'subdomain'),
);
$r = an()->analyze(array(f('fullchain.pem'), f('leaf.key')), '', $d2);
ok(check_status($r, 'domains_other') == 'warn:chk_domain_other_missing', 'alias + subdomain missing');
$cov = array(); foreach($r['coverage'] as $c) $cov[$c['name']] = $c['covered'];
ok($cov['example.test'] && $cov['www.example.test'] && !$cov['alias.test'] && !$cov['shop.example.test'], 'coverage per name');
$r = an()->analyze(array(f('fullchain.pem'), f('leaf.key')), '', array(array('name' => 'other.test', 'kind' => 'main')));
ok(check_status($r, 'domains') == 'warn:chk_domain_main_missing' && $r['status'] == 'ok', 'main domain missing = warning');

$a = new sslimport_cert();
ok($a->name_covered('shop.example.test', array('*.example.test')), 'wildcard covers one label');
ok(!$a->name_covered('example.test', array('*.example.test')), 'wildcard does not cover apex');
ok(!$a->name_covered('a.b.example.test', array('*.example.test')), 'wildcard does not cover two labels');
ok($a->name_covered('*.example.test', array('*.example.test')), 'wildcard requirement needs wildcard SAN');
ok(!$a->name_covered('*.example.test', array('www.example.test')), 'wildcard requirement not met by single name');
ok($a->name_covered('WWW.Example.Test', array('www.example.test')), 'case-insensitive');

echo "\n[AIA]\n";
$a = an();
$fetched = array();
$a->aia_fetcher = function($url) use ($T, &$fetched) { $fetched[] = $url; return file_get_contents("$T/int.der"); };
$r = $a->analyze(array(f('wild.pem'), f('wild.key')), '', array(array('name' => 'example.test', 'kind' => 'main'), array('name' => 'shop.example.test', 'kind' => 'subdomain')));
ok($r['status'] == 'ok' && substr_count($r['result']['bundle'], 'BEGIN') == 1, 'missing intermediate fetched via AIA', json_encode(codes($r['errors'])));
ok($fetched == array('http://aia.example.invalid/int.der'), 'AIA URL from certificate');
ok(has_code($r, 'note_aia_fetched', 'notes'), 'note about AIA download');
ok($r['info']['key_type'] == 'ECDSA (prime256v1)', 'EC key detected', $r['info']['key_type']);
ok(check_status($r, 'domains') == 'ok:chk_domains_ok', 'wildcard covers subdomain');
$a = an(); $a->aia_fetcher = function($url) { return 'not a certificate'; };
$r = $a->analyze(array(f('wild.pem'), f('wild.key')), '', array());
ok(has_code($r, 'warn_aia_failed', 'warnings') && check_status($r, 'chain') == 'warn:chk_chain_incomplete', 'garbage from AIA handled');
$a = an(); $a->aia_enabled = false; $called = false;
$a->aia_fetcher = function($url) use (&$called) { $called = true; return false; };
$a->analyze(array(f('wild.pem'), f('wild.key')), '', array());
ok(!$called, 'AIA disabled -> no fetch');

echo "\n[SSRF guard]\n";
$a = new sslimport_cert();
foreach(array('127.0.0.1', '10.1.2.3', '192.168.1.1', '172.16.0.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '64:ff9b::a00:1') as $ip) ok(!$a->is_public_ip($ip), "blocked $ip");
foreach(array('8.8.8.8', '2a00:1450:4001:82a::200e') as $ip) ok($a->is_public_ip($ip), "allowed $ip");
ok($a->http_get('http://127.0.0.1/x') === false, 'http_get refuses loopback');
ok($a->http_get('file:///etc/passwd') === false, 'http_get refuses file://');
ok($a->http_get('http://user:pw@8.8.8.8/') === false, 'http_get refuses credentials');
ok($a->http_get('gopher://8.8.8.8/') === false, 'http_get refuses gopher');

echo "\n[robustness]\n";
$r = an()->analyze(array(blob('x.txt', 'hello world')), '', $domains);
ok($r['status'] == 'error' && has_code($r, 'err_nothing_found'), 'garbage file');
$r = an()->analyze(array(), '', $domains);
ok(has_code($r, 'err_no_files'), 'no files');
$r = an()->analyze(array(blob('../../etc/evil.pem', file_get_contents("$T/leaf.pem")), f('leaf.key')), '', $domains);
ok($r['files'][0]['name'] == 'evil.pem', 'file names reduced to basename');
$many = array(); for($i = 0; $i < 25; $i++) $many[] = blob("f$i.pem", 'x');
ok(has_code(an()->analyze($many), 'err_too_many_files'), 'too many files');
$r = an()->analyze(array(blob('mix.pem', "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n".file_get_contents("$T/leaf.pem")), f('leaf.key')), '', $domains);
ok($r['status'] == 'ok' && has_code($r, 'warn_block_invalid', 'warnings'), 'broken block skipped with warning');
$r = an()->analyze(array(blob('weird.pem', "-----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----\n")), '', $domains);
ok(has_code($r, 'warn_block_unknown', 'warnings'), 'unknown PEM type warned');

echo "\n[validate_fields (save check)]\n";
$v = new sslimport_cert();
$x = $v->validate_fields(file_get_contents("$T/leaf.key"), file_get_contents("$T/leaf.pem"), file_get_contents("$T/int.pem"));
ok(count($x['errors']) == 0, 'valid fields pass', json_encode($x['errors']));
$x = $v->validate_fields(file_get_contents("$T/other.key"), file_get_contents("$T/leaf.pem"), '');
ok(in_array('err_key_mismatch_existing', codes($x['errors'])), 'mismatch blocks save');
$x = $v->validate_fields(file_get_contents("$T/leaf_enc.key"), file_get_contents("$T/leaf.pem"), '');
ok(in_array('err_field_key_encrypted', codes($x['errors'])), 'encrypted key blocks save');
$x = $v->validate_fields(file_get_contents("$T/leaf.key"), file_get_contents("$T/leaf.pem"), file_get_contents("$T/leaf.key"));
ok(in_array('err_field_bundle_foreign', codes($x['errors'])), 'key in bundle field blocks save');
$x = $v->validate_fields(file_get_contents("$T/leaf.key"), file_get_contents("$T/leaf.key"), '');
ok(in_array('err_field_cert_foreign', codes($x['errors'])), 'key in cert field blocks save');
$x = $v->validate_fields('', file_get_contents("$T/leaf.pem"), '');
ok(count($x['errors']) == 0, 'empty key field allowed (key stays on server)');
$x = $v->validate_fields(file_get_contents("$T/leaf.key"), "garbage", '');
ok(in_array('err_field_cert_invalid', codes($x['errors'])), 'garbage cert blocks save');
$x = $v->validate_fields(file_get_contents("$T/leaf.key"), file_get_contents("$T/expired.pem"), '');
ok(in_array('err_expired', codes($x['errors'])), 'expired blocks save');
$x = $v->validate_fields(file_get_contents("$T/leaf.key"), file_get_contents("$T/fullchain.pem"), '');
ok(count($x['errors']) == 0, 'leaf+chain in cert field allowed');
$x = $v->validate_fields(str_replace("\n", "\r\n", file_get_contents("$T/leaf.key")), str_replace("\n", "\r\n", file_get_contents("$T/leaf.pem")), '');
ok(count($x['errors']) == 0, 'CRLF fields pass');

echo "\n[review fixes]\n";
$a = new sslimport_cert();
ok($a->max_iterations(file_get_contents("$T/modern.pfx")) == 2048, 'PFX iteration count read (2048)', $a->max_iterations(file_get_contents("$T/modern.pfx")));
sh("openssl pkcs12 -export -in leaf.pem -inkey leaf.key -out heavy.pfx -passout pass:x -iter 2500000 -maciter");
$r = an()->analyze(array(f('heavy.pfx')), 'x', $domains);
ok(has_code($r, 'err_kdf_iterations'), 'PFX with excessive iteration count rejected before decrypting');
sh("openssl pkcs8 -topk8 -in leaf.key -out heavy_enc.key -v2 aes-256-cbc -iter 2500000 -passout pass:x");
$r = an()->analyze(array(f('fullchain.pem'), f('heavy_enc.key')), 'x', $domains);
ok(has_code($r, 'err_kdf_iterations'), 'encrypted key with excessive iteration count rejected');
$r = an()->analyze(array(f('fullchain.pem'), f('leaf.key'), f('modern.pfx')), '', $domains);
ok($r['status'] == 'ok' && has_code($r, 'warn_locked_ignored', 'warnings') && !$r['need_password'], 'locked PFX does not block a complete PEM pair', json_encode(codes($r['errors'])));
$r = an()->analyze(array(f('wild.pem'), f('wild.key'), f('deep.pem'), f('deep.key'), f('int2.pem'), f('int1.pem')), '', array(array('name' => 'deep.test', 'kind' => 'main')));
$pp = $r['result'] ? openssl_x509_parse($r['result']['cert']) : array();
ok(isset($pp['subject']['CN']) && $pp['subject']['CN'] == 'deep.test', 'pair for the website domain preferred over longer-valid other pair');
foreach(array('::7f00:1', '2002:7f00:1::1', '2002:a00:1::1', '64:ff9b:1::1', 'fec0::1', 'ff02::1', '224.0.0.1', '2001:0:4136:e378::1', '255.255.255.255') as $ip) ok(!$a->is_public_ip($ip), "blocked $ip");
ok($a->is_public_ip('2002:808:808::1'), '6to4 with public IPv4 allowed');
ok($a->http_get('http://8.8.8.8:3306/x') === false, 'non-web port refused');
$a2 = new sslimport_cert(); $a2->aia_deny_ips = array('8.8.4.4');
ok($a2->is_denied_ip('8.8.4.4') && $a2->http_get('http://8.8.4.4/x') === false, 'own server address refused');
$v = new sslimport_cert();
$tc = str_replace('CERTIFICATE-----', 'TRUSTED CERTIFICATE-----', file_get_contents("$T/leaf.pem"));
$x = $v->validate_fields(file_get_contents("$T/leaf.key"), $tc, '');
ok(in_array('err_field_label', codes($x['errors'])), 'TRUSTED CERTIFICATE label rejected on save');
$before = glob(sys_get_temp_dir().'/sslimport-*');
an()->analyze(array(f('sectigo.zip'), f('leaf.key'), f('legacy.pfx')), 'Geheim123', $domains);
ok(count(glob(sys_get_temp_dir().'/sslimport-*')) == count($before), 'no temp files left behind');
$many = ''; for($i = 0; $i < 230; $i++) $many .= file_get_contents("$T/int.pem");
$z = an(); $z->max_certs = 5;
$r = $z->analyze(array(blob('dup.pem', file_get_contents("$T/root.pem").file_get_contents("$T/int1.pem").file_get_contents("$T/int2.pem").file_get_contents("$T/int.pem").file_get_contents("$T/deep.pem").file_get_contents("$T/leaf.pem").file_get_contents("$T/wild.pem"))), '', $domains);
ok(has_code($r, 'warn_too_many_certs', 'warnings'), 'certificate pool capped');

echo "\n$pass passed, $fail failed\n";
if($fail) { echo "Failed:\n - ".implode("\n - ", $failed)."\n"; exit(1); }
exit(0);
