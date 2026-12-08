/*
 * ISPConfig extension "sslimport": drag & drop for certificate files in Sites → Website → SSL,
 * selection of stored certificates or certificates of other websites, and the certificate store page.
 * Loaded once per panel page from js/js.d; the pages call ISPCsslimport.init() / initStore() when rendered.
 */
(function(window, document) {
	'use strict';

	var VERSION = '1.1.1';
	if(window.ISPCsslimport && window.ISPCsslimport.version === VERSION) return;

	var PASSWORD_EXT = /\.(pfx|p12)$/i;

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if(cls) e.className = cls;
		if(text !== undefined && text !== null) e.textContent = text;
		return e;
	}

	function fmtSize(n) {
		if(n < 1024) return n + ' B';
		if(n < 1048576) return (n / 1024).toFixed(1).replace('.0', '') + ' KB';
		return (n / 1048576).toFixed(1) + ' MB';
	}

	function tr(L, key) {
		var s = L[key] || key;
		for(var i = 2; i < arguments.length; i++) s = s.replace('%s', arguments[i]);
		return s;
	}

	/** POST to the endpoint; data is a FormData or a plain object */
	function api(cfg, data, signal) {
		var fd = data instanceof FormData ? data : new FormData();
		if(!(data instanceof FormData)) for(var k in data) if(data[k] !== undefined && data[k] !== null) fd.append(k, data[k]);
		return fetch(cfg.url, {
			method: 'POST', body: fd, credentials: 'same-origin', signal: signal,
			headers: { 'X-SSLImport-Token': cfg.token, 'X-Requested-With': 'XMLHttpRequest' }
		}).then(function(resp) {
			return resp.text().then(function(body) {
				var d = null;
				try { d = JSON.parse(body); } catch(e) { d = null; }
				return d || { status: 'error', errors: [tr(cfg.lang || {}, 'bad_response') + ' (HTTP ' + resp.status + ')'] };
			});
		});
	}

	/** markup of an import zone (drop field, files, password, messages, result) */
	function buildZone(container) {
		container.classList.add('sslimport-zone');
		container.innerHTML =
			'<div class="sslimport-drop" tabindex="0" role="button">' +
				'<input type="file" class="sslimport-input" multiple tabindex="-1" aria-hidden="true">' +
				'<div class="sslimport-drop-main"></div><div class="sslimport-drop-sub"></div>' +
			'</div>' +
			'<ul class="sslimport-files" hidden></ul>' +
			'<div class="sslimport-pass" hidden><input type="password" class="form-control sslimport-password" autocomplete="off"> <button type="button" class="btn btn-default sslimport-pass-btn"></button></div>' +
			'<div class="sslimport-busy" hidden></div>' +
			'<div class="sslimport-messages" aria-live="polite"></div>' +
			'<div class="sslimport-result" hidden></div>';
		return container;
	}

	/* ================================================================== Importer */

	/**
	 * One import zone. mode 'form': fills the SSL fields of the website form.
	 * mode 'store': hands the result to opts.onResult (store page).
	 */
	function Importer(zone, cfg, opts) {
		this.zone = zone;
		this.cfg = cfg;
		this.opts = opts || {};
		this.mode = this.opts.mode || 'form';
		this.L = cfg.lang || {};
		this.files = [];
		this.source = null;      // picked certificate instead of files: {id, label}
		this.pasteCount = 0;
		this.filled = false;
		this.controller = null;
		this.seq = 0;
		this.result = null;
		this.q = function(sel) { return zone.querySelector(sel); };
		this.fields = {};
		if(this.mode === 'form') {
			this.fields = {
				key: document.getElementById('ssl_key'),
				cert: document.getElementById('ssl_cert'),
				bundle: document.getElementById('ssl_bundle'),
				csr: document.getElementById('ssl_request'),
				action: document.getElementById('ssl_action')
			};
		}
		// values as loaded, restored when the selection is cleared or the analysis fails
		this.orig = {};
		for(var k in this.fields) this.orig[k] = this.fields[k] ? this.fields[k].value : '';
		this.setup();
	}

	Importer.prototype.t = function() {
		var args = Array.prototype.slice.call(arguments);
		args.unshift(this.L);
		return tr.apply(null, args);
	};

	Importer.prototype.setup = function() {
		var self = this, drop = this.q('.sslimport-drop'), input = this.q('.sslimport-input');
		this.q('.sslimport-drop-main').textContent = this.t(this.opts.dropText || 'drop_main');
		this.q('.sslimport-drop-sub').textContent = this.t('drop_sub');
		this.q('.sslimport-password').setAttribute('placeholder', this.t('password_placeholder'));
		this.q('.sslimport-pass-btn').textContent = this.t('password_button');

		drop.addEventListener('click', function(e) { if(e.target !== input) input.click(); });
		drop.addEventListener('keydown', function(e) {
			if(e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); }
		});
		input.addEventListener('change', function() {
			self.addFiles(input.files);
			input.value = '';
		});

		var depth = 0;
		drop.addEventListener('dragenter', function(e) { e.preventDefault(); depth++; drop.classList.add('is-over'); });
		drop.addEventListener('dragover', function(e) { e.preventDefault(); if(e.dataTransfer) e.dataTransfer.dropEffect = 'copy'; });
		drop.addEventListener('dragleave', function() { depth = Math.max(0, depth - 1); if(!depth) drop.classList.remove('is-over'); });
		drop.addEventListener('drop', function(e) {
			e.preventDefault(); e.stopPropagation();
			depth = 0; drop.classList.remove('is-over');
			if(e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) self.addFiles(e.dataTransfer.files);
			else if(e.dataTransfer) {
				var text = e.dataTransfer.getData('text/plain');
				if(text) self.addText(text);
			}
		});

		// pasted PEM text (Ctrl+V while the drop zone has focus)
		drop.addEventListener('paste', function(e) {
			var cd = e.clipboardData || window.clipboardData;
			if(!cd) return;
			if(cd.files && cd.files.length) { e.preventDefault(); self.addFiles(cd.files); return; }
			var text = cd.getData('text');
			if(text) { e.preventDefault(); self.addText(text); }
		});

		var pass = this.q('.sslimport-password');
		pass.addEventListener('keydown', function(e) { if(e.key === 'Enter') { e.preventDefault(); self.analyze(); } });
		this.q('.sslimport-pass-btn').addEventListener('click', function() { self.analyze(); });

		// a file dropped next to the zone must not replace the panel page
		this.guard = function(e) {
			if(!document.body.contains(self.zone)) { self.unguard(); return; }
			if(e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1) e.preventDefault();
		};
		document.addEventListener('dragover', this.guard);
		document.addEventListener('drop', this.guard);
	};

	Importer.prototype.unguard = function() {
		document.removeEventListener('dragover', this.guard);
		document.removeEventListener('drop', this.guard);
	};

	Importer.prototype.addFiles = function(list) {
		var max = this.cfg.max_files || 20;
		this.clearSource(true);
		for(var i = 0; i < list.length; i++) {
			var f = list[i];
			var dup = false;
			for(var j = 0; j < this.files.length; j++) {
				if(this.files[j].name === f.name && this.files[j].size === f.size) { this.files[j] = { name: f.name, size: f.size, blob: f }; dup = true; }
			}
			if(!dup) this.files.push({ name: f.name, size: f.size, blob: f });
		}
		if(this.files.length > max) {
			this.files = this.files.slice(0, max);
			this.flash(this.t('too_many_files', max));
		}
		this.renderFiles();
		this.analyze();
	};

	Importer.prototype.addText = function(text) {
		this.clearSource(true);
		this.pasteCount++;
		var name = this.t('pasted_name').replace('%d', this.pasteCount);
		var blob = new Blob([text], { type: 'text/plain' });
		this.files.push({ name: name, size: blob.size, blob: blob });
		this.renderFiles();
		this.analyze();
	};

	Importer.prototype.removeFile = function(idx) {
		this.files.splice(idx, 1);
		this.renderFiles();
		if(this.files.length) this.analyze();
		else this.reset();
	};

	/** a stored certificate or the certificate of another website instead of files */
	Importer.prototype.useSource = function(id, label) {
		this.files = [];
		this.source = { id: id, label: label };
		this.renderFiles();
		this.analyze();
	};

	Importer.prototype.clearSource = function(silent) {
		if(!this.source) return;
		this.source = null;
		if(this.opts.onSourceCleared) this.opts.onSourceCleared(silent);
	};

	Importer.prototype.reset = function() {
		if(this.controller) this.controller.abort();
		this.seq++;
		this.files = [];
		this.source = null;
		this.result = null;
		this.renderFiles();
		this.restoreFields();
		this.q('.sslimport-messages').textContent = '';
		this.q('.sslimport-result').hidden = true;
		this.q('.sslimport-result').textContent = '';
		this.q('.sslimport-pass').hidden = true;
		this.q('.sslimport-busy').hidden = true;
		if(this.opts.onReset) this.opts.onReset();
	};

	Importer.prototype.renderFiles = function(info) {
		var self = this, ul = this.q('.sslimport-files');
		ul.textContent = '';
		ul.hidden = this.files.length === 0 && !this.source;
		if(this.source) {
			var sli = el('li', 'sslimport-file is-source');
			sli.appendChild(el('span', 'sslimport-file-name', this.source.label));
			sli.appendChild(el('span', 'sslimport-file-meta', this.t(this.source.id.indexOf('store:') === 0 ? 'source_store' : 'source_web')));
			var srm = el('button', 'sslimport-file-remove', '×');
			srm.type = 'button';
			srm.title = this.t('remove');
			srm.addEventListener('click', function(e) { e.stopPropagation(); self.reset(); });
			sli.appendChild(srm);
			ul.appendChild(sli);
		}
		var byName = {};
		if(info) for(var i = 0; i < info.length; i++) {
			var base = info[i].name.split(' › ')[0];
			(byName[base] = byName[base] || []).push(info[i]);
		}
		this.files.forEach(function(f, idx) {
			var li = el('li', 'sslimport-file');
			li.appendChild(el('span', 'sslimport-file-name', f.name));
			li.appendChild(el('span', 'sslimport-file-meta', fmtSize(f.size)));
			var parts = byName[f.name];
			if(parts) {
				// one label per kind, counts summed over the entries of a ZIP
				var order = [], counts = {};
				parts.forEach(function(p) {
					if(p.kind === 'ignored' || p.kind === 'zip') return;
					if(!(p.kind_text in counts)) { order.push(p.kind_text); counts[p.kind_text] = 0; }
					counts[p.kind_text] += Math.max(1, p.count || 0);
				});
				var kinds = order.map(function(k) { return k + (counts[k] > 1 ? ' ×' + counts[k] : ''); });
				if(kinds.length) li.appendChild(el('span', 'sslimport-file-kind', kinds.join(', ')));
				parts.forEach(function(p) {
					if(['unknown', 'empty', 'too_large', 'invalid'].indexOf(p.kind) !== -1 || p.detail === 'locked') li.classList.add('is-problem');
				});
			}
			var rm = el('button', 'sslimport-file-remove', '×');
			rm.type = 'button';
			rm.title = self.t('remove');
			rm.setAttribute('aria-label', self.t('remove') + ': ' + f.name);
			rm.addEventListener('click', function(e) { e.stopPropagation(); self.removeFile(idx); });
			li.appendChild(rm);
			ul.appendChild(li);
		});
		var needPass = this.files.some(function(f) { return PASSWORD_EXT.test(f.name); });
		if(needPass) this.q('.sslimport-pass').hidden = false;
	};

	Importer.prototype.flash = function(text) {
		var box = this.q('.sslimport-messages');
		box.textContent = '';
		box.appendChild(el('div', 'sslimport-msg is-warn', text));
	};

	Importer.prototype.analyze = function() {
		var self = this;
		if(!this.files.length && !this.source) { this.reset(); return; }
		if(this.controller) this.controller.abort();
		var seq = ++this.seq;
		var fd = new FormData();
		fd.append('web_id', this.cfg.web_id || 0);
		fd.append('existing_csr', this.orig.csr || '');
		if(this.source) {
			fd.append('action', 'source');
			fd.append('source', this.source.id);
		} else {
			fd.append('action', 'analyze');
			fd.append('password', this.q('.sslimport-password').value);
			fd.append('existing_key', this.orig.key || '');
			this.files.forEach(function(f) { fd.append('files[]', f.blob, f.name); });
		}
		this.q('.sslimport-busy').hidden = false;
		this.q('.sslimport-busy').textContent = this.t('busy');
		this.controller = window.AbortController ? new AbortController() : null;

		api(this.cfg, fd, this.controller ? this.controller.signal : undefined).then(function(data) {
			if(seq !== self.seq || !document.body.contains(self.zone)) return;
			self.q('.sslimport-busy').hidden = true;
			self.render(data);
		}).catch(function(err) {
			if(err && err.name === 'AbortError') return;
			if(seq !== self.seq) return;
			self.q('.sslimport-busy').hidden = true;
			self.render({ status: 'error', errors: [self.t('network_error')] });
		});
	};

	Importer.prototype.restoreFields = function() {
		if(!this.filled) return;
		for(var k in this.fields) {
			var f = this.fields[k];
			if(!f) continue;
			f.value = this.orig[k];
			f.classList.remove('sslimport-filled');
			if(k === 'action' && window.jQuery) window.jQuery(f).trigger('change');
		}
		this.filled = false;
	};

	Importer.prototype.fill = function(r) {
		var F = this.fields;
		if(this.mode !== 'form') return;
		if(F.key) F.key.value = r.key;
		if(F.cert) F.cert.value = r.cert;
		if(F.bundle) F.bundle.value = r.bundle || '';
		if(F.csr) {
			if(r.csr) F.csr.value = r.csr;
			else if(r.key_source === 'upload') F.csr.value = ''; // the old CSR belongs to another key
			else F.csr.value = this.orig.csr;
		}
		['key', 'cert', 'bundle', 'csr'].forEach(function(k) {
			if(F[k]) { F[k].classList.remove('sslimport-filled'); void F[k].offsetWidth; F[k].classList.add('sslimport-filled'); }
		});
		if(F.action) {
			F.action.value = 'save';
			if(window.jQuery) window.jQuery(F.action).trigger('change');
		}
		this.filled = true;
	};

	Importer.prototype.render = function(d) {
		var msgs = this.q('.sslimport-messages'), res = this.q('.sslimport-result');
		msgs.textContent = '';
		res.textContent = '';
		this.renderFiles(d.files || null);

		if(d.need_password) {
			this.q('.sslimport-pass').hidden = false;
			var p = this.q('.sslimport-password');
			p.classList.toggle('is-wrong', !!d.password_wrong);
			if(!d.password_wrong || document.activeElement !== p) setTimeout(function() { p.focus(); p.select(); }, 0);
		} else {
			this.q('.sslimport-password').classList.remove('is-wrong');
		}

		(d.errors || []).forEach(function(m) { msgs.appendChild(el('div', 'sslimport-msg is-error', m)); });

		var ok = d.status === 'ok' && d.result;
		this.result = ok ? d : null;
		if(ok && this.mode === 'form') {
			this.fill(d.result);
			var done = el('div', 'sslimport-msg is-ok');
			done.appendChild(el('strong', null, this.t('filled_title') + ' '));
			done.appendChild(document.createTextNode(this.t('filled_text')));
			msgs.appendChild(done);
		} else if(!ok) {
			this.restoreFields();
		}

		if(d.info) {
			res.hidden = false;
			res.appendChild(this.renderSummary(d.info));
			if(d.checks && d.checks.length) res.appendChild(this.renderChecks(d.checks));
			if(d.chain && d.chain.length) res.appendChild(this.renderChain(d.chain));
			if(d.coverage && d.coverage.length) res.appendChild(this.renderCoverage(d.coverage));
		} else {
			res.hidden = true;
		}

		var extra = (d.warnings || []).map(function(m) { return { t: m, c: 'is-warn' }; }).concat((d.notes || []).map(function(m) { return { t: m, c: 'is-note' }; }));
		if(extra.length) {
			var box = el('ul', 'sslimport-notes');
			extra.forEach(function(x) { box.appendChild(el('li', x.c, x.t)); });
			(d.info ? res : msgs).appendChild(box);
		}
		if(this.opts.onResult) this.opts.onResult(ok ? d : null, d);
	};

	Importer.prototype.renderSummary = function(i) {
		var t = this.t.bind(this);
		var wrap = el('div', 'sslimport-summary');
		var head = el('div', 'sslimport-summary-head');
		head.appendChild(el('span', 'sslimport-cn', i.cn));
		if(i.days_left >= 0) head.appendChild(el('span', 'sslimport-badge' + (i.days_left < 14 ? ' is-warn' : ''), t('days_left', i.days_left)));
		else head.appendChild(el('span', 'sslimport-badge is-error', t('expired')));
		wrap.appendChild(head);
		var dl = el('dl', 'sslimport-dl');
		var add = function(label, value) {
			if(value === undefined || value === null || value === '') return;
			dl.appendChild(el('dt', null, label));
			dl.appendChild(el('dd', null, value));
		};
		add(t('f_names'), (i.sans || []).join(', '));
		add(t('f_issuer'), i.issuer);
		add(t('f_valid'), i.valid_from + ' – ' + i.valid_to);
		add(t('f_key'), i.key_type + (i.key_bits ? ' ' + i.key_bits + ' Bit' : ''));
		add(t('f_serial'), i.serial);
		add(t('f_fingerprint'), i.fingerprint);
		wrap.appendChild(dl);
		return wrap;
	};

	Importer.prototype.renderChecks = function(checks) {
		var ul = el('ul', 'sslimport-checks');
		checks.forEach(function(c) {
			var li = el('li', 'is-' + c.status);
			li.appendChild(el('span', 'sslimport-icon', c.status === 'ok' ? '✓' : (c.status === 'warn' ? '!' : '✕')));
			li.appendChild(el('span', null, c.text));
			ul.appendChild(li);
		});
		return ul;
	};

	Importer.prototype.renderChain = function(chain) {
		var t = this.t.bind(this);
		var box = el('details', 'sslimport-chain');
		box.appendChild(el('summary', null, t('chain_title', chain.length)));
		var ol = el('ol');
		chain.forEach(function(c) {
			var li = el('li', 'role-' + c.role);
			li.appendChild(el('span', 'sslimport-chain-role', c.role_text));
			li.appendChild(el('span', 'sslimport-chain-cn', c.cn));
			var meta = t('valid_until', c.valid_to.split(' ')[0]);
			if(c.source === 'aia') meta += ' · ' + c.source_text;
			if(c.role === 'root') meta += ' · ' + t('root_not_sent');
			li.appendChild(el('span', 'sslimport-chain-meta', meta));
			ol.appendChild(li);
		});
		box.appendChild(ol);
		return box;
	};

	Importer.prototype.renderCoverage = function(cov) {
		var t = this.t.bind(this);
		var missing = cov.filter(function(c) { return !c.covered; }).length;
		var box = el('details', 'sslimport-coverage');
		if(missing) box.open = true;
		box.appendChild(el('summary', null, t('coverage_title', cov.length - missing, cov.length)));
		var ul = el('ul');
		cov.forEach(function(c) {
			var li = el('li', c.covered ? 'is-ok' : 'is-warn');
			li.appendChild(el('span', 'sslimport-icon', c.covered ? '✓' : '!'));
			li.appendChild(el('span', 'sslimport-cov-name', c.name));
			li.appendChild(el('span', 'sslimport-cov-kind', c.kind_text));
			ul.appendChild(li);
		});
		box.appendChild(ul);
		return box;
	};

	/* ================================================================== SSL tab of a website */

	function SslTab(root) {
		var self = this;
		this.root = root;
		this.cfg = JSON.parse(root.getAttribute('data-config') || '{}');
		this.L = this.cfg.lang || {};
		this.q = function(sel) { return root.querySelector(sel); };
		var t = function() { var a = Array.prototype.slice.call(arguments); a.unshift(self.L); return tr.apply(null, a); };
		this.t = t;

		// link to a stored certificate
		this.renderLink(this.cfg.link);

		// picker: stored certificates and certificates of other websites
		var row = this.q('.sslimport-source-row');
		var sel = this.q('select.sslimport-source');
		var onPick = function() {
			if(!sel.value) { self.importer.reset(); return; }
			self.importer.useSource(sel.value, sel.options[sel.selectedIndex].getAttribute('data-label'));
		};
		// the panel turns selects into select2 widgets, which fire jQuery events only
		if(window.jQuery) window.jQuery(sel).on('change', onPick); else sel.addEventListener('change', onPick);
		var setPick = function(v) {
			sel.value = v;
			if(window.jQuery) window.jQuery(sel).trigger('change.select2'); // update the widget only
		};
		if(this.cfg.store) {
			api(this.cfg, { action: 'sources', web_id: this.cfg.web_id }).then(function(d) {
				if(!d || d.status !== 'ok' || !d.sources || !d.sources.length || !document.body.contains(root)) return;
				self.fillSources(sel, d.sources);
				row.hidden = false;
				setPick('');
			}).catch(function() {});
		}

		// options below the result
		this.q('.sslimport-opt-ssl span').textContent = t('opt_enable_ssl');
		this.q('.sslimport-opt-le span').textContent = t('opt_disable_le');
		this.q('.sslimport-opt-follow span').textContent = t('opt_follow');
		this.q('.sslimport-opt-store span').textContent = t('opt_store_save');
		this.q('.sslimport-store-name').setAttribute('placeholder', t('store_name_placeholder'));

		this.importer = new Importer(buildZone(this.q('.sslimport-zone')), this.cfg, {
			mode: 'form',
			onResult: function(ok) { self.setOptions(ok); },
			onReset: function() { setPick(''); self.setOptions(null); },
			onSourceCleared: function() { setPick(''); }
		});
	}

	SslTab.prototype.fillSources = function(sel, sources) {
		var t = this.t;
		sel.textContent = '';
		var first = el('option', null, t('source_pick'));
		first.value = '';
		sel.appendChild(first);
		var groups = { store: el('optgroup'), web: el('optgroup') };
		groups.store.label = t('source_group_store');
		groups.web.label = t('source_group_web');
		sources.forEach(function(s) {
			var label = s.label + ' — ' + (s.names || '').split(',').slice(0, 3).join(', ') + ((s.names || '').split(',').length > 3 ? ' …' : '');
			label += ' · ' + (s.expired ? t('expired') : t('valid_until', s.valid_to));
			if(!s.covers) label += ' · ' + t('source_not_covering');
			var o = el('option', null, label);
			o.value = s.id;
			o.setAttribute('data-label', s.label);
			if(s.expired) o.disabled = true;
			groups[s.group].appendChild(o);
		});
		if(groups.store.children.length) sel.appendChild(groups.store);
		if(groups.web.children.length) sel.appendChild(groups.web);
	};

	SslTab.prototype.renderLink = function(link) {
		var self = this, box = this.q('.sslimport-link');
		box.textContent = '';
		box.hidden = !link;
		if(!link) return;
		box.appendChild(el('span', null, this.t('link_text', link.name, link.valid_to) + ' '));
		var b = el('button', 'btn btn-default btn-xs', this.t('link_remove'));
		b.type = 'button';
		b.addEventListener('click', function() {
			b.disabled = true;
			api(self.cfg, { action: 'store_unassign', web_id: self.cfg.web_id }).then(function(d) {
				if(d.status === 'ok') self.renderLink(null);
				else { b.disabled = false; window.alert((d.errors || []).join('\n')); }
			});
		});
		box.appendChild(b);
	};

	/** d = successful analysis or null */
	SslTab.prototype.setOptions = function(d) {
		var enabled = !!d;
		var src = d && d.source ? d.source : null;
		var box = this.q('.sslimport-options');
		var o = {
			ssl: this.q('.sslimport-opt-ssl'), le: this.q('.sslimport-opt-le'),
			follow: this.q('.sslimport-opt-follow'), store: this.q('.sslimport-opt-store')
		};
		var show = {
			ssl: enabled && !!this.cfg.can_toggle && this.cfg.ssl !== 'y',
			le: enabled && !!this.cfg.can_toggle && this.cfg.le === 'y',
			follow: enabled && !!src && src.store_id > 0,
			store: enabled && !!this.cfg.store && !(src && src.store_id > 0)
		};
		var any = false;
		for(var k in o) {
			var input = o[k].querySelector('input[type=checkbox]');
			o[k].hidden = !show[k];
			input.disabled = !show[k];                     // disabled inputs are not submitted
			if(show[k]) any = true;
			if(!input.dataset.bound) {
				input.dataset.bound = 1;
				input.addEventListener('change', function() { this.dataset.touched = 1; });
			}
			if(show[k] && !input.dataset.touched) input.checked = (k !== 'store');
		}
		if(show.follow) o.follow.querySelector('input').value = String(src.store_id);
		var name = this.q('.sslimport-store-name');
		name.disabled = !show.store;
		if(show.store && !name.dataset.touched) name.value = d.info ? d.info.cn : '';
		if(!name.dataset.bound) { name.dataset.bound = 1; name.addEventListener('input', function() { name.dataset.touched = 1; }); }
		box.hidden = !any;
	};

	/* ================================================================== certificate store page */

	function StorePage(root) {
		this.root = root;
		this.cfg = JSON.parse(root.getAttribute('data-config') || '{}');
		this.L = this.cfg.lang || {};
		var self = this;
		this.t = function() { var a = Array.prototype.slice.call(arguments); a.unshift(self.L); return tr.apply(null, a); };
		this.render();
	}

	StorePage.prototype.reload = function() {
		if(window.ISPConfig && window.ISPConfig.loadContent) window.ISPConfig.loadContent('sslimport/store.php');
		else window.location.reload();
	};

	StorePage.prototype.msg = function(box, cls, list) {
		box.textContent = '';
		(list || []).forEach(function(m) { box.appendChild(el('div', 'sslimport-msg ' + cls, m)); });
	};

	StorePage.prototype.render = function() {
		var self = this, t = this.t, root = this.root;
		root.textContent = '';
		root.appendChild(el('p', 'sslimport-store-intro', t('store_intro')));

		// add
		var add = el('div', 'sslimport-store-add');
		add.appendChild(el('h3', null, t('store_add_title')));
		var zone = buildZone(el('div'));
		add.appendChild(zone);
		var save = el('div', 'sslimport-store-save');
		save.hidden = true;
		var name = el('input', 'form-control sslimport-store-name');
		name.type = 'text';
		name.setAttribute('placeholder', t('store_name_placeholder'));
		save.appendChild(name);
		var owner = null;
		if(this.cfg.owners && this.cfg.owners.length > 1) {
			owner = el('select', 'form-control sslimport-store-owner');
			this.cfg.owners.forEach(function(o) {
				var opt = el('option', null, o.name);
				opt.value = o.groupid;
				if(o.groupid === self.cfg.default_owner) opt.selected = true;
				owner.appendChild(opt);
			});
			save.appendChild(owner);
		}
		var btn = el('button', 'btn btn-default formbutton-success', t('store_save_button'));
		btn.type = 'button';
		save.appendChild(btn);
		var saveMsg = el('div', 'sslimport-messages');
		add.appendChild(save);
		add.appendChild(saveMsg);
		var importer = new Importer(zone, this.cfg, {
			mode: 'store',
			onResult: function(ok) {
				save.hidden = !ok;
				if(ok) name.value = ok.info.cn;
				saveMsg.textContent = '';
			},
			onReset: function() { save.hidden = true; }
		});
		btn.addEventListener('click', function() {
			var r = importer.result.result;
			btn.disabled = true;
			api(self.cfg, { action: 'store_save', key: r.key, cert: r.cert, bundle: r.bundle, name: name.value, owner: owner ? owner.value : self.cfg.default_owner }).then(function(d) {
				btn.disabled = false;
				if(d.status === 'ok') self.reload();
				else self.msg(saveMsg, 'is-error', d.errors);
			});
		});
		root.appendChild(add);

		// list
		root.appendChild(el('h3', null, t('store_list_title', this.cfg.certs.length)));
		if(!this.cfg.certs.length) {
			root.appendChild(el('p', 'sslimport-store-empty', t('store_empty')));
			return;
		}
		var list = el('div', 'sslimport-store-list');
		this.cfg.certs.forEach(function(c) { list.appendChild(self.renderCert(c)); });
		root.appendChild(list);
	};

	StorePage.prototype.renderCert = function(c) {
		var self = this, t = this.t;
		var card = el('div', 'sslimport-store-card');
		var now = Date.now() / 1000;
		var days = Math.floor((c.valid_to - now) / 86400);
		var head = el('div', 'sslimport-summary-head');
		head.appendChild(el('span', 'sslimport-cn', c.name));
		head.appendChild(el('span', 'sslimport-badge' + (days < 0 ? ' is-error' : (days < 30 ? ' is-warn' : '')), days < 0 ? t('expired') : t('days_left', days)));
		card.appendChild(head);

		var dl = el('dl', 'sslimport-dl');
		var add = function(label, value) { if(!value) return; dl.appendChild(el('dt', null, label)); dl.appendChild(el('dd', null, value)); };
		add(t('f_names'), (c.sans || '').split(',').join(', '));
		add(t('f_issuer'), c.issuer);
		add(t('f_valid'), c.valid_until);
		add(t('f_key'), c.key_type);
		if(this.cfg.owners && this.cfg.owners.length > 1) add(t('f_owner'), c.owner_name);
		card.appendChild(dl);

		// assigned websites
		var webs = el('div', 'sslimport-store-webs');
		webs.appendChild(el('span', 'sslimport-store-webs-label', t('store_websites', c.websites.length)));
		var ul = el('ul', 'sslimport-files');
		c.websites.forEach(function(w) {
			var li = el('li', 'sslimport-file');
			li.appendChild(el('span', 'sslimport-file-name', w.hidden ? t('store_hidden_website') : w.domain));
			if(!w.hidden && c.can_update) {
				var rm = el('button', 'sslimport-file-remove', '×');
				rm.type = 'button';
				rm.title = t('store_unassign');
				rm.addEventListener('click', function() {
					api(self.cfg, { action: 'store_unassign', web_id: w.domain_id }).then(function(d) {
						if(d.status === 'ok') self.reload(); else window.alert((d.errors || []).join('\n'));
					});
				});
				li.appendChild(rm);
			}
			ul.appendChild(li);
		});
		webs.appendChild(ul);
		card.appendChild(webs);

		// actions
		var actions = el('div', 'sslimport-store-actions');
		var panel = el('div', 'sslimport-store-panel');
		panel.hidden = true;
		var mk = function(label, fn, cls) {
			var b = el('button', 'btn btn-default btn-sm' + (cls ? ' ' + cls : ''), label);
			b.type = 'button';
			b.addEventListener('click', fn);
			actions.appendChild(b);
			return b;
		};
		mk(t('store_assign'), function() { self.openAssign(c, panel); });
		if(c.can_update) {
			mk(t('store_renew'), function() { self.openRenew(c, panel); });
			mk(t('store_rename'), function() {
				var n = window.prompt(t('store_rename_prompt'), c.name);
				if(n === null) return;
				api(self.cfg, { action: 'store_rename', id: c.id, name: n }).then(function(d) { if(d.status === 'ok') self.reload(); else window.alert((d.errors || []).join('\n')); });
			});
		}
		if(c.can_delete) {
			mk(t('store_delete'), function() {
				if(!window.confirm(t('store_delete_confirm', c.name, c.websites.length))) return;
				api(self.cfg, { action: 'store_delete', id: c.id }).then(function(d) { if(d.status === 'ok') self.reload(); else window.alert((d.errors || []).join('\n')); });
			}, 'sslimport-btn-danger');
		}
		card.appendChild(actions);
		card.appendChild(panel);
		return card;
	};

	StorePage.prototype.openAssign = function(c, panel) {
		var self = this, t = this.t;
		panel.hidden = false;
		panel.textContent = '';
		panel.appendChild(el('div', 'sslimport-busy', t('busy')));
		api(this.cfg, { action: 'store_targets', id: c.id }).then(function(d) {
			panel.textContent = '';
			if(d.status !== 'ok') { self.msg(panel, 'is-error', d.errors); return; }
			if(!d.websites.length) { panel.appendChild(el('p', null, t('store_no_targets'))); return; }
			var sel = el('select', 'form-control');
			d.websites.forEach(function(w) {
				var o = el('option', null, w.domain + (w.covers ? '' : ' · ' + t('source_not_covering')));
				o.value = w.id;
				sel.appendChild(o);
			});
			panel.appendChild(sel);
			var mkOpt = function(text) {
				var l = el('label', 'sslimport-opt');
				var i = el('input'); i.type = 'checkbox'; i.checked = true;
				l.appendChild(i); l.appendChild(document.createTextNode(' ' + text));
				panel.appendChild(l);
				return { label: l, input: i };
			};
			var optSsl = mkOpt(t('opt_enable_ssl')), optLe = mkOpt(t('opt_disable_le'));
			var sync = function() {
				var w = d.websites[sel.selectedIndex];
				optSsl.label.hidden = !(w.can_toggle && w.ssl !== 'y');
				optLe.label.hidden = !(w.can_toggle && w.le === 'y');
			};
			sel.addEventListener('change', sync); sync();
			var go = el('button', 'btn btn-default formbutton-success btn-sm', t('store_assign_button'));
			go.type = 'button';
			var out = el('div', 'sslimport-messages');
			go.addEventListener('click', function() {
				go.disabled = true;
				api(self.cfg, { action: 'store_assign', id: c.id, web_id: sel.value, enable_ssl: optSsl.input.checked ? 'y' : 'n', disable_le: optLe.input.checked ? 'y' : 'n' }).then(function(r) {
					go.disabled = false;
					if(r.status !== 'ok') { self.msg(out, 'is-error', r.errors); return; }
					if(r.warnings && r.warnings.length) { window.alert(r.warnings.join('\n')); }
					self.reload();
				});
			});
			panel.appendChild(go);
			panel.appendChild(out);
		});
	};

	StorePage.prototype.openRenew = function(c, panel) {
		var self = this, t = this.t;
		panel.hidden = false;
		panel.textContent = '';
		panel.appendChild(el('p', null, t('store_renew_intro', c.websites.length)));
		var zone = buildZone(el('div'));
		panel.appendChild(zone);
		var bar = el('div', 'sslimport-store-save');
		bar.hidden = true;
		var go = el('button', 'btn btn-default formbutton-success btn-sm', t('store_replace_button', c.websites.length));
		go.type = 'button';
		bar.appendChild(go);
		var out = el('div', 'sslimport-messages');
		panel.appendChild(bar);
		panel.appendChild(out);
		var imp = new Importer(zone, this.cfg, {
			mode: 'store', dropText: 'store_renew_drop',
			onResult: function(ok) {
				bar.hidden = !ok;
				out.textContent = '';
				if(!ok) return;
				// names of the old certificate the new one no longer covers
				var oldNames = (c.sans || '').split(',').filter(Boolean), newNames = ok.info.sans || [];
				var lost = oldNames.filter(function(n) { return newNames.indexOf(n) === -1 && !newNames.some(function(m) { return m.indexOf('*.') === 0 && n.indexOf('.') > 0 && n.substr(n.indexOf('.')) === m.substr(1) && n.indexOf('*.') !== 0; }); });
				if(lost.length) self.msg(out, 'is-warn', [t('store_names_lost', lost.join(', '))]);
			}
		});
		go.addEventListener('click', function() {
			var r = imp.result.result;
			go.disabled = true;
			api(self.cfg, { action: 'store_replace', id: c.id, key: r.key, cert: r.cert, bundle: r.bundle }).then(function(d) {
				go.disabled = false;
				if(d.status !== 'ok') { self.msg(out, 'is-error', d.errors); return; }
				window.alert(t('store_replaced', d.updated.length));
				self.reload();
			});
		});
	};

	window.ISPCsslimport = {
		version: VERSION,
		init: function() {
			var root = document.getElementById('sslimport');
			if(!root || root.getAttribute('data-ready')) return;
			root.setAttribute('data-ready', '1');
			try { root._sslimport = new SslTab(root); }
			catch(e) { if(window.console) console.error('sslimport', e); }
		},
		initStore: function() {
			var root = document.getElementById('sslimport-store');
			if(!root || root.getAttribute('data-ready')) return;
			root.setAttribute('data-ready', '1');
			try { root._sslimport = new StorePage(root); }
			catch(e) { if(window.console) console.error('sslimport', e); }
		}
	};
})(window, document);
