<?php
/**
 * ISPConfig extension "deploy": application profiles and detection.
 *
 * A profile is a set of defaults (persistent paths, hooks, config file) for a
 * known application. Detection only proposes a profile; the admin decides.
 *
 * Hook placeholders (replaced before the command runs, shell-quoted):
 *   {PHP}       PHP CLI of the website's PHP version
 *   {COMPOSER}  {PHP} + path of composer
 *   {WEB}       target directory (web/ or the subfolder)
 *   {RELEASE}   unpacked release (phase "build")
 * The same values are in the environment: DEPLOY_PHP, DEPLOY_COMPOSER,
 * DEPLOY_WEB, DEPLOY_RELEASE, DEPLOY_JOB_ID, DEPLOY_SOURCE, DEPLOY_LABEL,
 * DEPLOY_DOMAIN. A line starting with "-" ignores errors of that line.
 */

class deploy_detect {

	public static function profiles() {
		$composer_build = '[ -d vendor ] || {COMPOSER} install --no-dev --optimize-autoloader --no-interaction';
		return array(
			'static' => array(
				'label' => 'Statische Seite (HTML, CSS, JS)',
				'persistent' => array(),
				'hooks' => array('build' => '', 'before' => '', 'after' => '', 'finally' => ''),
				'config' => '',
				'preset' => '',
				'docroot' => '',
			),
			'php' => array(
				'label' => 'PHP-Anwendung (allgemein)',
				'persistent' => array(),
				'hooks' => array('build' => '', 'before' => '', 'after' => '', 'finally' => ''),
				'config' => '',
				'preset' => '',
				'docroot' => '',
			),
			'shopware6' => array(
				'label' => 'Shopware 6',
				'persistent' => array('public/media', 'public/thumbnail', 'public/sitemap', 'files', 'var/log', 'config/jwt', '.env.local', 'install.lock'),
				'hooks' => array(
					'build' => $composer_build,
					'before' => '-if [ -f install.lock ]; then {PHP} bin/console sales-channel:maintenance:enable --all; fi',
					'after' => "if [ -f install.lock ]; then {PHP} bin/console system:update:finish --no-interaction; fi\n"
						."if [ -f install.lock ]; then {PHP} bin/console assets:install --no-interaction; fi\n"
						."if [ -f install.lock ]; then {PHP} bin/console theme:compile --no-interaction; fi\n"
						."if [ -f install.lock ]; then {PHP} bin/console cache:clear --no-interaction; fi",
					'finally' => '-if [ -f install.lock ]; then {PHP} bin/console sales-channel:maintenance:disable --all; fi',
				),
				'config' => 'symfony_env',
				'preset' => 'shopware6',
				'docroot' => 'public',
			),
			'laravel' => array(
				'label' => 'Laravel',
				'persistent' => array('storage', '.env', 'public/storage'),
				'hooks' => array(
					'build' => $composer_build,
					'before' => '-{PHP} artisan down',
					'after' => "{PHP} artisan migrate --force\n[ -e public/storage ] || {PHP} artisan storage:link\n{PHP} artisan config:cache\n{PHP} artisan route:cache\n{PHP} artisan view:cache",
					'finally' => '-{PHP} artisan up',
				),
				'config' => 'laravel_env',
				'preset' => 'laravel',
				'docroot' => 'public',
			),
			'symfony' => array(
				'label' => 'Symfony',
				'persistent' => array('var/log', '.env.local', 'public/uploads'),
				'hooks' => array(
					'build' => $composer_build,
					'before' => '',
					'after' => "-{PHP} bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration\n{PHP} bin/console cache:clear --env=prod",
					'finally' => '',
				),
				'config' => 'symfony_env',
				'preset' => 'laravel',
				'docroot' => 'public',
			),
			'wordpress' => array(
				'label' => 'WordPress',
				'persistent' => array('wp-content/uploads', 'wp-config.php', 'wp-content/upgrade', 'wp-content/cache'),
				'hooks' => array('build' => '', 'before' => '', 'after' => '', 'finally' => ''),
				'config' => 'wordpress',
				'preset' => 'wordpress',
				'docroot' => '',
			),
			'typo3' => array(
				'label' => 'TYPO3 (Composer)',
				'persistent' => array('public/fileadmin', 'public/typo3temp', 'var', 'config/system/settings.php', 'config/system/additional.php'),
				'hooks' => array(
					'build' => $composer_build,
					'before' => '',
					'after' => "-{PHP} vendor/bin/typo3 extension:setup\n-{PHP} vendor/bin/typo3 cache:flush",
					'finally' => '',
				),
				'config' => '',
				'preset' => 'typo3_composer',
				'docroot' => 'public',
			),
			'nextcloud' => array(
				'label' => 'Nextcloud',
				'persistent' => array('config/config.php', 'custom_apps', 'data', 'themes'),
				'hooks' => array(
					'build' => '',
					'before' => '-{PHP} occ maintenance:mode --on',
					'after' => "-{PHP} occ upgrade --no-interaction\n-{PHP} occ db:add-missing-indices",
					'finally' => '-{PHP} occ maintenance:mode --off',
				),
				'config' => '',
				'preset' => 'nextcloud',
				'docroot' => '',
			),
			'magento' => array(
				'label' => 'Magento 2',
				'persistent' => array('app/etc/env.php', 'pub/media', 'var', 'generated'),
				'hooks' => array(
					'build' => $composer_build,
					'before' => '-{PHP} bin/magento maintenance:enable',
					'after' => "{PHP} bin/magento setup:upgrade --keep-generated\n{PHP} bin/magento cache:flush",
					'finally' => '-{PHP} bin/magento maintenance:disable',
				),
				'config' => '',
				'preset' => 'magento2',
				'docroot' => 'pub',
			),
			'matomo' => array(
				'label' => 'Matomo',
				'persistent' => array('config/config.ini.php', 'tmp', 'misc/user'),
				'hooks' => array('build' => '', 'before' => '', 'after' => '-{PHP} console core:update --yes', 'finally' => ''),
				'config' => '',
				'preset' => 'matomo',
				'docroot' => '',
			),
		);
	}

