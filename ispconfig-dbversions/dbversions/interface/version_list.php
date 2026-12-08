<?php
/**
 * ISPConfig-Extension "dbversions" – eigene (exakte) Versionen, z. B. PostgreSQL 16.8 oder MySQL 8.4.3 (nur Admin)
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/dbversions_panel.inc.php';
dbversions_panel::init();

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Allowed for administrators only.');
$app->uses('tpl');
$de = $_SESSION['s']['language'] == 'de';
$errors = array();
$msg = '';

if(isset($_POST['action'])) {
	$app->auth->csrf_token_check();
	if($_POST['action'] == 'add') {
		$engine = isset($_POST['engine']) ? $_POST['engine'] : '';
		$version = trim(isset($_POST['version']) ? $_POST['version'] : '');
		$label = trim(isset($_POST['label']) ? $_POST['label'] : '');
		$eol = trim(isset($_POST['eol']) ? $_POST['eol'] : '');
		if(!dbversions_catalog::valid_version($engine, $version)) {
			$errors[] = $de ? 'Ungültige Version. Beispiele: MySQL 8.4.3, MariaDB 10.11.9, PostgreSQL 16.8 (PostgreSQL ab 9.2, MySQL ab 5.5, MariaDB ab 5.5).' : 'Invalid version. Examples: MySQL 8.4.3, MariaDB 10.11.9, PostgreSQL 16.8.';
		} else {
			$key = dbversions_catalog::make_key($engine, $version);
			if($key === null) $errors[] = $de ? 'Versionsangabe zu lang.' : 'Version too long.';
			elseif(dbversions_catalog::get($key)) $errors[] = $de ? 'Diese Version gibt es bereits.' : 'This version already exists.';
		}
		if($label !== '' && !preg_match('/^[\p{L}\p{N} .()+_-]{2,64}$/u', $label)) $errors[] = $de ? 'Bezeichnung: 2–64 Zeichen, Buchstaben, Ziffern, Leerzeichen, . ( ) + - _' : 'Label: 2–64 characters.';
		if($eol !== '' && !preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $eol)) $errors[] = $de ? 'Support-Ende im Format JJJJ-MM.' : 'Support end as YYYY-MM.';
		if(!$errors) {
			$app->db->query("INSERT INTO dbversions_version (engine, version, label, eol, created) VALUES (?, ?, ?, ?, ?)", $engine, $version, $label, $eol, time());
			if(!empty($_POST['enable'])) {
				foreach($app->db->queryAllRecords("SELECT server_id, versions FROM dbversions_server WHERE enabled = 'y'") as $srv) {
					$list = array_filter(explode(',', (string)$srv['versions']));
					if(!in_array($key, $list)) $list[] = $key;
					$app->db->query("UPDATE dbversions_server SET versions = ? WHERE server_id = ?", implode(',', $list), $srv['server_id']);
					dbversions_panel::remote_action($srv['server_id'], 'dbv_pull', array());
				}
			}
			$msg = $de ? 'Version angelegt. Das Image wird auf den freigeschalteten Servern geladen; Fehler (z. B. Tag nicht vorhanden) stehen danach unter Datenbank-Versionen beim Server.' : 'Version added. The image is pulled on the enabled servers; errors (e.g. tag not found) are shown with the server.';
			dbversions_panel::reset();
		}
	} elseif($_POST['action'] == 'delete') {
		$vid = intval($_POST['version_id']);
		$row = $app->db->queryOneRecord("SELECT * FROM dbversions_version WHERE version_id = ?", $vid);
		if($row) {
			$key = dbversions_catalog::make_key($row['engine'], $row['version']);
			$used = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM web_database WHERE type = ?", $key);
			if($used['n'] > 0) {
				$errors[] = ($de ? 'Die Version wird noch von %d Datenbank(en) verwendet.' : 'The version is still used by %d database(s).');
				$errors[count($errors) - 1] = sprintf($errors[count($errors) - 1], $used['n']);
			} else {
				$app->db->query("DELETE FROM dbversions_version WHERE version_id = ?", $vid);
				foreach($app->db->queryAllRecords("SELECT server_id, versions FROM dbversions_server") as $srv) {
					$list = array_values(array_diff(array_filter(explode(',', (string)$srv['versions'])), array($key)));
					$app->db->query("UPDATE dbversions_server SET versions = ? WHERE server_id = ?", implode(',', $list), $srv['server_id']);
				}
				$msg = $de ? 'Version gelöscht.' : 'Version deleted.';
				dbversions_panel::reset();
			}
		}
	}
}

$rows = array();
foreach($app->db->queryAllRecords("SELECT * FROM dbversions_version ORDER BY engine, version") as $r) {
	$key = dbversions_catalog::make_key($r['engine'], $r['version']);
	$v = dbversions_catalog::get($key);
	$used = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM web_database WHERE type = ?", $key);
	$rows[] = array('version_id' => $r['version_id'], 'label' => dbversions_panel::h($v ? $v['label'] : $key), 'image' => dbversions_panel::h($v ? $v['image'] : ''),
		'eol' => dbversions_panel::h($r['eol']), 'used' => intval($used['n']), 'deletable' => $used['n'] == 0 ? 1 : 0);
}

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', ISPC_WEB_PATH.'/dbversions/templates/dbv_version_list.htm');
$app->tpl->setLoop('records', $rows);
$app->tpl->setVar('msg', $msg, true);
$app->tpl->setVar('error', $errors ? implode('<br />', array_map(array('dbversions_panel', 'h'), $errors)) : '');
$app->tpl->setVar($de ? array(
	'title_txt' => 'Eigene Datenbank-Versionen', 'intro_txt' => 'Exakte Versionen zusätzlich zu den mitgelieferten (die immer die neueste Patch-Version einer Reihe laden), z. B. für Anwendungen, die eine bestimmte Version voraussetzen. Das Image ist immer das offizielle (mysql:8.4.3, mariadb:10.11.9, postgres:16.8-alpine). Ein Upgrade innerhalb der Reihe (16.8 → 16) ist im Datenbank-Formular möglich.',
	'engine_txt' => 'Datenbank', 'version_txt' => 'Version', 'label_txt' => 'Bezeichnung (optional)', 'eol_txt' => 'Support-Ende (optional, JJJJ-MM)', 'enable_txt' => 'auf allen freigeschalteten Servern anbieten',
	'add_txt' => 'Version anlegen', 'image_txt' => 'Image', 'used_txt' => 'Datenbanken', 'delete_txt' => 'Löschen', 'none_txt' => 'Noch keine eigenen Versionen.', 'back_txt' => 'Zurück',
) : array(
	'title_txt' => 'Custom database versions', 'intro_txt' => 'Exact versions in addition to the built-in ones (which always pull the latest patch release of a series). The image is always the official one (mysql:8.4.3, mariadb:10.11.9, postgres:16.8-alpine).',
	'engine_txt' => 'Database', 'version_txt' => 'Version', 'label_txt' => 'Label (optional)', 'eol_txt' => 'Support end (optional, YYYY-MM)', 'enable_txt' => 'offer on all enabled servers',
	'add_txt' => 'Add version', 'image_txt' => 'Image', 'used_txt' => 'Databases', 'delete_txt' => 'Delete', 'none_txt' => 'No custom versions yet.', 'back_txt' => 'Back',
));
$csrf = $app->auth->csrf_token_get('dbversions_versions');
$app->tpl->setVar('_csrf_id', $csrf['csrf_id']);
$app->tpl->setVar('_csrf_key', $csrf['csrf_key']);
$app->tpl_defaults();
$app->tpl->pparse();
