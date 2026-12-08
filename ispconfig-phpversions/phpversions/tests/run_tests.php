<?php
/**
 * Unit tests of the detection and of the panel library (no ISPConfig and no PHP-FPM needed):
 *   php tests/run_tests.php
 *
 * The detection runs as root and starts the PHP binaries of a server with "-n -v". The tests
 * use small scripts in a temporary folder in place of PHP binaries. One check waits for the
 * timeout of a hanging binary, the run takes about six seconds.
 */
error_reporting(E_ALL);
require dirname(__DIR__).'/lib/phpversions_detect.inc.php';
require dirname(__DIR__).'/interface/lib/phpversions.inc.php';

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}

$tmp = sys_get_temp_dir().'/phpversions-test-'.getmypid();
mkdir($tmp, 0700, true);
function fake_binary($name, $script) {
	global $tmp;
	$f = $tmp.'/'.$name;
	if(!is_dir(dirname($f))) mkdir(dirname($f), 0700, true);
	file_put_contents($f, "#!/bin/sh\n".$script."\n");
	chmod($f, 0700);
	return $f;
}

// ---- one binary
$d = new phpversions_detect();
$fpm = fake_binary('sbin/php-fpm8.3', 'echo "$0 $*" >> '.escapeshellarg($tmp.'/calls').'; env > '.escapeshellarg($tmp.'/env').'; echo "PHP 8.3.6 (fpm-fcgi) (built: Jan  1 2026 00:00:00)"; echo "Copyright (c) The PHP Group"');
ok($d->detect_binary($fpm) === array('version' => '8.3.6', 'binary' => $fpm, 'sapi' => 'fpm-fcgi'), 'version and SAPI of a binary');
ok(trim(file_get_contents($tmp.'/calls')) === $fpm.' -n -v', 'the binary is called with -n -v and nothing else');
$env = file_get_contents($tmp.'/env');
ok(strpos($env, "LANG=C\n") !== false && strpos($env, "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\n") !== false && strpos($env, 'HOME=') === false, 'the binary gets a fixed environment');
$d->detect_binary($fpm); $d->detect_binary(' '.$fpm.' ');
ok(count(file($tmp.'/calls')) === 1, 'a binary runs once per scan');
foreach(array('PHP 8.4.0RC1 (cli) (built: x)' => '8.4.0RC1', 'PHP 8.1.2-1ubuntu2.22 (cli) (built: x) (NTS)' => '8.1.2-1ubuntu2.22', 'PHP 7.4.33 (cgi-fcgi) (built: x)' => '7.4.33', "Warning: x\nPHP 5.6.40 (cli)" => '5.6.40') as $out => $ver) {
	$r = $d->detect_binary(fake_binary('v'.md5($out), 'cat <<\'X\''."\n".$out."\nX"));
	ok($r !== null && $r['version'] === $ver, "output \"".strtok($out, "\n")."\" gives $ver");
}
foreach(array('echo "PHP <script>alert(1)</script> (cli)"', 'echo "php 8.3.6"', 'echo "This is PHP 8.3.6"', 'echo "PHP 8.3 (cli)"', 'echo "PHP 8.3.6"; exit 1', 'true', 'echo "PHP 8.3.6'.str_repeat('a', 40).' (cli)"') as $n => $script) {
	$r = $d->detect_binary(fake_binary('bad'.$n, $script));
	// a version line is a version line, also when the binary ends with an error; everything else is no version
	if($n == 4) ok($r !== null && $r['version'] === '8.3.6', 'exit code of the binary does not matter');
	elseif($n == 6) ok($r === null || strlen($r['version']) <= 5 + 2 + 32, 'a version is at most 32 characters longer than x.y.z');
	else ok($r === null, 'no version from: '.$script);
}
ok($d->detect_binary('') === null && $d->detect_binary('php') === null && $d->detect_binary('sbin/php-fpm8.3') === null, 'only absolute paths');
ok($d->detect_binary($tmp.'/sbin/../sbin/php-fpm8.3') === null, 'no path with ..');
ok($d->detect_binary($tmp.'/gibtesnicht') === null && $d->detect_binary($tmp) === null, 'missing file and folder');
file_put_contents($tmp.'/notexec', "#!/bin/sh\necho 'PHP 8.3.6 (cli)'\n"); chmod($tmp.'/notexec', 0600);
ok($d->detect_binary($tmp.'/notexec') === null, 'a file that is not executable is not started');
// no shell: the path is one argument. A shell would read "touch <canary>" out of the folder name.
$canary = 'phpversions-canary-'.getmypid();
$odd = fake_binary('odd dir;touch '.$canary.';x/php', 'echo "PHP 8.2.1 (cli)"');
$r = $d->detect_binary($odd);
$made = array_filter(array('/'.$canary, getcwd().'/'.$canary, $tmp.'/'.$canary), 'file_exists');
ok($r !== null && $r['version'] === '8.2.1' && !$made, 'a path with blank and semicolon is one file, no shell reads it');
foreach($made as $f) @unlink($f);
// a hanging binary must not hold the cron job
$t = microtime(true);
$r = $d->detect_binary(fake_binary('hang', 'sleep 30'));
$took = microtime(true) - $t;
ok($r === null && $took >= 4 && $took < 9, 'a hanging binary is stopped after the timeout ('.round($took, 1).' s)');

