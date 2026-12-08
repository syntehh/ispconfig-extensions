<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$list_def_file = 'list/container_server.list.php';

$app->auth->check_module_permissions('container');
if(!$app->auth->is_admin()) $app->error($app->lng('error_no_view_permission'));

$app->load('listform_actions');

class list_action extends listform_actions {
	public function prepareDataRow($rec) {
		global $app;
		$raw = $rec;
		$rec = parent::prepareDataRow($rec);
		$rec['port_range'] = intval($raw['port_min']).' - '.intval($raw['port_max']);
		$rec['bind_ip'] = $app->functions->htmlentities($raw['bind_ip']);
		$tmp = $app->db->queryOneRecord("SELECT count(*) AS cnt FROM container_instance WHERE server_id = ?", $raw['server_id']);
		$rec['container_count'] = intval($tmp['cnt']);
		return $rec;
	}
}

$list = new list_action;
$list->onLoad();
