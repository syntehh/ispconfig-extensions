<?php
/**
 * Unit tests for the deploy extension libraries (no ISPConfig needed).
 * php test_lib.php <fixture dir>
 */
require __DIR__.'/../lib/deploy_archive.inc.php';
require __DIR__.'/../lib/deploy_detect.inc.php';
require __DIR__.'/../lib/deploy_common.inc.php';

$fx = $argv[1];
$tmp = sys_get_temp_dir().'/deploy-test-'.getmypid();
@mkdir($tmp, 0700, true);
$pass = 0; $fail = 0;

function check($name, $cond, $info = '') {
	global $pass, $fail;
	if($cond) { $pass++; echo "  ok   $name\n"; }
	else { $fail++; echo "  FAIL $name ".($info !== '' ? '- '.$info : '')."\n"; }
}
function fresh_dir() {
	global $tmp;
	static $n = 0;
	$d = $tmp.'/x'.(++$n);
	mkdir($d, 0700);
	return $d;
}
function errs($scan) { return implode(' | ', $scan['errors']); }
function extract_err($file, $limits = null, $opts = array()) {
	$d = fresh_dir();
	try {
		deploy_archive::extract($file, $d, $limits, $opts);
		return array(null, $d);
	} catch(deploy_archive_error $e) {
		return array($e->getMessage(), $d);
	}
}
function tree_outside_clean($d) {
	// nothing must exist next to the test dir that the archive tried to create
	return !file_exists(dirname($d).'/evil.php') && !file_exists(dirname(dirname($d)).'/evil.php') && !file_exists('/etc/evil');
}

echo "Archive scan / extract\n";

$s = deploy_archive::scan("$fx/github.zip");
check('github: no errors', empty($s['errors']), errs($s));
check('github: strip candidate projekt-main', $s['strip_candidate'] === 'projekt-main');
check('github: junk counted (2)', $s['junk'] == 2, $s['junk']);
check('github: composer probe', isset($s['probes']['projekt-main/composer.json']));
$v = deploy_archive::view($s, 'projekt-main');
check('view: paths relative to stripped root', isset($v['paths']['artisan']) && isset($v['paths']['public/index.php']));
$det = deploy_detect::detect($v['paths'], $v['probes'], $s['has_php'], '8.3.6');
check('detect: laravel', $det['profile'] === 'laravel', $det['profile']);
check('detect: php ok for >=8.2 on 8.3.6', $det['php_ok'] === true);
check('detect: composer warning (no vendor)', $det['composer'] === true);
$det2 = deploy_detect::detect($v['paths'], $v['probes'], $s['has_php'], '8.1.2');
check('detect: php mismatch warning on 8.1', $det2['php_ok'] === false && count($det2['warnings']) >= 1);
list($e, $d) = extract_err("$fx/github.zip");
check('github: extract ok', $e === null, (string)$e);
check('github: junk skipped', !file_exists("$d/__MACOSX") && !file_exists("$d/projekt-main/.DS_Store"));
check('github: file modes 0644', (fileperms("$d/projekt-main/artisan") & 0777) == 0644);
check('github: dir modes 0755', (fileperms("$d/projekt-main/public") & 0777) == 0755);

$s = deploy_archive::scan("$fx/static.zip");
check('static: no errors, no strip', empty($s['errors']) && $s['strip_candidate'] === '');
$v = deploy_archive::view($s, '');
$det = deploy_detect::detect($v['paths'], $v['probes'], $s['has_php']);
check('detect: static', $det['profile'] === 'static', $det['profile']);

foreach(array('slip.zip' => '".."', 'absolute.zip' => 'Absoluter Pfad', 'backslash.zip' => '".."', 'symlink.zip' => 'Symlink', 'dup.zip' => 'Doppelter Eintrag',
	'tar_symlink.tar.gz' => 'Symlink', 'tar_hardlink.tar.gz' => 'Hardlink', 'tar_dev.tar.gz' => 'Gerätedatei', 'tar_slip.tar.gz' => '".."', 'tar_abs.tar.gz' => 'Absoluter Pfad',
	'noarchive.zip' => 'Keine ZIP', 'truncated.tar.gz' => 'abgeschnitten') as $f => $needle) {
	$s = deploy_archive::scan("$fx/$f");
	check("$f: scan rejects ($needle)", !empty($s['errors']) && strpos(errs($s), $needle) !== false, errs($s));
	list($e, $d) = extract_err("$fx/$f");
	check("$f: extract refuses", $e !== null && tree_outside_clean($d), (string)$e);
}
list($e, $d) = extract_err("$fx/symlink.zip");
check('symlink.zip: no link created', !is_link("$d/link-to-env"));

