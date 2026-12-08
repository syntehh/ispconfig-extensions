<?php
/*
 * ispc-migrate - Shopware 6
 *
 * Layout on the target: the whole installation lives in <docroot>/web/,
 * ISPConfig's "web folder" option makes web/public the document root.
 *
 * Environment: Symfony's bootEnv() order is respected – a compiled .env.local.php
 * wins, otherwise .env < .env.local < .env.<APP_ENV> < .env.<APP_ENV>.local.
 */

final class ShopwareAdapter extends Adapter {

	public function name() { return 'shopware'; }

	public function detect(Source $src) {
		$p = $src->path;
		if(!$src->exists($p.'/bin/console') || !($src->exists($p.'/vendor/shopware/core') || $src->exists($p.'/src/Core'))) {
			throw new MigrateError($p.' ist keine Shopware-6-Installation (bin/console bzw. vendor/shopware/core fehlt).');
		}

		$compiled = null;
		if($src->exists($p.'/.env.local.php')) {
			$compiled = $src->phpJson('$e = include '.var_export($p.'/.env.local.php', true).'; echo json_encode(is_array($e) ? $e : null);');
		}
		$files = array();
		$contents = array();   // the copy's env files are written from these (managedFiles())
		$env = array();
		foreach(array('.env', '.env.local') as $f) {
			$c = $src->readFile($p.'/'.$f);
			$contents[$f] = $c;
			if($c !== null) { $files[] = $f; $env = array_merge($env, parse_dotenv($c)); }
		}
		$app_env = isset($env['APP_ENV']) ? $env['APP_ENV'] : 'prod';
		if(is_array($compiled) && isset($compiled['APP_ENV'])) $app_env = $compiled['APP_ENV'];
		if(!preg_match('/^[A-Za-z0-9_-]+$/', $app_env)) throw new MigrateError('Ungültiges APP_ENV "'.$app_env.'".');
		foreach(array('.env.'.$app_env, '.env.'.$app_env.'.local') as $f) {
			$c = $src->readFile($p.'/'.$f);
			$contents[$f] = $c;
			if($c !== null) { $files[] = $f; $env = array_merge($env, parse_dotenv($c)); }
		}
		if(is_array($compiled)) $env = $compiled;   // bootEnv uses only the compiled file then

		if(empty($env['DATABASE_URL'])) throw new MigrateError('DATABASE_URL nicht gefunden (.env*, .env.local.php).');
		$db = self::parseDbUrl($env['DATABASE_URL']);
		if($db === null || $db['name'] === '') throw new MigrateError('DATABASE_URL konnte nicht gelesen werden.');

		$version = '';
		$lock = $src->readFile($p.'/composer.lock');
		if($lock !== null) {
			$j = json_decode($lock, true);
			foreach(array('packages', 'packages-dev') as $k) {
				if(empty($j[$k])) continue;
				foreach($j[$k] as $pkg) {
					if($pkg['name'] === 'shopware/core') $version = ltrim($pkg['version'], 'v');
				}
			}
		}

		$redis_keys = array();
		foreach($env as $k => $v) {
			if(preg_match('#^rediss?://#i', (string)$v)) $redis_keys[] = $k;
		}
		list($code) = $src->exec('grep -rlqs "redis://" '.Shell::q($p.'/config/packages'));
		$redis_yaml = ($code === 0);

		$app_url = isset($env['APP_URL']) ? $env['APP_URL'] : '';
		return array(
			'version'    => $version !== '' ? $version : 'unbekannt',
			'db'         => $db,
			'app_env'    => $app_env,
			'env_files'  => $files,
			'env_contents' => $contents,
			'compiled'   => is_array($compiled),
			'compiled_env' => $compiled,
			'env'        => $env,
			'app_url'    => $app_url,
			'old_host'   => (string)parse_url($app_url, PHP_URL_HOST),
			'redis_keys' => $redis_keys,
			'redis_yaml' => $redis_yaml,
		);
	}

