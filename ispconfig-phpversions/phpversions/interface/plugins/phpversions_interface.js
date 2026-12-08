/* phpversions: genaue PHP-Version im Website-Formular (PHPVERSIONS_DATA kommt vom Plugin) */
var $ = window.jQuery;
if(!$ || !PHPVERSIONS_DATA) return;

var PV = window.ISPCPhpVersions = window.ISPCPhpVersions || {};
var D = PHPVERSIONS_DATA;
PV.data = D;
PV.pending = null;

function phpType(t) {
	if(!t) t = $('#php').val();
	return t === 'fast-cgi' ? 'cgi' : 'fpm';
}

function pick(entry, t) {
	if(!entry) return '';
	var order = t === 'cgi' ? ['cgi', 'fpm', 'cli'] : ['fpm', 'cgi', 'cli'];
	for(var i = 0; i < order.length; i++) {
		if(entry[order[i]]) return String(entry[order[i]]);
	}
	return '';
}

function serverOf(items, fallback) {
	for(var i = 0; i < items.length; i++) {
		if(items[i].id !== '0' && D.php[items[i].id] && D.php[items[i].id].s) return String(D.php[items[i].id].s);
	}
	return fallback ? String(fallback) : null;
}

function versionOf(id, t, sid) {
	if(id === '0') return (sid && D.servers[sid]) ? pick(D.servers[sid], t) : '';
	return pick(D.php[id], t);
}

function makeLabel(name, v) {
	name = String(name);
	if(!v || name.indexOf(v) !== -1) return name;
	return name + ' (' + v + ')';
}

function nums(str) {
	var m = String(str).match(/\d+(?:\.\d+)*/);
	if(!m) return null;
	var parts = m[0].split('.');
	for(var i = 0; i < parts.length; i++) parts[i] = parseInt(parts[i], 10);
	return parts;
}

function cmpNums(a, b) {
	var n = Math.max(a.length, b.length);
	for(var i = 0; i < n; i++) {
		var x = i < a.length ? a[i] : -1, y = i < b.length ? b[i] : -1;
		if(x !== y) return x < y ? -1 : 1;
	}
	return 0;
}

/* items: [{id, name}] in ISPConfig-Reihenfolge -> beschriftet und sortiert */
function arrange(items, t, sid) {
	var s = D.settings || {};
	var def = null, rest = [];
	for(var i = 0; i < items.length; i++) {
		var it = items[i];
		it.idx = i;
		it.v = versionOf(it.id, t, sid);
		var show = (it.id === '0') ? (s.default_show_version === 'y' ? it.v : '') : it.v;
		it.label = makeLabel(it.name, show);
		it.key = nums(it.v) || nums(it.name);
		if(it.id === '0') def = it; else rest.push(it);
	}
	if(s.sort === 'version_asc' || s.sort === 'version_desc') {
		var dir = s.sort === 'version_desc' ? -1 : 1;
		rest.sort(function(a, b) {
			if(a.key && !b.key) return -1;
			if(!a.key && b.key) return 1;
			if(a.key && b.key) {
				var c = cmpNums(a.key, b.key);
				if(c !== 0) return c * dir;
			}
			return a.idx - b.idx;
		});
	}
	if(!def) return rest;
	if(s.sort === 'core' && s.default_position !== 'end') {
		/* ISPConfig-Reihenfolge komplett beibehalten */
		var all = rest.concat([def]);
		all.sort(function(a, b) { return a.idx - b.idx; });
		return all;
	}
	return s.default_position === 'end' ? rest.concat([def]) : [def].concat(rest);
}

/* 1. Liste, die mit der Seite ausgeliefert wurde */
function applyDom() {
	var sel = document.getElementById('server_php_id');
	if(!sel) return;
	var val = sel.value, items = [], i;
	for(i = 0; i < sel.options.length; i++) {
		var o = sel.options[i];
		var name = o.getAttribute('data-pv-name');
		if(name === null) name = o.text;
		items.push({ id: String(o.value), name: name, el: o });
	}
	if(!items.length) return;
	var sidField = $('#server_id_disabled').val() || $('#server_id').val();
	var ordered = arrange(items, phpType(), serverOf(items, sidField));
	for(i = 0; i < ordered.length; i++) {
		ordered[i].el.setAttribute('data-pv-name', ordered[i].name);
		ordered[i].el.text = ordered[i].label;
		sel.appendChild(ordered[i].el);
	}
	sel.value = val;
}

/* 2. Liste, die ISPConfig per AJAX nachlädt (sites/ajax_get_json.php?type=getserverphp) */
PV.prefilter = function(o) {
	if(!o || typeof o.url !== 'string' || o.url.indexOf('ajax_get_json.php') === -1) return;
	var q = typeof o.data === 'string' ? o.data : '';
	if(!/(^|&)type=getserverphp(&|$)/.test(q)) return;
	var sel = document.getElementById('server_php_id');
	if(!sel) return;
	var mt = q.match(/(?:^|&)php_type=([^&]*)/), ms = q.match(/(?:^|&)server_id=(\d+)/);
	var t = phpType(mt ? decodeURIComponent(mt[1]) : '');
	var prev = o.dataFilter;
	o.dataFilter = function(raw, type) {
		if(prev) raw = prev(raw, type);
		var j;
		try { j = JSON.parse(raw); } catch(e) { return raw; }
		if(!j || !$.isArray(j.phpversion)) return raw;
		var items = [];
		$.each(j.phpversion, function(i, obj) {
			var k = Object.getOwnPropertyNames(obj)[0];
			items.push({ id: String(k), name: obj[k] });
		});
		if(!items.length) return raw;
		/* Auswahl, die ISPConfig ohne Umsortierung treffen würde */
		var isEdit = parseInt($('#pageForm input[name="id"]').val() || '0', 10) > 0;
		var cur = String(sel.value), coreSel = items[0].id;
		if(isEdit) {
			for(var n = 0; n < items.length; n++) if(items[n].id === cur) coreSel = cur;
		}
		var ordered = arrange(items, t, serverOf(items, ms ? ms[1] : null));
		var out = [];
		for(var i = 0; i < ordered.length; i++) {
			var e = {};
			e[ordered[i].id] = ordered[i].label;
			out.push(e);
		}
		j.phpversion = out;
		PV.pending = /^\d+$/.test(coreSel) ? coreSel : null;
		return JSON.stringify(j);
	};
};

if(!PV.registered) {
	PV.registered = true;
	$.ajaxPrefilter(function(o) {
		if(window.ISPCPhpVersions && window.ISPCPhpVersions.prefilter) window.ISPCPhpVersions.prefilter(o);
	});
}

/* läuft vor dem change-Handler von select2 (der wird erst nach diesem Skript gebunden) */
$('#server_php_id').off('change.phpversions').on('change.phpversions', function() {
	if(PV.pending === null) return;
	var p = PV.pending;
	PV.pending = null;
	if(this.value !== p && $(this).find('option[value="' + p + '"]').length) this.value = p;
});

applyDom();
