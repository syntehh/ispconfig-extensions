<?php
/**
 * ISPConfig-Extension "dbversions" – minütlicher Monitor.
 *
 * - arbeitet die Warteschlange ab (Backup, Wiederherstellung, Update, Images laden)
 * - Selbstheilung: fehlende/geänderte Container neu erstellen, gestoppte starten
 * - Schutz vor kaputten Einstellungen: startet ein Container nach einer Änderung nicht, wird er
 *   ohne die Datenbank-Einstellungen neu erstellt und der Fehler im Panel angezeigt
 * - Status, Größe, Quota, Logs, nächtliche Backups und Updates
 */

class cronjob_dbversions_monitor extends cronjob {

	protected $_schedule = '* * * * *';
	protected $_run_at_new = true;
	protected $_max_runtime = 86400;

	/** @var dbversions_driver */
	private $drv = null;

	public function onRunJob() {
		global $app, $conf;

		if(!is_file(SCRIPT_PATH.'/lib/dbversions/dbversions_driver.inc.php')) return parent::onRunJob();
		require_once SCRIPT_PATH.'/lib/dbversions/dbversions_driver.inc.php';

		$srv = $app->dbmaster->queryOneRecord("SELECT * FROM dbversions_server WHERE server_id = ?", $conf['server_id']);
		if(!$srv) return parent::onRunJob();
		$this->drv = new dbversions_driver($srv);
		$drv = $this->drv;

		// Server-Informationen melden (auch wenn noch nicht freigeschaltet: zeigt im Panel, ob Docker läuft)
		$docker = $drv->docker_ok();
		$report = array('docker_version' => $docker ?: '', 'last_seen' => time());
		if($docker && $srv['enabled'] == 'y') {
			try { $report['gateway_ip'] = $drv->ensure_network(); } catch(Exception $e) { $app->log('dbversions: '.$e->getMessage(), LOGLEVEL_WARN); }
			// vorhandene Images in einem Aufruf (statt docker image inspect je Version)
			$have = array();
			list($rc, $out) = $drv->docker(array('images', '--no-trunc', '--format', '{{.Repository}}:{{.Tag}} {{.ID}}'), null, null, 60);
			if($rc == 0) foreach(preg_split('/\n/', trim($out)) as $l) { $p = explode(' ', trim($l)); if(count($p) == 2) $have[$p[0]] = $p[1]; }
			$images = array();
			foreach(dbversions_catalog::versions() as $k => $v) {
				$ref = $drv->image_ref($v['image']);
				foreach(array($ref, 'docker.io/library/'.$ref, 'library/'.$ref) as $cand) {
					if(isset($have[$cand])) { $images[$k] = substr($have[$cand], 7, 12); break; }
				}
			}
			$prev = json_decode((string)$srv['images'], true);
			if(is_array($prev) && !empty($prev['_errors'])) {
				// Fehler für inzwischen vorhandene Images verwerfen
				$errs = array();
				foreach($prev['_errors'] as $k => $e) if($k !== '_limit' && !isset($images[$k])) $errs[$k] = $e;
				if($errs && !empty($prev['_errors']['_limit'])) $errs['_limit'] = 1;
				if($errs) $images['_errors'] = $errs;
			}
			$report['images'] = json_encode($images);
		}
		$app->dbmaster->query("UPDATE dbversions_server SET docker_version = ?, gateway_ip = IF(? = '', gateway_ip, ?), images = IFNULL(?, images), last_seen = ? WHERE server_id = ?",
			$report['docker_version'], isset($report['gateway_ip']) ? $report['gateway_ip'] : '', isset($report['gateway_ip']) ? $report['gateway_ip'] : '', isset($report['images']) ? $report['images'] : null, time(), $conf['server_id']);

		if(!$docker || $srv['enabled'] != 'y') return parent::onRunJob();
		if(!$drv->lock()) return parent::onRunJob();

		try {
			$this->process_jobs();
			$this->check_databases();
			$this->remove_orphans();
			$drv->firewall();
		} catch(Exception $e) {
			$app->log('dbversions monitor: '.$e->getMessage(), LOGLEVEL_WARN);
		}
		$drv->unlock();

		parent::onRunJob();
	}

