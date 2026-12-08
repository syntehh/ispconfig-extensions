<?php

$liste['name']             = 'container';
$liste['table']            = 'container_instance';
$liste['table_idx']        = 'container_id';
$liste['search_prefix']    = 'search_';
$liste['records_per_page'] = '15';
$liste['file']             = 'container_list.php';
$liste['edit_file']        = 'container_edit.php';
$liste['delete_file']      = 'container_del.php';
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
		'querystring' => 'SELECT server_id, server_name FROM server WHERE {AUTHSQL} AND mirror_server_id = 0 ORDER BY server_name',
		'keyfield'    => 'server_id',
		'valuefield'  => 'server_name'
	),
	'width'      => '',
	'value'      => ''
);

$liste['item'][] = array(
	'field'      => 'parent_domain_id',
	'datatype'   => 'INTEGER',
	'formtype'   => 'SELECT',
	'op'         => '=',
	'prefix'     => '',
	'suffix'     => '',
	'datasource' => array(
		'type'        => 'SQL',
		'querystring' => "SELECT domain_id, domain FROM web_domain WHERE type = 'vhost' AND {AUTHSQL} ORDER BY domain",
		'keyfield'    => 'domain_id',
		'valuefield'  => 'domain'
	),
	'width'      => '',
	'value'      => ''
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
	'field'    => 'image',
	'datatype' => 'VARCHAR',
	'formtype' => 'TEXT',
	'op'       => 'like',
	'prefix'   => '%',
	'suffix'   => '%',
	'width'    => '',
	'value'    => ''
);