	public function warnings(array $info) {
		$w = array();
		$e = $info['env'];
		if(!empty($e['OPENSEARCH_URL']) || (!empty($e['SHOPWARE_ES_ENABLED']) && $e['SHOPWARE_ES_ENABLED'] !== '0')) {
			$w[] = 'OpenSearch/Elasticsearch ist konfiguriert ('.(isset($e['OPENSEARCH_URL']) ? $e['OPENSEARCH_URL'] : '').') und wird nicht mit umgezogen.';
		}
		foreach(array('MESSENGER_TRANSPORT_DSN', 'MAILER_DSN') as $k) {
			if(!empty($e[$k]) && preg_match('#://[^/]*(localhost|127\.0\.0\.1)#', $e[$k]) && !preg_match('#^rediss?://#', $e[$k])) {
				$w[] = $k.' zeigt auf einen lokalen Dienst der Quelle ('.$e[$k].') – auf dem Ziel prüfen.';
			}
		}
		if($info['redis_yaml']) $w[] = 'config/packages/*.yaml enthält redis://-Adressen – nach der Migration auf den neuen Socket anpassen.';
		return $w;
	}

	public function webFolder(array $info) { return 'public'; }

	public function webpresetKey(array $info) { return 'shopware6'; }

	public function webpresetSetsWebFolder(array $info) { return true; }

	public function wantsRedis(array $info) { return !empty($info['redis_keys']); }

	public function phpIni(array $info) {
		return implode("\n", array(
			'memory_limit = 512M',
			'upload_max_filesize = 64M',
			'post_max_size = 64M',
			'max_execution_time = 120',
			'zend.assertions = -1',
		));
	}

	public function nginxDirectives(array $info) {
		// "location /" replaces the one of the ISPConfig template, "@php ##merge##" extends it
		return implode("\n", array(
			'client_max_body_size 64M;',
			'',
			'location / {',
			'    try_files $uri /index.php$is_args$args;',
			'}',
			'',
			'location ~* ^.+\.(?:css|cur|js|jpe?g|gif|ico|png|svg|webp|avif|woff2?|ttf|eot)$ {',
			'    expires 1y;',
			'    add_header Cache-Control "public, must-revalidate, proxy-revalidate";',
			'    access_log off;',
			'    try_files $uri /index.php$is_args$args;',
			'}',
			'',
			'location @php { ##merge##',
			'    fastcgi_buffers 8 16k;',
			'    fastcgi_buffer_size 32k;',
			'    fastcgi_read_timeout 300s;',
			'}',
		));
	}

	public function excludes(array $info) {
		return array('/var/cache/*', '/var/log/*');
	}

	public function managedFiles(array $info) {
		return array_values(array_unique(array('/.env', '/.env.local', '/.env.local.php', '/.env.'.$info['app_env'], '/.env.'.$info['app_env'].'.local')));
	}

	/* ---------------------------------------------------------------
	 * Maintenance: remember which sales channels were already closed, so
	 * only the others are opened again (on the source and on the target).
	 * Note: Shopware's maintenance mode only blocks the storefront; Admin,
	 * Store API, scheduled tasks and workers of the source keep running.
	 * ------------------------------------------------------------- */

	public function sourceMaintenanceOn(Source $src, array &$info) {
		// on a repeated final run the source is already closed: keep the list of the first run
		list($code, $out) = isset($info['channels_open']) ? array(1, array())
			: $src->dbQuery($info['db'], 'SELECT LOWER(HEX(id)), maintenance FROM sales_channel');
		if($code === 0) {
			$info['channels_open'] = array();
			foreach($out as $row) {
				$c = explode("\t", trim($row));
				if(count($c) === 2 && $c[1] === '0') $info['channels_open'][] = $c[0];
			}
		}
		$src->mustExec($this->srcAsOwner($src, 'php bin/console sales-channel:maintenance:enable --all -q'), 'Wartungsmodus auf der Quelle');
	}

