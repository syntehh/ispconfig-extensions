<?php
require_once dirname(__DIR__).'/appinstaller_container.inc.php';

/**
 * Odoo (Community Edition) with its own PostgreSQL.
 *
 * - The major version is chosen at installation and stays: Odoo cannot move a database to the
 *   next major version on its own, so the image tag is never "latest".
 * - The database is created and the administrator is set by one-off containers BEFORE the
 *   server starts (pre_up): the website already points to the port, and a fresh Odoo database
 *   answers to admin/admin.
 * - Odoo connects as the role "odoo", which owns its database but must not create one. A
 *   server started with the name of a database that does not exist creates and initialises it
 *   on its own, again with admin/admin; without the right it only logs that. The database
 *   itself is made by the installer as the PostgreSQL superuser (local socket in the container).
 * - Configuration: the start script writes odoo.conf from the environment at every start.
 *   Nothing secret is on a command line (visible to every user of the host), and no config
 *   file lies in the website where its owner could replace it.
 * - The database manager is off (list_db) and the master password is random.
 * - Two HTTP workers: the websocket then runs on a second port, see proxy_locations in the catalog.
 */
class appinstaller_app_odoo extends appinstaller_container {

	const DB = 'odoo';

	/** writes the configuration, then runs the command (odoo, or a one-off odoo command) */
	const START_SCRIPT = <<<'SH'
umask 077
{
echo "[options]"
echo "admin_passwd = $ODOO_MASTER_PASSWORD"
echo "db_host = db"
echo "db_port = 5432"
echo "db_user = odoo"
echo "db_password = $ODOO_DB_PASSWORD"
echo "db_name = odoo"
echo "list_db = False"
echo "addons_path = /mnt/extra-addons"
echo "data_dir = /var/lib/odoo"
echo "http_interface = 0.0.0.0"
echo "proxy_mode = True"
echo "workers = 2"
echo "max_cron_threads = 1"
echo "limit_memory_soft = 671088640"
echo "limit_time_cpu = 600"
echo "limit_time_real = 1200"
} > "$ODOO_RC"
exec "$@"
SH;

	/** run by "odoo shell": the values arrive base64 encoded, never as arguments */
	const ADMIN_SCRIPT = <<<'PY'
import base64, json
p = json.loads(base64.b64decode('B64').decode())
admin = env.ref('base.user_admin')
vals = {'login': p['login'], 'password': p['password'], 'email': p['email']}
lang = env['res.lang'].with_context(active_test=False).search([('code', '=', p['lang'])], limit=1)
if lang and lang.active:
    vals['lang'] = p['lang']
admin.write(vals)
company = env.ref('base.main_company')
company.write({'name': p['company'], 'email': p['email']})
icp = env['ir.config_parameter'].sudo()
setp = icp.set_str if hasattr(icp, 'set_str') else icp.set_param
setp('web.base.url', p['url'])
setp('report.url', 'http://127.0.0.1:8069')
env.cr.commit()
print('ISPC-ODOO-OK')
PY;

	/** the major version of this instance: fixed at the first installation */
	public function version() {
		if(isset($this->state['odoo_version']) && preg_match('/^[0-9]{2}\.0$/D', (string)$this->state['odoo_version'])) return $this->state['odoo_version'];
		if(isset($this->params['version']) && preg_match('/^[0-9]{2}\.0$/D', (string)$this->params['version'])) return $this->params['version'];
		return $this->def['versions'][0];
	}

	public function odoo_lang() {
		return (isset($this->params['language']) && $this->params['language'] == 'de') ? 'de_DE' : 'en_US';
	}