	// ------------------------------------------------------------------ Warteschlange

	private function process_jobs() {
		global $app;
		$drv = $this->drv;
		$dir = $drv->base_dir().'/jobs';
		if(!is_dir($dir)) return;
		$files = glob($dir.'/*.json');
		sort($files);
		foreach($files as $f) {
			$job = json_decode(file_get_contents($f), true);
			unlink($f);
			if(!is_array($job) || empty($job['job'])) continue;
			$id = isset($job['database_id']) ? intval($job['database_id']) : 0;
			$drv->errors = array();
			$msg = '';
			try {
				switch($job['job']) {
					case 'pull':
						// nur fehlende Images laden (schont das Pull-Limit von Docker Hub), Fehler je Version melden
						$enabled = array_filter(explode(',', (string)$drv->server['versions']));
						$errs = array();
						foreach($enabled as $k) {
							$v = dbversions_catalog::get($k);
							if(!$v) continue;
							try { $drv->ensure_image($drv->image_ref($v['image'])); }
							catch(Exception $e) {
								$errs[$k] = mb_substr($e->getMessage(), 0, 300);
								$app->log('dbversions: '.$e->getMessage(), LOGLEVEL_WARN);
								if(stripos($e->getMessage(), 'toomanyrequests') !== false) { $errs['_limit'] = 1; break; }
							}
						}
						$row = $app->dbmaster->queryOneRecord("SELECT images FROM dbversions_server WHERE server_id = ?", $drv->server['server_id']);
						$img = json_decode((string)$row['images'], true);
						if(!is_array($img)) $img = array();
						$img['_errors'] = $errs;
						$app->dbmaster->query("UPDATE dbversions_server SET images = ? WHERE server_id = ?", json_encode($img), $drv->server['server_id']);
						continue 2;
					case 'backup':
						$b = $drv->backup($id, 'manual');
						$msg = $b ? 'Backup erstellt.' : implode(' ', $drv->errors);
						break;
					case 'restore':
						$ok = $drv->restore($id, $job['backup_id']);
						$msg = $ok ? 'Backup wurde eingespielt. Der vorherige Stand ist als Backup „restore“ gesichert.' : implode(' ', $drv->errors);
						break;
					case 'bdelete':
						$row = $app->dbmaster->queryOneRecord("SELECT * FROM dbversions_backup WHERE backup_id = ? AND database_id = ? AND server_id = ?", $job['backup_id'], $id, $drv->server['server_id']);
						if($row) { $drv->delete_backup($row); $msg = 'Backup gelöscht.'; } else $msg = 'Backup nicht gefunden.';
						break;
					case 'bexport':
						$ok = $drv->export_backup($id, $job['backup_id']);
						$msg = $ok ? 'Backup liegt jetzt in der Website unter private/db-backups/ (per SFTP abrufbar).' : implode(' ', $drv->errors);
						break;
					case 'update':
						$r = $drv->update_image($id, 'update');
						$msg = $r == 'unchanged' ? 'Das Image ist bereits aktuell.' : ($r == 'updated' ? 'Datenbank wurde aktualisiert und neu gestartet.' : implode(' ', $drv->errors));
						break;
				}
			} catch(Exception $e) {
				$msg = $e->getMessage();
			}
			if($id > 0) $drv->set_status($id, array('action_msg' => $msg, 'action_time' => time()));
		}
	}

	// ------------------------------------------------------------------ Datenbanken prüfen

