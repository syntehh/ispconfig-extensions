<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 * List definition.
 */

// Status labels for the search select (the list wordbook is loaded only later by the core)
$redisinst_lang = $app->functions->check_language($_SESSION['s']['language']);
if(!file_exists(ISPC_WEB_PATH.'/sites/lib/lang/'.$redisinst_lang.'_redisinst_instance_list.lng')) $redisinst_lang = 'en';
$app->load_language_file('web/sites/lib/lang/'.$redisinst_lang.'_redisinst_instance_list.lng');
unset($redisinst_lang);

// Name of the list
$liste["name"]             = "redisinst_instance";

// Database table
$liste["table"]            = "redisinst_instance";

// Index index field of the database table
$liste["table_idx"]        = "instance_id";

// Search Field Prefix
$liste["search_prefix"]    = "search_";

// Records per page
$liste["records_per_page"] = "15";

// Script File of the list
$liste["file"]             = "redisinst_instance_list.php";

// Script file of the edit form
$liste["edit_file"]        = "redisinst_instance_edit.php";

// Script File of the delete script
$liste["delete_file"]      = "redisinst_instance_del.php";

// Paging Template
$liste["paging_tpl"]       = "templates/paging.tpl.htm";

// Enable auth
$liste["auth"]             = "yes";


/*****************************************************
* Search fields
*****************************************************/

$liste["item"][] = array(
	'field'    => "active",
	'datatype' => "VARCHAR",
	'formtype' => "SELECT",
	'op'       => "=",
	'prefix'   => "",
	'suffix'   => "",
	'width'    => "",
	'value'    => array('y' => $app->lng('yes_txt'), 'n' => $app->lng('no_txt'))
);

$liste["item"][] = array(
	'field'      => "server_id",
	'datatype'   => "INTEGER",
	'formtype'   => "SELECT",
	'op'         => "=",
	'prefix'     => "",
	'suffix'     => "",
	'datasource' => array (
		'type'        => 'SQL',
		'querystring' => 'SELECT server_id,server_name FROM server WHERE {AUTHSQL} AND mirror_server_id = 0 ORDER BY server_name',
		'keyfield'    => 'server_id',
		'valuefield'  => 'server_name'
	),
	'width'      => "",
	'value'      => ""
);

$liste["item"][] = array(
	'field'      => "parent_domain_id",
	'datatype'   => "INTEGER",
	'formtype'   => "SELECT",
	'op'         => "=",
	'prefix'     => "",
	'suffix'     => "",
	'datasource' => array (
		'type'        => 'SQL',
		'querystring' => "SELECT domain_id,domain FROM web_domain WHERE type = 'vhost' AND {AUTHSQL} ORDER BY domain",
		'keyfield'    => 'domain_id',
		'valuefield'  => 'domain'
	),
	'width'      => "",
	'value'      => ""
);

$liste["item"][] = array(
	'field'    => "description",
	'datatype' => "VARCHAR",
	'formtype' => "TEXT",
	'op'       => "like",
	'prefix'   => "%",
	'suffix'   => "%",
	'width'    => "",
	'value'    => ""
);

$liste["item"][] = array(
	'field'    => "maxmemory",
	'datatype' => "INTEGER",
	'formtype' => "TEXT",
	'op'       => "=",
	'prefix'   => "",
	'suffix'   => "",
	'width'    => "",
	'value'    => ""
);

$liste["item"][] = array(
	'field'    => "status",
	'datatype' => "VARCHAR",
	'formtype' => "SELECT",
	'op'       => "=",
	'prefix'   => "",
	'suffix'   => "",
	'width'    => "",
	'value'    => array(
		'ok'      => $app->lng('redisinst_status_ok_txt'),
		'pending' => $app->lng('redisinst_status_pending_txt'),
		'stopped' => $app->lng('redisinst_status_stopped_txt'),
		'error'   => $app->lng('redisinst_status_error_txt')
	)
);
