<?php
/**
 * ISPConfig extension "deploy": overview of all websites (admin only).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/deploy_panel.inc.php';

$app->auth->check_module_permissions('sites');
if(!$app->auth->is_admin()) die('Nur für Administratoren.');

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function t($s, $r = array()) { return deploy_panel::t($s, $r); }
function ago($ts) {
	if(!$ts) return '';
	return date('d.m.Y H:i', $ts);
}

$sites = $app->db->queryAllRecords("SELECT w.domain_id, w.domain, w.active, w.server_id, s.server_name, g.name AS client,
	ds.profile, ds.git_url, ds.git_branch, ds.git_poll, ds.git_last_sha, ds.git_check_error, ds.api_token_hint,
	r.name AS rel_name, r.label AS rel_label, r.created AS rel_created, r.source AS rel_source
	FROM web_domain w
	LEFT JOIN server s ON s.server_id = w.server_id
	LEFT JOIN sys_group g ON g.groupid = w.sys_groupid
	LEFT JOIN deploy_site ds ON ds.domain_id = w.domain_id
	LEFT JOIN deploy_release r ON r.release_id = ds.active_release_id AND r.deleted = 0
	WHERE w.type = 'vhost' ORDER BY w.domain");
$last = array();
foreach((array)$app->db->queryAllRecords("SELECT j.domain_id, j.job_id, j.status, j.type, j.finished, j.created FROM deploy_job j JOIN (SELECT domain_id, MAX(job_id) AS m FROM deploy_job WHERE type IN ('deploy','rollback') GROUP BY domain_id) x ON x.m = j.job_id") as $j) $last[$j['domain_id']] = $j;
$servers = array();
foreach((array)$app->db->queryAllRecords("SELECT server_id, runner_seen FROM deploy_server") as $s) $servers[$s['server_id']] = (int)$s['runner_seen'];
$status = array('queued' => array('default', t('wartet')), 'running' => array('primary', t('läuft')), 'success' => array('success', t('erfolgreich')), 'failed' => array('danger', t('fehlgeschlagen')), 'cancelled' => array('default', t('abgebrochen')));
$profiles = deploy_detect::profiles();
?>
<div class="page-header"><h1><?php echo t('Deployment'); ?></h1></div>
<p><?php echo t('Websites per Upload, URL, Server-Inbox, Git oder API ausliefern, mit Releases und Rollback. Nur für Administratoren.'); ?></p>
<?php
$stale = false;
foreach($sites as $s) { if(!isset($servers[$s['server_id']]) || time() - $servers[$s['server_id']] > 180) { $stale = true; break; } }
if($sites && $stale) echo '<div class="alert alert-warning">'.t('Der Runner hat sich auf mindestens einem Server seit mehr als 3 Minuten nicht gemeldet. Läuft der Cronjob /etc/cron.d/ispconfig-deploy?').'</div>';
?>
<div class="panel panel-default">
	<div class="panel-body">
		<input type="search" class="form-control" id="deploy-filter" placeholder="<?php echo t('Website oder Kunde filtern'); ?>" style="max-width:320px">
	</div>
	<div class="table-wrapper marginTop15">
		<table class="table table-striped" id="deploy-site-table">
			<thead><tr>
				<th><?php echo t('Website'); ?></th><th><?php echo t('Kunde'); ?></th><th><?php echo t('Server'); ?></th><th><?php echo t('Profil'); ?></th>
				<th><?php echo t('Aktiver Stand'); ?></th><th><?php echo t('Letzter Job'); ?></th><th>Git</th><th></th>
			</tr></thead>
			<tbody>
			<?php if(!$sites): ?>
				<tr><td colspan="8" class="text-muted"><?php echo t('Keine Websites vorhanden.'); ?></td></tr>
			<?php endif; foreach($sites as $s):
				$j = isset($last[$s['domain_id']]) ? $last[$s['domain_id']] : null; ?>
				<tr data-filter="<?php echo h(strtolower($s['domain'].' '.$s['client'])); ?>">
					<td><a href="#" data-load-content="deploy/site.php?id=<?php echo (int)$s['domain_id']; ?>"><?php echo h($s['domain']); ?></a><?php if($s['active'] !== 'y') echo ' <span class="label label-default">'.t('inaktiv').'</span>'; ?></td>
					<td><?php echo h($s['client']); ?></td>
					<td><?php echo h($s['server_name']); ?></td>
					<td><?php echo $s['profile'] !== null && $s['profile'] !== '' && isset($profiles[$s['profile']]) ? h(t($profiles[$s['profile']]['label'])) : '<span class="text-muted">–</span>'; ?></td>
					<td><?php echo $s['rel_name'] ? h($s['rel_label'] !== '' ? $s['rel_label'] : $s['rel_name']).' <small class="text-muted">'.h(ago($s['rel_created'])).'</small>' : '<span class="text-muted">–</span>'; ?></td>
					<td><?php if($j) { $st = isset($status[$j['status']]) ? $status[$j['status']] : array('default', $j['status']); echo '<span class="label label-'.$st[0].'">'.h($st[1]).'</span> <small class="text-muted">#'.(int)$j['job_id'].' '.h(ago($j['finished'] ?: $j['created'])).'</small>'; } else echo '<span class="text-muted">–</span>'; ?></td>
					<td><?php if($s['git_url']) { echo '<code>'.h($s['git_branch']).'</code>'.($s['git_poll'] === 'y' ? ' <span class="label label-info">auto</span>' : '').($s['git_check_error'] ? ' <span class="label label-danger" title="'.h($s['git_check_error']).'">!</span>' : ''); } else echo '<span class="text-muted">–</span>'; ?></td>
					<td class="text-right"><button type="button" class="btn btn-default btn-sm" data-load-content="deploy/site.php?id=<?php echo (int)$s['domain_id']; ?>"><?php echo t('Öffnen'); ?></button></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</div>
<script>
(function () {
	var f = document.getElementById('deploy-filter');
	if (!f) { return; }
	f.addEventListener('input', function () {
		var q = f.value.toLowerCase();
		Array.prototype.forEach.call(document.querySelectorAll('#deploy-site-table tbody tr[data-filter]'), function (tr) {
			tr.style.display = tr.getAttribute('data-filter').indexOf(q) >= 0 ? '' : 'none';
		});
	});
})();
</script>
