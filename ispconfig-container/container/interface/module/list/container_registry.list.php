<?php

$liste['name']             = 'container_registry';
$liste['table']            = 'container_registry';
$liste['table_idx']        = 'registry_id';
$liste['search_prefix']    = 'search_';
$liste['records_per_page'] = '15';
$liste['file']             = 'container_registry_list.php';
$liste['edit_file']        = 'container_registry_edit.php';
$liste['delete_file']      = 'container_registry_del.php';
$liste['paging_tpl']       = 'templates/paging.tpl.htm';
$liste['auth']             = 'yes';

$liste['item'][] = array(
	'field'    => 'active',
	'datatype' => 'VARCHAR',
	'formtype' => 'SELECT',
	'op'       => '=',
	'prefix'   => '',
	'suffix'   => '',
	'width'    => '',
	'value'    => array('y' => $app->lng('yes_txt'), 'n' => $app->lng('no_txt'))
);

$liste['item'][] = array(
	'field'    => 'name',
	'datatype' => 'VARCHAR',
	'formtype' => 'TEXT',
	'op'       => 'like',
	'prefix'   => '%',
	'suffix'   => '%',
	'width'    => '',
	'value'    => ''
);

$liste['item'][] = array(
	'field'    => 'registry_host',
	'datatype' => 'VARCHAR',
	'formtype' => 'TEXT',
	'op'       => 'like',
	'prefix'   => '%',
	'suffix'   => '%',
	'width'    => '',
	'value'    => ''
);

$liste['item'][] = array(
	'field'    => 'username',
	'datatype' => 'VARCHAR',
	'formtype' => 'TEXT',
	'op'       => 'like',
	'prefix'   => '%',
	'suffix'   => '%',
	'width'    => '',
	'value'    => ''
);
