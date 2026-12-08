<?php

/*
 * ISPConfig extension "container"
 * Docker containers per website, managed from the ISPConfig panel.
 *
 * The framework (server/lib/classes/extension_installer.inc.php) runs the SQL
 * files, registers master_grants.list and calls enable()/disable() of this class.
 */

class container_installer extends extension_installer_base {

	private $name = 'container';

	public function __construct() {
		parent::__construct();
	}

	private $fresh_install = false;

	public function install() {
		global $app, $conf;
		$app->log('Installing extension container', LOGLEVEL_DEBUG);
		$this->fresh_install = true;

		// Only warn: a panel-only master without Docker is a valid setup.
		if(!$this->docker_available()) {
			$app->log('Extension container: docker CLI not found or daemon not reachable on this server. Containers can only run on servers with Docker.', LOGLEVEL_WARN);
		}
		parent::install();
	}

	public function update() {
		global $app;
		$app->log('Updating extension container', LOGLEVEL_DEBUG);
		// Remove the copied/linked files of the old version; enable() is
		// called by the framework after the migrations and installs the new
		// ones, so files dropped in the new version do not linger.
		$app->uses('extension_installer');
		$app->extension_installer->disable_files($this->name);
		parent::update();
	}

	public function uninstall() {
		global $app, $conf;
		$app->log('Uninstalling extension container', LOGLEVEL_DEBUG);

		// Stop and remove the containers this server runs for ISPConfig.
		// Data in the website directories (private/containers/) is kept.
		if($this->docker_available()) {
			$docker = $this->docker_binary();
			$ids = array();
			exec(escapeshellarg($docker).' ps -aq --filter label=ispconfig.managed=1 2>/dev/null', $ids);
			foreach($ids as $id) {
				$id = trim($id);
				if($id != '' && preg_match('/^[a-f0-9]{12,64}$/', $id)) {
					exec(escapeshellarg($docker).' rm -f '.escapeshellarg($id).' >/dev/null 2>&1');
				}
			}
			$nets = array();
			exec(escapeshellarg($docker).' network ls -q --filter label=ispconfig.managed=1 2>/dev/null', $nets);
			foreach($nets as $net) {
				$net = trim($net);
				if($net != '' && preg_match('/^[a-f0-9]{12,64}$/', $net)) {
					exec(escapeshellarg($docker).' network rm '.escapeshellarg($net).' >/dev/null 2>&1');
				}
			}
		}

		// generated compose files of the deployments
		if(is_dir('/var/lib/ispconfig-container') && !is_link('/var/lib/ispconfig-container')) {
			exec('rm -rf /var/lib/ispconfig-container');
		}

		// Note: do not delete the extension directory here. The framework
		// runs the uninstall SQL files from it afterwards and removes it then.
		parent::uninstall();
	}

	/*
	 * ISPConfig's IDS (PHPIDS) blocks form fields that look like shell code.
	 * Compose files, commands and environment variables legitimately contain
	 * such text; they are validated by container_spec/container_compose.
	 * The fields are added to ids.whitelist.custom in a marked block. As the
	 * custom file replaces the core whitelist, a new custom file starts as a
	 * copy of the core file.
	 */
	private $ids_custom = '/usr/local/ispconfig/security/ids.whitelist.custom';
	private $ids_core = '/usr/local/ispconfig/security/ids.whitelist';
	private $ids_begin = '# BEGIN ispconfig extension container';
	private $ids_end = '# END ispconfig extension container';

	private function ids_lines() {
		return array(
			'user:/container/container_deployment_edit.php:POST.compose',
			'user:/container/container_edit.php:POST.command',
			'user:/container/container_edit.php:POST.entrypoint',
			'user:/container/container_edit.php:POST.env',
			'user:/container/container_edit.php:POST.volumes',
		);
	}

	private function ids_strip($text) {
		return preg_replace('/\n?'.preg_quote($this->ids_begin, '/').'.*?'.preg_quote($this->ids_end, '/').'\n?/s', "\n", $text);
	}

	private function ids_whitelist_add() {
		if(is_file($this->ids_custom)) {
			$text = $this->ids_strip(file_get_contents($this->ids_custom));
		} elseif(is_file($this->ids_core)) {
			$text = "# Created by the ISPConfig extension \"container\" as copy of ids.whitelist.\n".file_get_contents($this->ids_core);
		} else {
			return;
		}
		$text = rtrim($text)."\n".$this->ids_begin."\n".implode("\n", $this->ids_lines())."\n".$this->ids_end."\n";
		file_put_contents($this->ids_custom, $text);
		@chmod($this->ids_custom, 0644);
	}

	private function ids_whitelist_remove() {
		if(!is_file($this->ids_custom)) return;
		$text = $this->ids_strip(file_get_contents($this->ids_custom));
		// a file we created and that holds nothing else than the core list is removed again
		if(strpos($text, '# Created by the ISPConfig extension "container"') === 0 && is_file($this->ids_core)) {
			$core = file_get_contents($this->ids_core);
			$rest = trim(substr($text, strpos($text, "\n") + 1));
			if($rest === trim($core)) { @unlink($this->ids_custom); return; }
		}
		file_put_contents($this->ids_custom, rtrim($text)."\n");
	}

	public function enable() {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->enable_files($this->name);
		$this->ids_whitelist_add();
		if($this->fresh_install) $this->enable_this_server();
		// limits.d is scanned per request, the copied module needs no cache flush.
		parent::enable();
	}

	public function disable() {
		global $app;
		$app->uses('extension_installer');
		$app->extension_installer->disable_files($this->name);
		$this->ids_whitelist_remove();
		parent::disable();
	}

	/*
	 * Fresh install: enable containers for this server when Docker runs here
	 * and the master database is local (container_server is a master table).
	 * Clients still see nothing until their container limits are raised.
	 */
	private function enable_this_server() {
		global $app, $conf;
		if(!$this->docker_available()) return;
		$tbl = $app->db->queryOneRecord("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'container_server'");
		if(empty($tbl)) return;
		$srv = $app->db->queryOneRecord("SELECT server_id FROM server WHERE server_id = ? AND web_server = 1", $conf['server_id']);
		if(!is_array($srv)) return;
		$app->db->query("INSERT IGNORE INTO container_server (sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other, server_id, docker_binary, active) VALUES (1, 1, 'riud', 'riud', '', ?, ?, 'y')", $conf['server_id'], $this->docker_binary());
		$app->log('Extension container: containers enabled for this server (Container > Server settings)', LOGLEVEL_DEBUG);
	}

	private function docker_binary() {
		foreach(array('/usr/bin/docker', '/usr/local/bin/docker') as $bin) {
			if(is_executable($bin)) return $bin;
		}
		return 'docker';
	}

	private function docker_available() {
		$out = array();
		$ret = 1;
		exec(escapeshellarg($this->docker_binary()).' info --format "{{.ServerVersion}}" 2>/dev/null', $out, $ret);
		return ($ret == 0 && !empty($out));
	}
}