	private function check_databases() {
		global $app, $conf;
		$drv = $this->drv;
		$rows = $app->db->queryAllRecords("SELECT d.database_id, d.type, d.active, d.database_name, d.database_quota, d.backup_interval, v.update_schedule, v.settings FROM web_database d JOIN dbversions_database v ON v.database_id = d.database_id WHERE d.server_id = ?", $conf['server_id']);
		$stats = $this->stats();
		$sizes = array();
		$hour = intval(date('G'));
		foreach($rows as $r) {
			if(!dbversions_catalog::is_container_type($r['type'])) continue;
			$id = intval($r['database_id']);
			$drv->errors = array();
			try {
				$ctx = $drv->context($id);
				if(!$ctx) continue;
				$status = $app->dbmaster->queryOneRecord("SELECT * FROM dbversions_status WHERE database_id = ?", $id);
				if(!$status) $status = array('last_error' => '', 'quota_exceeded' => 'n', 'size_bytes' => 0, 'last_update' => 0, 'pending' => '');
				$state = $drv->state_get($id);
				$st = $drv->inspect($id);
				$upd = array();

				if($r['active'] != 'y') {
					if($st['running']) $drv->docker(array('stop', '-t', '120', $drv->cname($id)), null, null, 180);
					$drv->set_status($id, array('state' => 'inactive', 'health' => '', 'mem_bytes' => 0, 'cpu_percent' => 0));
					continue;
				}

				// Selbstheilung und verpasste Änderungen
				$settings_hash = md5((string)$r['settings']);
				$bad = isset($state['bad_settings']) && $state['bad_settings'] === $settings_hash;
				$spec = $drv->spec($ctx, !$bad);
				if(!$st['exists'] || $st['spec'] !== $spec['hash']) {
					$app->log('dbversions: Datenbank '.$id.' wird '.($st['exists'] ? 'an die Einstellungen angepasst' : 'neu erstellt'), DBV_LOG_INFO);
					$drv->apply($id, array('wait' => 20, 'no_settings' => $bad));
					$st = $drv->inspect($id);
					$state = $drv->state_get($id);
				} elseif(!$st['running'] && in_array($st['status'], array('exited', 'created'))) {
					$drv->docker(array('start', $drv->cname($id)), null, null, 120);
					$st = $drv->inspect($id);
				}

				// Nach einer Änderung: startet der Container nicht, ohne Einstellungen neu erstellen
				if(!empty($state['verify_until'])) {
					$crashing = $st['status'] == 'restarting' || ($st['status'] == 'exited' && $st['exit_code'] != 0) || $st['restarts'] >= 2 || $st['oom'];
					if($crashing && trim((string)$r['settings']) !== '' && !$bad) {
						$log = $drv->logs($id, 40);
						$drv->state_set($id, array('bad_settings' => $settings_hash, 'verify_until' => 0));
						$app->log('dbversions: Datenbank '.$id.' startet mit den Einstellungen nicht, Rückfall ohne Einstellungen', LOGLEVEL_WARN);
						$drv->apply($id, array('wait' => 30, 'no_settings' => true, 'force_recreate' => true));
						$drv->set_status($id, array('last_error' => 'Die Datenbank startete mit den neuen Datenbank-Einstellungen nicht ('.($st['oom'] ? 'Speicher reicht nicht' : 'Exit '.$st['exit_code']).'). Sie läuft jetzt ohne diese Einstellungen. Auszug aus dem Log:'."\n".$this->error_lines($log)));
						$st = $drv->inspect($id);
					} elseif($st['running'] && $st['health'] == 'healthy') {
						$drv->state_set($id, array('verify_until' => 0, 'good_settings' => $settings_hash));
					} elseif(time() > $state['verify_until'] + 900) {
						$drv->state_set($id, array('verify_until' => 0));
					}
				}

				$upd['state'] = $st['exists'] ? $st['status'] : 'missing';
				$upd['health'] = $st['health'];
				$cname = $drv->cname($id);
				$upd['mem_bytes'] = isset($stats[$cname]) ? $stats[$cname]['mem'] : 0;
				$upd['mem_limit'] = isset($stats[$cname]) ? $stats[$cname]['limit'] : 0;
				$upd['cpu_percent'] = isset($stats[$cname]) ? $stats[$cname]['cpu'] : 0;
				$upd['image_id'] = $st['image_id'] ? substr($st['image_id'], 7, 12) : '';

				$ready = $st['running'] && ($st['health'] == 'healthy' || ($st['health'] == 'starting' && $drv->ping($ctx)));
				if($ready) {
					if(!empty($state['run_upgrade'])) $drv->run_upgrade_tool($ctx);
					if(!empty($status['pending']) || !isset($state['synced'])) $drv->sync($ctx, true);
					else $drv->sync($ctx);
					if(!is_file($drv->db_dir($id).'/data/.dbv_initialized')) touch($drv->db_dir($id).'/data/.dbv_initialized');
					// Größe alle 5 Minuten, Version stündlich oder nach Image-Wechsel
					if(empty($state['size_time']) || time() - $state['size_time'] >= 300) {
						$size = $drv->size($ctx);
						if($size !== null) { $upd['size_bytes'] = $size; $drv->state_set($id, array('size_time' => time())); }
					}
					if(empty($state['version_time']) || time() - $state['version_time'] >= 3600 || (isset($state['version_image']) && $state['version_image'] !== $st['image_id'])) {
						$vf = $drv->version_full($ctx);
						if($vf) { $upd['version_full'] = $vf; $drv->state_set($id, array('version_time' => time(), 'version_image' => $st['image_id'])); }
					}
					// Quota: bei Überschreitung nur noch Lesen/Löschen
					$size_now = isset($upd['size_bytes']) ? $upd['size_bytes'] : $status['size_bytes'];
					$quota = intval($r['database_quota']);
					$exceeded = ($quota > 0 && $size_now > $quota * 1048576) ? 'y' : 'n';
					if($exceeded != $status['quota_exceeded']) {
						$drv->set_status($id, array('quota_exceeded' => $exceeded));
						$drv->sync($ctx, true);
						$app->log('dbversions: Quota Datenbank '.$id.': '.($exceeded == 'y' ? 'überschritten, nur noch Lesen' : 'wieder frei'), DBV_LOG_INFO);
					}
					$sizes[$ctx['db']['database_name']] = $size_now;
				}
				if($bad && trim((string)$r['settings']) === '') $drv->state_set($id, array('bad_settings' => ''));

				// Log-Auszug: bei Problemen sofort, sonst alle 10 Minuten
				if(!$ready || empty($state['log_time']) || time() - $state['log_time'] >= 600) {
					$upd['log_tail'] = $st['exists'] ? $drv->logs($id, 60) : '';
					$drv->state_set($id, array('log_time' => time()));
				}
				if($drv->errors) $upd['last_error'] = implode("\n", $drv->errors);
				$drv->set_status($id, $upd);

				// Nachts: Backups (01–05 Uhr) und Updates (02–06 Uhr)
				if($ready && $hour >= 1 && $hour < 5) $this->auto_backup($ctx, $r);
				if($ready && $hour >= 2 && $hour < 6) $this->auto_update($ctx, $r, $status);
			} catch(Exception $e) {
				$app->log('dbversions: Datenbank '.$id.': '.$e->getMessage(), LOGLEVEL_WARN);
				$drv->set_status($id, array('state' => 'error', 'last_error' => $e->getMessage()));
			}
		}
		$this->merge_monitor_sizes($sizes);
	}

