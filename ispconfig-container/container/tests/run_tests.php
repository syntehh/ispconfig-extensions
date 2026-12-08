<?php
/**
 * Unit tests of the input validation, the compose builder and the forwarding block
 * (no ISPConfig and no Docker needed):  php tests/run_tests.php
 *
 * Everything a customer can type or upload goes through container_spec (single containers)
 * or container_compose (compose files) before it reaches Docker. The tests pin down what
 * these two let through.
 */
error_reporting(E_ALL);

$root = dirname(__DIR__);
require "$root/lib/container_spec.inc.php";
require "$root/lib/container_compose.inc.php";
require "$root/interface/module/lib/container_panel.inc.php";

$pass = 0; $fail = 0;
function ok($cond, $name) {
	global $pass, $fail;
	if($cond) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}
$S = 'container_spec';
$C = 'container_compose';
$P = 'container_panel';

/** what ISPConfig 3.3.3 refuses in the nginx directives of a website */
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

// ================================================================ container_spec

// ---- names and images
foreach(array('web', 'my-app_1', 'a', '0db', 'a.b') as $n) ok($S::valid_name($n), "name ok: $n");
foreach(array('', 'Web', '-a', '_a', 'a b', 'a/b', 'a;b', str_repeat('a', 64), "a\n") as $n) ok(!$S::valid_name($n), 'name rejected: '.json_encode($n));
foreach(array('nginx', 'nginx:1.27-alpine', 'library/redis', 'ghcr.io/org/app:v1.2.3', 'registry.example.org:5000/team/app', 'traefik/whoami:latest',
		'nginx@sha256:'.str_repeat('a', 64), 'ghcr.io/a/b:tag@sha256:'.str_repeat('0', 64)) as $i) ok($S::valid_image($i), "image ok: $i");
foreach(array('', 'Nginx', 'nginx:', 'a b', 'nginx;id', 'nginx$(id)', '../nginx', '/nginx', 'nginx/', "nginx\n", 'nginx:tag with space', 'nginx@sha256:abc', '-nginx', 'nginx --privileged', str_repeat('a', 256)) as $i) ok(!$S::valid_image($i), 'image rejected: '.json_encode(substr($i, 0, 30)));
ok($S::image_registry_host('nginx') === '' && $S::image_registry_host('library/redis') === '', 'Docker Hub image has no registry host');
ok($S::image_registry_host('ghcr.io/org/app') === 'ghcr.io' && $S::image_registry_host('Registry.Example.org:5000/a/b') === 'registry.example.org:5000' && $S::image_registry_host('localhost/a') === 'localhost', 'registry host of an image');
foreach(array('ghcr.io', 'registry.example.org:5000', 'localhost') as $h) ok($S::valid_registry_host($h), "registry ok: $h");
foreach(array('', 'https://ghcr.io', 'ghcr.io/path', 'a b', '-a.de', 'a..de', 'user@host', 'host:port') as $h) ok(!$S::valid_registry_host($h), 'registry rejected: '.json_encode($h));

// ---- ports of a single container
$r = $S::parse_ports("80\n8080:81\n53/udp\n\n# comment\n 443/TCP ");
ok($r['errors'] === array() && $r['items'] === array(
	array('host' => 0, 'container' => 80, 'proto' => 'tcp'), array('host' => 8080, 'container' => 81, 'proto' => 'tcp'),
	array('host' => 0, 'container' => 53, 'proto' => 'udp'), array('host' => 0, 'container' => 443, 'proto' => 'tcp')), 'ports: plain, with host port, udp, comment, upper case');
foreach(array('abc', '80:', ':80', '80/sctp', '127.0.0.1:80:80', '80-90', '80 81', '0', '65536', '0:80', '70000:80', '-1') as $bad) {
	$r = $S::parse_ports($bad);
	ok(count($r['errors']) === 1 && $r['items'] === array(), 'port line rejected: '.$bad);
}
$r = $S::parse_ports("80\n80/tcp\n80/udp");
ok(count($r['errors']) === 1 && count($r['items']) === 2, 'ports: the same container port twice is an error, udp is another port');
$r = $S::parse_ports(implode("\n", range(1000, 1020)));
ok(count($r['errors']) === 1, 'ports: at most '.$S::MAX_PORTS);
$map = array(array('host' => 20000, 'container' => 80, 'proto' => 'tcp'), array('host' => 20001, 'container' => 53, 'proto' => 'udp'));
ok($S::format_port_map($map) === "20000:80/tcp\n20001:53/udp" && $S::parse_port_map($S::format_port_map($map)) === $map, 'port map: written and read back');
ok($S::parse_port_map("junk\n20000:80\n0:80/tcp\n70000:80/tcp\n20000:80/tcp\nPROXY_PORT=20001") === array(array('host' => 20000, 'container' => 80, 'proto' => 'tcp')), 'port map: only complete lines count');

