/* ISPConfig-Extension "dbversions" – Formular Sites → Datenbanken */
(function($) {
	'use strict';
	var F = window.dbvForm;
	if(!F || !$('#dbv-advanced-wrap').length) return;
	var L = F.lang || {};
	var t = function(k) { return L[k] || k; };
	var esc = function(s) { return $('<div/>').text(s == null ? '' : String(s)).html(); };
	var csrf = null;
	var timer = null;

	function typeSelect() { return $('#type').length ? $('#type') : $('#type_disabled'); }
	function currentType() { return $('#type').length ? $('#type').val() : ($('#type_hidden').val() || ''); }
	function isContainer(type) { return !!(F.directives && F.directives[type]); }

	// --- Erweiterte Einstellungen: Core-Felder (Quota, Zeichensatz, Fremdzugriff) einsortieren
	function group(sel) { var el = $(sel); return el.length ? el.first().closest('.form-group') : $(); }
	var core = $('#dbv-advanced-core');
	[group('#quota'), group('#database_charset').add(group('#database_charset_disabled')), group('input[name="remote_access"]'), group('#remote_ips')].forEach(function(g) {
		if(g.length) core.append(g);
	});
	$('#dbv-advanced-toggle').on('click', function(e) {
		e.preventDefault();
		$('#dbv-advanced').slideToggle(150);
	});
	if($.trim($('#dbv_settings').val()) !== '' || $('#pageForm .alert-danger, #errorMsg').length) $('#dbv-advanced').show();

	// --- Verfügbare Direktiven
	function renderDirectives(type) {
		var ul = $('#dbv-directives').empty();
		var d = F.directives[type];
		if(!d) return;
		d.directives.forEach(function(x) {
			var li = $('<li/>').attr('title', x[1]).append($('<code/>').text('--' + x[0])).append(' ').append($('<span/>').text('(z.B. ' + x[1] + ')'));
			li.on('click', function() { insertDirective(x[1]); });
			ul.append(li);
		});
	}
	function insertDirective(line) {
		var ta = $('#dbv_settings');
		var name = line.replace(/=.*$/, '');
		var lines = ta.val().split(/\r?\n/);
		for(var i = 0; i < lines.length; i++) if(lines[i].replace(/\s*=.*$/, '').trim() === name) { ta.focus(); return; }
		var v = ta.val().replace(/\s+$/, '');
		ta.val((v ? v + '\n' : '') + line + '\n').focus();
	}

	// --- Sichtbarkeit je Version
	function applyType() {
		var type = currentType();
		var c = isContainer(type);
		$('.dbv-container-only').toggle(c);
		$('#dbv-status-wrap').toggle(c && F.id > 0 && F.container);
		var pg = c && F.directives[type].engine === 'pgsql';
		var cs = group('#database_charset').add(group('#database_charset_disabled'));
		cs.toggle(!pg);
		if(c) renderDirectives(type);
		// Versionen ohne brauchbares TLS: "SSL erzwingen" ausblenden
		var tls = !c || F.directives[type].tls;
		if(!tls) $('#dbv_ssl_enforce').prop('checked', false);
		group('#dbv_ssl_enforce').toggle(tls);
		// Versionen ohne Hersteller-Support: Warnung
		var w = $('#dbv-eol-warning');
		if(c && F.directives[type].eol) w.text(t('dbv_eol_warning_txt')).show(); else w.hide();
	}

	// --- Serverwechsel (Admin, neue Datenbank): Container-Versionen des Servers anbieten
	function rebuildForServer() {
		if(F.id > 0 || !$('#type').length) return;
		var sid = $('#server_id').val();
		var allowed = (F.by_server && F.by_server[sid]) || [];
		var sel = $('#type');
		var cur = sel.val();
		sel.find('optgroup').each(function(i) { if(i > 0) $(this).remove(); });
		var groups = {};
		Object.keys(F.directives).forEach(function(k) {
			if(allowed.indexOf(k) < 0) return;
			var e = F.directives[k].engine;
			if(!groups[e]) groups[e] = $('<optgroup/>').attr('label', e === 'mysql' ? 'MySQL' : (e === 'mariadb' ? 'MariaDB' : 'PostgreSQL'));
			groups[e].append($('<option/>').val(k).text(F.directives[k].label));
		});
		['mysql', 'mariadb', 'pgsql'].forEach(function(e) { if(groups[e]) sel.append(groups[e]); });
		if(!sel.find('option[value="' + cur + '"]').length) sel.val('mysql');
		sel.trigger('change');
	}

	typeSelect().on('change', applyType);
	$('#server_id').on('change', rebuildForServer);
	applyType();

	// --- Status, Aktionen, Backups (nur bestehende Container-Datenbanken)
	function fmtBytes(b) {
		b = Number(b) || 0;
		if(b < 1024) return b + ' B';
		var u = ['KB', 'MB', 'GB', 'TB']; var i = -1;
		do { b /= 1024; i++; } while(b >= 1024 && i < u.length - 1);
		return b.toFixed(b < 10 ? 1 : 0) + ' ' + u[i];
	}
	function fmtTime(ts) {
		if(!ts) return '–';
		var d = new Date(ts * 1000);
		var p = function(n) { return (n < 10 ? '0' : '') + n; };
		return p(d.getDate()) + '.' + p(d.getMonth() + 1) + '.' + d.getFullYear() + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
	}
	function badge(text, cls) { return '<span class="dbv-badge ' + cls + '">' + esc(text) + '</span>'; }

	function render(s) {
		var st = s.status || {};
		var h = '';
		var state = st.state || 'missing';
		var stateCls = state === 'running' ? 'dbv-ok' : (state === 'inactive' ? '' : (state === 'missing' || state === 'created' || state === 'restarting' ? 'dbv-warn' : 'dbv-bad'));
		var health = st.health ? badge(t('dbv_health_' + st.health), st.health === 'healthy' ? 'dbv-ok' : (st.health === 'starting' ? 'dbv-warn' : 'dbv-bad')) : '';
		h += '<table class="dbv-status-table">';
		h += '<tr><td>' + esc(t('dbv_status_txt')) + '</td><td>' + badge(t('dbv_state_' + state), stateCls) + ' ' + health + (st.quota_exceeded === 'y' ? ' ' + badge(t('dbv_quota_exceeded_txt'), 'dbv-bad') : '') + '</td></tr>';
		h += '<tr><td>' + esc(t('dbv_connection_txt')) + '</td><td>' + esc(t('dbv_host_txt')) + ' <code>' + esc(s.conn.host) + '</code> &nbsp; ' + esc(t('dbv_port_txt')) + ' <code>' + esc(s.conn.port) + '</code>';
		if(s.conn.remote) h += '<br/>' + esc(t('dbv_remote_note_txt')) + ' <code>' + esc(s.conn.remote) + ':' + esc(s.conn.port) + '</code>';
		if(s.conn.ssl) h += '<br/><small>' + esc(t('dbv_ssl_note_txt')) + '</small>';
		h += '</td></tr>';
		h += '<tr><td>' + esc(t('dbv_running_version_txt')) + '</td><td>' + esc(s.label) + (st.version_full ? ' (' + esc(st.version_full) + ')' : '') + '</td></tr>';
		h += '<tr><td>' + esc(t('dbv_size_txt')) + '</td><td>' + fmtBytes(st.size_bytes) + (s.quota_mb > 0 ? ' / ' + s.quota_mb + ' MB' : '') + '</td></tr>';
		h += '<tr><td>' + esc(t('dbv_memory_usage_txt')) + ' / ' + esc(t('dbv_cpu_txt')) + '</td><td>' + fmtBytes(st.mem_bytes) + (st.mem_limit > 0 ? ' / ' + fmtBytes(st.mem_limit) : '') + ' &nbsp; ' + esc(st.cpu_percent || 0) + ' %</td></tr>';
		h += '</table>';
		if(st.pending) h += '<div class="alert alert-info dbv-msg">' + esc(t('dbv_pending_txt')) + '</div>';
		if(st.last_error) h += '<div class="alert alert-danger dbv-msg"><strong>' + esc(t('dbv_last_error_txt')) + ':</strong><pre style="white-space:pre-wrap;margin:6px 0 0;background:none;border:0;padding:0">' + esc(st.last_error) + '</pre></div>';
		if(st.action_msg && st.action_time && (Date.now() / 1000 - st.action_time) < 3600) h += '<div class="alert alert-success dbv-msg">' + esc(fmtTime(st.action_time)) + ': ' + esc(st.action_msg) + '</div>';
		h += '<div class="dbv-buttons">';
		if(s.can_edit) {
			h += '<button type="button" class="btn btn-default formbutton-default" data-dbv-action="restart" data-confirm="' + esc(t('dbv_confirm_restart_txt')) + '">' + esc(t('dbv_restart_txt')) + '</button>';
			h += '<button type="button" class="btn btn-default formbutton-default" data-dbv-action="update" data-confirm="' + esc(t('dbv_confirm_update_txt')) + '">' + esc(t('dbv_update_now_txt')) + '</button>';
		}
		if(s.adminer) h += '<a class="btn btn-default formbutton-default" href="' + esc(s.adminer) + '" target="dbv_adminer">' + esc(t('dbv_adminer_txt')) + '</a>';
		h += '<button type="button" class="btn btn-default formbutton-default" id="dbv-log-toggle">' + esc(t('dbv_show_log_txt')) + '</button>';
		h += '</div>';
		h += '<pre class="dbv-log" id="dbv-log" style="display:' + ($('#dbv-log').is(':visible') ? 'block' : 'none') + '">' + esc(st.log_tail || '') + '</pre>';

		h += '<h4 style="margin-top:20px">' + esc(t('dbv_backups_txt')) + '</h4>';
		if(s.can_edit) h += '<div class="dbv-buttons"><button type="button" class="btn btn-default formbutton-success" data-dbv-action="backup">' + esc(t('dbv_backup_now_txt')) + '</button></div>';
		if(!s.backups.length) {
			h += '<p>' + esc(t('dbv_no_backups_txt')) + '</p>';
		} else {
			h += '<table class="dbv-backups"><tr><th>Datum</th><th>Art</th><th>Version</th><th>Größe</th><th></th></tr>';
			s.backups.forEach(function(b) {
				h += '<tr><td>' + esc(fmtTime(b.created)) + '</td><td>' + esc(t('dbv_backup_kind_' + b.kind)) + '</td><td>' + esc(b.version) + '</td><td>' + fmtBytes(b.size) + '</td><td>';
				if(s.can_edit) {
					h += '<button type="button" class="btn btn-default btn-xs" data-dbv-action="restore" data-backup="' + b.id + '" data-confirm="' + esc(t('dbv_confirm_restore_txt')) + '">' + esc(t('dbv_restore_txt')) + '</button> ';
					h += '<button type="button" class="btn btn-default btn-xs" data-dbv-action="bexport" data-backup="' + b.id + '">' + esc(t('dbv_export_txt')) + '</button> ';
					h += '<button type="button" class="btn btn-default btn-xs" data-dbv-action="bdelete" data-backup="' + b.id + '" data-confirm="' + esc(t('dbv_confirm_delete_txt')) + '">' + esc(t('dbv_delete_txt')) + '</button>';
				}
				h += '</td></tr>';
			});
			h += '</table>';
		}
		$('#dbv-status').html(h);
	}

	function load() {
		if(!document.getElementById('dbv-status')) { if(timer) clearInterval(timer); return; }
		$.getJSON('dbversions/database_status.php', { id: F.id, _: Date.now() }, function(s) {
			if(!s || !s.ok) return;
			csrf = s.csrf;
			render(s);
		});
	}

	$('#dbv-status').on('click', '#dbv-log-toggle', function() { $('#dbv-log').toggle(); });
	$('#dbv-status').on('click', '[data-dbv-action]', function() {
		var b = $(this);
		if(b.data('confirm') && !window.confirm(b.data('confirm'))) return;
		if(!csrf) return;
		b.prop('disabled', true);
		$.post('dbversions/database_action.php', { id: F.id, action: b.data('dbv-action'), backup_id: b.data('backup') || 0, _csrf_id: csrf.id, _csrf_key: csrf.key }, function(r) {
			if(r && r.csrf) csrf = r.csrf;
			if(r && r.msg) window.alert(r.msg);
			load();
		}, 'json').fail(function() { b.prop('disabled', false); window.alert('Fehler beim Senden.'); });
	});

	if(F.id > 0 && F.container) {
		$('#dbv-status-wrap').show();
		load();
		timer = setInterval(load, 15000);
	}
})(jQuery);
