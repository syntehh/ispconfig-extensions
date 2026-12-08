<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$list_def_file = 'list/container.list.php';

$app->auth->check_module_permissions('container');

$app->uses('container_spec');
$app->load('listform_actions');

class list_action extends listform_actions {

	private $status = null;
	private $bind_ip = array();
	private $wb_state = array();

	private function load_status() {
		global $app;
		if($this->status !== null) return;
		$this->status = array();
		$rows = $app->db->queryAllRecords("SELECT container_id, state, status_text, cpu_percent, mem_usage, mem_limit FROM container_status");
		if(is_array($rows)) foreach($rows as $r) $this->status[$r['container_id']] = $r;
		$rows = $app->db->queryAllRecords("SELECT server_id, bind_ip FROM container_server");
		if(is_array($rows)) foreach($rows as $r) $this->bind_ip[$r['server_id']] = $r['bind_ip'];
		$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_container.lng';
		if(!file_exists($lng_file)) $lng_file = 'lib/lang/en_container.lng';
		$wb = array();
		include $lng_file;
		$this->wb_state = $wb;
	}

	public function prepareDataRow($rec) {
		global $app;
		$this->load_status();
		$raw_server_id = $rec['server_id'];
		$raw = $rec;
		$rec = parent::prepareDataRow($rec);

		$st = isset($this->status[$raw['container_id']]) ? $this->status[$raw['container_id']] : array('state' => 'pending', 'status_text' => '', 'cpu_percent' => 0, 'mem_usage' => 0, 'mem_limit' => 0);
		$state = $st['state'] != '' ? $st['state'] : 'pending';
		$classes = array('running' => 'success', 'pending' => 'warning', 'pulling' => 'warning', 'created' => 'warning', 'restarting' => 'warning', 'exited' => 'default', 'disabled' => 'default', 'paused' => 'default');
		$rec['state_class'] = isset($classes[$state]) ? $classes[$state] : 'danger';
		$rec['state_txt'] = isset($this->wb_state['state_'.$state.'_txt']) ? $this->wb_state['state_'.$state.'_txt'] : $app->functions->htmlentities($state);
		$rec['state_title'] = $app->functions->htmlentities($st['status_text']);
		$rec['usage'] = ($state == 'running') ? number_format((float)$st['cpu_percent'], 1, ',', '.').' % · '.round($st['mem_usage'] / 1048576).' / '.round($st['mem_limit'] / 1048576).' MiB' : '';

		$ip = isset($this->bind_ip[$raw_server_id]) ? $this->bind_ip[$raw_server_id] : '127.0.0.1';
		$eps = array();
		foreach(container_spec::parse_port_map($raw['port_map']) as $p) $eps[] = $ip.':'.$p['host'].' &rarr; '.$p['container'].($p['proto'] == 'udp' ? '/udp' : '');
		$rec['endpoints'] = implode('<br>', $eps);
		$rec['image'] = $app->functions->htmlentities($raw['image']);
		$rec['name'] = $app->functions->htmlentities($raw['name']);
		return $rec;
	}
}

$list = new list_action;
$list->SQLOrderBy = 'ORDER BY container_instance.name';
$list->onLoad();
