<?php
/**
 * ISPConfig extension "appinstaller" - app catalog.
 *
 * Shared between panel and server. Pure data plus a few helpers, no side effects.
 * The server side install recipes live in server/lib/appinstaller/apps/<key>.inc.php.
 *
 * kind:
 *   program   - PHP application, files go into the website's web folder (or a subfolder)
 *   container - Docker application, the website is proxied to the container
 *   service   - Docker service without web UI, only reachable on 127.0.0.1 (website keeps its content)
 */

class appinstaller_catalog {

	const VERSION = '1.0.0';

	/** Characters allowed in generated passwords (no quoting issues in config files and shells). */
	const PW_CHARS = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	public static function categories() {
		return array(
			'cms'        => array('de' => 'CMS & Blog', 'en' => 'CMS & blog'),
			'shop'       => array('de' => 'Shop', 'en' => 'Shop'),
			'business'   => array('de' => 'ERP & Unternehmen', 'en' => 'ERP & business'),
			'collab'     => array('de' => 'Zusammenarbeit', 'en' => 'Collaboration'),
			'analytics'  => array('de' => 'Statistik & Monitoring', 'en' => 'Analytics & monitoring'),
			'dev'        => array('de' => 'Entwicklung & Automatisierung', 'en' => 'Development & automation'),
			'service'    => array('de' => 'Dienste', 'en' => 'Services'),
		);
	}

