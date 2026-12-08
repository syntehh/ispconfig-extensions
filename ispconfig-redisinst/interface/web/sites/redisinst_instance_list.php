<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 * List controller.
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

/******************************************
* Begin Form configuration
******************************************/

$list_def_file = "list/redisinst_instance.list.php";

/******************************************
* End Form configuration
******************************************/

//* Check permissions for module
$app->auth->check_module_permissions('sites');

$app->uses('listform_actions');

class list_action extends listform_actions {

	function prepareDataRow($rec) {
		global $app;

		$raw_status = isset($rec['status']) ? $rec['status'] : '';
		$rec = parent::prepareDataRow($rec);

		// css class for the status badge
		$classes = array('ok' => 'success', 'pending' => 'info', 'stopped' => 'default', 'error' => 'danger');
		$rec['status_class'] = isset($classes[$raw_status]) ? $classes[$raw_status] : 'default';
		$rec['status_msg'] = $app->functions->htmlentities($rec['status_msg']);
		$rec['socket_path'] = $app->functions->htmlentities($rec['socket_path']);
		$rec['db_count'] = intval($rec['db_count']);
		$rec['memory_used_mb'] = intval($rec['memory_used_mb']);

		return $rec;
	}
}

$list = new list_action;
$list->onLoad();
