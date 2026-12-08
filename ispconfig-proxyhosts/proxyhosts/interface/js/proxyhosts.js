/*
 * ISPConfig extension "proxyhosts" - panel script (js/js.d, loaded once with the panel)
 *
 *  - proxy host list with live status
 *  - short form of a proxy host (domains as chips, target test, locations, access)
 *  - tab "Reverse Proxy" of normal websites
 *  - badge "Proxy" in the website list
 *
 * All texts come from the language file of the extension (config.lang). Values from the server are
 * inserted with .text() / .val() only.
 */
(function($) {
	'use strict';
	if(!$ || window.ProxyHosts) return;

	var AJAX = 'proxyhosts/ajax.php';

	function readConfig(id) {
		var el = document.getElementById(id);
		if(!el) return null;
		try { return JSON.parse(el.textContent || el.innerText || '{}'); } catch(e) { return null; }
	}

	function L(cfg, key, p) {
		var t = (cfg && cfg.lang && cfg.lang[key] !== undefined) ? cfg.lang[key] : key;
		if(p !== undefined) t = t.split('{p}').join(p);
		return t;
	}

	function yn(v) { return v ? 'y' : 'n'; }

	/** Selects added after the page was loaded get the same combo box as the rest of ISPConfig. */
	function enhance($el) {
		if(window.ISPConfig && ISPConfig.options && ISPConfig.options.useComboBox && $.fn.select2) {
			$el.find('select').each(function() { if(!$(this).data('select2')) $(this).select2({ placeholder: '', selectOnBlur: true, minimumResultsForSearch: -1 }); });
		}
		return $el;
	}
	function isY(v) { return v === 'y' || v === true; }

	function post(action, data, token) {
		return $.ajax({
			url: AJAX + '?action=' + encodeURIComponent(action),
			type: 'POST',
			data: JSON.stringify(data),
			contentType: 'application/json; charset=utf-8',
			dataType: 'json',
			headers: { 'X-Proxyhosts-Token': token },
			cache: false
		});
	}

	function errorList($box, list) {
		$box.empty();
		if(!list || !list.length) { $box.hide(); return; }
		var $ul = $('<ul class="ph-alert-list"></ul>');
		$.each(list, function(i, e) { $ul.append($('<li></li>').text(e)); });
		$box.append($ul).show();
		if($box[0] && $box[0].scrollIntoView) $box[0].scrollIntoView({ block: 'nearest' });
	}

	function ajaxError(cfg, xhr) {
		var msg = L(cfg, 'err_request');
		try {
			var j = JSON.parse(xhr.responseText);
			if(j && j.errors && j.errors.length) return j.errors;
		} catch(e) {}
		if(xhr && xhr.responseText && xhr.responseText.indexOf('IDS') > -1) msg += ' (PHPIDS)';
		return [msg];
	}

	function fmtDate(ts) {
		var d = new Date(ts * 1000);
		function p(n) { return n < 10 ? '0' + n : '' + n; }
		return p(d.getDate()) + '.' + p(d.getMonth() + 1) + '.' + d.getFullYear();
	}

	function statusBadge(cfg, st, active) {
		var $b = $('<span class="ph-badge"></span>');
		if(active === 'n') return $b.addClass('ph-inactive').text(L(cfg, 'state_inactive'));
		if(!st || !st.checked_at) return $b.addClass('ph-unknown').text(L(cfg, 'state_unknown'));
		if(st.config_error) return $b.addClass('ph-down').text(L(cfg, 'state_config_error')).attr('title', st.config_error);
		var cls = 'ph-unknown', txt = L(cfg, 'state_unknown');
		if(st.state === 'up') { cls = 'ph-up'; txt = L(cfg, 'state_up'); }
		else if(st.state === 'warn') { cls = 'ph-warn'; txt = L(cfg, 'state_warn'); }
		else if(st.state === 'down') { cls = 'ph-down'; txt = L(cfg, 'state_down'); }
		else if(st.state === 'inactive') { cls = 'ph-inactive'; txt = L(cfg, 'state_inactive'); }
		var detail = [];
		if(st.code) detail.push('HTTP ' + st.code);
		if(st.ms && st.state !== 'down') detail.push(st.ms + ' ms');
		if(st.message) detail.push(st.message);
		$.each(st.locations || [], function(i, l) {
			detail.push(l.path + ': ' + (l.state === 'up' ? 'OK' : l.state) + (l.code ? ' (' + l.code + ')' : '') + (l.error ? ' - ' + l.error : ''));
		});
		$b.addClass(cls).text(txt + (st.code ? ' · ' + st.code : ''));
		var ago = Math.max(0, Math.round((Date.now() / 1000 - st.checked_at) / 60));
		detail.push(L(cfg, 'checked_ago', String(ago)));
		$b.attr('title', detail.join('\n'));
		return $b;
	}

	function sslCell(cfg, h) {
		var $c = $('<span></span>');
		if(h.ssl !== 'y') return $c.addClass('ph-muted').text('–');
		var label = h.letsencrypt === 'y' ? "Let's Encrypt" : L(cfg, 'ssl_own_short');
		var st = h.status;
		if(st && st.ssl_expires) {
			var days = Math.floor((st.ssl_expires - Date.now() / 1000) / 86400);
			var $b = $('<span class="ph-badge"></span>').text(label + ' · ' + fmtDate(st.ssl_expires));
			$b.addClass(days < 0 ? 'ph-down' : (days < 14 ? 'ph-warn' : 'ph-up'));
			$b.attr('title', (st.ssl_issuer ? st.ssl_issuer + ' – ' : '') + L(cfg, 'ssl_days_left', String(days)));
			return $c.append($b);
		}
		return $c.append($('<span class="ph-badge ph-unknown"></span>').text(label).attr('title', L(cfg, 'ssl_no_cert_yet')));
	}

	// ------------------------------------------------------------------ list

	function initList() {
		var cfg = readConfig('ph-list-config');
		if(!cfg) return;
		var $table = $('#ph-list');
		var $tbody = $table.find('tbody');
		if(!cfg.show_client) $table.find('.ph-col-client').remove();
		if(!cfg.show_server) $table.find('.ph-col-server').remove();
		var cols = $table.find('thead th').length;

		function render() {
			$tbody.empty();
			if(!cfg.hosts.length) {
				$tbody.append($('<tr></tr>').append($('<td></td>').attr('colspan', cols).text(L(cfg, 'list_empty_txt'))));
				return;
			}
			$.each(cfg.hosts, function(i, h) {
				var $tr = $('<tr></tr>').attr('data-id', h.id);
				if(h.active !== 'y') $tr.addClass('danger');
				var editUrl = 'proxyhosts/host_edit.php?id=' + h.id;
				$tr.append($('<td class="ph-status"></td>').append(statusBadge(cfg, h.status, h.active)));
				var $d = $('<td class="ph-domains"></td>');
				$.each(h.domains, function(j, name) {
					var $a = $('<a href="#"></a>').attr('data-load-content', editUrl).text(name);
					$d.append($('<span></span>').addClass(j === 0 ? 'ph-main' : '').append($a));
				});
				$tr.append($d);
				var $t = $('<td></td>').append($('<span class="ph-target"></span>').text(h.target));
				if(h.locations > 0) $t.append(' ').append($('<span class="ph-muted"></span>').text('+' + L(cfg, 'n_locations', String(h.locations))));
				$tr.append($t);
				$tr.append($('<td class="ph-hide-xs"></td>').append(sslCell(cfg, h)));
				var acc = [];
				if(h.access.indexOf('auth') > -1) acc.push(L(cfg, 'access_auth_short'));
				if(h.access.indexOf('ip') > -1) acc.push(L(cfg, 'access_ip_short'));
				$tr.append($('<td class="ph-hide-xs"></td>').text(acc.length ? acc.join(', ') : L(cfg, 'access_public_short')));
				if(cfg.show_client) $tr.append($('<td class="ph-hide-xs"></td>').text(h.client));
				if(cfg.show_server) $tr.append($('<td class="ph-hide-xs"></td>').text(h.server));
				$tr.append($('<td></td>').text(h.active === 'y' ? L(cfg, 'yes_txt') : L(cfg, 'no_txt')));
				var $act = $('<td class="text-right" style="white-space:nowrap"></td>');
				$act.append($('<a class="btn btn-default formbutton-default formbutton-narrow" target="_blank" rel="noopener"></a>')
					.attr('href', (h.ssl === 'y' ? 'https://' : 'http://') + h.domains[0].replace(/^\*\./, '')).attr('title', h.domains[0])
					.append('<span class="icon icon-link"></span>'));
				$act.append(' ');
				$act.append($('<a href="#" class="btn btn-default formbutton-default formbutton-narrow"></a>').attr('data-load-content', editUrl).attr('title', L(cfg, 'edit_txt')).append('<span class="icon icon-edit"></span>'));
				$act.append(' ');
				var $del = $('<a href="#" class="btn btn-default formbutton-danger formbutton-narrow"></a>').attr('title', L(cfg, 'delete_txt')).append('<span class="icon icon-delete"></span>');
				$del.on('click', function(e) {
					e.preventDefault();
					if(!window.confirm(L(cfg, 'delete_confirm', h.domains[0]))) return;
					var url = 'sites/web_vhost_domain_del.php?id=' + encodeURIComponent(h.id) + '&type=domain&_csrf_id=' + encodeURIComponent(cfg.csrf_id) + '&_csrf_key=' + encodeURIComponent(cfg.csrf_key) + '&phpsessid=' + encodeURIComponent(cfg.phpsessid);
					$.get(url).always(function() { ISPConfig.loadContent('proxyhosts/host_list.php'); });
				});
				$act.append($del);
				$tr.append($act);
				$tbody.append($tr);
			});
		}
		render();

		// live status every 30 s while the list is shown
		var timer = setInterval(function() {
			if(!document.getElementById('ph-list')) { clearInterval(timer); return; }
			$.getJSON(AJAX, { action: 'status', _: Date.now() }, function(r) {
				if(!r || !r.ok) return;
				$.each(cfg.hosts, function(i, h) { if(r.status[h.id] !== undefined) h.status = r.status[h.id]; });
				$.each(cfg.hosts, function(i, h) {
					var $tr = $tbody.find('tr[data-id="' + h.id + '"]');
					$tr.find('td.ph-status').empty().append(statusBadge(cfg, h.status, h.active));
				});
			});
		}, 30000);
	}

	// ------------------------------------------------------------------ shared row widgets

	function locationRow(cfg, loc, readonly, onTest) {
		loc = loc || {};
		var $tr = $('<tr class="ph-loc"></tr>');
		var $path = $('<input type="text" class="form-control ph-l-path" placeholder="/api/" spellcheck="false" />').val(loc.path || '');
		var $scheme = $('<select class="form-control ph-l-scheme"><option value="http">http://</option><option value="https">https://</option></select>').val(loc.scheme || 'http');
		var $host = $('<input type="text" class="form-control ph-l-host" spellcheck="false" />').attr('placeholder', L(cfg, 'target_host_placeholder_txt')).val(loc.host || '');
		var $port = $('<input type="text" class="form-control ph-l-port" inputmode="numeric" style="width:80px" />').attr('placeholder', L(cfg, 'target_port_placeholder_txt')).val(loc.port || '');
		var $tpath = $('<input type="text" class="form-control ph-l-tpath" placeholder="" spellcheck="false" />').val(loc.target_path || '');
		var $ws = $('<input type="checkbox" class="ph-l-ws" />').prop('checked', isY(loc.websockets));
		var $res = $('<span class="ph-result"></span>');
		var $test = $('<button type="button" class="btn btn-default btn-xs" style="margin-right:4px"></button>').text(L(cfg, 'test_short_txt'));
		var $rm = $('<button type="button" class="btn btn-default btn-xs" title="">&times;</button>').attr('title', L(cfg, 'remove_txt'));
		$tr.append($('<td></td>').append($path));
		$tr.append($('<td style="width:105px"></td>').append($scheme));
		$tr.append($('<td></td>').append($host));
		$tr.append($('<td style="width:90px"></td>').append($port));
		$tr.append($('<td></td>').append($tpath));
		$tr.append($('<td class="text-center"></td>').append($ws));
		$tr.append($('<td style="white-space:nowrap"></td>').append($test).append($rm).append($res));
		$rm.on('click', function() { $tr.remove(); $(document).trigger('ph-changed'); });
		$test.on('click', function() { onTest($scheme.val(), $host.val(), $port.val(), $res); });
		if(readonly) $tr.find('input,select,button').prop('disabled', true);
		return $tr;
	}

	function collectLocations($tbody) {
		var out = [];
		$tbody.find('tr.ph-loc').each(function() {
			var $r = $(this);
			out.push({
				path: $.trim($r.find('.ph-l-path').val()),
				scheme: $r.find('select.ph-l-scheme').val(),
				host: $.trim($r.find('.ph-l-host').val()),
				port: $.trim($r.find('.ph-l-port').val()),
				target_path: $.trim($r.find('.ph-l-tpath').val()),
				websockets: yn($r.find('.ph-l-ws').prop('checked'))
			});
		});
		return out;
	}

	function makeTester(cfg, getServer, getHostHeader) {
		return function(scheme, host, port, $res) {
			host = $.trim(host || ''); port = $.trim(port || '');
			if(!host || !port) { $res.attr('class', 'ph-result text-danger').text(L(cfg, 'err_location_target')); return; }
			$res.attr('class', 'ph-result ph-muted').text(L(cfg, 'testing_txt'));
			function show(r) {
				if(r.error) { $res.attr('class', 'ph-result text-danger').text(r.error); return; }
				var p = r.result || {};
				if(p.ok) $res.attr('class', 'ph-result ' + (p.code >= 500 ? 'text-warning' : 'text-success')).text(L(cfg, 'test_ok', 'HTTP ' + p.code + ', ' + p.ms + ' ms'));
				else if(p.tcp) $res.attr('class', 'ph-result text-warning').text(L(cfg, 'test_tcp_only', p.error || ''));
				else $res.attr('class', 'ph-result text-danger').text(L(cfg, 'test_failed', p.error || ''));
			}
			post('test', { server_id: getServer(), scheme: scheme, host: host, port: port, host_header: getHostHeader() }, cfg.token).done(function(r) {
				if(!r || !r.ok) { show({ error: (r && r.errors) ? r.errors.join(' ') : L(cfg, 'err_request') }); return; }
				if(r.done) { show(r); return; }
				var tries = 0;
				var poll = setInterval(function() {
					tries++;
					$.getJSON(AJAX, { action: 'test_result', token: r.token, _: Date.now() }, function(t) {
						if(t && t.done) { clearInterval(poll); show(t); }
					});
					if(tries > 45) { clearInterval(poll); $res.attr('class', 'ph-result text-warning').text(L(cfg, 'test_pending')); }
				}, 2000);
				$res.text(L(cfg, 'test_queued'));
			}).fail(function(xhr) { show({ error: ajaxError(cfg, xhr).join(' ') }); });
		};
	}

	// ------------------------------------------------------------------ form

	function initForm() {
		var cfg = readConfig('ph-form-config');
		if(!cfg) return;
		var d = cfg.data;
		var ro = !d.can_edit;
		var $f = $('#ph-form');

		// tabs (client side, one save for everything)
		$f.find('[data-ph-tab]').on('click', function(e) {
			e.preventDefault();
			var t = $(this).attr('data-ph-tab');
			$f.find('.ph-tabs li').removeClass('active');
			$(this).parent().addClass('active');
			$f.find('.ph-pane').removeClass('active');
			$f.find('[data-ph-pane="' + t + '"]').addClass('active');
		});
		// Enter must not submit the ISPConfig page form
		$f.on('keydown', 'input', function(e) { if(e.key === 'Enter' && this.id !== 'ph-domain-input') e.preventDefault(); });

		if(d.admin_locked === 'y' && !cfg.is_admin) $('#ph-locked').show();

		// ---- domains as chips
		var domains = (d.domains || []).slice();
		var $chips = $('#ph-domains');
		var $input = $('#ph-domain-input');
		var re = /^(\*\.)?([a-z0-9¡-￿]([a-z0-9¡-￿-]{0,61}[a-z0-9¡-￿])?\.)+[a-z¡-￿][a-z0-9¡-￿-]*$/i;
		function renderChips() {
			$chips.find('.ph-chip').remove();
			$.each(domains, function(i, name) {
				var $c = $('<span class="ph-chip"></span>').text(name);
				if(i === 0) $c.addClass('ph-chip-first').attr('title', L(cfg, 'chip_main_txt'));
				else $c.attr('title', name.indexOf('www.') === 0 || name.indexOf('*.') === 0 ? L(cfg, 'chip_sub_txt') : L(cfg, 'chip_alias_txt'));
				if(!re.test(name)) $c.addClass('ph-chip-bad');
				var locked = (d.id > 0 && i === 0);
				if(!ro && !locked) {
					var $x = $('<button type="button">&times;</button>').attr('title', L(cfg, 'remove_txt'));
					$x.on('click', function(ev) { ev.stopPropagation(); domains.splice(i, 1); renderChips(); });
					$c.append($x);
				}
				$c.insertBefore($input);
			});
		}
		function addChips(text) {
			var parts = String(text || '').toLowerCase().split(/[\s,;]+/);
			var added = false;
			$.each(parts, function(i, p) {
				p = $.trim(p).replace(/^https?:\/\//, '').replace(/\/.*$/, '').replace(/\.$/, '');
				if(p && domains.indexOf(p) === -1) { domains.push(p); added = true; }
			});
			if(added) renderChips();
		}
		$chips.on('click', function() { $input.trigger('focus'); });
		$input.on('focus', function() { $chips.addClass('ph-focus'); }).on('blur', function() { $chips.removeClass('ph-focus'); if($input.val()) { addChips($input.val()); $input.val(''); } });
		$input.on('keydown', function(e) {
			if(e.key === 'Enter' || e.key === ',' || e.key === ' ' || e.key === 'Tab' && $input.val()) {
				if($input.val()) { e.preventDefault(); addChips($input.val()); $input.val(''); }
				else if(e.key === 'Enter') e.preventDefault();
			} else if(e.key === 'Backspace' && !$input.val() && domains.length && !(d.id > 0 && domains.length === 1)) {
				domains.pop(); renderChips();
			}
		});
		$input.on('paste', function(e) {
			var t = (e.originalEvent.clipboardData || window.clipboardData).getData('text');
			if(t && /[\s,;]/.test($.trim(t))) { e.preventDefault(); addChips(t); }
		});
		renderChips();
		if(ro) $input.prop('disabled', true).attr('placeholder', '');

		// ---- details
		$('#ph-scheme').val(d.forward_scheme || 'http');
		$('#ph-host').val(d.forward_host || '');
		$('#ph-port').val(d.forward_port || '');
		$('#ph-websockets').prop('checked', isY(d.websockets));
		$('#ph-cache').prop('checked', isY(d.cache_assets));
		$('#ph-exploits').prop('checked', isY(d.block_exploits));
		$('#ph-maxbody').val(d.max_body_mb);
		$('#ph-active').prop('checked', isY(d.active));

		if(cfg.show_owner && cfg.client_groups.length) {
			var $cl = $('#ph-client');
			$.each(cfg.client_groups, function(i, g) { $cl.append($('<option></option>').val(g.id).text(g.label)); });
			$cl.val(d.client_group_id);
			$('#ph-owner-row').show();
		}
		var $srv = $('#ph-server');
		$.each(cfg.servers, function(i, s) { $srv.append($('<option></option>').val(s.id).text(s.label)); });
		$srv.val(d.server_id);
		if(cfg.servers.length > 1) $('#ph-server-row').show();
		if(d.id > 0) $srv.prop('disabled', true);

		var tester = makeTester(cfg, function() { return parseInt($srv.val(), 10) || d.server_id; }, function() { return domains.length ? domains[0].replace(/^\*\./, '') : ''; });
		$('#ph-test').on('click', function() { tester($('#ph-scheme').val(), $('#ph-host').val(), $('#ph-port').val(), $('#ph-test-result')); });
		// "http://host:port" pasted into the host field
		$('#ph-host').on('change blur', function() {
			var v = $.trim($(this).val());
			var m = /^(https?):\/\/(\[[^\]]+\]|[^\/:]+)(?::(\d+))?\/?$/i.exec(v);
			if(m) { $('#ph-scheme').val(m[1].toLowerCase()).trigger('change'); $(this).val(m[2].replace(/^\[|\]$/g, '')); if(m[3]) $('#ph-port').val(m[3]); else if(!$('#ph-port').val()) $('#ph-port').val(m[1].toLowerCase() === 'https' ? '443' : '80'); }
		});

		// ---- SSL
		var $le = $('#ph-le'), $ssl = $('#ph-ssl'), $force = $('#ph-force'), $hsts = $('#ph-hsts'), $hsub = $('#ph-hsts-sub');
		$le.prop('checked', isY(d.letsencrypt));
		$ssl.prop('checked', isY(d.ssl) && !isY(d.letsencrypt));
		$force.prop('checked', isY(d.force_https));
		$hsts.prop('checked', isY(d.hsts));
		$hsub.prop('checked', isY(d.hsts_subdomains));
		if(!cfg.le_allowed) $('.ph-le-row').hide();
		if(!cfg.ssl_allowed) $('.ph-ssl-row').hide();
		function sslState() {
			var on = $le.prop('checked') || $ssl.prop('checked');
			$force.prop('disabled', !on || ro); $hsts.prop('disabled', !on || ro); $hsub.prop('disabled', !on || !$hsts.prop('checked') || ro);
		}
		$le.on('change', function() { if(this.checked) $ssl.prop('checked', false); sslState(); });
		$ssl.on('change', function() { if(this.checked) $le.prop('checked', false); sslState(); });
		$hsts.on('change', sslState);
		sslState();
		var $cl2 = $('#ph-cert-link');
		if(d.id > 0) {
			var $a = $('<a href="#"></a>').attr('data-load-content', 'sites/web_vhost_domain_edit.php?id=' + d.id + '&type=domain&next_tab=ssl').text(cfg.sslimport ? L(cfg, 'cert_link_sslimport_txt') : L(cfg, 'cert_link_txt'));
			$cl2.append($a);
			if(isY(d.ssl) && !isY(d.letsencrypt) && d.has_cert !== 'y') $cl2.append(' ').append($('<span class="text-warning"></span>').text(L(cfg, 'cert_missing_txt')));
		} else {
			$cl2.text(L(cfg, 'cert_after_save_txt'));
		}

		// ---- locations
		var $locs = $('#ph-locations');
		function locCount() { var n = $locs.find('tr.ph-loc').length; $('#ph-loc-count').text(n ? n : ''); }
		$.each(d.locations || [], function(i, l) { $locs.append(locationRow(cfg, l, ro, tester)); });
		$('#ph-add-location').on('click', function() { $locs.append(enhance(locationRow(cfg, {}, false, tester))); locCount(); $locs.find('tr:last .ph-l-path').trigger('focus'); });
		$(document).off('ph-changed.form').on('ph-changed.form', locCount);
		locCount();

		// ---- access
		var $users = $('#ph-users');
		function userRow(u) {
			u = u || {};
			var $tr = $('<tr class="ph-user"></tr>');
			var $name = $('<input type="text" class="form-control ph-u-name" autocomplete="off" spellcheck="false" />').val(u.user || '');
			var $pw = $('<input type="password" class="form-control ph-u-pw" autocomplete="new-password" />').attr('placeholder', u.has_hash ? L(cfg, 'password_keep_txt') : L(cfg, 'password_new_txt'));
			var $rm = $('<button type="button" class="btn btn-default btn-xs">&times;</button>').attr('title', L(cfg, 'remove_txt'));
			$rm.on('click', function() { $tr.remove(); satisfyState(); });
			$tr.append($('<td></td>').append($name)).append($('<td></td>').append($pw)).append($('<td style="width:40px"></td>').append($rm));
			if(ro) $tr.find('input,button').prop('disabled', true);
			return $tr;
		}
		$.each(d.auth_users || [], function(i, u) { $users.append(userRow(u)); });
		$('#ph-add-user').on('click', function() { $users.append(userRow({})); satisfyState(); });
		$('#ph-realm').val(d.auth_realm || 'Restricted');
		$('#ph-passauth').prop('checked', isY(d.pass_auth));

		var $rules = $('#ph-rules');
		function ruleRow(r) {
			r = r || {};
			var $tr = $('<tr class="ph-rule"></tr>');
			var $act = $('<select class="form-control ph-r-action"></select>')
				.append($('<option value="allow"></option>').text(L(cfg, 'ip_allow_txt')))
				.append($('<option value="deny"></option>').text(L(cfg, 'ip_deny_txt'))).val(r.action || 'allow');
			var $addr = $('<input type="text" class="form-control ph-r-addr" placeholder="192.168.0.0/24" spellcheck="false" />').val(r.addr || '');
			var $rm = $('<button type="button" class="btn btn-default btn-xs">&times;</button>').attr('title', L(cfg, 'remove_txt'));
			$rm.on('click', function() { $tr.remove(); satisfyState(); });
			$tr.append($('<td></td>').append($act)).append($('<td></td>').append($addr)).append($('<td style="width:40px"></td>').append($rm));
			if(ro) $tr.find('input,select,button').prop('disabled', true);
			return $tr;
		}
		$.each(d.access_rules || [], function(i, r) { $rules.append(ruleRow(r)); });
		$('#ph-add-rule').on('click', function() { $rules.append(enhance(ruleRow({}))); satisfyState(); });
		$('#ph-default').val(d.access_default || 'allow').on('change', satisfyState);
		$('#ph-satisfy').val(d.satisfy || 'all');
		function satisfyState() {
			var both = $users.find('tr').length > 0 && ($rules.find('tr').length > 0 || $('#ph-default').val() === 'deny');
			$('#ph-satisfy-row').toggle(both);
		}
		satisfyState();

		// ---- advanced
		if(cfg.is_admin) {
			$('#ph-advanced').val(d.advanced || '');
			if(d.id > 0) $('#ph-fullview').attr('data-load-content', 'sites/web_vhost_domain_edit.php?id=' + d.id + '&type=domain').show();
		} else if(d.has_advanced) {
			$('#ph-locked').show();
		}

		function collect() {
			var users = [];
			$users.find('tr.ph-user').each(function() { users.push({ user: $.trim($(this).find('.ph-u-name').val()), password: $(this).find('.ph-u-pw').val() }); });
			var rules = [];
			$rules.find('tr.ph-rule').each(function() { rules.push({ action: $(this).find('select.ph-r-action').val(), addr: $.trim($(this).find('.ph-r-addr').val()) }); });
			if($input.val()) { addChips($input.val()); $input.val(''); }
			return {
				id: d.id,
				domains: domains,
				server_id: parseInt($srv.val(), 10) || 0,
				client_group_id: parseInt($('#ph-client').val(), 10) || 0,
				forward_scheme: $('#ph-scheme').val(),
				forward_host: $.trim($('#ph-host').val()),
				forward_port: $.trim($('#ph-port').val()),
				websockets: yn($('#ph-websockets').prop('checked')),
				cache_assets: yn($('#ph-cache').prop('checked')),
				block_exploits: yn($('#ph-exploits').prop('checked')),
				max_body_mb: $.trim($('#ph-maxbody').val()),
				active: yn($('#ph-active').prop('checked')),
				letsencrypt: yn($le.prop('checked')),
				ssl: yn($le.prop('checked') || $ssl.prop('checked')),
				force_https: yn($force.prop('checked')),
				hsts: yn($hsts.prop('checked')),
				hsts_subdomains: yn($hsub.prop('checked') && $hsts.prop('checked')),
				locations: collectLocations($locs),
				auth_users: users,
				auth_realm: $.trim($('#ph-realm').val()),
				pass_auth: yn($('#ph-passauth').prop('checked')),
				access_rules: rules,
				access_default: $('#ph-default').val(),
				satisfy: $('#ph-satisfy').val(),
				advanced: cfg.is_admin ? $('#ph-advanced').val() : ''
			};
		}

		$('#ph-preview-btn').on('click', function() {
			post('preview', collect(), cfg.token).done(function(r) {
				if(r && r.ok) { $('#ph-preview').text(r.directives).show(); errorList($('#ph-errors'), []); }
				else errorList($('#ph-errors'), r && r.errors ? r.errors : [L(cfg, 'err_request')]);
			}).fail(function(xhr) { errorList($('#ph-errors'), ajaxError(cfg, xhr)); });
		});

		var $save = $('#ph-save');
		if(ro) { $f.find('input,select,textarea').not('[data-ph-tab]').prop('disabled', true); $f.find('#ph-add-location,#ph-add-user,#ph-add-rule').hide(); $save.hide(); $('#ph-test').prop('disabled', false); }
		$save.on('click', function() {
			$save.prop('disabled', true);
			errorList($('#ph-errors'), []); errorList($('#ph-warnings'), []);
			post('save_host', collect(), cfg.token).done(function(r) {
				$save.prop('disabled', false);
				if(r && r.ok) {
					if(r.warnings && r.warnings.length) {
						errorList($('#ph-warnings'), r.warnings.concat([L(cfg, 'saved_txt')]));
						setTimeout(function() { ISPConfig.loadContent('proxyhosts/host_list.php'); }, 2500);
					} else {
						ISPConfig.loadContent('proxyhosts/host_list.php');
					}
				} else {
					errorList($('#ph-errors'), r && r.errors ? r.errors : [L(cfg, 'err_request')]);
				}
			}).fail(function(xhr) { $save.prop('disabled', false); errorList($('#ph-errors'), ajaxError(cfg, xhr)); });
		});
	}

	// ------------------------------------------------------------------ tab "Reverse Proxy" of websites

	function initSiteTab() {
		var cfg = readConfig('ph-site-config');
		if(!cfg) return;
		var d = cfg.data;
		var ro = !d.can_edit;
		var $box = $('#ph-site');
		var $locs = $('#ph-site-locations');
		var tester = makeTester(cfg, function() { return cfg.server_id; }, function() { return cfg.domain; });
		$.each(d.locations || [], function(i, l) { $locs.append(locationRow(cfg, l, ro, tester)); });
		if(!d.locations || !d.locations.length) { if(!ro) $locs.append(locationRow(cfg, {}, false, tester)); }
		$('#ph-site-active').prop('checked', d.active !== 'n');
		$('#ph-site-add').on('click', function() { $locs.append(enhance(locationRow(cfg, {}, false, tester))); });
		$box.on('keydown', 'input', function(e) { if(e.key === 'Enter') e.preventDefault(); });
		if(ro) { $box.find('input,select,button').not('.ph-l-test').prop('disabled', true); $('#ph-site-add,#ph-site-save').hide(); }
		if(d.admin_locked === 'y' && !cfg.is_admin) $('#ph-site-locked').show();
		if(!d.nginx) { $('#ph-site-nginx').show(); $('#ph-site-save,#ph-site-add').hide(); }
		$('#ph-site-save').on('click', function() {
			var $b = $(this).prop('disabled', true);
			$('#ph-site-ok').hide();
			post('save_site', { id: d.id, active: yn($('#ph-site-active').prop('checked')), locations: collectLocations($locs) }, cfg.token).done(function(r) {
				$b.prop('disabled', false);
				if(r && r.ok) { errorList($('#ph-site-errors'), []); $('#ph-site-ok').show(); }
				else errorList($('#ph-site-errors'), r && r.errors ? r.errors : [L(cfg, 'err_request')]);
			}).fail(function(xhr) { $b.prop('disabled', false); errorList($('#ph-site-errors'), ajaxError(cfg, xhr)); });
		});
	}

	// ------------------------------------------------------------------ settings (admin)

	function initSettings() {
		var cfg = readConfig('ph-settings-config');
		if(!cfg) return;
		$('#ph-set-save').on('click', function() {
			var servers = [];
			$('.ph-set-server').each(function() {
				servers.push({ server_id: parseInt($(this).attr('data-server'), 10), client_allowlist: $(this).find('.ph-set-allow').val(), allow_container_ports: yn($(this).find('.ph-set-container').prop('checked')) });
			});
			var $b = $(this).prop('disabled', true);
			$('#ph-set-ok').hide();
			post('save_settings', { servers: servers }, cfg.token).done(function(r) {
				$b.prop('disabled', false);
				if(r && r.ok) { errorList($('#ph-set-errors'), []); $('#ph-set-ok').show(); }
				else errorList($('#ph-set-errors'), r && r.errors ? r.errors : [L(cfg, 'err_request')]);
			}).fail(function(xhr) { $b.prop('disabled', false); errorList($('#ph-set-errors'), ajaxError(cfg, xhr)); });
		});
	}

	// ------------------------------------------------------------------ badge in the website list

	function decorateWebsiteList() {
		var $rows = $('#pageContent table.table tbody tr');
		if(!$rows.length) return;
		$.getJSON(AJAX, { action: 'ids', _: Date.now() }, function(r) {
			if(!r || !r.ok) return;
			var hosts = {}, sites = {};
			$.each(r.hosts || [], function(i, id) { hosts[id] = true; });
			$.each(r.sites || [], function(i, id) { sites[id] = true; });
			$rows.each(function() {
				var $tr = $(this);
				var $a = $tr.find('a[data-load-content*="web_vhost_domain_edit.php?id="]').first();
				if(!$a.length) return;
				var m = /[?&]id=(\d+)/.exec($a.attr('data-load-content'));
				if(!m) return;
				var id = parseInt(m[1], 10);
				var $domainLink = $tr.find('a[data-load-content*="web_vhost_domain_edit.php?id=' + id + '"]').last();
				if(hosts[id]) {
					// edit opens the short form; the admin reaches the full form through "Erweitert"
					$tr.find('a[data-load-content*="web_vhost_domain_edit.php?id=' + id + '"]').attr('data-load-content', 'proxyhosts/host_edit.php?id=' + id);
					if(!$tr.find('.ph-proxy').length) $domainLink.after($('<span class="ph-badge ph-proxy">Proxy</span>'));
				} else if(sites[id]) {
					if(!$tr.find('.ph-proxy').length) $domainLink.after($('<span class="ph-badge ph-proxy" title="Reverse Proxy Locations">+Proxy</span>'));
				}
			});
		});
	}

	if(window.ISPConfig && ISPConfig.registerHook) {
		ISPConfig.registerHook('onAfterContentLoad', function(hook, params) {
			var url = params && params.url ? String(params.url) : '';
			if(url.indexOf('sites/web_vhost_domain_list.php') > -1) {
				if(!document.getElementById('ph-css')) $('head').append('<link id="ph-css" rel="stylesheet" href="proxyhosts/css/proxyhosts.css?v=1.0.0" />');
				decorateWebsiteList();
			}
			if(url.indexOf('sites/web_vhost_domain_edit.php') > -1 && $('select[name="directive_snippets_id"]').length) {
				// the internal snippet of the extension is not meant to be selected as main snippet
				$.getJSON(AJAX, { action: 'ids', _: Date.now() }, function(r) {
					if(r && r.ok && r.snippets) $.each(r.snippets, function(i, id) { $('select[name="directive_snippets_id"] option[value="' + parseInt(id, 10) + '"]').remove(); });
				});
			}
		});
	}

	window.ProxyHosts = { initList: initList, initForm: initForm, initSiteTab: initSiteTab, initSettings: initSettings };
})(window.jQuery);
