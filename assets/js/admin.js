/* Sliding segmented controls + web-app style tab navigation (no framework). */
(function () {
  'use strict';
  var P = 'ce', W = '.' + P + '-wrap', IND = P + '-ind', TABS = '.' + P + '-tabs, .' + P + '-subnav', SEG = '.ce-subnav, .cb-tabs, .ce-seg, .fd-seg, .ce-db__groups';
  var slug = function (u) { try { return new URL(u || location.href, location.href).searchParams.get('page') || ''; } catch (e) { return ''; } };
  var ssKey = P + '-seg', mem = {};
  try { mem = JSON.parse(sessionStorage.getItem(ssKey) || '{}'); if (mem.page !== slug()) { mem = {}; } } catch (e) { mem = {}; }
  mem.rect = mem.rect || {};
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ------------------------------------------------ sliding indicator */
  function groups() { return Array.prototype.slice.call(document.querySelectorAll(SEG)); }
  function markCurrent(g) { [].forEach.call(g.querySelectorAll(':scope > li > a, :scope > a'), function (a) { if (a.classList.contains('is-active') || a.classList.contains('current')) { a.setAttribute('aria-current', 'page'); } else { a.removeAttribute('aria-current'); } }); }
  function ensure(g) {
    var i = g.querySelector(':scope > .' + IND);
    if (!i) { i = document.createElement('i'); i.className = IND; i.setAttribute('aria-hidden', 'true'); g.insertBefore(i, g.firstChild); g.classList.add(P + '-has'); }
    return i;
  }
  /* The chosen option, however a control marks it: a class, ARIA, or a checked radio inside a label. */
  function activeOf(g) {
    var a = g.querySelector(':scope > .is-active, :scope > .is-on, :scope > .active, :scope > [aria-checked="true"], :scope > [aria-selected="true"], :scope > li > a.current, :scope > li > a.is-active');
    if (a) { return a; }
    var c = g.querySelector(':scope > label > input:checked, :scope > * > label > input:checked');
    // the drawn pill is the span after the radio: its size and rounded corners, not the bare label's
    return c ? ( c.nextElementSibling && c.nextElementSibling.offsetWidth ? c.nextElementSibling : c.closest('label') ) : null;
  }
  function rectOf(g) {
    var a = activeOf(g);
    if (!a || !a.offsetWidth) { return null; }
    var gr = g.getBoundingClientRect(), ar = a.getBoundingClientRect();
    return { x: ar.left - gr.left - g.clientLeft, y: ar.top - gr.top - g.clientTop, w: ar.width, h: ar.height, r: getComputedStyle(a).borderRadius };
  }
  function vis(g) {   // where the pill is drawn right now, mid-slide included
    var i = g.querySelector(':scope > .' + IND);
    if (!i || i.style.opacity === '0' || !i.offsetWidth) { return rectOf(g); }
    var gr = g.getBoundingClientRect(), ir = i.getBoundingClientRect();
    return { x: ir.left - gr.left - g.clientLeft, y: ir.top - gr.top - g.clientTop, w: ir.width, h: ir.height, r: i.style.borderRadius };
  }
  function kids(g) { return Array.prototype.filter.call(g.children, function (c) { return !c.classList.contains(IND); }); }
  function paint(i, r, anim) {
    if (!r) { i.style.opacity = 0; return; }
    if (!anim || reduce) { i.style.transition = 'none'; }
    i.style.opacity = 1; i.style.width = r.w + 'px'; i.style.height = r.h + 'px'; i.style.borderRadius = r.r;
    i.style.transform = 'translate(' + r.x + 'px,' + r.y + 'px)';
    if (!anim || reduce) { void i.offsetWidth; i.style.transition = ''; }
  }
  function place(g, anim) {
    paint(ensure(g), rectOf(g), anim);
  }
  var raf = {};
  function later(g) { var k = groups().indexOf(g); cancelAnimationFrame(raf[k]); raf[k] = requestAnimationFrame(function () { place(g, true); }); }
  var recent = null;   // the pill of a control that was just clicked, in case the click redraws it
  function sigOf(g) { return g.className.replace(/\bce-has\b/g, '') + '|' + Array.prototype.map.call(g.children, function (c) { return c.classList.contains(IND) ? '' : (c.getAttribute('data-v') || c.getAttribute('data-g') || c.getAttribute('data-kw') || c.getAttribute('data-dev') || c.getAttribute('data-view') || c.textContent.trim().slice(0, 12)); }).join(','); }
  function setup(g) {
    if (g.__ind) { return; }
    g.__ind = 1; markCurrent(g);
    if (recent && Date.now() - recent.t < 700 && recent.sig === sigOf(g)) {
      var ri = ensure(g), rn = rectOf(g); recent = null;
      if (rn) { paint(ri, recent0, false); requestAnimationFrame(function () { requestAnimationFrame(function () { place(g, true); }); }); }
      if (window.MutationObserver) { new MutationObserver(function () { later(g); }).observe(g, { attributes: true, subtree: true, attributeFilter: ['class', 'aria-checked', 'aria-selected'] }); }
      return;
    }
    var i = ensure(g), k = groups().indexOf(g), now = rectOf(g), old = mem.rect[k];
    if (old && now && (old.x !== now.x || old.y !== now.y || old.w !== now.w)) {   // slide from where it was on the last screen
      paint(i, old, false); requestAnimationFrame(function () { requestAnimationFrame(function () { place(g, true); }); });
    } else { paint(i, now, false); }
    delete mem.rect[k];
    if (window.MutationObserver) { new MutationObserver(function () { later(g); }).observe(g, { attributes: true, subtree: true, attributeFilter: ['class', 'aria-checked', 'aria-selected'] }); }
    if (window.ResizeObserver) { var first = 1; new ResizeObserver(function () { if (first) { first = 0; return; } place(g, false); }).observe(g); }
  }
  function scan() { groups().forEach(setup); }
  var recent0 = null;
  function groupOf(el) { var g = el && el.closest && el.closest(SEG); return g && g.matches(SEG) ? g : null; }
  document.addEventListener('pointerdown', function (e) {
    var g = groupOf(e.target);
    if (g && g.__ind) { var i = g.querySelector(':scope > .' + IND); if (i && i.offsetWidth) { var gr = g.getBoundingClientRect(), ir = i.getBoundingClientRect(); recent0 = { x: ir.left - gr.left - g.clientLeft, y: ir.top - gr.top - g.clientTop, w: ir.width, h: ir.height, r: i.style.borderRadius }; recent = { t: Date.now(), sig: sigOf(g) }; } }
  }, true);
  /* Radios don't change any attribute when they're picked. */
  document.addEventListener('change', function (e) { var g = groupOf(e.target); if (g) { setup(g); later(g); } });
  /* Controls drawn after the page loads (the form builder, the email designer, the database workspace). */
  if (window.MutationObserver) {
    var scanT = 0;
    new MutationObserver(function () { if (!scanT) { scanT = requestAnimationFrame(function () { scanT = 0; scan(); }); } }).observe(document.body, { childList: true, subtree: true });
  }
  window.addEventListener('pagehide', function () { try { mem.page = slug(); groups().forEach(function (g, k) { var r = vis(g); if (r) { mem.rect[k] = r; } }); sessionStorage.setItem(ssKey, JSON.stringify(mem)); } catch (e) { /* private mode */ } });
  if (document.fonts && document.fonts.ready) { document.fonts.ready.then(function () { groups().forEach(function (g) { place(g, true); }); }); }

  /* ------------------------------------------------ tab navigation without reloads */
  var cache = {}, TTL = 90000, nav = true, current = location.href;
  function drop() { cache = {}; }
  function get(url) {
    var c = cache[url]; if (c && Date.now() - c.t < TTL) { return c.p; }
    var p = fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok || slug(r.url) !== slug(url)) { throw 0; }
      return r.text();
    });
    cache[url] = { t: Date.now(), p: p }; p['catch'](function () { delete cache[url]; });
    return p;
  }
  function eligible(a) {
    if (!a || !nav || a.target || a.hasAttribute('download') || !a.closest(TABS)) { return false; }
    var u; try { u = new URL(a.href, location.href); } catch (e) { return false; }
    return u.origin === location.origin && u.pathname === location.pathname && slug(u.href) === slug() && !u.hash;
  }
  function sig(d) {
    var out = [];
    Array.prototype.forEach.call(d.querySelectorAll('script[src],link[rel=stylesheet]'), function (n) { out.push((n.getAttribute('src') || n.getAttribute('href')).split('?')[0]); });
    Array.prototype.forEach.call(d.querySelectorAll('script:not([src])'), function (n) { if (/-js-(extra|before|after)$/.test(n.id) || n.type === 'application/json') { out.push(n.id + '=' + n.textContent.replace(/"time":"\d+"/g, '')); } });
    return out.sort().join('|');
  }
  function compatible(d) {
    var w = d.querySelector(W);
    if (!w || w.querySelector('script:not([type="text/template"]):not([type="application/json"])')) { return false; }
    return sig(d) === sig(document);
  }
  function hard(url) { location.href = url; }
  function same(a, b) {
    var x = kids(a), y = kids(b);
    if (x.length !== y.length) { return false; }
    return x.every(function (c, i) { return c.textContent === y[i].textContent && c.getAttribute('href') === y[i].getAttribute('href'); });
  }
  function apply(d, url, push) {
    var cw = document.querySelector(W), nw = d.querySelector(W);
    groups().forEach(function (g, k) { var r = vis(g); if (r) { mem.rect[k] = r; } });
    var ct = cw.querySelector(':scope > .' + P + '-tabs'), nt = nw.querySelector(':scope > .' + P + '-tabs');
    var ch = cw.querySelector(':scope > .' + P + '-top'), nh = nw.querySelector(':scope > .' + P + '-top');
    if (ct && nt && ch && nh && same(ct, nt)) {
      ch.replaceWith(nh);
      var nk = kids(nt); kids(ct).forEach(function (a, i) { a.classList.toggle('is-active', nk[i].classList.contains('is-active')); });
      while (ct.nextSibling) { ct.parentNode.removeChild(ct.nextSibling); }
      while (nt.nextSibling) { cw.appendChild(nt.nextSibling); }
    } else { cw.replaceWith(nw); cw = nw; }
    document.title = d.title;
    if (push) { history.pushState({ nav: 1 }, '', url); }
    current = url;
    scan(); mem.rect = {};
    var wrap = document.querySelector(W); wrap.classList.remove('is-busy'); wrap.classList.add('is-in');
    setTimeout(function () { wrap.classList.remove('is-in'); }, 260);
    if (wrap.getBoundingClientRect().top < 0) { window.scrollTo(0, window.pageYOffset + wrap.getBoundingClientRect().top - 40); }
    document.dispatchEvent(new CustomEvent(P + ':swap'));
  }
  function go(url, push) {
    var cw = document.querySelector(W), t = setTimeout(function () { cw.classList.add('is-busy'); }, 140);
    get(url).then(function (html) {
      clearTimeout(t);
      var d = new DOMParser().parseFromString(html, 'text/html');
      if (!compatible(d)) { return hard(url); }
      apply(d, url, push);
    }, function () { clearTimeout(t); hard(url); });
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a');
    if (e.defaultPrevented || e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || !eligible(a)) { return; }
    e.preventDefault();
    if (a.href === current) { return; }
    var sg = a.parentNode; Array.prototype.forEach.call(sg.querySelectorAll(':scope > a'), function (x) { x.classList.toggle('is-active', x === a); });   // slide the pill now, swap content when it arrives
    if (!history.state || !history.state.nav) { history.replaceState({ nav: 1 }, '', location.href); }
    go(a.href, true);
  });
  window.addEventListener('popstate', function (e) { if (e.state && e.state.nav) { go(location.href, false); } });
  function warm(e) { var a = e.target.closest && e.target.closest('a'); if (eligible(a) && a.href !== current) { get(a.href); } }
  ['mouseover', 'focusin', 'touchstart'].forEach(function (n) { document.addEventListener(n, warm, { passive: true }); });
  document.addEventListener('submit', drop, true);
  if (window.jQuery) { jQuery(document).ajaxSuccess(function (e, x, o) { if (o && /post/i.test(o.type || '')) { drop(); } }); }

  /* quietly preload the other tabs once the page is idle (skipped on slow or data-saver connections) */
  var c = navigator.connection;
  if (!(c && (c.saveData || /(^|-)2g$/.test(c.effectiveType || '')))) {
    var idle = window.requestIdleCallback || function (f) { return setTimeout(f, 1500); };
    window.addEventListener('load', function () {
      idle(function () {
        var links = Array.prototype.filter.call(document.querySelectorAll('.' + P + '-tabs a'), function (a) { return eligible(a) && a.href !== current; }).slice(0, 5), n = 0;
        (function next() { if (n >= links.length) { return; } get(links[n++].href); setTimeout(next, 700); })();
      });
    });
  }
  scan();
})();

