/*
 * ISPConfig extension "container" - status tabs of a Docker Compose deployment
 * (Container, Statistik, Backup, Log, Docker-Compose).
 * Loaded by the tab templates; polls container_deployment_action.php.
 */
(function($) {
	'use strict';

	if (!document.getElementById('ctr-deploy-css')) {
		$('<style id="ctr-deploy-css">' +
			'#ctr-deploy .ctr-bar{display:flex;align-items:center;gap:10px;margin:2px 0 12px}' +
			'#ctr-deploy .ctr-k{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.04em;opacity:.65}' +
			'#ctr-deploy .ctr-bar .ctr-k{display:inline}' +
			'#ctr-deploy .ctr-state{font-size:13px;padding:4px 10px}' +
			'#ctr-deploy .ctr-actions .btn{margin:0 4px 6px 0}' +
			'#ctr-deploy .ctr-table td,#ctr-deploy .ctr-table th{vertical-align:middle;white-space:normal!important;overflow:visible!important;text-overflow:clip!important;max-width:none!important}' +
			'#ctr-deploy .ctr-table code{white-space:nowrap}' +
			'#ctr-deploy .ctr-num{font-variant-numeric:tabular-nums;text-align:right;white-space:nowrap}' +
			'#ctr-deploy .ctr-meter{height:4px;background:rgba(127,127,127,.25);border-radius:2px;margin-top:3px;width:120px}' +
			'#ctr-deploy .ctr-meter>span{display:block;height:4px;border-radius:2px;background:#5cb85c}' +
			'#ctr-deploy .ctr-cards{display:flex;flex-wrap:wrap;gap:16px;margin-bottom:6px}' +
			'#ctr-deploy .ctr-card{flex:1 1 320px;border:1px solid rgba(127,127,127,.25);border-radius:4px;padding:10px 12px}' +
			'#ctr-deploy .ctr-big{display:block;font-size:22px;font-variant-numeric:tabular-nums;margin:2px 0 6px}' +
			'#ctr-deploy .ctr-chart svg{display:block;width:100%;height:70px}' +
			'#ctr-deploy .ctr-chart .ctr-axis{font-size:10px;opacity:.6}' +
			'#ctr-deploy pre{white-space:pre-wrap;word-break:break-word}' +
			'#ctr-deploy pre.ctr-log{max-height:65vh;overflow:auto;font-size:12px;line-height:1.45}' +
			'#ctr-deploy details summary{cursor:pointer;margin:10px 0}' +
			'#ctr-deploy .ctr-proxy{margin:4px 0 0}' +
		'</style>').appendTo('head');
	}

	var $box = $('#ctr-deploy');
	if (!$box.length) return;
	var id = $box.data('id'), tab = $box.data('tab');
	var L = $box.data('lng') || {};
	var status = $box.data('status') || {};
	var lastLog = null;

	function t(k, fallback) { return L[k] !== undefined ? L[k] : (fallback !== undefined ? fallback : k); }
	function esc(s) { return String(s === undefined || s === null ? '' : s).replace(/[&<>"']/g, function(c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
	function bytes(b) { b = +b || 0; var u = ['B','KiB','MiB','GiB','TiB'], i = 0; while (b >= 1024 && i < u.length - 1) { b /= 1024; i++; } return b.toFixed(i ? 1 : 0).replace('.', ',') + ' ' + u[i]; }
	function z(n) { return (n < 10 ? '0' : '') + n; }
	function dt(ts) { if (!ts) return '–'; var d = new Date(ts * 1000); return z(d.getDate()) + '.' + z(d.getMonth() + 1) + '.' + d.getFullYear() + ' ' + z(d.getHours()) + ':' + z(d.getMinutes()) + ':' + z(d.getSeconds()); }
	function iso(s) { if (!s || s.indexOf('0001') === 0) return '–'; var d = new Date(s); return isNaN(d) ? '–' : z(d.getDate()) + '.' + z(d.getMonth() + 1) + '. ' + z(d.getHours()) + ':' + z(d.getMinutes()); }
	var stateClass = { running: 'success', partial: 'warning', pending: 'warning', pulling: 'warning', restarting: 'warning', created: 'warning',
		stopped: 'default', exited: 'default', disabled: 'default', paused: 'default', error: 'danger', missing: 'danger', dead: 'danger' };
	function label(state) { return '<span class="label label-' + (stateClass[state] || 'default') + '">' + esc(t('state_' + state + '_txt', state)) + '</span>'; }

	function msg(ok, text) {
		if (!text) return;
		$('#ctr-msg').removeClass('alert-success alert-danger').addClass(ok ? 'alert-success' : 'alert-danger').text(text).show();
	}
	function setToken(r) { if (r && r.csrf_id) { $box.data('csrf-id', r.csrf_id); $box.data('csrf-key', r.csrf_key); } }

	function chart(el, hist, idx, fmt) {
		var $el = $(el);
		if (!$el.length) return;
		if (!hist || hist.length < 2) { $el.html('<span class="text-muted">' + esc(t('js_chart_empty', '')) + '</span>'); return; }
		var W = 300, H = 60, max = 0, i;
		for (i = 0; i < hist.length; i++) max = Math.max(max, +hist[i][idx] || 0);
		if (max <= 0) max = 1;
		var t0 = hist[0][0], t1 = hist[hist.length - 1][0], span = Math.max(1, t1 - t0), pts = [];
		for (i = 0; i < hist.length; i++) pts.push(((hist[i][0] - t0) / span * W).toFixed(1) + ',' + (H - (+hist[i][idx] || 0) / max * (H - 4)).toFixed(1));
		$el.html('<svg viewBox="0 0 ' + W + ' ' + (H + 10) + '" preserveAspectRatio="none" role="img">' +
			'<polygon points="0,' + H + ' ' + pts.join(' ') + ' ' + W + ',' + H + '" fill="#5bc0de" fill-opacity=".18"></polygon>' +
			'<polyline points="' + pts.join(' ') + '" fill="none" stroke="#31b0d5" stroke-width="1.5" vector-effect="non-scaling-stroke"></polyline>' +
			'<line x1="0" y1="' + H + '" x2="' + W + '" y2="' + H + '" stroke="currentColor" stroke-opacity=".2" vector-effect="non-scaling-stroke"></line>' +
			'</svg><span class="ctr-axis">max ' + esc(fmt(max)) + ' · ' + esc(dt(t0)) + ' – ' + esc(dt(t1)) + '</span>');
	}

	function render(s) {
		status = s;
		$('#ctr-state').attr('class', 'label label-' + (stateClass[s.state] || 'default') + ' ctr-state').text(t('state_' + s.state + '_txt', s.state));
		if (s.updated) $('#ctr-updated').text(t('updated_txt', '') + ' ' + dt(s.updated));
		if (s.last_error) { $('#ctr-error').show().find('pre').text(s.last_error); } else { $('#ctr-error').hide(); }
		$('#ctr-pending').toggle(!!(s.changes_pending || s.actions_pending));
		var svc = s.services || [], html = '', i;

		if (tab === 'container') {
			for (i = 0; i < svc.length; i++) {
				var c = svc[i], info = c.health ? ' <span class="label label-info">' + esc(c.health) + '</span>' : '';
				if (c.oom) info += ' <span class="text-danger">OOM</span>';
				else if (c.state === 'exited') info += ' <small class="text-muted">exit ' + esc(c.exit_code) + '</small>';
				html += '<tr><td><strong>' + esc(c.service) + '</strong><br><small class="text-muted">' + esc(c.container) + '</small></td>' +
					'<td><code>' + esc(c.image) + '</code></td><td>' + label(c.state) + info + '</td>' +
					'<td>' + (c.ports && c.ports.length ? c.ports.map(function(p) { return '<code>' + esc(p) + '</code>'; }).join('<br>') : '–') + '</td>' +
					'<td class="ctr-num">' + esc(iso(c.started)) + '</td>' +
					'<td class="text-right"><button type="button" class="btn btn-default btn-sm" data-ctr-op="restart" data-ctr-service="' + esc(c.service) + '" title="' + esc(t('btn_restart_txt')) + '"><i class="fa fa-repeat"></i></button></td></tr>';
			}
			$('#ctr-services').html(html || '<tr><td colspan="6" class="text-muted">' + esc(t('js_no_services', '')) + '</td></tr>');
		}

		if (tab === 'statistics') {
			var cpu = 0, mem = 0;
			for (i = 0; i < svc.length; i++) {
				var x = svc[i], pct = x.mem_limit > 0 ? Math.min(100, Math.round(x.mem / x.mem_limit * 100)) : 0;
				cpu += +x.cpu || 0; mem += +x.mem || 0;
				html += '<tr><td><strong>' + esc(x.service) + '</strong> ' + label(x.state) + '</td>' +
					'<td class="ctr-num">' + (+x.cpu || 0).toFixed(2).replace('.', ',') + ' %</td>' +
					'<td><span class="ctr-num">' + esc(bytes(x.mem)) + ' / ' + esc(bytes(x.mem_limit)) + '</span><div class="ctr-meter"><span style="width:' + pct + '%"></span></div></td>' +
					'<td class="ctr-num">' + esc(bytes(x.net_rx)) + ' / ' + esc(bytes(x.net_tx)) + '</td>' +
					'<td class="ctr-num">' + esc(bytes(x.blk_read)) + ' / ' + esc(bytes(x.blk_write)) + '</td>' +
					'<td class="ctr-num">' + esc(x.pids || 0) + '</td></tr>';
			}
			$('#ctr-stats').html(html || '<tr><td colspan="6" class="text-muted">' + esc(t('js_no_services', '')) + '</td></tr>');
			$('#ctr-cpu-total').text(cpu.toFixed(2).replace('.', ',') + ' %');
			$('#ctr-mem-total').text(bytes(mem));
			chart('#ctr-chart-cpu', s.history, 1, function(v) { return v.toFixed(1).replace('.', ',') + ' %'; });
			chart('#ctr-chart-mem', s.history, 2, bytes);
		}

		if (tab === 'backup') {
			var b = s.backups || [];
			for (i = 0; i < b.length; i++) {
				html += '<tr><td class="ctr-num" style="text-align:left">' + esc(dt(b[i].mtime)) + '</td><td><code>' + esc(b[i].file) + '</code></td><td class="ctr-num">' + esc(bytes(b[i].size)) + '</td>' +
					'<td class="text-right"><button type="button" class="btn btn-default btn-sm" data-ctr-op="restore" data-ctr-file="' + esc(b[i].file) + '" data-ctr-confirm="' + esc(t('confirm_restore_txt')) + '"><i class="fa fa-undo"></i> ' + esc(t('btn_restore_txt')) + '</button> ' +
					'<button type="button" class="btn btn-default btn-sm formbutton-danger" data-ctr-op="backup_delete" data-ctr-file="' + esc(b[i].file) + '" data-ctr-confirm="' + esc(t('confirm_backup_delete_txt')) + '"><i class="fa fa-trash"></i></button></td></tr>';
			}
			$('#ctr-backups').html(html || '<tr><td colspan="4" class="text-muted">' + esc(t('js_no_backups', '')) + '</td></tr>');
		}

		if (tab === 'log' && s.log_tail !== undefined && s.log_tail !== lastLog) {
			var pre = document.getElementById('ctr-log');
			if (pre && s.log_tail) {
				var atBottom = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 20;
				pre.textContent = s.log_tail;
				if (atBottom || lastLog === null) pre.scrollTop = pre.scrollHeight;
			}
			lastLog = s.log_tail;
			$('#ctr-log-updated').text(s.log_updated ? dt(s.log_updated) : '–');
		}
	}

	function poll() {
		var $cur = $('#ctr-deploy');
		if (!$cur.length || $cur.data('id') != id || $cur.data('tab') != tab) return;
		$.getJSON('container/container_deployment_action.php', { id: id, status: 1, log: tab === 'log' ? 1 : 0, _: Date.now() }, function(r) {
			setToken(r);
			if (r && r.ok) render(r.status);
		}).always(function() { setTimeout(poll, tab === 'log' ? 8000 : 10000); });
	}

	function post(op, extra, done) {
		var data = $.extend({ id: id, op: op, _csrf_id: $box.data('csrf-id'), _csrf_key: $box.data('csrf-key') }, extra || {});
		$.post('container/container_deployment_action.php', data, function(r) {
			setToken(r);
			if (done) done(r);
		}, 'json').fail(function() { msg(false, 'Request failed'); });
	}

	$box.on('click', '[data-ctr-op]', function() {
		var $b = $(this), op = $b.data('ctr-op'), c = $b.data('ctr-confirm'), extra = {};
		if (c && !window.confirm(c)) return;
		if ($b.data('ctr-service')) extra.service = $b.data('ctr-service');
		if ($b.data('ctr-file')) extra.file = $b.data('ctr-file');
		$b.prop('disabled', true);
		post(op, extra, function(r) {
			$b.prop('disabled', false);
			msg(r && r.ok, r ? r.msg : 'Error');
			$('#ctr-pending').show();
		});
	});

	render(status);
	if (tab === 'log') post('logs');
	if (tab === 'backup') post('backups');
	if (tab !== 'compose') setTimeout(poll, tab === 'log' ? 2500 : 4000);
})(jQuery);
