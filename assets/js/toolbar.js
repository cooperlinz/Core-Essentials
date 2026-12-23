/* Essentials UI+ toolbar: customize (drag to reorder, show or hide), ⌘K command palette, appearance and cache tools. */
(function () {
  'use strict';
  var C = window.CE_TB;
  var bar = document.getElementById('wpadminbar');
  if (!C || !bar) { return; }
  var ql = bar.querySelector('.quicklinks'), b = document.body, desk = window.matchMedia('(min-width: 783px)');
  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function ico(n) { return C.icons[n] ? '<svg class="ce-tb-i" viewBox="0 0 24 24" aria-hidden="true">' + C.icons[n] + '</svg>' : ''; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;'); }
  function post(data) {
    var f = new FormData();
    Object.keys(data).forEach(function (k) { f.append(k, data[k]); });
    return fetch(C.ajax, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function toast(msg) {
    if (window.CE_toast) { window.CE_toast(msg); return; }
    var old = document.querySelector('.ce-toast'); if (old) { old.remove(); }
    var t = document.createElement('div'); t.className = 'ce-toast'; t.setAttribute('role', 'status'); t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(function () { t.style.transition = 'opacity .2s'; t.style.opacity = '0'; setTimeout(function () { t.remove(); }, 220); }, 2400);
  }

  /* ------------------------------------------------ appearance */
  var MODES = ['off', 'auto', 'on'], LABEL = { off: 'Light', auto: 'Auto (match system)', on: 'Dark' };
  function setMode(m) {
    C.mode = m;
    if (window.CECoreUI && window.CECoreUI.dark) {
      window.CECoreUI.dark.set(m, true); // admin: one shared switch (loads the stylesheet, saves the choice)
    } else {
      post({ action: 'ce_dark_pref', nonce: C.nonce, mode: m }); // front end: just remember it
    }
    var node = document.getElementById('wp-admin-bar-ce-dark');
    if (node) { node.classList.remove('is-off', 'is-auto', 'is-on'); node.classList.add('is-' + m); }
    Array.prototype.forEach.call(document.querySelectorAll('[data-ce-theme-label]'), function (s) { s.textContent = LABEL[m].split(' ')[0]; });
    toast('Appearance: ' + LABEL[m]);
  }
  function cycle() { setMode(MODES[(MODES.indexOf(C.mode) + 1) % MODES.length]); }

  function purge() {
    toast('Clearing the cache…');
    post({ action: 'ce_purge', nonce: C.purge }).then(function (r) {
      toast(r && r.success ? 'Cache cleared' + (r.data && r.data.removed ? ' (' + r.data.removed + ' pages)' : '') : 'Could not clear the cache');
    }, function () { toast('Could not clear the cache'); });
  }

  function run(id) {
    if (id === 'theme') { cycle(); return; }
    if (id === 'toolbar') { edit(); return; }
    if (id === 'palette') { palette(); return; }
    if (id === 'purge') { purge(); return; }
    if (id === 'wpcmd') { try { window.wp.data.dispatch('core/commands').open(); } catch (err) { /* not available */ } return; }
    var a = C.actions.filter(function (x) { return x.id === id; })[0];
    if (a && a.url) { location.href = a.url; }
  }
  document.addEventListener('ce:action', function (e) { run(e.detail); });

  bar.addEventListener('click', function (e) {
    if (editing) { e.preventDefault(); e.stopPropagation(); return; }
    var li = e.target.closest('#wp-admin-bar-ce-search, #wp-admin-bar-ce-dark, #wp-admin-bar-ce-purge');
    if (!li || e.metaKey || e.ctrlKey || e.shiftKey) { return; }
    e.preventDefault();
    if (li.id === 'wp-admin-bar-ce-search') { palette(); } else if (li.id === 'wp-admin-bar-ce-dark') { cycle(); } else { purge(); }
  }, true);

  /* Keep dropdowns on screen wherever an item has been moved to. */
  bar.addEventListener('mouseover', function (e) {
    var li = e.target.closest('.quicklinks > ul > li.menupop');
    if (!li) { return; }
    var sub = li.querySelector(':scope > .ab-sub-wrapper');
    if (!sub) { return; }
    requestAnimationFrame(function () {
      sub.classList.remove('ce-tb-flip');
      if (sub.getBoundingClientRect().right > window.innerWidth - 8) { sub.classList.add('ce-tb-flip'); }
    });
  });

  /* ------------------------------------------------ customize */
  var editing = false, sheet = null, snap = null, hidden = (C.hidden || []).slice(), drag = null, seq = [];
  function idOf(li) { return li.id.replace(/^wp-admin-bar-/, ''); }
  function tops() {
    return Array.prototype.filter.call(ql.querySelectorAll(':scope > ul > li'), function (li) { return li.id && C.skip.indexOf(idOf(li)) < 0; });
  }
  function shown(li) { return hidden.indexOf(idOf(li)) < 0; }
  function sequence() {
    return tops().map(function (li, i) { return { li: li, i: i, o: parseInt(getComputedStyle(li).order, 10) || 0 }; })
      .sort(function (a, z) { return a.o - z.o || a.i - z.i; }).map(function (x) { return x.li; });
  }
  function apply(list) {
    list.forEach(function (li, i) { li.style.order = i + 1; li.style.display = shown(li) ? 'list-item' : 'none'; });
  }
  function labelOf(li) {
    var id = idOf(li), k = C.items[id];
    if (k) { return k.label; }
    var a = li.querySelector(':scope > .ab-item'), t = a ? (a.getAttribute('aria-label') || a.textContent) : '';
    return (t || id).replace(/\d+/g, '').replace(/\s+/g, ' ').trim() || id;
  }
  function iconOf(li) { var k = C.items[idOf(li)]; return (k && k.icon) || (idOf(li).indexOf('flex') > -1 ? 'grip-horizontal' : 'layout-dashboard'); }

  function renderSheet() {
    var all = sequence();
    sheet.querySelector('.ce-tbs__grid').innerHTML = all.map(function (li) {
      return '<button type="button" class="ce-tbs__chip" data-id="' + esc(idOf(li)) + '" aria-pressed="' + shown(li) + '">' + ico(iconOf(li)) + '<span>' + esc(labelOf(li)) + '</span><i aria-hidden="true"></i></button>';
    }).join('');
  }
  function edit() {
    if (!desk.matches) { toast('Customize the toolbar on a larger screen.'); return; }
    if (editing) { return; }
    closePalette();
    unfit();
    editing = true;
    snap = { order: sequence().map(idOf), hidden: hidden.slice() };
    apply(sequence());
    b.classList.add('ce-tb-edit');
    sheet = document.createElement('div');
    sheet.className = 'ce-tbs'; sheet.setAttribute('role', 'dialog'); sheet.setAttribute('aria-label', 'Customize toolbar');
    sheet.innerHTML = '<h2>Customize toolbar</h2><p>Drag items in the toolbar to reorder them. Check what you want to see.</p><div class="ce-tbs__grid"></div>' +
      '<div class="ce-tbs__foot"><button type="button" data-do="reset">Restore defaults</button><button type="button" data-do="cancel">Cancel</button><button type="button" class="is-primary" data-do="done">Done</button></div>';
    document.body.appendChild(sheet);
    renderSheet();
    sheet.querySelector('.is-primary').focus();
    sheet.addEventListener('click', function (e) {
      var chip = e.target.closest('.ce-tbs__chip'), btn = e.target.closest('[data-do]');
      if (chip) {
        var id = chip.getAttribute('data-id'), i = hidden.indexOf(id);
        if (i > -1) { hidden.splice(i, 1); } else { hidden.push(id); }
        chip.setAttribute('aria-pressed', i > -1 ? 'true' : 'false');
        apply(sequence());
      } else if (btn) {
        var d = btn.getAttribute('data-do');
        if (d === 'reset') { post({ action: 'ce_tb_save', nonce: C.nonce, reset: 1 }).then(function () { location.reload(); }); }
        else { finish(d === 'done'); }
      }
    });
  }
  function finish(save) {
    if (!editing) { return; }
    editing = false;
    b.classList.remove('ce-tb-edit');
    if (sheet) { sheet.remove(); sheet = null; }
    requestAnimationFrame(fit);
    if (save) {
      post({ action: 'ce_tb_save', nonce: C.nonce, order: JSON.stringify(sequence().map(idOf)), hidden: JSON.stringify(hidden) })
        .then(function (r) { toast(r && r.success ? 'Toolbar saved' : 'Could not save the toolbar'); });
      return;
    }
    hidden = snap.hidden;
    var byId = {}; tops().forEach(function (li) { byId[idOf(li)] = li; });
    apply(snap.order.map(function (id) { return byId[id]; }).filter(Boolean));
    requestAnimationFrame(fit);
  }

  function flip(fn) {
    var before = seq.map(function (li) { return li.offsetLeft; });
    var list = seq.slice();
    fn();
    if (reduce) { return; }
    list.forEach(function (li, i) {
      if (drag && li === drag.li) { return; }
      var d = before[i] - li.offsetLeft;
      if (!d) { return; }
      li.style.transition = 'none'; li.style.transform = 'translateX(' + d + 'px)';
      void li.offsetWidth;
      li.style.transition = 'transform .18s cubic-bezier(.2,.8,.2,1)'; li.style.transform = '';
    });
  }
  ql.addEventListener('pointerdown', function (e) {
    if (!editing || e.button !== 0) { return; }
    var li = e.target.closest('.quicklinks > ul > li');
    if (!li || C.skip.indexOf(idOf(li)) > -1) { return; }
    e.preventDefault();
    seq = sequence();
    var base = li.offsetParent ? li.offsetParent.getBoundingClientRect().left : 0;
    drag = { li: li, base: base, grab: e.clientX - (base + li.offsetLeft) };
    li.classList.add('is-drag'); li.style.transition = 'none';
    li.setPointerCapture(e.pointerId);
  });
  ql.addEventListener('pointermove', function (e) {
    if (!drag) { return; }
    var li = drag.li, x = e.clientX, vis = seq.filter(shown), idx = 0;
    vis.forEach(function (o) { if (o !== li && drag.base + o.offsetLeft + o.offsetWidth / 2 < x) { idx++; } });
    var cur = vis.indexOf(li);
    if (idx !== cur) {
      flip(function () {
        vis.splice(cur, 1); vis.splice(idx, 0, li);
        seq = vis.concat(seq.filter(function (o) { return !shown(o); }));
        apply(seq);
      });
    }
    li.style.transform = 'translateX(' + (x - drag.grab - (drag.base + li.offsetLeft)) + 'px)';
  });
  function drop() {
    if (!drag) { return; }
    var li = drag.li;
    drag = null;
    li.classList.remove('is-drag');
    li.style.transition = reduce ? 'none' : 'transform .16s cubic-bezier(.2,.8,.2,1)';
    li.style.transform = '';
  }
  ql.addEventListener('pointerup', drop);
  ql.addEventListener('pointercancel', drop);

  /* Right-click an empty part of the toolbar, like macOS. Links keep their normal menu. */
  var ctx = null;
  function closeCtx() { if (ctx) { ctx.remove(); ctx = null; } }
  bar.addEventListener('contextmenu', function (e) {
    if (!desk.matches || editing || e.target.closest('a, input, .ab-sub-wrapper')) { return; }
    e.preventDefault(); closeCtx();
    ctx = document.createElement('div'); ctx.className = 'ce-ctx'; ctx.setAttribute('role', 'menu');
    ctx.innerHTML = '<button type="button" role="menuitem">Customize toolbar…</button>';
    ctx.style.left = Math.min(e.clientX, window.innerWidth - 210) + 'px'; ctx.style.top = (e.clientY + 2) + 'px';
    document.body.appendChild(ctx);
    ctx.querySelector('button').addEventListener('click', function () { closeCtx(); edit(); });
    ctx.querySelector('button').focus();
  });
  document.addEventListener('mousedown', function (e) { if (ctx && !ctx.contains(e.target)) { closeCtx(); } });

  /* ------------------------------------------------ command palette */
  var pal = null, pick = 0, results = [], menuIndex = null, token = 0, searchTimer = null;
  function recent() { try { return JSON.parse(localStorage.getItem('ce-pal-recent') || '[]'); } catch (e) { return []; } }
  function remember(it) {
    if (!it.url) { return; }
    try {
      var r = recent().filter(function (x) { return x.url !== it.url; });
      r.unshift({ label: it.label, url: it.url, icon: it.icon, sub: it.sub || '' });
      localStorage.setItem('ce-pal-recent', JSON.stringify(r.slice(0, 5)));
    } catch (e) { /* private mode */ }
  }
  function clean(el) {
    var c = el.cloneNode(true);
    Array.prototype.forEach.call(c.querySelectorAll('.awaiting-mod, .update-plugins, .screen-reader-text, .ce-tb-n'), function (n) { n.remove(); });
    return c.textContent.replace(/\s+/g, ' ').trim();
  }
  function index() {
    if (menuIndex) { return menuIndex; }
    menuIndex = [];
    if (!document.getElementById('adminmenu')) {
      /* On the live site: this person's admin menu, as remembered on their last admin visit. */
      (C.menu || []).forEach(function (m) { menuIndex.push({ label: m[0], url: m[1], icon: 'arrow-up-right', sub: 'Go to' }); });
      return menuIndex;
    }
    Array.prototype.forEach.call(document.querySelectorAll('#adminmenu > li.menu-top'), function (li) {
      var a = li.querySelector(':scope > a'), n = a && a.querySelector('.wp-menu-name');
      if (!a || !n) { return; }
      var name = clean(n);
      if (!name) { return; }
      menuIndex.push({ label: name, url: a.href, icon: 'arrow-up-right', sub: 'Go to' });
      Array.prototype.forEach.call(li.querySelectorAll('.wp-submenu a'), function (s) {
        var t = clean(s);
        if (t && t !== name && !/page=ce-setup$/.test(s.href)) { menuIndex.push({ label: name + ' › ' + t, url: s.href, icon: 'arrow-up-right', sub: 'Go to' }); }
      });
    });
    return menuIndex;
  }
  function score(q, it) {
    var hay = (it.label + ' ' + (it.keys || '')).toLowerCase(), i = hay.indexOf(q);
    if (i > -1) { return 200 - i - (it.label.length / 100); }
    var j = 0, gaps = 0, last = -1;
    for (var k = 0; k < hay.length && j < q.length; k++) { if (hay[k] === q[j]) { if (last > -1) { gaps += k - last - 1; } last = k; j++; } }
    return j === q.length ? 100 - gaps : -1;
  }
  function mark(label, q) {
    var i = q ? label.toLowerCase().indexOf(q) : -1;
    return i < 0 ? esc(label) : esc(label.slice(0, i)) + '<mark>' + esc(label.slice(i, i + q.length)) + '</mark>' + esc(label.slice(i + q.length));
  }
  function render(groups, q) {
    results = [];
    var h = '';
    groups.forEach(function (g) {
      if (!g.items.length) { return; }
      h += '<div class="ce-pal__h">' + esc(g.title) + '</div>';
      g.items.forEach(function (it) {
        h += '<button type="button" class="ce-pal__o" data-i="' + results.length + '" role="option">' + ico(it.icon) + '<span>' + mark(it.label, q) + '</span>' + (it.sub ? '<small>' + esc(it.sub) + '</small>' : '') + '</button>';
        results.push(it);
      });
    });
    var list = pal.querySelector('.ce-pal__list');
    list.innerHTML = h || '<div class="ce-pal__empty">' + (q ? 'Nothing found for “' + esc(q) + '”' : 'Start typing to search') + '</div>';
    pick = Math.min(pick, Math.max(0, results.length - 1));
    highlight();
  }
  function highlight() {
    Array.prototype.forEach.call(pal.querySelectorAll('.ce-pal__o'), function (o) {
      var on = +o.getAttribute('data-i') === pick;
      o.classList.toggle('is-on', on); o.setAttribute('aria-selected', on);
      if (on) { o.scrollIntoView({ block: 'nearest' }); }
    });
  }
  var content = [], extra = [];
  function update() {
    var q = pal.querySelector('input').value.trim().toLowerCase();
    var list = C.actions.slice();
    if (window.wp && wp.data && wp.data.dispatch && (function () { try { return !!wp.data.dispatch('core/commands'); } catch (err) { return false; } })()) {
      list.push({ id: 'wpcmd', label: 'WordPress commands…', icon: 'command', keys: 'core palette' });
    }
    var acts = list.map(function (a) { return { label: a.label, url: a.url, icon: a.icon, keys: a.keys, run: a.url ? '' : a.id, sub: a.url ? '' : 'Action' }; });
    if (!q) {
      pick = 0; content = []; extra = [];
      render([{ title: 'Recent', items: recent() }, { title: 'Actions', items: acts.slice(0, 7) }], '');
      return;
    }
    var rank = function (list, n) {
      return list.map(function (it) { return { it: it, s: score(q, it) }; }).filter(function (x) { return x.s >= 0; })
        .sort(function (a, z) { return z.s - a.s; }).slice(0, n).map(function (x) { return x.it; });
    };
    var all = function () { return [{ title: 'Actions', items: rank(acts, 5) }, { title: 'Go to', items: rank(index(), 7) }].concat(extra, [{ title: 'Content', items: content }]); };
    render(all(), q);
    clearTimeout(searchTimer);
    if (q.length < 2) { return; }
    var mine = ++token;
    searchTimer = setTimeout(function () {
      // Results from other plugins (ce_toolbar_sources), shown between screens and content.
      (C.sources || []).forEach(function (src) {
        fetch(src.url + (src.url.indexOf('?') > -1 ? '&' : '?') + 'q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { 'X-WP-Nonce': C.restNonce } })
          .then(function (r) { return r.ok ? r.json() : { groups: [] }; })
          .then(function (d) {
            if (mine !== token || !pal) { return; }
            (d.groups || []).forEach(function (g) {
              extra.push({ title: g.label, items: (g.items || []).map(function (it) { return { label: it.title, sub: it.meta, url: it.url, icon: src.icon }; }) });
            });
            var keep = pick;
            render(all(), q);
            pick = keep; highlight();
          }, function () {});
      });
      fetch(C.rest + (C.rest.indexOf('?') > -1 ? '&' : '?') + 'search=' + encodeURIComponent(q) + '&per_page=6&type=post&_fields=id,title,subtype', { credentials: 'same-origin', headers: { 'X-WP-Nonce': C.restNonce } })
        .then(function (r) { return r.ok ? r.json() : []; })
        .then(function (rows) {
          if (mine !== token || !pal) { return; }
          content = (rows || []).map(function (r) { return { label: (r.title || '(no title)').replace(/&#8217;/g, '’').replace(/&amp;/g, '&'), url: C.edit + r.id, icon: 'file-text', sub: r.subtype }; });
          var keep = pick;
          render(all(), q);
          pick = keep; highlight();
        }, function () {});
    }, 160);
  }
  function choose(i, newTab) {
    var it = results[i];
    if (!it) { return; }
    closePalette();
    if (it.run) { run(it.run); return; }
    remember(it);
    if (newTab) { window.open(it.url, '_blank', 'noopener'); } else { location.href = it.url; }
  }
  var lastFocus = null;
  function palette() {
    if (pal) { closePalette(); return; }
    if (editing) { return; }
    lastFocus = document.activeElement;
    pal = document.createElement('div');
    pal.className = 'ce-pal';
    pal.innerHTML = '<div class="ce-pal__box" role="dialog" aria-modal="true" aria-label="Search and commands"><label class="ce-pal__in">' + ico('search') +
      '<input type="text" placeholder="Search posts, screens and actions…" autocomplete="off" spellcheck="false" role="combobox" aria-expanded="true" aria-autocomplete="list"></label>' +
      '<div class="ce-pal__list" role="listbox"></div><div class="ce-pal__foot"><span><kbd>↑</kbd> <kbd>↓</kbd> to move</span><span><kbd>↵</kbd> to open</span><span><kbd>⌘↵</kbd> new tab</span><span><kbd>esc</kbd> to close</span></div></div>';
    document.body.appendChild(pal);
    var input = pal.querySelector('input');
    input.addEventListener('input', function () { pick = 0; content = []; extra = []; update(); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); if (results.length) { pick = (pick + (e.key === 'ArrowDown' ? 1 : -1) + results.length) % results.length; highlight(); } }
      else if (e.key === 'Enter') { e.preventDefault(); choose(pick, e.metaKey || e.ctrlKey); }
      else if (e.key === 'Escape') { e.preventDefault(); closePalette(); }
      else if (e.key === 'Tab') { e.preventDefault(); }
    });
    pal.addEventListener('mousedown', function (e) { if (e.target === pal) { closePalette(); } });
    pal.addEventListener('mousemove', function (e) { var o = e.target.closest('.ce-pal__o'); if (o && +o.getAttribute('data-i') !== pick) { pick = +o.getAttribute('data-i'); highlight(); } });
    pal.addEventListener('click', function (e) { var o = e.target.closest('.ce-pal__o'); if (o) { choose(+o.getAttribute('data-i'), e.metaKey || e.ctrlKey); } });
    update();
    input.focus();
  }
  function closePalette() {
    if (!pal) { return; }
    pal.remove(); pal = null; token++;
    if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
  }

  /* ------------------------------------------------ labels, avatar and keyboard access */
  function labelOf2(li) {
    var a = li.querySelector(':scope > .ab-item');
    if (!a) { return ''; }
    var t = a.getAttribute('title') || a.getAttribute('aria-label') || '';
    if (!t) { var img = a.querySelector('img[alt]:not([alt=""])'); if (img) { t = img.getAttribute('alt'); } }
    if (!t) { var c = a.cloneNode(true); Array.prototype.forEach.call(c.querySelectorAll('.ce-tb-n, .count, .awaiting-mod, .ab-sub-wrapper, kbd'), function (n) { n.remove(); }); t = c.textContent; }
    return t.replace(/\s+/g, ' ').trim();
  }
  /* Icon-led toolbar (front end): text that is not already in a label becomes an accessible label and a tooltip. */
  function iconify() {
    tops().concat(Array.prototype.slice.call(ql.querySelectorAll(':scope > ul > li#wp-admin-bar-ce-me'))).forEach(function (li) {
      var a = li.querySelector(':scope > .ab-item');
      if (!a) { return; }
      var name = labelOf2(li);
      if (name && !a.getAttribute('aria-label')) { a.setAttribute('aria-label', name); }
      if (name && !a.getAttribute('title')) { a.setAttribute('title', name); }
      if (C.admin) { return; }
      Array.prototype.forEach.call(a.childNodes, function (n) {
        if (n.nodeType === 3 && n.textContent.trim()) { var s = document.createElement('span'); s.className = 'ce-tb-sr'; s.textContent = n.textContent; a.replaceChild(s, n); }
      });
    });
  }
  var meLink = document.querySelector('#wp-admin-bar-ce-me > .ab-item'), meMenu = document.getElementById('ce-me-bar-menu');
  if (meLink && meMenu) {
    meLink.setAttribute('data-ce-me-trigger', 'down'); meLink.setAttribute('aria-controls', 'ce-me-bar-menu');
    meLink.setAttribute('aria-haspopup', 'menu'); meLink.setAttribute('aria-expanded', 'false'); meLink.setAttribute('role', 'button');
  }
  /* Dropdowns open on keyboard focus and on tap, not only on hover. */
  ql.addEventListener('focusin', function (e) { var li = e.target.closest('.quicklinks > ul > li.menupop'); if (li) { li.classList.add('hover'); } });
  ql.addEventListener('focusout', function (e) { var li = e.target.closest('.quicklinks > ul > li.menupop'); if (li && !li.contains(e.relatedTarget)) { li.classList.remove('hover'); } });

  /* ------------------------------------------------ overflow: what does not fit goes into More */
  var more = null;
  function moreItem() {
    if (more) { return more; }
    var ul = bar.querySelector('#wp-admin-bar-top-secondary') || ql.querySelector(':scope > ul');
    more = document.createElement('li');
    more.id = 'wp-admin-bar-ce-more'; more.className = 'menupop ce-tb-more'; more.hidden = true;
    more.innerHTML = '<button type="button" class="ab-item" aria-haspopup="menu" aria-expanded="false" aria-controls="ce-tb-more-menu" title="More">' + ico('menu') + '<span class="ce-tb-sr">More</span></button>' +
      '<div class="ab-sub-wrapper"><ul class="ab-submenu" id="ce-tb-more-menu" role="menu"></ul></div>';
    ul.appendChild(more);
    var btn = more.querySelector('button');
    btn.addEventListener('click', function (e) { e.preventDefault(); var on = !more.classList.contains('is-open'); more.classList.toggle('is-open', on); btn.setAttribute('aria-expanded', on); if (on) { var f = more.querySelector('.ab-submenu a'); if (f && e.detail === 0) { f.focus(); } } });
    document.addEventListener('mousedown', function (e) { if (!more.contains(e.target)) { more.classList.remove('is-open'); btn.setAttribute('aria-expanded', 'false'); } });
    more.addEventListener('keydown', function (e) { if (e.key === 'Escape') { more.classList.remove('is-open'); btn.setAttribute('aria-expanded', 'false'); btn.focus(); } });
    return more;
  }
  function iconHtml(li) {
    var a = li.querySelector(':scope > .ab-item'), i = a && a.querySelector('img, svg, .ab-icon');
    if (i) { var c = i.cloneNode(true); c.removeAttribute('id'); return c.outerHTML; }
    var k = C.items[idOf(li)];
    return ico((k && k.icon) || 'puzzle');
  }
  /* Search sits in the true middle of the bar, wherever the items on either side are, like Spotlight.
     When it has a flexible space on each side, those spaces are sized so the left and right groups balance. */
  function outer(li) { var st = getComputedStyle(li); return li.offsetWidth + parseFloat(st.marginLeft) + parseFloat(st.marginRight); }
  function middle() {
    var s = bar.querySelector('#wp-admin-bar-ce-search');
    if (!s || editing || !desk.matches || getComputedStyle(s).display === 'none') { return null; }
    var lis = Array.prototype.map.call(ql.querySelectorAll(':scope > ul > li'), function (li, i) { return { li: li, i: i, o: parseInt(getComputedStyle(li).order, 10) || 0 }; })
      .filter(function (x) { return getComputedStyle(x.li).display !== 'none'; })
      .sort(function (a, z) { return a.o - z.o || a.i - z.i; }).map(function (x) { return x.li; });
    var i = lis.indexOf(s), f1 = lis[i - 1], f2 = lis[i + 1];
    if (!f1 || !f2 || f1.className.indexOf('ce-tb-flex') < 0 || f2.className.indexOf('ce-tb-flex') < 0) { return null; }
    var cs = getComputedStyle(ql), c = { s: s, f1: f1, f2: f2, S: outer(s), L: 0, R: 0, pl: parseFloat(cs.paddingLeft), pr: parseFloat(cs.paddingRight) };
    lis.forEach(function (li, k) { if (k < i - 1) { c.L += outer(li); } else if (k > i + 1) { c.R += outer(li); } });
    return c;
  }
  function centre() {
    var c = middle();
    if (!c) { return; }
    var half = ql.clientWidth / 2 - c.S / 2;
    c.f1.style.flex = '0 0 ' + Math.max(8, half - c.pl - c.L) + 'px';
    c.f2.style.flex = '0 0 ' + Math.max(8, half - c.pr - c.R) + 'px';
  }
  function uncentre() {
    Array.prototype.forEach.call(ql.querySelectorAll(':scope > ul > li.ce-tb-flex'), function (li) { li.style.flex = ''; });
  }
  /* Room needed by the items themselves (flexible spaces at their minimum), not scrollWidth, which open dropdowns inflate. */
  function needed() {
    var c = middle();
    if (c) { return c.pl + c.pr + 2 * Math.max(c.L + 8, c.R + 8) + c.S; } // search stays centered: the wider side decides
    var cs = getComputedStyle(ql), sum = parseFloat(cs.paddingLeft) + parseFloat(cs.paddingRight);
    Array.prototype.forEach.call(ql.querySelectorAll(':scope > ul > li'), function (li) {
      var st = getComputedStyle(li);
      if (st.display === 'none') { return; }
      sum += (li.className.indexOf('ce-tb-flex') > -1 ? parseFloat(st.minWidth) || 8 : li.offsetWidth) + parseFloat(st.marginLeft) + parseFloat(st.marginRight);
    });
    return sum;
  }
  function tooWide() { return needed() > ql.clientWidth + 1; }
  function unfit() {
    uncentre();
    if (!more) { return; }
    Array.prototype.forEach.call(ql.querySelectorAll('.ce-tb-over'), function (li) { li.classList.remove('ce-tb-over'); });
    more.hidden = true; more.classList.remove('is-open');
  }
  function fit() {
    if (editing) { uncentre(); return; }
    unfit();
    if (!desk.matches || !tooWide()) { centre(); return; }
    var m = moreItem(); m.hidden = false;
    var keep = ['site-name', 'ce-search'], over = [];
    var list = sequence().filter(function (li) { return shown(li) && getComputedStyle(li).display !== 'none' && li.className.indexOf('ce-tb-flex') < 0 && keep.indexOf(idOf(li)) < 0; });
    while (tooWide() && list.length) {
      var li = list.pop(); li.classList.add('ce-tb-over'); over.unshift(li);
    }
    var h = '';
    over.forEach(function (li, i) {
      var a = li.querySelector(':scope > .ab-item'), href = a && a.getAttribute('href');
      h += '<li><a class="ab-item ce-tb-mi" role="menuitem" data-ce-proxy="' + esc(li.id) + '" href="' + esc(href && href !== '#' ? href : '#') + '">' + iconHtml(li) + '<span>' + esc(labelOf2(li) || labelOf(li)) + '</span></a></li>';
      Array.prototype.slice.call(li.querySelectorAll('.ab-submenu a'), 0, 8).forEach(function (s) {
        h += '<li class="ce-tb-sub"><a class="ab-item" role="menuitem" href="' + esc(s.getAttribute('href') || '#') + '"' + (s.target ? ' target="' + esc(s.target) + '"' : '') + '>' + esc(s.textContent.trim()) + '</a></li>';
      });
    });
    m.querySelector('.ab-submenu').innerHTML = h;
    centre();
  }
  bar.addEventListener('click', function (e) {
    var p = e.target.closest('[data-ce-proxy]');
    if (!p) { return; }
    var orig = document.getElementById(p.getAttribute('data-ce-proxy')), a = orig && orig.querySelector(':scope > .ab-item');
    if (more) { more.classList.remove('is-open'); }
    if (a && (p.getAttribute('href') === '#' || a.hasAttribute('data-ce-me-trigger'))) { e.preventDefault(); e.stopPropagation(); a.click(); }
  });
  var fitTimer = null;
  function refit() { cancelAnimationFrame(fitTimer); fitTimer = requestAnimationFrame(fit); }
  window.addEventListener('resize', refit);
  window.addEventListener('load', refit); // plugin icons and avatars that load late change widths
  if (document.fonts && document.fonts.ready) { document.fonts.ready.then(refit); }
  if (!/Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent)) {
    Array.prototype.forEach.call(bar.querySelectorAll('.ce-tb-q kbd'), function (k) { k.textContent = 'Ctrl K'; });
  }
  iconify();
  refit();

  /* ⌘K opens this palette everywhere except the block editor, whose own palette knows about blocks. */
  window.addEventListener('keydown', function (e) {
    if ((e.metaKey || e.ctrlKey) && !e.altKey && !e.shiftKey && (e.key === 'k' || e.key === 'K') && !b.classList.contains('block-editor-page')) {
      e.preventDefault(); e.stopImmediatePropagation(); palette();
    }
  }, true);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && editing) { e.preventDefault(); finish(true); return; }
    if (e.key === 'Escape') { closeCtx(); }
  });
  if (desk.addEventListener) { desk.addEventListener('change', function () { if (!desk.matches) { finish(false); } }); }
})();
