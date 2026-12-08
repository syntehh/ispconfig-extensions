<?php
/*
 * redisinst - Redis instances per website for ISPConfig 3.3
 * Edit controller.
 */

/******************************************
* Begin Form configuration
******************************************/

$tform_def_file = "form/redisinst_instance.tform.php";

/******************************************
* End Form configuration
******************************************/

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Check permissions for module
$app->auth->check_module_permissions('sites');

// Loading classes
$app->uses('tpl,tform,tform_actions');
$app->load('tform_actions');

class page_action extends tform_actions {

	private $allowed_db_counts = array(1, 2, 3, 4, 6, 8, 16, 32);
	private $allowed_policies = array('noeviction', 'allkeys-lru', 'allkeys-lfu', 'allkeys-random',
		'volatile-lru', 'volatile-lfu', 'volatile-random', 'volatile-ttl');
	private $allowed_persistence = array('none', 'rdb', 'aof');

	function onShowNew() {
		global $app;

		// quick check before the form is shown; the exact check (incl. memory) runs on save
		if($_SESSION["s"]["user"]["typ"] == 'user') {
			if(!$app->tform->checkClientLimit('limit_redisinst')) {
				$app->error($app->tform->wordbook["limit_redisinst_txt"]);
			}
			if(!$app->tform->checkResellerLimit('limit_redisinst')) {
				$app->error('Reseller: '.$app->tform->wordbook["limit_redisinst_txt"]);
			}
		}

		parent::onShowNew();
	}

	function onShowEnd() {
		global $app;

		if($this->id > 0) {
			$app->tpl->setVar("edit_disabled", 1);
			$app->tpl->setVar("parent_domain_id_value", $this->dataRecord["parent_domain_id"], true);

			// Also reached after a failed save, where the core skips its read check:
			// only show connection data of records the user may read.
			$rec = $app->db->queryOneRecord("SELECT * FROM redisinst_instance WHERE instance_id = ? AND ".$app->tform->getAuthSQL('r'), $this->id);
			if(is_array($rec)) {
				$status = $rec['status'];
				$status_txt = isset($app->tform->wordbook['status_'.$status.'_txt']) ? $app->tform->wordbook['status_'.$status.'_txt'] : $status;
				$app->tpl->setVar('show_connection', 1);
				$app->tpl->setVar('status_value', $status, true);
				$app->tpl->setVar('status_label', $status_txt, true);
				$app->tpl->setVar('status_msg_value', $rec['status_msg'], true);
				$app->tpl->setVar('status_updated_value', (string)$rec['status_updated'], true);
				$app->tpl->setVar('memory_used_value', intval($rec['memory_used_mb']), true);
				$app->tpl->setVar('socket_path_value', $rec['socket_path'], true);
				$app->tpl->setVar('password_value', $rec['password'], true);
				$app->tpl->setVar('db_last_value', max(0, intval($rec['db_count']) - 1), true);
			}
		} else {
			$app->tpl->setVar("edit_disabled", 0);
		}

		parent::onShowEnd();
	}

	function onSubmit() {
		global $app;

		//* Updates: the user must be allowed to change this very record
		if($this->id > 0) {
			if(!$app->tform->checkPerm($this->id, 'u')) {
				$app->error($app->lng('error_no_view_permission'));
			}
			// the website can not be changed afterwards (the data lives inside it)
			$old = $app->db->queryOneRecord("SELECT parent_domain_id FROM redisinst_instance WHERE instance_id = ?", $this->id);
			if(!is_array($old)) $app->error($app->lng('error_no_view_permission'));
			$this->dataRecord['parent_domain_id'] = $old['parent_domain_id'];
		}

		//* Values of SELECT fields are not enforced by the form layer, check them here.
		if(!in_array(intval($this->dataRecord['db_count']), $this->allowed_db_counts, true)) {
			$app->tform->errorMessage .= $app->tform->lng('db_count_error').'<br />';
		}
		if(!in_array((string)$this->dataRecord['maxmemory_policy'], $this->allowed_policies, true)) {
			$app->tform->errorMessage .= $app->tform->lng('maxmemory_policy_error').'<br />';
		}
		if(!in_array((string)$this->dataRecord['persistence'], $this->allowed_persistence, true)) {
			$app->tform->errorMessage .= $app->tform->lng('persistence_error').'<br />';
		}

		//* The user must have read access on the website
		$parent_domain = $app->db->queryOneRecord("SELECT * FROM web_domain WHERE domain_id = ? AND type = 'vhost' AND ".$app->tform->getAuthSQL('r'), @$this->dataRecord["parent_domain_id"]);
		if(!$parent_domain || $parent_domain['domain_id'] != @$this->dataRecord['parent_domain_id']) {
			$app->tform->errorMessage .= $app->tform->lng("no_domain_perm").'<br />';
		} else {
			// never taken from the form
			$this->dataRecord["server_id"] = $parent_domain["server_id"];

			//* Limits of the client that owns the website, and of its reseller
			if($_SESSION["s"]["user"]["typ"] != 'admin') {
				$this->check_limits($parent_domain, intval($this->dataRecord['maxmemory']));
			}
		}

		//* Generate a password when none was entered
		if(!isset($this->dataRecord['password']) || trim($this->dataRecord['password']) == '') {
			$this->dataRecord['password'] = $this->generate_password(32);
		}

		parent::onSubmit();
	}