// ---- host ports
$req = function($text) use ($S) { return $S::parse_ports($text)['items']; };
$r = $S::allocate_ports($req("80\n81"), array(), array(20000, 20002), 20000, 20010);
ok($r['errors'] === array() && $r['items'][0]['host'] === 20001 && $r['items'][1]['host'] === 20003, 'host ports: the lowest free ones, used ones skipped');
$r = $S::allocate_ports($req("80\n81"), array(array('host' => 20005, 'container' => 81, 'proto' => 'tcp')), array(), 20000, 20010);
ok($r['items'][0]['host'] === 20000 && $r['items'][1]['host'] === 20005, 'host ports: a container keeps the port it had');
$r = $S::allocate_ports($req('81'), array(array('host' => 20005, 'container' => 81, 'proto' => 'tcp')), array(20005), 20000, 20010);
ok($r['items'][0]['host'] === 20000, 'host ports: the old port is taken meanwhile -> a new one');
$r = $S::allocate_ports($req('81'), array(array('host' => 30000, 'container' => 81, 'proto' => 'tcp')), array(), 20000, 20010);
ok($r['items'][0]['host'] === 20000, 'host ports: the old port lies outside the range now -> a new one');
$r = $S::allocate_ports($req('20004:80'), array(), array(), 20000, 20010);
ok($r['errors'] === array() && $r['items'][0]['host'] === 20004, 'host ports: a wished port inside the range');
$r = $S::allocate_ports($req('80:80'), array(), array(), 20000, 20010);
ok(count($r['errors']) === 1 && $r['items'] === array(), 'host ports: a wished port outside the range is refused (80, 443, 22 ...)');
$r = $S::allocate_ports($req('20004:80'), array(), array(20004), 20000, 20010);
ok(count($r['errors']) === 1 && $r['items'] === array(), 'host ports: a wished port that is in use is refused');
$r = $S::allocate_ports($req("80\n81\n82"), array(), array(), 20000, 20001);
ok(count($r['errors']) === 1 && count($r['items']) === 2, 'host ports: range exhausted');
$r = $S::allocate_ports($req("80\n20000:81"), array(), array(), 20000, 20010);
ok($r['items'][0]['host'] === 20001 && $r['items'][1]['host'] === 20000, 'host ports: a wished port is not handed to another line');

// ---- environment
$r = $S::parse_env("A=1\nB=x=y\n# c\n\nC_D.e-f=\n _X = spaced");
ok($r['errors'] === array() && $r['items'] === array('A' => '1', 'B' => 'x=y', 'C_D.e-f' => '', '_X' => ' spaced'), 'env: values keep their text');
foreach(array('NOVALUE', '1A=x', 'A B=x', 'A;B=x', '=x', "A=x\0y", str_repeat('A', 129).'=x') as $bad) ok(count($S::parse_env($bad)['errors']) === 1, 'env rejected: '.json_encode(substr($bad, 0, 20)));
ok(count($S::parse_env(implode("\n", array_map(function($i) { return "K$i=v"; }, range(1, 201))))['errors']) === 1, 'env: at most '.$S::MAX_ENV);

// ---- volumes of a single container
$r = $S::parse_volumes("data:/var/lib/data\nconf/app.conf:/etc/app.conf:ro\nx/y/:/z/");
ok($r['errors'] === array() && $r['items'] === array(
	array('source' => 'data', 'absolute' => false, 'target' => '/var/lib/data', 'readonly' => false),
	array('source' => 'conf/app.conf', 'absolute' => false, 'target' => '/etc/app.conf', 'readonly' => true),
	array('source' => 'x/y', 'absolute' => false, 'target' => '/z', 'readonly' => false)), 'volumes: relative to the data folder, read-only flag');
foreach(array('/etc:/host', '/var/run/docker.sock:/var/run/docker.sock', '/:/host') as $abs) {
	ok(count($S::parse_volumes($abs)['errors']) === 1 && $S::parse_volumes($abs)['items'] === array(), "volumes: absolute host path refused for customers: $abs");
}
$r = $S::parse_volumes('/srv/shared:/data:ro', true);
ok($r['errors'] === array() && $r['items'][0]['absolute'] === true && $r['items'][0]['source'] === '/srv/shared', 'volumes: absolute host path for the administrator');
foreach(array('../x:/data', 'a/../../x:/data', './x:/data', 'a//b:/data', 'a b:/data', 'a;b:/data', 'a$b:/data', '~/x:/data', 'data:relative', 'data:/', 'data:/a/../b', 'data', 'a:/b:rw:x', 'data:/x:exec', ':/data', 'data:') as $bad) {
	$r = $S::parse_volumes($bad, true);
	ok(count($r['errors']) === 1 && $r['items'] === array(), 'volume rejected: '.$bad);
}
ok(count($S::parse_volumes("a:/data\nb:/data")['errors']) === 1, 'volumes: the same target twice');
ok(count($S::parse_volumes(implode("\n", array_map(function($i) { return "v$i:/m$i"; }, range(1, 21))))['errors']) === 1, 'volumes: at most '.$S::MAX_VOLUMES);
ok($S::safe_path('a/b.c_d-e@f+g', false) && $S::safe_path('/a/b', true), 'safe_path: plain paths');
foreach(array(array('', false), array('/a', false), array('a', true), array('a/../b', false), array('/a/./b', true), array('a//b', false), array("a\nb", false), array('a*b', false), array(str_repeat('a', 1025), false)) as $x) ok(!$S::safe_path($x[0], $x[1]), 'safe_path rejected: '.json_encode(substr($x[0], 0, 20)));

