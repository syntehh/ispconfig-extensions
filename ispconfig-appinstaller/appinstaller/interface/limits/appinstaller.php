<?php
// Client / reseller / client template limits of the appinstaller extension (core limit registry)
$lang_de = (isset($_SESSION['s']['language']) && $_SESSION['s']['language'] == 'de');
return array(
	'extension' => 'appinstaller',
	'min_core'  => '3.3.2',
	'section'   => array('id' => 'Appinstaller', 'title' => 'App-Installer', 'order' => 85),
	'limits'    => array(
		'limit_appinstaller' => array(
			'label'      => $lang_de ? 'Max. Anzahl an installierten Apps' : 'Max. number of installed apps',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '-1',
			'validators' => array(array('type' => 'ISINT', 'errmsg' => $lang_de ? 'Max. Anzahl an installierten Apps muss eine Zahl sein.' : 'Max. number of installed apps must be a number.')),
			'applies_to' => array('client', 'reseller', 'client_template'),
			'usage'      => array('db_table' => 'appinstaller_instance', 'db_where' => ''),
		),
		'limit_appinstaller_container' => array(
			'label'      => $lang_de ? 'Max. Anzahl an Container-Apps (Docker)' : 'Max. number of container apps (Docker)',
			'datatype'   => 'INTEGER',
			'formtype'   => 'TEXT',
			'default'    => '0',
			'validators' => array(array('type' => 'ISINT', 'errmsg' => $lang_de ? 'Max. Anzahl an Container-Apps muss eine Zahl sein.' : 'Max. number of container apps must be a number.')),
			'applies_to' => array('client', 'reseller', 'client_template'),
			'usage'      => array('db_table' => 'appinstaller_instance', 'db_where' => "kind IN ('container','service')"),
		),
	),
);
