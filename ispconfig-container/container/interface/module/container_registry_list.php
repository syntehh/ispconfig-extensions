<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$list_def_file = 'list/container_registry.list.php';

$app->auth->check_module_permissions('container');

$app->uses('listform_actions');
$app->listform_actions->SQLOrderBy = 'ORDER BY container_registry.name';
$app->listform_actions->onLoad();
