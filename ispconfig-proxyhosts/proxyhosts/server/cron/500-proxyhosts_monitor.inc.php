<?php
/**
 * ISPConfig extension "proxyhosts" - monitor (every minute)
 *
 * For every proxy host of this server: is the target reachable (TCP + HTTP answer), when does the
 * certificate of the website expire. Results go to proxyhosts_status in the master database, the
 * panel shows them in the list. Also cleans up old "Ziel testen" rows.
 */

class cronjob_proxyhosts_monitor extends cronjob {

	protected $_schedule = '* * * * *';
	protected $_run_at_new = true;

	/** Hard limit for one run, so a slow backend can not delay the next minute. */
	const TIME_BUDGET = 40;

	public function onRunJob() {
		global $app, $conf;

		$ext = '/usr/local/ispconfig/extensions/proxyhosts';
		if(!is_file($ext.'/active')) return parent::onRunJob();
		require_once $ext.'/lib/proxyhosts_conf.inc.php';

		$server_id = (int)$conf['server_id'];
		$started = time();

		$hosts = $app->db->queryAllRecords("SELECT h.*, w.domain, w.active AS web_active, w.ssl, w.ssl_letsencrypt, w.document_root, w.ssl_domain FROM proxyhosts_host h INNER JOIN web_domain w ON w.domain_id = h.domain_id WHERE h.server_id = ?", $server_id);
		if(!is_array($hosts)) $hosts = array();

		// oldest check first, so every host gets its turn when the time budget is exhausted
		$status = array();
		$rows = $app->dbmaster->queryAllRecords('SELECT domain_id, checked_at FROM proxyhosts_status WHERE server_id = ?', $server_id);
		if(is_array($rows)) foreach($rows as $r) $status[(int)$r['domain_id']] = (int)$r['checked_at'];
		usort($hosts, function($a, $b) use ($status) {
			$ca = isset($status[(int)$a['domain_id']]) ? $status[(int)$a['domain_id']] : 0;
			$cb = isset($status[(int)$b['domain_id']]) ? $status[(int)$b['domain_id']] : 0;
			return $ca - $cb;
		});

		$app->uses('letsencrypt');
		$seen = array();
		foreach($hosts as $h) {
			$domain_id = (int)$h['domain_id'];
			$seen[] = $domain_id;
			if(time() - $started > self::TIME_BUDGET) break;

			$state = 'unknown'; $code = 0; $ms = 0; $msg = '';
			$loc_state = array();
			$active = ($h['web_active'] === 'y' && $h['active'] === 'y');
			if(!$active) {
				$state = 'inactive';
			} else {
				if($h['mode'] === 'host') {
					$p = proxyhosts_conf::probe($h['forward_scheme'], $h['forward_host'], $h['forward_port'], 3.0, $h['domain']);
					$state = self::state_of($p);
					$code = $p['code']; $ms = $p['ms']; $msg = $p['error'];
				}
				foreach(proxyhosts_conf::json_list($h['locations']) as $loc) {
					if(time() - $started > self::TIME_BUDGET) break;
					if(!isset($loc['path'], $loc['scheme'], $loc['host'], $loc['port'])) continue;
					$p = proxyhosts_conf::probe($loc['scheme'], $loc['host'], $loc['port'], 3.0, $h['domain']);
					$loc_state[] = array('path' => $loc['path'], 'state' => self::state_of($p), 'code' => $p['code'], 'ms' => $p['ms'], 'error' => $p['error']);
				}
				if($h['mode'] === 'site') {
					// a website is "up" when all its proxy locations answer
					$state = 'up';
					foreach($loc_state as $ls) {
						if($ls['state'] === 'down') { $state = 'down'; break; }
						if($ls['state'] === 'warn') $state = 'warn';
					}
					if(empty($loc_state)) $state = 'unknown';
				} else {
					foreach($loc_state as $ls) {
						if($ls['state'] === 'down' && $state === 'up') $state = 'warn';
					}
				}
			}

			// certificate
			$expires = 0; $issuer = '';
			if($h['ssl'] === 'y') {
				$paths = $app->letsencrypt->get_website_certificate_paths(array('new' => $h));
				$crt = isset($paths['crt']) ? $paths['crt'] : '';
				if($crt !== '' && is_readable($crt)) {
					$x = @openssl_x509_parse(file_get_contents($crt));
					if(is_array($x)) {
						$expires = isset($x['validTo_time_t']) ? (int)$x['validTo_time_t'] : 0;
						if(isset($x['issuer']['O'])) $issuer = (string)$x['issuer']['O'];
						elseif(isset($x['issuer']['CN'])) $issuer = (string)$x['issuer']['CN'];
					}
				}
			}

			$rec = $app->dbmaster->queryOneRecord('SELECT status_id FROM proxyhosts_status WHERE domain_id = ?', $domain_id);
			$loc_json = json_encode($loc_state);
			if($rec) {
				$app->dbmaster->query('UPDATE proxyhosts_status SET server_id = ?, state = ?, http_code = ?, latency_ms = ?, message = ?, locations_state = ?, ssl_expires = ?, ssl_issuer = ?, checked_at = ? WHERE status_id = ?',
					$server_id, $state, $code, $ms, substr($msg, 0, 255), $loc_json, $expires, substr($issuer, 0, 255), time(), $rec['status_id']);
			} else {
				$app->dbmaster->query('INSERT INTO proxyhosts_status (server_id, domain_id, state, http_code, latency_ms, message, locations_state, ssl_expires, ssl_issuer, config_error, checked_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
					$server_id, $domain_id, $state, $code, $ms, substr($msg, 0, 255), $loc_json, $expires, substr($issuer, 0, 255), '', time());
			}
		}

		// status rows of proxy hosts that no longer exist on this server
		if(is_array($rows)) {
			foreach($rows as $r) {
				$id = (int)$r['domain_id'];
				$exists = false;
				foreach($hosts as $h) { if((int)$h['domain_id'] === $id) { $exists = true; break; } }
				if(!$exists) $app->dbmaster->query('DELETE FROM proxyhosts_status WHERE domain_id = ? AND server_id = ?', $id, $server_id);
			}
		}

		// old test results
		$app->dbmaster->query('DELETE FROM proxyhosts_test WHERE server_id = ? AND created < ?', $server_id, time() - 3600);

		parent::onRunJob();
	}

	private static function state_of($p) {
		if(!$p['tcp']) return 'down';
		if(!$p['ok']) return 'warn';
		if($p['code'] >= 500) return 'warn';
		return 'up';
	}
}