	/**
	 * The catalog. Field list per app:
	 *   site_title, admin_user, admin_email, admin_password, language
	 * Every app gets admin_password (empty = generated).
	 *
	 * Optional keys of docker apps:
	 *   versions         selectable versions (image tags), the first one is the default. For apps whose
	 *                    data cannot move to another major version on its own; the choice is stored
	 *                    with the instance and never changes afterwards.
	 *   labels           other form labels than the generic ones: field => array(de, en)
	 *   proxy_locations  further locations of the website that go to another port of the app:
	 *                    path => name in extra_ports
	 */
	public static function apps() {
		$apps = array(

			/* ---------------------------------------------------------------- programs */

			'wordpress' => array(
				'name' => 'WordPress',
				'category' => 'cms',
				'kind' => 'program',
				'color' => '#21759b',
				'desc' => array(
					'de' => 'Das meistgenutzte CMS für Websites und Blogs. Installiert die aktuelle Version mit deutschem oder englischem Sprachpaket und Permalinks.',
					'en' => 'The most widely used CMS for websites and blogs. Installs the latest version with German or English language pack and pretty permalinks.'),
				'version_label' => 'latest',
				'license' => 'GPL-2.0-or-later',
				'license_url' => 'https://wordpress.org/about/license/',
				'homepage' => 'https://wordpress.org/',
				'db' => true,
				'min_php' => '7.4',
				'php_ext' => array('mysqli', 'mbstring', 'xml', 'curl', 'zip', 'gd', 'json'),
				'subdir' => true,
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password', 'language'),
				'admin_path' => 'wp-admin/',
				'login_path' => 'wp-login.php',
				'webpreset' => array('WordPress (Einzelseite / Multisite mit Subdomains)', 'WordPress (Einzelseite%', 'WordPress%'),
				'nginx' => "location = / {\n    rewrite ^ /index.php last;\n}\nlocation / {\n    try_files \$uri \$uri/ /index.php?\$args;\n}\nlocation ^~ /wp-content/uploads/ {\n    location ~* \\.php\$ { deny all; }\n}\nlocation = /wp-config.php {\n    deny all;\n}\nlocation = /readme.html {\n    deny all;\n}\nlocation = /liesmich.html {\n    deny all;\n}",
				'nginx_subdir' => "location {PATH}/ {\n    try_files \$uri \$uri/ {PATH}/index.php?\$args;\n}\nlocation ^~ {PATH}/wp-content/uploads/ {\n    location ~* \\.php\$ { deny all; }\n}\nlocation = {PATH}/wp-config.php {\n    deny all;\n}\nlocation = {PATH}/readme.html {\n    deny all;\n}",
				'php_ini' => "memory_limit = 256M\nupload_max_filesize = 64M\npost_max_size = 64M\nmax_execution_time = 120",
			),

			'nextcloud' => array(
				'name' => 'Nextcloud',
				'category' => 'collab',
				'kind' => 'program',
				'color' => '#0082c9',
				'desc' => array(
					'de' => 'Dateien, Kalender und Kontakte in der eigenen Cloud. Datenverzeichnis außerhalb des Web-Roots, Hintergrundjobs per Cron, APCu-Cache.',
					'en' => 'Files, calendars and contacts in your own cloud. Data directory outside the web root, background jobs via cron, APCu cache.'),
				'version_label' => 'latest',
				'license' => 'AGPL-3.0',
				'license_url' => 'https://github.com/nextcloud/server/blob/master/COPYING',
				'homepage' => 'https://nextcloud.com/',
				'db' => true,
				'min_php' => '8.2',
				'php_ext' => array('ctype', 'curl', 'dom', 'gd', 'json', 'mbstring', 'openssl', 'pdo_mysql', 'posix', 'xml', 'zip', 'intl', 'fileinfo'),
				'subdir' => false,
				'fields' => array('admin_user', 'admin_email', 'admin_password', 'language'),
				'admin_path' => '',
				'login_path' => 'index.php/login',
				'webpreset' => array('Nextcloud', 'Nextcloud%'),
				'nginx' => self::nginx_nextcloud(),
				'php_ini' => "memory_limit = 512M\nupload_max_filesize = 1G\npost_max_size = 1G\nmax_execution_time = 3600\noutput_buffering = 0\nopcache.interned_strings_buffer = 16\napc.enable_cli = 1",
				'cron' => array('minute' => '*/5', 'script' => 'cron.php'),
				'no_errordocs' => true,
			),

			'joomla' => array(
				'name' => 'Joomla!',
				'category' => 'cms',
				'kind' => 'program',
				'color' => '#5091cd',
				'desc' => array(
					'de' => 'Flexibles CMS mit großer Erweiterungsbibliothek. Installation über den offiziellen Kommandozeilen-Installer.',
					'en' => 'Flexible CMS with a large extension library. Installed with the official command line installer.'),
				'version_label' => 'latest',
				'license' => 'GPL-2.0-or-later',
				'license_url' => 'https://docs.joomla.org/Joomla_Licenses',
				'homepage' => 'https://www.joomla.org/',
				'db' => true,
				'min_php' => '8.1',
				'php_ext' => array('mysqli', 'json', 'xml', 'zip', 'gd', 'mbstring', 'intl', 'simplexml'),
				'subdir' => true,
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password'),
				'admin_path' => 'administrator/',
				'login_path' => 'administrator/',
				'webpreset' => array(),
				'nginx' => "location = / {\n    rewrite ^ /index.php last;\n}\nlocation / {\n    try_files \$uri \$uri/ /index.php?\$args;\n}\nlocation ^~ /cache/ {\n    deny all;\n}\nlocation ^~ /administrator/cache/ {\n    deny all;\n}\nlocation ^~ /administrator/logs/ {\n    deny all;\n}\nlocation ^~ /logs/ {\n    deny all;\n}\nlocation ^~ /tmp/ {\n    deny all;\n}\nlocation ^~ /cli/ {\n    deny all;\n}\nlocation ^~ /installation/ {\n    deny all;\n}\nlocation = /configuration.php {\n    deny all;\n}\nlocation = /htaccess.txt {\n    deny all;\n}",
				'nginx_subdir' => "location {PATH}/ {\n    try_files \$uri \$uri/ {PATH}/index.php?\$args;\n}\nlocation ^~ {PATH}/cache/ {\n    deny all;\n}\nlocation ^~ {PATH}/administrator/cache/ {\n    deny all;\n}\nlocation ^~ {PATH}/administrator/logs/ {\n    deny all;\n}\nlocation ^~ {PATH}/logs/ {\n    deny all;\n}\nlocation ^~ {PATH}/tmp/ {\n    deny all;\n}\nlocation ^~ {PATH}/cli/ {\n    deny all;\n}\nlocation ^~ {PATH}/installation/ {\n    deny all;\n}\nlocation = {PATH}/configuration.php {\n    deny all;\n}",
				'php_ini' => "memory_limit = 256M\nupload_max_filesize = 32M\npost_max_size = 32M\noutput_buffering = 0",
			),

			'drupal' => array(
				'name' => 'Drupal',
				'category' => 'cms',
				'kind' => 'program',
				'color' => '#0678be',
				'desc' => array(
					'de' => 'Leistungsfähiges CMS für komplexe Websites. Installiert die aktuelle stabile Version mit dem Standard-Profil.',
					'en' => 'Powerful CMS for complex websites. Installs the latest stable release with the standard profile.'),
				'version_label' => 'latest',
				'license' => 'GPL-2.0-or-later',
				'license_url' => 'https://www.drupal.org/about/licensing',
				'homepage' => 'https://www.drupal.org/',
				'db' => true,
				'min_php' => '8.3',
				'php_ext' => array('pdo_mysql', 'gd', 'xml', 'mbstring', 'json', 'curl', 'opcache'),
				'subdir' => false,
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password', 'language'),
				'admin_path' => 'user/login',
				'login_path' => 'user/login',
				'webpreset' => array(),
				'nginx' => "location = / {\n    rewrite ^ /index.php last;\n}\nlocation / {\n    try_files \$uri /index.php?\$query_string;\n}\nlocation @rewrite {\n    rewrite ^ /index.php;\n}\nlocation ~ ^/sites/.*/files/styles/ {\n    try_files \$uri @rewrite;\n}\nlocation ~ ^(/[a-z\\-]+)?/system/files/ {\n    try_files \$uri /index.php?\$query_string;\n}\nlocation ~* ^/(vendor|core/(scripts|tests)|sites/[^/]+/(private|settings.*\\.php)|composer\\.(json|lock)|web\\.config|autoload\\.php|update\\.php)(\$|/) {\n    deny all;\n}\nlocation ~* \\.(engine|inc|install|make|module|profile|po|sh|.*sql|theme|twig|tpl(\\.php)?|xtmpl|yml)(~|\\.sw[op]|\\.bak|\\.orig|\\.save)?\$ {\n    deny all;\n}\nlocation ~ \\.php\$ { ##delete##\n}\nlocation ~ '\\.php\$|^/update\\.php' {\n    fastcgi_split_path_info ^(.+?\\.php)(|/.*)\$;\n    try_files \$fastcgi_script_name =404;\n    include /etc/nginx/fastcgi_params;\n    fastcgi_param HTTP_PROXY \"\";\n    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n    fastcgi_param PATH_INFO \$fastcgi_path_info;\n    fastcgi_param QUERY_STRING \$query_string;\n    fastcgi_intercept_errors off;\n    {FASTCGIPASS}\n}",
				'php_ini' => "memory_limit = 256M\nupload_max_filesize = 32M\npost_max_size = 32M",
			),

			'typo3' => array(
				'name' => 'TYPO3',
				'category' => 'cms',
				'kind' => 'program',
				'color' => '#ff8700',
				'desc' => array(
					'de' => 'Enterprise-CMS aus Europa. Installiert die aktuelle LTS-Version im Classic-Modus und richtet Administrator und Startseite ein.',
					'en' => 'Enterprise CMS from Europe. Installs the latest LTS release in classic mode and sets up the administrator and a start page.'),
				'version_label' => 'LTS',
				'license' => 'GPL-2.0-or-later',
				'license_url' => 'https://typo3.org/project/licenses',
				'homepage' => 'https://typo3.org/',
				'db' => true,
				'min_php' => '8.2',
				'php_ext' => array('pdo_mysql', 'mysqli', 'gd', 'xml', 'mbstring', 'intl', 'zip', 'json', 'fileinfo', 'openssl'),
				'subdir' => false,
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password'),
				'password_special' => true,
				'admin_path' => 'typo3/',
				'login_path' => 'typo3/',
				'webpreset' => array('TYPO3 12/13 (Classic)', 'TYPO3%Classic%'),
				'nginx' => "location = / {\n    rewrite ^ /index.php last;\n}\nlocation / {\n    try_files \$uri \$uri/ /index.php\$is_args\$args;\n}\nlocation = /typo3 {\n    return 301 /typo3/;\n}\nlocation = /typo3/ {\n    rewrite ^ /index.php last;\n}\nlocation /typo3/ {\n    absolute_redirect off;\n    try_files \$uri /index.php\$is_args\$args;\n}\nlocation ^~ /typo3_src/ {\n    deny all;\n}\nlocation ~ (?:typo3conf/ext|typo3/sysext|typo3/ext)/[^/]+/(?:Configuration|Resources/Private|Tests?|Documentation|docs?|Classes|bin)/ {\n    deny all;\n}\nlocation ~* composer\\.(?:json|lock)\$ {\n    deny all;\n}\nlocation ^~ /typo3conf/ {\n    deny all;\n}\nlocation ^~ /typo3temp/var/ {\n    deny all;\n}\nlocation ^~ /var/ {\n    deny all;\n}\nlocation ^~ /config/ {\n    deny all;\n}\nlocation ~* ^/fileadmin/(.*/)?_recycler_/ {\n    deny all;\n}\nlocation ~* \\.(?:sql|sqlite|bak|dist|log|tpl|htd|ts|tsconfig|typoscript|t3d|t3x|yml|yaml|lock)\$ {\n    deny all;\n}",
				'php_ini' => "memory_limit = 256M\nmax_execution_time = 240\nmax_input_vars = 1500\nupload_max_filesize = 32M\npost_max_size = 32M",
			),

			'mediawiki' => array(
				'name' => 'MediaWiki',
				'category' => 'collab',
				'kind' => 'program',
				'color' => '#36c',
				'desc' => array(
					'de' => 'Die Wiki-Software hinter Wikipedia. Installiert die aktuelle LTS-Version mit Administrator-Konto.',
					'en' => 'The wiki software behind Wikipedia. Installs the current LTS release with an administrator account.'),
				'version_label' => 'LTS',
				'license' => 'GPL-2.0-or-later',
				'license_url' => 'https://www.mediawiki.org/wiki/Copyright',
				'homepage' => 'https://www.mediawiki.org/',
				'db' => true,
				'min_php' => '8.1',
				'php_ext' => array('mysqli', 'mbstring', 'xml', 'intl', 'json', 'fileinfo', 'calendar'),
				'subdir' => true,
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password', 'language'),
				'admin_path' => 'index.php?title=Special:UserLogin',
				'login_path' => 'index.php?title=Special:UserLogin',
				'webpreset' => array(),
				'nginx' => "location = / {\n    rewrite ^ /index.php last;\n}\nlocation / {\n    try_files \$uri \$uri/ @rewrite;\n}\nlocation @rewrite {\n    rewrite ^/(.*)\$ /index.php?title=\$1&\$args;\n}\nlocation ^~ /cache/ {\n    deny all;\n}\nlocation ^~ /includes/ {\n    deny all;\n}\nlocation ^~ /maintenance/ {\n    deny all;\n}\nlocation ^~ /languages/ {\n    deny all;\n}\nlocation ^~ /serialized/ {\n    deny all;\n}\nlocation ^~ /tests/ {\n    deny all;\n}\nlocation ^~ /vendor/ {\n    deny all;\n}\nlocation ^~ /mw-config/ {\n    deny all;\n}\nlocation = /LocalSettings.php {\n    deny all;\n}\nlocation ^~ /images/ {\n    location ~* \\.php\$ { deny all; }\n}",
				'nginx_subdir' => "location ^~ {PATH}/cache/ {\n    deny all;\n}\nlocation ^~ {PATH}/includes/ {\n    deny all;\n}\nlocation ^~ {PATH}/maintenance/ {\n    deny all;\n}\nlocation ^~ {PATH}/languages/ {\n    deny all;\n}\nlocation ^~ {PATH}/serialized/ {\n    deny all;\n}\nlocation ^~ {PATH}/tests/ {\n    deny all;\n}\nlocation ^~ {PATH}/vendor/ {\n    deny all;\n}\nlocation ^~ {PATH}/mw-config/ {\n    deny all;\n}\nlocation = {PATH}/LocalSettings.php {\n    deny all;\n}\nlocation ^~ {PATH}/images/ {\n    location ~* \\.php\$ { deny all; }\n}",
				'php_ini' => "memory_limit = 256M\nupload_max_filesize = 32M\npost_max_size = 32M",
			),

			'matomo' => array(
				'name' => 'Matomo',
				'category' => 'analytics',
				'kind' => 'program',
				'color' => '#3152a0',
				'desc' => array(
					'de' => 'Datenschutzfreundliche Webanalyse als Alternative zu Google Analytics. Richtet Super-User und die erste Website ein; Archivierung per Cron.',
					'en' => 'Privacy-friendly web analytics as an alternative to Google Analytics. Sets up the super user and the first website; archiving via cron.'),
				'version_label' => 'latest',
				'license' => 'GPL-3.0-or-later',
				'license_url' => 'https://matomo.org/licences/',
				'homepage' => 'https://matomo.org/',
				'db' => true,
				'min_php' => '7.2',
				'php_ext' => array('pdo_mysql', 'mysqli', 'gd', 'xml', 'mbstring', 'curl', 'json'),
				'subdir' => true,
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password'),
				'admin_path' => '',
				'login_path' => '',
				'webpreset' => array('Matomo', 'Matomo%'),
				'nginx' => "location = / {\n    rewrite ^ /index.php last;\n}\nlocation ~ \\.php\$ { ##delete##\n}\nlocation ~ ^/(index|matomo|piwik|js/index|plugins/HeatmapSessionRecording/configs)\\.php\$ {\n    include /etc/nginx/fastcgi_params;\n    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n    fastcgi_param HTTP_PROXY \"\";\n    fastcgi_intercept_errors off;\n    {FASTCGIPASS}\n}\nlocation ~* ^.+\\.php\$ {\n    deny all;\n    return 403;\n}\nlocation ~ ^/(config|tmp|core|lang)/ {\n    deny all;\n    return 403;\n}\nlocation = /console {\n    deny all;\n}\nlocation ~ js/container_.*_preview\\.js\$ {\n    expires off;\n    add_header Cache-Control 'private, no-cache, no-store';\n}\nlocation ~ \\.(gif|ico|jpg|png|svg|js|css|htm|html|mp3|mp4|wav|ogg|avi|ttf|eot|woff|woff2)\$ {\n    allow all;\n    expires 1h;\n    add_header Pragma public;\n    add_header Cache-Control \"public\";\n}\nlocation ~ ^/(libs|vendor|plugins|misc|node_modules) {\n    deny all;\n    return 403;\n}\nlocation ~/(.*\\.md|LEGALNOTICE|LICENSE) {\n    default_type text/plain;\n}",
				'nginx_subdir' => "location ^~ {PATH}/config/ {\n    deny all;\n}\nlocation ^~ {PATH}/tmp/ {\n    deny all;\n}\nlocation ^~ {PATH}/core/ {\n    deny all;\n}\nlocation ^~ {PATH}/lang/ {\n    deny all;\n}\nlocation = {PATH}/console {\n    deny all;\n}",
				'php_ini' => "memory_limit = 512M\nmax_execution_time = 300",
				'cron' => array('minute' => '5', 'console' => 'core:archive'),
			),

			'shopware6' => array(
				'name' => 'Shopware 6',
				'category' => 'shop',
				'kind' => 'program',
				'color' => '#189eff',
				'desc' => array(
					'de' => 'Moderner Onlineshop aus Deutschland. Installiert das Produktionstemplate per Composer, Document-Root ist web/public.',
					'en' => 'Modern online shop from Germany. Installs the production template via Composer, document root is web/public.'),
				'version_label' => 'latest',
				'license' => 'MIT',
				'license_url' => 'https://github.com/shopware/shopware/blob/trunk/LICENSE',
				'homepage' => 'https://www.shopware.com/',
				'db' => true,
				'min_php' => '8.2',
				'php_ext' => array('pdo_mysql', 'gd', 'intl', 'mbstring', 'xml', 'zip', 'curl', 'json', 'fileinfo', 'openssl', 'sodium'),
				'subdir' => false,
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password', 'language'),
				'admin_path' => 'admin',
				'login_path' => 'admin',
				'webpreset' => array('Shopware 6.5 – 6.7', 'Shopware 6%'),
				'nginx' => "##subroot public ##\n{ERRORPAGES}\nlocation / {\n    try_files \$uri /index.php\$is_args\$args;\n}\nlocation ~* ^.+\\.(?:css|cur|js|jpe?g|gif|ico|png|svg|webp|avif|html|woff|woff2|xml)\$ {\n    expires 1y;\n    add_header Cache-Control \"public, must-revalidate, proxy-revalidate\";\n    access_log off;\n    try_files \$uri /index.php\$is_args\$args;\n}\nlocation ~* ^.+\\.svg\$ {\n    add_header Content-Security-Policy \"script-src 'none'\";\n    try_files \$uri /index.php\$is_args\$args;\n}\nlocation ~ \\.php\$ { ##delete##\n}\nlocation ~ ^/(index|shopware-installer\\.phar)\\.php(/|\$) {\n    fastcgi_split_path_info ^(.+\\.php)(/.+)\$;\n    include /etc/nginx/fastcgi_params;\n    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n    fastcgi_param PATH_INFO \$fastcgi_path_info;\n    fastcgi_param HTTP_PROXY \"\";\n    fastcgi_buffers 8 16k;\n    fastcgi_buffer_size 32k;\n    fastcgi_read_timeout 300s;\n    client_body_buffer_size 128k;\n    fastcgi_intercept_errors off;\n    {FASTCGIPASS}\n}\nlocation ~ \\.php(/|\$) {\n    return 404;\n}",
				// per website (php_admin_value of the pool); also written next to a prepared snippet (values win)
				'php_ini' => "memory_limit = 512M\nmax_execution_time = 120\nupload_max_filesize = 64M\npost_max_size = 64M\nzend.assertions = -1\nzend.detect_unicode = 0\nopcache.enable_file_override = 1\nrealpath_cache_ttl = 3600",
				'php_ini_always' => true,
				// OPcache memory belongs to the PHP-FPM master: server wide, only raised, never lowered
				'fpm_server_ini' => array('opcache.interned_strings_buffer' => array('min' => 20, 'set' => 32)),
				// message queue + scheduled tasks instead of the admin worker (bin/ispconfig-worker is written by the installer)
				'cron' => array('minute' => '*', 'shell' => 'test -x [WEB]/bin/ispconfig-worker && [WEB]/bin/ispconfig-worker'),
				'no_cron_note' => array(
					'de' => 'Kein Cronjob angelegt (Cron-Limit des Kunden). Shopware nutzt deshalb weiter den Admin-Worker, E-Mails werden direkt verschickt.',
					'en' => 'No cron job created (client cron limit). Shopware therefore keeps the admin worker, mails are sent directly.'),
				'needs_composer' => true,
				'min_memory_mb' => 2048,
			),

			/* ---------------------------------------------------------------- containers */

			'n8n' => array(
				'name' => 'n8n',
				'category' => 'dev',
				'kind' => 'container',
				'beta' => true,
				'color' => '#ea4b71',
				'desc' => array(
					'de' => 'Workflow-Automatisierung mit über 400 Integrationen. Der Besitzer-Account wird bei der Installation angelegt.',
					'en' => 'Workflow automation with more than 400 integrations. The owner account is created during installation.'),
				'version_label' => 'stable',
				'license' => 'Sustainable Use License',
				'license_url' => 'https://docs.n8n.io/sustainable-use-license/',
				'homepage' => 'https://n8n.io/',
				'fields' => array('admin_email', 'admin_password'),
				'memory_mb' => 1024,
				'images' => array('docker.n8n.io/n8nio/n8n:stable'),
				'proxy' => true,
				'admin_path' => '',
				'login_path' => 'signin',
				'password_rules' => 'n8n',
			),

			'gitea' => array(
				'name' => 'Gitea',
				'category' => 'dev',
				'kind' => 'container',
				'beta' => true,
				'color' => '#609926',
				'desc' => array(
					'de' => 'Schlanker Git-Server mit Weboberfläche, Issues, Pull-Requests und Paket-Registry. Git über HTTPS, Registrierung standardmäßig aus.',
					'en' => 'Lightweight Git server with web UI, issues, pull requests and package registry. Git over HTTPS, self-registration disabled by default.'),
				'version_label' => '1.x',
				'license' => 'MIT',
				'license_url' => 'https://github.com/go-gitea/gitea/blob/main/LICENSE',
				'homepage' => 'https://about.gitea.com/',
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password'),
				'memory_mb' => 512,
				'images' => array('docker.gitea.com/gitea:1-rootless'),
				'proxy' => true,
				'admin_path' => '-/admin',
				'login_path' => 'user/login',
			),

			'vaultwarden' => array(
				'name' => 'Vaultwarden',
				'category' => 'collab',
				'kind' => 'container',
				'beta' => true,
				'color' => '#175ddc',
				'desc' => array(
					'de' => 'Passwort-Manager, kompatibel mit den Bitwarden-Apps. Admin-Bereich mit Token, Registrierung nur per Einladung. Für die Apps ist HTTPS nötig.',
					'en' => 'Password manager compatible with the Bitwarden apps. Admin area protected by a token, sign-up by invitation only. The apps require HTTPS.'),
				'version_label' => 'latest',
				'license' => 'AGPL-3.0',
				'license_url' => 'https://github.com/dani-garcia/vaultwarden/blob/main/LICENSE.txt',
				'homepage' => 'https://github.com/dani-garcia/vaultwarden',
				'fields' => array('admin_email', 'admin_password'),
				'memory_mb' => 256,
				'images' => array('vaultwarden/server:latest'),
				'proxy' => true,
				'admin_path' => 'admin',
				'login_path' => '',
				'needs_https' => true,
			),

			'grafana' => array(
				'name' => 'Grafana',
				'category' => 'analytics',
				'kind' => 'container',
				'beta' => true,
				'color' => '#f46800',
				'desc' => array(
					'de' => 'Dashboards und Visualisierung für Metriken und Logs aus vielen Datenquellen.',
					'en' => 'Dashboards and visualisation for metrics and logs from many data sources.'),
				'version_label' => 'latest',
				'license' => 'AGPL-3.0',
				'license_url' => 'https://github.com/grafana/grafana/blob/main/LICENSE',
				'homepage' => 'https://grafana.com/oss/grafana/',
				'fields' => array('admin_user', 'admin_email', 'admin_password'),
				'memory_mb' => 512,
				'images' => array('grafana/grafana-oss:latest'),
				'proxy' => true,
				'admin_path' => '',
				'login_path' => 'login',
			),

			'mattermost' => array(
				'name' => 'Mattermost',
				'category' => 'collab',
				'kind' => 'container',
				'beta' => true,
				'color' => '#1e325c',
				'desc' => array(
					'de' => 'Team-Chat mit Kanälen, Threads und Dateiablage (Team Edition) samt eigener PostgreSQL-Datenbank.',
					'en' => 'Team chat with channels, threads and file sharing (Team Edition) including its own PostgreSQL database.'),
				'version_label' => 'latest',
				'license' => 'MIT / AGPL-3.0',
				'license_url' => 'https://github.com/mattermost/mattermost/blob/master/LICENSE.txt',
				'homepage' => 'https://mattermost.com/',
				'fields' => array('site_title', 'admin_user', 'admin_email', 'admin_password'),
				'memory_mb' => 2048,
				'images' => array('mattermost/mattermost-team-edition:latest', 'postgres:17-alpine'),
				'proxy' => true,
				'admin_path' => 'admin_console',
				'login_path' => 'login',
			),

			'odoo' => array(
				'name' => 'Odoo',
				'category' => 'business',
				'kind' => 'container',
				'beta' => true,
				'color' => '#714b67',
				'desc' => array(
					'de' => 'ERP und CRM (Community Edition) mit eigener PostgreSQL-Datenbank: Kontakte, Verkauf, Rechnungen, Lager, Website und viele weitere Apps. Die Datenbank und der Administrator werden bei der Installation angelegt.',
					'en' => 'ERP and CRM (Community Edition) including its own PostgreSQL database: contacts, sales, invoicing, inventory, website and many more apps. The database and the administrator are created during installation.'),
				'version_label' => '20 / 19 / 18',
				'versions' => array('20.0', '19.0', '18.0'),
				'license' => 'LGPL-3.0',
				'license_url' => 'https://github.com/odoo/odoo/blob/20.0/LICENSE',
				'homepage' => 'https://www.odoo.com/',
				'fields' => array('site_title', 'admin_email', 'admin_password', 'language'),
				'labels' => array('site_title' => array('de' => 'Name des Unternehmens', 'en' => 'Company name')),
				'memory_mb' => 2560,
				'images' => array('odoo:20.0', 'postgres:17-alpine'),
				'proxy' => true,
				'admin_path' => 'odoo',
				'login_path' => 'web/login',
				// with workers Odoo serves the websocket on a second port
				'extra_ports' => array('websocket' => 8072),
				'proxy_locations' => array('/websocket' => 'websocket'),
			),

			'rabbitmq' => array(
				'name' => 'RabbitMQ',
				'category' => 'service',
				'kind' => 'container',
				'beta' => true,
				'color' => '#ff6600',
				'desc' => array(
					'de' => 'Message-Broker für Warteschlangen (z. B. Shopware, Symfony Messenger). Management-Oberfläche über die Domain, AMQP nur auf 127.0.0.1.',
					'en' => 'Message broker for queues (e.g. Shopware, Symfony Messenger). Management UI on the domain, AMQP on 127.0.0.1 only.'),
				'version_label' => '4.x',
				'license' => 'MPL-2.0',
				'license_url' => 'https://github.com/rabbitmq/rabbitmq-server/blob/main/LICENSE',
				'homepage' => 'https://www.rabbitmq.com/',
				'fields' => array('admin_user', 'admin_password'),
				'memory_mb' => 512,
				'images' => array('rabbitmq:4-management-alpine'),
				'proxy' => true,
				'admin_path' => '',
				'login_path' => '',
				'extra_ports' => array('amqp' => 5672),
			),

			'opensearch' => array(
				'name' => 'OpenSearch',
				'category' => 'service',
				'kind' => 'service',
				'beta' => true,
				'color' => '#005eb8',
				'desc' => array(
					'de' => 'Suchserver (Elasticsearch-kompatibel), z. B. für Shopware oder Magento. Ohne Weboberfläche, nur auf 127.0.0.1 erreichbar; die Website bleibt unverändert.',
					'en' => 'Search server (Elasticsearch compatible), e.g. for Shopware or Magento. No web UI, reachable on 127.0.0.1 only; the website is left unchanged.'),
				'version_label' => '3.x',
				'license' => 'Apache-2.0',
				'license_url' => 'https://github.com/opensearch-project/OpenSearch/blob/main/LICENSE.txt',
				'homepage' => 'https://opensearch.org/',
				'fields' => array(),
				'memory_mb' => 1536,
				'images' => array('opensearchproject/opensearch:3'),
				'proxy' => false,
				'admin_path' => '',
				'login_path' => '',
				'extra_ports' => array('http' => 9200),
				'host_sysctl' => array('vm.max_map_count' => 262144),
			),
		);

		foreach($apps as $key => &$app) {
			$app['key'] = $key;
			if(!isset($app['beta'])) $app['beta'] = false;
			if(!isset($app['db'])) $app['db'] = false;
			if(!isset($app['subdir'])) $app['subdir'] = false;
			if(!isset($app['webpreset'])) $app['webpreset'] = array();
			if(!isset($app['php_ext'])) $app['php_ext'] = array();
			if(!isset($app['cron'])) $app['cron'] = null;
			if(!isset($app['memory_mb'])) $app['memory_mb'] = 0;
			if(!isset($app['proxy'])) $app['proxy'] = false;
			if(!isset($app['versions'])) $app['versions'] = array();
			if(!isset($app['proxy_locations'])) $app['proxy_locations'] = array();
		}
		unset($app);
		return $apps;
	}

