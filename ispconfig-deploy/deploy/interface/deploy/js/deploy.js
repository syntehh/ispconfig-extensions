/* ISPConfig extension "deploy": website deployment page */
(function () {
	'use strict';
	if (window.DeployUI && window.DeployUI.__v) { return; }

	var S = null; // current page state

	function t(s, r) {
		var x = (S && S.boot.lang && S.boot.lang[s]) ? S.boot.lang[s] : s;
		if (r) { Object.keys(r).forEach(function (k) { x = x.split(k).join(r[k]); }); }
		return x;
	}
	function $(sel, root) { return (root || document).querySelector(sel); }
	function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
	function esc(s) {
		return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function human(b) {
		b = Number(b) || 0;
		var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0;
		while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; }
		return (i === 0 ? b : b.toFixed(b < 10 ? 1 : 0).replace('.', ',')) + ' ' + u[i];
	}
	function fmtTime(ts) {
		if (!ts) { return ''; }
		var d = new Date(ts * 1000);
		function p(n) { return (n < 10 ? '0' : '') + n; }
		return p(d.getDate()) + '.' + p(d.getMonth() + 1) + '.' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
	}
	function dur(a, b) {
		if (!a || !b) { return ''; }
		var s = b - a;
		return s < 60 ? s + ' s' : Math.floor(s / 60) + ' min ' + (s % 60) + ' s';
	}
	function F(box) {
		// form-like access to named fields inside a div (forms cannot be nested in ISPConfig's pageForm)
		var o = {};
		$$('[name]', box).forEach(function (el) { o[el.getAttribute('name')] = el; });
		return o;
	}
	function alive() { return S && document.getElementById('deploy-root') === S.root; }

	function api(action, data, opts) {
		opts = opts || {};
		var url = 'deploy/ajax.php?action=' + encodeURIComponent(action) + '&id=' + S.boot.id + (opts.query || '');
		var headers = { 'X-Deploy-Token': S.boot.token };
		var body;
		if (opts.raw) { body = opts.raw; headers['Content-Type'] = 'application/octet-stream'; if (opts.sha) { headers['X-Chunk-SHA256'] = opts.sha; } }
		else { body = JSON.stringify(data || {}); headers['Content-Type'] = 'application/json'; }
		return fetch(url, { method: 'POST', headers: headers, body: body, credentials: 'same-origin', signal: opts.signal }).then(function (r) {
			return r.text().then(function (txt) {
				var j;
				try { j = JSON.parse(txt); } catch (e) { throw new Error(t('Unerwartete Antwort vom Server') + ' (HTTP ' + r.status + ')'); }
				if (!j.ok) { throw new Error(j.error || 'Fehler'); }
				return j;
			});
		});
	}

	function showAlert(msg, kind) {
		var el = $('#deploy-alert', S.root);
		if (!msg) { el.innerHTML = ''; return; }
		el.innerHTML = '<div class="alert alert-' + (kind || 'danger') + '">' + esc(msg) + ' <a href="#" class="close" data-dismiss-alert>&times;</a></div>';
	}

	/* ------------------------------------------------------------ state */

	function loadState() {
		return api('state').then(function (j) {
			S.state = j;
			renderStatusLine();
			renderSettings();
			renderGit();
			renderApi();
			renderHistory();
			renderInbox();
			$('#dp-drop-hint', S.root).textContent = t('max. {m} MB, wird in Teilen hochgeladen und kann fortgesetzt werden', { '{m}': j.settings.max_upload_mb });
			if (j.running && !S.jobTimer) { watchJob(j.running); }
			return j;
		}).catch(function (e) { showAlert(e.message); });
	}

	function renderStatusLine() {
		var st = S.state, el = $('#dp-statusline', S.root), parts = [];
		var active = st.releases.filter(function (r) { return Number(r.active) === 1; })[0];
		if (active) {
			parts.push(t('Aktiv') + ': <strong>' + esc(active.label || active.name) + '</strong> (' + esc(fmtTime(active.created)) + ', ' + esc(sourceLabel(active.source)) + ')');
		} else {
			parts.push(t('Noch kein Deployment über das Panel.'));
		}
		parts.push(t('PHP der Website') + ': ' + esc(st.site.php_version || '?'));
		if (st.cfg.profile) { parts.push(t('Profil') + ': ' + esc(S.boot.profiles[st.cfg.profile] || st.cfg.profile)); }
		var warn = '';
		if (st.settings.enabled !== 'y') { warn = '<div class="alert alert-warning">' + esc(t('Deployment ist auf diesem Server in den Einstellungen deaktiviert.')) + '</div>'; }
		else if (!st.settings.runner_seen || st.settings.now - st.settings.runner_seen > 180) {
			warn = '<div class="alert alert-warning">' + esc(t('Der Runner hat sich seit mehr als 3 Minuten nicht gemeldet. Läuft der Cronjob /etc/cron.d/ispconfig-deploy?')) + '</div>';
		}
		if (st.site.active !== 'y') { warn += '<div class="alert alert-info">' + esc(t('Die Website ist deaktiviert.')) + '</div>'; }
		el.innerHTML = warn + '<p>' + parts.join(' · ') + '</p>';
	}

	function sourceLabel(s) {
		return { upload: t('Upload'), url: 'URL', inbox: 'Inbox', api: 'API', git: 'Git', snapshot: t('Ausgangsstand'), rollback: 'Rollback' }[s] || s;
	}

	/* ------------------------------------------------------------ tabs */

	function switchTab(name) {
		$$('.deploy-tabs li', S.root).forEach(function (li) { li.classList.toggle('active', li.querySelector('a').getAttribute('data-dtab') === name); });
		$$('.deploy-pane', S.root).forEach(function (p) { p.classList.toggle('active', p.id === 'dp-' + name); });
	}

	function switchSource(src) {
		S.source = src;
		$$('.deploy-source', S.root).forEach(function (l) { l.classList.toggle('active', l.querySelector('input').value === src); });
		$$('.dp-src', S.root).forEach(function (d) { d.hidden = d.getAttribute('data-src') !== src; });
		hidePreview();
		if (src === 'git') { renderGitSource(); }
		if (src === 'inbox') { refreshInbox(); }
	}

	function hidePreview() {
		$('#dp-preview-panel', S.root).hidden = true;
		$('#dp-preview', S.root).innerHTML = '';
		S.archive = null;
	}

	/* ------------------------------------------------------------ upload */

	function sha256(buf) {
		if (!window.crypto || !window.crypto.subtle) { return Promise.resolve(''); }
		return window.crypto.subtle.digest('SHA-256', buf).then(function (h) {
			return Array.prototype.map.call(new Uint8Array(h), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
		}).catch(function () { return ''; });
	}

	function startUpload(file) {
		if (!/\.(zip|tar\.gz|tgz)$/i.test(file.name)) { showAlert(t('Nur .zip, .tar.gz und .tgz sind erlaubt.')); return; }
		if (S.uploading) { return; }
		showAlert('');
		hidePreview();
		var key = 'deploy-up-' + S.boot.id + '-' + file.name + '-' + file.size + '-' + file.lastModified;
		var resume = '';
		try { resume = window.localStorage.getItem(key) || ''; } catch (e) { }
		var prog = $('#dp-upload-progress', S.root), bar = $('#dp-upload-bar', S.root), pct = $('#dp-upload-pct', S.root);
		prog.hidden = false;
		$('#dp-upload-name', S.root).textContent = file.name + ' (' + human(file.size) + ')';
		bar.style.width = '0%';
		bar.classList.remove('progress-bar-danger', 'progress-bar-success');
		S.uploading = { cancel: false, controller: null };
		var up = S.uploading, t0 = Date.now(), sent = 0;

		api('upload_start', { filename: file.name, size: file.size, resume_id: resume }).then(function (j) {
			try { window.localStorage.setItem(key, j.upload_id); } catch (e) { }
			var have = {};
			j.received.forEach(function (i) { have[i] = true; });
			var done = j.received.length;
			if (done) { pct.textContent = t('wird fortgesetzt') + ' …'; }
			var i = 0;
			function next() {
				if (up.cancel || !alive()) { throw new Error(t('Upload abgebrochen.')); }
				while (i < j.chunks && have[i]) { i++; }
				if (i >= j.chunks) { return Promise.resolve(); }
				var idx = i++;
				var blob = file.slice(idx * j.chunk_size, Math.min(file.size, (idx + 1) * j.chunk_size));
				return blob.arrayBuffer().then(function (buf) {
					return sha256(buf).then(function (sha) {
						function attempt(n) {
							up.controller = window.AbortController ? new AbortController() : null;
							return api('upload_chunk', null, { raw: buf, sha: sha, query: '&upload_id=' + j.upload_id + '&index=' + idx, signal: up.controller ? up.controller.signal : undefined }).catch(function (e) {
								if (up.cancel || n >= 4) { throw e; }
								return new Promise(function (res) { setTimeout(res, 1000 * n); }).then(function () { return attempt(n + 1); });
							});
						}
						return attempt(1);
					}).then(function () {
						done++; sent += buf.byteLength;
						var p = Math.floor(done * 100 / j.chunks);
						bar.style.width = p + '%';
						var secs = (Date.now() - t0) / 1000;
						pct.textContent = p + ' % · ' + human(sent / Math.max(secs, 0.5)) + '/s';
						return next();
					});
				});
			}
			return next().then(function () {
				pct.textContent = t('wird zusammengesetzt') + ' …';
				return api('upload_finish', { upload_id: j.upload_id });
			});
		}).then(function (j) {
			try { window.localStorage.removeItem(key); } catch (e) { }
			bar.style.width = '100%';
			bar.classList.add('progress-bar-success');
			pct.textContent = t('fertig');
			S.uploading = null;
			preview({ upload_id: j.upload_id }, 'upload');
		}).catch(function (e) {
			S.uploading = null;
			bar.classList.add('progress-bar-danger');
			pct.textContent = '';
			showAlert(up.cancel ? t('Upload abgebrochen. Dieselbe Datei erneut auswählen setzt ihn fort.') : e.message + ' ' + t('Erneut auswählen setzt den Upload fort.'), up.cancel ? 'info' : 'danger');
		});
	}

	/* ------------------------------------------------------------ url / inbox */

	function startFetch() {
		var url = $('#dp-url', S.root).value.trim();
		if (!/^https:\/\/\S+$/i.test(url)) { showAlert(t('Bitte eine https-URL angeben.')); return; }
		showAlert('');
		hidePreview();
		api('fetch', { url: url }).then(function (j) {
			watchJob(j.job_id, function (job) {
				if (job.status === 'success' && job.result && job.result.upload_id) { preview({ upload_id: job.result.upload_id }, 'url'); }
			});
		}).catch(function (e) { showAlert(e.message); });
	}

	function renderInbox() {
		var sel = $('#dp-inbox', S.root), files = S.state.inbox || [];
		var cur = sel.value;
		sel.innerHTML = files.length ? files.map(function (f) {
			return '<option value="' + esc(f.name) + '"' + (f.name === cur ? ' selected' : '') + '>' + esc(f.name + ' (' + human(f.size) + ', ' + fmtTime(f.mtime) + ')' + (f.readable ? '' : ' – ' + t('nicht lesbar'))) + '</option>';
		}).join('') : '<option value="">' + esc(t('Keine Dateien in der Inbox')) + '</option>';
	}

	function refreshInbox() {
		api('inbox').then(function (j) { S.state.inbox = j.inbox; renderInbox(); }).catch(function (e) { showAlert(e.message); });
	}

	/* ------------------------------------------------------------ preview */

	function preview(ref, source) {
		var panel = $('#dp-preview-panel', S.root), box = $('#dp-preview', S.root);
		panel.hidden = false;
		box.innerHTML = '<p class="text-muted">' + esc(t('Archiv wird geprüft …')) + '</p>';
		api('preview', ref).then(function (j) {
			S.archive = { ref: ref, source: source, p: j.preview };
			renderPreview();
		}).catch(function (e) { box.innerHTML = '<div class="alert alert-danger">' + esc(e.message) + '</div>'; });
	}

	function currentView() {
		var p = S.archive.p, strip = $('#dp-opt-strip', S.root);
		var root = (strip && strip.checked) ? p.strip_candidate : '';
		return p.views[root === '' ? '_root' : root];
	}

	function renderGitSource() {
		var cfg = S.state ? S.state.cfg : null, box = $('#dp-git-summary', S.root);
		if (!cfg || !cfg.git_url) {
			box.innerHTML = '<p>' + esc(t('Noch kein Repository eingetragen.')) + ' <a href="#" data-goto-tab="git">' + esc(t('Git einrichten')) + '</a></p>';
			return;
		}
		box.innerHTML = '<p>' + esc(t('Repository')) + ': <code>' + esc(cfg.git_url) + '</code>, Branch <code>' + esc(cfg.git_branch) + '</code>' +
			(cfg.git_last_sha ? ', ' + esc(t('zuletzt deployt')) + ' <code>' + esc(cfg.git_last_sha.substr(0, 10)) + '</code>' : '') + '</p>';
		S.archive = { ref: {}, source: 'git', p: null };
		var panel = $('#dp-preview-panel', S.root);
		panel.hidden = false;
		$('#dp-preview', S.root).innerHTML = optionsHtml(null) + deployButtonHtml();
		bindOptions();
	}

	function renderPreview() {
		var p = S.archive.p, box = $('#dp-preview', S.root), h = '';
		h += '<div class="deploy-summary"><strong>' + esc(p.name) + '</strong> · ' + esc(p.type === 'zip' ? 'ZIP' : 'tar.gz') + ' · ' +
			esc(t('{f} Dateien, {d} Ordner', { '{f}': p.files, '{d}': p.dirs })) + ' · ' + esc(t('entpackt')) + ' ' + esc(human(p.total_size)) + ' (' + esc(t('gepackt')) + ' ' + esc(human(p.packed_size)) + ')</div>';
		if (p.errors.length) {
			h += '<div class="alert alert-danger"><strong>' + esc(t('Das Archiv wird nicht angenommen:')) + '</strong><ul>' + p.errors.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul></div>';
			box.innerHTML = h;
			return;
		}
		p.warnings.forEach(function (w) { h += '<div class="alert alert-info">' + esc(w) + '</div>'; });
		if (p.strip_candidate) {
			h += '<div class="checkbox"><label><input type="checkbox" id="dp-opt-strip" checked> ' + esc(t('Oberste Ordner-Ebene "{d}" entfernen (Inhalt direkt in den Zielordner)', { '{d}': p.strip_candidate })) + '</label></div>';
		} else if (p.top.length) {
			h += '<p class="text-muted">' + esc(t('Oberste Ebene')) + ': ' + esc(p.top.slice(0, 12).join(', ')) + (p.top.length > 12 ? ' …' : '') + '</p>';
		}
		h += '<div id="dp-detect"></div>';
		h += '<div id="dp-sql"></div>';
		h += optionsHtml(p);
		h += '<details class="deploy-details"><summary>' + esc(t('Dateien im Archiv (Auszug)')) + '</summary><pre class="deploy-files">' + esc(p.sample.join('\n')) + (p.files + p.dirs > p.sample.length ? '\n…' : '') + '</pre></details>';
		h += deployButtonHtml();
		box.innerHTML = h;
		bindOptions();
		renderDetect();
		var strip = $('#dp-opt-strip', S.root);
		if (strip) { strip.addEventListener('change', renderDetect); }
	}

	function renderDetect() {
		var v = currentView(), d = v.detect, cfg = S.state.cfg, h = '';
		var prof = S.boot.profiles[d.profile] || d.label;
		h += '<div class="deploy-detect"><span class="label label-info">' + esc(t('Erkannt')) + '</span> <strong>' + esc(prof) + '</strong> <span class="text-muted">(' + esc(d.reason) + ')</span>';
		if (cfg.profile !== d.profile) {
			h += ' <button type="button" class="btn btn-default btn-xs" data-apply-profile="' + esc(d.profile) + '">' + esc(cfg.profile ? t('Profil der Website auf "{p}" umstellen', { '{p}': prof }) : t('Profil "{p}" für die Website übernehmen', { '{p}': prof })) + '</button>';
		}
		h += '</div>';
		if (d.php_required) {
			h += '<p class="' + (d.php_ok === false ? 'text-danger' : 'text-muted') + '">PHP: composer.json ' + esc(t('verlangt')) + ' ' + esc(d.php_required) + ', ' + esc(t('Website')) + ' ' + esc(S.state.site.php_version || '?') + (d.php_ok === false ? ' – ' + esc(t('passt nicht')) : '') + '</p>';
		}
		d.warnings.forEach(function (w) { h += '<div class="alert alert-warning">' + esc(w) + '</div>'; });
		if (cfg.profile === '' && d.profile !== 'static' && d.profile !== 'php') {
			h += '<p class="text-muted">' + esc(t('Ohne Profil laufen keine Hooks und es gibt keine persistenten Pfade außer error/ und stats/.')) + '</p>';
		}
		$('#dp-detect', S.root).innerHTML = h;
		renderSql(v.sql);
	}

	function renderSql(sql) {
		var box = $('#dp-sql', S.root), files = Object.keys(sql || {});
		if (!files.length) { box.innerHTML = ''; return; }
		var dbs = (S.state.databases || []).filter(function (d) { return d.type === 'mysql'; });
		var h = '<div class="panel panel-default deploy-sql"><div class="panel-body"><strong>' + esc(t('SQL-Datei im Archiv')) + '</strong>';
		h += '<div class="form-inline"><select class="form-control chosen-select" id="dp-sql-file">' + files.map(function (f) { return '<option value="' + esc(f) + '">' + esc(f + ' (' + human(sql[f]) + ')') + '</option>'; }).join('') + '</select></div>';
		h += '<div class="radio"><label><input type="radio" name="dp_db" value="none" checked> ' + esc(t('Nicht importieren (die Datei wird trotzdem nicht ausgeliefert)')) + '</label></div>';
		if (dbs.length) {
			h += '<div class="radio"><label><input type="radio" name="dp_db" value="existing"> ' + esc(t('In bestehende Datenbank importieren')) + '</label> <select class="form-control input-sm deploy-inline-select chosen-select" id="dp-db-existing">' +
				dbs.map(function (d) { return '<option value="' + esc(d.database_id) + '">' + esc(d.database_name + (d.database_user ? ' (' + d.database_user + ')' : '')) + '</option>'; }).join('') + '</select></div>';
		}
		h += '<div class="radio"><label><input type="radio" name="dp_db" value="new"> ' + esc(t('Neue Datenbank anlegen und importieren')) + '</label></div>';
		h += '<div class="deploy-newdb" id="dp-newdb" hidden><div class="form-inline">' +
			'<input type="text" class="form-control input-sm" id="dp-db-name" placeholder="' + esc(t('Name (ohne Präfix)')) + '"> ' +
			'<input type="text" class="form-control input-sm" id="dp-db-user" placeholder="' + esc(t('Benutzer (ohne Präfix, leer = Name)')) + '"></div>' +
			'<div class="checkbox"><label><input type="checkbox" id="dp-db-config" checked> ' + esc(t('Zugangsdaten in die Konfiguration schreiben, falls sie fehlt (wp-config.php, .env, .env.local je nach Profil)')) + '</label></div>' +
			'<p class="help-block">' + esc(t('Das Passwort wird erzeugt und nach dem Start einmal angezeigt.')) + '</p></div>';
		h += '<p class="help-block">' + esc(t('Beim Import werden USE- und CREATE-DATABASE-Zeilen sowie DEFINER-Angaben entfernt; der Import läuft mit einem temporären Benutzer, der nur diese Datenbank sieht.')) + '</p>';
		h += '</div></div>';
		box.innerHTML = h;
		$$('input[name="dp_db"]', box).forEach(function (r) { r.addEventListener('change', function () { $('#dp-newdb', S.root).hidden = r.value !== 'new' || !r.checked; }); });
	}

	function optionsHtml(p) {
		var cfg = S.state.cfg, h = '<div class="deploy-options form-horizontal">';
		h += '<div class="form-group"><label class="col-sm-3 control-label">' + esc(t('Modus')) + '</label><div class="col-sm-9"><select class="form-control chosen-select" id="dp-opt-mode">' +
			'<option value="replace"' + (cfg.default_mode === 'replace' ? ' selected' : '') + '>' + esc(t('Ersetzen: web-Ordner = Inhalt (Dateien, die fehlen, werden gelöscht)')) + '</option>' +
			'<option value="merge"' + (cfg.default_mode === 'merge' ? ' selected' : '') + '>' + esc(t('Zusammenführen: nur hinzufügen und überschreiben')) + '</option></select></div></div>';
		h += '<div class="form-group"><label class="col-sm-3 control-label">' + esc(t('Zielordner')) + '</label><div class="col-sm-9"><div class="input-group"><span class="input-group-addon">web/</span><input type="text" class="form-control" id="dp-opt-subdir" value="' + esc(cfg.subdir) + '"></div></div></div>';
		h += '<div class="form-group"><label class="col-sm-3 control-label">' + esc(t('Bezeichnung')) + '</label><div class="col-sm-9"><input type="text" class="form-control" id="dp-opt-label" placeholder="' + esc(t('optional, z. B. Version oder Ticket')) + '"></div></div>';
		var hooks = ['hook_build', 'hook_before', 'hook_after', 'hook_finally'].filter(function (k) { return (cfg[k] || '').trim() !== ''; }).length;
		h += '<div class="form-group"><div class="col-sm-9 col-sm-offset-3"><div class="checkbox"><label><input type="checkbox" id="dp-opt-hooks" checked> ' + esc(t('Hooks ausführen')) + ' <span class="text-muted">(' + esc(hooks ? t('{n} Phasen mit Befehlen', { '{n}': hooks }) : t('keine eingetragen')) + ')</span></label></div>';
		if (S.archive && S.archive.source === 'inbox') {
			h += '<div class="checkbox"><label><input type="checkbox" id="dp-opt-inbox-delete" checked> ' + esc(t('Inbox-Datei nach erfolgreichem Deployment löschen')) + '</label></div>';
		}
		h += '</div></div></div>';
		return h;
	}

	function deployButtonHtml() {
		return '<div class="deploy-go"><button type="button" class="btn btn-primary btn-lg" id="dp-go">' + esc(t('Deployen')) + '</button> <span class="text-muted" id="dp-go-hint"></span></div>';
	}

	function bindOptions() {
		var mode = $('#dp-opt-mode', S.root), hint = $('#dp-go-hint', S.root);
		function upd() {
			var persist = (S.state.cfg.persistent || '').split('\n').filter(function (x) { return x.trim() !== ''; }).length;
			hint.textContent = mode.value === 'replace' ? t('Alles im Zielordner außer den {n} persistenten Pfaden wird durch den neuen Stand ersetzt.', { '{n}': persist }) : t('Bestehende Dateien bleiben, gleichnamige werden überschrieben.');
		}
		if (mode) { mode.addEventListener('change', upd); upd(); }
	}

	function collectDeploy() {
		var a = S.archive, d = { source: a.source };
		if (a.source === 'upload' || a.source === 'url') { d.upload_id = a.ref.upload_id; }
		if (a.source === 'inbox') { d.inbox_file = a.ref.inbox_file; var del = $('#dp-opt-inbox-delete', S.root); d.inbox_delete = del ? del.checked : false; }
		var strip = $('#dp-opt-strip', S.root);
		d.strip = (a.p && a.p.strip_candidate && strip && strip.checked) ? a.p.strip_candidate : '';
		if (a.source === 'git') { d.strip = ''; }
		d.mode = $('#dp-opt-mode', S.root).value;
		d.subdir = $('#dp-opt-subdir', S.root).value.trim();
		d.label = $('#dp-opt-label', S.root).value.trim();
		d.hooks = $('#dp-opt-hooks', S.root).checked;
		var dbsel = $('input[name="dp_db"]:checked', S.root);
		d.db_action = dbsel ? dbsel.value : 'none';
		if (d.db_action !== 'none') {
			d.db_file = $('#dp-sql-file', S.root).value;
			if (d.db_action === 'existing') { d.database_id = $('#dp-db-existing', S.root).value; }
			if (d.db_action === 'new') { d.db_name = $('#dp-db-name', S.root).value.trim(); d.db_user = $('#dp-db-user', S.root).value.trim(); d.write_config = $('#dp-db-config', S.root).checked; }
		}
		return d;
	}

	function doDeploy() {
		var d = collectDeploy();
		if (d.mode === 'replace' && !window.confirm(t('Den Zielordner web/{s} durch den neuen Stand ersetzen?', { '{s}': d.subdir }))) { return; }
		var btn = $('#dp-go', S.root);
		btn.disabled = true;
		showAlert('');
		api('deploy', d).then(function (j) {
			if (j.database) {
				showAlert(t('Neue Datenbank {n}, Benutzer {u}, Passwort {p} – jetzt notieren, es wird nicht noch einmal angezeigt.', { '{n}': j.database.name, '{u}': j.database.user, '{p}': j.database.password }), 'warning');
			}
			$('#dp-preview-panel', S.root).hidden = true;
			watchJob(j.job_id);
		}).catch(function (e) { btn.disabled = false; showAlert(e.message); });
	}

	/* ------------------------------------------------------------ jobs */

	var statusClass = { queued: 'label-default', running: 'label-primary', success: 'label-success', failed: 'label-danger', cancelled: 'label-default' };
	function statusText(s) { return { queued: t('wartet'), running: t('läuft'), success: t('erfolgreich'), failed: t('fehlgeschlagen'), cancelled: t('abgebrochen') }[s] || s; }
	function typeText(s) { return { deploy: 'Deploy', rollback: 'Rollback', fetch: 'Download', keygen: t('Schlüssel'), export: 'ZIP' }[s] || s; }

	function watchJob(id, onDone) {
		if (S.jobTimer) { clearTimeout(S.jobTimer); S.jobTimer = null; }
		switchTab('deploy');
		var panel = $('#dp-job-panel', S.root), log = $('#dp-job-log', S.root);
		panel.hidden = false;
		log.textContent = '';
		$('#dp-job-result', S.root).innerHTML = '';
		var st0 = $('#dp-job-status', S.root);
		st0.className = 'label label-default';
		st0.textContent = t('wird geladen');
		$('#dp-job-phase', S.root).textContent = '';
		$('#dp-job-progress', S.root).textContent = '';
		$('#dp-job-title', S.root).textContent = t('Job') + ' #' + id;
		S.job = { id: id, offset: 0 };
		var waited = 0;
		function tick() {
			if (!alive()) { return; }
			api('job', { job_id: id, offset: S.job.offset }).then(function (j) {
				var job = j.job;
				$('#dp-job-title', S.root).textContent = typeText(job.type) + ' #' + job.job_id + (job.label ? ' – ' + job.label : '');
				var st = $('#dp-job-status', S.root);
				st.className = 'label ' + (statusClass[job.status] || 'label-default');
				st.textContent = statusText(job.status);
				$('#dp-job-phase', S.root).textContent = job.phase ? t('Phase') + ': ' + job.phase : '';
				$('#dp-job-progress', S.root).textContent = job.progress || '';
				if (job.log) {
					var atBottom = log.scrollTop + log.clientHeight >= log.scrollHeight - 30;
					log.textContent += job.log;
					if (atBottom) { log.scrollTop = log.scrollHeight; }
				}
				S.job.offset = job.log_offset;
				if (job.status === 'queued') {
					waited++;
					$('#dp-job-progress', S.root).innerHTML = esc(t('wartet auf den Runner')) + ' … <a href="#" data-cancel-job="' + job.job_id + '">' + esc(t('abbrechen')) + '</a>' + (waited > 70 ? ' – ' + esc(t('der Runner reagiert nicht, Cronjob prüfen')) : '');
				}
				if (job.status === 'queued' || job.status === 'running') {
					S.jobTimer = setTimeout(tick, 1000);
					return;
				}
				S.jobTimer = null;
				var res = $('#dp-job-result', S.root), r = job.result || {};
				if (job.status === 'success') {
					var msg = t('Erfolgreich.');
					if (job.type === 'export' && r.file) { msg += ' <a class="btn btn-default btn-sm" href="deploy/download.php?job=' + job.job_id + '&t=' + encodeURIComponent(S.boot.token) + '">' + esc(t('ZIP herunterladen')) + ' (' + esc(human(r.size)) + ')</a>'; }
					if (r.warnings && r.warnings.length) { msg += '<ul>' + r.warnings.map(function (w) { return '<li>' + esc(w) + '</li>'; }).join('') + '</ul>'; }
					res.innerHTML = '<div class="alert alert-success">' + msg + '</div>';
				} else if (job.status === 'failed') {
					res.innerHTML = '<div class="alert alert-danger">' + esc(r.error || t('Fehlgeschlagen.')) + '</div>';
				}
				loadState();
				if (onDone) { onDone(job); }
			}).catch(function (e) {
				showAlert(e.message);
				S.jobTimer = setTimeout(tick, 3000);
			});
		}
		tick();
	}

	/* ------------------------------------------------------------ settings */

	function renderSettings() {
		var box = $('#dp-settings-form', S.root), c = S.state.cfg, f = F(box);
		if (box.getAttribute('data-dirty') === '1') { return; }
		f.profile.value = c.profile || '';
		f.persistent.value = c.persistent || '';
		['build', 'before', 'after', 'finally'].forEach(function (p) { f['hook_' + p].value = c['hook_' + p] || ''; });
		f.default_mode.value = c.default_mode;
		f.subdir.value = c.subdir;
		f.keep_releases.value = c.keep_releases;
		f.snapshot.checked = c.snapshot === 'y';
		f.rollback_after_hooks.checked = c.rollback_after_hooks === 'y';
		$('#dp-keep-hint', S.root).textContent = t('0 = Server-Standard ({n}). Das aktive Release wird nie entfernt. Releases zählen zur Quota der Website.', { '{n}': S.state.settings.keep_releases });
	}

	function settingsData() {
		var f = F($('#dp-settings-form', S.root)), d = {};
		['profile', 'persistent', 'hook_build', 'hook_before', 'hook_after', 'hook_finally', 'default_mode', 'subdir', 'keep_releases'].forEach(function (k) { d[k] = f[k].value; });
		d.snapshot = f.snapshot.checked;
		d.rollback_after_hooks = f.rollback_after_hooks.checked;
		return d;
	}

	function saveSettings(data) {
		var msg = $('#dp-settings-msg', S.root);
		return api('save_settings', data).then(function () {
			$('#dp-settings-form', S.root).setAttribute('data-dirty', '0');
			msg.innerHTML = '<span class="text-success">' + esc(t('Gespeichert.')) + '</span>';
			setTimeout(function () { msg.innerHTML = ''; }, 4000);
			return loadState();
		}).catch(function (e) { msg.innerHTML = '<span class="text-danger">' + esc(e.message) + '</span>'; throw e; });
	}

	function loadProfileDefaults(profile, apply) {
		return api('profile_defaults', { profile: profile }).then(function (j) {
			var box = $('#dp-settings-form', S.root), f = F(box), d = j.defaults;
			f.profile.value = profile;
			f.persistent.value = d.persistent;
			['build', 'before', 'after', 'finally'].forEach(function (p) { f['hook_' + p].value = d['hook_' + p]; });
			box.setAttribute('data-dirty', '1');
			var hint = '';
			if (d.docroot) { hint += t('Document-Root der Anwendung ist web/{d}.', { '{d}': d.docroot }) + ' '; }
			if (d.snippet) { hint += t('Passendes Direktiven-Schnipsel: "{s}" (Website → Domain → Direktiven-Schnipsel).', { '{s}': d.snippet.name }); }
			else if (d.preset) { hint += t('Für nginx gibt es dafür ein vorgefertigtes Schnipsel (Extension webpresets).'); }
			$('#dp-profile-hint', S.root).textContent = hint || t('Vorgaben geladen. Speichern nicht vergessen.');
			if (apply) { return saveSettings(settingsData()); }
		});
	}

	/* ------------------------------------------------------------ git */

	function renderGit() {
		var box = $('#dp-git-form', S.root), c = S.state.cfg, f = F(box);
		if (box.getAttribute('data-dirty') !== '1') {
			f.git_url.value = c.git_url;
			f.git_branch.value = c.git_branch;
			f.git_poll.checked = c.git_poll === 'y';
		}
		$('#dp-poll-min', S.root).textContent = S.state.settings.git_poll_minutes;
		var st = [];
		if (c.git_last_sha) { st.push(t('zuletzt deployter Commit') + ' ' + c.git_last_sha.substr(0, 12)); }
		if (Number(c.git_last_check)) { st.push(t('letzte Abfrage') + ' ' + fmtTime(c.git_last_check)); }
		if (c.git_check_error) { st.push(t('Fehler') + ': ' + c.git_check_error); }
		$('#dp-git-state', S.root).textContent = st.length ? st.join(' · ') : '–';
		$('#dp-git-key', S.root).textContent = c.git_public_key || t('noch kein Schlüssel');
		$('#dp-keygen', S.root).textContent = c.git_public_key ? t('Neuen Schlüssel erzeugen') : t('Schlüssel erzeugen');
		$('#dp-webhook-url', S.root).textContent = S.boot.webhook_url;
		$('#dp-webhook-secret', S.root).textContent = c.webhook_secret || t('wird beim Speichern erzeugt');
		if (S.source === 'git') { renderGitSource(); }
	}

	/* ------------------------------------------------------------ api */

	function renderApi(newToken) {
		var c = S.state.cfg, tok = newToken || '<TOKEN>';
		$('#dp-token-state', S.root).textContent = c.api_token_hint ? t('Aktives Token {h}, erstellt {c}, zuletzt benutzt {u}.', { '{h}': c.api_token_hint, '{c}': fmtTime(c.api_token_created), '{u}': Number(c.api_token_used) ? fmtTime(c.api_token_used) : t('nie') }) : t('Kein Token. Ohne Token ist die API für diese Website gesperrt.');
		$('#dp-token-create', S.root).textContent = c.api_token_hint ? t('Neues Token erzeugen (ersetzt das alte)') : t('Token erzeugen');
		$('#dp-token-revoke', S.root).hidden = !c.api_token_hint;
		var url = S.boot.api_url;
		$('#dp-api-example-cli', S.root).textContent = '# ' + t('Skript einmalig holen') + ':\ncurl -kfsSLo ispc-deploy ' + S.boot.client_url + ' && chmod +x ispc-deploy\n\n' +
			'ISPC_DEPLOY_URL=' + url + ' \\\nISPC_DEPLOY_TOKEN=' + tok + ' \\\n./ispc-deploy build.zip --label "v1.2.3"';
		$('#dp-api-example-gh', S.root).textContent = '- name: Deploy\n  env:\n    ISPC_DEPLOY_URL: ' + url + '\n    ISPC_DEPLOY_TOKEN: ${{ secrets.ISPC_DEPLOY_TOKEN }}\n  run: |\n    curl -kfsSLo ispc-deploy ' + S.boot.client_url + ' && chmod +x ispc-deploy\n    zip -qr build.zip . -x ".git/*" "node_modules/*"\n    ./ispc-deploy build.zip --label "${GITHUB_REF_NAME}@${GITHUB_SHA::8}"';
		$('#dp-api-example-curl', S.root).textContent = '# 1. Upload anmelden\ncurl -k -H "Authorization: Bearer ' + tok + '" -d "filename=build.zip&size=$(stat -c%s build.zip)" "' + url + '?action=upload_start"\n' +
			'# 2. Teile senden (index 0..chunks-1, Größe = chunk_size)\ncurl -k -H "Authorization: Bearer ' + tok + '" --data-binary @teil0 "' + url + '?action=upload_chunk&upload_id=ID&index=0"\n' +
			'# 3. abschließen und deployen\ncurl -k -H "Authorization: Bearer ' + tok + '" -d "upload_id=ID" "' + url + '?action=upload_finish"\ncurl -k -H "Authorization: Bearer ' + tok + '" -d "upload_id=ID&label=v1" "' + url + '?action=deploy"\n' +
			'# 4. Status mit Log (wartet bis 50 s auf Änderungen)\ncurl -k -H "Authorization: Bearer ' + tok + '" "' + url + '?action=job&job_id=JOB&wait=1"';
	}

	/* ------------------------------------------------------------ history */

	function renderHistory() {
		var rel = S.state.releases, jobs = S.state.jobs, tb = $('#dp-releases tbody', S.root);
		$('#dp-release-count', S.root).textContent = rel.length || '';
		tb.innerHTML = rel.length ? rel.map(function (r) {
			var act = Number(r.active) === 1;
			var btns = '';
			if (!act && r.mode !== 'merge') { btns += '<button type="button" class="btn btn-default btn-xs" data-rollback="' + r.release_id + '">' + esc(t('Zurückrollen')) + '</button> '; }
			btns += '<button type="button" class="btn btn-default btn-xs" data-export="' + r.release_id + '">ZIP</button> ';
			if (Number(r.job_id)) { btns += '<button type="button" class="btn btn-link btn-xs" data-show-job="' + r.job_id + '">Log</button>'; }
			return '<tr' + (act ? ' class="success"' : '') + '><td><code>' + esc(r.name) + '</code>' + (act ? ' <span class="label label-success">' + esc(t('aktiv')) + '</span>' : '') +
				(r.mode === 'merge' ? ' <span class="label label-default">' + esc(t('zusammengeführt')) + '</span>' : '') + (r.target_subdir ? ' <small>web/' + esc(r.target_subdir) + '</small>' : '') + '</td>' +
				'<td>' + esc(sourceLabel(r.source)) + '</td><td>' + esc(r.label) + (r.git_sha ? ' <code>' + esc(r.git_sha.substr(0, 8)) + '</code>' : '') + '</td>' +
				'<td>' + esc(r.files) + ' / ' + esc(human(r.bytes)) + '</td><td>' + esc(fmtTime(r.created)) + '</td><td class="text-right">' + btns + '</td></tr>';
		}).join('') : '<tr><td colspan="6" class="text-muted">' + esc(t('Noch keine Releases.')) + '</td></tr>';
		var jb = $('#dp-jobs tbody', S.root);
		jb.innerHTML = jobs.length ? jobs.map(function (j) {
			return '<tr><td>' + esc(j.job_id) + '</td><td>' + esc(typeText(j.type)) + (j.source ? ' <small class="text-muted">' + esc(sourceLabel(j.source)) + '</small>' : '') + '</td><td>' + esc(j.trigger_type) + ' <small class="text-muted">' + esc(j.created_by) + '</small></td>' +
				'<td>' + esc(j.label) + '</td><td><span class="label ' + (statusClass[j.status] || '') + '">' + esc(statusText(j.status)) + '</span>' + (j.status === 'failed' && j.phase ? ' <small class="text-muted">' + esc(j.phase) + '</small>' : '') + '</td>' +
				'<td>' + esc(fmtTime(j.started || j.created)) + '</td><td>' + esc(dur(j.started, j.finished)) + '</td><td><button type="button" class="btn btn-link btn-xs" data-show-job="' + j.job_id + '">Log</button></td></tr>';
		}).join('') : '<tr><td colspan="8" class="text-muted">' + esc(t('Noch keine Jobs.')) + '</td></tr>';
	}

	/* ------------------------------------------------------------ events */

	function bind() {
		var root = S.root;
		root.addEventListener('click', function (e) {
			var a = e.target.closest('[data-dtab]');
			if (a) { e.preventDefault(); switchTab(a.getAttribute('data-dtab')); return; }
			var g = e.target.closest('[data-goto-tab]');
			if (g) { e.preventDefault(); switchTab(g.getAttribute('data-goto-tab')); return; }
			if (e.target.closest('[data-dismiss-alert]')) { e.preventDefault(); showAlert(''); return; }
			var c = e.target.closest('[data-cancel-job]');
			if (c) { e.preventDefault(); api('cancel', { job_id: c.getAttribute('data-cancel-job') }).catch(function (x) { showAlert(x.message); }); return; }
			var ap = e.target.closest('[data-apply-profile]');
			if (ap) {
				ap.disabled = true;
				loadProfileDefaults(ap.getAttribute('data-apply-profile'), true).then(function () { renderDetect(); showAlert(t('Profil übernommen: persistente Pfade und Hooks wurden gesetzt (Reiter Einstellungen).'), 'success'); }).catch(function (x) { ap.disabled = false; showAlert(x.message); });
				return;
			}
			var rb = e.target.closest('[data-rollback]');
			if (rb) {
				var r = S.state.releases.filter(function (x) { return String(x.release_id) === rb.getAttribute('data-rollback'); })[0];
				if (!window.confirm(t('Den web-Ordner auf den Stand {n} zurücksetzen?', { '{n}': r ? (r.label || r.name) : '' }))) { return; }
				api('rollback', { release_id: rb.getAttribute('data-rollback'), after_hooks: S.state.cfg.rollback_after_hooks === 'y' }).then(function (j) { watchJob(j.job_id); }).catch(function (x) { showAlert(x.message); });
				return;
			}
			var ex = e.target.closest('[data-export]');
			if (ex) { api('export', { release_id: ex.getAttribute('data-export') }).then(function (j) { watchJob(j.job_id); }).catch(function (x) { showAlert(x.message); }); return; }
			var sj = e.target.closest('[data-show-job]');
			if (sj) { watchJob(Number(sj.getAttribute('data-show-job'))); return; }
		});
		$$('input[name="dp_source"]', root).forEach(function (r) { r.addEventListener('change', function () { if (r.checked) { switchSource(r.value); } }); });
		var drop = $('#dp-drop', root), file = $('#dp-file', root);
		drop.addEventListener('click', function () { file.click(); });
		drop.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); file.click(); } });
		file.addEventListener('change', function () { if (file.files[0]) { startUpload(file.files[0]); } file.value = ''; });
		['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('over'); }); });
		['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('over'); }); });
		drop.addEventListener('drop', function (e) { if (e.dataTransfer.files[0]) { startUpload(e.dataTransfer.files[0]); } });
		$('#dp-upload-cancel', root).addEventListener('click', function () { if (S.uploading) { S.uploading.cancel = true; if (S.uploading.controller) { S.uploading.controller.abort(); } } });
		$('#dp-url-go', root).addEventListener('click', startFetch);
		$('#dp-url', root).addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); startFetch(); } });
		$('#dp-inbox-refresh', root).addEventListener('click', refreshInbox);
		$('#dp-inbox-go', root).addEventListener('click', function () { var v = $('#dp-inbox', root).value; if (v) { preview({ inbox_file: v }, 'inbox'); } });
		root.addEventListener('click', function (e) { if (e.target.id === 'dp-go') { doDeploy(); } });

		var sbox = $('#dp-settings-form', root), sf = F(sbox);
		sbox.addEventListener('input', function () { sbox.setAttribute('data-dirty', '1'); });
		sbox.addEventListener('change', function () { sbox.setAttribute('data-dirty', '1'); });
		// Enter in a text field would submit ISPConfig's pageForm and reload the page
		root.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); } });
		$('#dp-settings-save', root).addEventListener('click', function () { saveSettings(settingsData()).catch(function () { }); });
		$('#dp-profile-load', root).addEventListener('click', function () {
			var p = sf.profile.value;
			if (!p) { return; }
			if ((sf.persistent.value.trim() !== 'error\nstats' && sf.persistent.value.trim() !== '') || sf.hook_after.value.trim() !== '') {
				if (!window.confirm(t('Persistente Pfade und Hooks durch die Vorgaben des Profils ersetzen?'))) { return; }
			}
			loadProfileDefaults(p, false).catch(function (x) { showAlert(x.message); });
		});

		var gbox = $('#dp-git-form', root), gf = F(gbox);
		gbox.addEventListener('input', function () { gbox.setAttribute('data-dirty', '1'); });
		gbox.addEventListener('change', function () { gbox.setAttribute('data-dirty', '1'); });
		$('#dp-git-save', root).addEventListener('click', function () {
			var msg = $('#dp-git-msg', root);
			api('save_git', { git_url: gf.git_url.value.trim(), git_branch: gf.git_branch.value.trim(), git_poll: gf.git_poll.checked }).then(function () {
				gbox.setAttribute('data-dirty', '0');
				msg.innerHTML = '<span class="text-success">' + esc(t('Gespeichert.')) + '</span>';
				loadState();
			}).catch(function (x) { msg.innerHTML = '<span class="text-danger">' + esc(x.message) + '</span>'; });
		});
		$('#dp-git-deploy', root).addEventListener('click', function () {
			if (gbox.getAttribute('data-dirty') === '1') { showAlert(t('Erst speichern.')); return; }
			var d = { source: 'git', mode: S.state.cfg.default_mode, subdir: S.state.cfg.subdir, hooks: true };
			api('deploy', d).then(function (j) { watchJob(j.job_id); }).catch(function (x) { showAlert(x.message); });
		});
		$('#dp-keygen', root).addEventListener('click', function () {
			if (S.state.cfg.git_public_key && !window.confirm(t('Einen neuen Schlüssel erzeugen? Der alte funktioniert dann nicht mehr.'))) { return; }
			api('keygen').then(function (j) { watchJob(j.job_id, function () { switchTab('git'); }); }).catch(function (x) { showAlert(x.message); });
		});
		$('#dp-webhook-regen', root).addEventListener('click', function () {
			if (!window.confirm(t('Neues Secret erzeugen? Der Webhook muss danach angepasst werden.'))) { return; }
			api('webhook_regen').then(loadState).catch(function (x) { showAlert(x.message); });
		});
		$('#dp-token-create', root).addEventListener('click', function () {
			if (S.state.cfg.api_token_hint && !window.confirm(t('Das bisherige Token wird ungültig. Fortfahren?'))) { return; }
			api('token_create').then(function (j) {
				var box = $('#dp-token-new', root);
				box.hidden = false;
				box.innerHTML = esc(t('Neues Token (wird nur jetzt angezeigt):')) + '<br><code class="deploy-token">' + esc(j.token) + '</code>';
				return loadState().then(function () { renderApi(j.token); });
			}).catch(function (x) { showAlert(x.message); });
		});
		$('#dp-token-revoke', root).addEventListener('click', function () {
			if (!window.confirm(t('Token widerrufen? CI-Pipelines mit diesem Token funktionieren dann nicht mehr.'))) { return; }
			api('token_revoke').then(function () { $('#dp-token-new', root).hidden = true; return loadState(); }).catch(function (x) { showAlert(x.message); });
		});
	}

	window.DeployUI = {
		__v: 1,
		init: function (boot) {
			if (S && S.jobTimer) { clearTimeout(S.jobTimer); }
			S = { boot: boot, root: document.getElementById('deploy-root'), state: null, source: 'upload', archive: null, uploading: null, jobTimer: null };
			bind();
			loadState();
		}
	};
})();
