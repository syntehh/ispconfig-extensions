<?php
/**
 * ISPConfig-Extension "dbversions" – Server-Einstellungen (nur Admin)
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/dbversions_panel.inc.php';
dbversions_panel::init();

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Allowed for administrators only.');

$app->uses('tpl');
$de = $_SESSION['s']['language'] == 'de';
$id = isset($_REQUEST['id']) ? intval($_REQUEST['id']) : 0;
$server = $app->db->queryOneRecord("SELECT * FROM server WHERE server_id = ?", $id);
if(!$server) $app->error('Server not found.');
$app->db->query("INSERT IGNORE INTO dbversions_server (server_id, versions) VALUES (?, ?)", $id, implode(',', dbversions_catalog::default_versions()));
$row = $app->db->queryOneRecord("SELECT * FROM dbversions_server WHERE server_id = ?", $id);

$errors = array();
$msg = '';
if(isset($_POST['save'])) {
	$app->auth->csrf_token_check();
	$in = array(
		'enabled' => isset($_POST['enabled']) && $_POST['enabled'] == 'y' ? 'y' : 'n',
		'port_min' => intval($_POST['port_min']),
		'port_max' => intval($_POST['port_max']),
		'bind_ip' => trim($_POST['bind_ip']),
		'remote_enabled' => isset($_POST['remote_enabled']) && $_POST['remote_enabled'] == 'y' ? 'y' : 'n',
		'remote_ip' => trim($_POST['remote_ip']),
		'firewall' => isset($_POST['firewall']) && $_POST['firewall'] == 'y' ? 'y' : 'n',
		'memory_default' => intval($_POST['memory_default']),
		'memory_max' => intval($_POST['memory_max']),
		'cpu_limit' => round(floatval(str_replace(',', '.', $_POST['cpu_limit'])), 2),
		'data_dir' => rtrim(trim($_POST['data_dir']), '/'),
		'backup_dir' => rtrim(trim($_POST['backup_dir']), '/'),
		'backup_keep_manual' => intval($_POST['backup_keep_manual']),
		'docker_bin' => trim($_POST['docker_bin']),
		'image_registry' => trim(isset($_POST['image_registry']) ? $_POST['image_registry'] : '', " /\t"),
	);
	$versions = array();
	if(isset($_POST['versions']) && is_array($_POST['versions'])) foreach($_POST['versions'] as $k) if(dbversions_catalog::get($k)) $versions[] = $k;
	$in['versions'] = implode(',', $versions);

	if($in['port_min'] < 1024 || $in['port_max'] > 65535 || $in['port_min'] > $in['port_max']) $errors[] = $de ? 'Port-Bereich ungültig (1024–65535).' : 'Invalid port range (1024–65535).';
	if(!filter_var($in['bind_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $errors[] = $de ? 'Lokale Bind-Adresse ist keine IPv4-Adresse.' : 'Local bind address is not an IPv4 address.';
	if($in['remote_ip'] !== '' && !filter_var($in['remote_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $errors[] = $de ? 'IP für Fremdzugriff ist keine IPv4-Adresse.' : 'Remote access IP is not an IPv4 address.';
	if($in['memory_default'] < 256 || $in['memory_max'] < $in['memory_default']) $errors[] = $de ? 'RAM: Standard mindestens 256 MB, Maximum mindestens Standard.' : 'Memory: default at least 256 MB, maximum at least default.';
	if($in['cpu_limit'] < 0 || $in['cpu_limit'] > 256) $errors[] = $de ? 'CPU-Limit ungültig.' : 'Invalid CPU limit.';
	foreach(array('data_dir', 'backup_dir', 'docker_bin') as $k) {
		if(!preg_match('~^/[a-zA-Z0-9/._-]+$~', $in[$k]) || strpos($in[$k], '..') !== false || in_array($in[$k], array('/', '/etc', '/usr', '/var', '/root', '/home', '/bin', '/var/www'))) $errors[] = $k.': '.($de ? 'ungültiger Pfad.' : 'invalid path.');
	}
	if($in['image_registry'] !== '' && !preg_match('~^[a-z0-9.-]+(:\d+)?(/[a-z0-9._-]+)*$~', $in['image_registry'])) $errors[] = $de ? 'Registry: z. B. mirror.gcr.io/library (ohne https://).' : 'Registry: e.g. mirror.gcr.io/library (without https://).';
	if($in['backup_keep_manual'] < 1 || $in['backup_keep_manual'] > 100) $in['backup_keep_manual'] = 5;
	// Pfade dürfen nicht geändert werden, solange Datenbanken existieren
	$n = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM dbversions_database WHERE server_id = ?", $id);
	if($n['n'] > 0 && ($in['data_dir'] != $row['data_dir'])) $errors[] = $de ? 'Das Datenverzeichnis kann nicht geändert werden, solange Container-Datenbanken auf dem Server existieren.' : 'The data directory cannot be changed while container databases exist on the server.';
	if($n['n'] > 0) {
		$out = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM dbversions_database WHERE server_id = ? AND (host_port < ? OR host_port > ?)", $id, $in['port_min'], $in['port_max']);
		if($out['n'] > 0) $errors[] = $de ? 'Bestehende Datenbanken nutzen Ports außerhalb des neuen Bereichs.' : 'Existing databases use ports outside the new range.';
	}
	if(!$errors) {
		$sets = array(); $params = array();
		foreach($in as $k => $v) { $sets[] = '`'.$k.'` = ?'; $params[] = $v; }
		$params[] = $id;
		$app->db->query("UPDATE dbversions_server SET ".implode(', ', $sets)." WHERE server_id = ?", ...$params);
		// Images der freigeschalteten Versionen vorab laden; Datenbanken mit geänderten Einstellungen passt der Monitor an
		if($in['enabled'] == 'y' && $versions) dbversions_panel::remote_action($id, 'dbv_pull', array());
		$msg = $de ? 'Gespeichert. Images der freigeschalteten Versionen werden im Hintergrund geladen.' : 'Saved. Images of the enabled versions are being pulled in the background.';
		$row = $app->db->queryOneRecord("SELECT * FROM dbversions_server WHERE server_id = ?", $id);
	} else {
		$row = array_merge($row, $in);
	}
}

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', ISPC_WEB_PATH.'/dbversions/templates/dbv_server_edit.htm');

$enabled = array_filter(explode(',', (string)$row['versions']));
$images = json_decode((string)$row['images'], true) ?: array();
$groups = array();
$now = date('Y-m');
foreach(dbversions_catalog::versions() as $k => $v) {
	$eol = '';
	$past = $v['eol'] !== '' && $v['eol'] < $now;
	if($v['eol'] !== '') { $ts = strtotime($v['eol'].'-01'); $eol = ($past ? ($de ? 'ohne Support seit ' : 'unsupported since ') : ($de ? 'Support bis ' : 'support until ')).date('m/Y', $ts); }
	$e = $v['engine'];
	if(!isset($groups[$e])) $groups[$e] = array('engine' => $e, 'engine_label' => dbversions_catalog::$engines[$e], 'items' => array(), 'count' => 0, 'checked_count' => 0);
	$f = dbversions_catalog::features($v);
	$checked = in_array($k, $enabled);
	$err = isset($images['_errors'][$k]) && !isset($images[$k]) ? $images['_errors'][$k] : '';
	$groups[$e]['items'][] = array('key' => $k, 'label' => dbversions_panel::h($v['label']), 'image' => dbversions_panel::h($v['image']), 'checked' => $checked ? 'checked="checked"' : '',
		'eol' => $eol, 'eol_past' => $past ? 1 : 0, 'supported' => $past ? 0 : 1, 'pulled' => isset($images[$k]) ? 1 : 0, 'custom' => $v['custom'] ? 1 : 0,
		'no_tls' => $f['tls'] ? 0 : 1, 'pull_error' => dbversions_panel::h($err));
	$groups[$e]['count']++;
	if($checked) $groups[$e]['checked_count']++;
}
$vers = array_values($groups);
$app->tpl->setLoop('version_groups', $vers);
$app->tpl->setVar('rate_limited', !empty($images['_errors']['_limit']) ? 1 : 0);
foreach(array('port_min', 'port_max', 'bind_ip', 'remote_ip', 'memory_default', 'memory_max', 'cpu_limit', 'data_dir', 'backup_dir', 'backup_keep_manual', 'docker_bin', 'image_registry') as $k) $app->tpl->setVar($k, $row[$k], true);
foreach(array('enabled', 'remote_enabled', 'firewall') as $k) $app->tpl->setVar($k.'_checked', $row[$k] == 'y' ? 'checked="checked"' : '');
$app->tpl->setVar('id', $id);
$app->tpl->setVar('server_name', $server['server_name'], true);
$app->tpl->setVar('docker_state', $row['docker_version'] ? 'Docker '.$row['docker_version'].($row['gateway_ip'] ? ', Gateway '.$row['gateway_ip'] : '') : ($de ? 'Docker auf dem Server nicht erreichbar oder noch keine Meldung (der Monitor meldet sich minütlich).' : 'Docker not reachable on the server or no report yet (the monitor reports every minute).'), true);
$app->tpl->setVar('docker_ok', $row['docker_version'] ? 1 : 0);
$app->tpl->setVar('msg', $msg, true);
$app->tpl->setVar('error', $errors ? implode('<br />', array_map(array('dbversions_panel', 'h'), $errors)) : '');
$ip = $app->db->queryOneRecord("SELECT ip_address FROM server_ip WHERE server_id = ? AND ip_type = 'IPv4' ORDER BY server_ip_id LIMIT 1", $id);
$app->tpl->setVar('server_ip_hint', $ip ? $ip['ip_address'] : '', true);

$t = $de ? array(
	'title_txt' => 'Datenbank-Versionen', 'enabled_txt' => 'Container-Datenbanken erlauben', 'versions_txt' => 'Angebotene Versionen',
	'versions_help' => 'Kunden sehen nur angehakte Versionen. Bestehende Datenbanken laufen weiter, auch wenn ihre Version abgewählt wird.',
	'ports_txt' => 'Port-Bereich', 'bind_ip_txt' => 'Lokale Bind-Adresse', 'bind_ip_help' => 'Websites verbinden sich über diese Adresse (Standard 127.0.0.1).',
	'remote_enabled_txt' => 'Fremdzugriff erlauben', 'remote_ip_txt' => 'IP für Fremdzugriff', 'remote_ip_help' => 'Öffentliche IPv4 des Servers. Leer = erste IPv4 aus den Server-IP-Adressen',
	'firewall_txt' => 'Firewall-Regeln für IP-Listen', 'firewall_help' => 'Bei eingetragenen Remote-IPs lässt eine eigene iptables-Kette (in DOCKER-USER) nur diese Absender zum Datenbank-Port durch.',
	'memory_default_txt' => 'RAM pro Datenbank (Standard)', 'memory_max_txt' => 'RAM pro Datenbank (Maximum)', 'cpu_limit_txt' => 'CPU-Limit pro Datenbank', 'cpu_limit_help' => 'Anzahl CPUs, 0 = unbegrenzt',
	'data_dir_txt' => 'Datenverzeichnis', 'backup_dir_txt' => 'Backup-Verzeichnis', 'backup_keep_manual_txt' => 'Manuelle Backups behalten', 'docker_bin_txt' => 'Docker-Programm',
	'docker_txt' => 'Docker', 'pulled_txt' => 'geladen', 'not_pulled_txt' => 'wird beim ersten Anlegen geladen', 'btn_save_txt' => 'Speichern', 'btn_cancel_txt' => 'Abbrechen',
	'select_all_txt' => 'alle', 'select_supported_txt' => 'nur mit Support', 'select_none_txt' => 'keine', 'custom_txt' => 'eigene Version', 'no_tls_txt' => 'ohne TLS',
	'eol_warn_txt' => 'Versionen ohne Hersteller-Support erhalten keine Sicherheitsupdates mehr. Nur für Altanwendungen freischalten.',
	'registry_txt' => 'Image-Registry (optional)', 'registry_help' => 'Leer = Docker Hub. Gegen das Pull-Limit von Docker Hub für anonyme Zugriffe z. B. mirror.gcr.io/library eintragen oder auf dem Server einmal docker login ausführen. Änderung erstellt die Container neu (Daten bleiben).',
	'rate_limit_txt' => 'Docker Hub hat das Laden abgebrochen (Pull-Limit erreicht). Später erneut speichern, docker login ausführen oder eine Registry eintragen.',
	'pull_error_txt' => 'Fehler beim Laden', 'custom_versions_txt' => 'Eigene Versionen verwalten',
) : array(
	'title_txt' => 'Database versions', 'enabled_txt' => 'Allow container databases', 'versions_txt' => 'Offered versions',
	'versions_help' => 'Clients only see checked versions. Existing databases keep running when their version is unchecked.',
	'ports_txt' => 'Port range', 'bind_ip_txt' => 'Local bind address', 'bind_ip_help' => 'Websites connect via this address (default 127.0.0.1).',
	'remote_enabled_txt' => 'Allow remote access', 'remote_ip_txt' => 'Remote access IP', 'remote_ip_help' => 'Public IPv4 of the server. Empty = first IPv4 of the server IP addresses',
	'firewall_txt' => 'Firewall rules for IP lists', 'firewall_help' => 'If remote IPs are set, a dedicated iptables chain (in DOCKER-USER) only lets these senders reach the database port.',
	'memory_default_txt' => 'Memory per database (default)', 'memory_max_txt' => 'Memory per database (maximum)', 'cpu_limit_txt' => 'CPU limit per database', 'cpu_limit_help' => 'Number of CPUs, 0 = unlimited',
	'data_dir_txt' => 'Data directory', 'backup_dir_txt' => 'Backup directory', 'backup_keep_manual_txt' => 'Keep manual backups', 'docker_bin_txt' => 'Docker binary',
	'docker_txt' => 'Docker', 'pulled_txt' => 'pulled', 'not_pulled_txt' => 'pulled on first use', 'btn_save_txt' => 'Save', 'btn_cancel_txt' => 'Cancel',
	'select_all_txt' => 'all', 'select_supported_txt' => 'supported only', 'select_none_txt' => 'none', 'custom_txt' => 'custom version', 'no_tls_txt' => 'no TLS',
	'eol_warn_txt' => 'Versions without vendor support no longer receive security updates. Enable them only for legacy applications.',
	'registry_txt' => 'Image registry (optional)', 'registry_help' => 'Empty = Docker Hub. Against the Docker Hub pull limit for anonymous access enter e.g. mirror.gcr.io/library or run docker login on the server once. Changing it recreates the containers (data is kept).',
	'rate_limit_txt' => 'Docker Hub aborted the download (pull limit reached). Save again later, run docker login or set a registry.',
	'pull_error_txt' => 'Pull error', 'custom_versions_txt' => 'Manage custom versions',
);
$app->tpl->setVar($t);
$csrf = $app->auth->csrf_token_get('dbversions_server');
$app->tpl->setVar('_csrf_id', $csrf['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf['csrf_key']);
$app->tpl_defaults();
$app->tpl->pparse();
