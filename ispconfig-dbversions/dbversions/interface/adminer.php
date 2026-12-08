<?php
/**
 * ISPConfig-Extension "dbversions" – Adminer für Container-Datenbanken.
 *
 * Wird über adminer_open.php geöffnet (Rechteprüfung im Panel, Zugangsticket als Cookie).
 * Adminer verbindet sich nur mit der Datenbank aus dem Ticket und nur mit den dort zugewiesenen
 * Datenbank-Benutzern; das Passwort des Datenbank-Benutzers muss eingegeben werden.
 * Adminer: https://www.adminer.org/ (Apache License 2.0 / GPL 2), Version siehe lib/adminer/.
 */

function dbv_adminer_deny($msg = 'Keine Berechtigung. Bitte Adminer über Sites → Datenbanken → Status öffnen.') {
	header('HTTP/1.1 403 Forbidden');
	header('Content-Type: text/plain; charset=utf-8');
	die($msg);
}

/** Ticket zur Datenbank-ID aus dem Cookie laden */
function dbv_adminer_target($id) {
	static $cache = array();
	$id = intval($id);
	if(isset($cache[$id])) return $cache[$id];
	$token = isset($_COOKIE['dbv_adminer_'.$id]) ? $_COOKIE['dbv_adminer_'.$id] : '';
	if(!preg_match('/^[a-f0-9]{64}$/', $token)) return $cache[$id] = null;
	$file = __DIR__.'/../../temp/dbv_adminer_'.hash('sha256', $token).'.json';
	if(!is_file($file)) return $cache[$id] = null;
	$t = json_decode(file_get_contents($file), true);
	if(!is_array($t) || intval($t['id']) !== $id || $t['expires'] < time()) return $cache[$id] = null;
	return $cache[$id] = $t;
}

// Datenbank aus dem Treiber-Parameter ("dbv<ID>") bzw. dem Login-Formular
$dbv_id = 0;
$dbv_driver = '';
foreach(array('server', 'pgsql') as $k) {
	if(isset($_GET[$k])) {
		if(!preg_match('/^dbv(\d+)$/', $_GET[$k], $m)) dbv_adminer_deny();
		$dbv_id = intval($m[1]);
		$dbv_driver = $k;
	}
}
foreach(array('sqlite', 'sqlite2', 'oracle', 'mssql', 'mongo', 'elastic', 'clickhouse', 'firebird', 'simpledb') as $k) {
	if(isset($_GET[$k])) dbv_adminer_deny();
}
// Statische Dateien von Adminer (CSS, JavaScript, Bilder) ohne Datenbankbezug
$dbv_static = isset($_GET['file']) && !$dbv_id && !isset($_POST['auth']) && preg_match('/^[a-z0-9_.-]+$/i', $_GET['file']);
if($dbv_static) {
	// nichts zu prüfen, Adminer liefert nur die Datei aus
} elseif(isset($_POST['auth'])) {
	if(!isset($_POST['auth']['server']) || !preg_match('/^dbv(\d+)$/', $_POST['auth']['server'], $m)) dbv_adminer_deny();
	$t = dbv_adminer_target($m[1]);
	if(!$t) dbv_adminer_deny();
	$_POST['auth']['driver'] = $t['driver'];
	$_POST['auth']['db'] = $t['database'];
	unset($_POST['auth']['permanent']);
} else {
	if(!$dbv_id) dbv_adminer_deny();
	$t = dbv_adminer_target($dbv_id);
	if(!$t || $t['driver'] != $dbv_driver) dbv_adminer_deny();
	if(isset($_GET['db']) && $_GET['db'] !== $t['database']) $_GET['db'] = $t['database'];
}

function adminer_object() {
	class dbv_adminer extends \Adminer\Adminer {
		private function target() {
			foreach(array('server', 'pgsql') as $k) {
				if(isset($_GET[$k]) && preg_match('/^dbv(\d+)$/', $_GET[$k], $m)) return dbv_adminer_target($m[1]);
			}
			if(isset($_POST['auth']['server']) && preg_match('/^dbv(\d+)$/', $_POST['auth']['server'], $m)) return dbv_adminer_target($m[1]);
			return null;
		}
		function name() {
			$t = $this->target();
			return 'Adminer'.($t ? ' – '.htmlspecialchars($t['database'].' ('.$t['label'].')') : '');
		}
		function credentials() {
			$t = $this->target();
			if(!$t) return array('', '', '');
			return array($t['host'], $_GET['username'], \Adminer\get_password());
		}
		function login($login, $password) {
			$t = $this->target();
			if(!$t) return 'Keine Berechtigung.';
			if(!in_array($login, $t['users'], true)) return 'Dieser Benutzer gehört nicht zur Datenbank. Zugewiesen: '.implode(', ', $t['users']);
			if($password == '') return 'Bitte das Passwort des Datenbank-Benutzers eingeben.';
			return true;
		}
		function database() {
			$t = $this->target();
			return $t ? $t['database'] : '';
		}
		function databases($flush = true) {
			$t = $this->target();
			return $t ? array($t['database']) : array();
		}
		function loginFormField($name, $heading, $value) {
			$t = $this->target();
			if($name == 'driver') return '<input type="hidden" name="auth[driver]" value="'.htmlspecialchars($t ? $t['driver'] : '').'">';
			if($name == 'server') {
				return $heading.htmlspecialchars($t ? $t['label'].' – '.$t['database'] : '').'<input type="hidden" name="auth[server]" value="'.htmlspecialchars($t ? 'dbv'.$t['id'] : '').'">'."\n";
			}
			if($name == 'db') return '<input type="hidden" name="auth[db]" value="'.htmlspecialchars($t ? $t['database'] : '').'">';
			return parent::loginFormField($name, $heading, $value);
		}
		function permanentLogin($create = false) {
			return '';
		}
		// keine Versionsabfrage bei adminer.org (Updates kommen mit der Extension)
		function verifyVersion() {
			return false;
		}
	}
	return new dbv_adminer;
}

chdir(__DIR__.'/lib/adminer');
include __DIR__.'/lib/adminer/adminer-6.1.2.php';