	public static function profile($key) {
		$all = self::profiles();
		return isset($all[$key]) ? $all[$key] : $all['php'];
	}

	/**
	 * @param array $paths  set of relative paths (dirs end with /)
	 * @param array $probes path => content of small files
	 * @param bool  $has_php
	 * @param string $site_php site PHP version, e.g. "8.3.6" ('' = unknown)
	 * @return array profile, label, reasons, warnings, php_required, php_ok, composer, preset, docroot
	 */
	public static function detect($paths, $probes, $has_php, $site_php = '') {
		$has = function($p) use ($paths) { return isset($paths[$p]) || isset($paths[rtrim($p, '/').'/']); };
		$composer = null;
		if(isset($probes['composer.json'])) {
			$composer = json_decode($probes['composer.json'], true);
			if(!is_array($composer)) $composer = array();
		}
		$req = array();
		if(is_array($composer)) {
			foreach(array('require', 'require-dev') as $k) {
				if(isset($composer[$k]) && is_array($composer[$k])) $req = array_merge($req, $composer[$k]);
			}
		}
		$requires = function($pkg) use ($req) { return isset($req[$pkg]); };

		$profile = $has_php ? 'php' : 'static';
		$reason = $has_php ? 'PHP-Dateien gefunden' : 'keine PHP-Dateien';
		if($requires('shopware/core') || $requires('shopware/platform') || ($has('bin/console') && $has('vendor/shopware/'))) {
			$profile = 'shopware6'; $reason = 'composer.json verlangt shopware/core';
		} elseif($has('artisan') && ($requires('laravel/framework') || $has('public/index.php'))) {
			$profile = 'laravel'; $reason = 'artisan und public/index.php';
		} elseif($requires('typo3/cms-core')) {
			$profile = 'typo3'; $reason = 'composer.json verlangt typo3/cms-core';
		} elseif($requires('magento/product-community-edition') || $requires('magento/magento2-base') || $has('bin/magento')) {
			$profile = 'magento'; $reason = 'Magento-Pakete';
		} elseif($has('bin/console') && ($requires('symfony/framework-bundle') || $has('symfony.lock'))) {
			$profile = 'symfony'; $reason = 'bin/console und symfony/framework-bundle';
		} elseif($has('wp-includes/') || $has('wp-config-sample.php') || $has('wp-includes/version.php')) {
			$profile = 'wordpress'; $reason = 'wp-includes/ gefunden';
		} elseif($has('occ') && $has('status.php') && $has('lib/')) {
			$profile = 'nextcloud'; $reason = 'occ und status.php';
		} elseif($has('matomo.js') && $has('console') && $has('core/')) {
			$profile = 'matomo'; $reason = 'matomo.js und console';
		}

		$warnings = array();
		$composer_needed = false;
		if(is_array($composer) && !$has('vendor/')) {
			$composer_needed = true;
			$warnings[] = 'composer.json ohne vendor/: "composer install" läuft in der Phase "Vorbereiten", falls im Profil eingetragen.';
		}
		if(isset($probes['package.json'])) {
			$pkg = json_decode($probes['package.json'], true);
			if(is_array($pkg) && isset($pkg['scripts']['build']) && !$has('dist/') && !$has('build/') && !$has('public/build/')) {
				$warnings[] = 'package.json mit Build-Skript, aber keine gebauten Assets (dist/, build/, public/build/) gefunden. Assets vor dem Upload bauen.';
			}
		}
		if($has('.git/')) $warnings[] = 'Das Archiv enthält ein .git-Verzeichnis. Es wird mit ausgeliefert, falls es nicht zu den persistenten Pfaden gehört.';
		if($has('.env') && $profile !== 'laravel') $warnings[] = '.env liegt im Archiv und landet im web-Ordner.';

		$php_required = '';
		$php_ok = null;
		if(is_array($composer) && isset($composer['require']['php'])) {
			$php_required = (string)$composer['require']['php'];
			if($site_php !== '') {
				$php_ok = self::php_satisfies($site_php, $php_required);
				if($php_ok === false) $warnings[] = 'composer.json verlangt PHP '.$php_required.', die Website nutzt PHP '.$site_php.'.';
			}
		}

		$p = self::profile($profile);
		return array(
			'profile' => $profile,
			'label' => $p['label'],
			'reason' => $reason,
			'warnings' => $warnings,
			'php_required' => $php_required,
			'php_ok' => $php_ok,
			'composer' => $composer_needed,
			'preset' => $p['preset'],
			'docroot' => $p['docroot'],
		);
	}

