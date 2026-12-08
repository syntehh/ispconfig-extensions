<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$list_def_file = 'list/container_deployment.list.php';

$app->auth->check_module_permissions('container');
$app->uses('container_spec,container_compose');
$app->load('listform_actions');
require_once 'lib/container_panel.inc.php';

class list_action extends listform_actions {

	private $status = null;
	private $wb = array();

	public function prepareDataRow($rec) {
		global $app;
		if($this->status === null) {
			$this->status = array();
			$rows = $app->db->queryAllRecords("SELECT deployment_id, state, services FROM container_deployment_status");
			if(is_array($rows)) foreach($rows as $r) $this->status[$r['deployment_id']] = $r;
			$this->wb = container_panel::wordbook('container_deployment');
		}
		$raw = $rec;
		$rec = parent::prepareDataRow($rec);
		$st = isset($this->status[$raw['deployment_id']]) ? $this->status[$raw['deployment_id']] : array('state' => 'pending', 'services' => '');
		$state = $st['state'] != '' ? $st['state'] : 'pending';
		$classes = array('running' => 'success', 'partial' => 'warning', 'pending' => 'warning', 'pulling' => 'warning', 'restarting' => 'warning', 'stopped' => 'default', 'disabled' => 'default');
		$rec['state_class'] = isset($classes[$state]) ? $classes[$state] : 'danger';
		$rec['state_txt'] = isset($this->wb['state_'.$state.'_txt']) ? $this->wb['state_'.$state.'_txt'] : $app->functions->htmlentities($state);
		$svc = $st['services'] != '' ? json_decode($st['services'], true) : array();
		$run = 0;
		$cpu = 0; $mem = 0;
		if(is_array($svc)) foreach($svc as $s) { if($s['state'] == 'running') { $run++; $cpu += $s['cpu']; $mem += $s['mem']; } }
		$rec['services'] = $run.' / '.intval($raw['service_count']);
		$rec['usage'] = $run > 0 ? number_format($cpu, 1, ',', '.').' % · '.container_panel::bytes($mem) : '';
		$url = container_panel::deployment_proxy_url($raw);
		$rec['proxy'] = $url !== '' ? $app->functions->htmlentities($url) : '';
		$rec['description'] = $app->functions->htmlentities($raw['description']);
		return $rec;
	}
}

$list = new list_action;
$list->SQLOrderBy = 'ORDER BY container_deployment.deployment_id DESC';
$list->onLoad();
