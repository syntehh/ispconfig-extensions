<?php

$form['title']        = 'Container';
$form['description']  = '';
$form['name']         = 'container';
$form['action']       = 'container_edit.php';
$form['db_table']     = 'container_instance';
$form['db_table_idx'] = 'container_id';
$form['db_history']   = 'yes';
$form['tab_default']  = 'container';
$form['list_default'] = 'container_list.php';
$form['auth']         = 'yes';

$form['auth_preset']['userid']     = 0;
$form['auth_preset']['groupid']    = 0;
$form['auth_preset']['perm_user']  = 'riud';
$form['auth_preset']['perm_group'] = 'riud';
$form['auth_preset']['perm_other'] = '';

$form['tabs']['container'] = array(
	'title'    => 'Container',
	'width'    => 100,
	'template' => 'templates/container_edit.htm',
	'fields'   => array(
		'parent_domain_id' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'SELECT',
			'default'    => '',
			'datasource' => array(
				'type'        => 'SQL',
				'querystring' => "SELECT web_domain.domain_id, CONCAT(web_domain.domain, ' :: ', server.server_name) AS parent_domain FROM web_domain, server, container_server WHERE web_domain.type = 'vhost' AND web_domain.server_id = server.server_id AND container_server.server_id = server.server_id AND container_server.active = 'y' AND {AUTHSQL::web_domain} ORDER BY web_domain.domain",
				'keyfield'    => 'domain_id',
				'valuefield'  => 'parent_domain'
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'parent_domain_id_error_empty'),
			),
			'value'      => ''
		),
		'name' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
				1 => array('event' => 'SAVE', 'type' => 'TOLOWER'),
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'name_error_empty'),
				1 => array('type' => 'REGEX', 'regex' => '/^[a-z0-9][a-z0-9_.-]{0,62}$/', 'errmsg' => 'name_error_regex'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '63'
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
			'width'      => '30',
			'maxlength'  => '255'
		),
		'image' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'image_error_empty'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '255'
		),
		'registry_id' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'SELECT',
			'default'    => '0',
			'datasource' => array(
				'type'        => 'SQL',
				'querystring' => "SELECT registry_id, CONCAT(name, ' (', registry_host, ')') AS registry_name FROM container_registry WHERE active = 'y' AND {AUTHSQL} ORDER BY name",
				'keyfield'    => 'registry_id',
				'valuefield'  => 'registry_name'
			),
			'value'      => array(0 => 'registry_public_txt')
		),
		'entrypoint' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
			),
			'validators' => array(
				0 => array('type' => 'REGEX', 'regex' => '/^[A-Za-z0-9_.\/+-]{0,255}$/', 'errmsg' => 'entrypoint_error_regex'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '255'
		),
		'command' => array(
			'datatype'   => 'TEXT',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '2000'
		),
		'ports' => array(
			'datatype'   => 'TEXT',
			'formtype'   => 'TEXTAREA',
			'default'    => '',
			'value'      => '',
			'cols'       => '30',
			'rows'       => '3'
		),
		'env' => array(
			'datatype'   => 'TEXT',
			'formtype'   => 'TEXTAREA',
			'default'    => '',
			'value'      => '',
			'cols'       => '30',
			'rows'       => '5'
		),
		'volumes' => array(
			'datatype'   => 'TEXT',
			'formtype'   => 'TEXTAREA',
			'default'    => '',
			'value'      => '',
			'cols'       => '30',
			'rows'       => '3'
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
			'width'      => '7',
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
			'width'      => '5',
			'maxlength'  => '5'
		),
		'run_as_site_user' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'y',
			'value'      => array(0 => 'n', 1 => 'y')
		),
		'restart_policy' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'SELECT',
			'default'    => 'unless-stopped',
			'valuelimit' => 'list:unless-stopped,always,on-failure,no',
			'value'      => array('unless-stopped' => 'unless-stopped', 'always' => 'always', 'on-failure' => 'on-failure', 'no' => 'no')
		),
		'proxy_port' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'validators' => array(
				0 => array('type' => 'ISINT', 'errmsg' => 'proxy_port_error_int'),
			),
			'default'    => '0',
			'value'      => '',
			'width'      => '5',
			'maxlength'  => '5'
		),
		'active' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'y',
			'value'      => array(0 => 'n', 1 => 'y')
		),
		// Set by the controller in onSubmit, never taken from the request
		'server_id' => array(
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '0',
			'value'      => ''
		),
		'port_map' => array(
			'datatype'   => 'TEXT',
			'formtype'   => 'TEXT',
			'default'    => '',
			'value'      => ''
		),
		'admin_locked' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'default'    => 'n',
			'value'      => ''
		),
	)
);