// ---- where the PHP-FPM binary of an entry may be
$c = $d->fpm_candidates('php8.3-fpm', '/etc/php/8.3/fpm');
ok(in_array('/usr/sbin/php-fpm8.3', $c, true) && in_array('/usr/sbin/php8.3-fpm', $c, true), 'Debian/Ubuntu: php8.3-fpm');
$c = $d->fpm_candidates('php84-php-fpm', '/etc/opt/remi/php84');
ok(in_array('/opt/remi/php84/root/usr/sbin/php-fpm', $c, true), 'Remi: php84-php-fpm');
$c = $d->fpm_candidates('', '/opt/php-8.4/etc');
ok(in_array('/opt/php-8.4/sbin/php-fpm', $c, true) && array_search('/opt/php-8.4/etc/sbin/php-fpm', $c, true) === 0, 'self-compiled: <prefix>/sbin/php-fpm above the ini folder');
ok(in_array('/usr/sbin/php-fpm', $d->fpm_candidates('php-fpm', ''), true) && !in_array('/usr/sbin/php-fpm', $d->fpm_candidates('php8.3-fpm', ''), true), 'unversioned default only for the service php-fpm');
ok($d->fpm_candidates('', '') === array(), 'nothing known: no candidate');
$init = $tmp.'/init-php7.4-fpm';
file_put_contents($init, "DAEMON=/opt/php-7.4/sbin/php-fpm\nPIDFILE=/var/run/php-fpm.pid\nCONF=/etc/php-fpm.conf\nSOCK=/run/php-fpm.sock\nOTHER=/usr/bin/true\n");
$c = $d->fpm_candidates($init, '');
ok(in_array('/opt/php-7.4/sbin/php-fpm', $c, true) && !in_array('/var/run/php-fpm.pid', $c, true) && !in_array('/etc/php-fpm.conf', $c, true) && !in_array('/run/php-fpm.sock', $c, true) && !in_array('/usr/bin/true', $c, true),
	'SysV script: the binary, not the pid file, the configuration or the socket');
foreach(array(array('php8.3-fpm', '/etc/php/8.3/fpm'), array('../../tmp/evil8.3', '../../tmp'), array('php8.3-fpm; rm -rf /', 'relative/dir'), array('$(id)7.4', '/etc/../tmp/8.1'), array("php8.3-fpm\nx", '/opt/php-8.4/etc/'), array($init, $tmp)) as $in) {
	$c = $d->fpm_candidates($in[0], $in[1]);
	$bad = array_filter($c, function($p) { return $p === '' || $p[0] !== '/' || strpos($p, '..') !== false; });
	ok($bad === array() && count($c) === count(array_unique($c)), 'candidates are absolute, without "..", each once: '.json_encode($in[0]));
}
// detect_fpm takes the first candidate that answers
$fpm74 = fake_binary('opt/php-7.4/sbin/php-fpm', 'echo "PHP 7.4.33 (fpm-fcgi) (built: x)"');
ok($d->detect_fpm('', $tmp.'/opt/php-7.4/etc') === array('version' => '7.4.33', 'binary' => $fpm74, 'sapi' => 'fpm-fcgi'), 'PHP-FPM found above the ini folder');
ok($d->detect_fpm('', $tmp.'/opt/php-0.0/etc') === null, 'no binary: nothing detected');