	public static function get($key) {
		$apps = self::apps();
		return isset($apps[$key]) ? $apps[$key] : null;
	}

	public static function is_docker($app) {
		return in_array($app['kind'], array('container', 'service'));
	}

	public static function text($app, $field, $lang) {
		if(!isset($app[$field])) return '';
		if(!is_array($app[$field])) return $app[$field];
		return isset($app[$field][$lang]) ? $app[$field][$lang] : $app[$field]['en'];
	}

	/**
	 * Host ports of a docker app: array(name => array(host_port, container_port)).
	 * Proxied apps use the base port for the web UI ("web"), extra ports follow.
	 */
	public static function port_map($app, $base) {
		$map = array();
		$base = intval($base);
		$i = 0;
		if(!empty($app['proxy'])) { $map['web'] = array($base, 0); $i = 1; }
		if(!empty($app['extra_ports'])) {
			foreach($app['extra_ports'] as $name => $cport) { $map[$name] = array($base + $i, intval($cport)); $i++; }
		}
		return $map;
	}

	public static function port_count($app) {
		return max(1, count(self::port_map($app, 0)));
	}

	/**
	 * Locations of the website that go to another port than the web UI: array(path => host port).
	 * Only plain paths; the names must exist in extra_ports.
	 */
	public static function proxy_locations($app, $base) {
		$out = array();
		if(empty($app['proxy']) || empty($app['proxy_locations'])) return $out;
		$map = self::port_map($app, $base);
		foreach($app['proxy_locations'] as $path => $name) {
			if(isset($map[$name]) && preg_match('~^/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D', (string)$path)) $out[(string)$path] = intval($map[$name][0]);
		}
		return $out;
	}

