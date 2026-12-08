<?php

$module['name']      = 'container';
$module['title']     = 'Container';
$module['template']  = 'module.tpl.htm';
$module['startpage'] = 'container/container_deployment_list.php';
$module['tab_width'] = '';
$module['order']     = '35';
$module['icon']      = 'icon icon-vm';

$items = array();
$items[] = array(
	'title'   => 'Add container',
	'target'  => 'content',
	'link'    => 'container/container_edit.php',
	'html_id' => 'container_edit'
);
$items[] = array(
	'title'   => 'My containers',
	'target'  => 'content',
	'link'    => 'container/container_list.php',
	'html_id' => 'container_list'
);
$module['nav'][] = array(
	'title' => 'Container Websites',
	'open'  => 1,
	'items' => $items
);

$items = array();
$items[] = array(
	'title'   => 'Add deployment',
	'target'  => 'content',
	'link'    => 'container/container_deployment_edit.php',
	'html_id' => 'container_deployment_edit'
);
$items[] = array(
	'title'   => 'My deployments',
	'target'  => 'content',
	'link'    => 'container/container_deployment_list.php',
	'html_id' => 'container_deployment_list'
);
$module['nav'][] = array(
	'title' => 'Custom Deployments',
	'open'  => 1,
	'items' => $items
);

$items = array();
$items[] = array(
	'title'   => 'Registries',
	'target'  => 'content',
	'link'    => 'container/container_registry_list.php',
	'html_id' => 'container_registry_list'
);
if($app->auth->is_admin()) {
	$items[] = array(
		'title'   => 'Server settings',
		'target'  => 'content',
		'link'    => 'container/container_server_list.php',
		'html_id' => 'container_server_list'
	);
}
$module['nav'][] = array(
	'title' => 'Settings',
	'open'  => 1,
	'items' => $items
);

$items = array();
$items[] = array(
	'title'   => 'Container module',
	'target'  => 'content',
	'link'    => 'container/container_help.php',
	'html_id' => 'container_help'
);
$module['nav'][] = array(
	'title' => 'Documentation',
	'open'  => 1,
	'items' => $items
);

unset($items);