$s = deploy_archive::scan("$fx/filedir.zip");
list($e, $d) = extract_err("$fx/filedir.zip");
check('filedir: extract refuses file/dir clash', $e !== null, (string)$e);

$s = deploy_archive::scan("$fx/cp437.zip");
check('cp437: decoded to UTF-8', empty($s['errors']) && in_array('Übersicht ärger.html', $s['sample'], true), errs($s).' '.json_encode($s['sample']));
list($e, $d) = extract_err("$fx/cp437.zip");
check('cp437: extracted with UTF-8 name', $e === null && is_file("$d/Übersicht ärger.html"), (string)$e);

$s = deploy_archive::scan("$fx/bomb.zip");
check('bomb: ratio rejected', strpos(errs($s), 'Kompressionsverhältnis') !== false, errs($s));
$lim = deploy_archive::default_limits();
$lim['max_total_size'] = 50 * 1048576;
$s = deploy_archive::scan("$fx/bomb.zip", $lim);
check('bomb: total size limit in scan', strpos(errs($s), 'größer als') !== false, errs($s));
list($e, $d) = extract_err("$fx/bomb.zip", $lim);
check('bomb: extract stops at limit', $e !== null && strpos($e, 'Limit') !== false, (string)$e);
list($e, $d) = extract_err("$fx/bomb.zip", null, array('max_bytes' => 10 * 1048576));
check('bomb: extract stops at max_bytes (quota)', $e !== null && (!file_exists("$d/zeros.bin") || filesize("$d/zeros.bin") <= 11 * 1048576), (string)$e);

list($e, $d) = extract_err("$fx/liar.zip");
check('liar: wrong size in header detected', $e !== null, (string)$e);

$s = deploy_archive::scan("$fx/good.tar.gz");
check('tar: no errors', empty($s['errors']), errs($s));
check('tar: strip candidate site', $s['strip_candidate'] === 'site');
$v = deploy_archive::view($s, 'site');
check('tar: sql dump at root found', isset($v['sql']['dump.sql']));
$det = deploy_detect::detect($v['paths'], $v['probes'], $s['has_php']);
check('detect: wordpress', $det['profile'] === 'wordpress', $det['profile']);
list($e, $d) = extract_err("$fx/good.tar.gz");
$long = 'site/'.str_repeat('verylongdirectoryname/', 8).'datei-mit-ümlaut.php';
check('tar: extract ok incl. pax long name', $e === null && is_file("$d/$long"), (string)$e);
check('tar: exec bit dropped', (fileperms("$d/site/index.php") & 0777) == 0644);
check('tar: content correct', file_get_contents("$d/site/index.php") === '<?php echo "wp";');

$s = deploy_archive::scan("$fx/gnu.tar.gz");
check('gnu tar long name', empty($s['errors']) && in_array('g/'.str_repeat('x', 150).'.txt', $s['sample'], true), errs($s));

$lim = deploy_archive::default_limits();
$lim['max_entries'] = 10;
$s = deploy_archive::scan("$fx/many.zip", $lim);
check('entry limit', strpos(errs($s), 'Einträge') !== false, errs($s));

$d = fresh_dir();
check('extract refuses non-empty target', (function() use ($fx, $d) { touch("$d/x"); try { deploy_archive::extract("$fx/static.zip", $d); return false; } catch(deploy_archive_error $e) { return true; } })());