	private function error_lines($log) {
		return dbversions_driver::error_summary($log);
	}

	private function due($last, $interval) {
		$now = time();
		if($interval == 'daily') return $last < strtotime('today 00:00');
		if($interval == 'weekly') return date('w') == 0 && $now - $last > 6 * 86400;
		if($interval == 'monthly') return date('j') == 1 && $now - $last > 27 * 86400;
		return false;
	}

	private function auto_backup($ctx, $r) {
		global $app;
		if(!in_array($r['backup_interval'], array('daily', 'weekly', 'monthly'))) return;
		$last = $app->dbmaster->queryOneRecord("SELECT MAX(created) AS t FROM dbversions_backup WHERE database_id = ? AND kind = 'auto'", $ctx['id']);
		if($this->due(intval($last['t']), $r['backup_interval'])) $this->drv->backup($ctx['id'], 'auto');
	}

	private function auto_update($ctx, $r, $status) {
		if(!in_array($r['update_schedule'], array('daily', 'weekly', 'monthly'))) return;
		if($this->due(intval($status['last_update']), $r['update_schedule'])) {
			try {
				$res = $this->drv->update_image($ctx['id'], 'update');
				$this->drv->set_status($ctx['id'], array('action_msg' => 'Automatisches Update: '.($res == 'updated' ? 'neue Version eingespielt.' : 'bereits aktuell.'), 'action_time' => time()));
			} catch(Exception $e) {
				$this->drv->set_status($ctx['id'], array('action_msg' => 'Automatisches Update fehlgeschlagen: '.$e->getMessage(), 'action_time' => time()));
			}
		}
	}

