<?php

$form['title']        = 'deployment_head_txt';
$form['description']  = '';
$form['name']         = 'container_deployment';
$form['action']       = 'container_deployment_edit.php';
$form['db_table']     = 'container_deployment';
$form['db_table_idx'] = 'deployment_id';
$form['db_history']   = 'yes';
$form['tab_default']  = 'pod';
$form['list_default'] = 'container_deployment_list.php';
$form['auth']         = 'yes';

$form['auth_preset']['userid']     = 0;
$form['auth_preset']['groupid']    = 0;
$form['auth_preset']['perm_user']  = 'riud';
$form['auth_preset']['perm_group'] = 'riud';
$form['auth_preset']['perm_other'] = '';

$form['tabs']['pod'] = array(
	'title'    => 'Pod',
	'width'    => 100,
	'template' => 'templates/container_deployment_pod.htm',
	'fields'   => array(
		'parent_domain_id' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'SELECT',
			'default'    => '',
			'datasource' => array(
				'type'        => 'SQL',
				'querystring' => "SELECT web_domain.domain_id, web_domain.domain FROM web_domain, container_server WHERE web_domain.type = 'vhost' AND container_server.server_id = web_domain.server_id AND container_server.active = 'y' AND {AUTHSQL::web_domain} ORDER BY web_domain.domain",
				'keyfield'    => 'domain_id',
				'valuefield'  => 'domain'
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'parent_domain_id_error_empty'),
			),
			'value'      => array('' => 'select_please_txt')
		),
		'description' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'STRIPTAGS'),
				1 => array('event' => 'SAVE', 'type' => 'STRIPNL'),
			),
			'default'    => '',
			'value'      => '',
			'maxlength'  => '255'
		),
		'compose' => array(
			'datatype'   => 'TEXT',
			'formtype'   => 'TEXTAREA',
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'compose_error_empty'),
			),
			'default'    => '',
			'value'      => ''
		),
		'container_ssl' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'n',
			'value'      => array(0 => 'n', 1 => 'y')
		),
		'auto_update' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'SELECT',
			'default'    => 'none',
			'valuelimit' => 'list:none,daily,weekly',
			'value'      => array('none' => 'auto_update_none_txt', 'daily' => 'auto_update_daily_txt', 'weekly' => 'auto_update_weekly_txt')
		),
		'memory_limit' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'ISINT', 'errmsg' => 'memory_limit_error_int'),
				1 => array('type' => 'RANGE', 'range' => '16:1048576', 'errmsg' => 'memory_limit_error_range'),
			),
			'default'    => '256',
			'value'      => '',
			'maxlength'  => '7'
		),
		'cpu_limit' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'ISINT', 'errmsg' => 'cpu_limit_error_int'),
				1 => array('type' => 'RANGE', 'range' => '1:12800', 'errmsg' => 'cpu_limit_error_range'),
			),
			'default'    => '100',
			'value'      => '',
			'maxlength'  => '5'
		),
		'run_as_site_user' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'y',
			'value'      => array(0 => 'n', 1 => 'y')
		),
		'active' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'y',
			'value'      => array(0 => 'n', 1 => 'y')
		),
		'registry_host' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
				1 => array('event' => 'SAVE', 'type' => 'TOLOWER'),
			),
			'validators' => array(
				0 => array('type' => 'REGEX', 'regex' => '/^([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*(?::[0-9]{1,5})?)?$/', 'errmsg' => 'registry_host_error_regex'),
			),
			'default'    => '',
			'value'      => '',
			'maxlength'  => '255'
		),
		'registry_user' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
			),
			'default'    => '',
			'value'      => '',
			'maxlength'  => '255'
		),
		'registry_password' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'PASSWORD',
			'encryption' => 'CLEARTEXT',
			'default'    => '',
			'value'      => '',
			'maxlength'  => '1024'
		),
		// computed in the controller, never taken from the request
		'server_id' => array('datatype' => 'INTEGER', 'formtype' => 'TEXT', 'default' => '0', 'value' => ''),
		'port_map' => array('datatype' => 'TEXT', 'formtype' => 'TEXT', 'default' => '', 'value' => ''),
		'service_count' => array('datatype' => 'INTEGER', 'formtype' => 'TEXT', 'default' => '0', 'value' => ''),
		'admin_locked' => array('datatype' => 'VARCHAR', 'formtype' => 'TEXT', 'default' => 'n', 'value' => ''),
	)
);

// Status tabs only for existing deployments
$_ctr_id = isset($_REQUEST['id']) ? intval($_REQUEST['id']) : 0;
if($_ctr_id > 0) {
	foreach(array('container' => 'Container', 'statistics' => 'statistics_txt', 'backup' => 'Backup', 'log' => 'Log', 'compose' => 'Docker-Compose') as $_ctr_tab => $_ctr_title) {
		$form['tabs'][$_ctr_tab] = array(
			'title'    => $_ctr_title,
			'width'    => 100,
			'template' => 'templates/container_deployment_'.$_ctr_tab.'.htm',
			'fields'   => array()
		);
	}
}
unset($_ctr_id, $_ctr_tab, $_ctr_title);