// ---- command
ok($S::parse_command('') === array('items' => array(), 'errors' => array()), 'command: empty');
ok($S::parse_command('redis-server --port 6379')['items'] === array('redis-server', '--port', '6379'), 'command: split at spaces');
ok($S::parse_command('sh -c "echo hi there"')['items'] === array('sh', '-c', 'echo hi there'), 'command: double quotes keep spaces');
ok($S::parse_command("sh -c 'a \"b\" c'")['items'] === array('sh', '-c', 'a "b" c'), 'command: single quotes keep double quotes');
ok($S::parse_command('["a b", "c", 5]')['items'] === array('a b', 'c', '5'), 'command: JSON array');
ok(count($S::parse_command('["a", ["b"]]')['errors']) === 1 && count($S::parse_command('[broken')['errors']) === 1, 'command: bad JSON array');
ok(count($S::parse_command('sh -c "open')['errors']) === 1, 'command: quote not closed');
ok($S::parse_command('a; rm -rf / && b | c $(d) `e`')['items'] === array('a;', 'rm', '-rf', '/', '&&', 'b', '|', 'c', '$(d)', '`e`'), 'command: shell characters are plain arguments, nothing is run by a shell');

// ================================================================ container_compose

// ---- port variables
ok($C::port_vars_used('a ${PORT} b $PORT2 c ${PROXY_PORT:-1} d ${PORT5?x}') === array('PROXY_PORT', 'PORT', 'PORT2', 'PORT5'), 'port variables found in every spelling');
ok($C::port_vars_used('$$PORT ${PORTX} $PORT9 ${DOMAIN} PORT') === array(), 'port variables: escaped and other names do not count');
$pm = array('PROXY_PORT' => 20000, 'PORT2' => 20002);
ok($C::format_port_map($pm) === "PROXY_PORT=20000\nPORT2=20002" && $C::parse_port_map($C::format_port_map($pm)) === $pm, 'port map of a deployment: written and read back');
ok($C::parse_port_map("PORT=abc\nPORT6=1\nX=1\n PORT3=20003 \r\nPORT=123456") === array('PORT3' => 20003), 'port map of a deployment: only known variables with a number');
$e = array();
ok($C::allocate(array('PROXY_PORT', 'PORT'), array('PORT' => 20005), array(20000), 20000, 20010, $e) === array('PORT' => 20005, 'PROXY_PORT' => 20001) && $e === array(), 'deployment ports: keeps the old one, takes the lowest free one');
$e = array();
$C::allocate(array('PROXY_PORT', 'PORT', 'PORT2'), array(), array(), 20000, 20001, $e);
ok(count($e) === 1, 'deployment ports: range exhausted');

// ---- variables
$vars = array('DOMAIN' => 'example.org', 'PORT' => 20000);
$e = array();
ok($C::interpolate('http://${DOMAIN}:$PORT/ costs 5$$ ${DOMAIN:-x}', $vars, $e) === 'http://example.org:20000/ costs 5$ example.org' && $e === array(), 'variables: both spellings, $$ is a dollar');
foreach(array('${HOME}', '$PATH', '${DOCKER_HOST}', '${}', '${DOMAIN') as $v) {
	$e = array();
	$out = $C::interpolate("x $v y", $vars, $e);
	ok(($v === '${DOMAIN' && $out === 'x ${DOMAIN y') || count($e) === 1, 'variables: nothing from the environment of the server: '.$v);
}
ok($C::to_mb('256m') === 256 && $C::to_mb('1g') === 1024 && $C::to_mb('1.5G') === 1536 && $C::to_mb('2048k') === 2 && $C::to_mb(1048576) === 1, 'memory values in MB');

