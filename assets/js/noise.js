/* Core Essentials Noise Remover: tucks away notices that sell, and skips deactivation surveys.
   Loads in the head; CENoise.scan() runs right after the notices are printed, and again for any added later. */
(function () {
  'use strict';
  var C = window.CE_NOISE || {}, LOG = 'ce-noise-log', hidden = [], chip = null, shown = false;

  /* ------------------------------------------------------------ what sells */
  var STRONG = [
    /\b\d{1,2}\s?%\s*(?:off|discount|sale)\b/i,
    /\b(?:black[\s_-]*friday|cyber[\s_-]*monday|bfcm|flash\s+sale|holiday\s+sale|summer\s+sale|spring\s+sale|winter\s+sale|birthday\s+sale|anniversary\s+sale|mega\s+sale|biggest\s+sale|lifetime\s+deal|special\s+offer|exclusive\s+offer|limited[-\s]time|early[-\s]bird|coupon\s+code|discount\s+code|promo\s+code|sale\s+ends|offer\s+ends|ends\s+(?:soon|today|tonight|in\s+\d+))\b/i,
    /\b(?:upgrade\s+(?:to|now)|go\s+pro|get\s+pro|buy\s+(?:pro|premium|now)|get\s+(?:the\s+)?premium|unlock\s+(?:all|pro|premium|more)|pro\s+version|premium\s+version|pro\s+features|premium\s+(?:features|plan)|try\s+(?:pro|premium)|upgrade\s+your\s+plan|start\s+(?:your\s+)?free\s+trial|save\s+(?:up\s+to\s+)?\$\d+)\b/i
  ];
  var SOFT = /\b(?:sale|offer|discount|deals?|premium|upgrade|pro|pricing|newsletter|subscribe|free)\b/i;
  /* Announcements and cross-sells: "X now supports…", "Enable now", "Install Y now", "…, free." */
  var ANNOUNCE = [
    /\b(?:now\s+supports|(?:is\s+)?now\s+available|introducing|new\s+feature|all[-\s]new|check\s+out\s+(?:our|the)\s+new)\b/i,
    /\b(?:enable|activate|try|connect|start)\s+(?:it\s+)?(?:now|today|for\s+free)\b|\binstall\s+(?:\S+\s+){0,3}?now\b|\bget\s+started\s+(?:for\s+)?free\b/i,
    /\b(?:zero[-\s]config(?:uration)?|for\s+free|free\s+(?:scan|audit|trial|plan|version)|supercharge|superpowers?|streamline\s+your|boost\s+your|grow\s+your|automate\s+your|10x)\b|,\s*free\b/i
  ];
  /* An opening question that leads into a pitch: "Can AI agents find your site?", "Want more sales?" */
  var HOOK = /^(?:can|did\s+you\s+know|want|looking\s+for|ready\s+to|need|struggling|tired\s+of|is\s+your|are\s+you|do\s+you\s+want)\b[^?.!]{3,90}\?/i;
  /* A link that installs another plugin: a cross-sell, unless the screen is about installing plugins. */
  var INSTALL_LINK = /plugin-install\.php\?[^#]*(?:\bs=|\bplugin=)|[?&]action=install-plugin\b|wordpress\.org\/plugins\/[a-z0-9-]+/i;
  var SHOP_LINK = /utm_(?:source|medium|campaign)=|\/(?:pricing|upgrade|checkout|buy|go-pro|get-pro|premium|deals?|black-friday|sale|offer)(?:[/?#]|$)/i;
  var REVIEW = /\b(?:rate\s+us|leave\s+(?:us\s+)?a\s+(?:review|rating)|(?:5|five)[-\s]stars?|review\s+(?:us\s+)?on\s+wordpress\.org|give\s+us\s+a\s+review|write\s+(?:us\s+)?a\s+review|would\s+you\s+mind\s+.{0,60}\breview|enjoying\s+.{1,50}\?)|★★★★★/i;
  var NEEDS_YOU = /\b(?:error|failed|fatal|could\s+not|cannot|can['’]t|unable\s+to|database\s+update|update\s+required|requires?\s+(?:php|wordpress|woocommerce)|(?:theme|plugin)\s+requires|required\s+plugins?|security|vulnerab\w*|missing|not\s+(?:writable|compatible)|deprecated|conflict|backups?\s+(?:are|is)\s+not)\b/i;

  var NOTICE = '.notice, div.updated, div.error, .update-nag, .fs-notice, [class*="-notice"], [class*="_notice"], [class*="-promo"], [class*="upsell"], [class*="-banner"]';
  var SEL = '.notice, div.updated, div.error, .update-nag, .fs-notice, [class*="-notice"], [class*="_notice"], [class*="-promo"], [class*="upsell"], [class*="-banner"], #wpbody-content > div:not(.wrap):not(.clear):not([id^="screen-meta"])';
  var HOST = location.host;

  function mine(n) {
    return n.closest('.ce-wrap, .me-wrap, .ce-news, .cs-win, #ce-noise-chip, .ce-fly, #adminmenuwrap, #wpadminbar, .media-modal, .plugin-card, form') ||
      /^(setting-error-|message$)/.test(n.id || '') || n.classList.contains('inline') || n.classList.contains('below-h2');
  }
  function words(n) { return (n.innerText || n.textContent || '').replace(/\s+/g, ' ').trim(); }
  /* Banners are often a picture: their alt text, title and file name say what the pixels say. */
  function pictures(n) {
    return [].map.call(n.querySelectorAll('img, [aria-label], [title]'), function (i) {
      var f = (i.getAttribute('src') || '').split(/[?#]/)[0].split('/').pop().replace(/\.\w+$/, '');
      return [i.getAttribute('alt'), i.getAttribute('aria-label'), i.getAttribute('title'), f].filter(Boolean).join(' ');
    }).join(' ').replace(/[_-]+/g, ' ');
  }
  function offsite(a) {
    try { var u = new URL(a.getAttribute('href'), location.href); return /^https?:$/.test(u.protocol) && u.host !== HOST && !/(^|\.)wordpress\.org$/.test(u.hostname); } catch (e) { return false; }
  }
  function kind(n) {
    var text = words(n), t = (text + ' ' + pictures(n)).trim();
    if (!t || t.length > 1600) {
      // A banner with no words at all, only a picture linking to another site, is an advert.
      return C.notices && !text && [].some.call(n.querySelectorAll('a[href] img'), function (i) { return offsite(i.closest('a')) && i.width * i.height >= 4000; }) ? 'promo' : '';
    }
    var low = t.toLowerCase();
    if ((C.keep || []).some(function (k) { return k && low.indexOf(String(k).toLowerCase()) > -1; })) { return ''; }
    if (n.classList.contains('notice-error') || n.classList.contains('error') || NEEDS_YOU.test(t)) { return ''; }
    if (C.notices) {
      var s = 0;
      STRONG.forEach(function (r) { if (r.test(t)) { s += 2; } });
      if (SOFT.test(t)) { s += 1; }
      var links = n.querySelectorAll('a[href]');
      if ([].some.call(links, function (a) { return SHOP_LINK.test(a.getAttribute('href')); })) { s += 2; }
      var a = 0;
      ANNOUNCE.forEach(function (r) { if (r.test(text)) { a = a ? a + 1 : 2; } });
      s += Math.min(a, 3);
      if (HOOK.test(text)) { s += 2; }
      if (!/plugin-install\.php|plugins\.php|update-core\.php/.test(location.pathname) && [].some.call(links, function (l) { return INSTALL_LINK.test(l.getAttribute('href')); })) { s += 3; }
      // Mostly a picture that links off-site, with hardly any words: a banner.
      if (text.length < 60 && [].some.call(n.querySelectorAll('a[href] img'), function (i) { return offsite(i.closest('a')) && i.width * i.height >= 4000; })) { s += 3; }
      if (s >= 3) { return 'promo'; }
    }
    if (C.reviews && REVIEW.test(t)) { return 'review'; }
    return '';
  }

  /* --------------------------------------------------------- the chip */
  function placeChip() {
    if (!C.chip || !hidden.length) { if (chip) { chip.remove(); chip = null; } return; }
    if (!chip) {
      chip = document.createElement('button');
      chip.type = 'button'; chip.id = 'ce-noise-chip'; chip.className = 'ce-noise-chip';
      chip.addEventListener('click', function () { shown = !shown; document.documentElement.classList.toggle('ce-noise-show', shown); label(); });
    }
    // One fixed spot under the page title, where WordPress shows notices, whatever the hidden notices were moved to later
    // (a plugin script moving its banner beside the list's status tabs dragged the chip in among them).
    var end = document.querySelector('#wpbody-content .wp-header-end'), first = hidden.filter(function (n) { return n.isConnected; })[0];
    if (end && end.parentNode) {
      if (end.nextSibling !== chip) { end.parentNode.insertBefore(chip, end.nextSibling); }
    } else if (first && chip.nextSibling !== first) { first.parentNode.insertBefore(chip, first); }
    label();
  }
  function label() {
    if (!chip) { return; }
    var n = hidden.filter(function (x) { return x.isConnected; }).length;
    var html = (C.eye || '') + '<span>' + (shown ? 'Hide ' + (n === 1 ? 'it' : 'them') + ' again' : n + (n === 1 ? ' promotion' : ' promotions') + ' hidden') + '</span>' + (shown ? '' : '<em>Show</em>');
    // Only rewrite when the words change: replacing the button's insides under the pointer swallows the click
    // (Safari drops a click whose pressed element is gone by the time the button is released).
    if (chip.__ceHtml !== html) { chip.innerHTML = html; chip.__ceHtml = html; }
    chip.setAttribute('aria-expanded', shown ? 'true' : 'false');
  }
  function remember(n, k) {
    try {
      var l = JSON.parse(localStorage.getItem(LOG) || '[]'), t = words(n).slice(0, 180);
      l = l.filter(function (x) { return x.t !== t; });
      l.unshift({ t: t, k: k, p: document.title.split(/[‹|—]/)[0].trim(), d: Date.now() });
      localStorage.setItem(LOG, JSON.stringify(l.slice(0, 12)));
    } catch (e) { /* storage off */ }
  }

  function scan(root) {
    if (!C.notices && !C.reviews) { return; }
    var box = root || document.getElementById('wpbody-content') || document.body;
    if (!box) { return; }
    var found = 0;
    [].forEach.call(box.querySelectorAll(SEL), function (n) {
      if (n.__ceNoise || mine(n) || n.parentNode.closest('.ce-noise-hidden')) { return; }
      var block = n.matches('.notice, div.updated, div.error, .update-nag, .fs-notice') || n.parentNode === box || n.parentNode.classList.contains('wrap') || /^(wpbody-content|ajax-response)$/.test(n.parentNode.id || '');
      if (!block) { return; }
      n.__ceNoise = 1;
      // Loose blocks at the top of the page (not marked as notices) are only judged when they look like a banner:
      // small, few words, nothing to fill in. Never an app or editor screen.
      if (!n.matches(NOTICE) && (n.querySelector('input, select, textarea, iframe, form, [contenteditable], [role="application"]') || words(n).length > 400 || n.offsetHeight > 480)) { return; }
      var k = kind(n);
      if (!k) { return; }
      n.classList.add('ce-noise-hidden'); n.setAttribute('data-ce-noise', k);
      hidden.push(n); remember(n, k); found++;
    });
    if (found) { placeChip(); }
  }

  /* Pop-up pointers ("Black Friday is on!") hang off <body>, outside the notices area. They are hidden outright:
     a pointer is anchored to a spot on screen, so it can't be shown again in the list. */
  function pointers() {
    if (!C.notices && !C.reviews) { return; }
    [].forEach.call(document.querySelectorAll('.wp-pointer'), function (n) {
      if (n.__ceNoise) { return; }
      n.__ceNoise = 1;
      var k = kind(n);
      if (k) { n.classList.add('ce-noise-gone'); n.setAttribute('data-ce-noise', k); remember(n, k); }
    });
  }

  /* notices printed later by scripts */
  function watch() {
    var box = document.getElementById('wpbody-content');
    if (!box || !window.MutationObserver) { return; }
    var t = 0;
    // Changes to the chip itself are not new notices: reacting to them would redraw the chip forever.
    var ours = function (x) { return chip && (x === chip || chip.contains(x)); };
    new MutationObserver(function (recs) {
      if (recs.every(function (r) { return ours(r.target) || [].concat([].slice.call(r.addedNodes), [].slice.call(r.removedNodes)).every(ours); })) { return; }
      clearTimeout(t); t = setTimeout(function () { scan(); placeChip(); }, 60);
    }).observe(box, { childList: true, subtree: true });
    new MutationObserver(pointers).observe(document.body, { childList: true });
  }

  /* ---------------------------------------------------- deactivation surveys */
  function plain(e) { return !(e.defaultPrevented || e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey); }
  if (C.surveys) {
    // Window capture runs before any plugin's own click handler, so the survey never opens.
    window.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('a[href]');
      if (!a || !plain(e) || !/[?&]action=deactivate(?:&|$)/.test(a.href) || !a.closest('#the-list, .plugins, tr[data-plugin], .plugin-card')) { return; }
      e.preventDefault(); e.stopImmediatePropagation();
      location.href = a.href;
    }, true);
    window.addEventListener('submit', function (e) {
      var f = e.target;
      if (!f || f.id !== 'bulk-action-form') { return; }
      var act = (f.querySelector('select[name=action]') || {}).value, act2 = (f.querySelector('select[name=action2]') || {}).value;
      if (/deactivate-selected/.test(act + ' ' + act2)) { e.stopImmediatePropagation(); } // the browser still submits the form
    }, true);
  }

  /* ---------------------------------------------- the settings screen's log */
  function log() {
    var box = document.querySelector('[data-ce-noise-log]');
    if (!box) { return; }
    var l = []; try { l = JSON.parse(localStorage.getItem(LOG) || '[]'); } catch (e) { /* storage off */ }
    if (!l.length) { return; }
    var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
    box.innerHTML = '<ul class="ce-noise-log__ul">' + l.map(function (x) {
      return '<li><span class="ce-badge ce-badge--' + (x.k === 'review' ? 'blue' : 'amber') + '">' + (x.k === 'review' ? 'Review request' : 'Promotion') + '</span><span class="ce-noise-log__t">' + esc(x.t) + '</span><span class="ce-muted">' + esc(x.p || '') + ' · ' + new Date(x.d).toLocaleDateString() + '</span></li>';
    }).join('') + '</ul><p><button type="button" class="ce-btn ce-btn--ghost ce-btn--sm" data-ce-noise-clear>Clear this list</button></p>';
    box.querySelector('[data-ce-noise-clear]').addEventListener('click', function () { try { localStorage.removeItem(LOG); } catch (e) { /* storage off */ } box.innerHTML = '<p class="ce-muted">Nothing hidden yet.</p>'; });
  }

  window.CENoise = { scan: scan, kind: kind };
  var st = document.createElement('style');
  st.textContent = '.ce-noise-hidden,.ce-noise-gone{display:none!important}html.ce-noise-show .ce-noise-hidden{display:block!important;outline:2px dashed rgba(120,120,140,.35);outline-offset:2px}' +
    '.ce-noise-chip{display:flex;width:fit-content;clear:both;align-items:center;gap:6px;margin:10px 0 6px;padding:4px 6px 4px 10px;border:0;border-radius:20px;background:rgba(120,124,140,.12);color:#50575e;font:500 12px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;cursor:pointer}' +
    '.ce-noise-chip:hover{background:rgba(120,124,140,.2)}.ce-noise-chip svg{width:13px;height:13px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}' +
    '.ce-noise-chip em{font-style:normal;font-weight:600;padding:1px 8px;border-radius:12px;background:#fff;color:#1e1e1e}html.ce-noise-show .ce-noise-chip{padding-right:10px}' +
    '.ce-noise-log__ul{margin:0 0 12px;padding:0;list-style:none}.ce-noise-log__ul li{display:grid;grid-template-columns:118px minmax(0,1fr) auto;gap:12px;align-items:center;padding:9px 0;border-bottom:1px solid rgba(128,128,140,.15);font-size:13px}.ce-noise-log__ul li .ce-badge{justify-self:start}.ce-noise-log__t{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' +
    'html.ce-dark .ce-noise-chip{background:rgba(255,255,255,.08);color:#c3c4c7}html.ce-dark .ce-noise-chip em{background:rgba(255,255,255,.14);color:#f0f0f1}';
  (document.head || document.documentElement).appendChild(st);
  document.addEventListener('DOMContentLoaded', function () { scan(); placeChip(); pointers(); watch(); log(); });
  window.addEventListener('load', function () { setTimeout(placeChip, 50); });
})();
