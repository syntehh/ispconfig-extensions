<?php
/*
 * Catalogue of the extension "webpresets".
 *
 * key => entry; the content is in <key>.conf (nginx) or <key>.ini (php).
 * Raise "version" when the content changes, the sync detects changes by hash
 * anyway, the version is what the admin sees.
 *
 * nginx snippets replace the nginx directives of the website. They are placed
 * after the core locations of ISPConfig's vhost template and pass through its
 * location merge:
 *   same location as the core  -> replaces the core location at its position
 *   "{ ##delete##"              -> removes the core location
 *   "##subroot <dir> ##"        -> appends <dir> to the document root
 *   {FASTCGIPASS}               -> fastcgi_pass of the website's PHP-FPM pool
 * PHP snippets are appended to the custom php.ini settings of the website;
 * PHP-FPM uses the first value of a setting, so the website's own values win.
 */
return array(

	/* ---------------- PHP ---------------- */

	'shopware6-php' => array(
		'name' => 'Shopware 6 (PHP)',
		'type' => 'php',
		'version' => '1.0',
		'description' => 'memory_limit 512M, Uploads 128M, Realpath-Cache',
		'source' => 'https://developer.shopware.com/docs/guides/hosting/performance/performance-tweaks.html',
	),
	'nextcloud-php' => array(
		'name' => 'Nextcloud (PHP)',
		'type' => 'php',
		'version' => '1.0',
		'description' => 'memory_limit 512M, Uploads 512M, output_buffering aus, lange Uploads',
		'source' => 'https://docs.nextcloud.com/server/latest/admin_manual/installation/server_tuning.html',
	),
	'wordpress-php' => array(
		'name' => 'WordPress (PHP)',
		'type' => 'php',
		'version' => '1.0',
		'description' => 'memory_limit 256M, Uploads 64M, max_input_vars 3000',
		'source' => 'https://developer.wordpress.org/advanced-administration/server/web-server/nginx/',
	),
	'typo3-php' => array(
		'name' => 'TYPO3 (PHP)',
		'type' => 'php',
		'version' => '1.0',
		'description' => 'max_execution_time 240, max_input_vars 1500, memory_limit 256M',
		'source' => 'https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/Administration/Installation/SystemRequirements/Index.html',
	),
	'magento2-php' => array(
		'name' => 'Magento 2 (PHP)',
		'type' => 'php',
		'version' => '1.0',
		'description' => 'memory_limit 2G, lange Laufzeiten, Realpath-Cache',
		'source' => 'https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/prerequisites/php-settings',
	),
	'matomo-php' => array(
		'name' => 'Matomo (PHP)',
		'type' => 'php',
		'version' => '1.0',
		'description' => 'memory_limit 512M, max_execution_time 300',
		'source' => 'https://matomo.org/faq/on-premise/matomo-requirements/',
	),

	/* ---------------- nginx ---------------- */

	'shopware6' => array(
		'name' => 'Shopware 6.5 – 6.7',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('shopware6-php'),
		'description' => 'Document-Root public/, PHP nur für index.php und den Installer, lange Cache-Zeiten für theme/media/thumbnail/bundles',
		'source' => 'https://developer.shopware.com/docs/resources/references/config-reference/server/nginx.html',
	),
	'nextcloud' => array(
		'name' => 'Nextcloud',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('nextcloud-php'),
		'description' => 'Pretty URLs, CalDAV/CardDAV-Weiterleitungen, geschützte Verzeichnisse, Uploads 512M, Sicherheits-Header',
		'source' => 'https://docs.nextcloud.com/server/latest/admin_manual/installation/nginx.html',
	),
	'wordpress' => array(
		'name' => 'WordPress (Einzelseite / Multisite mit Subdomains)',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('wordpress-php'),
		'description' => 'Permalinks, virtuelle robots.txt, kein PHP in wp-content/uploads, Fehlerseiten von WordPress',
		'source' => 'https://developer.wordpress.org/advanced-administration/server/web-server/nginx/',
	),
	'wordpress-multisite-subdir' => array(
		'name' => 'WordPress Multisite (Unterverzeichnisse)',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('wordpress-php'),
		'description' => 'Wie WordPress, zusätzlich die Rewrites für Seiten in Unterverzeichnissen',
		'source' => 'https://developer.wordpress.org/advanced-administration/server/web-server/nginx/',
	),
	'php-framework-public' => array(
		'name' => 'Laravel / Symfony (public/)',
		'type' => 'nginx',
		'version' => '1.0',
		'description' => 'Document-Root public/, Front-Controller index.php, alle anderen PHP-Dateien 404',
		'source' => 'https://symfony.com/doc/current/setup/web_server_configuration.html',
	),
	'typo3-composer' => array(
		'name' => 'TYPO3 12/13 (Composer, public/)',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('typo3-php'),
		'description' => 'Document-Root public/, Backend /typo3, versionierte Assets, geschützte Dateien',
		'source' => 'https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/Administration/Installation/SystemRequirements/Index.html',
	),
	'typo3-classic' => array(
		'name' => 'TYPO3 12/13 (Classic)',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('typo3-php'),
		'description' => 'Wie TYPO3 Composer, Document-Root ist der web-Ordner',
		'source' => 'https://docs.typo3.org/m/typo3/reference-coreapi/main/en-us/Administration/Installation/SystemRequirements/Index.html',
	),
	'magento2' => array(
		'name' => 'Magento 2.4',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('magento2-php'),
		'description' => 'Document-Root pub/, static/media-Behandlung, PHP nur für die Einstiegspunkte',
		'source' => 'https://github.com/magento/magento2/blob/2.4-develop/nginx.conf.sample',
	),
	'matomo' => array(
		'name' => 'Matomo',
		'type' => 'nginx',
		'version' => '1.0',
		'requires' => array('matomo-php'),
		'description' => 'PHP nur für Tracker und Oberfläche, interne Verzeichnisse gesperrt',
		'source' => 'https://github.com/matomo-org/matomo-nginx',
	),
);
