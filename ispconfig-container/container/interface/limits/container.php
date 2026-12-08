<?php
// ISPConfig extension "container": client / reseller / client template limits.
// Picked up by the core limit registry (interface/lib/classes/limits_registry.inc.php).
global $app;
$de = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de');

return array(
	'extension' => 'container',
	'min_core'  => '3.3.2',
	'section'   => array(
		'id'    => 'Container',
		'title' => 'Container',
		'order' => 75,
	),
	'limits' => array(
		'limit_container' => array(
			'label'      => $de ? 'Max. Anzahl an Containern' : 'Max. number of containers',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '0',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $de ? 'Die max. Anzahl an Containern muss eine Zahl sein.' : 'Max. number of containers must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
			'usage'      => array('db_table' => 'container_instance', 'db_where' => ''),
		),
		'limit_container_deployment' => array(
			'label'      => $de ? 'Max. Anzahl an Docker-Compose-Deployments' : 'Max. number of Docker Compose deployments',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '0',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $de ? 'Die max. Anzahl an Deployments muss eine Zahl sein.' : 'Max. number of deployments must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
			'usage'      => array('db_table' => 'container_deployment', 'db_where' => ''),
		),
		'limit_container_ram' => array(
			'label'      => $de ? 'Max. Arbeitsspeicher pro Container (MB)' : 'Max. memory per container (MB)',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '1024',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $de ? 'Der Arbeitsspeicher pro Container muss eine Zahl sein.' : 'Max. memory per container must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
		),
		'limit_container_cpu' => array(
			'label'      => $de ? 'Max. CPU pro Container (% eines Kerns)' : 'Max. CPU per container (% of a core)',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '100',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $de ? 'Das CPU-Limit pro Container muss eine Zahl sein.' : 'Max. CPU per container must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
		),
	),
);
