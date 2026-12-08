<?php

$list_def_file = 'list/container_registry.list.php';
$tform_def_file = 'form/container_registry.tform.php';

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');

$app->uses('tpl,tform,tform_actions');
$app->load('tform_actions');

class page_action extends tform_actions {

	function onBeforeDelete() {
		global $app;
		if($app->tform->checkPerm($this->id, 'd') == false) $app->error($app->lng('error_no_delete_permission'));
		$tmp = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM container_instance WHERE registry_id = ?", $this->id);
		if($tmp['cnt'] > 0) {
			$wb = array();
			$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_container_registry.lng';
			if(!file_exists($lng_file)) $lng_file = 'lib/lang/en_container_registry.lng';
			include $lng_file;
			$app->error($wb['registry_in_use_txt']);
		}
	}
}

$page = new page_action;
$page->onDelete();