	public function sourceMaintenanceOff(Source $src, array $info) {
		if(!isset($info['channels_open'])) {
			$src->exec($this->srcAsOwner($src, 'php bin/console sales-channel:maintenance:disable --all -q'));
		} elseif($info['channels_open']) {
			$ids = implode(' ', array_map(array('Shell', 'q'), $info['channels_open']));
			$src->exec($this->srcAsOwner($src, 'php bin/console sales-channel:maintenance:disable '.$ids.' -q'));
		}
	}

	/* --------------------------------------------------------------- */

	public function configureDatabase(Target $t, array $info, array $ctx) {
		$this->writeEnv($t, $info, $this->envSet($info, $ctx, false));
		Log::ok('Umgebung der Kopie geschrieben: neue Datenbank'.($ctx['redis'] ? ', Redis' : '').', neue URL');
	}

	/** env values that differ on the copy */
	private function envSet(array $info, array $ctx, $warn) {
		$set = array('DATABASE_URL' => $this->dbUrl($ctx), 'APP_URL' => $ctx['url']);
		$redis_url = $ctx['redis'] ? 'redis://'.$ctx['redis']['password'].'@'.$ctx['redis']['socket_path'] : '';
		if($redis_url !== '') $set['REDIS_URL'] = $redis_url;
		foreach($info['redis_keys'] as $k) {
			if($redis_url !== '') $set[$k] = $redis_url;
			elseif($warn) Log::warn($k.' zeigt weiter auf das Redis der Quelle ('.$info['env'][$k].') – mit --redis=MB eine eigene Instanz anlegen.');
		}
		return $set;
	}

	public function configure(Target $t, array $info, array $ctx) {
		$app = $t->webDir();

		$set = $this->envSet($info, $ctx, true);
		$this->writeEnv($t, $info, $set);
		Log::ok('Umgebung angepasst ('.implode(', ', array_keys($set)).')');

		$this->updateDomains($t, $ctx, $info['old_host']);

		//* reopen exactly the sales channels that were open before the migration
		if(!empty($info['channels_open'])) {
			$in = implode(',', array_map(function($id) { return "'".preg_replace('/[^0-9a-f]/', '', $id)."'"; }, $info['channels_open']));
			$t->sql('UPDATE sales_channel SET maintenance = 0 WHERE LOWER(HEX(id)) IN ('.$in.')');
			Log::ok(count($info['channels_open']).' Verkaufskanal/-kanäle wieder geöffnet (vorher geschlossene bleiben geschlossen)');
		}

		$console = function($args, $what) use ($t, $app) {
			list($code, $out) = Shell::run($t->php('bin/console '.$args, $app));
			if($code !== 0) Log::warn($what.' fehlgeschlagen: '.implode(' ', array_slice($out, -3)));
			else Log::ok($what);
		};
		$console('cache:clear -q', 'Cache geleert');
		$console('theme:compile -q', 'Theme kompiliert');
	}

	private function dbUrl(array $ctx) {
		return 'mysql://'.rawurlencode($ctx['db_user']).':'.rawurlencode($ctx['db_pass']).'@localhost:3306/'.rawurlencode($ctx['db_name']);
	}

