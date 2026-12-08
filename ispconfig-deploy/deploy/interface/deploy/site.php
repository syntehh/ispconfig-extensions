<?php
/**
 * ISPConfig extension "deploy": deployment page of a website (admin only).
 */
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once __DIR__.'/lib/deploy_panel.inc.php';

$app->auth->check_module_permissions('sites');
if(!$app->auth->is_admin()) die('Nur für Administratoren.');

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function t($s, $r = array()) { return deploy_panel::t($s, $r); }

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
try {
	$site = deploy_panel::site($id);
} catch(deploy_panel_error $e) {
	echo '<div class="alert alert-danger">'.h($e->getMessage()).'</div>';
	exit;
}
if(empty($_SESSION['deploy_token'])) $_SESSION['deploy_token'] = bin2hex(random_bytes(24));

$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'server:8080';
if(!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) $host = 'server:8080';
$base = 'https://'.$host.'/deploy';
$profiles = array();
foreach(deploy_detect::profiles() as $k => $p) $profiles[$k] = t($p['label']);

$boot = array(
	'id' => (int)$site['domain_id'],
	'token' => $_SESSION['deploy_token'],
	'lang' => deploy_panel::lang_table(),
	'profiles' => $profiles,
	'api_url' => $base.'/api.php',
	'webhook_url' => $base.'/webhook.php?site='.(int)$site['domain_id'],
	'client_url' => $base.'/client/ispc-deploy',
	'version' => deploy_common::VERSION,
);
$v = deploy_common::VERSION;
$ph = array('build' => t('Vorbereiten (im Release, vor dem Sync)'), 'before' => t('Vor dem Sync (im web-Ordner)'), 'after' => t('Nach dem Sync'), 'finally' => t('Abschließend (immer, auch bei Fehlern)'));
?>
<link rel="stylesheet" href="deploy/css/deploy.css?v=<?php echo h($v); ?>">
<div id="deploy-root" class="deploy-root" data-site="<?php echo (int)$site['domain_id']; ?>">
	<div class="page-header">
		<h1><?php echo t('Deployment'); ?>: <?php echo h($site['domain']); ?>
			<small><a href="#" data-load-content="sites/web_vhost_domain_edit.php?id=<?php echo (int)$site['domain_id']; ?>"><?php echo t('Website bearbeiten'); ?></a> · <a href="#" data-load-content="deploy/site_list.php"><?php echo t('Übersicht'); ?></a></small>
		</h1>
	</div>
	<div id="deploy-alert"></div>

	<ul class="nav nav-tabs deploy-tabs" role="tablist">
		<li class="active"><a href="#dp-deploy" data-dtab="deploy"><?php echo t('Deployen'); ?></a></li>
		<li><a href="#dp-settings" data-dtab="settings"><?php echo t('Einstellungen'); ?></a></li>
		<li><a href="#dp-git" data-dtab="git"><?php echo t('Git'); ?></a></li>
		<li><a href="#dp-api" data-dtab="api"><?php echo t('API'); ?></a></li>
		<li><a href="#dp-history" data-dtab="history"><?php echo t('Verlauf'); ?> <span class="badge" id="dp-release-count"></span></a></li>
	</ul>

	<div class="deploy-panes">
	<!-- ============ DEPLOY ============ -->
	<div class="deploy-pane active" id="dp-deploy">
		<div class="deploy-status-line" id="dp-statusline"></div>
		<div class="panel panel-default">
			<div class="panel-heading"><?php echo t('1. Quelle'); ?></div>
			<div class="panel-body">
				<div class="deploy-sources">
					<label class="deploy-source active"><input type="radio" name="dp_source" value="upload" checked> <?php echo t('Datei hochladen'); ?></label>
					<label class="deploy-source"><input type="radio" name="dp_source" value="url"> <?php echo t('Von URL laden'); ?></label>
					<label class="deploy-source"><input type="radio" name="dp_source" value="inbox"> <?php echo t('Server-Inbox'); ?></label>
					<label class="deploy-source"><input type="radio" name="dp_source" value="git"> <?php echo t('Git'); ?></label>
				</div>

				<div class="dp-src" data-src="upload">
					<div class="deploy-drop" id="dp-drop" tabindex="0">
						<div class="deploy-drop-inner">
							<strong><?php echo t('ZIP oder tar.gz hierher ziehen'); ?></strong>
							<span><?php echo t('oder klicken zum Auswählen'); ?></span>
							<small id="dp-drop-hint"></small>
						</div>
						<input type="file" id="dp-file" accept=".zip,.tar.gz,.tgz,application/zip,application/gzip" hidden>
					</div>
					<div class="deploy-progress" id="dp-upload-progress" hidden>
						<div class="deploy-progress-text"><span id="dp-upload-name"></span> <span id="dp-upload-pct"></span></div>
						<div class="progress"><div class="progress-bar" id="dp-upload-bar" style="width:0%"></div></div>
						<button type="button" class="btn btn-default btn-xs" id="dp-upload-cancel"><?php echo t('Abbrechen'); ?></button>
					</div>
				</div>

				<div class="dp-src" data-src="url" hidden>
					<div class="input-group">
						<input type="url" class="form-control" id="dp-url" placeholder="https://github.com/org/projekt/archive/refs/heads/main.zip">
						<span class="input-group-btn"><button type="button" class="btn btn-default" id="dp-url-go"><?php echo t('Herunterladen'); ?></button></span>
					</div>
					<p class="help-block"><?php echo t('Nur https. Der Server lädt die Datei selbst herunter; interne Adressen sind gesperrt, solange es die Server-Einstellungen nicht erlauben.'); ?></p>
				</div>

				<div class="dp-src" data-src="inbox" hidden>
					<div class="deploy-inline">
						<select class="form-control chosen-select" id="dp-inbox"></select>
						<button type="button" class="btn btn-default" id="dp-inbox-refresh" title="<?php echo t('Aktualisieren'); ?>">↻</button>
						<button type="button" class="btn btn-default" id="dp-inbox-go"><?php echo t('Prüfen'); ?></button>
					</div>
					<p class="help-block"><?php echo t('Dateien per scp nach'); ?> <code>/var/lib/ispconfig-deploy/spool/inbox/</code> <?php echo t('kopieren (Gruppe ispconfig, mind. 0640). Praktisch für sehr große Archive.'); ?></p>
				</div>

				<div class="dp-src" data-src="git" hidden>
					<div id="dp-git-summary"></div>
				</div>
			</div>
		</div>

		<div class="panel panel-default" id="dp-preview-panel" hidden>
			<div class="panel-heading"><?php echo t('2. Vorschau und Optionen'); ?></div>
			<div class="panel-body" id="dp-preview"></div>
		</div>

		<div class="panel panel-default" id="dp-job-panel" hidden>
			<div class="panel-heading"><span id="dp-job-title"><?php echo t('Job'); ?></span> <span class="label" id="dp-job-status"></span></div>
			<div class="panel-body">
				<div class="deploy-phase"><span id="dp-job-phase"></span> <span class="text-muted" id="dp-job-progress"></span></div>
				<pre class="deploy-log" id="dp-job-log"></pre>
				<div id="dp-job-result"></div>
			</div>
		</div>
	</div>

	<!-- ============ SETTINGS ============ -->
	<div class="deploy-pane" id="dp-settings">
		<div class="form-horizontal" id="dp-settings-form">
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Profil'); ?></label>
				<div class="col-sm-9">
					<div class="deploy-inline">
						<select class="form-control chosen-select" name="profile" id="dp-profile"><option value="">– <?php echo t('kein Profil'); ?> –</option><?php foreach($profiles as $k => $l) echo '<option value="'.h($k).'">'.h($l).'</option>'; ?></select>
						<button type="button" class="btn btn-default" id="dp-profile-load"><?php echo t('Vorgaben des Profils laden'); ?></button>
					</div>
					<p class="help-block" id="dp-profile-hint"><?php echo t('Das Profil liefert Vorgaben für persistente Pfade, Hooks und die Konfigurationsdatei beim Datenbank-Import. Die Felder unten bleiben frei änderbar.'); ?></p>
				</div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Persistente Pfade'); ?></label>
				<div class="col-sm-9">
					<textarea class="form-control deploy-mono" name="persistent" rows="6" spellcheck="false"></textarea>
					<p class="help-block"><?php echo t('Ein Pfad pro Zeile, relativ zum web-Ordner. Diese Pfade werden beim Deployen nie gelöscht oder überschrieben; fehlende Dateien kommen beim ersten Mal aus dem Release.'); ?></p>
				</div>
			</div>
			<?php foreach($ph as $k => $label): ?>
			<div class="form-group">
				<label class="col-sm-3 control-label">Hook: <?php echo h($label); ?></label>
				<div class="col-sm-9"><textarea class="form-control deploy-mono" name="hook_<?php echo h($k); ?>" rows="3" spellcheck="false"></textarea></div>
			</div>
			<?php endforeach; ?>
			<div class="form-group">
				<div class="col-sm-9 col-sm-offset-3">
					<p class="help-block deploy-help"><?php echo t('Ein Befehl pro Zeile, läuft mit bash als Website-Benutzer. Platzhalter: {PHP} (PHP-CLI der Website), {COMPOSER}, {WEB} (Zielordner), {RELEASE}. Eine Zeile mit "-" am Anfang darf fehlschlagen. "#" = Kommentar.'); ?></p>
				</div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Standard-Modus'); ?></label>
				<div class="col-sm-9"><select class="form-control chosen-select" name="default_mode"><option value="replace"><?php echo t('Ersetzen (web-Ordner = Inhalt des Archivs)'); ?></option><option value="merge"><?php echo t('Zusammenführen (nur überschreiben, nichts löschen)'); ?></option></select></div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Zielordner'); ?></label>
				<div class="col-sm-9"><div class="input-group"><span class="input-group-addon">web/</span><input type="text" class="form-control" name="subdir" placeholder="<?php echo t('leer = web-Ordner selbst'); ?>"></div></div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Releases behalten'); ?></label>
				<div class="col-sm-9"><input type="number" min="0" max="50" class="form-control deploy-narrow" name="keep_releases"><p class="help-block" id="dp-keep-hint"></p></div>
			</div>
			<div class="form-group">
				<div class="col-sm-9 col-sm-offset-3">
					<div class="checkbox"><label><input type="checkbox" name="snapshot" value="1"> <?php echo t('Vor dem ersten Deployment den bisherigen Stand sichern (für einen Rollback)'); ?></label></div>
					<div class="checkbox"><label><input type="checkbox" name="rollback_after_hooks" value="1"> <?php echo t('Beim Rollback auch die Hooks "Nach dem Sync" ausführen'); ?></label></div>
				</div>
			</div>
			<div class="form-group">
				<div class="col-sm-9 col-sm-offset-3"><button type="button" class="btn btn-primary" id="dp-settings-save"><?php echo t('Speichern'); ?></button> <span id="dp-settings-msg"></span></div>
			</div>
		</div>
	</div>

	<!-- ============ GIT ============ -->
	<div class="deploy-pane" id="dp-git">
		<div class="form-horizontal" id="dp-git-form">
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Repository'); ?></label>
				<div class="col-sm-9"><input type="text" class="form-control deploy-mono" name="git_url" placeholder="git@github.com:firma/projekt.git"><p class="help-block"><?php echo t('SSH (git@host:pfad oder ssh://…) mit Deploy-Key, oder https://… (öffentlich bzw. mit Token in der URL).'); ?></p></div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Branch'); ?></label>
				<div class="col-sm-9"><input type="text" class="form-control deploy-narrow" name="git_branch" placeholder="main"></div>
			</div>
			<div class="form-group">
				<div class="col-sm-9 col-sm-offset-3"><div class="checkbox"><label><input type="checkbox" name="git_poll" value="1"> <?php echo t('Automatisch deployen, wenn der Branch einen neuen Commit hat (Abfrage alle'); ?> <span id="dp-poll-min"></span> <?php echo t('Minuten)'); ?></label></div></div>
			</div>
			<div class="form-group">
				<div class="col-sm-9 col-sm-offset-3"><button type="button" class="btn btn-primary" id="dp-git-save"><?php echo t('Speichern'); ?></button> <button type="button" class="btn btn-default" id="dp-git-deploy"><?php echo t('Jetzt aus Git deployen'); ?></button> <span id="dp-git-msg"></span></div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Stand'); ?></label>
				<div class="col-sm-9"><p class="form-control-static" id="dp-git-state"></p></div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label"><?php echo t('Deploy-Key'); ?></label>
				<div class="col-sm-9">
					<pre class="deploy-key" id="dp-git-key"></pre>
					<button type="button" class="btn btn-default btn-sm" id="dp-keygen"></button>
					<p class="help-block"><?php echo t('Öffentlichen Schlüssel in GitHub/GitLab als Deploy-Key (nur Lesen) eintragen. Der private Schlüssel bleibt root-eigen auf dem Server.'); ?></p>
				</div>
			</div>
			<div class="form-group">
				<label class="col-sm-3 control-label">Webhook</label>
				<div class="col-sm-9">
					<p><code id="dp-webhook-url"></code></p>
					<p><?php echo t('Secret'); ?>: <code id="dp-webhook-secret"></code> <button type="button" class="btn btn-default btn-xs" id="dp-webhook-regen"><?php echo t('Neu erzeugen'); ?></button></p>
					<p class="help-block"><?php echo t('GitHub: Content type application/json, Secret eintragen, Event "push". GitLab: Secret als "Secret token". Der Webhook löst nur einen Pull aus; Webhooks von außen brauchen eine öffentliche Erreichbarkeit (siehe README).'); ?></p>
				</div>
			</div>
		</div>
	</div>

	<!-- ============ API ============ -->
	<div class="deploy-pane" id="dp-api">
		<div class="panel panel-default"><div class="panel-body">
			<p id="dp-token-state"></p>
			<div id="dp-token-new" class="alert alert-warning" hidden></div>
			<button type="button" class="btn btn-primary" id="dp-token-create"></button>
			<button type="button" class="btn btn-default" id="dp-token-revoke"><?php echo t('Token widerrufen'); ?></button>
		</div></div>
		<h4><?php echo t('Beispiel mit dem Skript ispc-deploy'); ?></h4>
		<pre class="deploy-code" id="dp-api-example-cli"></pre>
		<h4>GitHub Actions</h4>
		<pre class="deploy-code" id="dp-api-example-gh"></pre>
		<h4><?php echo t('Direkt mit curl'); ?></h4>
		<pre class="deploy-code" id="dp-api-example-curl"></pre>
		<p class="help-block"><?php echo t('Die API nimmt nur Anfragen aus den erlaubten Netzen an (System → Deployment-Einstellungen).'); ?></p>
	</div>

	<!-- ============ HISTORY ============ -->
	<div class="deploy-pane" id="dp-history">
		<h4><?php echo t('Releases'); ?></h4>
		<div class="table-wrapper"><table class="table table-striped deploy-table" id="dp-releases"><thead><tr>
			<th><?php echo t('Release'); ?></th><th><?php echo t('Quelle'); ?></th><th><?php echo t('Bezeichnung'); ?></th><th><?php echo t('Dateien'); ?></th><th><?php echo t('Zeit'); ?></th><th></th>
		</tr></thead><tbody></tbody></table></div>
		<p class="help-block"><?php echo t('Ein Rollback spielt den Stand des Releases wieder in den web-Ordner (persistente Pfade bleiben unberührt). Datenbank-Migrationen werden nicht zurückgesetzt.'); ?></p>
		<h4><?php echo t('Jobs'); ?></h4>
		<div class="table-wrapper"><table class="table table-striped deploy-table" id="dp-jobs"><thead><tr>
			<th>#</th><th><?php echo t('Art'); ?></th><th><?php echo t('Auslöser'); ?></th><th><?php echo t('Bezeichnung'); ?></th><th><?php echo t('Status'); ?></th><th><?php echo t('Start'); ?></th><th><?php echo t('Dauer'); ?></th><th></th>
		</tr></thead><tbody></tbody></table></div>
	</div>
	</div>
</div>
<script src="deploy/js/deploy.js?v=<?php echo h($v); ?>"></script>
<script>DeployUI.init(<?php echo json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>);</script>
