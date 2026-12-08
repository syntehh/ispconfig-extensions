<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 * Form definition (tform). Also used by the limit / auth checks of the core.
 */

$form["title"]        = "redisinst_instance_txt";
$form["description"]  = "";
$form["name"]         = "redisinst_instance";
$form["action"]       = "redisinst_instance_edit.php";
$form["db_table"]     = "redisinst_instance";
$form["db_table_idx"] = "instance_id";
$form["db_history"]   = "yes";
$form["tab_default"]  = "redis";
$form["list_default"] = "redisinst_instance_list.php";
$form["auth"]         = 'yes';

$form["auth_preset"]["userid"]     = 0;
$form["auth_preset"]["groupid"]    = 0;
$form["auth_preset"]["perm_user"]  = 'riud';
$form["auth_preset"]["perm_group"] = 'riud';
$form["auth_preset"]["perm_other"] = '';

$redisinst_policies = array(
	'allkeys-lru'     => 'allkeys-lru',
	'allkeys-lfu'     => 'allkeys-lfu',
	'volatile-lru'    => 'volatile-lru',
	'volatile-lfu'    => 'volatile-lfu',
	'allkeys-random'  => 'allkeys-random',
	'volatile-random' => 'volatile-random',
	'volatile-ttl'    => 'volatile-ttl',
	'noeviction'      => 'noeviction'
);

$form["tabs"]['redis'] = array (
	'title'    => "Redis",
	'width'    => 100,
	'template' => "templates/redisinst_instance_edit.htm",
	'fields'   => array (
		'server_id' => array (
			'datatype'   => 'INTEGER',
			'formtype'   => 'SELECT',
			'datasource' => array (
				'type'        => 'SQL',
				'querystring' => 'SELECT server_id,server_name FROM server WHERE mirror_server_id = 0 AND web_server = 1 AND {AUTHSQL} ORDER BY server_name',
				'keyfield'    => 'server_id',
				'valuefield'  => 'server_name'
			),
			'default'    => '',
			'value'      => ''
		),
		'parent_domain_id' => array (
			'datatype'   => 'INTEGER',
			'formtype'   => 'SELECT',
			'default'    => '',
			'datasource' => array (
				'type'        => 'SQL',
				'querystring' => "SELECT web_domain.domain_id, CONCAT(web_domain.domain, ' :: ', server.server_name) AS parent_domain FROM web_domain, server WHERE web_domain.type = 'vhost' AND web_domain.server_id = server.server_id AND {AUTHSQL::web_domain} ORDER BY web_domain.domain",
				'keyfield'    => 'domain_id',
				'valuefield'  => 'parent_domain'
			),
			'validators' => array (
				0 => array ('type' => 'NOTEMPTY', 'errmsg' => 'parent_domain_id_error_empty'),
			),
			'value'      => ''
		),
		'description' => array (
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array (
				0 => array ('event' => 'SAVE', 'type' => 'TRIM'),
				1 => array ('event' => 'SAVE', 'type' => 'STRIPTAGS'),
				2 => array ('event' => 'SAVE', 'type' => 'STRIPNL'),
			),
			'validators' => array (
				0 => array ('type' => 'REGEX', 'regex' => '/^[\p{L}\p{N} _.,:()\/+-]{0,64}$/u', 'errmsg' => 'description_error_regex'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '64'
		),
		'maxmemory' => array (
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'validators' => array (
				0 => array ('type' => 'ISINT', 'errmsg' => 'maxmemory_error_int'),
				1 => array ('type' => 'RANGE', 'range' => '8:262144', 'errmsg' => 'maxmemory_error_range'),
			),
			'default'    => '64',
			'value'      => '',
			'width'      => '10',
			'maxlength'  => '6'
		),
		'db_count' => array (
			'datatype'   => 'INTEGER',
			'formtype'   => 'SELECT',
			'default'    => '4',
			'value'      => array(1 => '1', 2 => '2', 3 => '3', 4 => '4', 6 => '6', 8 => '8', 16 => '16', 32 => '32')
		),
		'maxmemory_policy' => array (
			'datatype'   => 'VARCHAR',
			'formtype'   => 'SELECT',
			'default'    => 'allkeys-lru',
			'valuelimit' => 'list:'.implode(',', array_keys($redisinst_policies)),
			'value'      => $redisinst_policies
		),
		'persistence' => array (
			'datatype'   => 'VARCHAR',
			'formtype'   => 'SELECT',
			'default'    => 'none',
			'value'      => array('none' => 'persistence_none_txt', 'rdb' => 'persistence_rdb_txt', 'aof' => 'persistence_aof_txt')
		),
		'password' => array (
			'datatype'   => 'VARCHAR',
			'formtype'   => 'TEXT',
			'filters'    => array (
				0 => array ('event' => 'SAVE', 'type' => 'TRIM'),
			),
			'validators' => array (
				0 => array ('type' => 'REGEX', 'regex' => '/^([A-Za-z0-9]{16,64})?$/', 'errmsg' => 'password_error_regex'),
			),
			'default'    => '',
			'value'      => '',
			'width'      => '30',
			'maxlength'  => '64'
		),
		'active' => array (
			'datatype'   => 'VARCHAR',
			'formtype'   => 'CHECKBOX',
			'validators' => array (
				0 => array ('type' => 'REGEX', 'regex' => '/^(y|n)?$/', 'errmsg' => 'active_error'),
			),
			'default'    => 'y',
			'value'      => array(0 => 'n', 1 => 'y')
		),
	)
);

unset($redisinst_policies);