	/** special characters that are safe in config files, URLs (after encoding), shells and compose files */
	const PW_SPECIAL = '-_.!#%+=';

	/**
	 * Random password with lower, upper case letters and digits; with $special also at least two
	 * special characters (TYPO3 and others require one). Database passwords stay alphanumeric.
	 */
	public static function generate_password($length = 20, $special = false) {
		$chars = self::PW_CHARS;
		$max = strlen($chars) - 1;
		do {
			$pw = '';
			for($i = 0; $i < $length; $i++) $pw .= $chars[random_int(0, $max)];
			if($special) {
				for($n = 0; $n < 2; $n++) {
					$pos = random_int(1, $length - 2);
					$pw[$pos] = self::PW_SPECIAL[random_int(0, strlen(self::PW_SPECIAL) - 1)];
				}
			}
		} while(!preg_match('/[a-z]/', $pw) || !preg_match('/[A-Z]/', $pw) || !preg_match('/[0-9]/', $pw) || ($special && !preg_match('/[^a-zA-Z0-9]/', $pw)));
		return $pw;
	}

	public static function generate_secret($length = 48) {
		return bin2hex(random_bytes((int)ceil($length / 2)));
	}

	/**
	 * Validation of the user supplied fields. Returns array of error keys (language file keys).
	 * Panel and server use the same rules.
	 */
	public static function validate_params($app, $p) {
		$errors = array();
		$fields = $app['fields'];
		if(in_array('site_title', $fields)) {
			if(!isset($p['site_title']) || trim($p['site_title']) === '') $errors[] = 'err_site_title';
			elseif(mb_strlen($p['site_title']) > 100 || preg_match('/[\x00-\x1f<>"\\\\`$]/u', $p['site_title'])) $errors[] = 'err_site_title_chars';
		}
		if(in_array('admin_user', $fields)) {
			if(!isset($p['admin_user']) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{2,31}$/', $p['admin_user'])) $errors[] = 'err_admin_user';
			elseif(in_array(strtolower($p['admin_user']), array('admin', 'administrator', 'root')) && in_array($app['key'], array('gitea', 'mattermost'))) $errors[] = 'err_admin_user_reserved';
		}
		if(in_array('admin_email', $fields)) {
			if(!isset($p['admin_email']) || !filter_var($p['admin_email'], FILTER_VALIDATE_EMAIL) || strlen($p['admin_email']) > 128) $errors[] = 'err_admin_email';
		}
		if(in_array('language', $fields)) {
			if(!isset($p['language']) || !in_array($p['language'], array('de', 'en'))) $errors[] = 'err_language';
		}
		if(!empty($app['versions'])) {
			if(!isset($p['version']) || !in_array($p['version'], $app['versions'], true)) $errors[] = 'err_version';
		}
		if(isset($p['admin_password']) && $p['admin_password'] !== '') {
			$pw = $p['admin_password'];
			if(strlen($pw) < 12 || strlen($pw) > 64) $errors[] = 'err_password_length';
			elseif(!preg_match('/^[\x21-\x7e]+$/', $pw) || preg_match('/[\'"\\\\`$]/', $pw)) $errors[] = 'err_password_chars';
			elseif(!preg_match('/[a-z]/', $pw) || !preg_match('/[A-Z]/', $pw) || !preg_match('/[0-9]/', $pw)) $errors[] = 'err_password_classes';
			elseif(!empty($app['password_special']) && !preg_match('/[^a-zA-Z0-9]/', $pw)) $errors[] = 'err_password_special';
		}
		return $errors;
	}

	/**
	 * Normalise and validate the install path. '' = web root, otherwise "/sub" or "/sub/dir".
	 * Returns false when invalid.
	 */
	public static function normalize_path($path) {
		$path = trim((string)$path);
		$path = trim($path, '/');
		if($path === '') return '';
		if(strlen($path) > 64) return false;
		if(!preg_match('/^[a-z0-9][a-z0-9_-]*(\/[a-z0-9][a-z0-9_-]*){0,2}$/', $path)) return false;
		$first = explode('/', $path)[0];
		// folders ISPConfig or the web server use themselves
		if(in_array($first, array('error', 'stats', 'cgi-bin', 'webstats', 'awstats-icon', 'phpmyadmin', 'webmail', 'roundcube', 'squirrelmail', 'well-known'))) return false;
		return '/'.$path;
	}

	/** nginx block for ISPConfig error pages when the document root is moved by ##subroot. */
	public static function error_page_locations() {
		$out = '';
		foreach(array(400, 401, 403, 404, 405, 500, 502, 503) as $code) {
			$out .= "location = /error/$code.html {\n    root {DOCROOT};\n    internal;\n    auth_basic off;\n}\n";
		}
		return rtrim($out);
	}

	/** ISPConfig error page locations answered by nginx itself (for apps that remove the error/ folder) */
	public static function error_pages_inline() {
		$out = '';
		$txt = array(400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable');
		foreach($txt as $code => $t) {
			$out .= "location = /error/$code.html {\n    internal;\n    auth_basic off;\n    default_type text/plain;\n    return 200 \"$code $t\\n\";\n}\n";
		}
		return rtrim($out);
	}

	/** The nginx directives an app uses when no prepared snippet is available. */
	public static function nginx_directives($app, $path) {
		if($path === '') {
			$conf = isset($app['nginx']) ? $app['nginx'] : '';
			$conf = str_replace('{ERRORPAGES}', self::error_page_locations(), $conf);
		} else {
			$conf = isset($app['nginx_subdir']) ? str_replace('{PATH}', $path, $app['nginx_subdir']) : '';
		}
		// ISPConfig 3.3.3 and newer refuse "include" in the nginx directives of a website
		// (security/nginx_directives.blacklist). The block is written through the datalog, but
		// with an include in it the admin could no longer change the directives in the panel.
		return preg_replace_callback('/^([ \t]*)include \/etc\/nginx\/fastcgi_params;[ \t]*$/m', function($m) {
			return self::fastcgi_params($m[1]);
		}, $conf);
	}

	/** The parameters of /etc/nginx/fastcgi_params written out as directives */
	public static function fastcgi_params($indent = '') {
		$params = array(
			'QUERY_STRING $query_string', 'REQUEST_METHOD $request_method', 'CONTENT_TYPE $content_type',
			'CONTENT_LENGTH $content_length', 'SCRIPT_NAME $fastcgi_script_name', 'REQUEST_URI $request_uri',
			'DOCUMENT_URI $document_uri', 'DOCUMENT_ROOT $document_root', 'SERVER_PROTOCOL $server_protocol',
			'REQUEST_SCHEME $scheme', 'HTTPS $https if_not_empty', 'GATEWAY_INTERFACE CGI/1.1',
			'SERVER_SOFTWARE nginx/$nginx_version', 'REMOTE_ADDR $remote_addr', 'REMOTE_PORT $remote_port',
			'REMOTE_USER $remote_user', 'SERVER_ADDR $server_addr', 'SERVER_PORT $server_port',
			'SERVER_NAME $server_name', 'REDIRECT_STATUS 200',
		);
		$lines = array();
		foreach($params as $p) $lines[] = $indent.'fastcgi_param '.$p.';';
		return implode("\n", $lines);
	}

	private static function nginx_nextcloud() {
		return self::error_pages_inline()."\n".<<<'NGX'
add_header Referrer-Policy "no-referrer" always;
add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "SAMEORIGIN" always;
add_header X-Permitted-Cross-Domain-Policies "none" always;
add_header X-Robots-Tag "noindex, nofollow" always;
add_header X-XSS-Protection "1; mode=block" always;
fastcgi_hide_header X-Powered-By;
client_max_body_size 1G;
location = / {
    rewrite ^ /index.php last;
}
location ^~ /.well-known {
    location = /.well-known/carddav { return 301 /remote.php/dav/; }
    location = /.well-known/caldav  { return 301 /remote.php/dav/; }
    location /.well-known/pki-validation { try_files $uri $uri/ =404; }
    return 301 /index.php$request_uri;
}
location ~ ^/(?:build|tests|config|lib|3rdparty|templates|data)(?:$|/) {
    return 404;
}
location ~ ^/(?:\.|autotest|occ|issue|indie|db_|console) {
    return 404;
}
location ~ /\. { ##delete##
}
location ~ \.php$ { ##delete##
}
location @php { ##delete##
}
location ~ \.php(?:$|/) {
    rewrite ^/(?!index|remote|public|cron|core\/ajax\/update|status|ocs\/v[12]|updater\/.+|ocs-provider\/.+|.+\/richdocumentscode(_arm64)?\/proxy) /index.php$request_uri;
    fastcgi_split_path_info ^(.+?\.php)(/.*)$;
    set $path_info $fastcgi_path_info;
    try_files $fastcgi_script_name =404;
    include /etc/nginx/fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_param PATH_INFO $path_info;
    fastcgi_param modHeadersAvailable true;
    fastcgi_param front_controller_active true;
    fastcgi_param HTTP_PROXY "";
    fastcgi_intercept_errors off;
    fastcgi_request_buffering off;
    fastcgi_max_temp_file_size 0;
    fastcgi_read_timeout 3600;
    {FASTCGIPASS}
}
location ~ \.(?:css|js|mjs|svg|gif|ico|jpg|png|webp|wasm|tflite|map|ogg|flac)$ {
    try_files $uri /index.php$request_uri;
    expires 6M;
    access_log off;
    location ~ \.mjs$ { default_type text/javascript; }
    location ~ \.wasm$ { default_type application/wasm; }
}
location ~ \.woff2?$ {
    try_files $uri /index.php$request_uri;
    expires 7d;
    access_log off;
}
location /remote {
    return 301 /remote.php$request_uri;
}
location / {
    try_files $uri $uri/ /index.php$request_uri;
}
NGX;
	}
}
