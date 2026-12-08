<?php

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');
$app->uses('tpl');
$app->tpl->newTemplate('listpage.tpl.htm');
$lang = $app->functions->check_language($_SESSION['s']['language']);
$app->tpl->setInclude('content_tpl', 'templates/container_help_'.($lang == 'de' ? 'de' : 'en').'.htm');
$app->tpl_defaults();
$app->tpl->pparse();
