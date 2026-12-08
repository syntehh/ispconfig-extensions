<?php
/**
 * Unit tests of the catalogue and its snippets (no ISPConfig needed):
 *   php tests/run_tests.php
 *
 * The snippets are text that ISPConfig writes into the vhost of a website. The tests read
 * every snippet the way the extension does and check its form. The last part loads each nginx
 * snippet into a real nginx ("nginx -t") when one is installed; without it that part is
 * skipped and says so.
 */
error_reporting(E_ALL);
require dirname(__DIR__).'/lib/webpresets_catalog.inc.php';

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}

$dir = dirname(__DIR__).'/catalog';
$cat = new webpresets_catalog($dir);
$all = $cat->get_catalog();
$index = include $dir.'/catalog.php';

// ---- catalogue
ok(count($all) === count($index) && count($all) >= 10, 'every entry of catalog.php is loaded ('.count($all).' of '.count($index).')');
$types = array_map(function($e) { return $e['type']; }, array_values($all));
$first_nginx = array_search('nginx', $types, true);
ok($first_nginx > 0 && !in_array('php', array_slice($types, $first_nginx), true), 'PHP snippets come first, nginx snippets refer to them');
$files = array();
foreach(scandir($dir) as $f) if(preg_match('/\.(conf|ini)$/D', $f)) $files[] = $f;
$expected = array();
foreach($all as $key => $e) $expected[] = $key.($e['type'] == 'php' ? '.ini' : '.conf');
sort($files); sort($expected);
ok($files === $expected, 'every file of the folder belongs to an entry and the other way round ('.implode(' ', array_merge(array_diff($files, $expected), array_diff($expected, $files))).')');
$names = array();
foreach($all as $key => $e) {
	ok($e['key'] === $key && (bool)preg_match('/^[a-z0-9][a-z0-9\-]{0,62}$/D', $key), "$key: key");
	ok(trim($e['name']) !== '' && !isset($names[$e['name']]) && strlen($e['name']) <= 255, "$key: name, unique");
	$names[$e['name']] = 1;
	ok((bool)preg_match('/^\d+(\.\d+){0,2}$/D', (string)$e['version']), "$key: version ".$e['version']);
	ok(trim($e['description']) !== '' && (bool)preg_match('#^https://[a-z0-9.-]+/#', $e['source']), "$key: description and source");
	ok($e['content'] !== '' && strpos($e['content'], "\r") === false && $e['content'] === trim($e['content']), "$key: content without Windows line ends");
	$want = isset($index[$key]['requires']) ? $index[$key]['requires'] : array();
	if($e['type'] == 'php') ok($e['requires'] === array(), "$key: a PHP snippet links nothing");
	else {
		ok($e['requires'] === $want, "$key: every linked PHP snippet exists");
		foreach($e['requires'] as $r) ok(isset($all[$r]) && $all[$r]['type'] === 'php', "$key: $r is a PHP snippet");
	}
}

