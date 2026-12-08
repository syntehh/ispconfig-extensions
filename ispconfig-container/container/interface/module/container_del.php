<?php

$list_def_file = 'list/container.list.php';
$tform_def_file = 'form/container.tform.php';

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
		// Admin managed containers can only be deleted by the admin
		if(!$app->auth->is_admin() && $this->dataRecord['admin_locked'] == 'y') $app->error($app->lng('error_no_delete_permission'));
	}

	function onAfterDelete() {
		global $app;
		// the host ports are free now: a website must not keep proxying to them
		$freed = array();
		foreach(container_spec::parse_port_map($this->dataRecord['port_map']) as $p) $freed[] = intval($p['host']);
		container_panel::release_container_proxy($this->dataRecord['parent_domain_id'], $this->dataRecord['server_id'], $freed);
		// the server deletes the status row when it removes the container; mark it meanwhile
		$app->db->query("UPDATE container_status SET state = 'pending', last_action = 'delete (queued)', last_action_ts = UNIX_TIMESTAMP() WHERE container_id = ?", $this->id);
	}
}

$page = new page_action;
$page->onDelete();
