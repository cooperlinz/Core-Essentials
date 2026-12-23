/* Google Fonts picker: search every family, choose one, and it is fetched once and kept on this site.
   Fields made by CE_Fonts::picker() work on their own; builders call CEFonts.open(anchor, { ... }). */
(function () {
  'use strict';
  var C = window.CE_FONTS || {}, pop = null, off = null, timer = 0, seq = 0;
  var CATS = [['', 'All'], ['Sans Serif', 'Sans'], ['Serif', 'Serif'], ['Display', 'Display'], ['Handwriting', 'Script'], ['Monospace', 'Mono']];
  function post(action, data) {
    var fd = new FormData(); fd.append('action', action); fd.append('nonce', C.nonce);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function css(url) {
    if (!url || document.querySelector('link[data-cef="' + url + '"]')) { return; }
    var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = url; l.setAttribute('data-cef', url); document.head.appendChild(l);
  }
  function el(t, c, h) { var e = document.createElement(t); if (c) { e.className = c; } if (h != null) { e.innerHTML = h; } return e; }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  function close() {
    if (!pop) { return; }
    pop.remove(); pop = null; document.removeEventListener('keydown', key, true); document.removeEventListener('mousedown', outside, true);
    window.removeEventListener('resize', close);
    if (off) { off.focus && off.focus(); off = null; }
  }
  function key(e) { if (e.key === 'Escape') { e.stopPropagation(); close(); } }
  function outside(e) { if (pop && !pop.contains(e.target) && !(off && off.contains(e.target))) { close(); } }

  /* o: { value, presets: {key: label}, prefix: 'gf:', onPick(value, label, family, stack) } */
  function open(anchor, o) {
    close(); off = anchor; o = o || {};
    var prefix = o.prefix == null ? 'gf:' : o.prefix, cat = '';
    pop = el('div', 'ce-fpop'); pop.setAttribute('role', 'dialog'); pop.setAttribute('aria-label', 'Choose a font');
    pop.innerHTML = '<div class="ce-fpop__top"><input type="search" class="ce-fpop__q" placeholder="Search Google Fonts" aria-label="Search fonts" autocomplete="off" spellcheck="false"></div>' +
      '<div class="ce-fpop__cats" role="radiogroup" aria-label="Style">' + CATS.map(function (c, i) { return '<button type="button" role="radio" data-c="' + c[0] + '" aria-checked="' + (i === 0) + '">' + c[1] + '</button>'; }).join('') + '</div>' +
      '<div class="ce-fpop__list" role="listbox"></div><p class="ce-fpop__msg" aria-live="polite"></p>';
    document.body.appendChild(pop);
    var q = pop.querySelector('.ce-fpop__q'), list = pop.querySelector('.ce-fpop__list'), msg = pop.querySelector('.ce-fpop__msg');
    var r = anchor.getBoundingClientRect(), w = Math.min(340, window.innerWidth - 16);
    pop.style.width = w + 'px'; pop.style.left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8)) + 'px';
    var below = window.innerHeight - r.bottom, up = below < 360 && r.top > below;
    pop.style.maxHeight = Math.min(440, (up ? r.top : below) - 16) + 'px';
    if (up) { pop.style.bottom = (window.innerHeight - r.top + 6) + 'px'; } else { pop.style.top = (r.bottom + 6) + 'px'; }

    function row(label, sub, sel, fn) {
      var b = el('button', 'ce-fpop__i' + (sel ? ' is-on' : ''), '<span>' + esc(label) + '</span>' + (sub ? '<small>' + esc(sub) + '</small>' : ''));
      b.type = 'button'; b.setAttribute('role', 'option'); b.setAttribute('aria-selected', !!sel); b.addEventListener('click', fn); return b;
    }
    function paint(fonts) {
      list.innerHTML = '';
      var term = q.value.trim().toLowerCase();
      if (!cat) {
        Object.keys(o.presets || {}).forEach(function (k) {
          if (term && o.presets[k].toLowerCase().indexOf(term) < 0) { return; }
          list.appendChild(row(o.presets[k], '', o.value === k, function () { done(k, o.presets[k], '', ''); }));
        });
      }
      fonts.forEach(function (f) {
        list.appendChild(row(f.family, f.cat, o.value === prefix + f.family, function () { pick(f.family); }));
      });
      if (!list.children.length) { list.appendChild(el('p', 'ce-fpop__none', 'No fonts match.')); }
    }
    function search() {
      var n = ++seq;
      post('ce_fonts_search', { q: q.value, cat: cat }).then(function (j) { if (n === seq && j && j.success) { paint(j.data.fonts); } }, function () { msg.textContent = 'Could not search right now.'; });
    }
    function done(value, label, family, stack) { var f = o.onPick; close(); if (f) { f(value, label, family, stack); } }
    function pick(family) {
      msg.textContent = 'Getting ' + family + '…'; pop.classList.add('is-busy');
      post('ce_fonts_use', { family: family }).then(function (j) {
        if (!pop) { return; }
        if (!j || !j.success) { pop.classList.remove('is-busy'); msg.textContent = (j && j.data && j.data.message) || 'That font could not be added.'; return; }
        C.css = C.css || {}; C.css[j.data.family] = j.data.css; css(j.data.css);
        done(prefix + j.data.family, j.data.family, j.data.family, j.data.stack);
      }, function () { if (pop) { pop.classList.remove('is-busy'); msg.textContent = 'That font could not be added.'; } });
    }
    q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 150); });
    q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { var f = list.querySelector('.ce-fpop__i'); if (f) { e.preventDefault(); f.click(); } } if (e.key === 'ArrowDown') { var f2 = list.querySelector('.ce-fpop__i'); if (f2) { e.preventDefault(); f2.focus(); } } });
    list.addEventListener('keydown', function (e) {
      var t = e.target.closest('.ce-fpop__i'); if (!t) { return; }
      if (e.key === 'ArrowDown' && t.nextElementSibling) { e.preventDefault(); t.nextElementSibling.focus(); }
      if (e.key === 'ArrowUp') { e.preventDefault(); (t.previousElementSibling || q).focus(); }
    });
    pop.querySelector('.ce-fpop__cats').addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) { return; }
      cat = b.dataset.c; [].forEach.call(this.children, function (x) { x.setAttribute('aria-checked', x === b); }); search();
    });
    document.addEventListener('keydown', key, true); document.addEventListener('mousedown', outside, true); window.addEventListener('resize', close);
    paint([]); search(); q.focus();
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.ce-fp__btn'); if (!b) { return; }
    var box = b.closest('.ce-fp'), inp = box.querySelector('input'), nm = box.querySelector('.ce-fp__name'), presets = {};
    try { presets = JSON.parse(box.dataset.presets || '{}'); } catch (er) { /* none */ }
    b.setAttribute('aria-expanded', 'true');
    open(b, { value: inp.value, presets: presets, prefix: box.dataset.prefix, onPick: function (value, label, family, stack) {
      inp.value = value; nm.textContent = label; nm.style.fontFamily = stack || ''; b.setAttribute('aria-expanded', 'false');
      inp.dispatchEvent(new Event('change', { bubbles: true }));
    } });
  });
  document.addEventListener('DOMContentLoaded', function () { [].forEach.call(document.querySelectorAll('.ce-fp[data-css]'), function (b) { css(b.dataset.css); }); });
  window.CEFonts = { open: open, css: css };
})();