// what the loader does with a broken catalogue
$tmp = sys_get_temp_dir().'/webpresets-test-'.getmypid();
mkdir($tmp, 0700, true);
file_put_contents($tmp.'/catalog.php', '<?php return '.var_export(array(
	'good' => array('name' => 'Good', 'type' => 'nginx', 'requires' => array('good-php', 'gibtesnicht', 'other')),
	'other' => array('name' => 'Other', 'type' => 'nginx', 'requires' => 'text'),
	'good-php' => array('name' => 'Good PHP', 'type' => 'php', 'requires' => array('good')),
	'Bad_Key' => array('name' => 'x', 'type' => 'nginx'),
	'../escape' => array('name' => 'x', 'type' => 'nginx'),
	'no-file' => array('name' => 'x', 'type' => 'nginx'),
	'no-type' => array('name' => 'x'),
	'apache' => array('name' => 'x', 'type' => 'apache'),
), true).';');
file_put_contents($tmp.'/good.conf', "\r\n  location / {\r\n    try_files \$uri =404;\r\n}\r\n\r\n");
file_put_contents($tmp.'/other.conf', 'expires max;');
file_put_contents($tmp.'/good-php.ini', "memory_limit = 256M\n");
file_put_contents($tmp.'/Bad_Key.conf', 'x;'); file_put_contents($tmp.'/no-type.conf', 'x;'); file_put_contents($tmp.'/apache.conf', 'x;');
file_put_contents($tmp.'/escape.conf', 'x;');
$broken = (new webpresets_catalog($tmp.'/'))->get_catalog();
ok(array_keys($broken) === array('good-php', 'good', 'other'), 'loader: wrong keys, unknown types and entries without file are skipped ('.implode(',', array_keys($broken)).')');
ok($broken['good']['requires'] === array('good-php') && $broken['other']['requires'] === array() && $broken['good-php']['requires'] === array(), 'loader: only PHP snippets of the catalogue can be linked');
ok($broken['good']['content'] === "location / {\n    try_files \$uri =404;\n}" && $broken['good']['version'] === '1' && $broken['good']['description'] === '', 'loader: line ends unified, defaults for missing fields');
ok((new webpresets_catalog($tmp.'/gibtesnicht'))->get_catalog() === array(), 'loader: no catalogue, no entries');
file_put_contents($tmp.'/catalog.php', '<?php return "text";');
ok((new webpresets_catalog($tmp))->get_catalog() === array(), 'loader: catalog.php that is no list');

// the hash decides whether a snippet counts as changed in the panel
ok($cat->content_hash("a\r\nb\r\n", '3, 1,1, x') === $cat->content_hash("a\nb", '1,3'), 'hash: line ends, order and duplicates of the linked snippets do not matter');
ok($cat->content_hash("a\nb", '1,3') !== $cat->content_hash("a\nc", '1,3') && $cat->content_hash("a\nb", '1,3') !== $cat->content_hash("a\nb", '1') && $cat->content_hash('a', '') !== $cat->content_hash('a ;', ''), 'hash: content and linked snippets matter');
ok($cat->content_hash("a\n b", '') !== $cat->content_hash("a\nb", ''), 'hash: indentation inside the text matters');

