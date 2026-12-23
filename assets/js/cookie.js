(function () {
  'use strict';
  var CFG = window.CE_COOKIE || {}, ADMIN = !!window.CE_COOKIE_ADMIN;
  var KEY = 'ce_consent', injected = {}, state = null;

  /* ---------- cookie ---------- */
  function read() {
    var m = document.cookie.match(/(?:^|; )ce_consent=([^;]*)/);
    if (!m) return null;
    try { var o = JSON.parse(decodeURIComponent(m[1])); return o && String(o.v) === String(CFG.version) ? o : null; } catch (e) { return null; }
  }
  function write(cats) {
    var d = new Date(Date.now() + (CFG.expire || 180) * 864e5);
    document.cookie = KEY + '=' + encodeURIComponent(JSON.stringify({ v: CFG.version, c: cats, t: Date.now() })) + '; expires=' + d.toUTCString() + '; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }

  /* ---------- color helpers ---------- */
  function parse(c) {
    var m = (c || '').match(/rgba?\(([^)]+)\)/); if (!m) return null;
    var raw = m[1].split(/[ ,\/]+/).filter(Boolean), p = raw.map(parseFloat);
    var a = p.length > 3 ? p[3] : 1; if (raw[3] && raw[3].indexOf('%') > -1) a = a / 100;
    return { r: p[0], g: p[1], b: p[2], a: a };
  }
  function hex(h) {
    h = (h || '').replace('#', ''); if (h.length === 3) h = h.replace(/(.)/g, '$1$1');
    return { r: parseInt(h.substr(0, 2), 16) || 0, g: parseInt(h.substr(2, 2), 16) || 0, b: parseInt(h.substr(4, 2), 16) || 0, a: 1 };
  }
  function lum(c) { function f(v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); } return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b); }
  function rgba(c, a) { return 'rgba(' + Math.round(c.r) + ',' + Math.round(c.g) + ',' + Math.round(c.b) + ',' + (a == null ? c.a : a) + ')'; }
  function contrast(a, b) { var l1 = lum(a), l2 = lum(b); return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05); }
  var BLACK = { r: 0, g: 0, b: 0, a: 1 }, WHITE = { r: 255, g: 255, b: 255, a: 1 };
  function ok(c) { return !!c && isFinite(c.r) && isFinite(c.g) && isFinite(c.b); }
  // Turns any CSS color (rgb, hsl, oklch, color(), named...) into rgb. Returns null on failure.
  function toRGB(val) {
    try {
      var s = document.createElement('span'); s.style.color = ''; s.style.color = val;
      if (!s.style.color) return null;
      (document.body || document.documentElement).appendChild(s);
      var computed = getComputedStyle(s).color; s.remove();
      var c = parse(computed);
      if (ok(c)) return c;
      var cv = document.createElement('canvas'); cv.width = cv.height = 1;
      var cx = cv.getContext('2d', { willReadFrequently: true }); cx.clearRect(0, 0, 1, 1);
      cx.fillStyle = '#000'; cx.fillStyle = computed; cx.fillRect(0, 0, 1, 1);
      var d = cx.getImageData(0, 0, 1, 1).data;
      return { r: d[0], g: d[1], b: d[2], a: d[3] / 255 };
    } catch (e) { return null; }
  }
  function cssColor(val) { var c = parse(val); return ok(c) ? c : toRGB(val); }
  function over(c, base) { var a = c.a == null ? 1 : c.a; return { r: c.r * a + base.r * (1 - a), g: c.g * a + base.g * (1 - a), b: c.b * a + base.b * (1 - a), a: 1 }; }
  function mix(fg, bg, a) { return { r: fg.r * a + bg.r * (1 - a), g: fg.g * a + bg.g * (1 - a), b: fg.b * a + bg.b * (1 - a), a: 1 }; }
  // Black or white, whichever reads better on the given color.
  function bestOn(bg) { return contrast(BLACK, bg) >= contrast(WHITE, bg) ? BLACK : WHITE; }
  // Keep a color if it is readable on bg, otherwise swap in black or white.
  function readable(c, bg, min) { return ok(c) && contrast(c, bg) >= min ? c : bestOn(bg); }

  /* ---------- adapt to the site ---------- */
  // First opaque background walking up from the element. Semi-transparent layers are composited as we go.
  function siteBackground(root) {
    var layers = [], el = root || document.body;
    while (el && el.nodeType === 1) {
      var c = parse(getComputedStyle(el).backgroundColor) || toRGB(getComputedStyle(el).backgroundColor);
      if (ok(c) && c.a > 0.01) { layers.push(c); if (c.a >= 0.99) break; }
      el = el.parentElement;
    }
    var out = WHITE;                                   // nothing painted: browsers show white
    for (var i = layers.length - 1; i >= 0; i--) out = over(layers[i], out);
    return out;
  }

  function detect(root) {
    root = root || document.body;
    var cs = getComputedStyle(root), docEl = document.documentElement;
    var bg = siteBackground(root);
    var fg = parse(cs.color) || toRGB(cs.color);
    if (!ok(bg) || !ok(fg)) throw new Error('color detection failed');
    fg = over(fg, bg);
    var acc = null, accFg = null, radius = null;

    // 1. A real, visible button from the page: that is what the visitor sees as "the accent".
    var PRIMARY = '.wp-block-button__link, .wp-element-button, .elementor-button, .et_pb_button, .btn-primary, .button-primary, .button, .btn, input[type=submit], button[type=submit]';
    function pick(list) {
      for (var i = 0; i < list.length; i++) {
        var el = list[i];
        if (el.closest('#wpadminbar, .ce-ck, .ce-ck-reopen, .ce-prevsite__stage')) continue;
        if (el.offsetWidth < 24 || el.offsetHeight < 16) continue;      // hidden, icon-only or collapsed
        var bcs = getComputedStyle(el), bb = parse(bcs.backgroundColor);
        if (!ok(bb) || bb.a < 0.6) continue;                            // transparent / outline buttons say nothing
        var c = over(bb, bg);
        if (contrast(c, bg) < 1.5) continue;                            // same color as the page: not an accent
        var t = parse(bcs.color);
        return { acc: c, accFg: ok(t) ? over(t, c) : null, radius: bcs.borderTopLeftRadius };
      }
      return null;
    }
    var found = pick(root.querySelectorAll(PRIMARY)) || pick(root.querySelectorAll('button, a[class*="button"], a[class*="btn"]'));
    if (found) {
      acc = found.acc; accFg = found.accFg;
      radius = parseFloat(found.radius);
      if (String(found.radius).indexOf('%') > -1) radius = 999;
    }

    // 2. The theme's own color variables (never WordPress's built-in "vivid cyan blue" default, which exists on almost every site).
    if (!acc) {
      var sheet = getComputedStyle(docEl);
      ['--wp--preset--color--primary', '--wp--preset--color--accent', '--wp--preset--color--contrast', '--primary', '--accent', '--theme-color', '--color-primary', '--brand'].some(function (v) {
        var val = sheet.getPropertyValue(v).trim();
        if (val) { var c = cssColor(val); if (ok(c) && c.a > 0.5) { acc = over(c, bg); return true; } }
        return false;
      });
    }

    // 3. The color of links in the content, but only if it is clearly not just the body text color.
    if (!acc) {
      var a = root.querySelector('main a, article a, p a');
      if (a) { var ac = parse(getComputedStyle(a).color); if (ok(ac) && contrast(over(ac, bg), fg) > 1.3) acc = over(ac, bg); }
    }
    // 4. Otherwise just use the text color: black on white, white on dark, never a made-up color.
    return { bg: bg, fg: fg, acc: acc || fg, accFg: accFg, radius: radius == null || isNaN(radius) ? 10 : Math.min(radius, 24), font: cs.fontFamily, size: cs.fontSize };
  }

  // Whatever the source of the colors, make sure every text/background pair is readable.
  function enforce(p) {
    var bg = over(p.bg, WHITE);
    var fg = readable(p.fg, bg, 4.5);                  // body text: at least WCAG AA
    var acc = ok(p.acc) ? over(p.acc, bg) : fg;
    if (contrast(acc, bg) < 3) acc = fg;               // buttons, switches and the corner icon must stand out
    var accFg = readable(p.accFg, acc, 4.5);           // text on the button
    var muted = mix(fg, bg, 0.72); if (contrast(muted, bg) < 4.5) muted = fg;
    var link = contrast(acc, bg) >= 4.5 ? acc : fg;    // accent used as text color
    return { bg: bg, fg: fg, acc: acc, accFg: accFg, muted: muted, link: link, radius: p.radius, font: p.font, size: p.size };
  }

  var SAFE = { bg: WHITE, fg: BLACK, acc: BLACK, accFg: WHITE, radius: 12, font: 'inherit', size: '15px' };

  function rawPalette(mode, root) {
    var c = CFG.colors || {};
    if (mode === 'adaptive') return detect(root);
    if (mode === 'dark') return { bg: hex('#15181f'), fg: hex('#eceff6'), acc: hex('#6ea0ff'), accFg: hex('#0b1020'), radius: CFG.radius || 12, font: 'inherit', size: '15px' };
    if (mode === 'light') return { bg: hex('#ffffff'), fg: hex('#14171f'), acc: hex('#1f6bff'), accFg: hex('#ffffff'), radius: CFG.radius || 12, font: 'inherit', size: '15px' };
    return { bg: hex(c.bg), fg: hex(c.text), acc: hex(c.accent), accFg: hex(c.accentText), radius: CFG.radius || 12, font: 'inherit', size: '15px' };
  }

  // Never throws: if anything about detection goes wrong the popup is black on white.
  function palette(mode, root) {
    try {
      var p = rawPalette(mode, root);
      if (!ok(p.bg) || !ok(p.fg)) throw new Error('bad palette');
      return enforce(p);
    } catch (e) {
      return enforce(SAFE);
    }
  }

  function applyVars(el, p) {
    var s = el.style;
    s.setProperty('--ck-bg', rgba(p.bg, 1)); s.setProperty('--ck-fg', rgba(p.fg, 1)); s.setProperty('--ck-muted', rgba(p.muted, 1));
    s.setProperty('--ck-line', rgba(p.fg, 0.2)); s.setProperty('--ck-soft', rgba(p.fg, 0.07));
    s.setProperty('--ck-accent', rgba(p.acc, 1)); s.setProperty('--ck-accent-fg', rgba(p.accFg, 1)); s.setProperty('--ck-link', rgba(p.link, 1));
    s.setProperty('--ck-radius', p.radius + 'px'); s.setProperty('--ck-font', p.font); s.setProperty('--ck-size', p.size);
  }

  /* ---------- DOM ---------- */
  function h(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML.replace(/"/g, '&quot;'); }

  // Same artwork as assets/img/cookie.svg, inlined so it takes the button color and needs no extra request.
  var ICON = '<svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12,22q-2.07,0-3.9-0.79q-1.82-0.79-3.17-2.14Q3.58,17.73 2.79,15.9T2,12q0-1.88 0.73-3.68T4.75,5.11T7.88,2.84t4-0.86q0.53,0 1.08,0.05T14.08,2.2q-0.22,1.13 0.15,2.13t1.13,1.66T17.14,6.9q1.04,0.25 2.14-0.13Q18.63,8.25 19.46,9.6T21.95,11q0.02,0.27 0.04,0.51T22,12.02q0,2.05-0.79,3.86t-2.14,3.18q-1.35,1.36-3.17,2.15T12,22ZM10.5,10q0.63,0 1.06-0.44T12,8.5T11.56,7.44T10.5,7T9.44,7.44T9,8.5T9.44,9.56T10.5,10Zm-2,5q0.63,0 1.06-0.44T10,13.5T9.56,12.44T8.5,12T7.44,12.44T7,13.5t0.44,1.06T8.5,15ZM15,16q0.43,0 0.71-0.29T16,15t-0.29-0.71T15,14t-0.71,0.29T14,15t0.29,0.71T15,16Zm-3,4q3.05,0 5.41-2.1T20,12.55q-1.25-0.55-1.96-1.5T17.08,8.92q-1.92-0.28-3.3-1.65t-1.7-3.3q-2-0.05-3.51,0.73Q7.05,5.47 6.04,6.69T4.51,9.32T4,12q0,3.32 2.34,5.66T12,20Zm0-8.1Z"/></svg>';

  function build(cfg, opts) {
    var t = cfg.text, cats = cfg.cats || {};
    var pop = h('div', 'ce-ck ce-ck--' + cfg.layout + (opts.preview ? ' ce-ck--preview' : ''));
    pop.setAttribute('role', 'dialog'); pop.setAttribute('aria-label', t.title);
    if (cfg.layout === 'modal') pop.setAttribute('aria-modal', 'true');
    var main = h('div', 'ce-ck__main',
      '<h2 class="ce-ck__title">' + esc(t.title) + '</h2><p class="ce-ck__msg">' + esc(t.message) +
      (cfg.policy ? ' <a class="ce-ck__link" href="' + esc(cfg.policy) + '"' + (opts.preview ? ' onclick="return false"' : '') + '>' + esc(t.policyLabel) + '</a>' : '') + '</p>');
    var prefs = h('div', 'ce-ck__prefs'); prefs.hidden = true;
    Object.keys(cats).forEach(function (k) {
      var always = k === 'necessary', on = state && state.c ? !!state.c[k] : false;
      var row = h('label', 'ce-ck__cat',
        '<span class="ce-ck__cat-txt"><b>' + esc(cats[k].label) + '</b><small>' + esc(cats[k].desc) + '</small></span>' +
        '<span class="ce-ck__sw"><input type="checkbox" data-cat="' + k + '"' + (always ? ' checked disabled' : (on ? ' checked' : '')) + '><i></i></span>');
      prefs.appendChild(row);
    });
    var actions = h('div', 'ce-ck__actions');
    var bAccept = h('button', 'ce-ck__btn ce-ck__btn--primary', esc(t.accept)); bAccept.type = 'button'; bAccept.setAttribute('data-a', 'accept');
    var bReject = h('button', 'ce-ck__btn ce-ck__btn--ghost', esc(t.reject)); bReject.type = 'button'; bReject.setAttribute('data-a', 'reject');
    var bPrefs = h('button', 'ce-ck__btn ce-ck__btn--link', esc(t.customize)); bPrefs.type = 'button'; bPrefs.setAttribute('data-a', 'prefs');
    var bSave = h('button', 'ce-ck__btn ce-ck__btn--primary', esc(t.save)); bSave.type = 'button'; bSave.setAttribute('data-a', 'save'); bSave.hidden = true;
    if (cfg.showReject) actions.appendChild(bReject);
    else actions.classList.add('is-one');
    actions.appendChild(bAccept); actions.appendChild(bSave);
    if (cfg.showCustomize && Object.keys(cats).length > 1) actions.appendChild(bPrefs);
    pop.appendChild(main); pop.appendChild(prefs); pop.appendChild(actions);

    pop.addEventListener('click', function (e) {
      var a = e.target.closest('[data-a]'); if (!a) return;
      var act = a.getAttribute('data-a');
      if (act === 'prefs') { prefs.hidden = !prefs.hidden; bSave.hidden = prefs.hidden; bPrefs.setAttribute('aria-expanded', String(!prefs.hidden)); pop.classList.toggle('is-expanded', !prefs.hidden); return; }
      if (opts.preview) return;
      var out = {}; Object.keys(cats).forEach(function (k) { out[k] = k === 'necessary'; });
      var type = 'reject';
      if (act === 'accept') { Object.keys(out).forEach(function (k) { out[k] = true; }); type = 'accept'; }
      if (act === 'save') { pop.querySelectorAll('[data-cat]').forEach(function (i) { out[i.getAttribute('data-cat')] = i.checked || i.disabled; }); type = 'custom'; }
      decide(out, type, pop);
    });
    return pop;
  }

  function mount(cfg, container, opts) {
    var root = opts.themeRoot || document.body;
    var p = palette(cfg.mode, root);         // detect before our own markup exists
    var pop = build(cfg, opts);
    applyVars(pop, p);
    if (cfg.layout === 'modal') {
      var wrap = h('div', 'ce-ck-overlay' + (opts.preview ? ' ce-ck-overlay--preview' : ''));
      applyVars(wrap, p); wrap.appendChild(pop); container.appendChild(wrap); wrap._pop = pop; return wrap;
    }
    container.appendChild(pop); return pop;
  }

  function reopenButton(cfg) {
    var b = h('button', 'ce-ck-reopen ce-ck-reopen--' + (cfg.reopenPos || 'left'), ICON); b.type = 'button';
    b.setAttribute('aria-label', 'Cookie settings');
    applyVars(b, palette(cfg.mode)); b.addEventListener('click', open); document.body.appendChild(b); return b;
  }

  /* ---------- consent actions ---------- */
  var live = null, reopenBtn = null;
  function decide(cats, type, node) {
    write(cats); state = { c: cats };
    apply(cats);
    if (node) { var host = node.classList.contains('ce-ck-overlay') ? node : (node.parentNode && node.parentNode.classList.contains('ce-ck-overlay') ? node.parentNode : node); host.classList.add('is-leaving'); setTimeout(function () { host.remove(); }, 220); }
    live = null;
    if (CFG.reopen && !reopenBtn) reopenBtn = reopenButton(CFG);
    try { var fd = new FormData(); fd.append('action', 'ce_cookie_stat'); fd.append('type', type); navigator.sendBeacon ? navigator.sendBeacon(CFG.ajax, fd) : fetch(CFG.ajax, { method: 'POST', body: fd }); } catch (e) { }
  }

  function injectHtml(html) {
    if (!html) return;
    var tpl = document.createElement('template'); tpl.innerHTML = html;
    Array.prototype.slice.call(tpl.content.childNodes).forEach(function (n) {
      if (n.nodeName === 'SCRIPT') {
        var s = document.createElement('script');
        Array.prototype.slice.call(n.attributes).forEach(function (a) { s.setAttribute(a.name, a.value); });
        s.text = n.text; document.head.appendChild(s);
      } else if (n.nodeType === 1) { document.body.appendChild(n); }
    });
  }

  function apply(cats) {
    window.CooperConsent.state = cats;
    if (CFG.consentMode && window.gtag) {
      var g = function (b) { return b ? 'granted' : 'denied'; };
      gtag('consent', 'update', { ad_storage: g(cats.marketing), ad_user_data: g(cats.marketing), ad_personalization: g(cats.marketing), analytics_storage: g(cats.analytics), functionality_storage: g(cats.preferences), personalization_storage: g(cats.preferences) });
    }
    Object.keys(cats).forEach(function (k) {
      if (!cats[k] || injected[k]) return;
      injected[k] = true;
      injectHtml((CFG.code || {})[k]);
      document.querySelectorAll('script[type="text/plain"][data-ce-category="' + k + '"]').forEach(function (old) {
        var s = document.createElement('script');
        Array.prototype.slice.call(old.attributes).forEach(function (a) { if (a.name !== 'type' && a.name !== 'data-ce-category') s.setAttribute(a.name, a.value); });
        s.text = old.text; old.parentNode.replaceChild(s, old);
      });
      document.querySelectorAll('iframe[data-ce-category="' + k + '"][data-src]').forEach(function (f) { f.src = f.getAttribute('data-src'); });
    });
    document.dispatchEvent(new CustomEvent('ce:consent', { detail: cats }));
  }

  function open() {
    if (live) return;
    if (reopenBtn) { reopenBtn.remove(); reopenBtn = null; }
    live = mount(CFG, document.body, {});
    requestAnimationFrame(function () { live.classList.add('is-in'); });
    var first = live.querySelector('button'); if (first && CFG.layout === 'modal') first.focus();
    // show preferences open if the user is re-opening
    if (state && live) { var pb = (live._pop || live).querySelector('[data-a="prefs"]'); if (pb) pb.click(); }
  }

  /* ---------- public API ---------- */
  window.CooperConsent = {
    state: null,
    open: open,
    has: function (c) { return !!(window.CooperConsent.state && window.CooperConsent.state[c]); },
    preview: function (container, cfg, themeRoot) {
      container.innerHTML = '';
      var n = mount(cfg, container, { preview: true, themeRoot: themeRoot });
      requestAnimationFrame(function () { n.classList.add('is-in'); });
      if (cfg.layout !== 'modal' && cfg.reopen) { /* reopen button is not previewed */ }
    }
  };
  if (ADMIN) return;

  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-ce-open-cookies]'); if (t) { e.preventDefault(); open(); }
  });

  /* ---------- start ---------- */
  state = read();
  if (state) {
    apply(state.c);
    if (CFG.reopen) reopenBtn = reopenButton(CFG);
  } else {
    var go = function () { setTimeout(open, Math.max(0, (CFG.delay || 0) * 1000)); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
  }
  if (state === null) window.CooperConsent.state = {};
})();