	function onAfterInsert() {
		global $app;

		$web = $app->db->queryOneRecord("SELECT server_id, sys_userid, sys_groupid, document_root FROM web_domain WHERE domain_id = ?", $this->dataRecord["parent_domain_id"]);

		// The instance is owned by the same group as the website (also when the admin or a reseller creates it)
		$app->db->query("UPDATE redisinst_instance SET server_id = ?, sys_groupid = ?, socket_path = ?, status = 'pending', status_msg = '' WHERE instance_id = ?",
			intval($web['server_id']), intval($web['sys_groupid']), $this->socket_path($web['document_root'], $this->id), $this->id);
	}

	function onAfterUpdate() {
		global $app;

		$app->db->query("UPDATE redisinst_instance SET status = 'pending', status_msg = '' WHERE instance_id = ?", $this->id);
	}

	/* ------------------------------------------------------------------ */

	private function socket_path($document_root, $id) {
		return rtrim($document_root, '/').'/private/redis/'.intval($id).'/redis.sock';
	}

	private function generate_password($length) {
		$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
		$max = strlen($chars) - 1;
		$pw = '';
		for($i = 0; $i < $length; $i++) {
			$pw .= $chars[random_int(0, $max)];
		}
		return $pw;
	}

	/**
	 * Instances and memory already used by a client (for a reseller: including
	 * all of its clients, sys_user.groups lists their groups), without this record.
	 */
	private function usage_of_client($client_id) {
		global $app;

		$user = $app->db->queryOneRecord("SELECT userid, `groups` FROM sys_user WHERE client_id = ?", intval($client_id));
		if(!is_array($user)) return array('number' => 0, 'mb' => 0);

		$groups = array_filter(array_map('intval', explode(',', (string)$user['groups'])));
		if(empty($groups)) $groups = array(-1);

		$rec = $app->db->queryOneRecord(
			"SELECT COUNT(instance_id) AS number, COALESCE(SUM(maxmemory),0) AS mb FROM redisinst_instance WHERE sys_groupid IN ? AND instance_id != ?",
			$groups, intval($this->id));
		return array('number' => intval($rec['number']), 'mb' => intval($rec['mb']));
	}

	private function check_limit_of_client($client, $new_memory, $prefix) {
		global $app;

		$usage = $this->usage_of_client($client['client_id']);

		if($this->id == 0 && intval($client['limit_redisinst']) >= 0 && $usage['number'] >= intval($client['limit_redisinst'])) {
			$app->tform->errorMessage .= $prefix.$app->tform->lng('limit_redisinst_txt').'<br />';
		}
		if(intval($client['limit_redisinst_memory']) >= 0 && $usage['mb'] + $new_memory > intval($client['limit_redisinst_memory'])) {
			$free = max(0, intval($client['limit_redisinst_memory']) - $usage['mb']);
			$app->tform->errorMessage .= $prefix.sprintf($app->tform->lng('limit_redisinst_memory_txt'), $free).'<br />';
		}
	}

	/**
	 * Limits are checked against the client that owns the website (not the logged in
	 * user), so a reseller creating an instance for one of its clients is counted
	 * against that client and against the reseller.
	 */
	private function check_limits($parent_domain, $new_memory) {
		global $app;

		$owner = $app->db->queryOneRecord(
			"SELECT client.client_id, client.parent_client_id, client.limit_redisinst, client.limit_redisinst_memory
			 FROM sys_group, client WHERE sys_group.client_id = client.client_id AND sys_group.groupid = ?",
			intval($parent_domain['sys_groupid']));
		if(!is_array($owner)) return; // website of the admin

		$this->check_limit_of_client($owner, $new_memory, '');

		if(intval($owner['parent_client_id']) > 0) {
			$reseller = $app->db->queryOneRecord(
				"SELECT client_id, limit_redisinst, limit_redisinst_memory FROM client WHERE client_id = ?",
				intval($owner['parent_client_id']));
			if(is_array($reseller)) $this->check_limit_of_client($reseller, $new_memory, 'Reseller: ');
		}
	}
}

$page = new page_action;
$page->onLoad();
