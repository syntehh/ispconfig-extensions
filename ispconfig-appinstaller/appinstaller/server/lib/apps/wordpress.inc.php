<?php
require_once dirname(__DIR__).'/appinstaller_program.inc.php';

class appinstaller_app_wordpress extends appinstaller_program {

	private function locale() {
		return (isset($this->params['language']) && $this->params['language'] == 'de') ? 'de_DE' : 'en_US';
	}

	public function resolve() {
		$locale = $this->locale();
		$j = $this->http_json('https://api.wordpress.org/core/version-check/1.7/?locale='.$locale);
		$offer = null;
		foreach($j['offers'] as $o) {
			if($o['response'] == 'upgrade' || $o['response'] == 'latest') {
				if($locale == 'en_US' || (isset($o['locale']) && $o['locale'] == $locale)) { $offer = $o; break; }
			}
		}
		if(!$offer) $offer = $j['offers'][0];
		$v = $offer['version'];
		if(!preg_match('/^\d+\.\d+(\.\d+)?$/', $v)) throw new appinstaller_exception('unexpected WordPress version '.$v);
		$url = ($locale == 'de_DE' && isset($offer['locale']) && $offer['locale'] == 'de_DE')
			? 'https://downloads.wordpress.org/release/de_DE/wordpress-'.$v.'.tar.gz'
			: 'https://downloads.wordpress.org/release/wordpress-'.$v.'.tar.gz';
		$sha1 = trim($this->http_get_ok($url.'.sha1'));
		if(!preg_match('/^[a-f0-9]{40}$/', $sha1)) throw new appinstaller_exception('invalid checksum file');
		return array('version' => $v, 'url' => $url, 'hash' => array('sha1' => $sha1), 'file' => basename($url), 'strip' => 'wordpress');
	}

	public function setup($release) {
		$t = $this->target_dir();
		$keys = '';
		foreach(array('AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT') as $k) {
			$keys .= "define( '$k', ".self::php_str(appinstaller_catalog::generate_secret(64))." );\n";
		}
		$config = "<?php\n/** WordPress configuration – created by the ISPConfig app installer */\n"
			."define( 'DB_NAME', ".self::php_str($this->cred['db_name'])." );\n"
			."define( 'DB_USER', ".self::php_str($this->cred['db_user'])." );\n"
			."define( 'DB_PASSWORD', ".self::php_str($this->cred['db_password'])." );\n"
			."define( 'DB_HOST', 'localhost' );\n"
			."define( 'DB_CHARSET', 'utf8mb4' );\n"
			."define( 'DB_COLLATE', '' );\n\n"
			.$keys
			."\n\$table_prefix = 'wp_';\n\n"
			."define( 'WP_DEBUG', false );\n"
			."define( 'DISALLOW_FILE_EDIT', true );\n\n"
			."if ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\n"
			."require_once ABSPATH . 'wp-settings.php';\n";
		$this->write_file_as_web($t.'/wp-config.php', $config, 0640);

		$code = <<<'PHP'
<?php
$cfg = json_decode(stream_get_contents(STDIN), true);
$u = parse_url($cfg['url']);
$_SERVER['HTTP_HOST'] = $u['host'];
$_SERVER['SERVER_NAME'] = $u['host'];
$_SERVER['REQUEST_URI'] = $u['path'];
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
if($u['scheme'] == 'https') { $_SERVER['HTTPS'] = 'on'; $_SERVER['SERVER_PORT'] = 443; } else { $_SERVER['SERVER_PORT'] = 80; }
define('WP_INSTALLING', true);
function wp_new_blog_notification() {}
require $cfg['root'].'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/upgrade.php';
require_once ABSPATH.'wp-includes/class-wpdb.php';
if(is_blog_installed()) { echo json_encode(array('__ai' => 1, 'ok' => false, 'error' => 'already installed')), "\n"; exit(1); }
$res = wp_install($cfg['title'], $cfg['user'], $cfg['email'], true, '', wp_slash($cfg['password']), $cfg['locale']);
$url = rtrim($cfg['url'], '/');
update_option('siteurl', $url);
update_option('home', $url);
global $wp_rewrite;
$wp_rewrite->set_permalink_structure('/%postname%/');
$wp_rewrite->flush_rules(false);
if($cfg['locale'] == 'de_DE') { update_option('timezone_string', 'Europe/Berlin'); update_option('date_format', 'j. F Y'); update_option('time_format', 'G:i'); }
global $wp_version;
echo json_encode(array('__ai' => 1, 'ok' => !empty($res['user_id']), 'version' => $wp_version, 'error' => empty($res['user_id']) ? 'wp_install failed' : '')), "\n";
PHP;
		$r = $this->php_inline($code, array(
			'root' => $t, 'url' => $this->url(), 'title' => $this->params['site_title'], 'user' => $this->params['admin_user'],
			'email' => $this->params['admin_email'], 'password' => $this->cred['admin_password'], 'locale' => $this->locale()));
		$this->log('WordPress '.$r['version'].' '.$this->tr('installiert', 'installed'));
		return $r['version'];
	}

	public function change_url($old, $new) {
		$code = <<<'PHP'
<?php
$cfg = json_decode(stream_get_contents(STDIN), true);
$u = parse_url($cfg['new']);
$_SERVER['HTTP_HOST'] = $u['host'];
$_SERVER['SERVER_NAME'] = $u['host'];
$_SERVER['REQUEST_URI'] = isset($u['path']) ? $u['path'] : '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
if($u['scheme'] == 'https') { $_SERVER['HTTPS'] = 'on'; $_SERVER['SERVER_PORT'] = 443; } else { $_SERVER['SERVER_PORT'] = 80; }
require $cfg['root'].'/wp-load.php';
global $wpdb;
$new = rtrim($cfg['new'], '/');
$old = rtrim($cfg['old'], '/');
update_option('siteurl', $new);
update_option('home', $new);
$n = 0;
// links in posts and pages (plain text, no serialized data)
if($old !== '' && $old !== $new) {
	$n = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s", $old.'/', $new.'/', '%'.$wpdb->esc_like($old.'/').'%'));
}
wp_cache_flush();
echo json_encode(array('__ai' => 1, 'ok' => true, 'posts' => intval($n))), "\n";
PHP;
		$r = $this->php_inline($code, array('root' => $this->target_dir(), 'old' => $old, 'new' => $new));
		$this->log('WordPress: siteurl/home = '.rtrim($new, '/').', '.intval($r['posts']).$this->tr(' Beiträge mit Links angepasst', ' posts with links updated'));
	}

	public function admin_url() {
		return $this->url().'wp-admin/';
	}
}