jQuery(function ($) {
  'use strict';
  var A = window.CE_ADMIN || {};

  function toast(msg) {
    $('.ce-toast').remove();
    var t = $('<div class="ce-toast" role="status"></div>').text(msg).appendTo('body');
    setTimeout(function () { t.fadeOut(200, function () { t.remove(); }); }, 2600);
  }
  window.CE_toast = toast;

  /* module switches */
  function toggleModule(mod, on, done) {
    $.post(A.ajax, { action: 'ce_toggle_module', nonce: A.nonce, module: mod, on: on ? 1 : 0 })
      .done(function (r) { if (r && r.success) { toast(r.data && r.data.label ? r.data.label + (on ? ' turned on' : ' turned off') : 'Saved'); if (done) done(); } else toast('Could not save that change.'); })
      .fail(function () { toast('Could not save that change.'); });
  }
  $(document).on('change', '.ce-mod-toggle', function () {
    var $c = $(this), on = $c.is(':checked');
    toggleModule($c.data('mod'), on, function () { $c.closest('.ce-mod, .ce-modrow').toggleClass('is-off', !on); setTimeout(function () { location.reload(); }, 900); }); // the sidebar menu follows the switches
  });
  $(document).on('click', '.ce-mod-enable', function () {
    toggleModule($(this).data('mod'), true, function () { location.reload(); });
  });

  /* show a block only when another control has a value: data-when="name=a|b" (name is the ce[...] key) */
  function when() {
    $('[data-when]').each(function () {
      var m = String($(this).data('when')).split('='), $in = $('[name="ce[' + m[0] + ']"]'), v;
      if (!$in.length) { return; }
      var $cb = $in.filter(':checkbox');   // a switch: a hidden 0 plus the checkbox
      v = $cb.length ? ($cb.is(':checked') ? '1' : '0') : ($in.is(':radio') ? $in.filter(':checked').val() : $in.val());
      $(this).toggleClass('is-hidden', m[1].split('|').indexOf(v) < 0);
    });
  }
  $(document).on('change', '.ce-form-admin input, .ce-form-admin select', when);
  when();
  document.addEventListener('ce:swap', when);

  /* confirm links */
  $(document).on('click', '[data-confirm]', function (e) { if (!window.confirm($(this).data('confirm'))) { e.preventDefault(); e.stopImmediatePropagation(); } });

  /* copy */
  $(document).on('click', '[data-copy]', function () {
    var v = $(this).data('copy');
    if (navigator.clipboard) navigator.clipboard.writeText(v).then(function () { toast('Copied ' + v); });
  });

  /* media picker */
  $(document).on('click', '.ce-media-btn', function (e) {
    e.preventDefault();
    var $in = $(this).siblings('input');
    var frame = wp.media({ title: 'Choose an image', multiple: false, library: { type: 'image' } });
    frame.on('select', function () { $in.val(frame.state().get('selection').first().toJSON().url).trigger('change'); });
    frame.open();
  });

  /* repeater */
  $(document).on('click', '.ce-rep__add', function () {
    var $r = $(this).closest('.ce-rep'), i = parseInt($r.attr('data-next'), 10) || 0;
    var html = $r.find('.ce-rep__tpl').html().replace(/__i__/g, i);
    $r.find('.ce-rep__rows').append(html);
    $r.attr('data-next', i + 1);
    $r.find('.ce-rep__row:last input:first').trigger('focus');
  });
  $(document).on('click', '.ce-rep__del', function () { $(this).closest('.ce-rep__row').remove(); });

  /* select all */
  $(document).on('change', '.ce-all', function () { $(this).closest('table').find('tbody .ce-check input').prop('checked', this.checked); });

  /* capability filter */
  $(document).on('input', '.ce-capfilter', function () {
    var q = this.value.toLowerCase();
    $('.ce-caps label').each(function () { $(this).toggleClass('is-hidden', $(this).text().toLowerCase().indexOf(q) < 0); });
  });

  /* SMTP presets + test */
  $(document).on('click', '.ce-preset', function () {
    $('#ce-smtp-host').val($(this).data('host')); $('#ce-smtp-port').val($(this).data('port')); $('#ce-smtp-enc').val($(this).data('enc'));
    toast($(this).text() + ' settings filled in');
  });
  $(document).on('click', '#ce-test-send', function () {
    var $b = $(this).prop('disabled', true).text('Sending…');
    $('#ce-test-result,#ce-test-log').prop('hidden', true);
    $.post(A.ajax, { action: 'ce_smtp_test', nonce: A.nonce, to: $('#ce-test-to').val() })
      .done(function (r) {
        var ok = r.success && r.data.ok;
        $('#ce-test-result').prop('hidden', false).attr('class', 'ce-notice ' + (ok ? 'ce-notice--ok' : 'ce-notice--bad')).text(r.success ? (ok ? 'Sent. Check the inbox, and the spam folder, for the test message.' : 'WordPress could not send the message. The server conversation below shows why.') : (r.data && r.data.message) || 'Something went wrong.');
        if (r.success) $('#ce-test-log').prop('hidden', false).text(r.data.log);
      })
      .fail(function () { $('#ce-test-result').prop('hidden', false).attr('class', 'ce-notice ce-notice--bad').text('The request failed.'); })
      .always(function () { $b.prop('disabled', false).text('Send test email'); });
  });

  /* cleanup */
  $(document).on('change', '#ce-clean-all', function () {
    var on = this.checked;
    $('.ce-clean tr').each(function () { if ($(this).data('risk') !== 'caution') $(this).find('.ce-clean-item').prop('checked', on); });
  });
  $(document).on('click', '#ce-clean-run', function () {
    var items = $('.ce-clean-item:checked').map(function () { return this.value; }).get();
    if (!items.length) { toast('Check at least one item.'); return; }
    if (!window.confirm('Permanently delete the selected items?')) return;
    var $b = $(this).prop('disabled', true).text('Cleaning…');
    $.post(A.ajax, { action: 'ce_cleanup_run', nonce: A.nonce, items: items, rev_days: $('#ce-rev-days').val() })
      .done(function (r) {
        if (!r.success) { toast('Cleanup failed.'); return; }
        var total = 0;
        $.each(r.data.results, function (k, v) { total += v.removed; $('tr[data-key="' + k + '"] .ce-count').text(v.left); $('tr[data-key="' + k + '"] .ce-clean-item').prop('checked', false); });
        $('#ce-clean-msg').text('Removed ' + total + ' item' + (total === 1 ? '' : 's') + '.');
        toast('Cleanup finished');
      })
      .always(function () { $b.prop('disabled', false).text('Clean selected items'); });
  });
  $(document).on('click', '#ce-optimize', function () {
    var $b = $(this).prop('disabled', true).text('Optimizing…');
    $.post(A.ajax, { action: 'ce_optimize', nonce: A.nonce }).done(function (r) {
      $('#ce-opt-msg').text(r.success ? 'Optimized ' + r.data.tables + ' tables.' : 'Failed.');
    }).always(function () { $b.prop('disabled', false).text('Optimize all tables'); });
  });

  /* performance */
  $(document).on('click', '#ce-purge', function () {
    $.post(A.ajax, { action: 'ce_purge', nonce: A.nonce }).done(function (r) { toast(r.success ? 'Cache cleared (' + r.data.removed + ' pages)' : 'Could not clear the cache'); });
  });
  $(document).on('click', '#ce-webp-start', function () {
    var $b = $(this).prop('disabled', true), $bar = $('#ce-webp-bar').prop('hidden', false), $i = $bar.find('i'), $m = $('#ce-webp-msg');
    (function step(offset) {
      $.post(A.ajax, { action: 'ce_webp_bulk', nonce: A.nonce, offset: offset }).done(function (r) {
        if (!r.success) { $m.text(r.data && r.data.message || 'Failed.'); $b.prop('disabled', false); return; }
        var d = r.data, pct = d.total ? Math.round(d.done / d.total * 100) : 100;
        $i.css('width', pct + '%'); $m.text('Converted ' + d.done + ' of ' + d.total + ' images…');
        if (d.finished) { $m.text('Done. ' + d.total + ' images processed. Reload to see the savings.'); $b.prop('disabled', false); toast('Library converted'); } else step(d.done);
      }).fail(function () { $m.text('Request failed. Try again.'); $b.prop('disabled', false); });
    })(0);
  });
  $(document).on('click', '#ce-webp-del', function () {
    $.post(A.ajax, { action: 'ce_webp_delete', nonce: A.nonce }).done(function (r) { toast(r.success ? r.data.removed + ' WebP files removed' : 'Failed'); });
  });

  /* cookie design: preview + custom color visibility */
  function cookiePreview() {
    if (!($('#ce-prevsite').length && window.CooperConsent)) { return; }
    var $form = $('.ce-form-admin'), $stage = $('#ce-prev-stage'), $site = $('#ce-prevsite');
    var val = function (n) { var $e = $form.find('[name="ce[' + n + ']"]').not('[type=hidden]'); if (!$e.length) return null; if ($e.is(':checkbox')) return $e.is(':checked'); return $e.val(); };
    var base = JSON.parse(JSON.stringify(window.CE_COOKIE));
    function cfg() {
      var c = JSON.parse(JSON.stringify(base)), v;
      if ((v = val('layout')) !== null) c.layout = v;
      if ((v = val('mode')) !== null) c.mode = v;
      ['bg', 'text', 'accent'].forEach(function (k) { if ((v = val(k)) !== null) c.colors[k] = v; });
      if ((v = val('accent_text')) !== null) c.colors.accentText = v;
      if ((v = val('radius')) !== null) c.radius = parseInt(v, 10) || 0;
      ['title', 'message', 'accept', 'reject', 'customize', 'save'].forEach(function (k) { if ((v = val(k)) !== null) c.text[k] = v; });
      if ((v = val('policy_label')) !== null) c.text.policyLabel = v;
      c.policy = c.policy || '#';
      if ((v = val('show_reject')) !== null) c.showReject = v;
      if ((v = val('show_customize')) !== null) c.showCustomize = v;
      return c;
    }
    function draw() { window.CooperConsent.preview($stage[0], cfg(), $site[0]); $('#ce-custom-colors').toggle(val('mode') === 'custom'); $('#ce-reopen-pos').toggle(!!val('reopen')); }
    $form.on('input change', 'input,select,textarea', draw);
    $('#ce-prev-theme').on('change', function () { $site.attr('class', 'ce-prevsite ce-prevsite--' + this.value); draw(); });
    draw();
  }
  cookiePreview();
  document.addEventListener('ce:swap', cookiePreview);
});

































