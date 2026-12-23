/* Essentials UI+: faster layouts for WordPress's own screens. Markup and behavior of the forms are untouched. */
(function () {
  'use strict';
  var C = window.CE_UI, wrap = document.querySelector('#wpbody-content > .wrap');
  if (!C) { return; }
  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (html != null) { e.innerHTML = html; } return e; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML.replace(/"/g, '&quot;'); }
  function tabs(label) {
    var nav = document.createElement('nav'); nav.className = 'ce-tabs'; nav.setAttribute('aria-label', label || 'Settings sections');
    C.tabs.forEach(function (t) { var a = document.createElement('a'); if (t.on) { a.className = 'is-active'; a.setAttribute('aria-current', 'page'); } a.href = t.url; a.textContent = t.label; nav.appendChild(a); });
    return nav;
  }
  function title(h) { return h ? h.textContent.trim() : document.title.split(' ‹')[0]; }
  /* Every "Add" style button beside the heading (WooCommerce adds Export and Import too) moves into the header. */
  function actions(top) {
    var all = Array.prototype.slice.call(wrap.querySelectorAll(':scope > .page-title-action, :scope > a.add-new-h2'));
    if (!all.length) { return; }
    var box = el('div', 'ce-top__actions');
    all.forEach(function (a, i) { if (i) { a.classList.add('is-ghost'); } box.appendChild(a); });
    top.appendChild(box);
    /* anything that arrives later (WooCommerce adds its buttons after the page loads) joins them */
    if (window.MutationObserver) {
      new MutationObserver(function (ms) {
        ms.forEach(function (m) { Array.prototype.forEach.call(m.addedNodes, function (n) { if (n.nodeType === 1 && n.classList.contains('page-title-action')) { n.classList.add('is-ghost'); box.appendChild(n); } }); });
      }).observe(wrap, { childList: true });
    }
  }
  function reveal() {
    wrap.insertAdjacentHTML('beforeend', C.credit);
    wrap.classList.add('is-in');
    setTimeout(function () { wrap.classList.remove('is-in'); }, 300);
  }

  if (C.mode === 'list') {   // Posts, Pages, Products, Plugins, Users: header with the Add button, filters as tabs, the table in a card
    if (!wrap || wrap.classList.contains('ce-wrap')) { return; }
    var lh = wrap.querySelector('h1.wp-heading-inline') || wrap.querySelector(':scope > h1');
    var top = el('header', 'ce-top ce-top--row');
    var t = el('div', 'ce-top__title');
    var h2 = el('h2'); h2.textContent = title(lh);
    var p = el('p'); p.textContent = C.intro;
    t.appendChild(h2); t.appendChild(p); top.appendChild(t);
    actions(top);
    wrap.insertBefore(top, lh || wrap.firstChild);
    if (lh) { lh.classList.add('screen-reader-text'); }
    wrap.classList.add('ce-wrap', 'ce-ui', 'ce-ui--list', 'ce-ui--' + (C.list || 'post'));
    reveal();
    return;
  }
  if (C.only) {   // Privacy keeps its own layout; it just gets the tab bar
    var box = el('div', 'ce-wrap ce-ui ce-ui--tabs'); box.appendChild(tabs());
    var body = document.getElementById('wpbody-content'); if (body) { body.insertBefore(box, body.firstChild); }
    return;
  }
  if (!wrap || wrap.classList.contains('ce-wrap')) { return; }
  var user = C.mode === 'user';
  var h1 = wrap.querySelector('h1');
  wrap.classList.add('ce-wrap', 'ce-ui');
  if (user) { wrap.classList.add('ce-ui--user'); }

  /* header + tabs */
  var head = el('header', 'ce-top' + (user ? ' ce-top--row' : ''));
  head.innerHTML = '<div class="ce-top__title"><h2>' + esc(title(h1)) + '</h2><p>' + esc(C.intro) + '</p></div>';
  if (user) { actions(head); }
  var anchor = h1 || wrap.firstChild;
  wrap.insertBefore(head, anchor);
  if (C.tabs && C.tabs.length) { wrap.insertBefore(tabs(user ? 'Users' : ''), anchor); }
  if (h1) { h1.classList.add('screen-reader-text'); }

  /* group each form section (heading + intro + table) into a card */
  function headOf(card, n) {   // the heading n becomes the card's h3 (keeping its id for links), and n goes
    var h = el('div', 'ce-card__head'), ht = el('h3'), id = n.id;
    ht.innerHTML = n.innerHTML; n.parentNode.removeChild(n); if (id) { ht.id = id; }
    h.appendChild(ht); card.insertBefore(h, card.firstChild); card.__h = h;
  }
  function isHead(n) { return n.tagName === 'H2' || (user && n.tagName === 'H3'); }
  function cardify(form) {
    var card = null;
    Array.prototype.slice.call(form.children).forEach(function (n) {
      if ((n.tagName === 'INPUT' && n.type === 'hidden') || n.tagName === 'SCRIPT' || n.tagName === 'STYLE' || n.tagName === 'TEMPLATE') { return; }
      /* a wrapper with nothing visible in it (profile.php keeps two hidden inputs in a <p>) gets no card */
      if (!n.textContent.trim() && !n.querySelector('input:not([type=hidden]),select,textarea,button,img,svg,iframe,table')) { return; }
      if (n.matches('p.submit')) { n.classList.add('ce-savebar'); card = null; form.appendChild(n); return; }
      /* a block that brings its own heading (Application Passwords, some plugins) becomes a card of its own */
      var first = n.firstElementChild;
      if (user && n.tagName === 'DIV' && first && isHead(first) && !n.classList.contains('ce-card')) {
        n.classList.add('ce-card', 'ce-ui-card'); headOf(n, first);
        card = null; return;
      }
      if (isHead(n) || !card) {
        card = el('section', 'ce-card ce-ui-card');
        form.insertBefore(card, n);
        if (isHead(n)) { headOf(card, n); return; }
      }
      if (card.__h && card.children.length === 1 && n.tagName === 'P' && !n.querySelector('input,select,textarea,button')) { card.__h.appendChild(n); return; }
      card.appendChild(n);
    });
  }
  var forms = user ? wrap.querySelectorAll(':scope > form') : [wrap.querySelector('form')];
  Array.prototype.forEach.call(forms, function (f) { if (f) { cardify(f); } });
  /* WordPress puts its "Settings saved" notice after the header; keep it there and give it our look */
  reveal();
})();