// ---- a whole server
class fake_getconf { public $cfg = array(); public function get_server_config($server_id, $section) { return isset($this->cfg[$section]) ? $this->cfg[$section] : array(); } }
class fake_db {
	public $rows = array(); public $log = array();
	public function queryAllRecords($sql) { $this->log[] = func_get_args(); foreach($this->rows as $needle => $rows) if(strpos($sql, $needle) !== false) return $rows; return array(); }
	public function queryOneRecord($sql) { $r = call_user_func_array(array($this, 'queryAllRecords'), func_get_args()); return $r ? $r[0] : null; }
	public function query($sql) { $this->log[] = func_get_args(); return true; }
}
class fake_app { public $getconf; public $db; public $dbmaster; public function uses($x) {} }
$app = new fake_app(); $app->getconf = new fake_getconf(); $app->db = new fake_db(); $app->dbmaster = new fake_db();
$conf = array('server_id' => 1);
$cgi = fake_binary('bin/php-cgi8.3', 'echo "PHP 8.3.6 (cgi-fcgi) (built: x)"');
$cli = fake_binary('bin/php8.2', 'echo "PHP 8.2.28 (cli) (built: x)"');
$app->getconf->cfg = array('web' => array('php_fpm_init_script' => '', 'php_fpm_ini_path' => $tmp.'/opt/php-7.4/etc/php.ini'), 'fastcgi' => array('fastcgi_bin' => $cgi));
$app->db->rows = array('FROM server_php' => array(
	array('server_php_id' => '3', 'active' => 'y', 'php_fpm_init_script' => '', 'php_fpm_ini_dir' => '', 'php_fastcgi_binary' => '', 'php_cli_binary' => $cli),
	array('server_php_id' => '4', 'active' => 'y', 'php_fpm_init_script' => 'php0.0-fpm', 'php_fpm_ini_dir' => '/nonexistent/0.0', 'php_fastcgi_binary' => '/nonexistent/php-cgi', 'php_cli_binary' => ''),
	array('server_php_id' => '5', 'active' => 'n', 'php_fpm_init_script' => 'php0.1-fpm', 'php_fpm_ini_dir' => '', 'php_fastcgi_binary' => '', 'php_cli_binary' => ''),
	array('server_php_id' => '6abc', 'active' => 'y', 'php_fpm_init_script' => '', 'php_fpm_ini_dir' => $tmp.'/opt/php-7.4/etc', 'php_fastcgi_binary' => $cgi, 'php_cli_binary' => 'relative/php'),
));
$d2 = new phpversions_detect();
$scan = $d2->scan(1);
ok($scan['server_id'] === 1 && abs($scan['detected_at'] - time()) < 5, 'scan: server and time');
ok($scan['default']['fpm']['version'] === '7.4.33' && $scan['default']['cgi']['version'] === '8.3.6', 'scan: default PHP of the server (FPM and FastCGI)');
ok($scan['php']['3'] === array('cli' => array('version' => '8.2.28', 'binary' => $cli, 'sapi' => 'cli')), 'scan: entry with a CLI binary only');
ok($scan['php']['4'] === array() && $scan['php']['5'] === array(), 'scan: entries without a binary are empty');
ok($scan['errors'] === array('4'), 'scan: only active entries without a version are reported ('.implode(',', $scan['errors']).')');
ok(array_keys($scan['php']) === array(3, 4, 5, 6) && array_keys($scan['php']['6']) === array('fpm', 'cgi'), 'scan: ids are numbers, a relative binary is skipped');
$data = $d2->run();
$q = $app->dbmaster->log;
ok(strpos($q[0][0], 'REPLACE INTO monitor_data') === 0 && $q[0][1] === 1 && $q[0][2] === 'phpversions' && json_decode($q[0][3], true)['php']['4'] === array() && $q[0][4] === 'warning', 'run: result is stored for the panel, state warning when an entry is missing');
$app->db->rows = array(); $app->dbmaster->log = array();
$d3 = new phpversions_detect(); $d3->run();
ok($app->dbmaster->log[0][4] === 'ok', 'run: state ok when nothing is missing');

