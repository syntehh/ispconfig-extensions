<?php
// ISPConfig-Extension "dbversions": Limits für Kunden, Reseller und Kundenvorlagen
$dbv_de = isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de';
$dbv_types = "'mysql-8.0','mysql-8.4','mysql-9.7','mariadb-10.11','mariadb-11.4','mariadb-11.8','pgsql-14','pgsql-15','pgsql-16','pgsql-17','pgsql-18'";
return array(
	'extension' => 'dbversions',
	'min_core' => '3.3.2',
	'section' => array(
		'id' => 'Dbversions',
		'title' => $dbv_de ? 'Container-Datenbanken' : 'Container databases',
		'order' => 45,
	),
	'limits' => array(
		'limit_dbversions' => array(
			'label' => $dbv_de ? 'Max. Anzahl an Container-Datenbanken' : 'Max. number of container databases',
			'datatype' => 'INTEGER',
			'formtype' => 'TEXT',
			'default' => '0',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $dbv_de ? 'Max. Anzahl an Container-Datenbanken muss eine Zahl sein.' : 'Max. number of container databases must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
			'usage' => array(
				'db_table' => 'web_database',
				'db_where' => "type IN (".$dbv_types.")",
			),
		),
		'limit_dbversions_memory' => array(
			'label' => $dbv_de ? 'Max. Arbeitsspeicher pro Container-Datenbank (MB)' : 'Max. memory per container database (MB)',
			'datatype' => 'INTEGER',
			'formtype' => 'TEXT',
			'default' => '1024',
			'validators' => array(
				array('type' => 'ISINT', 'errmsg' => $dbv_de ? 'Max. Arbeitsspeicher muss eine Zahl sein.' : 'Max. memory must be a number.'),
			),
			'applies_to' => array('client', 'reseller', 'client_template'),
		),
	),
);