// ---- a valid compose file
function ctx($over = array()) {
	return $over + array('vars' => array('DOMAIN' => 'example.org', 'PROXY_PORT' => 20000, 'PORT' => 20001), 'data_dir' => '/var/www/x/private/containers/d1', 'uid' => 5004, 'gid' => 5005,
		'force_user' => true, 'is_admin' => false, 'bind_ip' => '127.0.0.1', 'host_ports' => array(20000, 20001), 'web_network' => 'ispc-web5',
		'mem_default' => 512, 'cpu_default' => 100, 'mem_max' => 1024, 'cpu_max' => 200, 'pids_limit' => 512, 'log_max_size' => '10m',
		'allow_host_gateway' => false, 'labels' => array('ispconfig.deployment' => '1'));
}
function build($yaml, $over = array()) { return container_compose::build($yaml, ctx($over)); }
/** one service "web" with the given extra lines (indented by four spaces) */
function svc($lines = '', $top = '') { return "services:\n  web:\n    image: nginx:alpine\n".$lines.$top; }

$good = "services:\n  web:\n    image: nginx:alpine\n    ports:\n      - \"127.0.0.1:\${PROXY_PORT}:80\"\n      - \"\${PORT}:9000/udp\"\n    volumes:\n      - ./data:/data\n      - named:/var/lib/x:ro\n      - /anon\n    environment:\n      A: b\n      URL: https://\${DOMAIN}/\n    mem_limit: 256m\n  db:\n    image: postgres:17\n    depends_on: [web]\nvolumes:\n  named:\n";
$r = build($good);
ok($r['errors'] === array() && is_array($r['compose']), 'valid file: no errors ('.implode(' | ', $r['errors']).')');
ok($r['services'] === array('web', 'db') && $r['images'] === array('nginx:alpine', 'postgres:17'), 'valid file: services and images listed');
$data = '/var/www/x/private/containers/d1';
foreach($r['compose']['services'] as $name => $s) {
	ok($s['user'] === '5004:5005', "$name: runs as the user of the website");
	ok($s['cap_drop'] === array('ALL') && $s['security_opt'] === array('no-new-privileges:true'), "$name: no capabilities, no new privileges");
	ok($s['memswap_limit'] === $s['mem_limit'] && $s['pids_limit'] === 512 && $s['restart'] === 'unless-stopped' && $s['logging']['options']['max-size'] === '10m', "$name: memory, swap, process and log limits");
	ok($s['labels']['ispconfig.managed'] === '1' && $s['labels']['ispconfig.deployment'] === '1', "$name: labels of the panel");
	foreach(isset($s['volumes']) ? $s['volumes'] : array() as $v) ok($v['type'] === 'bind' && strpos($v['source'], $data.'/') === 0 && $v['bind']['create_host_path'] === false, "$name: volume ".$v['target'].' lies in the data folder of the deployment');
	foreach(isset($s['ports']) ? $s['ports'] : array() as $p) ok($p['host_ip'] === '127.0.0.1' && in_array(intval($p['published']), array(20000, 20001), true), "$name: port ".$p['target'].' only on 127.0.0.1 and on a port of the panel');
}
$web = $r['compose']['services']['web'];
ok($web['mem_limit'] === '256m' && $r['compose']['services']['db']['mem_limit'] === '512m', 'memory: own value and default');
ok($web['environment'] === array('A' => 'b', 'URL' => 'https://example.org/'), 'environment with the domain filled in');
ok($web['volumes'][1]['read_only'] === true && $web['volumes'][1]['source'] === "$data/volumes/named" && strpos($web['volumes'][2]['source'], "$data/volumes/_anon/web-") === 0, 'named and anonymous volumes become folders of the website');
ok($web['ports'][1]['protocol'] === 'udp' && $web['ports'][1]['host_ip'] === '127.0.0.1', 'a port without address gets the address of the server settings');
ok($r['compose']['networks']['ispc_web'] === array('external' => true, 'name' => 'ispc-web5'), 'network of the website');
ok(count($r['binds']) === 3 && $r['binds'][0] === array('rel' => 'data', 'file' => false), 'folders to create are reported');
$r = build($good, array('bind_ip' => '0.0.0.0'));
ok($r['errors'] === array() && $r['compose']['services']['web']['ports'][1]['host_ip'] === '0.0.0.0' && $r['compose']['services']['web']['ports'][0]['host_ip'] === '127.0.0.1', 'bind address 0.0.0.0 is a server setting, not something the file can ask for');

// ---- what a compose file must not contain
$forbidden = array('privileged: true', 'cap_add: [SYS_ADMIN]', "devices: ['/dev/sda:/dev/sda']", 'device_cgroup_rules: [\'c 1:3 mr\']', 'pid: host', 'network_mode: host',
	'security_opt: [seccomp:unconfined]', 'sysctls: {net.ipv4.ip_forward: 1}', 'userns_mode: host', 'cgroup: host', 'cgroup_parent: x', 'runtime: runc', 'oom_kill_disable: true',
	'oom_score_adj: -500', 'group_add: [docker]', 'ipc: host', 'uts: host', 'env_file: .env', 'extends: {service: x}', 'secrets: [x]', 'ulimits: {nofile: 100000}', 'memswap_limit: -1',
	'mem_swappiness: 100', 'cpuset: "0"', 'gpus: all', 'external_links: [x]', 'volume_driver: x', 'use_api_socket: true', 'post_start: [{command: id}]', 'storage_opt: {size: 100G}');
