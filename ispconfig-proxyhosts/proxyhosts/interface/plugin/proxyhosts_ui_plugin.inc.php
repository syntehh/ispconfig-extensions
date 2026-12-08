<?php
/**
 * ISPConfig extension "proxyhosts" - interface plugin (sites/lib/plugin.d)
 *
 * Website form (web_vhost_domain):
 *  - adds the tab "Reverse Proxy" (proxy locations of a normal website, saved through the
 *    extension's own endpoint),
 *  - keeps the nginx directives of a proxy host in sync after the website was saved in the
 *    core form ("Erweitert" view of the admin),
 *  - keeps the folder snippet line of websites with proxy locations in place,
 *  - never lets the internal directive snippet be selected as the main snippet,
 *  - removes the proxy host record when the website is deleted.
 *
 * Listens to the generic form events and checks the form itself, so it also works when the
 * website is opened from the dashboard or the search (another module is active then).
 */

class proxyhosts_ui_plugin {

	var $plugin_name = 'proxyhosts_ui_plugin';
	var $class_name = 'proxyhosts_ui_plugin';

	private $ph = null;

	function onLoad() {
		global $app;
		$app->plugin->registerEvent('on_after_formdef', $this->plugin_name, 'formdef', 'sites');
		$app->plugin->registerEvent('on_after_onShowEnd', $this->plugin_name, 'show_end', 'sites');
		$app->plugin->registerEvent('on_after_update', $this->plugin_name, 'after_update', 'sites');
		$app->plugin->registerEvent('on_after_insert', $this->plugin_name, 'after_update', 'sites');
		$app->plugin->registerEvent('on_after_delete', $this->plugin_name, 'after_delete', 'sites');
	}

	private function panel() {
		if($this->ph === null) {
			$lib = ISPC_WEB_PATH.'/proxyhosts/lib/proxyhosts_panel.inc.php';
			if(!is_file($lib)) return null;
			require_once $lib;
			$this->ph = new proxyhosts_panel();
		}
		return $this->ph;
	}

	private function is_website_form() {
		global $app;
		return isset($app->tform) && is_object($app->tform) && isset($app->tform->formDef['name'], $app->tform->formDef['db_table'])
			&& $app->tform->formDef['name'] === 'web_vhost_domain' && $app->tform->formDef['db_table'] === 'web_domain';
	}

	private function request_id() {
		$id = 0;
		if(isset($_REQUEST['id'])) $id = (int)$_REQUEST['id'];
		return $id;
	}

	/** Tab "Reverse Proxy" after "Weiterleitung", only for existing websites of type vhost. */
	function formdef($event_name, $tform) {
		global $app;
		if(!$this->is_website_form()) return;
		$id = $this->request_id();
		if($id < 1) return;
		$web = $app->db->queryOneRecord("SELECT domain_id, type FROM web_domain WHERE domain_id = ?", $id);
		if(!$web || $web['type'] !== 'vhost') return;
		$ph = $this->panel();
		if(!$ph) return;
		$tab = array(
			'title' => $ph->t('tab_reverse_proxy_txt'),
			'width' => 100,
			'template' => 'templates/proxyhosts_web_vhost_domain_proxy.htm',
			'readonly' => false,
			'fields' => array(),
		);
		$tabs = array();
		$inserted = false;
		foreach($app->tform->formDef['tabs'] as $key => $t) {
			$tabs[$key] = $t;
			if($key === 'redirect') { $tabs['proxyhosts'] = $tab; $inserted = true; }
		}
		if(!$inserted) $tabs['proxyhosts'] = $tab;
		$app->tform->formDef['tabs'] = $tabs;
	}

	function show_end($event_name, $page_form) {
		global $app;
		if(!$this->is_website_form()) return;
		$ph = $this->panel();
		if(!$ph) return;
		$id = isset($page_form->id) ? (int)$page_form->id : 0;
		if($id < 1 || $app->tform->getCurrentTab() !== 'proxyhosts') return;
		$h = $ph->host_by_domain($id);
		$vars = array();
		foreach($ph->wb as $k => $v) $vars['ph_'.$k] = $v;
		$app->tpl->setVar($vars);
		$app->tpl->setVar('btn_cancel_txt', $app->lng('btn_cancel_txt'));
		if($h && $h['mode'] === 'host') {
			$app->tpl->setVar('ph_is_proxy_host', 1);
			return;
		}
		$view = $ph->site_view($id);
		if(!$view) return;
		$web = $app->db->queryOneRecord('SELECT server_id, domain FROM web_domain WHERE domain_id = ?', $id);
		$cfg = array(
			'data' => $view,
			'server_id' => (int)$web['server_id'],
			'domain' => $web['domain'],
			'is_admin' => $ph->is_admin(),
			'token' => $ph->token(),
			'lang' => $ph->wb,
		);
		$app->tpl->setVar('ph_site_config', json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE));
	}

	/**
	 * After the core form saved a website. Plain UPDATEs: the core writes the datalog entry with the
	 * final record right after this event.
	 */
	function after_update($event_name, $page_form) {
		global $app;
		if(!$this->is_website_form()) return;
		$ph = $this->panel();
		if(!$ph) return;
		$id = isset($page_form->id) ? (int)$page_form->id : 0;
		if($id < 1) return;
		$web = $app->db->queryOneRecord('SELECT * FROM web_domain WHERE domain_id = ?', $id);
		if(!$web) return;
		if((int)$web['directive_snippets_id'] > 0 && in_array((int)$web['directive_snippets_id'], $ph->internal_snippet_ids(), true)) {
			$app->db->query('UPDATE web_domain SET directive_snippets_id = 0 WHERE domain_id = ?', $id);
			$web['directive_snippets_id'] = 0;
		}
		$h = $ph->host_by_domain($id);
		if(!$h) return;
		require_once ISPC_WEB_PATH.'/proxyhosts/lib/proxyhosts_conf.inc.php';
		if($h['mode'] === 'host') {
			$directives = proxyhosts_conf::host_directives(proxyhosts_conf::row_to_settings($h), $id, $web['ssl'] === 'y');
			$app->db->query("UPDATE web_domain SET nginx_directives = ?, directive_snippets_id = 0, redirect_type = '', redirect_path = '' WHERE domain_id = ?", $directives, $id);
		} else {
			$enable = ($h['active'] === 'y' && proxyhosts_conf::json_list($h['locations']));
			if($enable) {
				$sid = $ph->snippet_id($id, true);
				$folder = proxyhosts_conf::folder_snippets_set((string)$web['folder_directive_snippets'], $sid, true);
				if($folder !== (string)$web['folder_directive_snippets']) {
					$app->db->query('UPDATE web_domain SET folder_directive_snippets = ? WHERE domain_id = ?', $folder, $id);
				}
			}
		}
	}

	function after_delete($event_name, $page_form) {
		global $app;
		if(!$this->is_website_form()) return;
		$id = isset($page_form->id) ? (int)$page_form->id : 0;
		if($id < 1) return;
		$h = $app->db->queryOneRecord('SELECT host_id FROM proxyhosts_host WHERE domain_id = ?', $id);
		if($h) $app->db->datalogDelete('proxyhosts_host', 'host_id', $h['host_id']);
		// the internal directive snippet of the website goes with it
		$ph = $this->panel();
		if($ph) $ph->snippet_remove($id);
	}
}