// ---- nginx snippets
$nginx = array_filter($all, function($e) { return $e['type'] == 'nginx'; });
ok(count($nginx) === 9, 'nine nginx snippets');
foreach($nginx as $key => $e) {
	$lines = explode("\n", $e['content']);
	$depth = 0; $max = 0; $neg = false; $bad_end = array(); $fpass = array(); $subroot = array(); $delete_ok = true; $loc_stack = array(); $fpass_in_location = true;
	$directives = array();
	foreach($lines as $n => $raw) {
		$l = trim($raw);
		if($l === '' || $l[0] == '#' && strpos($l, '##subroot') !== 0) continue;
		if(preg_match('/^##subroot\s+(\S+)\s+##$/D', $l, $m)) { $subroot[] = $m[1]; if($depth !== 0) $subroot[] = '(inside a block)'; continue; }
		if(strpos($l, '##') !== false && !preg_match('/^location\s.+\{\s*##delete##$/D', $l)) $delete_ok = false;
		if(preg_match('/##delete##$/D', $l)) { $next = isset($lines[$n + 1]) ? trim($lines[$n + 1]) : ''; if($next !== '}') $delete_ok = false; $l = trim(substr($l, 0, -10)); }
		if($l === '{FASTCGIPASS}') { $fpass[] = $n; if(!$loc_stack) $fpass_in_location = false; continue; }
		// braces outside of quotes and outside of a regex: a block opens at the end of a line, closes on its own line
		if(preg_match('/^[a-z_]+\s*\{[^{}]*;\s*\}$/D', $l)) continue;   // a block on one line: types { text/css gzip; }
		if(substr($l, -1) === '{') { $depth++; $max = max($max, $depth); $loc_stack[] = $l; }
		elseif($l === '}') { $depth--; array_pop($loc_stack); if($depth < 0) $neg = true; }
		elseif(substr($l, -1) !== ';') $bad_end[] = ($n + 1).': '.$l;
		else { $directives[] = $l; }
	}
	ok($depth === 0 && !$neg && $max <= 3, "$key: blocks are closed (depth $depth, deepest $max)");
	ok($bad_end === array(), "$key: every directive ends with a semicolon (".implode(' | ', array_slice($bad_end, 0, 3)).')');
	ok(count($fpass) === 1 && $fpass_in_location, "$key: one PHP handler, inside a location, through the placeholder of the website");
	ok(count($subroot) <= 1 && (!$subroot || (bool)preg_match('/^[a-z0-9_-]{1,32}$/D', $subroot[0])), "$key: at most one web folder, a plain name (".implode(',', $subroot).')');
	ok($delete_ok, "$key: ##delete## only on an otherwise empty location");
	foreach($directives as $d) {
		$name = strtolower(strtok($d, " \t;"));
		$arg = trim(substr($d, strlen($name)), " \t;");
		if($name == 'include') ok(in_array($arg, array('/etc/nginx/fastcgi_params', 'mime.types'), true), "$key: include only of files of nginx itself ($arg)");
		if($name == 'root' || $name == 'alias') ok(strpos($arg, '{DOCROOT}') === 0 || strpos($arg, '$MAGE_ROOT/') === 0, "$key: $name stays inside the website ($arg)");
		if($name == 'access_log') ok($arg === 'off', "$key: access_log only off");
		if($name == 'set' && strpos($arg, '$MAGE_ROOT') === 0) ok($arg === '$MAGE_ROOT {DOCROOT}', "$key: MAGE_ROOT is the folder of the website");
		ok(!in_array($name, array('server', 'listen', 'server_name', 'error_log', 'load_module', 'fastcgi_pass', 'proxy_pass', 'uwsgi_pass', 'scgi_pass', 'grpc_pass', 'user', 'pid', 'auth_basic_user_file', 'ssl_certificate', 'ssl_certificate_key',
			'ssl_protocols', 'ssl_ciphers', 'resolver', 'env', 'perl', 'perl_modules', 'perl_require', 'js_import', 'js_include', 'lua_package_path', 'content_by_lua_block', 'fastcgi_store', 'proxy_store', 'dav_methods', 'worker_processes'), true)
			&& !preg_match('/_temp_path$/D', $name) && !preg_match('/_cache_path$/D', $name), "$key: no directive of the server level, no other backend, no file written by nginx ($name)");
		if($name == 'autoindex') ok($arg === 'off', "$key: no folder listing");
	}
	ok(strpos($e['content'], '<tmpl_') === false && strpos($e['content'], '{tmpl_') === false, "$key: no template tag (ISPConfig 3.3.3 writes snippets as text)");
	preg_match_all('/\{([A-Z_]+)\}/', $e['content'], $ph);
	ok(array_diff(array_unique($ph[1]), array('FASTCGIPASS', 'DOCROOT')) === array(), "$key: only the placeholders ISPConfig replaces (".implode(',', array_unique($ph[1])).')');
	ok((bool)preg_match('/^\s*location\s+~\s+\\\\\.php\$\s*\{/m', $e['content']), "$key: the PHP location of ISPConfig is replaced or removed, not left beside a second one");
}

// ---- PHP snippets
$harmless = array('memory_limit', 'upload_max_filesize', 'post_max_size', 'max_execution_time', 'max_input_time', 'max_input_vars', 'realpath_cache_size', 'realpath_cache_ttl', 'session.auto_start', 'pcre.jit', 'output_buffering',
	'opcache.memory_consumption', 'opcache.interned_strings_buffer', 'opcache.max_accelerated_files', 'opcache.revalidate_freq', 'opcache.validate_timestamps', 'opcache.save_comments', 'default_socket_timeout', 'date.timezone');
