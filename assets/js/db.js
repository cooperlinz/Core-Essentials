/* Database Workspace (beta) */
(function () {
	'use strict';
	var C = window.CE_DB, root = document.querySelector('[data-ce-db]');
	if (!C || !root) return;
	var $ = function (s, r) { return (r || root).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || root).querySelectorAll(s)); };
	var I = function (n) { return '<svg class="ce-i" viewBox="0 0 24 24" aria-hidden="true">' + (C.icons[n] || '') + '</svg>'; };
	var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
	var size = function (b) { b = +b || 0; var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = 0; while (b >= 1024 && i < 4) { b /= 1024; i++; } return (i ? b.toFixed(b < 10 ? 1 : 0) : b) + ' ' + u[i]; };
	var n = function (x) { return (+x || 0).toLocaleString(); };
	var live = document.createElement('div'); live.className = 'screen-reader-text'; live.setAttribute('aria-live', 'polite'); document.body.appendChild(live);
	var say = function (t) { live.textContent = ''; setTimeout(function () { live.textContent = t; }, 30); };

	function post(action, data) {
		var b = new URLSearchParams(); b.append('action', 'ce_db_' + action); b.append('nonce', C.nonce);
		Object.keys(data || {}).forEach(function (k) { if (data[k] != null) b.append(k, data[k]); });
		return fetch(C.ajax, { method: 'POST', body: b, credentials: 'same-origin' }).then(function (r) {
			return r.text().then(function (t) {
				var j; try { j = JSON.parse(t.slice(t.indexOf('{'))); } catch (e) { throw new Error(r.ok ? 'Unexpected response from the server.' : 'The server returned an error (' + r.status + ').'); }
				if (!j.success) { var e2 = new Error((j.data && j.data.message) || 'That didn’t work.'); e2.data = j.data || {}; throw e2; }
				return j.data;
			});
		});
	}

	var S = { tables: C.tables, table: null, tab: 'rows', group: 'all', q: '', page: 1, per: 50, sort: '', dir: 'asc', rq: '', unlocked: +C.unlocked || 0, history: C.history || [], log: C.log || [] };
	var GROUPS = { all: 'All', wp: 'WordPress', ce: 'Essentials', plugin: 'Plugins' };

	/* ------------------------------------------------------------ skeleton */
	var o = C.overview;
	var big = (C.tables || []).reduce(function (a, t) { return (t.data + t.index) > ((a.data || 0) + (a.index || 0)) ? t : a; }, {});
	root.innerHTML =
		'<section class="ce-inst ce-db__inst" style="--tone:var(--a)" aria-label="Database overview"><div class="ce-inst__verdict"><div class="ce-inst__ring"><div class="ce-inst__big" data-ov="size">' + size(o.size) + '<small>' + n(o.tables) + ' tables · ' + n(o.rows) + ' rows</small></div></div>' +
		'<p class="ce-inst__say"><b>Beta.</b> Changes stay locked until you unlock them with your password. WordPress’s own tables can’t be dropped or altered here.</p></div>' +
		'<div class="ce-inst__grid">' +
		'<div class="ce-read ce-read--ok ce-read--mono"><span class="ce-read__k"><i></i>Server</span><span class="ce-read__v">' + esc(o.server) + '</span><span class="ce-read__s">' + esc(C.dbname || '') + '</span></div>' +
		'<div class="ce-read ce-read--mono"><span class="ce-read__k"><i></i>Largest table</span><span class="ce-read__v">' + esc(big.name || '—') + '</span><span class="ce-read__s">' + (big.name ? size(big.data + big.index) + ' · ' + n(big.rows) + ' rows' : '') + '</span></div>' +
		'<div class="ce-read ' + (o.autoload > 819200 ? 'ce-read--warn' : 'ce-read--ok') + '"><span class="ce-read__k"><i></i>Loads on every page</span><span class="ce-read__v">' + size(o.autoload) + '</span><span class="ce-read__s">' + (o.autoload > 819200 ? 'More than the 800 KB WordPress suggests' : 'Autoloaded options, within limits') + '</span></div>' +
		(C.cleanup ? '<a href="' + esc(C.cleanup) + '" ' : '<div ') + 'class="ce-read ' + (o.free > 5242880 ? 'ce-read--warn' : 'ce-read--ok') + '"><span class="ce-read__k"><i></i>Reclaimable</span><span class="ce-read__v">' + (o.server === 'SQLite' ? '—' : size(o.free)) + '</span><span class="ce-read__s">' + (C.cleanup ? 'Open Database Cleanup' : 'Free space inside tables') + '</span>' + (C.cleanup ? '</a>' : '</div>') +
		'</div></section>' +
		'<div class="ce-db__lock" data-lock></div>' +
		'<div class="ce-db__main">' +
		'<aside class="ce-db__side" aria-label="Tables"><label class="ce-db__find">' + I('search') + '<span class="screen-reader-text">Find a table</span><input type="search" placeholder="Find a table" data-tq></label>' +
		'<div class="ce-db__groups" role="radiogroup" aria-label="Show">' + Object.keys(GROUPS).map(function (g) { return '<button type="button" role="radio" data-g="' + g + '" aria-checked="' + (g === 'all') + '">' + GROUPS[g] + '</button>'; }).join('') + '</div>' +
		'<ul class="ce-db__tables" data-list></ul></aside>' +
		'<section class="ce-db__work" aria-live="off"><header class="ce-db__head" data-head></header>' +
		'<div class="ce-seg ce-db__tabs" role="radiogroup" aria-label="View"><label><input type="radio" name="ce-db-tab" value="rows" checked><span>' + I('rows-3') + 'Rows</span></label><label><input type="radio" name="ce-db-tab" value="structure"><span>' + I('columns-3') + 'Structure</span></label><label><input type="radio" name="ce-db-tab" value="sql"><span>' + I('terminal') + 'SQL</span></label></div>' +
		'<div class="ce-db__pane" data-pane="rows"></div><div class="ce-db__pane" data-pane="structure" hidden></div><div class="ce-db__pane" data-pane="sql" hidden></div>' +
		'</section></div>' +
		'<dialog class="ce-db__dlg" data-dlg><form method="dialog" data-dlgf></form></dialog>' +
		'<aside class="ce-db__cell" data-cell hidden aria-label="Value"><header><strong data-cell-t></strong><span><button type="button" class="ce-db__ib" data-cell-copy aria-label="Copy">' + I('copy') + '</button><button type="button" class="ce-db__ib" data-cell-x aria-label="Close">' + I('x') + '</button></span></header><div data-cell-b></div></aside>';

	/* --------------------------------------------------------------- tables */
	function listTables() {
		var max = Math.max.apply(null, S.tables.map(function (t) { return t.data + t.index; }).concat([1]));
		var q = S.q.toLowerCase(), h = '';
		S.tables.filter(function (t) { return (S.group === 'all' || t.group === S.group) && (!q || t.name.toLowerCase().indexOf(q) > -1); }).forEach(function (t) {
			var sz = t.data + t.index;
			h += '<li><button type="button" data-t="' + esc(t.name) + '" aria-current="' + (S.table === t.name) + '"><span class="ce-db__tn">' + (t.group === 'wp' ? I('wordpress') : t.group === 'ce' ? I('database') : I('puzzle')) + '<b>' + esc(t.short) + '</b></span><span class="ce-db__tm">' + n(t.rows) + (t.rows === 1 ? ' row' : ' rows') + (sz ? ' · ' + size(sz) : '') + '</span><i class="ce-db__tb"><u style="width:' + Math.max(2, Math.round(sz / max * 100)) + '%"></u></i></button></li>';
		});
		$('[data-list]').innerHTML = h || '<li class="ce-db__none">No tables match.</li>';
	}
	$('[data-tq]').addEventListener('input', function (e) { S.q = e.target.value; listTables(); });
	$$('[data-g]').forEach(function (b) { b.addEventListener('click', function () { S.group = b.dataset.g; $$('[data-g]').forEach(function (x) { x.setAttribute('aria-checked', x === b); }); listTables(); }); });
	$('[data-list]').addEventListener('click', function (e) { var b = e.target.closest('[data-t]'); if (b) pick(b.dataset.t); });

	function info(name) { return S.tables.filter(function (t) { return t.name === name; })[0]; }
	function pick(name) {
		S.table = name; S.page = 1; S.sort = ''; S.dir = 'asc'; S.rq = '';
		listTables();
		var t = info(name);
		$('[data-head]').innerHTML = '<div><h3>' + esc(t.name) + '</h3><p>' + (t.group === 'wp' ? '<span class="ce-db__chip is-wp">' + I('lock') + 'WordPress table</span>' : t.owner ? '<span class="ce-db__chip">' + esc(t.owner) + '</span>' : t.group === 'ce' ? '<span class="ce-db__chip">Essentials</span>' : '') + '<span>' + n(t.rows) + (t.rows === 1 ? ' row' : ' rows') + '</span>' + (t.data ? '<span>' + size(t.data) + ' data</span>' : '') + (t.index ? '<span>' + size(t.index) + ' indexes</span>' : '') + (t.engine ? '<span>' + esc(t.engine) + '</span>' : '') + '</p></div>';
		if (history.replaceState) { var u = new URL(location.href); u.searchParams.set('table', t.short); history.replaceState(null, '', u); }
		loadPane();
	}

	/* ----------------------------------------------------------------- tabs */
	$$('input[name="ce-db-tab"]').forEach(function (r) { r.addEventListener('change', function () { S.tab = r.value; $$('[data-pane]').forEach(function (p) { p.hidden = p.dataset.pane !== S.tab; }); loadPane(); }); });
	function loadPane() { if (S.tab === 'rows') rows(); else if (S.tab === 'structure') structure(); else sql(); }
	function loading(p) { p.innerHTML = '<div class="ce-db__load"><i></i><i></i><i></i><i></i></div>'; }
	function err(p, m) { p.innerHTML = '<p class="ce-db__err">' + I('circle-alert') + esc(m) + '</p>'; }

	/* ----------------------------------------------------------------- rows */
	var rowsT = 0;
	function rows() {
		var p = $('[data-pane="rows"]');
		if (!S.table) { p.innerHTML = '<p class="ce-db__hint">Pick a table to browse its rows.</p>'; return; }
		if (!$('[data-rq]', p)) {
			p.innerHTML = '<div class="ce-db__bar"><label class="ce-db__find">' + I('search') + '<span class="screen-reader-text">Search rows</span><input type="search" placeholder="Search this table" data-rq></label><label class="ce-db__per">Rows <select data-per><option>25</option><option selected>50</option><option>100</option><option>200</option></select></label><button type="button" class="ce-db__ib" data-reload aria-label="Reload">' + I('refresh-cw') + '</button></div><div data-grid></div><nav class="ce-db__pager" data-pager></nav>';
			$('[data-rq]', p).addEventListener('input', function (e) { clearTimeout(rowsT); rowsT = setTimeout(function () { S.rq = e.target.value.trim(); S.page = 1; fetchRows(); }, 250); });
			$('[data-per]', p).addEventListener('change', function (e) { S.per = +e.target.value; S.page = 1; fetchRows(); });
			$('[data-reload]', p).addEventListener('click', fetchRows);
		}
		$('[data-rq]', p).value = S.rq;
		fetchRows();
	}
	var seq = 0;
	function fetchRows() {
		var p = $('[data-pane="rows"]'), g = $('[data-grid]', p), mine = ++seq;
		g.classList.add('is-busy'); if (!g.innerHTML) loading(g);
		post('rows', { table: S.table, page: S.page, per: S.per, sort: S.sort, dir: S.dir, q: S.rq }).then(function (d) {
			if (mine !== seq) return;
			g.classList.remove('is-busy');
			g.innerHTML = grid(d.columns.map(function (c) { return c.name; }), d.rows, d.columns, true);
			var pages = Math.max(1, Math.ceil(d.total / d.per)), from = d.total ? (d.page - 1) * d.per + 1 : 0, to = Math.min(d.total, d.page * d.per);
			$('[data-pager]', p).innerHTML = '<span>' + (d.total ? n(from) + '–' + n(to) + ' of ' + n(d.total) : 'No rows' + (S.rq ? ' match' : '')) + '</span><span><button type="button" class="ce-db__ib" data-pg="-1" aria-label="Previous page"' + (d.page <= 1 ? ' disabled' : '') + '>' + I('chevron-left') + '</button><em>' + d.page + ' / ' + pages + '</em><button type="button" class="ce-db__ib" data-pg="1" aria-label="Next page"' + (d.page >= pages ? ' disabled' : '') + '>' + I('chevron-right') + '</button></span>';
			say(d.total + ' rows');
		}, function (e) { if (mine === seq) err(g, e.message); });
	}
	root.addEventListener('click', function (e) {
		var pg = e.target.closest('[data-pg]'); if (pg) { S.page += +pg.dataset.pg; fetchRows(); return; }
		var th = e.target.closest('th[data-sort]'); if (th) { var c = th.dataset.sort; S.dir = S.sort === c && S.dir === 'asc' ? 'desc' : 'asc'; S.sort = c; fetchRows(); return; }
		var td = e.target.closest('td[data-c]'); if (td) openCell(td);
	});

	var CELLS = [];
	function grid(cols, data, meta, sortable) {
		CELLS = data;
		if (!cols.length) return '<p class="ce-db__hint">No columns.</p>';
		var h = '<div class="ce-db__scroll" tabindex="0"><table class="ce-db__grid"><thead><tr>';
		cols.forEach(function (c, i) {
			var m = meta && meta[i], key = m && m.key === 'PRI';
			h += '<th scope="col"' + (sortable ? ' data-sort="' + esc(c) + '" aria-sort="' + (S.sort === c ? (S.dir === 'asc' ? 'ascending' : 'descending') : 'none') + '"' : '') + ' title="' + esc(m ? m.type : '') + '"><span>' + (key ? I('key-round') : '') + esc(c) + (sortable ? (S.sort === c ? (S.dir === 'asc' ? ' ↑' : ' ↓') : '') : '') + '</span></th>';
		});
		h += '</tr></thead><tbody>';
		if (!data.length) h += '<tr><td class="ce-db__empty" colspan="' + cols.length + '">Nothing here.</td></tr>';
		data.forEach(function (r, ri) {
			h += '<tr>';
			r.forEach(function (v, ci) { h += '<td data-c="' + ri + ':' + ci + '">' + cell(v) + '</td>'; });
			h += '</tr>';
		});
		return h + '</tbody></table></div>';
	}
	function cell(v) {
		if (v === null) return '<i class="ce-db__null">NULL</i>';
		if (typeof v === 'object') {
			if (v.m) return '<i class="ce-db__mask">' + I('lock') + 'hidden</i>';
			if (v.b) return '<i class="ce-db__null">binary · ' + size(v.b) + '</i>';
			v = v.v;
		}
		v = String(v);
		return esc(v.length > 120 ? v.slice(0, 120) + '…' : v);
	}
	var cellRaw = '';
	function openCell(td) {
		var rc = td.dataset.c.split(':'), v = CELLS[+rc[0]] && CELLS[+rc[0]][+rc[1]], th = td.closest('table').querySelectorAll('th')[+rc[1]];
		var box = $('[data-cell]'), b = $('[data-cell-b]');
		$('[data-cell-t]').textContent = th ? th.textContent.replace(/[↑↓]/g, '').trim() : '';
		if (v && typeof v === 'object' && (v.m || v.b)) { cellRaw = ''; b.innerHTML = '<p class="ce-db__hint">' + (v.m ? 'This value looks like a password, key or token, so it isn’t shown here.' : 'Binary data (' + size(v.b) + ').') + '</p>'; }
		else {
			var cut = v && typeof v === 'object' ? v.cut : 0; v = v && typeof v === 'object' ? v.v : v;
			cellRaw = v === null ? '' : String(v);
			var pretty = '';
			if (/^\s*[\[{]/.test(cellRaw)) { try { pretty = JSON.stringify(JSON.parse(cellRaw), null, 2); } catch (e) { pretty = ''; } }
			b.innerHTML = (v === null ? '<p class="ce-db__hint">NULL</p>' : '<pre>' + esc(pretty || cellRaw) + '</pre>') + (pretty ? '<p class="ce-db__hint">Shown formatted as JSON.</p>' : /^[aOs]:\d+:/.test(cellRaw) ? '<p class="ce-db__hint">Serialized PHP data.</p>' : '') + (cut ? '<p class="ce-db__hint">First 4,000 of ' + n(cut) + ' characters.</p>' : '');
		}
		box.hidden = false; $('[data-cell-x]').focus();
	}
	$('[data-cell-x]').addEventListener('click', function () { $('[data-cell]').hidden = true; });
	$('[data-cell-copy]').addEventListener('click', function () { if (navigator.clipboard) navigator.clipboard.writeText(cellRaw).then(function () { say('Copied'); }); });
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('[data-cell]').hidden && !$('[data-dlg]').open) $('[data-cell]').hidden = true; });

	/* ------------------------------------------------------------ structure */
	var cache = {};
	function structure() {
		var p = $('[data-pane="structure"]');
		if (!S.table) { p.innerHTML = '<p class="ce-db__hint">Pick a table to see its columns, indexes and insights.</p>'; return; }
		var t = S.table;
		loading(p);
		(cache[t] ? Promise.resolve(cache[t]) : post('table', { table: t }).then(function (d) { cache[t] = d; return d; })).then(function (d) {
			if (S.table !== t) return;
			var h = '<ul class="ce-db__notes">' + d.notes.map(function (x) {
				var ic = { warn: 'triangle-alert', ok: 'check', lock: 'lock', info: 'info' }[x.kind] || 'info';
				return '<li class="is-' + x.kind + '">' + I(ic) + '<span>' + esc(x.text) + (x.fix && C.cleanup ? ' <a href="' + esc(C.cleanup) + '">Clean up</a>' : '') + (x.fix === 'optimize' ? ' <button type="button" class="ce-db__lnk" data-fill="OPTIMIZE TABLE `' + esc(t) + '`">Optimise in SQL</button>' : '') + '</span></li>';
			}).join('') + '</ul>';
			h += '<h4>Columns <small>' + d.columns.length + '</small></h4><div class="ce-db__scroll"><table class="ce-db__grid ce-db__grid--s"><thead><tr><th>Name</th><th>Type</th><th>Null</th><th>Default</th><th>Extra</th></tr></thead><tbody>' + d.columns.map(function (c) {
				return '<tr><td><b>' + (c.key === 'PRI' ? I('key-round') : '') + esc(c.name) + '</b></td><td><code>' + esc(c.type) + '</code></td><td>' + (c.null ? 'Yes' : 'No') + '</td><td>' + (c.default === null ? '<i class="ce-db__null">NULL</i>' : esc(c.default)) + '</td><td>' + esc(c.extra) + '</td></tr>';
			}).join('') + '</tbody></table></div>';
			h += '<h4>Indexes <small>' + d.indexes.length + '</small></h4><ul class="ce-db__idx">' + d.indexes.map(function (x) { return '<li><b>' + esc(x.name) + '</b>' + (x.unique ? '<span class="ce-db__chip">unique</span>' : '') + '<code>' + esc(x.cols.join(', ')) + '</code></li>'; }).join('') + '</ul>';
			p.innerHTML = h;
		}, function (e) { err(p, e.message); });
	}

	/* ------------------------------------------------------------------ sql */
	var ed = null;
	function sql() {
		var p = $('[data-pane="sql"]');
		if (!ed) {
			p.innerHTML = '<div class="ce-db__ed"><label class="screen-reader-text" for="ce-db-sql">SQL</label><textarea id="ce-db-sql" spellcheck="false" autocapitalize="off" autocomplete="off" rows="6" data-sql></textarea>' +
				'<div class="ce-db__edbar"><button type="button" class="ce-btn" data-run>' + I('play') + 'Run <kbd>' + (/Mac/.test(navigator.platform) ? '⌘' : 'Ctrl') + ' ↵</kbd></button><select data-hist aria-label="Recent queries"><option value="">Recent queries</option></select><span class="ce-db__mode" data-mode></span></div></div>' +
				'<div data-out></div><details class="ce-db__log"><summary>' + I('history') + 'Change log</summary><div data-log></div></details>';
			ed = $('[data-sql]', p);
			ed.addEventListener('keydown', function (e) {
				if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') { e.preventDefault(); run(); }
				if (e.key === 'Tab' && !e.shiftKey && !e.altKey) { e.preventDefault(); var s = ed.selectionStart; ed.setRangeText('  ', s, ed.selectionEnd, 'end'); }
			});
			$('[data-run]', p).addEventListener('click', function () { run(); });
			$('[data-hist]', p).addEventListener('change', function (e) { if (e.target.value !== '') { ed.value = S.history[+e.target.value]; e.target.value = ''; ed.focus(); } });
			hist(); logList();
		}
		if (!ed.value && S.table) ed.value = 'SELECT *\nFROM `' + S.table + '`\nLIMIT 50';
		mode();
	}
	function hist() { var s = $('[data-hist]'); if (s) s.innerHTML = '<option value="">Recent queries</option>' + S.history.map(function (q, i) { return '<option value="' + i + '">' + esc(q.replace(/\s+/g, ' ').slice(0, 80)) + '</option>'; }).join(''); }
	function logList() {
		var l = $('[data-log]'); if (!l) return;
		l.innerHTML = S.log.length ? '<ul>' + S.log.map(function (x) { return '<li><code>' + esc(x.sql) + '</code><span>' + esc(x.user) + ' · ' + new Date(x.time * 1000).toLocaleString() + ' · ' + (x.error ? 'failed: ' + esc(x.error) : n(x.rows) + ' rows') + '</span></li>'; }).join('') + '</ul>' : '<p class="ce-db__hint">No changes made here yet.</p>';
	}
	function mode() {
		var m = $('[data-mode]'); if (!m) return;
		m.innerHTML = C.readonly ? I('shield-check') + 'Read-only on this site' : S.unlocked ? I('lock-open') + 'Changes unlocked' : I('shield-check') + 'Read-only · reads run in a safe sandbox';
		m.className = 'ce-db__mode' + (S.unlocked ? ' is-open' : '');
	}
	function run(token) {
		var q = ed.value.trim(), out = $('[data-out]');
		if (!q) { ed.focus(); return; }
		var btn = $('[data-run]'); btn.disabled = true;
		out.innerHTML = '<div class="ce-db__load"><i></i><i></i></div>';
		post('sql', { sql: q, confirm: token || '' }).then(function (d) {
			btn.disabled = false;
			if (S.history[0] !== q) { S.history = [q].concat(S.history.filter(function (x) { return x !== q; })).slice(0, 15); hist(); }
			if (d.kind === 'read') {
				out.innerHTML = '<p class="ce-db__res">' + I('check') + n(d.count) + ' row' + (d.count === 1 ? '' : 's') + ' · ' + d.ms + ' ms' + (d.note ? ' · ' + esc(d.note) : '') + '</p>' + grid(d.columns, d.rows, null, false);
				say(d.count + ' rows');
			} else if (d.kind === 'confirm') {
				out.innerHTML = '';
				ask(d.danger ? 'danger' : 'warn', d.verb === 'DELETE' ? 'Delete these rows?' : d.verb === 'UPDATE' ? 'Change these rows?' : 'Run this change?', d.text, d.verb === 'DELETE' ? 'Delete' : 'Run it', function () { run(d.token); });
			} else if (d.kind === 'done') {
				out.innerHTML = '<p class="ce-db__res is-ok">' + I('check') + 'Done: ' + n(d.affected) + ' row' + (d.affected === 1 ? '' : 's') + ' affected · ' + d.ms + ' ms' + (d.snapshot ? ' · <a href="' + esc(d.snapshot) + '">' + I('download') + 'Download the rows as they were</a>' : '') + '</p>';
				S.log = d.log || S.log; logList(); cache = {};
				post('tables', {}).then(function (t) { S.tables = t.tables; listTables(); });
				say('Done');
			}
		}, function (e) {
			btn.disabled = false;
			if (e.data && e.data.locked) { out.innerHTML = ''; unlock(function () { run(); }); return; }
			out.innerHTML = '<p class="ce-db__res is-bad">' + I(e.data && e.data.blocked ? 'shield-alert' : 'circle-alert') + '<span>' + esc(e.message) + '</span></p>';
		});
	}
	root.addEventListener('click', function (e) {
		var f = e.target.closest('[data-fill]'); if (!f) return;
		$$('input[name="ce-db-tab"]').forEach(function (r) { r.checked = r.value === 'sql'; });
		S.tab = 'sql'; $$('[data-pane]').forEach(function (p) { p.hidden = p.dataset.pane !== 'sql'; }); sql(); ed.value = f.dataset.fill; ed.focus();
	});

	/* ------------------------------------------------------- dialogs + lock */
	var dlg = $('[data-dlg]'), dlgf = $('[data-dlgf]'), onOk = null;
	function ask(kind, title, text, ok, fn) {
		dlgf.innerHTML = '<div class="ce-db__dlgi is-' + kind + '">' + I(kind === 'danger' ? 'triangle-alert' : 'shield-alert') + '</div><h3>' + esc(title) + '</h3><p>' + esc(text) + '</p><div class="ce-db__dlga"><button value="cancel" class="ce-btn ce-btn--ghost">Cancel</button><button value="ok" class="ce-btn' + (kind === 'danger' ? ' ce-btn--danger' : '') + '">' + esc(ok) + '</button></div>';
		onOk = fn; dlg.returnValue = ''; dlg.showModal(); dlgf.querySelector('[value="cancel"]').focus();
	}
	dlg.addEventListener('close', function () { if (dlg.returnValue === 'ok' && onOk) { var f = onOk; onOk = null; f(); } });
	function unlock(then) {
		if (C.readonly) return;
		dlgf.innerHTML = '<div class="ce-db__dlgi is-warn">' + I('lock-open') + '</div><h3>Unlock changes</h3><p>Enter your password to allow changes for 10 minutes. Reads never need this.</p><label class="ce-db__pw"><span class="screen-reader-text">Password</span><input type="password" autocomplete="current-password" placeholder="Your password" data-pw required></label><p class="ce-db__pwerr" data-pwerr hidden></p><div class="ce-db__dlga"><button value="cancel" class="ce-btn ce-btn--ghost" formnovalidate>Cancel</button><button value="ok" class="ce-btn" data-pwok>Unlock</button></div>';
		onOk = null; dlg.returnValue = ''; dlg.showModal(); $('[data-pw]', dlgf).focus();
		$('[data-pwok]', dlgf).addEventListener('click', function (e) {
			e.preventDefault();
			var pw = $('[data-pw]', dlgf); if (!pw.value) { pw.focus(); return; }
			e.target.disabled = true;
			post('unlock', { password: pw.value }).then(function (d) { dlg.close(); S.unlocked = d.unlocked; tick(); if (then) then(); }, function (er) { e.target.disabled = false; var m = $('[data-pwerr]', dlgf); m.hidden = false; m.textContent = er.message; pw.select(); });
		});
	}
	var tk = 0;
	function tick() {
		clearInterval(tk);
		var l = $('[data-lock]');
		function paint() {
			if (C.readonly) { l.innerHTML = '<span>' + I('shield-check') + '<b>Read-only.</b> CE_DB_READONLY is set in wp-config.php, so nothing can be changed here.</span>'; l.className = 'ce-db__lock'; return; }
			if (S.unlocked > 0) {
				var m = Math.floor(S.unlocked / 60), s = S.unlocked % 60;
				l.innerHTML = '<span>' + I('lock-open') + '<b>Changes unlocked</b> for ' + m + ':' + (s < 10 ? '0' : '') + s + '. Updates and deletes still show what they’ll change and ask first.</span><button type="button" class="ce-btn ce-btn--sm ce-btn--ghost" data-relock>' + I('lock') + 'Lock now</button>';
				l.className = 'ce-db__lock is-open';
			} else {
				l.innerHTML = '<span>' + I('shield-check') + '<b>Read-only.</b> You can browse and run SELECTs. Changes need your password.</span><button type="button" class="ce-btn ce-btn--sm ce-btn--ghost" data-unlock>' + I('lock-open') + 'Unlock changes</button>';
				l.className = 'ce-db__lock';
			}
			mode();
		}
		paint();
		if (S.unlocked > 0) tk = setInterval(function () { S.unlocked--; if (S.unlocked <= 0) { S.unlocked = 0; clearInterval(tk); } paint(); }, 1000);
	}
	root.addEventListener('click', function (e) {
		if (e.target.closest('[data-unlock]')) unlock();
		if (e.target.closest('[data-relock]')) post('lock', {}).then(function () { S.unlocked = 0; tick(); });
	});

	/* ---------------------------------------------------------------- start */
	listTables(); tick();
	var want = new URLSearchParams(location.search).get('table'), first = S.tables.filter(function (t) { return t.short === want; })[0] || S.tables.filter(function (t) { return t.short === 'posts'; })[0] || S.tables[0];
	if (first) pick(first.name); else loadPane();
})();