	/**
	 * Minimal composer constraint check: ||, ranges with space/comma, >=, >, <=,
	 * <, !=, =, ^, ~, x.* wildcards. Unknown syntax counts as satisfied.
	 */
	public static function php_satisfies($version, $constraint) {
		$v = self::vparts($version);
		if($v === null) return null;
		foreach(preg_split('/\s*\|\|?\s*/', trim($constraint)) as $alt) {
			$alt = trim($alt);
			if($alt === '' || $alt === '*') return true;
			$ok = true;
			foreach(preg_split('/[\s,]+/', $alt) as $c) {
				if($c === '') continue;
				$r = self::check_one($v, $c);
				if($r === null) return null;
				if(!$r) { $ok = false; break; }
			}
			if($ok) return true;
		}
		return false;
	}

	private static function vparts($s) {
		if(!preg_match('/^v?(\d+)(?:\.(\d+|\*|x))?(?:\.(\d+|\*|x))?/i', trim($s), $m)) return null;
		return array((int)$m[1], isset($m[2]) && is_numeric($m[2]) ? (int)$m[2] : null, isset($m[3]) && is_numeric($m[3]) ? (int)$m[3] : null);
	}

	private static function cmp($a, $b) {
		for($i = 0; $i < 3; $i++) {
			$x = $a[$i] === null ? 0 : $a[$i];
			$y = $b[$i] === null ? 0 : $b[$i];
			if($x != $y) return $x < $y ? -1 : 1;
		}
		return 0;
	}

	private static function check_one($v, $c) {
		if(!preg_match('/^(>=|<=|!=|==|>|<|=|\^|~)?\s*(.+)$/', $c, $m)) return null;
		$op = $m[1];
		$t = self::vparts($m[2]);
		if($t === null) return null;
		if($op === '' || $op === '=' || $op === '==') {
			if(strpos($m[2], '*') !== false || stripos($m[2], 'x') !== false || $t[1] === null || $t[2] === null) {
				// prefix match: 8.2.* or 8.2 (composer treats "8.2" as 8.2.0, but in require.php people mean the line)
				if($v[0] != $t[0]) return false;
				if($t[1] !== null && $v[1] != $t[1]) return false;
				return true;
			}
			return self::cmp($v, $t) == 0;
		}
		switch($op) {
			case '>=': return self::cmp($v, $t) >= 0;
			case '>': return self::cmp($v, $t) > 0;
			case '<=': return self::cmp($v, $t) <= 0;
			case '<': return self::cmp($v, $t) < 0;
			case '!=': return self::cmp($v, $t) != 0;
			case '^':
				if(self::cmp($v, $t) < 0) return false;
				if($t[0] > 0) return $v[0] == $t[0];
				return $v[0] == 0 && $v[1] == $t[1];
			case '~':
				if(self::cmp($v, $t) < 0) return false;
				if($t[2] !== null) return $v[0] == $t[0] && $v[1] == $t[1];
				return $v[0] == $t[0];
		}
		return null;
	}
}
