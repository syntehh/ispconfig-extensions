<?php

$tform_def_file = 'form/container_server.tform.php';

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');
if(!$app->auth->is_admin()) $app->error($app->lng('error_no_view_permission'));

$app->uses('tpl,tform,tform_actions');
$app->load('tform_actions');

class page_action extends tform_actions {

	function onSubmit() {
		global $app;
		$min = intval(@$this->dataRecord['port_min']);
		$max = intval(@$this->dataRecord['port_max']);
		if($max < $min) $app->tform->errorMessage .= $app->tform->lng('port_order_error').'<br />';

		// Shrinking the range must not cut off ports that are in use
		if($this->id > 0 && $max >= $min) {
			$app->uses('container_spec');
			$recs = $app->db->queryAllRecords("SELECT name, port_map FROM container_instance WHERE server_id = ?", intval(@$this->dataRecord['server_id']));
			if(is_array($recs)) {
				foreach($recs as $r) {
					foreach(container_spec::parse_port_map($r['port_map']) as $p) {
						if($p['host'] < $min || $p['host'] > $max) {
							$app->tform->errorMessage .= sprintf($app->tform->lng('port_in_use_error'), intval($p['host']), htmlspecialchars($r['name'])).'<br />';
							break 2;
						}
					}
				}
			}
		}
		parent::onSubmit();
	}
}

$page = new page_action;
$page->onLoad();
