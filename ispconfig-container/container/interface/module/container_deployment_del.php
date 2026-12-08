<?php

$list_def_file = 'list/container_deployment.list.php';
$tform_def_file = 'form/container_deployment.tform.php';

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');

$app->uses('tpl,tform,tform_actions,container_spec,container_compose');
$app->load('tform_actions');
require_once 'lib/container_panel.inc.php';

class page_action extends tform_actions {

	function onBeforeDelete() {
		global $app;
		if($app->tform->checkPerm($this->id, 'd') == false) $app->error($app->lng('error_no_delete_permission'));
		if(!$app->auth->is_admin() && $this->dataRecord['admin_locked'] == 'y') $app->error($app->lng('error_no_delete_permission'));
		// remove the website forwarding this deployment set up
		container_panel::sync_deployment_proxy($this->id, true);
	}

	function onAfterDelete() {
		global $app;
		$app->db->query("UPDATE container_deployment_status SET state = 'pending', last_action = 'delete (queued)', last_action_ts = UNIX_TIMESTAMP() WHERE deployment_id = ?", $this->id);
	}
}

$page = new page_action;
$page->onDelete();