// ---- panel: data of the servers and settings
$p = new phpversions();
$app->db = new fake_db();
ok($p->get_settings() === phpversions::$defaults, 'settings: defaults');
$app->db->rows = array('FROM sys_config' => array(array('name' => 'sort', 'value' => 'version_desc'), array('name' => 'default_position', 'value' => '<script>'), array('name' => 'unknown', 'value' => 'x'), array('name' => 'default_show_version', 'value' => 'y')));
ok($p->get_settings() === array('sort' => 'version_desc', 'default_position' => 'end', 'default_show_version' => 'y'), 'settings: only known names and values');
$app->db->log = array();
$p->save_settings(array('sort' => 'core', 'default_position' => 'middle', 'default_show_version' => array('y'), 'evil' => 'x'));
ok(count($app->db->log) === 1 && array_slice($app->db->log[0], 1) === array('phpversions', 'sort', 'core'), 'settings: only valid values are saved');
// the data come from the servers: nothing but versions passes
$app->db->rows = array('FROM monitor_data' => array(
	array('server_id' => '1', 'created' => '1700000000', 'data' => json_encode(array('detected_at' => 1700000100, 'default' => array('fpm' => array('version' => '8.3.6', 'binary' => '/usr/sbin/php-fpm8.3', 'sapi' => 'fpm-fcgi'), 'cli' => array('version' => '<img src=x onerror=alert(1)>', 'binary' => '/x')),
		'php' => array('3' => array('fpm' => array('version' => '8.4.1', 'binary' => array('x')), 'cgi' => array('version' => array('8.4.1')), 'evil' => array('version' => '8.4.1')), '4x' => 'text', '5' => array('cli' => array('version' => '8.2.28 OR 1=1'))), 'errors' => array('4')))),
	array('server_id' => '2', 'created' => '1700000000', 'data' => 'not json'),
	array('server_id' => '3x', 'created' => '1700000200', 'data' => json_encode(array('default' => 'text', 'php' => 'text', 'errors' => 'text'))),
));
$det = $p->get_detected();
ok(array_keys($det) === array(1, 3), 'detected: broken data of a server are skipped');
ok($det[1]['default'] === array('fpm' => array('version' => '8.3.6', 'binary' => '/usr/sbin/php-fpm8.3')) && $det[1]['detected_at'] === 1700000100, 'detected: a version that is no version is dropped');
ok($det[1]['php'] === array(3 => array('fpm' => array('version' => '8.4.1', 'binary' => '')), 4 => array(), 5 => array()), 'detected: only fpm, cgi and cli with a clean version, ids as numbers');
ok($det[3] === array('detected_at' => 1700000200, 'default' => array(), 'php' => array(), 'errors' => array()), 'detected: wrong types give empty data');
// website form: a customer sees the entries the core offers to this customer
$app->db->rows['FROM server_php'] = array(array('server_php_id' => '3', 'server_id' => '1'), array('server_php_id' => '9', 'server_id' => '1'));
$app->db->rows['FROM client'] = array(array('client_id' => '7'), array('client_id' => '8 OR 1=1'));
$_SESSION = array('s' => array('user' => array('typ' => 'admin', 'client_id' => 0)));
$app->db->log = array();
$form = $p->get_form_data();
$sql = ''; foreach($app->db->log as $l) if(strpos($l[0], 'FROM server_php') !== false) $sql = $l[0];
ok($sql === 'SELECT server_php_id, server_id FROM server_php', 'form: the administrator sees all entries');
ok($form['php'] === array('3' => array('fpm' => '8.4.1', 's' => 1), '9' => array('s' => 1)) && $form['servers'] === array('1' => array('fpm' => '8.3.6'), '3' => array()), 'form: versions per entry and per server');
ok(strpos(json_encode($form), '/usr/sbin') === false && strpos(json_encode($form), 'binary') === false, 'form: no paths of the server in the page of a customer');
$_SESSION['s']['user'] = array('typ' => 'user', 'client_id' => '5');
$app->db->log = array(); $p->get_form_data();
$sql = ''; foreach($app->db->log as $l) if(strpos($l[0], 'FROM server_php') !== false) $sql = $l[0];
ok($sql === 'SELECT server_php_id, server_id FROM server_php WHERE client_id IN (0,5,7,8)', 'form: customer or reseller sees shared entries, the own ones and those of the own customers ('.$sql.')');
$_SESSION['s']['user'] = array('typ' => 'user', 'client_id' => 0);
$app->db->log = array(); $p->get_form_data();
$sql = ''; foreach($app->db->log as $l) if(strpos($l[0], 'FROM server_php') !== false) $sql = $l[0];
ok($sql === 'SELECT server_php_id, server_id FROM server_php WHERE client_id IN (0)', 'form: a user without customer sees shared entries only');

exec('rm -rf '.escapeshellarg($tmp));
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
