<?php
/**
 * ISPConfig extension "localca" - panel helper.
 * Signing happens on the master server (cron, root); the panel only queues requests and
 * changes web_domain through the datalog (remove certificate, HTTPS redirect).
 */

require_once __DIR__.'/localca_lib.inc.php';

class localca_panel {

	public $wb = array();
	public $lang = 'en';

	public function __construct() {
		$this->lang = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de') ? 'de' : 'en';
		$wb = array();
		include __DIR__.'/lang/'.$this->lang.'_localca.lng';
		$this->wb = $wb;
	}

	public function t($key, $vars = array()) {
		$s = isset($this->wb[$key]) ? $this->wb[$key] : $key;
		foreach($vars as $k => $v) $s = str_replace('{'.$k.'}', $v, $s);
		return $s;
	}

	public static function h($s) {
		return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
	}

	public function date($ts, $with_time = false) {
		if(!$ts) return '–';
		if($this->lang == 'de') return date($with_time ? 'd.m.Y H:i' : 'd.m.Y', intval($ts));
		return date($with_time ? 'Y-m-d H:i' : 'Y-m-d', intval($ts));
	}

	public static function require_admin() {
		global $app;
		$app->auth->check_module_permissions('admin');
		if(!$app->auth->is_admin()) die('Only allowed for administrators.');
	}

	public function csrf($tpl_id) {
		global $app;
		$csrf = $app->auth->csrf_token_get($tpl_id);
		$app->tpl->setVar('_csrf_id', $csrf['csrf_id']);
		$app->tpl->setVar('_csrf_key', $csrf['csrf_key']);
	}

	/** message of a failed certificate in the panel language */
	public function error_text($msg) {
		if($msg === 'domain_not_allowed') return $this->t('err_domain_not_allowed');
		return $msg;
	}

	/* ---------------------------------------------------------- websites */

	public function websites() {
		global $app;
		$rows = $app->db->queryAllRecords("SELECT w.domain_id, w.domain, w.type, w.subdomain, w.server_id, w.active, w.`ssl`, w.ssl_letsencrypt, w.ssl_cert, w.rewrite_to_https, s.server_name
			FROM web_domain w LEFT JOIN server s ON s.server_id = w.server_id
			WHERE w.type IN ('vhost','vhostsubdomain','vhostalias') ORDER BY w.domain");
		return is_array($rows) ? $rows : array();
	}

	public function cert_row($domain_id) {
		global $app;
		$r = $app->db->queryOneRecord('SELECT * FROM localca_cert WHERE domain_id = ?', intval($domain_id));
		return $r ? $r : null;
	}

	/** state of the SSL of a website: none, letsencrypt, other, localca, requested, failed */
	public function ssl_state($web, $row) {
		if($row) {
			if($row['state'] == 'requested') return 'requested';
			if($row['state'] == 'failed') return 'failed';
			if($row['state'] == 'issued' && $web['ssl'] == 'y' && $web['ssl_letsencrypt'] != 'y'
				&& localca_lib::fingerprint($web['ssl_cert']) === $row['fingerprint']) return 'localca';
		}
		if($web['ssl'] == 'y' && $web['ssl_letsencrypt'] == 'y') return 'letsencrypt';
		if($web['ssl'] == 'y' && trim((string)$web['ssl_cert']) !== '') return 'other';
		return 'none';
	}

	/** queue a certificate (new, renewal or re-issue) */
	public function request($web, $redirect, $reason = 'manual') {
		global $app;
		$now = time();
		$row = $this->cert_row($web['domain_id']);
		if($row) {
			$app->db->query("UPDATE localca_cert SET state = 'requested', reason = ?, redirect = ?, message = '', requested = ?, updated = ? WHERE id = ?",
				$reason, $redirect ? 'y' : 'n', $now, $now, $row['id']);
		} else {
			$app->db->query("INSERT INTO localca_cert (domain_id, domain, state, reason, redirect, requested, updated) VALUES (?, ?, 'requested', ?, ?, ?, ?)",
				$web['domain_id'], $web['domain'], $reason, $redirect ? 'y' : 'n', $now, $now);
		}
	}

	/** take the certificate off the website (SSL off) and forget it */
	public function remove($web, $row) {
		global $app;
		if($row && $this->ssl_state($web, $row) == 'localca') {
			$update = array('ssl' => 'n', 'ssl_action' => 'del', 'ssl_cert' => '', 'ssl_key' => '', 'ssl_request' => '', 'ssl_bundle' => '');
			if($row['redirect_set'] == 'y') $update['rewrite_to_https'] = 'n';
			$app->db->datalogUpdate('web_domain', $update, 'domain_id', $web['domain_id']);
		}
		if($row) $app->db->query('DELETE FROM localca_cert WHERE id = ?', $row['id']);
	}

	public function set_redirect($web, $row, $on) {
		global $app;
		$app->db->datalogUpdate('web_domain', array('rewrite_to_https' => $on ? 'y' : 'n'), 'domain_id', $web['domain_id']);
		if($row) $app->db->query('UPDATE localca_cert SET redirect = ?, redirect_set = ?, updated = ? WHERE id = ?', $on ? 'y' : 'n', $on ? 'y' : 'n', time(), $row['id']);
	}

	/** server of the CA: the server with the master database (the panel server) */
	public function cron_hint() {
		global $app;
		$s = localca_lib::settings($app->db);
		$req = json_decode((string)$s['ca_request'], true);
		if(is_array($req) && isset($req['time']) && time() - intval($req['time']) > 300) return $this->t('hint_cron');
		$old = $app->db->queryOneRecord("SELECT MIN(requested) AS t FROM localca_cert WHERE state = 'requested'");
		if($old && $old['t'] && time() - intval($old['t']) > 300) return $this->t('hint_cron');
		return '';
	}
}