	/** docker stats für alle Datenbank-Container in einem Aufruf */
	private function stats() {
		list($rc, $out) = $this->drv->docker(array('stats', '--no-stream', '--format', '{{.Name}}|{{.CPUPerc}}|{{.MemUsage}}'), null, null, 60);
		$r = array();
		if($rc != 0) return $r;
		foreach(preg_split('/\n/', trim($out)) as $l) {
			$p = explode('|', $l);
			if(count($p) < 3 || strpos($p[0], dbversions_driver::PREFIX) !== 0) continue;
			$mem = explode('/', $p[2]);
			$r[$p[0]] = array('cpu' => floatval($p[1]), 'mem' => $this->bytes(trim($mem[0])), 'limit' => isset($mem[1]) ? $this->bytes(trim($mem[1])) : 0);
		}
		return $r;
	}

	private function bytes($s) {
		if(!preg_match('/^([\d.]+)\s*([KMGT]?i?B)$/i', $s, $m)) return 0;
		$f = array('B' => 1, 'KIB' => 1024, 'KB' => 1000, 'MIB' => 1048576, 'MB' => 1000000, 'GIB' => 1073741824, 'GB' => 1000000000, 'TIB' => 1099511627776, 'TB' => 1000000000000);
		$u = strtoupper($m[2]);
		return (int)round(floatval($m[1]) * (isset($f[$u]) ? $f[$u] : 1));
	}

	/** Container ohne Datenbank-Eintrag entfernen (Daten bleiben) */
	private function remove_orphans() {
		global $app, $conf;
		$drv = $this->drv;
		list($rc, $out) = $drv->docker(array('ps', '-a', '--filter', 'label=ispconfig.dbversions=1', '--format', '{{.Label "ispconfig.database_id"}}'), null, null, 30);
		if($rc != 0) return;
		foreach(preg_split('/\s+/', trim($out)) as $id) {
			$id = intval($id);
			if($id <= 0) continue;
			$db = $app->db->queryOneRecord("SELECT d.type, d.server_id FROM web_database d JOIN dbversions_database v ON v.database_id = d.database_id WHERE d.database_id = ?", $id);
			if($db && dbversions_catalog::is_container_type($db['type']) && $db['server_id'] == $conf['server_id']) continue;
			// Sicherheitsabstand: nur entfernen, wenn auch im Master nichts mehr existiert
			$m = $app->dbmaster->queryOneRecord("SELECT type FROM web_database WHERE database_id = ?", $id);
			if($m && dbversions_catalog::is_container_type($m['type'])) continue;
			$app->log('dbversions: verwaister Container '.$drv->cname($id).' wird entfernt (Daten bleiben unter '.$drv->db_dir($id).')', LOGLEVEL_WARN);
			$drv->remove($id, false);
		}
	}

	/** Größen in die Core-Statistik (monitor_data "database_size") übernehmen: Panel-Anzeige und Quota-Mails */
	private function merge_monitor_sizes($sizes) {
		global $app, $conf;
		if(!$sizes) return;
		$rec = $app->dbmaster->queryOneRecord("SELECT created, data FROM monitor_data WHERE server_id = ? AND type = 'database_size' ORDER BY created DESC LIMIT 1", $conf['server_id']);
		if(!$rec) return;
		$data = @unserialize($rec['data'], array('allowed_classes' => false));
		if(!is_array($data)) return;
		$changed = false;
		foreach($data as $k => $row) {
			if(isset($row['database_name']) && isset($sizes[$row['database_name']]) && (!isset($row['size']) || $row['size'] != $sizes[$row['database_name']])) {
				$data[$k]['size'] = $sizes[$row['database_name']];
				$changed = true;
			}
		}
		if($changed) $app->dbmaster->query("UPDATE monitor_data SET data = ? WHERE server_id = ? AND type = 'database_size' AND created = ?", serialize($data), $conf['server_id'], $rec['created']);
	}
}
