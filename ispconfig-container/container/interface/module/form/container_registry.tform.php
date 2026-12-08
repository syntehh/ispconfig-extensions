<?php

$form['title']        = 'Registry';
$form['description']  = '';
$form['name']         = 'container_registry';
$form['action']       = 'container_registry_edit.php';
$form['db_table']     = 'container_registry';
$form['db_table_idx'] = 'registry_id';
// master table, read by the servers directly: no datalog
$form['db_history']   = 'no';
$form['tab_default']  = 'registry';
$form['list_default'] = 'container_registry_list.php';
$form['auth']         = 'yes';

$form['auth_preset']['userid']     = 0;
$form['auth_preset']['groupid']    = 0;
$form['auth_preset']['perm_user']  = 'riud';
$form['auth_preset']['perm_group'] = 'riud';
$form['auth_preset']['perm_other'] = '';

$form['tabs']['registry'] = array(
	'title'    => 'Registry',
	'width'    => 100,
	'template' => 'templates/container_registry_edit.htm',
	'fields'   => array(
		'name' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'STRIPTAGS'),
				1 => array('event' => 'SAVE', 'type' => 'TRIM'),
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'name_error_empty'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '64'
		),
		'registry_host' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
				1 => array('event' => 'SAVE', 'type' => 'TOLOWER'),
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'registry_host_error_empty'),
				1 => array('type' => 'REGEX', 'regex' => '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*(?::[0-9]{1,5})?$/', 'errmsg' => 'registry_host_error_regex'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '255'
		),
		'username' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array(
				0 => array('event' => 'SAVE', 'type' => 'TRIM'),
			),
			'validators' => array(
				0 => array('type' => 'NOTEMPTY', 'errmsg' => 'username_error_empty'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '255'
		),
		'password' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'PASSWORD',
			// docker login needs the secret itself
			'encryption' => 'CLEARTEXT',
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '1024'
		),
		'active' => array(
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'default'    => 'y',
			'value'      => array(0 => 'n', 1 => 'y')
		),
	)
);
