/* Essentials UI+ sidebar: a stable icon rail, flyouts pinned beside it, and open/close behavior.
   Geometry never depends on this script: the collapsed rail is fully described by CSS printed in <head>,
   so the first frame is already correct. This file only adds behavior. */
(function () {
  'use strict';
  var html = document.documentElement, b = document.body, wrap = document.getElementById('adminmenuwrap'), menu = document.getElementById('adminmenu'), back = document.getElementById('adminmenuback');
  function ready() { requestAnimationFrame(function () { requestAnimationFrame(function () { html.classList.remove('ce-sb-boot'); }); }); }
  if (!wrap || !menu) { ready(); return; }
  var desk = window.matchMedia('(min-width: 783px)'), narrow = window.matchMedia('(max-width: 960px)'), timer = null, active = null;
  function dynamic() { return desk.matches && b.classList.contains('ce-dyn'); }
  function folded() { return desk.matches && !b.classList.contains('ce-dyn') && (b.classList.contains('folded') || (b.classList.contains('auto-fold') && narrow.matches)); }
  if (back) { b.style.setProperty('--ce-menu-bg', getComputedStyle(back).backgroundColor); }

  /* The account footer is printed inside the menu list; it belongs to the sidebar itself so it can sit at the foot. */
  var me = document.getElementById('ce-me');
  if (me && me.parentNode !== wrap) { wrap.appendChild(me); }

  /* ------------------------------------------------ flyouts
     Flyouts are drawn in one layer outside the sidebar. A submenu left inside the scrolling, rounded rail is clipped by
     Safari (it does not let fixed-position children escape a clipped scroll container), so its sections never showed. */
  function flies(li) {
    if (dynamic() || folded()) { return true; }
    return !li.classList.contains('wp-has-current-submenu') && !li.classList.contains('wp-menu-open');
  }
  function portal() { return desk.matches && b.classList.contains('ce-menuscroll'); }
  var fly = null, flyLi = null, flyT = null;
  function mark() {
    var on = portal();
    b.classList.toggle('ce-portal', on);
    Array.prototype.forEach.call(menu.children, function (li) { if (li.classList.contains('menu-top')) { li.classList.toggle('ce-flies', on && flies(li)); } });
    if (!on) { hide(); }
  }
  function items(li) {
    var sub = li.querySelector(':scope > .wp-submenu');
    if (!sub) { return []; }
    var list = Array.prototype.filter.call(sub.children, function (x) {
      return x.tagName === 'LI' && !x.classList.contains('wp-submenu-head') && !x.classList.contains('ce-hide')
        && !((function (a) { return a && getComputedStyle(a).display === 'none'; })(x.querySelector(':scope > a')))
        && (x.classList.contains('wp-first-item') || getComputedStyle(x).display !== 'none');
    });
    /* the first item ("All Plugins", "General Settings") belongs in the flyout with the rest; on its own it only repeats the parent */
    return list.length === 1 && list[0].classList.contains('wp-first-item') ? [] : list;
  }
  /* section headings other plugins put in their sub-menus (a link that goes nowhere, like Marketing Essentials' Email, Store, Data) */
  function heading(x) {
    var a = x.querySelector(':scope > a');
    return !!a && (!!a.querySelector('.me-msec, .ce-msec') || x.classList.contains('ce-sub-h'));
  }
  function copy(x) {
    var c = x.cloneNode(true);
    if (!heading(x)) { return c; }
    var h = document.createElement('span');
    h.className = 'ce-fly__h'; h.textContent = x.querySelector(':scope > a').textContent.trim();
    c.className = 'ce-fly__hli'; c.setAttribute('role', 'presentation'); c.innerHTML = ''; c.appendChild(h);
    return c;
  }
  function layer() {
    if (fly) { return fly; }
    fly = document.createElement('div');
    fly.className = 'ce-fly';
    fly.addEventListener('mouseenter', function () { clearTimeout(flyT); });
    fly.addEventListener('mouseleave', function (e) {
      if (e.relatedTarget && wrap.contains(e.relatedTarget)) { return; }
      hideSoon(); close(e);
    });
    fly.addEventListener('focusout', function (e) { if (!fly.contains(e.relatedTarget) && !(flyLi && flyLi.contains(e.relatedTarget))) { hideSoon(); } });
    fly.addEventListener('keydown', function (e) {
      var links = Array.prototype.slice.call(fly.querySelectorAll('a')), i = links.indexOf(document.activeElement);
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); var n = links[(i + (e.key === 'ArrowDown' ? 1 : links.length - 1)) % links.length]; if (n) { n.focus(); } }
      if ((e.key === 'ArrowLeft' || e.key === 'Escape') && flyLi) { e.preventDefault(); var row = flyLi.querySelector(':scope > a'); hide(); if (row) { row.focus(); } }
    });
    document.body.appendChild(fly);
    return fly;
  }
  /* The dynamic sidebar slides open first; a flyout only appears once it has finished, beside its open edge. */
  var settled = false, waiting = null, settleT = null;
  function settle() { clearTimeout(settleT); settled = true; if (waiting) { var w = waiting; waiting = null; show(w); } }
  function show(li) {
    if (dynamic() && li && !settled) { waiting = li; if (fly) { fly.classList.remove('is-on'); } return; }
    var list = portal() && li && flies(li) ? items(li) : [];
    if (!list.length) { hide(); return; }
    clearTimeout(flyT);
    var f = layer(), sub = li.querySelector(':scope > .wp-submenu');
    if (flyLi !== li) {
      var ul = document.createElement('ul');
      list.forEach(function (x, i) { if (heading(x) && (!list[i + 1] || heading(list[i + 1]))) { return; } ul.appendChild(copy(x)); });
      f.innerHTML = ''; f.appendChild(ul);
      var cs = getComputedStyle(sub), a = sub.querySelector('a');
      f.style.setProperty('--fly-bg', cs.backgroundColor && cs.backgroundColor !== 'rgba(0, 0, 0, 0)' ? cs.backgroundColor : '#2c3338');
      if (a) { f.style.setProperty('--fly-ink', getComputedStyle(a).color); }
      if (flyLi) { flyLi.classList.remove('ce-fly-on'); }
      flyLi = li; li.classList.add('ce-fly-on');
    }
    f.classList.toggle('is-island', b.classList.contains('ce-island'));
    var r = li.getBoundingClientRect(), w = wrap.getBoundingClientRect();
    f.style.left = (dynamic() ? w.left + 232 : w.right) + 'px';
    f.classList.add('is-on');
    f.style.top = Math.max(40, Math.min(r.top, window.innerHeight - f.offsetHeight - 8)) + 'px';
  }
  function hide() {
    clearTimeout(flyT); waiting = null;
    if (fly) { fly.classList.remove('is-on'); }
    if (flyLi) { flyLi.classList.remove('ce-fly-on'); }
    flyLi = null;
  }
  function hideSoon() { clearTimeout(flyT); flyT = setTimeout(hide, 180); }
  /* Without the outside layer (classic sidebar that scrolls with the page), WordPress's own flyouts are used. */
  function position(li) {
    if (!li || !desk.matches || !b.classList.contains('ce-menuscroll')) { return; }
    if (portal()) { if (flyLi === li) { show(li); } return; }
  }
  function enter(e) {
    var li = e.target.closest && e.target.closest('#adminmenu > li.menu-top');
    if (!li) { return; }
    if (li !== active) { active = li; mark(); }
    show(li);
  }
  menu.addEventListener('mouseover', enter);
  menu.addEventListener('focusin', enter);
  menu.addEventListener('mouseleave', function (e) { if (!(fly && e.relatedTarget && fly.contains(e.relatedTarget))) { hideSoon(); } });
  wrap.addEventListener('scroll', function () { hide(); }, { passive: true });
  menu.addEventListener('scroll', function () { hide(); }, { passive: true }); // the list scrolls, not the sidebar
  wrap.addEventListener('transitionend', function (e) {
    if (e.target !== wrap || e.propertyName !== 'width') { return; }
    if (b.classList.contains('ce-dyn-open')) { settle(); } else if (flyLi) { show(flyLi); }
  });
  window.addEventListener('resize', function () { mark(); hide(); });
  /* Keyboard: Right arrow enters a flyout, Left arrow or Escape returns to its row. */
  menu.addEventListener('keydown', function (e) {
    var li = e.target.closest('#adminmenu > li.menu-top');
    if (!li || !flies(li) || e.target.parentNode !== li) { return; }
    if (e.key === 'ArrowRight' && portal()) {
      show(li);
      var first = fly && fly.classList.contains('is-on') && fly.querySelector('a');
      if (first) { e.preventDefault(); first.focus(); }
    } else if (e.key === 'Escape') { hide(); }
  });
  mark();

  /* ------------------------------------------------ open and close */
  function pinned() { return !!(window.CEAccount && window.CEAccount.isOpen() && me && me.classList.contains('is-open')); }
  function open() {
    clearTimeout(timer);
    if (!dynamic()) { return; }
    if (!b.classList.contains('ce-dyn-open')) {
      settled = false;
      b.classList.add('ce-dyn-open');
      /* no width transition (reduced motion, or already wide): settle on the next frames instead */
      clearTimeout(settleT); settleT = setTimeout(settle, 260);
    }
    position(active);
  }
  /* Hover intent: brushing past the left edge on the way to the page should not throw the menu open. */
  function hoverOpen() {
    clearTimeout(timer);
    if (!dynamic() || b.classList.contains('ce-dyn-open')) { return; }
    timer = setTimeout(open, 90);
  }
  /* Only keyboard focus keeps the menu open; a mouse click leaves focus on a link and should not pin it. */
  function keyboardInside() {
    try { return !!wrap.querySelector(':focus-visible'); } catch (err) { return wrap.contains(document.activeElement); }
  }
  function collapse() {
    clearTimeout(timer); clearTimeout(settleT);
    settled = false; waiting = null;
    hide();
    b.classList.remove('ce-dyn-open');
    Array.prototype.forEach.call(menu.querySelectorAll('li.opensub'), function (li) { li.classList.remove('opensub'); });
  }
  function close(e) {
    if (e && e.relatedTarget && (wrap.contains(e.relatedTarget) || (fly && fly.contains(e.relatedTarget)))) { return; }
    clearTimeout(timer);
    timer = setTimeout(function () {
      if (!keyboardInside() && !pinned() && !wrap.matches(':hover') && !(fly && fly.matches(':hover'))) { collapse(); }
    }, 160);
  }
  wrap.addEventListener('mouseenter', hoverOpen);
  wrap.addEventListener('mouseleave', close);
  wrap.addEventListener('focusin', function () { if (keyboardInside()) { open(); } });
  wrap.addEventListener('focusout', close);
  wrap.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && dynamic() && !pinned() && !e.defaultPrevented) {
      if (document.activeElement && wrap.contains(document.activeElement)) { document.activeElement.blur(); }
      collapse();
    }
  });
  wrap.addEventListener('touchstart', function (e) {
    if (dynamic() && !b.classList.contains('ce-dyn-open')) { e.preventDefault(); open(); }
  }, { passive: false });
  document.addEventListener('touchstart', function (e) { if (!wrap.contains(e.target) && !(e.target.closest && e.target.closest('.ce-me__menu'))) { collapse(); } }, { passive: true });
  document.addEventListener('ce:account', function (e) {
    if (!me || !me.classList.contains('is-open') && e.detail) { return; }
    if (e.detail) { open(); } else { close(); }
  });

  /* Anything that swaps page content (tabs, AJAX, previews) resets to the collapsed rail without animating. */
  function reset() {
    html.classList.add('ce-sb-boot');
    mark();
    collapse(); active = null;
    ready();
  }
  document.addEventListener('ce:sidebar', reset);
  if (desk.addEventListener) { desk.addEventListener('change', reset); }
  /* Remember where the sidebar was scrolled (restored by the inline script at the foot of the menu). Anchored to the item
     that was clicked, or the current one, so submenus opening or closing between screens do not shift it. */
  var lastLi = null;
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href]');
    if (!a) { return; }
    var li = menu.contains(a) ? a.closest('#adminmenu > li.menu-top') : (fly && fly.contains(a) ? flyLi : null);
    if (li) { lastLi = li; }
  }, true);
  function keep() {
    if (!b.classList.contains('ce-menukeep') || !portal()) { return; }
    var li = lastLi || menu.querySelector('li.menu-top.current, li.menu-top.wp-has-current-submenu');
    var rec = { y: menu.scrollTop, p: location.host };
    if (li && li.id) { rec.id = li.id; rec.off = li.getBoundingClientRect().top - menu.getBoundingClientRect().top; }
    try { sessionStorage.setItem('ce-menu', JSON.stringify(rec)); } catch (err) {}
  }
  /* Back/forward cache: never restore a page that was frozen with the menu open. */
  window.addEventListener('pagehide', function () { keep(); collapse(); });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { reset(); } });
  ready();
})();
