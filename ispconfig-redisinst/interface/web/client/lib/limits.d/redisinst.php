<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 *
 * Client / reseller / client template limits, registered through the core
 * limit registry (interface/lib/classes/limits_registry.inc.php).
 * The columns are created by install/installer.php.
 *
 * The registry takes plain label strings, so the language is picked here.
 */
$redisinst_de = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de');

return array(
	'extension' => 'redisinst',
	'min_core'  => '3.3.2',
	'section'   => array(
		'id'    => 'Redisinst',
		'title' => 'Redis',
		'order' => 80,
	),
	'limits'    => array(
		'limit_redisinst' => array(
			'label'      => $redisinst_de ? 'Max. Anzahl Redis-Instanzen' : 'Max. number of Redis instances',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '-1',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $redisinst_de ? 'Max. Anzahl Redis-Instanzen muss eine Zahl sein.' : 'Max. number of Redis instances must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
			'usage'      => array('db_table' => 'redisinst_instance', 'db_where' => ''),
		),
		'limit_redisinst_memory' => array(
			'label'      => $redisinst_de ? 'Max. Redis-Arbeitsspeicher gesamt (MB)' : 'Max. total Redis memory (MB)',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '-1',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $redisinst_de ? 'Max. Redis-Arbeitsspeicher muss eine Zahl sein.' : 'Max. Redis memory must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
			'usage'      => array('db_table' => 'redisinst_instance', 'db_where' => '', 'q_type' => 'maxmemory'),
		),
	),
);
