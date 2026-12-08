<?php

/**
 * ISPConfig extension "sslimport": interface plugin for Sites → Website → SSL.
 *
 * - puts the drop zone above the core SSL fields (wrapper template around the core template)
 * - checks key, certificate and bundle when "Save certificate" is chosen (any way of entering them)
 * - after a drop: switches SSL on and Let's Encrypt off for this website when the user leaves the
 *   options ticked, in the same datalog entry as the certificate
 */
class sslimport_ui_plugin {

	var $plugin_name = 'sslimport_ui_plugin';
	var $class_name = 'sslimport_ui_plugin';

	/*
	 * The events carry the module that is active in the session, which is not always "sites"
	 * (e.g. a website opened from the dashboard or the search). So the plugin listens to the
	 * plain event names and checks the form itself.
	 */
	function onLoad() {
		global $app;
		$app->plugin->registerEvent('on_after_formdef', $this->plugin_name, 'on_formdef', 'sites');
		$app->plugin->registerEvent('on_after_onShowEnd', $this->plugin_name, 'on_show', 'sites');
		$app->plugin->registerEvent('on_before_update', $this->plugin_name, 'on_before_update', 'sites');
		$app->plugin->registerEvent('on_after_update', $this->plugin_name, 'on_after_update', 'sites');
		$app->plugin->registerEvent('on_after_delete', $this->plugin_name, 'on_after_delete', 'sites');
	}

	/** the website form (vhost, vhost subdomain, vhost alias) with an SSL tab */
	private function is_web_form() {
		global $app;
		return isset($app->tform) && is_object($app->tform) && isset($app->tform->formDef['name'])
			&& $app->tform->formDef['name'] == 'web_vhost_domain'
			&& isset($app->tform->formDef['db_table']) && $app->tform->formDef['db_table'] == 'web_domain'
			&& isset($app->tform->formDef['tabs']['ssl']);
	}

	private function load_lib() {
		require_once ISPC_WEB_PATH.'/sslimport/lib/sslimport_panel.inc.php';
		require_once ISPC_WEB_PATH.'/sslimport/lib/sslimport_store.inc.php';
	}

	/** the store tables exist (the panel files may be newer than the database during an update) */
	private function store_ready() {
		global $app;
		static $ready = null;
		if($ready === null) {
			$r = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'sslimport_assign'");
			$ready = $r && $r['n'] > 0;
		}
		return $ready;
	}

	/** swap the SSL tab template for the wrapper that includes the core template */
	function on_formdef($event_name, $tform) {
		global $app;
		if(!$this->is_web_form()) return;
		if(!is_file(ISPC_WEB_PATH.'/sites/templates/sslimport_web_vhost_domain_ssl.htm')) return;
		$app->tform->formDef['tabs']['ssl']['template'] = 'templates/sslimport_web_vhost_domain_ssl.htm';
	}

	function on_show($event_name, $page_form) {
		global $app;
		if(!$this->is_web_form()) return;
		if($page_form->active_tab != 'ssl') return;
		$this->load_lib();

		$id = isset($page_form->id) ? $app->functions->intval($page_form->id) : 0;
		$web = $id > 0 ? $app->db->queryOneRecord("SELECT domain_id, domain, type, `ssl`, ssl_letsencrypt, server_id, ip_address FROM web_domain WHERE domain_id = ?", $id) : null;
		$cfg = sslimport_config();
		$config = array(
			'url' => 'sslimport/ajax.php',
			'token' => sslimport_token(),
			'web_id' => $id,
			'domain' => $web ? $web['domain'] : '',
			'ssl' => $web ? $web['ssl'] : 'n',
			'le' => $web ? $web['ssl_letsencrypt'] : 'n',
			'can_toggle' => $id > 0 && sslimport_may_toggle($id),
			'store' => $this->store_ready(),
			'link' => ($id > 0 && $this->store_ready()) ? sslimport_link_for_web($id) : null,
			'max_files' => (int)$cfg['max_files'],
			'max_file_bytes' => (int)$cfg['max_file_bytes'],
			'version' => SSLIMPORT_VERSION,
			'lang' => sslimport_js_texts(),
		);
		$json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$app->tpl->setVar('sslimport_config', htmlspecialchars($json, ENT_QUOTES, 'UTF-8'));
		$app->tpl->setVar('sslimport_version', SSLIMPORT_VERSION);
		$app->tpl->setVar('sslimport_enabled', $id > 0 ? 1 : 0);
		$app->tpl->setVar('sslimport_label', htmlspecialchars(sslimport_t('js_label'), ENT_QUOTES, 'UTF-8'));
	}

	private function is_ssl_save($page_form) {
		global $app;
		if(!$this->is_web_form() || !is_object($page_form)) return false;
		if($app->tform->getCurrentTab() != 'ssl') return false;
		return isset($page_form->dataRecord['ssl_action']) && $page_form->dataRecord['ssl_action'] == 'save';
	}

