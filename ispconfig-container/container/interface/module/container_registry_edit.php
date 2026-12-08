<?php

$tform_def_file = 'form/container_registry.tform.php';

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

$app->auth->check_module_permissions('container');

$app->uses('tpl,tform,tform_actions');
$app->load('tform_actions');

class page_action extends tform_actions {

	function onSubmit() {
		global $app;
		// a new registry needs a password (on edit an empty field keeps the old one)
		if($this->id == 0 && trim((string)@$this->dataRecord['password']) == '') {
			$app->tform->errorMessage .= $app->tform->lng('password_error_empty').'<br />';
		}
		parent::onSubmit();
	}

	function onShowEnd() {
		global $app;
		$app->tpl->setVar('is_new', $this->id > 0 ? 0 : 1);
		parent::onShowEnd();
	}
}

$page = new page_action;
$page->onLoad();