foreach($forbidden as $line) {
	$r = build(svc("    $line\n"));
	ok(!empty($r['errors']) && $r['compose'] === null, "refused: $line");
}
ok(build(svc("    privileged: false\n"))['errors'] === array(), 'privileged: false is harmless');
// cap_drop of the file is not an error, but it does not decide: the panel sets the list
foreach(array('cap_drop: []', 'cap_drop: [NET_RAW]') as $line) {
	$r = build(svc("    $line\n"));
	ok($r['errors'] === array() && $r['compose']['services']['web']['cap_drop'] === array('ALL'), "$line of the file is ignored, all capabilities stay dropped");
}
$refused = array(
	'build' => svc("    build: .\n"),
	'no image' => "services:\n  web:\n    command: id\n",
	'bad image' => "services:\n  web:\n    image: 'nginx; id'\n",
	'fixed host port' => svc("    ports: ['8080:80']\n"),
	'privileged host port' => svc("    ports: ['80:80']\n"),
	'port without host port' => svc("    ports: ['80']\n"),
	'host ip of the file' => svc("    ports: ['0.0.0.0:\${PORT}:80']\n"),
	'absolute host path' => svc("    volumes: ['/etc:/host']\n"),
	'docker socket' => svc("    volumes: ['/var/run/docker.sock:/var/run/docker.sock']\n"),
	'home path' => svc("    volumes: ['~/x:/data']\n"),
	'path up' => svc("    volumes: ['../x:/data']\n"),
	'path up inside' => svc("    volumes: ['./a/../../x:/data']\n"),
	'target with ..' => svc("    volumes: ['./a:/data/../etc']\n"),
	'relative target' => svc("    volumes: ['./a:data']\n"),
	'volume type' => svc("    volumes: [{type: tmpfs2, target: /x}]\n"),
	'unknown variable' => svc("    environment: {A: '\${HOME}'}\n"),
	'unknown service option' => svc("    frobnicate: 1\n"),
	'unknown top option' => svc('', "secrets:\n  x: {file: /etc/shadow}\n"),
	'user with forced user' => svc("    user: root\n"),
	'memory over the limit' => svc("    mem_limit: 2g\n"),
	'cpus over the limit' => svc("    cpus: 4\n"),
	'two replicas' => svc("    deploy: {replicas: 2}\n"),
	'unknown network' => svc("    networks: [other]\n"),
	'network name of the panel' => svc('', "networks:\n  ispc_web: {}\n"),
	'network driver' => svc('', "networks:\n  n1: {driver: macvlan}\n"),
	'external volume' => svc('', "volumes:\n  v1: {external: true}\n"),
	'volume driver' => svc('', "volumes:\n  v1: {driver: nfs}\n"),
	'config from a host file' => svc('', "configs:\n  c1: {file: /etc/shadow}\n"),
	'config from the host environment' => svc('', "configs:\n  c1: {environment: PATH}\n"),
	'unknown config' => svc("    configs: [missing]\n"),
	'unknown dependency' => svc("    depends_on: [ghost]\n"),
	'host-gateway' => svc("    extra_hosts: ['host.docker.internal:host-gateway']\n"),
	'services as list' => "services:\n  - image: nginx\n",
	'no services' => "services: {}\n",
	'not a mapping' => "- a\n- b\n",
	'yaml error' => "services:\n  web:\n   image: [unclosed\n",
	'service name' => "services:\n  'we b':\n    image: nginx\n",
	'too many services' => "services:\n".implode('', array_map(function($i) { return "  s$i:\n    image: nginx\n"; }, range(1, 21))),
	'too large' => svc("    environment:\n      A: '".str_repeat('x', 66000)."'\n"),
);
foreach($refused as $what => $yaml) {
	$r = build($yaml);
	ok(!empty($r['errors']) && $r['compose'] === null, "refused: $what");
}
// a line break at the end of a value must not slip through ("$" in a pattern matches before it)
ok(!$S::valid_registry_host("ghcr.io\n") && !$S::safe_path("data\n", false) && !$S::safe_path("/data\n", true), 'no line break at the end: registry host and paths');
$nl = array(
	'service name' => "services:\n  \"web\\n\":\n    image: nginx\n",
	'image' => "services:\n  web:\n    image: \"nginx\\n\"\n",
	'volume source' => svc("    volumes: [\"./data\\n:/x\"]\n"),
	'volume target' => svc("    volumes: [\"./data:/x\\n\"]\n"),
	'named volume' => svc("    volumes: [\"vol\\n:/x\"]\n"),
	'network name' => svc('', "networks:\n  \"n1\\n\": {}\n"),
	'volume name' => svc('', "volumes:\n  \"v1\\n\": {}\n"),
	'config name' => svc('', "configs:\n  \"c1\\n\": {content: x}\n"),
	'environment name' => svc("    environment: {\"A\\n\": x}\n"),
	'restart policy' => svc("    restart: \"always\\n\"\n"),
	'port' => svc("    ports: [\"\${PORT}:80\\n\"]\n"),
);
foreach($nl as $what => $yaml) {
	$r = build($yaml);
	ok(!empty($r['errors']) && $r['compose'] === null, "refused with a line break at the end: $what");
}
ok(!empty(build(svc("    volumes: [\"./data:/x\\ty\"]\n"))['errors']), 'refused: control character in a volume target');
// the host port must be one the panel assigned to this deployment
$r = build(svc("    ports: ['\${PORT}:80']\n"), array('host_ports' => array(20000)));
ok(!empty($r['errors']), 'refused: a port variable the panel did not assign');
// anchors must not blow up the file (10^5 nodes from five lines)
$bomb = "x-a: &a [x,x,x,x,x,x,x,x,x,x]\nx-b: &b [*a,*a,*a,*a,*a,*a,*a,*a,*a,*a]\nx-c: &c [*b,*b,*b,*b,*b,*b,*b,*b,*b,*b]\nx-d: &d [*c,*c,*c,*c,*c,*c,*c,*c,*c,*c]\nx-e: &e [*d,*d,*d,*d,*d,*d,*d,*d,*d,*d]\n".svc();
$t0 = microtime(true);
$r = build($bomb);
ok(!empty($r['errors']) && $r['compose'] === null && microtime(true) - $t0 < 5, 'refused: anchors that multiply into a huge file');

