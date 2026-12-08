<?php
/*
 * ispc-migrate - any PHP app: files (+ optional database), no app specific changes.
 * Database credentials come from --db-name/--db-user/--db-pass[/--db-host].
 */

final class GenericAdapter extends Adapter {

	public function name() { return 'generic'; }

	public function detect(Source $src) {
		$db = null;
		if($this->opt['db-name'] !== '') {
			$db = array(
				'host' => $this->opt['db-host'] !== '' ? $this->opt['db-host'] : 'localhost',
				'port' => 3306,
				'name' => $this->opt['db-name'],
				'user' => $this->opt['db-user'],
				'pass' => $this->opt['db-pass'],
			);
		}
		return array('version' => '-', 'db' => $db);
	}

	public function webFolder(array $info) { return $this->opt['web-folder']; }

	public function configure(Target $t, array $info, array $ctx) {
		if($info['db']) {
			Log::warn('Generisch: Datenbank-Zugangsdaten in der App-Konfiguration bitte selbst anpassen.');
		}
	}

	public function notes(Target $t, array $info, array $ctx) {
		return $info['db'] ? array('Neue DB-Zugangsdaten: Host localhost, DB '.$ctx['db_name'].', User '.$ctx['db_user'].', Passwort '.$ctx['db_pass']) : array();
	}
}