	public function services() {
		return array(
			'db' => array(
				'image' => 'postgres:17-alpine',
				'memory' => 512,
				'volumes' => array('postgres:/var/lib/postgresql/data'),
				'environment' => array(
					// the superuser is only used by the installer; role and database of Odoo: prepare_database()
					'POSTGRES_USER' => 'postgres',
					'POSTGRES_PASSWORD' => $this->secret('pg_password', 32),
					'POSTGRES_DB' => 'postgres',
					'PGDATA' => '/var/lib/postgresql/data/pgdata',
				),
				'tmpfs' => array('/var/run/postgresql'),
				'healthcheck' => array('test' => array('CMD-SHELL', 'pg_isready -U postgres -d postgres'), 'interval' => '10s', 'timeout' => '5s', 'retries' => 10),
			),
			'odoo' => array(
				'image' => 'odoo:'.$this->version(),
				'memory' => 2048,
				'ports' => array('web' => 8069, 'websocket' => 8072),
				'depends_on' => array('db' => array('condition' => 'service_healthy')),
				'volumes' => array('data:/var/lib/odoo', 'addons:/mnt/extra-addons'),
				'entrypoint' => array('/bin/sh', '-ec', self::START_SCRIPT, 'odoo-start'),
				'command' => array('odoo'),
				'environment' => array(
					// the website UID has no passwd entry in the image
					'HOME' => '/var/lib/odoo',
					'USER' => 'odoo',
					'ODOO_RC' => '/tmp/odoo.conf',
					'ODOO_DB_PASSWORD' => $this->secret('db_password', 32),
					'ODOO_MASTER_PASSWORD' => $this->secret('master_password', 40),
				),
			),
		);
	}

	public function health_path() { return '/web/health'; }

	public function startup_timeout() { return 600; }

	/** SQL as the PostgreSQL superuser, through the local socket of the db container; the SQL goes in on stdin */
	private function psql($db, $sql) {
		return $this->compose(array('exec', '-T', 'db', 'psql', '-U', 'postgres', '-d', $db, '-v', 'ON_ERROR_STOP=1', '-At', '-f', '-'), array('input' => $sql, 'quiet' => true, 'log' => false, 'timeout' => 120));
	}

	private function psql_ok($db, $sql) {
		list($rc, $out) = $this->psql($db, $sql);
		if($rc != 0) throw new appinstaller_exception('PostgreSQL: '.mb_substr(trim($this->mask($out)), 0, 300));
		return $out;
	}

	private function drop_database() {
		$this->psql_ok('postgres', 'DROP DATABASE IF EXISTS "'.self::DB.'" WITH (FORCE);');
		$store = $this->data_dir().'/data/filestore/'.self::DB;
		if(is_dir($store) && !is_link($store)) $this->rm_as_web($store);
	}

	/** none = no database, ready = Odoo is installed in it, partial = an installation that did not finish */
	private function db_state() {
		if(trim($this->psql_ok('postgres', "SELECT 1 FROM pg_database WHERE datname = '".self::DB."';")) !== '1') return 'none';
		list($rc, $out) = $this->psql(self::DB, "SELECT state FROM ir_module_module WHERE name = 'base';");
		return ($rc == 0 && trim($out) === 'installed') ? 'ready' : 'partial';
	}

	/** a one-off Odoo container; its output is long, only warnings and errors go to the log */
	private function odoo_run(array $args, $input, $timeout) {
		$this->log('$ odoo '.implode(' ', $args));
		list($rc, $out) = $this->compose(array_merge(array('run', '--rm', '-T', 'odoo', 'odoo'), $args), array('input' => $input, 'timeout' => $timeout, 'quiet' => true, 'log' => false));
		$n = 0;
		foreach(explode("\n", $this->mask($out)) as $line) {
			if(!preg_match('/ (WARNING|ERROR|CRITICAL) |Traceback|Error:/', $line) || strpos($line, 'invalid addons directory') !== false) continue;
			if(++$n > 15) break;
			$this->log('  '.mb_substr(trim($line), 0, 400));
		}
		return array($rc, $out);
	}