	/** check the fields before ISPConfig writes them */
	function on_before_update($event_name, $page_form) {
		global $app;
		if(!$this->is_ssl_save($page_form)) return;
		$this->load_lib();

		$rec = $page_form->dataRecord;
		$check = sslimport_analyzer()->validate_fields(
			isset($rec['ssl_key']) ? $rec['ssl_key'] : '',
			isset($rec['ssl_cert']) ? $rec['ssl_cert'] : '',
			isset($rec['ssl_bundle']) ? $rec['ssl_bundle'] : ''
		);
		$msgs = array();
		foreach($check['errors'] as $e) $msgs[] = sslimport_t($e['code'], $e['params']);
		foreach(array_unique($msgs) as $m) $app->tform->errorMessage .= htmlspecialchars($m, ENT_QUOTES, 'UTF-8').'<br />';

		// SSL switch requested: same IP check as the core form when SNI is off
		if(isset($_POST['sslimport_enable_ssl']) && $_POST['sslimport_enable_ssl'] == 'y' && $app->tform->errorMessage == '') {
			$web = $app->db->queryOneRecord("SELECT domain_id, `ssl`, server_id, ip_address FROM web_domain WHERE domain_id = ?", $page_form->id);
			if($web && $web['ssl'] != 'y' && sslimport_ssl_ip_conflict($web)) {
				$app->tform->errorMessage .= htmlspecialchars(sslimport_t('err_ssl_ip_conflict'), ENT_QUOTES, 'UTF-8').'<br />';
			}
		}
	}

	/**
	 * Runs before the core writes the datalog entry (it compares old record and database),
	 * so these changes travel with the certificate in one update.
	 */
	function on_after_update($event_name, $page_form) {
		global $app;
		if(!$this->is_ssl_save($page_form)) return;
		$this->load_lib();
		$id = $app->functions->intval($page_form->id);
		$web = $app->db->queryOneRecord("SELECT domain_id, sys_groupid, `ssl`, ssl_letsencrypt, ssl_cert, ssl_key, ssl_bundle FROM web_domain WHERE domain_id = ? AND type IN ('vhost','vhostsubdomain','vhostalias') AND ".$app->tform->getAuthSQL('u'), $id);
		if(!$web) return;

		if($this->store_ready()) $this->store_link($web);

		if(!sslimport_may_toggle($id)) return;
		if(isset($_POST['sslimport_enable_ssl']) && $_POST['sslimport_enable_ssl'] == 'y' && $web['ssl'] != 'y') {
			$app->db->query("UPDATE web_domain SET `ssl` = 'y' WHERE domain_id = ?", $id);
		}
		if(isset($_POST['sslimport_disable_le']) && $_POST['sslimport_disable_le'] == 'y' && $web['ssl_letsencrypt'] == 'y') {
			$app->db->query("UPDATE web_domain SET `ssl_letsencrypt` = 'n' WHERE domain_id = ?", $id);
		}
	}

	/**
	 * Certificate store after "Save certificate": follow the picked store entry, store the
	 * certificate as a new entry, or (any other certificate) leave a previous assignment.
	 */
	private function store_link($web) {
		global $app;
		$fp = sslimport_fingerprint($web['ssl_cert']);
		$store_id = isset($_POST['sslimport_store_id']) ? $app->functions->intval($_POST['sslimport_store_id']) : 0;
		if($store_id > 0) {
			$rec = sslimport_store_get($store_id, 'r');
			// only if the saved certificate really is the stored one
			if($rec && $fp !== '' && $rec['fingerprint'] === $fp) {
				sslimport_link($web['domain_id'], $rec['sslimport_cert_id'], $fp);
				return;
			}
		}
		if(isset($_POST['sslimport_store_save']) && $_POST['sslimport_store_save'] == 'y' && $fp !== '') {
			$name = isset($_POST['sslimport_store_name']) ? (string)$_POST['sslimport_store_name'] : '';
			$group = (int)$web['sys_groupid'];
			$existing = $app->db->queryOneRecord("SELECT sslimport_cert_id FROM sslimport_cert WHERE fingerprint = ? AND sys_groupid = ?", $fp, $group);
			if($existing) {
				$new_id = (int)$existing['sslimport_cert_id'];
			} else {
				$new_id = sslimport_store_create($web['ssl_key'], $web['ssl_cert'], (string)$web['ssl_bundle'], $name, $group);
			}
			if(is_int($new_id) && $new_id > 0) {
				sslimport_link($web['domain_id'], $new_id, $fp);
				return;
			}
		}
		// a different certificate was saved: the website no longer follows a store entry
		$link = $app->db->queryOneRecord("SELECT applied_fingerprint FROM sslimport_assign WHERE domain_id = ?", $web['domain_id']);
		if($link && $link['applied_fingerprint'] !== $fp) sslimport_unlink($web['domain_id']);
	}

	function on_after_delete($event_name, $page_form) {
		global $app;
		if(!$this->is_web_form() || !is_object($page_form) || empty($page_form->id)) return;
		$this->load_lib();
		if($this->store_ready()) sslimport_unlink($app->functions->intval($page_form->id));
	}
}
