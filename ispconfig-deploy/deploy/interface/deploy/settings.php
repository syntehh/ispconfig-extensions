<?php
/**
 * ISPConfig extension "deploy": server settings (System → Deployment).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/deploy_panel.inc.php';

$app->auth->check_module_permissions('admin');
if(!$app->auth->is_admin()) die('Nur für Administratoren.');

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function t($s, $r = array()) { return deploy_panel::t($s, $r); }
if(empty($_SESSION['deploy_token'])) $_SESSION['deploy_token'] = bin2hex(random_bytes(24));

$fields = array(
	'chunk_size_mb' => array(1, 64), 'max_upload_mb' => array(1, 102400), 'keep_releases' => array(1, 50),
	'timeout_unpack' => array(60, 86400), 'timeout_hook' => array(30, 86400), 'timeout_git' => array(30, 7200),
	'git_poll_minutes' => array(1, 1440), 'log_retention_days' => array(1, 3650),
	'max_entries' => array(1000, 5000000), 'max_total_mb' => array(10, 1048576), 'max_ratio' => array(10, 10000),
);

// save (JSON request from the page script)
if($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['save'])) {
	header('Content-Type: application/json; charset=utf-8');
	$tok = isset($_SERVER['HTTP_X_DEPLOY_TOKEN']) ? (string)$_SERVER['HTTP_X_DEPLOY_TOKEN'] : '';
	if(!hash_equals($_SESSION['deploy_token'], $tok)) { echo json_encode(array('ok' => false, 'error' => t('Sitzung abgelaufen, bitte die Seite neu laden.'))); exit; }
	$in = json_decode(file_get_contents('php://input'), true);
	$sid = isset($in['server_id']) ? (int)$in['server_id'] : 0;
	try {
		if(!$app->db->queryOneRecord("SELECT server_id FROM server WHERE server_id = ? AND web_server = 1", $sid)) throw new Exception('Ungültiger Server.');
		$vals = array();
		foreach($fields as $k => $range) {
			$v = isset($in[$k]) ? (int)$in[$k] : 0;
			if($v < $range[0] || $v > $range[1]) throw new Exception(t('{f}: erlaubt {a} bis {b}.', array('{f}' => $k, '{a}' => $range[0], '{b}' => $range[1])));
			$vals[$k] = $v;
		}
		$nets = array();
		foreach(preg_split('/[\s,]+/', (string)(isset($in['api_nets']) ? $in['api_nets'] : '')) as $n) {
			if($n === '') continue;
			$ip = explode('/', $n)[0];
			if(filter_var($ip, FILTER_VALIDATE_IP) === false || (strpos($n, '/') !== false && !preg_match('#/\d{1,3}$#', $n))) throw new Exception(t('Ungültiges Netz: {n}', array('{n}' => $n)));
			$nets[] = $n;
		}
		$proxies = array();
		foreach(preg_split('/[\s,]+/', (string)(isset($in['trusted_proxies']) ? $in['trusted_proxies'] : '')) as $n) {
			if($n === '') continue;
			if(filter_var(explode('/', $n)[0], FILTER_VALIDATE_IP) === false) throw new Exception(t('Ungültiger Proxy: {n}', array('{n}' => $n)));
			$proxies[] = $n;
		}
		$app->db->query("INSERT IGNORE INTO deploy_server (server_id, api_nets) VALUES (?, ?)", $sid, deploy_common::default_settings()['api_nets']);
		$sql = "UPDATE deploy_server SET enabled = ?, url_allow_private = ?, mail_on_failure = ?, api_nets = ?, trusted_proxies = ?";
		$params = array(!empty($in['enabled']) ? 'y' : 'n', !empty($in['url_allow_private']) ? 'y' : 'n', !empty($in['mail_on_failure']) ? 'y' : 'n', implode("\n", $nets), implode(',', $proxies));
		foreach($vals as $k => $v) { $sql .= ", `$k` = ?"; $params[] = $v; }
		$sql .= " WHERE server_id = ?";
		$params[] = $sid;
		call_user_func_array(array($app->db, 'query'), array_merge(array($sql), $params));
		echo json_encode(array('ok' => true));
	} catch(Exception $e) {
		echo json_encode(array('ok' => false, 'error' => $e->getMessage()));
	}
	exit;
}

$servers = $app->db->queryAllRecords("SELECT server_id, server_name FROM server WHERE web_server = 1 ORDER BY server_name");
$sid = isset($_GET['server_id']) ? (int)$_GET['server_id'] : (int)$servers[0]['server_id'];
$s = deploy_panel::settings($sid);
$seen = $s['runner_seen'];
?>
<link rel="stylesheet" href="deploy/css/deploy.css?v=<?php echo h(deploy_common::VERSION); ?>">
<div class="deploy-root" id="deploy-settings-root">
<div class="page-header"><h1><?php echo t('Deployment-Einstellungen'); ?></h1></div>
<div id="ds-msg"></div>
<?php if(count($servers) > 1): ?>
<div class="form-group"><label class="col-sm-3 control-label"><?php echo t('Server'); ?></label><div class="col-sm-9"><select class="form-control chosen-select" id="ds-server"><?php foreach($servers as $sv) echo '<option value="'.(int)$sv['server_id'].'"'.($sv['server_id'] == $sid ? ' selected' : '').'>'.h($sv['server_name']).'</option>'; ?></select></div></div>
<?php endif; ?>
<div class="panel panel-default"><div class="panel-body">
	<p><?php echo t('Runner'); ?>: <?php echo $seen ? (time() - $seen < 180 ? '<span class="label label-success">'.t('aktiv').'</span>' : '<span class="label label-danger">'.t('keine Meldung').'</span>').' '.t('zuletzt').' '.h(date('d.m.Y H:i:s', $seen)).' · '.h($s['runner_info']) : '<span class="label label-danger">'.t('noch nie gelaufen').'</span> '.t('Cronjob /etc/cron.d/ispconfig-deploy prüfen.'); ?></p>
	<p class="text-muted"><?php echo t('Upload-Teile werden höchstens so groß wie post_max_size des Panels ({p}).', array('{p}' => h(ini_get('post_max_size')))); ?></p>
</div></div>
<div class="form-horizontal" id="ds-form" data-server="<?php echo (int)$sid; ?>">
	<div class="form-group"><div class="col-sm-9 col-sm-offset-3"><div class="checkbox"><label><input type="checkbox" name="enabled" value="1"<?php echo $s['enabled'] === 'y' ? ' checked' : ''; ?>> <?php echo t('Deployment auf diesem Server aktiv'); ?></label></div></div></div>
	<h4 class="col-sm-offset-3"><?php echo t('Uploads und Archive'); ?></h4>
	<?php
	$rows = array(
		array('max_upload_mb', t('Max. Upload-Größe'), 'MB'), array('chunk_size_mb', t('Größe der Upload-Teile'), 'MB'),
		array('max_total_mb', t('Max. Größe entpackt'), 'MB'), array('max_entries', t('Max. Einträge pro Archiv'), ''), array('max_ratio', t('Max. Kompressionsverhältnis'), ': 1'),
	);
	foreach($rows as $r) echo '<div class="form-group"><label class="col-sm-3 control-label">'.h($r[1]).'</label><div class="col-sm-9"><div class="input-group deploy-narrow" style="max-width:220px"><input type="number" class="form-control" name="'.$r[0].'" value="'.(int)$s[$r[0]].'">'.($r[2] !== '' ? '<span class="input-group-addon">'.h($r[2]).'</span>' : '').'</div></div></div>';
	?>
	<div class="form-group"><div class="col-sm-9 col-sm-offset-3"><div class="checkbox"><label><input type="checkbox" name="url_allow_private" value="1"<?php echo $s['url_allow_private'] === 'y' ? ' checked' : ''; ?>> <?php echo t('Import per URL auch von internen Adressen (10.x, 192.168.x, localhost …) erlauben'); ?></label></div></div></div>
	<h4 class="col-sm-offset-3"><?php echo t('Releases, Zeitlimits, Git'); ?></h4>
	<?php
	$rows = array(
		array('keep_releases', t('Releases behalten (Standard)'), ''), array('timeout_unpack', t('Zeitlimit Entpacken/Sync'), 's'), array('timeout_hook', t('Zeitlimit pro Hook-Befehl'), 's'),
		array('timeout_git', t('Zeitlimit git clone'), 's'), array('git_poll_minutes', t('Git-Abfrage alle'), 'min'), array('log_retention_days', t('Logs aufbewahren'), t('Tage')),
	);
	foreach($rows as $r) echo '<div class="form-group"><label class="col-sm-3 control-label">'.h($r[1]).'</label><div class="col-sm-9"><div class="input-group" style="max-width:220px"><input type="number" class="form-control" name="'.$r[0].'" value="'.(int)$s[$r[0]].'">'.($r[2] !== '' ? '<span class="input-group-addon">'.h($r[2]).'</span>' : '').'</div></div></div>';
	?>
	<div class="form-group"><div class="col-sm-9 col-sm-offset-3"><div class="checkbox"><label><input type="checkbox" name="mail_on_failure" value="1"<?php echo $s['mail_on_failure'] === 'y' ? ' checked' : ''; ?>> <?php echo t('E-Mail an die Admin-Adresse von ISPConfig, wenn ein Deployment fehlschlägt'); ?></label></div></div></div>
	<h4 class="col-sm-offset-3"><?php echo t('API und Webhooks'); ?></h4>
	<div class="form-group"><label class="col-sm-3 control-label"><?php echo t('Erlaubte Netze'); ?></label><div class="col-sm-9"><textarea class="form-control deploy-mono" name="api_nets" rows="5"><?php echo h($s['api_nets']); ?></textarea><p class="help-block"><?php echo t('IP-Adressen oder Netze (CIDR), eins pro Zeile. Gilt für die Token-API. Webhooks prüfen zusätzlich ihr Secret und sind von überall erreichbar.'); ?></p></div></div>
	<div class="form-group"><label class="col-sm-3 control-label"><?php echo t('Vertrauenswürdige Proxys'); ?></label><div class="col-sm-9"><input type="text" class="form-control deploy-mono" name="trusted_proxies" value="<?php echo h($s['trusted_proxies']); ?>"><p class="help-block"><?php echo t('Nur von diesen Adressen wird X-Forwarded-For ausgewertet (z. B. 127.0.0.1, wenn eine Website als Reverse Proxy vor /deploy/api.php steht).'); ?></p></div></div>
	<div class="form-group"><div class="col-sm-9 col-sm-offset-3"><button type="button" class="btn btn-primary" id="ds-save"><?php echo t('Speichern'); ?></button></div></div>
</div>
</div>
<script>
(function () {
	var root = document.getElementById('deploy-settings-root'), token = <?php echo json_encode($_SESSION['deploy_token']); ?>;
	var sel = document.getElementById('ds-server');
	if (sel) { sel.addEventListener('change', function () { ISPConfig.loadContent('deploy/settings.php?server_id=' + sel.value); }); }
	root.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); } });
	document.getElementById('ds-save').addEventListener('click', function () {
		var box = document.getElementById('ds-form'), d = { server_id: box.getAttribute('data-server') };
		Array.prototype.forEach.call(box.querySelectorAll('[name]'), function (el) { d[el.name] = el.type === 'checkbox' ? el.checked : el.value; });
		fetch('deploy/settings.php?save=1', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-Deploy-Token': token }, body: JSON.stringify(d) })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				var m = document.getElementById('ds-msg');
				m.innerHTML = j.ok ? '<div class="alert alert-success"><?php echo h(t('Gespeichert. Der Runner übernimmt die Werte beim nächsten Job.')); ?></div>' : '<div class="alert alert-danger"></div>';
				if (!j.ok) { m.firstChild.textContent = j.error; }
			});
	});
})();
</script>