foreach(array_filter($all, function($e) { return $e['type'] == 'php'; }) as $key => $e) {
	$seen = array(); $n = 0;
	foreach(explode("\n", $e['content']) as $l) {
		$l = trim($l);
		if($l === '' || $l[0] == ';') continue;
		$n++;
		$m = array();
		ok((bool)preg_match('/^([a-z_.]+) = ([A-Za-z0-9.\/_-]+)$/D', $l, $m), "$key: line \"$l\" is name = value");
		if(!$m) continue;
		ok(in_array($m[1], $harmless, true), "$key: ".$m[1].' is a limit or cache setting, nothing that opens the website');
		ok(!isset($seen[$m[1]]), "$key: ".$m[1].' once');
		$seen[$m[1]] = 1;
	}
	ok($n >= 1, "$key: at least one setting");
	// a section header would move the settings out of the pool of the website
	ok(strpos($e['content'], '[') === false, "$key: no section");
}

// ---- snippets of the extension, for the lock in the website form
class fake_db { public $rows = array(); public function queryAllRecords($sql) { return $this->rows; } }
$app = new stdClass(); $app->db = new fake_db();
$app->db->rows = array(array('directive_snippets_id' => '12'), array('directive_snippets_id' => '13 OR 1=1'), array('directive_snippets_id' => 7));
ok(webpresets_catalog::managed_ids() === array(12, 13, 7), 'managed snippets: ids as numbers');
$app->db->rows = false;
ok(webpresets_catalog::managed_ids() === array(), 'managed snippets: none when the table is not there');

// ---- every nginx snippet in a real nginx
$nginx_bin = null;
foreach(array('/usr/sbin/nginx', '/usr/local/sbin/nginx', '/usr/bin/nginx') as $x) if(is_executable($x)) { $nginx_bin = $x; break; }
if($nginx_bin === null || !is_file('/etc/nginx/fastcgi_params') || !is_file('/etc/nginx/mime.types')) {
	echo "skipped: nginx is not installed, the snippets were not loaded into a real nginx\n";
} else {
	mkdir($tmp.'/web'); mkdir($tmp.'/n');
	foreach($nginx as $key => $e) {
		$s = preg_replace('/^##subroot\s+\S+\s+##$/m', '', $e['content']);
		$s = str_replace(array('##delete##', '{FASTCGIPASS}', '{DOCROOT}'), array('', 'fastcgi_pass unix:'.$tmp.'/php.sock;', $tmp.'/web'), $s);
		// "include mime.types" is relative to the folder of nginx.conf, as in the vhost of ISPConfig
		$s = str_replace('include mime.types;', 'include /etc/nginx/mime.types;', $s);
		$conf = "pid $tmp/n/nginx.pid;\nerror_log $tmp/n/error.log;\nevents {}\nhttp {\n\taccess_log off;\n\tclient_body_temp_path $tmp/n/b;\n\tproxy_temp_path $tmp/n/p;\n\tfastcgi_temp_path $tmp/n/f;\n\tuwsgi_temp_path $tmp/n/u;\n\tscgi_temp_path $tmp/n/s;\n"
			."\tserver {\n\t\tlisten 127.0.0.1:65501;\n\t\tserver_name test.invalid;\n\t\troot $tmp/web;\n\t\tindex index.php index.html;\n".$s."\n\t}\n}\n";
		file_put_contents($tmp.'/n/'.$key.'.nginx.conf', $conf);
		$out = array(); $rc = 1;
		exec(escapeshellarg($nginx_bin).' -t -q -c '.escapeshellarg($tmp.'/n/'.$key.'.nginx.conf').' -p '.escapeshellarg($tmp.'/n').' 2>&1', $out, $rc);
		ok($rc === 0, "$key: nginx accepts the snippet (".implode(' ', array_slice($out, 0, 2)).')');
	}
}

exec('rm -rf '.escapeshellarg($tmp));
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