	public function pre_up() {
		$this->state['odoo_version'] = $this->version();
		$this->save_state();

		$this->step(40, 'Starte die Datenbank', 'Starting the database');
		$this->compose_ok(array('up', '-d', '--wait', '--wait-timeout', '240', 'db'), array('timeout' => 420), 'docker compose up db');

		// the role of Odoo: owner of its database, no right to create databases or roles
		$this->psql_ok('postgres', "DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'odoo') THEN CREATE ROLE odoo LOGIN; END IF; END \$\$;\n"
			."ALTER ROLE odoo WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION PASSWORD '".$this->secret('db_password', 32)."';");

		$state = $this->db_state();
		if($state == 'partial') {
			// an installation that broke off: there is no usable Odoo database yet, start again
			$this->log($this->tr('Unfertige Datenbank gefunden, sie wird neu angelegt', 'Found an unfinished database, creating it again'));
			$this->drop_database();
			$state = 'none';
		}
		if($state == 'none') {
			$this->step(45, 'Lege die Odoo-Datenbank an (einige Minuten)', 'Creating the Odoo database (a few minutes)');
			// like Odoo creates it: template0, collation C; pg_trgm for the search indexes
			$this->psql_ok('postgres', 'CREATE DATABASE "'.self::DB."\" OWNER odoo ENCODING 'unicode' LC_COLLATE 'C' TEMPLATE template0;");
			$this->psql_ok(self::DB, 'CREATE EXTENSION IF NOT EXISTS pg_trgm;');
			$args = array('-d', self::DB, '-i', 'base', '--stop-after-init', '--no-http', '--workers=0', '--load-language='.$this->odoo_lang());
			// up to Odoo 18 a new database gets demo data unless told otherwise
			if(version_compare($this->version(), '19.0', '<')) $args[] = '--without-demo=all';
			list($rc, $out) = $this->odoo_run($args, null, 1800);
			if($rc != 0 || $this->db_state() != 'ready') throw new appinstaller_exception($this->tr('Die Odoo-Datenbank konnte nicht angelegt werden (siehe Protokoll).', 'The Odoo database could not be created (see log).'));
		} else {
			$this->log($this->tr('Die Odoo-Datenbank ist vorhanden', 'The Odoo database exists'));
		}

		$this->step(52, 'Richte den Administrator ein', 'Setting up the administrator');
		$p = array(
			'login' => $this->params['admin_email'],
			'password' => $this->admin_password(),
			'email' => $this->params['admin_email'],
			'lang' => $this->odoo_lang(),
			'company' => isset($this->params['site_title']) && trim($this->params['site_title']) !== '' ? trim($this->params['site_title']) : $this->web['domain'],
			'url' => rtrim($this->url(), '/'),
		);
		list($rc, $out) = $this->odoo_run(array('shell', '-d', self::DB, '--no-http', '--workers=0'), str_replace('B64', base64_encode(json_encode($p)), self::ADMIN_SCRIPT), 600);
		if($rc != 0 || strpos($out, 'ISPC-ODOO-OK') === false) {
			// never keep a database that still answers to admin/admin
			try { $this->drop_database(); } catch(Throwable $e) { $this->log($e->getMessage()); }
			throw new appinstaller_exception($this->tr('Der Odoo-Administrator konnte nicht eingerichtet werden (siehe Protokoll).', 'The Odoo administrator could not be set up (see log).'));
		}
		$this->log('Odoo: '.$this->tr('Administrator eingerichtet: ', 'administrator set up: ').$this->params['admin_email']);
	}

	public function post_up() {
		// the proof that the app works: a login with the new credentials
		list($code, $body) = $this->api('POST', '/web/session/authenticate', array('jsonrpc' => '2.0', 'params' => array(
			'db' => self::DB, 'login' => $this->params['admin_email'], 'password' => $this->admin_password())));
		$j = json_decode($body, true);
		if($code != 200 || !is_array($j) || empty($j['result']['uid'])) {
			throw new appinstaller_exception('Odoo: '.$this->tr('Die Anmeldung mit den neuen Zugangsdaten ist fehlgeschlagen', 'the login with the new credentials failed').' (HTTP '.$code.')');
		}
		$this->log('Odoo: '.$this->tr('Anmeldung geprüft', 'login verified'));
	}

	/** the image label carries the version of the base system, not of Odoo */
	public function image_version() {
		list($rc, $out) = $this->compose(array('exec', '-T', 'odoo', 'odoo', '--version'), array('quiet' => true, 'log' => false, 'timeout' => 60));
		if($rc == 0 && preg_match('/Odoo Server\s+([0-9][0-9A-Za-z.+_-]{1,40})/', $out, $m)) return $m[1];
		return $this->version();
	}

	public function hint() {
		$addons = 'private/apps/'.$this->id().'/addons';
		return $this->tr(
			'Anmeldung mit der E-Mail-Adresse. Vor der Buchhaltung unter Einstellungen → Unternehmen das Land setzen; für E-Mails einen Postausgangsserver eintragen. Eigene Module: Ordner '.$addons.' der Website, danach die App neu starten und in Odoo die App-Liste aktualisieren.',
			'Log in with the e-mail address. Set the country under Settings → Companies before installing accounting; add an outgoing mail server for e-mails. Own modules: folder '.$addons.' of the website, then restart the app and update the apps list in Odoo.');
	}
}