// ---- what the administrator may and the customer may not
$r = build(svc("    volumes: ['/srv/shared:/data:ro']\n"), array('is_admin' => true));
ok($r['errors'] === array() && $r['compose']['services']['web']['volumes'][0]['source'] === '/srv/shared' && $r['compose']['services']['web']['volumes'][0]['read_only'] === true, 'administrator: absolute host path');
ok(!empty(build(svc("    volumes: ['/srv/../etc:/data']\n"), array('is_admin' => true))['errors']), 'administrator: but no path with ..');
$r = build(svc("    user: '1000:1000'\n"), array('force_user' => false));
$w = $r['errors'] === array() ? $r['compose']['services']['web'] : array('user' => null, 'cap_drop' => null, 'security_opt' => null);
ok($w['user'] === '1000:1000', 'without the forced user (a setting of the administrator): the user of the file');
ok($w['cap_drop'] === array('NET_RAW', 'MKNOD', 'AUDIT_WRITE', 'SYS_CHROOT', 'SETFCAP') && $w['security_opt'] === array('no-new-privileges:true'), 'without the forced user: reduced capabilities and no new privileges');
foreach(array('privileged: true', 'cap_add: [SYS_ADMIN]', 'pid: host', "volumes: ['/etc:/host']") as $line) ok(!empty(build(svc("    $line\n"), array('force_user' => false))['errors']), "without the forced user still refused: $line");
$r = build(svc("    extra_hosts: ['host.docker.internal:host-gateway']\n"), array('allow_host_gateway' => true));
ok($r['errors'] === array(), 'host-gateway when the server allows it');
$r = build(svc("    mem_limit: 2g\n    cpus: 4\n"), array('mem_max' => 4096, 'cpu_max' => 400));
ok($r['errors'] === array() && $r['compose']['services']['web']['mem_limit'] === '2048m', 'limits of the customer decide');

// ---- inline configs
$r = build(svc("    configs:\n      - source: c1\n        target: /etc/app.conf\n", "configs:\n  c1:\n    content: |\n      key = \${DOMAIN}\n"));
ok($r['errors'] === array() && count($r['configs']) === 1, 'inline config accepted ('.implode(' | ', $r['errors']).')');
if($r['errors'] === array()) {
	$cfg = reset($r['configs']);
	$mount = null;
	foreach($r['compose']['services']['web']['volumes'] as $v) if($v['target'] === '/etc/app.conf') $mount = $v;
	ok($mount !== null && $mount['read_only'] === true, 'inline config is mounted read-only');
	ok($cfg === "key = example.org\n" && preg_match('/^c1-[0-9a-f]{12}$/', key($r['configs'])) === 1, 'inline config: variables filled in, file named after the content');
}

