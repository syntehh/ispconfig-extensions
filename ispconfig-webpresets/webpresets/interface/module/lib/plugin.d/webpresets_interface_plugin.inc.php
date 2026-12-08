<?php

/*
 * ISPConfig extension "webpresets" - interface plugin
 *
 * The ready-made snippets may only be assigned by the admin. The core cannot
 * express that on its own: nginx snippets are applied by the server only when
 * they are customer viewable, so the extension has to mark them
 * customer_viewable = y, and every client with the directive snippet limit
 * (and every reseller) would then see and pick them in the website form.
 * (Clients without that limit cannot change the snippet: the core resets
 * their choice and restores the current value, web_vhost_domain_edit.php.)
 *
 * This plugin, for everybody except the admin:
 *  - keeps a ready-made snippet the admin assigned (cannot be switched or removed),
 *  - refuses a ready-made snippet chosen by a client or reseller,
 *  - shows ready-made snippets in the website form only to the admin (own
 *    group); a client sees the one assigned to his website, read-only.
 *
 * The events are registered without module prefix: the website form raises
 * "<current module>:web_vhost_domain:...", and the current module is not always
 * "sites" (e.g. a website opened from the dashboard or the global search).
 *
 * Plugins in <dir>/lib/plugin.d are picked up when the plugin cache is built
 * (at login), so users have to log in again after the installation.
 */

class webpresets_interface_plugin {

	var $plugin_name = 'webpresets_interface_plugin';
	var $class_name = 'webpresets_interface_plugin';

	function onLoad() {
		global $app;
		$app->plugin->registerEvent('on_before_update', $this->plugin_name, 'website_before_update', 'webpresets');
		$app->plugin->registerEvent('on_before_insert', $this->plugin_name, 'website_before_insert', 'webpresets');
		$app->plugin->registerEvent('on_after_onShowEnd', $this->plugin_name, 'website_show', 'webpresets');
	}

	/* the generic events fire for every form */
	private function is_website_form() {
		global $app;
		return isset($app->tform) && is_object($app->tform) && isset($app->tform->formDef['name']) && $app->tform->formDef['name'] == 'web_vhost_domain';
	}

	private function managed_ids() {
		global $app;
		$tbl = $app->db->queryOneRecord("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'webpresets_snippet'");
		if(empty($tbl)) return array();
		$app->uses('webpresets_catalog');
		return webpresets_catalog::managed_ids();
	}

	function website_before_update($event_name, $page_form) {
		global $app;
		if(!$this->is_website_form() || $app->auth->is_admin()) return;
		if(!isset($page_form->dataRecord['directive_snippets_id'])) return;
		$managed = $this->managed_ids();
		if(empty($managed)) return;
		$old = $app->db->queryOneRecord("SELECT directive_snippets_id FROM web_domain WHERE domain_id = ?", $page_form->id);
		if(!is_array($old)) return;
		$old_id = intval($old['directive_snippets_id']);
		$new_id = intval($page_form->dataRecord['directive_snippets_id']);
		if($old_id == $new_id) return;
		if(in_array($old_id, $managed, true) || in_array($new_id, $managed, true)) {
			// same type and value as the record the snippet plugin compares with: no write
			$page_form->dataRecord['directive_snippets_id'] = $old['directive_snippets_id'];
		}
	}

	function website_before_insert($event_name, $page_form) {
		global $app;
		if(!$this->is_website_form() || $app->auth->is_admin()) return;
		if(!isset($page_form->dataRecord['directive_snippets_id'])) return;
		if(in_array(intval($page_form->dataRecord['directive_snippets_id']), $this->managed_ids(), true)) {
			$page_form->dataRecord['directive_snippets_id'] = 0;
		}
	}

	/*
	 * The website form builds the options of directive_snippets_id in its
	 * onShowEnd(); this event runs right before the page is parsed.
	 */
	function website_show($event_name, $page_form) {
		global $app;
		if(!$this->is_website_form()) return;
		$html = $app->tpl->getVar('directive_snippets_id');
		if(!is_string($html) || strpos($html, '<option') === false) return;
		$managed = $this->managed_ids();
		if(empty($managed)) return;

		if(!preg_match_all('/<option value="(\d+)"( selected="selected")?>(.*?)<\/option>/s', $html, $m, PREG_SET_ORDER)) return;
		$none = '';
		$own = '';
		$presets = '';
		$selected_preset = '';
		foreach($m as $opt) {
			$id = intval($opt[1]);
			if($id == 0) { $none = $opt[0]; continue; }
			if(in_array($id, $managed, true)) {
				if($opt[2] != '') $selected_preset = $opt[0];
				$presets .= $opt[0];
			} else {
				$own .= $opt[0];
			}
		}
		$lng = $this->lng();
		if($app->auth->is_admin()) {
			$out = $none;
			if($presets != '') $out .= '<optgroup label="'.$app->functions->htmlentities($lng['optgroup_presets']).'">'.$presets.'</optgroup>';
			if($own != '') $out .= '<optgroup label="'.$app->functions->htmlentities($lng['optgroup_own']).'">'.$own.'</optgroup>';
		} else {
			// a client sees the ready-made snippet of his website but cannot change it
			// (website_before_update keeps it anyway); otherwise only his own choices
			if($selected_preset != '') {
				$out = '<optgroup label="'.$app->functions->htmlentities($lng['optgroup_presets']).'">'.$selected_preset.'</optgroup>';
			} else {
				$out = $none;
				if($own != '') $out .= '<optgroup label="'.$app->functions->htmlentities($lng['optgroup_own']).'">'.$own.'</optgroup>';
			}
		}
		$app->tpl->setVar('directive_snippets_id', $out);
	}

	private function lng() {
		global $app;
		$lang = $app->functions->check_language(isset($_SESSION['s']['language']) ? $_SESSION['s']['language'] : 'en');
		$file = ISPC_WEB_PATH.'/webpresets/lib/lang/'.$lang.'_webpresets_list.lng';
		if(!is_file($file)) $file = ISPC_WEB_PATH.'/webpresets/lib/lang/en_webpresets_list.lng';
		$wb = array();
		include $file;
		return array(
			'optgroup_presets' => isset($wb['optgroup_presets_txt']) ? $wb['optgroup_presets_txt'] : 'Ready-made configurations',
			'optgroup_own' => isset($wb['optgroup_own_txt']) ? $wb['optgroup_own_txt'] : 'Own snippets',
		);
	}
}
