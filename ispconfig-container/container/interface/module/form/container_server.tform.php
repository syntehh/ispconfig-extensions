<?php

$form['title']        = 'Server settings';
$form['description']  = '';
$form['name']         = 'container_server';
$form['action']       = 'container_server_edit.php';
$form['db_table']     = 'container_server';
$form['db_table_idx'] = 'container_server_id';
// master table, read by the servers directly: no datalog
$form['db_history']   = 'no';
$form['tab_default']  = 'server';
$form['list_default'] = 'container_server_list.php';
$form['auth']         = 'yes';

$form['auth_preset']['userid']     = 0;
$form['auth_preset']['groupid']    = 0;
$form['auth_preset']['perm_user']  = 'riud';
$form['auth_preset']['perm_group'] = 'riud';
$form['auth_preset']['perm_other'] = '';

$form['tabs']['server'] = array(
	'title'    => 'Server settings',
	'width'    => 100,
	'template' => 'templates/container_server_edit.htm',
	'fields'   => array(
		'server_id' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'SELECT',
			'datasource' => array(
				'type'        => 'SQL',
				'querystring' => 'SELECT server_id, server_name FROM server WHERE mirror_server_id = 0 AND web_server = 1 ORDER BY server_name',
				'keyfield'    => 'server_id',
				'valuefield'  => 'server_name'
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'server_id_error_empty'),
				1 => array('type' => 'UNIQUE', 'errmsg' => 'server_id_error_unique'),
			),
			'default'    => '',
			'value'      => ''
		),
		'docker_binary' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'REGEX', 'regex' => '~^/[A-Za-z0-9._/-]+$~', 'errmsg' => 'docker_binary_error_regex'),
			),
			'default'    => '/usr/bin/docker',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '255'
		),
		'bind_ip' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'ISIP', 'errmsg' => 'bind_ip_error_ip'),
			),
			'default'    => '127.0.0.1',
			'value'      => '',
			'width'      => '15',
			'maxlength'  => '45'
		),
		'port_min' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'RANGE', 'range' => '1024:65535', 'errmsg' => 'port_range_error'),
			),
			'default'    => '20000',
			'value'      => '',
			'width'      => '6',
			'maxlength'  => '5'
		),
		'port_max' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'RANGE', 'range' => '1024:65535', 'errmsg' => 'port_range_error'),
			),
			'default'    => '29999',
			'value'      => '',
			'width'      => '6',
			'maxlength'  => '5'
		),
		'pids_limit' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'RANGE', 'range' => '32:100000', 'errmsg' => 'pids_limit_error'),
			),
			'default'    => '512',
			'value'      => '',
			'width'      => '6',
			'maxlength'  => '6'
		),
		'log_max_size' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'REGEX', 'regex' => '/^[0-9]{1,6}[kmg]$/', 'errmsg' => 'log_max_size_error'),
			),
			'default'    => '10m',
			'value'      => '',
			'width'      => '6',
			'maxlength'  => '10'
		),
		'allow_image_user' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'n',
			'value'      => array(0 => 'n', 1 => 'y')
		),
		'allow_host_gateway' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'n',
			'value'      => array(0 => 'n', 1 => 'y')
		),
		'active' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'y',
			'value'      => array(0 => 'n', 1 => 'y')
		),
	)
);