// ================================================================ docker run of a single container
require "$root/server/container_docker.inc.php";
class test_docker extends container_docker {
	public $cfg = array('pids_limit' => 512, 'log_max_size' => '10m', 'allow_image_user' => 'n', 'allow_host_gateway' => 'n', 'port_min' => 20000, 'port_max' => 29999, 'bind_ip' => '127.0.0.1');
	public $admin = false;
	public function server_config($reload = false) { return $this->cfg; }
	public function prepare_volumes($rec, $site, $uid, $gid, &$error) { return array(array('/var/www/x/private/containers/c7/data', '/data', false), array('/var/www/x/private/containers/c7/conf', '/etc/app', true)); }
	public function get_owner($rec) { return array('is_admin' => $this->admin); }
}
$pwent = posix_getpwnam('nobody');
$grent = posix_getgrgid($pwent['gid']);
$site = array('system_user' => 'nobody', 'system_group' => $grent['name']);
function rec($over = array()) {
	return $over + array('container_id' => 7, 'name' => 'web', 'image' => 'nginx:alpine', 'env' => "A=1\nB=x y", 'command' => 'nginx -g "daemon off;"', 'entrypoint' => '',
		'memory_limit' => 256, 'cpu_limit' => 50, 'parent_domain_id' => 5, 'server_id' => 1, 'restart_policy' => 'unless-stopped', 'run_as_site_user' => 'y', 'port_map' => "20000:80/tcp\n20001:53/udp");
}
/** all values that follow the option */
function opt($args, $name) { $out = array(); foreach($args as $i => $a) if($a === $name && isset($args[$i + 1])) $out[] = $args[$i + 1]; return $out; }
$d = new test_docker();
$err = '';
$sp = $d->build_spec(rec(), $site, $err);
ok(is_array($sp) && $err === '', 'single container: spec built ('.$err.')');
$a = $sp['args'];
ok(opt($a, '--user') === array($pwent['uid'].':'.$pwent['gid']) && opt($a, '--cap-drop') === array('ALL') && opt($a, '--security-opt') === array('no-new-privileges'), 'single container: user of the website, no capabilities, no new privileges');
ok(opt($a, '--memory') === array('256m') && opt($a, '--memory-swap') === array('256m') && opt($a, '--cpus') === array('0.50') && opt($a, '--pids-limit') === array('512'), 'single container: memory, swap, CPU and process limits');
ok(opt($a, '--publish') === array('127.0.0.1:20000:80/tcp', '127.0.0.1:20001:53/udp'), 'single container: ports on the bind address of the server');
ok(opt($a, '--mount') === array('type=bind,source=/var/www/x/private/containers/c7/data,target=/data', 'type=bind,source=/var/www/x/private/containers/c7/conf,target=/etc/app,readonly'), 'single container: bind mounts, read-only flag');
ok(!array_intersect($a, array('--privileged', '--cap-add', '--device', '--pid', '--ipc', '--volume', '-v', '--add-host', '--entrypoint', '--userns', '--network=host')), 'single container: no option that opens the host');
ok(in_array('ispconfig.container_id=7', opt($a, '--label'), true) && opt($a, '--restart') === array('unless-stopped') && opt($a, '--log-opt') === array('max-size=10m', 'max-file=3'), 'single container: labels, restart policy, log size');
ok($sp['tail'] === array('nginx:alpine', 'nginx', '-g', 'daemon off;') && $sp['env'] === "A=1\nB=x y\n", 'single container: image and command last, environment as file content');
ok(opt($d->build_spec(rec(array('restart_policy' => 'always; rm -rf /')), $site, $err)['args'], '--restart') === array('unless-stopped'), 'single container: unknown restart policy -> default');
ok(opt($d->build_spec(rec(array('memory_limit' => 1, 'cpu_limit' => 0)), $site, $err)['args'], '--memory') === array('16m'), 'single container: memory has a floor');
foreach(array('name' => 'We b', 'image' => 'nginx; id', 'port_map' => '80:80/tcp', 'env' => 'NOVALUE', 'command' => 'sh -c "open') as $field => $bad) {
	$err = '';
	ok($d->build_spec(rec(array($field => $bad)), $site, $err) === false && $err !== '', "single container: refused, bad $field");
}
$err = '';
ok($d->build_spec(rec(), array('system_user' => 'root', 'system_group' => 'root'), $err) === false && $err !== '', 'single container: never with a system uid');
$err = '';
ok($d->build_spec(rec(), array('system_user' => 'gibt-es-nicht', 'system_group' => 'root'), $err) === false, 'single container: unknown website user');
// "run as website user" off: only for the administrator or when the server allows it
$a = $d->build_spec(rec(array('run_as_site_user' => 'n')), $site, $err)['args'];
ok(opt($a, '--user') === array($pwent['uid'].':'.$pwent['gid']) && opt($a, '--cap-drop') === array('ALL'), 'image user asked by a customer, server does not allow it: still the user of the website');
$d->admin = true;
$a = $d->build_spec(rec(array('run_as_site_user' => 'n')), $site, $err)['args'];
ok(opt($a, '--user') === array() && opt($a, '--cap-drop') === array('NET_RAW', 'MKNOD', 'AUDIT_WRITE', 'SYS_CHROOT', 'SETFCAP') && opt($a, '--security-opt') === array('no-new-privileges'), 'image user for the administrator: reduced capabilities, no new privileges');
$d->admin = false; $d->cfg['allow_image_user'] = 'y';
ok(opt($d->build_spec(rec(array('run_as_site_user' => 'n')), $site, $err)['args'], '--user') === array(), 'image user for customers when the server allows it');
$d->cfg['allow_image_user'] = 'n'; $d->cfg['allow_host_gateway'] = 'y';
ok(opt($d->build_spec(rec(), $site, $err)['args'], '--add-host') === array('host.docker.internal:host-gateway'), 'host-gateway only when the server allows it');
$d->cfg['allow_host_gateway'] = 'n';
ok(opt($d->build_spec(rec(array('entrypoint' => ' /bin/sh ')), $site, $err)['args'], '--entrypoint') === array('/bin/sh'), 'single container: entrypoint is one argument');
$h1 = $d->build_spec(rec(), $site, $err)['hash']; $h2 = $d->build_spec(rec(array('env' => 'A=2')), $site, $err)['hash'];
ok($h1 === $sp['hash'] && $h1 !== $h2, 'single container: the hash changes with the configuration');

