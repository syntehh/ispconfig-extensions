<?php

$liste['name']             = 'container_server';
$liste['table']            = 'container_server';
$liste['table_idx']        = 'container_server_id';
$liste['search_prefix']    = 'search_';
$liste['records_per_page'] = '15';
$liste['file']             = 'container_server_list.php';
$liste['edit_file']        = 'container_server_edit.php';
$liste['delete_file']      = 'container_server_del.php';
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
	'field'      => 'server_id',
	'datatype'   => 'INTEGER',
	'formtype'   => 'SELECT',
	'op'         => '=',
	'prefix'     => '',
	'suffix'     => '',
	'datasource' => array(
		'type'        => 'SQL',
		'querystring' => 'SELECT server_id, server_name FROM server WHERE mirror_server_id = 0 ORDER BY server_name',
		'keyfield'    => 'server_id',
		'valuefield'  => 'server_name'
	),
	'width'      => '',
	'value'      => ''
);
