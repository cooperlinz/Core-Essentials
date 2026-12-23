/* Media Studio: the library grid (REST API). The image editor is media-editor.js. No dependencies. */
(function () {
  'use strict';
  var M = window.CE_MEDIA, root = document.getElementById('ce-ms');
  if (!M || !root) { return; }
  var I = M.icons || {};
  function ico(n) { return I[n] ? '<svg class="ce-i" viewBox="0 0 24 24" aria-hidden="true">' + I[n] + '</svg>' : ''; }
  function $(s, c) { return (c || document).querySelector(s); }
  function $$(s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function size(b) { if (!b) { return ''; } var u = ['B', 'KB', 'MB', 'GB'], i = 0; while (b >= 1024 && i < 3) { b /= 1024; i++; } return (i ? b.toFixed(b < 10 ? 1 : 0) : b) + ' ' + u[i]; }
  function toast(m) {
    if (window.CE_toast) { return window.CE_toast(m); }
    var t = document.createElement('div'); t.className = 'ce-toast'; t.setAttribute('role', 'status'); t.textContent = m; document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 2600);
  }
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* REST address for a path like "media?per_page=60". Sites without pretty permalinks use ?rest_route=, so a second "?" must become "&". */
  function rurl(path) {
    var base = M.rest, q = '', i = path.indexOf('?');
    if (i > -1) { q = path.slice(i + 1); path = path.slice(0, i); }
    var u = base + path;
    return q ? u + (u.indexOf('?') > -1 ? '&' : '?') + q : u;
  }
  function api(path, opt) {
    opt = opt || {};
    opt.credentials = 'same-origin';
    opt.headers = Object.assign({ 'X-WP-Nonce': M.restNonce }, opt.headers || {});
    return fetch(rurl(path), opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!r.ok) { throw new Error((j && j.message) || 'The request failed.'); }
        return { data: j, total: +r.headers.get('X-WP-Total') || 0, pages: +r.headers.get('X-WP-TotalPages') || 1 };
      });
    });
  }
  function ajax(data) {
    var f = data instanceof FormData ? data : Object.keys(data).reduce(function (fd, k) { fd.append(k, data[k]); return fd; }, new FormData());
    return fetch(M.ajax, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || 'Something went wrong.'); }
      return j.data;
    });
  }

  /* =========================================================== LIBRARY */
  var S = { page: 0, pages: 1, busy: false, items: {}, order: [], sel: [], last: null, focus: null, f: { search: '', kind: '', month: '', sort: 'date:desc', group: 'month' }, lastGroup: '' };
  var grid = $('.ms-grid', root), side = $('.ms-side', root), selbar = $('.ms-sel', root), more = $('.ms-more', root);

  var monthSel = $('[data-f=month]', root);
  (M.months || []).forEach(function (m) { var o = document.createElement('option'); o.value = m.v; o.textContent = m.l; monthSel.appendChild(o); });

  function thumb(it) {
    var d = it.media_details || {}, s = d.sizes || {};
    var pick = s.medium_large || s.medium || s.large || s.full;
    return it.media_type === 'image' ? ((pick && pick.source_url) || it.source_url) : '';
  }
  function name(it) { return (it.title && (it.title.raw != null ? it.title.raw : it.title.rendered)) || file(it); }
  function file(it) { return decodeURIComponent((it.source_url || '').split('/').pop().split('?')[0]); }
  function ext(it) { var f = file(it); return f.indexOf('.') > -1 ? f.split('.').pop().toUpperCase() : ''; }
  function fileIcon(it) { var t = it.mime_type || ''; return /^video/.test(t) ? 'file-video-camera' : /^audio/.test(t) ? 'file-music' : /zip|rar|tar|gz|7z/.test(t) ? 'file-archive' : 'file'; }
  function isImg(it) { return /^image\/(jpeg|png|webp|gif)$/.test(it.mime_type || ''); }
  function bust(u, it) { return it && it._v ? u + (u.indexOf('?') > -1 ? '&' : '?') + 'v=' + it._v : u; }

  function tile(it) {
    var t = document.createElement('div'), src = thumb(it);
    t.className = 'ms-tile'; t.tabIndex = 0; t.dataset.id = it.id; t.setAttribute('role', 'listitem');
    t.innerHTML = '<div class="ms-tile__img">' + (src ? '<img loading="lazy" decoding="async" alt="" src="' + esc(bust(src, it)) + '">' : '<span class="ms-tile__file">' + ico(fileIcon(it)) + '<b>' + esc(ext(it)) + '</b></span>') + '</div>' +
      '<button type="button" class="ms-tile__check" aria-label="Select">' + ico('check') + '</button>' +
      '<div class="ms-tile__name" title="' + esc(name(it)) + '">' + esc(name(it)) + '</div>';
    var img = $('img', t); if (img) { img.addEventListener('load', function () { t.classList.add('is-loaded'); }); img.addEventListener('error', function () { t.classList.add('is-loaded'); }); }
    return t;
  }
  function paintSel() {
    $$('.ms-tile', grid).forEach(function (t) { var id = +t.dataset.id; t.classList.toggle('is-sel', S.sel.indexOf(id) > -1); t.classList.toggle('is-focus', id === S.focus); });
    selbar.hidden = S.sel.length < 2;
    root.classList.toggle('is-selecting', S.sel.length > 0);
    $('.ms-sel__n', selbar).textContent = S.sel.length + ' selected';
  }

  function query() {
    var p = new URLSearchParams({ per_page: M.perPage, page: S.page, context: 'edit' }), so = S.f.sort.split(':');
    p.set('orderby', so[0]); p.set('order', so[1]);
    if (S.f.search) { p.set('search', S.f.search); p.set('ce_deep', 1); }
    if (/^(image|video|audio)$/.test(S.f.kind)) { p.set('media_type', S.f.kind); } else if (S.f.kind) { p.set('ce_kind', S.f.kind); }
    if (S.f.month) {
      var y = +S.f.month.slice(0, 4), m = +S.f.month.slice(5, 7), pad = function (n) { return (n < 10 ? '0' : '') + n; };
      p.set('after', y + '-' + pad(m) + '-01T00:00:00'); p.set('before', (m === 12 ? y + 1 : y) + '-' + pad(m === 12 ? 1 : m + 1) + '-01T00:00:00');
    }
    return 'media?' + p.toString();
  }
  var token = 0;
  function load(reset) {
    if (reset) { S.page = 0; S.pages = 1; S.order = []; S.lastGroup = ''; grid.innerHTML = ''; token++; S.sel = []; paintSel(); }
    if (S.busy || S.page >= S.pages) { return; }
    S.busy = true; S.page++; more.className = 'ms-more is-busy'; var my = token;
    if (S.page === 1) { grid.innerHTML = new Array(13).join('<div class="ms-tile ms-tile--ghost"><div class="ms-tile__img"></div><div class="ms-tile__name"></div></div>'); }
    api(query()).then(function (r) {
      if (my !== token) { return; }
      if (S.page === 1) { grid.innerHTML = ''; }
      S.pages = r.pages;
      var frag = document.createDocumentFragment();
      r.data.forEach(function (it, i) {
        S.items[it.id] = it; S.order.push(it.id);
        var g = groupOf(it); if (g && g.k !== S.lastGroup) { S.lastGroup = g.k; frag.appendChild(groupHead(g)); }
        var t = tile(it); t.style.animationDelay = Math.min(i, 24) * 14 + 'ms'; frag.appendChild(t);
      });
      grid.appendChild(frag);
      if (S.page === 1) { var hits = $('.ms-hits', root); if (hits) { hits.hidden = !S.f.search; hits.textContent = S.f.search ? (r.total === 1 ? '1 file matches' : (r.total || 0) + ' files match') + ' “' + S.f.search + '” in names, file names, alt text and captions' : ''; } }
      if (!S.order.length) { grid.innerHTML = '<div class="ms-empty">' + ico('image') + '<strong>' + (S.f.search || S.f.kind || S.f.month ? 'Nothing matches' : 'Your library is empty') + '</strong><span>' + (S.f.search || S.f.kind || S.f.month ? 'Try a different search or filter.' : 'Drop files here, or use Upload.') + '</span></div>'; }
      paintSel();
    }).catch(function (e) { grid.innerHTML = '<div class="ms-empty"><strong>Could not load the library</strong><span>' + esc(e.message) + '</span></div>'; })
      .then(function () { S.busy = false; more.className = 'ms-more'; if (my === token) { check(); } });
  }
  function check() { if (more.getBoundingClientRect().top < innerHeight + 600) { load(false); } }
  if ('IntersectionObserver' in window) { new IntersectionObserver(function (e) { if (e[0].isIntersecting) { load(false); } }, { rootMargin: '600px' }).observe(more); } else { addEventListener('scroll', check, { passive: true }); }

  /* grouping by upload date */
  function dayKey(d) { return d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate(); }
  function groupOf(it) {
    var by = S.f.group, f = S.f.sort.split(':')[0];
    if (!by || (f !== 'date' && f !== 'modified')) { return null; }
    var d = new Date((f === 'modified' ? it.modified : it.date) || it.date), now = new Date(), y = new Date(now); y.setDate(now.getDate() - 1);
    if (isNaN(d)) { return null; }
    if (by === 'day') {
      var k = dayKey(d);
      return { k: k, l: k === dayKey(now) ? 'Today' : k === dayKey(y) ? 'Yesterday' : d.toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long', year: d.getFullYear() === now.getFullYear() ? undefined : 'numeric' }) };
    }
    return { k: d.getFullYear() + '-' + d.getMonth(), l: d.toLocaleDateString(undefined, { month: 'long', year: 'numeric' }) };
  }
  function groupHead(g) { var h = document.createElement('div'); h.className = 'ms-group'; h.dataset.g = g.k; h.setAttribute('role', 'listitem'); var t = document.createElement('h3'); t.textContent = g.l; h.appendChild(t); return h; }

  /* type filters */
  var kinds = $('.ms-kinds', root);
  if (kinds) {
    kinds.addEventListener('click', function (e) {
      var b = e.target.closest('[data-kind]'); if (!b) { return; }
      $$('[data-kind]', kinds).forEach(function (x) { x.setAttribute('aria-checked', x === b); });
      S.f.kind = b.dataset.kind; closeSide(); load(true);
    });
    kinds.insertAdjacentHTML('afterend', '<p class="ms-hits" hidden aria-live="polite"></p>');
  }
  try { var gs = localStorage.getItem('ce-ms-group'); if (gs !== null) { S.f.group = gs; $('[data-f=group]', root).value = gs; } } catch (e) { /* private mode */ }

  var deb;
  $$('[data-f]', root).forEach(function (c) {
    c.addEventListener(c.type === 'search' ? 'input' : 'change', function () {
      S.f[c.dataset.f] = c.value; clearTimeout(deb);
      if (c.dataset.f === 'group') { try { localStorage.setItem('ce-ms-group', c.value); } catch (e) { /* private mode */ } } deb = setTimeout(function () { closeSide(); load(true); }, c.type === 'search' ? 280 : 0);
    });
  });
  var zoom = $('.ms-zoom', root);
  function setZoom() { root.style.setProperty('--ms-size', zoom.value + 'px'); try { localStorage.setItem('ce-ms-zoom', zoom.value); } catch (e) { /* private mode */ } }
  try { zoom.value = localStorage.getItem('ce-ms-zoom') || zoom.value; } catch (e) { /* private mode */ }
  zoom.addEventListener('input', setZoom); setZoom();

  /* selection */
  grid.addEventListener('click', function (e) {
    var t = e.target.closest('.ms-tile'); if (!t || t.classList.contains('ms-tile--ghost')) { return; }
    var id = +t.dataset.id, toggle = e.metaKey || e.ctrlKey || !!e.target.closest('.ms-tile__check');
    if (e.shiftKey && S.last) {
      var a = S.order.indexOf(S.last), b = S.order.indexOf(id), r = S.order.slice(Math.min(a, b), Math.max(a, b) + 1);
      r.forEach(function (x) { if (S.sel.indexOf(x) < 0) { S.sel.push(x); } });
    } else if (toggle) {
      var k = S.sel.indexOf(id); if (k > -1) { S.sel.splice(k, 1); } else { S.sel.push(id); }
      S.last = id;
    } else { S.sel = [id]; S.last = id; openSide(id); }
    paintSel();
  });
  grid.addEventListener('dblclick', function (e) { var t = e.target.closest('.ms-tile'); if (t && M.editor && isImg(S.items[t.dataset.id])) { edit(+t.dataset.id); } });
  grid.addEventListener('keydown', function (e) {
    var t = e.target.closest('.ms-tile'); if (!t) { return; }
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); t.click(); }
    if (/^Arrow/.test(e.key)) {
      e.preventDefault(); var all = $$('.ms-tile:not(.ms-tile--ghost)', grid), i = all.indexOf(t), cols = Math.max(1, Math.round(grid.clientWidth / t.offsetWidth));
      var n = all[i + ({ ArrowRight: 1, ArrowLeft: -1, ArrowDown: cols, ArrowUp: -cols })[e.key]]; if (n) { n.focus(); }
    }
    if ((e.key === 'Delete' || e.key === 'Backspace') && S.sel.length && M.canDelete) { e.preventDefault(); remove(S.sel.slice()); }
  });
  document.addEventListener('keydown', function (e) {
    if (document.querySelector('.mse')) { return; }
    if (e.key === 'Escape') { if (S.sel.length) { S.sel = []; paintSel(); } closeSide(); }
    if ((e.metaKey || e.ctrlKey) && e.key === 'a' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) { e.preventDefault(); S.sel = S.order.slice(); paintSel(); }
  });

  /* bulk bar */
  selbar.insertAdjacentHTML('beforeend',
    (M.duplicate ? '<button type="button" class="ce-btn ce-btn--ghost ce-btn--sm" data-b="dup">' + ico('copy') + 'Duplicate</button>' : '') +
    (M.canDelete ? '<button type="button" class="ce-btn ce-btn--danger ce-btn--sm" data-b="del">' + ico('trash-2') + 'Delete</button>' : '') +
    '<button type="button" class="ce-btn ce-btn--ghost ce-btn--sm" data-b="none">Clear selection</button>');
  selbar.addEventListener('click', function (e) {
    var b = e.target.closest('[data-b]'); if (!b) { return; }
    if (b.dataset.b === 'none') { S.sel = []; paintSel(); }
    if (b.dataset.b === 'del') { remove(S.sel.slice()); }
    if (b.dataset.b === 'dup') { duplicate(S.sel.slice()); }
  });

  function remove(ids) {
    if (!window.confirm(ids.length === 1 ? 'Delete this file permanently? It will be removed from any posts that use it.' : 'Delete ' + ids.length + ' files permanently?')) { return; }
    var done = 0, failed = 0;
    ids.reduce(function (p, id) {
      return p.then(function () {
        return api('media/' + id + '?force=true', { method: 'DELETE' }).then(function () {
          done++; var t = grid.querySelector('[data-id="' + id + '"]'); if (t) { t.classList.add('is-gone'); setTimeout(function () { t.remove(); }, 220); }
          S.order.splice(S.order.indexOf(id), 1); delete S.items[id]; if (S.focus === id) { closeSide(); }
        }, function () { failed++; });
      });
    }, Promise.resolve()).then(function () { S.sel = []; paintSel(); toast(done + (done === 1 ? ' file' : ' files') + ' deleted' + (failed ? ', ' + failed + ' could not be' : '')); });
  }
  function fetchItem(id) { return api('media/' + id + '?context=edit').then(function (r) { S.items[id] = r.data; return r.data; }); }
  function edit(id) {
    if (!window.CE_MEDIA_EDITOR) { return; }
    window.CE_MEDIA_EDITOR.open(id, { item: S.items[id], saved: function (n, mode, from) {
      S.items[n.id] = n;
      if (mode === 'copy') { insertTile(n, from); } else { replaceTile(n); }
      if (M.library !== false) { S.sel = [n.id]; openSide(n.id); }
    } });
  }
  function insertTile(it, after) {
    var t = tile(it), ref = after && grid.querySelector('[data-id="' + after + '"]');
    var empty = $('.ms-empty', grid); if (empty) { empty.remove(); }
    if (ref) { ref.after(t); S.order.splice(S.order.indexOf(after) + 1, 0, it.id); } else {
      var g = groupOf(it), first = grid.firstElementChild;
      if (g && first && first.classList.contains('ms-group') && first.dataset.g === g.k) { first.after(t); }
      else { grid.prepend(t); if (g) { grid.prepend(groupHead(g)); } }
      S.order.unshift(it.id);
    }
    t.classList.add('is-new'); return t;
  }
  function duplicate(ids) {
    var n = 0;
    ids.reduce(function (p, id) {
      return p.then(function () {
        return ajax({ action: 'ce_dup_media', nonce: M.dupNonce, id: id }).then(function (d) { return fetchItem(d.id); }).then(function (it) { insertTile(it, id); n++; });
      });
    }, Promise.resolve()).then(function () { toast(n === 1 ? 'Duplicated' : n + ' files duplicated'); }, function (e) { toast(e.message); });
  }
  function replaceTile(it) {
    var old = grid.querySelector('[data-id="' + it.id + '"]'); if (!old) { return; }
    var t = tile(it); t.classList.toggle('is-sel', old.classList.contains('is-sel')); t.classList.toggle('is-focus', old.classList.contains('is-focus')); old.replaceWith(t);
  }

  /* details panel */
  function closeSide() { S.focus = null; side.hidden = true; root.classList.remove('has-side'); paintSel(); }
  function field(label, key, val, multi) {
    return '<label class="ms-field"><span>' + label + '</span>' + (multi ? '<textarea rows="3" data-k="' + key + '">' + esc(val) + '</textarea>' : '<input type="text" data-k="' + key + '" value="' + esc(val) + '">') + '</label>';
  }
  function openSide(id) {
    var it = S.items[id]; if (!it) { return; }
    S.focus = id; side.hidden = false; root.classList.add('has-side');
    var d = it.media_details || {}, src = thumb(it), dims = d.width ? d.width + ' × ' + d.height : '';
    var date = new Date(it.date).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    side.innerHTML = '<div class="ms-side__in">' +
      '<button type="button" class="ms-side__x" aria-label="Close details">' + ico('x') + '</button>' +
      '<div class="ms-side__prev">' + (src ? '<img alt="" src="' + esc(bust(((d.sizes || {}).large || {}).source_url || it.source_url, it)) + '">' : '<span class="ms-tile__file">' + ico(fileIcon(it)) + '<b>' + esc(ext(it)) + '</b></span>') + '</div>' +
      '<h3 class="ms-side__name">' + esc(file(it)) + '</h3>' +
      '<p class="ms-side__meta">' + [it.mime_type, dims, size(d.filesize), date].filter(Boolean).map(esc).join(' · ') + (it.ce_edited ? ' · <span class="ce-badge ce-badge--blue">Edited</span>' : '') + '</p>' +
      '<div class="ms-side__acts">' +
      (M.editor && isImg(it) ? '<button type="button" class="ce-btn ce-btn--sm" data-s="edit">' + ico('wand-sparkles') + 'Edit image</button>' : '') +
      (M.duplicate ? '<button type="button" class="ce-btn ce-btn--ghost ce-btn--sm" data-s="dup">' + ico('copy') + 'Duplicate</button>' : '') +
      '<a class="ce-btn ce-btn--ghost ce-btn--sm" download href="' + esc(it.source_url) + '">' + ico('download') + 'Download</a>' +
      '</div>' +
      '<div class="ms-url"><input type="text" readonly value="' + esc(it.source_url) + '" aria-label="File URL"><button type="button" class="ce-btn ce-btn--ghost ce-btn--sm" data-s="copy">' + ico('link') + 'Copy</button></div>' +
      field('Title', 'title', name(it)) +
      (it.media_type === 'image' ? field('Alt text', 'alt_text', it.alt_text || '') + '<p class="ms-hint">Describe the image for people who cannot see it. Leave empty if it is purely decorative.</p>' : '') +
      field('Caption', 'caption', (it.caption && it.caption.raw) || '', true) +
      field('Description', 'description', (it.description && it.description.raw) || '', true) +
      '<p class="ms-saved" aria-live="polite"></p>' +
      '<div class="ms-side__foot">' +
      '<a href="' + esc(M.postEdit + it.id) + '">Open attachment page</a>' +
      (it.ce_edited ? '<button type="button" class="ce-linkbtn" data-s="restore">' + ico('history') + 'Restore original</button>' : '') +
      (M.canDelete ? '<button type="button" class="ce-linkbtn ce-danger" data-s="del">Delete permanently</button>' : '') +
      '</div></div>';
    paintSel();
  }
  var saveT;
  side.addEventListener('input', function (e) {
    var k = e.target.dataset.k; if (!k || !S.focus) { return; }
    var id = S.focus, body = {}, msg = $('.ms-saved', side); body[k] = e.target.value; msg.textContent = '';
    clearTimeout(saveT);
    saveT = setTimeout(function () {
      msg.textContent = 'Saving…';
      api('media/' + id + '?context=edit', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
        .then(function (r) { S.items[id] = r.data; msg.textContent = 'Saved'; if (k === 'title') { var n = grid.querySelector('[data-id="' + id + '"] .ms-tile__name'); if (n) { n.textContent = name(r.data); } } })
        .catch(function (er) { msg.textContent = er.message; });
    }, 500);
  });
  side.addEventListener('click', function (e) {
    var b = e.target.closest('[data-s], .ms-side__x'); if (!b) { return; }
    if (b.classList.contains('ms-side__x')) { return closeSide(); }
    var id = S.focus, a = b.dataset.s;
    if (a === 'edit') { edit(id); }
    if (a === 'dup') { duplicate([id]); }
    if (a === 'del') { remove([id]); }
    if (a === 'copy') { var inp = $('.ms-url input', side); inp.select(); (navigator.clipboard ? navigator.clipboard.writeText(inp.value) : Promise.resolve(document.execCommand('copy'))).then(function () { toast('Link copied'); }); }
    if (a === 'restore') {
      if (!window.confirm('Go back to the original image? The Studio edit will be removed.')) { return; }
      ajax({ action: 'ce_media_restore', nonce: M.nonce, id: id }).then(function () { return fetchItem(id); }).then(function (it) { it._v = Date.now(); replaceTile(it); openSide(id); toast('Original restored'); }, function (er) { toast(er.message); });
    }
  });

  /* uploads: a queue (three at a time) with a panel that shows each file and the whole batch in real time */
  var Q = { list: [], active: 0, max: 3, panel: null, t0: 0, hide: 0 };
  function panel() {
    if (Q.panel) { return Q.panel; }
    var p = document.createElement('section');
    p.className = 'ms-upp'; p.setAttribute('aria-label', 'Uploads');
    p.innerHTML = '<header><div class="ms-upp__t"><strong data-upt>Uploading</strong><span data-ups></span></div><button type="button" class="ms-upp__ib" data-upmin aria-label="Minimize" aria-expanded="true">' + ico('chevron-down') + '</button><button type="button" class="ms-upp__ib" data-upx aria-label="Close" hidden>' + ico('x') + '</button></header><div class="ms-upp__bar"><i data-upbar></i></div><ul class="ms-upp__list" data-uplist></ul>';
    root.appendChild(p);
    p.querySelector('[data-upmin]').addEventListener('click', function () { var m = p.classList.toggle('is-min'); this.setAttribute('aria-expanded', !m); });
    p.querySelector('[data-upx]').addEventListener('click', function () { closePanel(); });
    p.querySelector('[data-uplist]').addEventListener('click', function (e) {
      var b = e.target.closest('[data-upa]'); if (!b) { return; }
      var j = Q.list[+b.closest('li').dataset.i]; if (!j) { return; }
      if (b.dataset.upa === 'cancel') { if (j.x) { j.x.abort(); } else { j.state = 'cancelled'; paintJob(j); next(); } }
      if (b.dataset.upa === 'retry') { j.state = 'queued'; j.loaded = 0; j.err = ''; paintJob(j); next(); }
    });
    Q.panel = p; return p;
  }
  function closePanel() { if (!Q.panel) { return; } Q.list.forEach(function (j) { if (j.url) { URL.revokeObjectURL(j.url); } }); Q.panel.remove(); Q.panel = null; Q.list = []; }
  function paintJob(j) {
    var li = j.li, pc = j.f.size ? Math.min(100, Math.round(j.loaded / j.f.size * 100)) : 0;
    li.className = 'ms-upj is-' + j.state;
    li.querySelector('i').style.width = (j.state === 'done' ? 100 : j.state === 'saving' ? 100 : pc) + '%';
    li.querySelector('[data-st]').textContent = { queued: 'Waiting', sending: pc + '% · ' + size(j.loaded) + ' of ' + size(j.f.size), saving: 'Processing…', done: 'Uploaded', failed: j.err || 'Failed', canceled: 'Canceled' }[j.state];
    li.querySelector('[data-upa]').outerHTML = j.state === 'failed' ? '<button type="button" class="ms-upp__ib" data-upa="retry" aria-label="Retry ' + esc(j.f.name) + '">' + ico('rotate-cw') + '</button>' : j.state === 'queued' || j.state === 'sending' ? '<button type="button" class="ms-upp__ib" data-upa="cancel" aria-label="Cancel ' + esc(j.f.name) + '">' + ico('x') + '</button>' : '<span data-upa></span>';
    summary();
  }
  function summary() {
    if (!Q.panel) { return; }
    var tot = 0, got = 0, done = 0, bad = 0, live = 0;
    Q.list.forEach(function (j) {
      if (j.state === 'cancelled') { return; }
      tot += j.f.size; got += j.state === 'done' || j.state === 'saving' ? j.f.size : j.loaded;
      if (j.state === 'done') { done++; } else if (j.state === 'failed') { bad++; } else { live++; }
    });
    var n = Q.list.filter(function (j) { return j.state !== 'cancelled'; }).length, secs = (Date.now() - Q.t0) / 1000, rate = secs > 0.5 ? got / secs : 0;
    var left = rate ? Math.max(0, (tot - got) / rate) : 0;
    Q.panel.querySelector('[data-upbar]').style.width = (tot ? Math.round(got / tot * 100) : 0) + '%';
    Q.panel.querySelector('[data-upt]').textContent = live ? 'Uploading ' + n + (n === 1 ? ' file' : ' files') + (done ? ' · ' + done + ' done' : '') : bad ? done + ' uploaded, ' + bad + ' failed' : (done === 1 ? '1 file uploaded' : done + ' files uploaded');
    Q.panel.querySelector('[data-ups]').textContent = live ? size(got) + ' of ' + size(tot) + (rate ? ' · ' + size(rate) + '/s' + (left > 2 ? ' · about ' + (left < 60 ? Math.ceil(left) + ' s' : Math.ceil(left / 60) + ' min') + ' left' : '') : '') : size(tot);
    Q.panel.classList.toggle('is-done', !live);
    Q.panel.querySelector('[data-upx]').hidden = !!live;
    clearTimeout(Q.hide);
    if (!live && !bad && n) { Q.hide = setTimeout(closePanel, 5000); }
  }
  function next() {
    while (Q.active < Q.max) {
      var j = Q.list.filter(function (x) { return x.state === 'queued'; })[0];
      if (!j) { break; }
      send(j);
    }
    summary();
  }
  function send(j) {
    Q.active++; j.state = 'sending'; j.loaded = 0; paintJob(j);
    var x = new XMLHttpRequest(), fd = new FormData(); fd.append('file', j.f, j.f.name); j.x = x;
    x.open('POST', rurl('media?context=edit')); x.setRequestHeader('X-WP-Nonce', M.restNonce); x.withCredentials = true;
    x.upload.onprogress = function (e) { if (e.lengthComputable) { j.loaded = Math.min(j.f.size, e.loaded / e.total * j.f.size); paintJob(j); } };
    x.upload.onload = function () { if (j.state === 'sending') { j.state = 'saving'; paintJob(j); } };
    var end = function () { j.x = null; Q.active--; next(); };
    x.onload = function () {
      var r = {}; try { r = JSON.parse(x.responseText); } catch (er) { /* not JSON */ }
      if (x.status >= 200 && x.status < 300 && r.id) {
        j.state = 'done'; S.items[r.id] = r;
        if (!S.f.search && !S.f.month && (!S.f.kind || S.f.kind === r.media_type || S.f.kind === kindOf(r))) { insertTile(r); }
        bump(kindOf(r));
        var th = thumb(r); if (th && !j.url) { j.li.querySelector('.ms-upj__img').innerHTML = '<img alt="" src="' + esc(th) + '">'; }
      } else { j.state = 'failed'; j.err = (r && r.message) ? String(r.message).replace(/<[^>]+>/g, '') : 'Upload failed (' + x.status + ')'; }
      paintJob(j); end();
    };
    x.onerror = function () { j.state = 'failed'; j.err = 'Connection lost'; paintJob(j); end(); };
    x.onabort = function () { j.state = 'cancelled'; paintJob(j); end(); };
    x.send(fd);
  }
  function kindOf(r) {
    var m = r.mime_type || '';
    return /^image\//.test(m) ? 'image' : /^video\//.test(m) ? 'video' : /^audio\//.test(m) ? 'audio' : /zip|rar|7z|gzip|x-tar/.test(m) ? 'archives' : /pdf|msword|officedocument|ms-|opendocument|rtf|^text\//.test(m) ? 'documents' : '';
  }
  function bump(k) {
    (k ? ['', k] : ['']).forEach(function (x) {
      var b = kinds && kinds.querySelector('[data-kind="' + x + '"] em'); if (!b) { return; }
      b.textContent = ((parseInt(b.textContent.replace(/[^\d]/g, ''), 10) || 0) + 1).toLocaleString(); b.parentNode.classList.remove('is-empty');
    });
  }
  function upload(files) {
    var p = panel(), ul = p.querySelector('[data-uplist]');
    if (!Q.list.some(function (j) { return j.state === 'queued' || j.state === 'sending' || j.state === 'saving'; })) { Q.t0 = Date.now(); }
    p.classList.remove('is-min', 'is-done');
    Array.prototype.forEach.call(files, function (f) {
      var j = { f: f, state: 'queued', loaded: 0, err: '' }, li = document.createElement('li');
      j.url = /^image\/(jpeg|png|gif|webp|avif|svg\+xml)$/.test(f.type) && f.size < 30 * 1048576 ? URL.createObjectURL(f) : '';
      li.dataset.i = Q.list.length;
      li.innerHTML = '<span class="ms-upj__img">' + (j.url ? '<img alt="" src="' + j.url + '">' : ico(/^video/.test(f.type) ? 'film' : /^audio/.test(f.type) ? 'music' : 'file')) + '</span><span class="ms-upj__b"><b title="' + esc(f.name) + '">' + esc(f.name) + '</b><span class="ms-upj__p"><i></i></span><small data-st></small></span><span data-upa></span>';
      j.li = li; Q.list.push(j); ul.appendChild(li);
      if (M.maxUpload && f.size > M.maxUpload) { j.state = 'failed'; j.err = 'Too large (limit ' + size(M.maxUpload) + ')'; }
      paintJob(j);
    });
    next();
  }
  $('.ms-upload input', root).addEventListener('change', function () { upload(this.files); this.value = ''; });
  var drop = $('.ms-drop', root), depth = 0;
  function hasFiles(e) { return e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') > -1; }
  document.addEventListener('dragenter', function (e) { if (hasFiles(e) && !document.querySelector('.mse')) { depth++; drop.hidden = false; } });
  document.addEventListener('dragleave', function (e) { if (hasFiles(e)) { depth = Math.max(0, depth - 1); if (!depth) { drop.hidden = true; } } });
  document.addEventListener('dragover', function (e) { if (hasFiles(e)) { e.preventDefault(); } });
  document.addEventListener('drop', function (e) { if (hasFiles(e) && !document.querySelector('.mse')) { e.preventDefault(); depth = 0; drop.hidden = true; upload(e.dataTransfer.files); } });

  if (M.library !== false) { load(true); }

  if (M.edit && window.CE_MEDIA_EDITOR) { edit(M.edit); }
})();