	/**
	 * Set variables in every env file that defines them (else in .env.local) and in a
	 * compiled .env.local.php. Files are read and written as the website user.
	 *
	 * Normally the files are built from the source's content (read in detect()), because
	 * rsync never copies them (managedFiles()). An env file the source doesn't have is
	 * removed on the target, so nothing stale (above all a compiled .env.local.php, which
	 * would win over everything) can point the copy somewhere else.
	 * $from_target: change the target's current files instead (ssl command, no detect()).
	 */
	private function writeEnv(Target $t, array $info, array $set, $from_target = false) {
		$app = $t->webDir();
		$names = array_unique(array('.env', '.env.local', '.env.'.$info['app_env'], '.env.'.$info['app_env'].'.local'));
		$from_source = !$from_target && isset($info['env_contents']);
		$files = array();
		foreach($names as $f) {
			$files[$f] = $from_source ? (isset($info['env_contents'][$f]) ? $info['env_contents'][$f] : null) : $t->readFile($app.'/'.$f);
		}

		foreach($set as $key => $value) {
			$done = false;
			foreach($files as $f => $c) {
				if($c !== null && preg_match('/^\s*(?:export\s+)?'.preg_quote($key, '/').'\s*=/m', $c)) {
					$files[$f] = dotenv_set($c, $key, $value);
					$done = true;
				}
			}
			if(!$done) $files['.env.local'] = dotenv_set((string)$files['.env.local'], $key, $value);
		}
		foreach($files as $f => $c) {
			if($c !== null) $t->writeFile($app.'/'.$f, $c, '0640');
			elseif($from_source) $t->runAsUser('rm -f -- '.Shell::q($app.'/'.$f));
		}

		$compiled_file = $app.'/.env.local.php';
		if($from_source) {
			if(is_array($info['compiled_env'])) {
				$code = '$in = json_decode(stream_get_contents(STDIN), true); $e = $in["env"]; foreach($in["set"] as $k => $v) $e[$k] = $v; '
					.'file_put_contents('.var_export($compiled_file, true).', "<?php\n\nreturn ".var_export($e, true).";\n", LOCK_EX) !== false or exit(1);';
				$t->mustRunAsUser(Shell::q($t->php).' -r '.Shell::q($code), '.env.local.php schreiben', null,
					json_encode(array('env' => $info['compiled_env'], 'set' => $set)));
			} else {
				$t->runAsUser('rm -f -- '.Shell::q($compiled_file));
			}
		} elseif($t->fileExists($compiled_file)) {
			// compiled env (composer dump-env): changes come over stdin as JSON
			$code = '$f = '.var_export($compiled_file, true).'; $e = include $f; if(!is_array($e)) exit(1); '
				.'foreach(json_decode(stream_get_contents(STDIN), true) as $k => $v) $e[$k] = $v; '
				.'file_put_contents($f, "<?php\n\nreturn ".var_export($e, true).";\n", LOCK_EX) !== false or exit(1);';
			$t->mustRunAsUser(Shell::q($t->php).' -r '.Shell::q($code), '.env.local.php anpassen', null, json_encode($set));
		}
	}

	/**
	 * Rewrite sales channel domains of the old host(s) to the new host. The url column
	 * is unique: if http:// and https:// of the old host both exist, each keeps its scheme;
	 * a url that would collide is reported instead of breaking the update.
	 */
	private function updateDomains(Target $t, array $ctx, $old_host) {
		$maps = array();
		if($old_host !== '' && $old_host !== $ctx['host']) $maps[strtolower($old_host)] = $ctx['host'];
		foreach($this->opt['map-domain'] as $m) {
			list($old, $new) = array_pad(explode('=', $m, 2), 2, '');
			if($old !== '' && $new !== '') $maps[strtolower($old)] = strtolower($new);
		}

		$urls = array_map('trim', $t->sql('SELECT url FROM sales_channel_domain'));
		$taken = array_fill_keys($urls, true);
		$changed = 0;
		foreach($urls as $url) {
			if(!preg_match('#^(https?)://([^/:]+)(.*)$#i', $url, $m) || !isset($maps[strtolower($m[2])])) continue;
			$new_host = $maps[strtolower($m[2])];
			$target = null;
			foreach(array_unique(array($ctx['scheme'], strtolower($m[1]))) as $scheme) {
				$candidate = $scheme.'://'.$new_host.$m[3];
				if(!isset($taken[$candidate])) { $target = $candidate; break; }
			}
			if($target === null) {
				Log::warn('Shop-Domain '.$url.' nicht umgeschrieben – Ziel-URL gibt es schon.');
				continue;
			}
			$t->sql("UPDATE sales_channel_domain SET url = '".addslashes($target)."' WHERE url = '".addslashes($url)."'");
			unset($taken[$url]);
			$taken[$target] = true;
			$changed++;
			Log::ok('Shop-Domain '.$url.' → '.$target);
		}
		if($changed === 0 && $maps) Log::info('Keine Shop-Domain mit '.implode(', ', array_keys($maps)).' gefunden.');

		foreach(array_keys($taken) as $u) {
			if(preg_match('#^https?://([^/:]+)#i', $u, $m) && strtolower($m[1]) !== strtolower($ctx['host'])) {
				Log::warn('Shop-Domain zeigt woandershin: '.$u.'  (mit --map-domain alt=neu umschreiben)');
			}
		}
	}