/* >>> suite primitives (generated from build/suite.js; ce) */
/* Settings screens: a section index beside long forms, live On/Off on section cards, and a save bar that
   knows about unsaved changes (Discard, and a warning before leaving the page). No dependencies. */
(function () {
  'use strict';
  var P = 'ce';
  function q(s, r) { return (r || document).querySelector(s); }
  function qa(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function snap(f) { try { return new URLSearchParams(new FormData(f)).toString(); } catch (e) { return ''; } }

  function cardSwitch(card) {
    // The card's own on/off: a switch in its first row, when that row holds nothing else to fill in.
    var row = q('.' + P + '-row', card); if (!row) return null;
    if (qa('.' + P + '-switch input[type=checkbox]', card).length !== 1) return null; // several switches: the card has no single state
    var ctl = q('.' + P + '-row__ctl', row) || row;
    var sw = q('.' + P + '-switch input[type=checkbox]', ctl);
    if (!sw || qa('input:not([type=hidden]):not([type=checkbox]),select,textarea', ctl).length) return null;
    return sw;
  }

  function states(cards, nav) {
    cards.forEach(function (c, i) {
      var sw = c._sw; if (!sw) return;
      var on = sw.checked && !sw.disabled;
      c.classList.toggle('is-on', on);
      var st = q('.' + P + '-card__state', c);
      if (st) st.innerHTML = '<span class="' + P + '-chip ' + P + '-chip--' + (on ? 'ok' : '') + '"><i></i>' + (sw.disabled ? 'Locked' : on ? 'On' : 'Off') + '</span>';
      if (nav && nav[i]) { var d = q('i', nav[i]); if (d) d.className = on ? 'is-on' : 'is-off'; }
    });
  }

  function index(form) {
    var wrap = form.closest('.' + P + '-wrap');
    if (!wrap || !/settings|tool/.test(wrap.getAttribute('data-kind') || '')) return;
    var cards = qa('.' + P + '-card', form).filter(function (c) { return !c.parentElement.closest('.' + P + '-card') && q('.' + P + '-card__head h3', c) && !c.closest('[hidden]') && !c.classList.contains(P + '-card--noindex'); });
    cards.forEach(function (c) { c._sw = cardSwitch(c); });
    var links = [];
    if (cards.length >= 3 && !form.closest('.' + P + '-set') && !form.closest('.' + P + '-split') && !form.hasAttribute('data-noindex')) { // a page with a side column (a live preview) has no room or need for an index
      var set = document.createElement('div'); set.className = P + '-set';
      var nav = document.createElement('nav'); nav.className = P + '-set__nav'; nav.setAttribute('aria-label', 'On this page');
      var main = document.createElement('div'); main.className = P + '-set__main';
      form.parentNode.insertBefore(set, form); set.appendChild(nav); set.appendChild(main); main.appendChild(form);
      cards.forEach(function (c, i) {
        if (!c.id) c.id = P + '-sec-' + (i + 1);
        var a = document.createElement('a'); a.href = '#' + c.id;
        var ico = q('.' + P + '-card__ico svg', c);
        a.innerHTML = (ico ? ico.outerHTML : '') + '<span></span><i></i>';
        a.querySelector('span').textContent = q('.' + P + '-card__head h3', c).textContent;
        a.addEventListener('click', function (e) { e.preventDefault(); links.forEach(function (l) { l.classList.toggle('is-current', l === a); }); hold = Date.now(); c.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' }); history.replaceState(null, '', '#' + c.id); });
        nav.appendChild(a); links.push(a);
      });
      var hold = 0;
      window.addEventListener('scroll', function () {
        if (Date.now() - hold > 900 && window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4) { links.forEach(function (l, i) { l.classList.toggle('is-current', i === links.length - 1); }); }
      }, { passive: true });
      if ('IntersectionObserver' in window) {
        var io = new IntersectionObserver(function (es) {
          if (Date.now() - hold < 900) return; // a click just picked the section
          es.forEach(function (e) { if (e.isIntersecting) { links.forEach(function (l) { l.classList.toggle('is-current', l.hash === '#' + e.target.id); }); } });
        }, { rootMargin: '-20% 0px -70% 0px' });
        cards.forEach(function (c) { io.observe(c); });
      }
      if (links[0]) links[0].classList.add('is-current');
      // Cards that show only for a choice (a provider's keys, say) are listed only while they show.
      var vis = function () { links.forEach(function (l, i) { l.style.display = cards[i].offsetParent === null ? 'none' : ''; }); };
      setTimeout(vis, 0);
      form.addEventListener('change', function () { setTimeout(vis, 0); });
    }
    states(cards, links);
    form.addEventListener('change', function () { states(cards, links); });
  }

  function savebar(form) {
    var bar = q('.' + P + '-savebar.is-smart', form); if (!bar) return;
    var base = snap(form), sending = false, msg = q('.' + P + '-savebar__msg span', bar);
    function check() {
      var dirty = snap(form) !== base;
      bar.classList.toggle('is-dirty', dirty);
      if (msg) msg.textContent = dirty ? 'Unsaved changes' : 'All changes saved';
    }
    form.addEventListener('input', check); form.addEventListener('change', check);
    var undo = q('.' + P + '-savebar__undo', bar);
    if (undo) undo.addEventListener('click', function () {
      form.reset();
      qa('input,select,textarea', form).forEach(function (el) { el.dispatchEvent(new Event('change', { bubbles: true })); });
      check();
    });
    form.addEventListener('submit', function () { sending = true; });
    window.addEventListener('beforeunload', function (e) { if (!sending && snap(form) !== base) { e.preventDefault(); e.returnValue = ''; } });
  }

  // A row whose only control is a switch: its wording moves under the row title, the switch to the right.
  function swRows(root) {
    qa('.' + P + '-row', root).forEach(function (row) {
      var ctl = q('.' + P + '-row__ctl', row), lab = q('.' + P + '-row__label', row);
      if (!ctl || !lab || row.classList.contains(P + '-row--sw')) return;
      var wraps = qa('.' + P + '-switch-wrap', ctl);
      if (wraps.length !== 1 || qa('input:not([type=hidden]):not([type=checkbox]),select,textarea,button,a', ctl).length || qa('input[type=checkbox]', ctl).length !== 1) return;
      if (ctl.children.length !== 1) return;
      var txt = wraps[0].querySelector(':scope > span:not(.' + P + '-switch)'), cb = q('input[type=checkbox]', ctl);
      row.classList.add(P + '-row--sw');
      if (cb.disabled) row.classList.add('is-locked');
      if (!txt || !txt.textContent.trim()) return;
      var p = document.createElement('p'); p.className = P + '-row__stmt'; p.id = (cb.id || ('sw' + Math.random().toString(36).slice(2))) + '-s'; p.textContent = txt.textContent;
      var l = q('label', lab); l.insertAdjacentElement('afterend', p);
      txt.className = 'screen-reader-text';
      cb.setAttribute('aria-describedby', ((cb.getAttribute('aria-describedby') || '') + ' ' + p.id).trim());
    });
  }

  function go() {
    qa('.' + P + '-wrap[data-kind=settings] .' + P + '-card, .' + P + '-wrap[data-kind=tool] .' + P + '-card').forEach(swRows); qa('form.' + P + '-form-admin').forEach(function (f) { index(f); savebar(f); }); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
})();
/* <<< suite primitives */

/* >>> suite drawer (generated from build/drawer.js) */
/* Slide-out panels: any [data-drawer="id"] button, or a link to #id, opens <dialog id> as a side panel. */
(function () {
  'use strict';
  function open(d, from) {
    if (!d || typeof d.showModal !== 'function' || d.open) return false;
    d.showModal(); d._from = from || null;
    var f = d.querySelector('input:not([type=hidden]):not([disabled]),select,textarea'); if (f) f.focus();
    return true;
  }
  function drawer(id) { var d = id && document.getElementById(id); return d && d.tagName === 'DIALOG' && /-drawer\b/.test(d.className) ? d : null; }
  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-drawer]');
    if (t && open(drawer(t.getAttribute('data-drawer')), t)) { e.preventDefault(); return; }
    var a = e.target.closest('a[href^="#"]');
    if (a && a.getAttribute('href').length > 1 && open(drawer(a.getAttribute('href').slice(1)), a)) { e.preventDefault(); return; }
    var c = e.target.closest('[data-drawer-close]');
    if (c) { var dc = c.closest('dialog'); if (dc) { e.preventDefault(); dc.close(); } return; }
    if (e.target.tagName === 'DIALOG' && /-drawer\b/.test(e.target.className)) {
      var r = e.target.getBoundingClientRect(); // a click outside the panel lands on the dialog itself (its backdrop)
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) e.target.close();
    }
  });
  document.addEventListener('close', function (e) { var d = e.target; if (d._from && d._from.focus) d._from.focus(); }, true);
  function auto() { var d = drawer(location.hash.slice(1)); if (d) open(d); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', auto); else auto();
})();
/* <<< suite drawer */
