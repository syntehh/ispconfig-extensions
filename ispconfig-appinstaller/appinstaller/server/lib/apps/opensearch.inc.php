<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

class appinstaller_app_opensearch extends appinstaller_container {

	public function services() {
		return array(
			'opensearch' => array(
				'image' => 'opensearchproject/opensearch:3',
				'memory' => 1536,
				'ports' => array('http' => 9200),
				// the image only runs as its own user (1000, /usr/share/opensearch is 0700): data in a Docker volume
				'user' => 'image',
				'volumes' => array('@data:/usr/share/opensearch/data'),
				'environment' => array(
					'discovery.type' => 'single-node',
					'DISABLE_SECURITY_PLUGIN' => 'true',
					'DISABLE_INSTALL_DEMO_CONFIG' => 'true',
					'bootstrap.memory_lock' => 'false',
					'OPENSEARCH_JAVA_OPTS' => '-Xms768m -Xmx768m',
					'cluster.name' => 'ispc-app'.$this->id(),
					'node.name' => 'node1',
				),
			),
		);
	}

	public function health_path() { return '/_cluster/health'; }

	public function startup_timeout() { return 420; }

	public function hint() {
		$ports = $this->ports();
		return $this->tr('Erreichbar für Anwendungen dieser Website unter ', 'Reachable for applications of this website at ').'http://127.0.0.1:'.$ports['http'][0].' '.$this->tr('(ohne Anmeldung, nur lokal).', '(no authentication, local only).');
	}
}