echo "Detection of all profiles\n";
$cases = array(
	'shopware6' => array(array('bin/console' => 1, 'public/index.php' => 1), array('composer.json' => '{"require":{"shopware/core":"6.6.*"}}')),
	'laravel' => array(array('artisan' => 1, 'public/index.php' => 1), array()),
	'typo3' => array(array('public/' => 1), array('composer.json' => '{"require":{"typo3/cms-core":"^13"}}')),
	'magento' => array(array('bin/magento' => 1, 'pub/' => 1), array()),
	'symfony' => array(array('bin/console' => 1, 'symfony.lock' => 1), array('composer.json' => '{"require":{"symfony/framework-bundle":"7.*"}}')),
	'wordpress' => array(array('wp-includes/' => 1, 'wp-config-sample.php' => 1), array()),
	'nextcloud' => array(array('occ' => 1, 'status.php' => 1, 'lib/' => 1), array()),
	'matomo' => array(array('matomo.js' => 1, 'console' => 1, 'core/' => 1), array()),
	'php' => array(array('index.php' => 1), array()),
	'static' => array(array('index.html' => 1), array()),
);
foreach($cases as $want => $c) {
	$d = deploy_detect::detect($c[0], $c[1], $want !== 'static');
	check("detect $want", $d['profile'] === $want, $d['profile']);
}
$d = deploy_detect::detect(array('index.html' => 1, 'package.json' => 1), array('package.json' => '{"scripts":{"build":"vite build"}}'), false);
check('warn: unbuilt assets', count($d['warnings']) == 1, json_encode($d['warnings']));

echo "Tree helpers\n";
list($e, $a) = extract_err("$fx/static.zip");
list($e, $b) = extract_err("$fx/static.zip");
$saved = deploy_archive::dedupe($b, $a);
check('dedupe saves bytes', $saved > 0);
check('dedupe makes hardlinks', fileinode("$a/index.html") === fileinode("$b/index.html"));
symlink('/etc/passwd', "$b/evil-link");
$t = deploy_archive::scan_tree($b, true);
check('scan_tree reports symlink', count($t['bad']) == 1 && strpos($t['bad'][0], 'Symlink') !== false, json_encode($t['bad']));

echo "Names\n";
foreach(array('a/./b' => 'a/b', './x' => 'x', 'a//b/' => 'a/b') as $in => $exp) {
	list($p) = deploy_archive::normalize_name($in);
	check("normalize $in", $p === $exp, $p);
}
foreach(array("a\0b", "a\x01b", 'C:/x', '/x', 'a/../b', '..') as $bad) {
	$ok = false;
	try { deploy_archive::normalize_name($bad); } catch(deploy_archive_error $e) { $ok = true; }
	check('reject name '.json_encode($bad), $ok);
}

echo "PHP constraints\n";
foreach(array(
	array('8.3.6', '>=8.2', true), array('8.1.2', '>=8.2', false), array('8.3.6', '^8.1', true), array('7.4.3', '^8.1', false),
	array('8.3.6', '~8.2.0', false), array('8.2.9', '~8.2.0', true), array('8.3.6', '~8.2', true), array('8.3.6', '8.2.*', false),
	array('8.3.6', '^7.4 || ^8.0', true), array('8.3.6', '>=8.1 <8.3', false), array('8.2.1', '>=8.1,<8.3', true), array('8.3.6', '*', true),
) as $c) {
	check("php {$c[0]} vs {$c[1]}", deploy_detect::php_satisfies($c[0], $c[1]) === $c[2]);
}

echo "Common\n";
list($paths, $errors) = deploy_common::parse_paths("/public/media/\n# comment\nfiles\n../etc\nwp-*\n\nfiles");
check('parse_paths', $paths === array('public/media', 'files') && count($errors) == 2, json_encode(array($paths, $errors)));
check('cidr v4', deploy_common::ip_in_cidr('192.168.5.7', '192.168.0.0/16') && !deploy_common::ip_in_cidr('192.169.0.1', '192.168.0.0/16'));
check('cidr v6', deploy_common::ip_in_cidr('::1', '::1/128') && deploy_common::ip_in_cidr('fd00::5', 'fc00::/7'));
check('cidr mapped', deploy_common::ip_in_cidr('::ffff:10.1.2.3', '10.0.0.0/8'));
check('cidr host', deploy_common::ip_in_cidr('127.0.0.1', '127.0.0.1'));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.9';
check('client_ip behind trusted proxy', deploy_common::client_ip('127.0.0.1') === '203.0.113.9');
$_SERVER['REMOTE_ADDR'] = '198.51.100.1';
check('client_ip ignores XFF from untrusted', deploy_common::client_ip('127.0.0.1') === '198.51.100.1');
check('private ip', deploy_common::is_private_ip('10.0.0.1') && deploy_common::is_private_ip('169.254.169.254') && deploy_common::is_private_ip('::1') && !deploy_common::is_private_ip('1.1.1.1'));
check('subdir', deploy_common::valid_subdir('/shop/') === 'shop' && deploy_common::valid_subdir('a/../b') === false && deploy_common::valid_subdir('') === '');

exec('rm -rf '.escapeshellarg($tmp));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