	public function switchUrl(Target $t, $old_url, array $ctx) {
		$this->writeEnvFromTarget($t, array('APP_URL' => $ctx['url']));
		// same host, http -> https (only where the https variant does not exist yet)
		$urls = array_map('trim', $t->sql('SELECT url FROM sales_channel_domain'));
		$taken = array_fill_keys($urls, true);
		foreach($urls as $url) {
			if(!preg_match('#^http://'.preg_quote($ctx['host'], '#').'(/.*)?$#i', $url, $m)) continue;
			$new = $ctx['scheme'].'://'.$ctx['host'].(isset($m[1]) ? $m[1] : '');
			if($new === $url || isset($taken[$new])) continue;
			$t->sql("UPDATE sales_channel_domain SET url = '".addslashes($new)."' WHERE url = '".addslashes($url)."'");
			$taken[$new] = true;
			Log::ok('Shop-Domain '.$url.' → '.$new);
		}
		Shell::run($t->php('bin/console cache:clear -q', $t->webDir()));
		Log::ok('APP_URL = '.$ctx['url']);
	}

	/** writeEnv() without detect() data: APP_ENV is taken from the target's .env */
	private function writeEnvFromTarget(Target $t, array $set) {
		$env = parse_dotenv((string)$t->readFile($t->webDir().'/.env'));
		$this->writeEnv($t, array('app_env' => isset($env['APP_ENV']) ? $env['APP_ENV'] : 'prod'), $set, true);
	}

	public function crons(Target $t, array $info) {
		$app = $t->webDir();
		$php = $t->php;

		// low_priority transport exists in newer 6.5/6.6 releases
		$transports = 'async';
		list($code) = Shell::run('grep -rqs "low_priority" '.Shell::q($app.'/vendor/shopware/core/Framework/Resources/config/packages/'));
		if($code === 0) $transports .= ' low_priority';

		return array(
			array('*/5', '*', '*', '*', '*', $php.' '.$app.'/bin/console scheduled-task:run --time-limit=280 -q'),
			array('*/5', '*', '*', '*', '*', $php.' '.$app.'/bin/console messenger:consume '.$transports.' --time-limit=280 --memory-limit=512M -q'),
		);
	}

	public function notes(Target $t, array $info, array $ctx) {
		$n = array();
		if($ctx['redis']) {
			$n[] = 'Redis-Instanz läuft, REDIS_URL ist gesetzt. Damit der Shopware-Cache sie nutzt, z. B. config/packages/zz-redis.yaml:';
			$n[] = '    framework: { cache: { app: cache.adapter.redis_tag_aware, default_redis_provider: "%env(string:REDIS_URL)%" } }';
		}
		$n[] = 'Admin-Worker abschalten, da Cronjobs die Queue abarbeiten: shopware.admin_worker.enable_admin_worker: false';
		$n[] = 'Installierte Shopware-Apps: wegen der neuen APP_URL ggf. "bin/console app:url-change:resolve" ausführen.';
		return $n;
	}
}
