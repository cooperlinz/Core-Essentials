/* Plugin Manager */
(function () {
	'use strict';
	var C = window.CE_PM, list = document.querySelector('[data-pm-list]');
	if (!C || !list) return;
	var $ = function (s, r) { return (r || document).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
	var I = function (n) { return '<svg class="ce-i" viewBox="0 0 24 24" aria-hidden="true">' + (C.icons[n] || '') + '</svg>'; };
	var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
	var rows = function () { return $$('.ce-pm__row', list); };
	var live = document.createElement('div');
	live.className = 'screen-reader-text'; live.setAttribute('aria-live', 'polite'); document.body.appendChild(live);
	var say = function (t) { live.textContent = ''; setTimeout(function () { live.textContent = t; }, 30); };

	var delay = function (ms) { return new Promise(function (res) { setTimeout(res, ms); }); };
	/*
	 * While WordPress updates a plugin it puts the whole site in maintenance mode, and every request gets a 503
	 * "Briefly unavailable" page. Such a request never ran, so it is safe to send again: wait and retry for up
	 * to three minutes. onWait lets the row say what is happening. Other 502/503/504s and dropped connections
	 * are marked e.gateway: the host stopped waiting, but the work may still be going on.
	 */
	function post(action, data, onWait) {
		var started = Date.now();
		function once() {
			var b = new FormData();
			b.append('action', 'ce_pm_' + action); b.append('nonce', C.nonce);
			Object.keys(data || {}).forEach(function (k) {
				var v = data[k];
				if (Array.isArray(v)) v.forEach(function (x) { b.append(k + '[]', x); }); else b.append(k, v);
			});
			return fetch(C.ajax, { method: 'POST', body: b, credentials: 'same-origin' }).then(function (r) {
				return r.text().then(function (t) {
					var maint = r.status === 503 && (!!r.headers.get('Retry-After') || /maintenance/i.test(t));
					if (maint && Date.now() - started < 180000) {
						if (onWait) onWait();
						return delay(3000).then(once);
					}
					var j; try { j = JSON.parse(t.slice(t.indexOf('{'))); } catch (e) { j = null; }
					if (!j) {
						var e1 = new Error(maint ? 'WordPress has been in maintenance mode for over 3 minutes. Wait a few minutes, then reload this page.' : r.ok ? 'Unexpected response from the server.' : 'The server returned an error (' + r.status + ').');
						e1.status = r.status; e1.gateway = !maint && [500, 502, 503, 504, 520, 522, 524].indexOf(r.status) > -1;
						throw e1;
					}
					if (!j.success) { var e2 = new Error((j.data && j.data.message) || 'That didn’t work.'); e2.data = j.data; throw e2; }
					return j.data;
				});
			}, function () {
				var e3 = new Error('The connection to your site was interrupted.'); e3.status = 0; e3.gateway = true; throw e3;
			});
		}
		return once();
	}

	/*
	 * Updates and rollbacks keep running on the server when the host's gateway gives up (big plugins can take
	 * longer than its limit). Ask how the job ended, every few seconds, for up to ten minutes.
	 */
	function longJob(action, data, r, label) {
		var job = Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
		data.job = job;
		var waiting = function () { msg(r, 'WordPress is finishing an update. Waiting…'); };
		return post(action, data, waiting).catch(function (e) {
			if (!e.gateway) throw e;
			msg(r, 'Your host stopped waiting, but the ' + label + ' carries on. Checking on it…');
			var until = Date.now() + 600000, unknown = 0;
			return (function check() {
				return delay(4000).then(function () {
					return post('status', { job: job }, waiting).then(function (st) {
						if (st.state === 'done') return st.data;
						if (st.state === 'failed') throw new Error((st.data && st.data.message) || 'That didn’t work.');
						if (st.state === 'unknown' && ++unknown >= 3) throw new Error('The ' + label + ' didn’t report back. Reload this page to see which version is installed.');
						if (Date.now() > until) throw new Error('The ' + label + ' is taking very long. Reload this page in a few minutes to see how it went.');
						return check();
					}, function (e2) {
						if (!e2.gateway || Date.now() > until) throw e2;
						return check();
					});
				});
			})();
		});
	}

	/* -------------------------------------------------- filters, search, sort */
	var show = 'all', q = '', sort = 'name';
	function apply() {
		var n = 0;
		rows().forEach(function (r) {
			var ok = (show === 'all' || (show === 'active' && r.dataset.active === '1') || (show === 'inactive' && r.dataset.active !== '1') || (show === 'updates' && r.dataset.update === '1')) && (!q || r.dataset.q.indexOf(q) > -1);
			r.hidden = !ok; if (ok) n++;
		});
		$('[data-pm-empty]').hidden = n > 0;
		var key = { front: function (r) { return -parseFloat(r.dataset.front); }, mem: function (r) { return -parseInt(r.dataset.mem, 10); }, size: function (r) { return -parseInt(r.dataset.size, 10); }, status: function (r) { return r.dataset.active === '1' ? 0 : 1; } }[sort];
		var all = rows().sort(function (a, b) {
			var d = key ? key(a) - key(b) : 0;
			return d || a.dataset.name.localeCompare(b.dataset.name, undefined, { sensitivity: 'base' });
		});
		all.forEach(function (r) { list.appendChild(r); });
		pickSync();
	}
	$$('input[name="pm-show"]').forEach(function (i) { i.addEventListener('change', function () { show = i.value; apply(); }); });
	var qi = $('[data-pm-q]'), qt;
	qi.addEventListener('input', function () { clearTimeout(qt); qt = setTimeout(function () { q = qi.value.trim().toLowerCase(); apply(); }, 80); });
	$('[data-pm-sort]').addEventListener('change', function (e) { sort = e.target.value; apply(); });
	function counts() {
		var a = rows().filter(function (r) { return r.dataset.active === '1'; }).length, t = rows().length, u = rows().filter(function (r) { return r.dataset.update === '1'; }).length;
		var m = { all: t, active: a, inactive: t - a, updates: u };
		$$('input[name="pm-show"]').forEach(function (i) { i.nextElementSibling.querySelector('em').textContent = m[i.value]; });
	}

	/* --------------------------------------------------------------- refresh */
	/*
	 * The server sends fresh numbers and fresh rows; each idle row is swapped in place, keeping its selection
	 * and any message on it. Rows that are busy are left alone. New plugins appear, deleted ones go.
	 */
	var stats = $('[data-pm-stats]'), refreshing = null, again = false, lastFresh = Date.now();
	function paint(d) {
		if (d.stats) stats.innerHTML = d.stats;
		var seen = {};
		rows().forEach(function (r) {
			var f = r.dataset.file, html = d.rows[f];
			seen[f] = true;
			if (html == null) { if (!r.classList.contains('is-busy')) r.remove(); return; }
			if (r.classList.contains('is-busy')) return;
			var t = document.createElement('template'); t.innerHTML = html.trim();
			var n = t.content.firstElementChild, m = r.querySelector('.ce-pm__msg');
			n.querySelector('[data-pm-pick]').checked = r.querySelector('[data-pm-pick]').checked;
			if (m) n.appendChild(m);
			r.replaceWith(n);
		});
		Object.keys(d.rows).forEach(function (f) {
			if (seen[f]) return;
			var t = document.createElement('template'); t.innerHTML = d.rows[f].trim();
			list.appendChild(t.content.firstElementChild);
		});
		lastFresh = Date.now();
		counts(); apply();
	}
	function refresh(action) {
		if (refreshing) { again = true; return refreshing; }
		refreshing = post(action || 'rows', {}).then(paint, function (e) { say(e.message); throw e; }).finally(function () {
			refreshing = null;
			if (again) { again = false; refresh(); }
		});
		return refreshing;
	}
	var soon;
	function refreshSoon() { clearTimeout(soon); soon = setTimeout(function () { if (!$$('.ce-pm__row.is-busy', list).length) refresh().catch(function () {}); else refreshSoon(); }, 600); }
	// Back on this tab after a while (an update made elsewhere, say): bring the screen up to date quietly.
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden && Date.now() - lastFresh > 60000 && !$$('.ce-pm__row.is-busy', list).length) refresh().catch(function () {});
	});

	/* ------------------------------------------------------------- selection */
	var bulk = $('[data-pm-bulk]'), all = $('[data-pm-all]');
	bulk.hidden = false;
	function picked() { return rows().filter(function (r) { return !r.hidden && r.querySelector('[data-pm-pick]').checked; }); }
	function pickSync() {
		var p = picked(), vis = rows().filter(function (r) { return !r.hidden; });
		rows().forEach(function (r) { r.classList.toggle('is-picked', r.querySelector('[data-pm-pick]').checked && !r.hidden); });
		$('[data-pm-count]').textContent = p.length ? p.length + ' selected' : 'Select all';
		all.checked = p.length > 0 && p.length === vis.length;
		all.indeterminate = p.length > 0 && p.length < vis.length;
		$$('[data-pm-bulk-act]').forEach(function (b) {
			var a = b.dataset.pmBulkAct, n = p.filter(function (r) {
				return a === 'activate' ? r.dataset.active !== '1' : a === 'deactivate' ? r.dataset.active === '1' : a === 'update' ? r.dataset.update === '1' : true;
			}).length;
			b.disabled = !n;
			b.lastChild.textContent = (a === 'delete' ? (p.some(function (r) { return r.dataset.active === '1'; }) ? 'Deactivate and delete' : 'Delete') : { activate: 'Activate', deactivate: 'Deactivate', update: 'Update' }[a]) + (n && p.length > 1 ? ' (' + n + ')' : '');
		});
	}
	all.addEventListener('change', function () { rows().forEach(function (r) { if (!r.hidden) r.querySelector('[data-pm-pick]').checked = all.checked; }); pickSync(); });
	list.addEventListener('change', function (e) { if (e.target.matches('[data-pm-pick]')) pickSync(); });

	/* ------------------------------------------------------------ row state */
	function msg(r, text, kind) {
		var m = r.querySelector('.ce-pm__msg');
		if (!text) { if (m) m.remove(); return; }
		if (!m) { m = document.createElement('p'); m.className = 'ce-pm__msg'; r.appendChild(m); }
		m.className = 'ce-pm__msg' + (kind ? ' is-' + kind : '');
		m.innerHTML = I(kind === 'bad' ? 'circle-alert' : kind === 'ok' ? 'check' : 'loader-circle') + '<span>' + esc(text) + '</span>';
	}
	function setActive(r, on) {
		r.dataset.active = on ? '1' : '0';
		r.classList.toggle('is-active', on);
		r.querySelector('[data-pm-state]').textContent = on ? 'Active' : 'Inactive';
		var nm = r.dataset.name, pw = r.querySelector('[data-pm="toggle"]'), del = r.querySelector('[data-pm="delete"]');
		if (pw) { pw.classList.toggle('is-on', on); pw.setAttribute('aria-pressed', on); pw.dataset.tip = on ? 'Deactivate' : 'Activate'; pw.setAttribute('aria-label', (on ? 'Deactivate ' : 'Activate ') + nm); }
		if (del) { del.dataset.tip = on ? 'Deactivate and delete' : 'Delete'; del.setAttribute('aria-label', (on ? 'Deactivate and delete ' : 'Delete ') + nm); }
		var set = r.querySelector('a.ce-pm__ib'); if (set) set.hidden = !on;
		counts();
	}
	var saved = new WeakMap();
	function busy(r, b, on) {
		r.classList.toggle('is-busy', on);
		if (!b) return;
		b.classList.toggle('is-spin', on);
		if (on) { if (!saved.has(b)) saved.set(b, b.innerHTML); b.innerHTML = I('loader-circle'); } else if (saved.has(b)) { b.innerHTML = saved.get(b); saved.delete(b); }
	}
	var isSelf = function (r) { return r.dataset.file === C.self; };

	function toggle(r, on) {
		var b = r.querySelector('[data-pm="toggle"]');
		busy(r, b, true); msg(r, '');
		return post('toggle', { file: r.dataset.file, on: on ? 1 : 0 }, function () { msg(r, 'WordPress is finishing an update. Waiting…'); }).then(function (d) {
			var s = d.plugins[r.dataset.file] || {};
			busy(r, b, false); msg(r, ''); setActive(r, !!s.active);
			if (on && !s.active) msg(r, s.message || 'It could not be activated.', 'bad');
			say(r.dataset.name + (s.active ? ' activated' : ' deactivated'));
			if (isSelf(r) && !s.active) { location.href = location.pathname; return false; }
			refreshSoon();
			return s.active === on;
		}, function (e) { busy(r, b, false); msg(r, e.message, 'bad'); return false; });
	}
	function del(r) {
		var b = r.querySelector('[data-pm="delete"]');
		busy(r, b, true); msg(r, r.dataset.active === '1' ? 'Deactivating and deleting…' : 'Deleting…');
		return post('delete', { file: r.dataset.file }, function () { msg(r, 'WordPress is finishing an update. Waiting…'); }).then(function () {
			say(r.dataset.name + ' deleted');
			if (isSelf(r)) { location.href = location.pathname; return true; }
			r.classList.add('is-gone');
			setTimeout(function () { r.remove(); counts(); apply(); refreshSoon(); }, 300);
			return true;
		}, function (e) {
			busy(r, b, false);
			msg(r, e.message, 'bad');
			if (e.data && e.data.classic) r.querySelector('.ce-pm__msg span').insertAdjacentHTML('beforeend', ' <a href="' + esc(e.data.classic) + '">Open</a>');
			return false;
		});
	}
	function update(r) {
		var b = r.querySelector('[data-pm="update"]');
		busy(r, b, true); msg(r, 'Keeping a copy of this version, then updating…');
		return longJob('update', { file: r.dataset.file }, r, 'update').then(function (d) {
			busy(r, b, false);
			if (d.rolled_back) {
				msg(r, 'Version ' + d.rolled_back.bad + ' caused a critical error, so ' + d.rolled_back.back + ' was put back. Your site kept working.', 'bad');
			} else {
				msg(r, 'Updated from ' + d.from + ' to ' + d.version + '. The site still loads.', 'ok');
				r.dataset.update = '0'; r.classList.remove('has-update');
				var u = r.querySelector('[data-pm-upd]'); if (u) u.remove();
				if (b) b.remove();
			}
			r.querySelector('.ce-pm__ver').textContent = d.version;
			if (d.backups && !r.querySelector('[data-pm="rollback"]')) {
				var info = r.querySelector('[data-pm="info"]');
				info.insertAdjacentHTML('afterend', '<button type="button" class="ce-pm__ib" data-pm="rollback" aria-label="Roll back ' + esc(r.dataset.name) + '" data-tip="Roll back">' + I('history') + '</button>');
			}
			counts(); pickSync(); say(r.dataset.name + ' updated'); refreshSoon();
			return true;
		}, function (e) { busy(r, b, false); msg(r, e.message, 'bad'); return false; });
	}

	/* --------------------------------------------------------- confirm dialog */
	var dlg = $('[data-pm-confirm]');
	function confirmIt(title, body, ok) {
		return new Promise(function (res) {
			if (!dlg.showModal) { res(window.confirm(title + '\n\n' + body)); return; }
			$('[data-pm-ct]').textContent = title; $('[data-pm-cb]').textContent = body; $('[data-pm-cok]').textContent = ok;
			dlg.returnValue = '';
			dlg.addEventListener('close', function h() { dlg.removeEventListener('close', h); res(dlg.returnValue === 'ok'); });
			dlg.showModal(); $('[data-pm-cok]').focus();
		});
	}

	/* ------------------------------------------------------------ info sheet */
	var sheet = $('[data-pm-sheet]'), sb = $('[data-pm-sheet-body]');
	$('[data-pm-close]').addEventListener('click', function () { sheet.close(); });
	sheet.addEventListener('click', function (e) { if (e.target === sheet) sheet.close(); });
	var num = function (n) { return n >= 1e6 ? Math.round(n / 1e5) / 10 + 'M+' : n >= 1e3 ? Math.round(n / 1e3) + 'K+' : String(n); };
	var ms = function (p) { return p ? (p[0] < 10 ? p[0].toFixed(1) : Math.round(p[0])) + ' ms' : '—'; };
	function info(r, focusRollback) {
		var icon = r.querySelector('.ce-pm__icon').innerHTML;
		sb.innerHTML = '<div class="ce-pm__banner is-none"></div><div class="ce-pm__sb"><div class="ce-pm__sh"><span class="ce-pm__icon">' + icon + '</span><div><h3 id="ce-pm-st">' + esc(r.dataset.name) + '</h3><p>Loading details…</p></div></div></div>';
		sheet.showModal();
		post('info', { file: r.dataset.file }).then(function (d) {
			var o = d.org || {}, f = [];
			f.push(['Version', d.version + (d.new ? ' → ' + d.new : '')]);
			f.push(['Status', d.active ? 'Active' : 'Inactive']);
			f.push(['Load time (site)', ms(d.front)]);
			f.push(['Load time (admin)', ms(d.admin)]);
			f.push(['Size', d.size]);
			if (o.installs) f.push(['Active installs', num(o.installs)]);
			if (o.ratings) f.push(['Rating', (o.rating / 20).toFixed(1) + ' / 5 (' + num(o.ratings) + ')']);
			if (o.tested) f.push(['Tested up to', 'WordPress ' + o.tested]);
			if (d.requires.php || o.php) f.push(['Needs PHP', d.requires.php || o.php]);
			if (o.updated) f.push(['Last updated', String(o.updated).split(' ')[0]]);
			var h = '<div class="ce-pm__banner' + (o.banner ? '' : ' is-none') + '"' + (o.banner ? ' style="background-image:url(&quot;' + esc(o.banner) + '&quot;)"' : '') + '></div><div class="ce-pm__sb">';
			h += '<div class="ce-pm__sh"><span class="ce-pm__icon">' + icon + '</span><div><h3 id="ce-pm-st">' + esc(d.name) + '</h3><p>By ' + esc(d.author) + ' · <code>' + esc(d.path) + '</code></p></div></div>';
			h += '<div class="ce-pm__facts">' + f.map(function (x) { return '<div><span>' + esc(x[0]) + '</span><strong>' + esc(x[1]) + '</strong></div>'; }).join('') + '</div>';
			h += '<p class="ce-pm__about">' + esc(o.about || d.desc) + '</p>';
			if (C.canUpdate) {
				h += '<div class="ce-pm__sec" id="ce-pm-rb"><h4>Roll back</h4><div class="ce-pm__rb">';
				if (d.backups.length) {
					d.backups.forEach(function (b) { h += '<div><span><strong>' + esc(b.version) + '</strong> <small>kept ' + esc(b.when) + ' · ' + esc(b.size) + '</small></span><button type="button" class="ce-btn ce-btn--sm ce-btn--ghost" data-rb-id="' + esc(b.id) + '" data-rb-v="' + esc(b.version) + '">' + I('history') + ' Restore</button></div>'; });
				} else {
					h += '<div><small>No copies kept yet. Core keeps one automatically before every update.</small></div>';
				}
				var vs = (o.versions || []).filter(function (v) { return v !== d.version; });
				if (vs.length) h += '<div><span>Older version from WordPress.org</span><span class="ce-pm__rbsel"><select data-rb-org aria-label="Version">' + vs.map(function (v) { return '<option>' + esc(v) + '</option>'; }).join('') + '</select><button type="button" class="ce-btn ce-btn--sm ce-btn--ghost" data-rb-go>' + I('download') + ' Install</button></span></div>';
				h += '</div></div>';
			}
			h += '<div class="ce-pm__links">';
			if (d.slug) h += '<a class="ce-btn ce-btn--sm ce-btn--ghost" target="_blank" rel="noopener" href="https://wordpress.org/plugins/' + encodeURIComponent(d.slug) + '/">' + I('external-link') + ' WordPress.org</a>';
			if (d.uri) h += '<a class="ce-btn ce-btn--sm ce-btn--ghost" target="_blank" rel="noopener" href="' + esc(d.uri) + '">' + I('external-link') + ' Plugin site</a>';
			h += '</div></div>';
			sb.innerHTML = h;
			$$('[data-rb-id]', sb).forEach(function (b) { b.addEventListener('click', function () { rollback(r, { id: b.dataset.rbId }, b.dataset.rbV); }); });
			var go = $('[data-rb-go]', sb); if (go) go.addEventListener('click', function () { var v = $('[data-rb-org]', sb).value; rollback(r, { version: v }, v); });
			if (focusRollback) { var s = $('#ce-pm-rb', sb); if (s) { s.scrollIntoView({ block: 'nearest' }); var f1 = s.querySelector('button'); if (f1) f1.focus(); } }
		}, function (e) { sb.querySelector('.ce-pm__sh p').textContent = e.message; });
	}
	function rollback(r, data, v) {
		confirmIt('Go back to ' + v + '?', r.dataset.name + ' ' + r.querySelector('.ce-pm__ver').textContent + ' will be replaced with version ' + v + '. Its settings are kept.', 'Roll back').then(function (ok) {
			if (!ok) return;
			sheet.close(); busy(r, null, true); msg(r, 'Rolling back to ' + v + '…');
			data.file = r.dataset.file;
			longJob('rollback', data, r, 'rollback').then(function (d) {
				busy(r, null, false); msg(r, 'Rolled back from ' + d.from + ' to ' + d.version + '.', 'ok');
				r.querySelector('.ce-pm__ver').textContent = d.version; say(r.dataset.name + ' rolled back'); refreshSoon();
			}, function (e) { busy(r, null, false); msg(r, e.message, 'bad'); });
		});
	}

	/* ------------------------------------------------------------ row clicks */
	list.addEventListener('click', function (e) {
		var b = e.target.closest('button[data-pm]'); if (!b) return;
		var r = b.closest('.ce-pm__row'), a = b.dataset.pm, on = r.dataset.active === '1';
		if (a === 'info') info(r);
		else if (a === 'rollback') info(r, true);
		else if (a === 'update') update(r);
		else if (a === 'toggle') {
			if (on && isSelf(r)) confirmIt('Deactivate Core Essentials?', 'Everything it adds switches off until you activate it again. Your settings are kept.', 'Deactivate').then(function (ok) { if (ok) toggle(r, false); });
			else toggle(r, !on);
		} else if (a === 'delete') {
			confirmIt((on ? 'Deactivate and delete ' : 'Delete ') + r.dataset.name + '?', (on ? 'It’s switched off first, then its files are removed. ' : 'Its files are removed from your site. ') + 'Some plugins also remove their settings and data when deleted. This can’t be undone.', on ? 'Deactivate and delete' : 'Delete').then(function (ok) { if (ok) del(r); });
		}
	});

	/* ------------------------------------------------------------ bulk + all */
	function series(items, fn) {
		var i = 0, ok = 0;
		return new Promise(function (res) {
			(function next() {
				if (i >= items.length) { res(ok); return; }
				fn(items[i++]).then(function (x) { if (x) ok++; next(); }, next);
			})();
		});
	}
	$$('[data-pm-bulk-act]').forEach(function (b) {
		b.addEventListener('click', function () {
			var a = b.dataset.pmBulkAct, p = picked().filter(function (r) {
				return a === 'activate' ? r.dataset.active !== '1' : a === 'deactivate' ? r.dataset.active === '1' : a === 'update' ? r.dataset.update === '1' : true;
			});
			if (!p.length) return;
			var self = p.filter(isSelf); p = p.filter(function (r) { return !isSelf(r); }).concat(self); // Core last, so it can finish the run
			var go = function () {
				$$('[data-pm-bulk-act]').forEach(function (x) { x.disabled = true; });
				series(p, function (r) {
					r.querySelector('[data-pm-pick]').checked = false;
					return a === 'activate' ? toggle(r, true) : a === 'deactivate' ? toggle(r, false) : a === 'update' ? update(r) : del(r);
				}).then(function (n) { say(n + ' of ' + p.length + ' done'); pickSync(); });
			};
			if (a === 'delete') {
				var act = p.filter(function (r) { return r.dataset.active === '1'; }).length;
				var one = p.length === 1;
				confirmIt((act ? 'Deactivate and delete ' : 'Delete ') + (one ? p[0].dataset.name : p.length + ' plugins') + '?', (act ? (one ? 'It’s switched off first, then its files are removed. ' : act + ' of them ' + (act > 1 ? 'are' : 'is') + ' active and will be switched off first. ') : (one ? 'Its files are removed from your site. ' : 'Their files are removed from your site. ')) + 'This can’t be undone.', act ? 'Deactivate and delete' : 'Delete').then(function (ok) { if (ok) go(); });
			} else if (a === 'deactivate' && self.length) {
				confirmIt('Deactivate Core Essentials too?', 'It’s in your selection, so it goes last and this screen closes afterwards.', 'Deactivate').then(function (ok) { if (ok) go(); });
			} else go();
		});
	});
	stats.addEventListener('click', function (e) {
		var b = e.target.closest('button'); if (!b || b.disabled) return;
		if (b.matches('[data-pm-update-all]')) {
			var p = rows().filter(function (r) { return r.dataset.update === '1'; });
			b.disabled = true; b.textContent = 'Updating…';
			series(p, update).then(function (n) { say(n + ' of ' + p.length + ' updated'); refreshSoon(); });
		} else if (b.matches('[data-pm-check]')) {
			b.disabled = true; b.textContent = 'Checking…';
			refresh('check').then(function () {
				var n = rows().filter(function (r) { return r.dataset.update === '1'; }).length;
				say(n ? n + (n > 1 ? ' updates' : ' update') + ' available' : 'Everything is up to date');
			}, function (er) { b.disabled = false; b.textContent = 'Try again'; b.title = er.message; });
		} else if (b.matches('[data-pm-measure]')) {
			b.disabled = true; b.textContent = 'Measuring…';
			post('measure', {}).then(function (d) {
				var runs = [];
				for (var k = 0; k < 3; k++) d.urls.forEach(function (u) { runs.push(u + '&n=' + k + Date.now()); });
				return series(runs, function (u) { return fetch(u, { credentials: 'include', cache: 'no-store' }).then(function () { return true; }, function () { return false; }); });
			}).then(function () { return refresh(); }).then(function () { say('Load times measured'); }, function (er) { b.disabled = false; b.textContent = 'Try again'; b.title = er.message; say(er.message); });
		}
	});

	apply();
	if (C.stale) refresh('check').catch(function () {});
})();