// ================================================================ forwarding block of the website
$b = $P::proxy_block('c5', 'http://127.0.0.1:20000/', 3);
$lines = explode("\n", $b);
ok($lines[0] === '# container:proxy begin c5 http://127.0.0.1:20000 snippet=3' && end($lines) === '# container:proxy end', 'block: marker with owner, target and the snippet the website had');
ok(strpos($b, "location ^~ / {\n    proxy_pass http://127.0.0.1:20000;") !== false, 'block: whole website to the container');
ok(blocked_directives($b) === array() && substr_count($b, '{') === substr_count($b, '}'), 'block: nothing ISPConfig 3.3.3 refuses, braces balanced');
ok(blocked_directives($P::default_proxy_directives()) === array() && strpos($P::default_proxy_directives(), 'proxy_set_header X-Forwarded-Proto $scheme;') !== false, 'default proxy directives');
ok(substr_count($b, '##delete##') === 4, 'block: removes the four template locations that would answer instead');
$f = $P::proxy_block_find($b);
ok($f !== null && $f['owner'] === 'c5' && $f['url'] === 'http://127.0.0.1:20000/' && $f['snippet'] === 3 && $f['text'] === $b, 'block: found again');
$f = $P::proxy_block_find($P::proxy_block('d12', 'https://127.0.0.1:20001', 0));
ok($f['owner'] === 'd12' && $f['url'] === 'https://127.0.0.1:20001/' && $f['snippet'] === 0, 'block of a deployment, https target');
$own = "client_max_body_size 50m;\nlocation /api/ {\n    return 204;\n}";
$text = $own."\n".$b."\nadd_header X-Test 1;";
$f = $P::proxy_block_find($text);
ok($f !== null && $f['owner'] === 'c5', 'block: found between the directives of the website');
$rest = $P::proxy_block_remove($text);
ok($rest === $own."\nadd_header X-Test 1;", 'block: removed, the directives of the website stay');
ok($P::proxy_block_remove($rest) === $rest && $P::proxy_block_find($rest) === null, 'block: removing twice changes nothing');
ok($P::proxy_block_remove($b) === '', 'block: alone -> empty directives');
$crlf = str_replace("\n", "\r\n", $text);
ok($P::proxy_block_find($crlf) !== null && strpos($P::proxy_block_remove($crlf), 'container:proxy') === false && strpos($P::proxy_block_remove($crlf), 'add_header X-Test 1;') !== false, 'block: Windows line ends (saved through the panel form)');
foreach(array('', $own, '# container:proxy begin x5 http://a snippet=0'."\nfoo\n".'# container:proxy end', '# container:proxy begin c5 http://a'."\nfoo\n".'# container:proxy end', '  # container:proxy begin c5 http://a snippet=0'."\nfoo\n".'# container:proxy end', '# container:proxy begin c5 http://a snippet=0'."\nfoo") as $no) {
	ok($P::proxy_block_find($no) === null && $P::proxy_block_remove($no) === $no, 'no block: '.json_encode(substr($no, 0, 44)));
}
ok($P::bytes(0) === '0 B' && $P::bytes(1023) === '1.023 B' && $P::bytes(1536) === '1,5 KiB' && $P::bytes(1048576) === '1,0 MiB' && $P::bytes(5 * 1024 * 1024 * 1024) === '5,0 GiB', 'sizes for the panel');

echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
