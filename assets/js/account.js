/* Essentials UI+ account popup. One component for every trigger: the sidebar footer (opens upwards)
   and the toolbar avatar (opens downwards). It always fits inside the viewport. */
(function () {
  'use strict';
  var open = null;

  function triggers() { return document.querySelectorAll('[data-ce-me-trigger]'); }
  function menuFor(t) { return document.getElementById(t.getAttribute('aria-controls')); }

  /* Place next to the trigger on the side with room, then clamp to the viewport. */
  function place(t, m) {
    var r = t.getBoundingClientRect(), vw = document.documentElement.clientWidth, vh = window.innerHeight, gap = 6, edge = 8;
    m.style.left = m.style.top = '0px';
    m.style.visibility = 'hidden'; m.hidden = false;
    var w = m.offsetWidth, h = m.offsetHeight, pref = t.getAttribute('data-ce-me-trigger') || 'up';
    var roomUp = r.top - gap - edge, roomDown = vh - r.bottom - gap - edge;
    var side = pref === 'down' ? (roomDown >= h || roomDown >= roomUp ? 'down' : 'up') : (roomUp >= h || roomUp >= roomDown ? 'up' : 'down');
    var top = side === 'up' ? r.top - gap - h : r.bottom + gap;
    var anchor = t.closest('#adminmenuwrap');
    var left = pref === 'down' ? r.right - w : (anchor ? anchor.getBoundingClientRect().left + 8 : r.left);
    m.style.left = Math.round(Math.max(edge, Math.min(left, vw - w - edge))) + 'px';
    m.style.top = Math.round(Math.max(edge, Math.min(top, vh - h - edge))) + 'px';
    m.setAttribute('data-side', side);
    m.style.visibility = '';
  }
  function show(t, focusFirst) {
    if (open) { hide(false); }
    var m = menuFor(t);
    if (!m) { return; }
    // The popup lives on <body> while open: inside the sidebar, Safari clips it to the sidebar's rounded,
    // overflow-hidden box even though it is position: fixed.
    if (m.parentNode !== document.body) { document.body.appendChild(m); }
    open = { t: t, m: m };
    var box = t.closest('.ce-me'); if (box) { box.classList.add('is-open'); }
    t.setAttribute('aria-expanded', 'true');
    document.dispatchEvent(new CustomEvent('ce:account', { detail: true }));
    place(t, m);
    if (focusFirst) { var f = m.querySelector('a,button'); if (f) { f.focus(); } }
  }
  function hide(refocus) {
    if (!open) { return; }
    var t = open.t;
    open.m.hidden = true;
    var box = t.closest('.ce-me'); if (box) { box.classList.remove('is-open'); }
    t.setAttribute('aria-expanded', 'false');
    open = null;
    document.dispatchEvent(new CustomEvent('ce:account', { detail: false }));
    if (refocus) { t.focus(); }
  }
  window.CEAccount = { isOpen: function () { return !!open; }, hide: hide };

  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('[data-ce-me-trigger]');
    if (t) { e.preventDefault(); if (open && open.t === t) { hide(true); } else { show(t, e.detail === 0); } return; }
    var act = open && e.target.closest && e.target.closest('[data-ce-action]');
    if (act && open.m.contains(act)) {
      e.preventDefault();
      hide(false);
      document.dispatchEvent(new CustomEvent('ce:action', { detail: act.getAttribute('data-ce-action') }));
    }
  });
  document.addEventListener('mousedown', function (e) {
    if (open && !open.m.contains(e.target) && !open.t.contains(e.target)) { hide(false); }
  });
  document.addEventListener('keydown', function (e) {
    var t = e.target.closest && e.target.closest('[data-ce-me-trigger]');
    if (t && !open && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) { e.preventDefault(); show(t, true); return; }
    if (!open) { return; }
    if (e.key === 'Escape') { e.preventDefault(); hide(true); return; }
    if (e.key === 'Tab' && !open.m.contains(document.activeElement)) { hide(false); return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Home' || e.key === 'End') {
      var items = Array.prototype.slice.call(open.m.querySelectorAll('a,button')), i = items.indexOf(document.activeElement);
      e.preventDefault();
      i = e.key === 'Home' ? 0 : e.key === 'End' ? items.length - 1 : (i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
      items[i].focus();
    }
  });
  window.addEventListener('resize', function () { if (open) { place(open.t, open.m); } });
  window.addEventListener('scroll', function () { if (open) { place(open.t, open.m); } }, { passive: true });
  window.addEventListener('pagehide', function () { hide(false); });
  if (/Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent)) {
    Array.prototype.forEach.call(document.querySelectorAll('[data-ce-keys]'), function (k) { k.textContent = '\u2318K'; });
  }
  /* Ensure triggers announce their popup even if a theme or plugin rewrote their markup. */
  Array.prototype.forEach.call(triggers(), function (t) { t.setAttribute('aria-haspopup', 'menu'); if (!t.hasAttribute('aria-expanded')) { t.setAttribute('aria-expanded', 'false'); } });
})();
