/* Setup assistant: steps, transitions, greeting, background art, light/dark, live previews. */
(function () {
  'use strict';
  var C = window.CE_SETUP || {}, doc = document.documentElement;
  var form = document.querySelector('.cs-win'), vp = form.querySelector('.cs-viewport'), all = [].slice.call(form.querySelectorAll('.cs-step'));
  var back = form.querySelector('[data-go=back]'), next = form.querySelector('[data-go=next]'), dotsBox = form.querySelector('.cs-dots');
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches, cur = all[0], lock = false;
  function $$(s, c) { return [].slice.call((c || form).querySelectorAll(s)); }
  function field(name) { return form.querySelector('[name="' + name + '"]'); }
  function on(name) { var f = field(name); return !!(f && f.checked); }
  function radio(name) { var f = form.querySelector('[name="' + name + '"]:checked'); return f ? f.value : ''; }

  /* ---------- light / dark: follows the browser until you choose ---------- */
  var dark = window.matchMedia ? matchMedia('(prefers-color-scheme: dark)') : { matches: false };
  document.querySelector('.cs-theme').addEventListener('click', function () {
    var isDark = doc.dataset.theme ? doc.dataset.theme === 'dark' : dark.matches, t = isDark ? 'light' : 'dark';
    doc.dataset.theme = t;
    try { if (t === (dark.matches ? 'dark' : 'light')) { localStorage.removeItem('ce-setup-theme'); delete doc.dataset.theme; } else { localStorage.setItem('ce-setup-theme', t); } } catch (e) { /* private mode */ }
  });

  /* ---------- background artwork ---------- */
  function art() {
    var img = document.querySelector('.cs-art'), cr = document.querySelector('.cs-credit');
    fetch(C.ajax + '?action=ce_setup_bg&nonce=' + encodeURIComponent(C.nonce), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.success) { return; }
        var a = j.data, tried = false;
        img.onload = function () {
          img.classList.add('is-in');
          doc.style.setProperty('--art', 'url("' + img.currentSrc.replace(/"/g, '%22') + '")');
          if (a.artist_link && a.source_link) {
            // Unsplash: the photographer and Unsplash, each linked, as Unsplash requires.
            var span = document.createElement('span'), link = function (t, h) { var l = document.createElement('a'); l.textContent = t; l.href = h; l.target = '_blank'; l.rel = 'noopener noreferrer'; return l; };
            span.className = cr.className;
            span.append('Photo by ', link(a.artist || 'an Unsplash photographer', a.artist_link), ' on ', link('Unsplash', a.source_link));
            cr.replaceWith(span); cr = span;
          } else {
            var who = [a.title, a.artist ? 'by ' + a.artist : ''].filter(Boolean).join(' ');
            cr.textContent = (who ? who + ', ' : '') + a.source; cr.href = a.link;
          }
          cr.hidden = false;
          requestAnimationFrame(function () { cr.classList.add('is-in'); });
        };
        img.onerror = function () { if (!tried && a.fallback) { tried = true; img.src = a.fallback; } };
        img.src = a.url;
      }).catch(function () { /* the gradient stays */ });
  }

  /* ---------- greeting ---------- */
  var words = ['Hello', 'Bonjour', 'Hola', 'Hallo', 'Ciao', 'Olá', 'Hej', 'こんにちは', '안녕하세요', '你好', 'Привет', 'Merhaba', 'Γειά σου', 'Namaste', 'Halo', 'Hoi'], wi = 0, gt = null;
  var greet = document.querySelector('.cs-greet');
  function cycle() {
    var old = greet.querySelector('span:not(.is-out)'), n = document.createElement('span');
    wi = (wi + 1) % words.length; n.textContent = words[wi]; n.className = 'is-pre'; greet.appendChild(n);
    requestAnimationFrame(function () { requestAnimationFrame(function () { n.className = ''; if (old) { old.className = 'is-out'; setTimeout(function () { old.remove(); }, 900); } }); });
  }
  function greeting(go) { clearInterval(gt); if (go && greet && !reduce) { gt = setInterval(cycle, 2200); } }

  /* ---------- which steps apply: only the tools you switched on ---------- */
  function modOn(m) { return on('mods[' + m + ']'); }
  function steps() { return all.filter(function (s) { return !s.dataset.needs || modOn(s.dataset.needs); }); }

  /* ---------- Essentials UI+ live preview ---------- */
  var mock = form.querySelector('.cs-mock');
  function flip(box, mutate) {
    var kids = [].slice.call(box.children), first = kids.map(function (k) { return k.getBoundingClientRect().top; });
    mutate();
    if (reduce || !box.offsetParent) { return; }
    kids.forEach(function (k, i) {
      var d = first[i] - k.getBoundingClientRect().top; if (!d) { return; }
      k.style.transition = 'none'; k.style.transform = 'translateY(' + d + 'px)';
      requestAnimationFrame(function () { requestAnimationFrame(function () { k.style.transition = 'transform .55s cubic-bezier(.32,.72,.24,1)'; k.style.transform = ''; }); });
    });
  }
  function previewUI() {
    if (!mock) { return; }
    var d = radio('coreui[dark]'), isDark = d === 'on' || (d === 'auto' && (doc.dataset.theme ? doc.dataset.theme === 'dark' : dark.matches));
    var groups = on('coreui[menu_groups]');
    mock.classList.toggle('is-design', on('coreui[settings]'));
    mock.classList.toggle('is-icons', on('coreui[menu_icons]'));
    mock.classList.toggle('is-tp', on('coreui[third_party]'));
    mock.classList.toggle('is-dark', isDark);
    var sb = radio('coreui[sidebar]');
    mock.classList.toggle('is-island', sb === 'island');
    mock.classList.toggle('is-attached', sb === 'attached');
    mock.classList.toggle('is-scroll', sb !== 'classic' || on('coreui[menu_scroll]'));
    var side = mock.querySelector('.cs-mock__side');
    if (side.__g !== groups) {
      var apply = function () {
        mock.classList.toggle('is-groups', groups);
        $$('.cs-mock__i', side).forEach(function (i) { i.style.setProperty('--o', groups ? i.dataset.o : i.dataset.c); });
        $$('.cs-mock__h', side).forEach(function (h) { h.style.setProperty('--o', h.dataset.o); });
      };
      if (side.__g === undefined) { apply(); } else { flip(side, apply); }
      side.__g = groups;
    }
  }

  /* ---------- cookie preview ---------- */
  var site = form.querySelector('.cs-site');
  function ifs() {
    $$('[data-if]').forEach(function (r) { r.classList.toggle('is-hidden', !r.dataset.if.split('|').some(function (c) { var kv = c.split('='); return kv.length > 1 ? radio(kv[0]) === kv[1] : on(c); })); });
  }
  function previewCookies() {
    ifs();
    if (!site) { return; }
    var corner = on('cookies[corner]');
    site.className = 'cs-site mode-' + (radio('cookies[mode]') || 'adaptive') + (corner ? '' : ' is-bar') + (radio('cookies[side]') === 'right' ? ' side-right' : '') + (on('cookies[reject]') ? '' : ' no-reject') + (on('cookies[reopen]') ? ' has-btn' : '');
  }

  /* ---------- "Set up later" on a step: remember the choice and move on; touching the step again undoes it ---------- */
  form.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-later]');
    if (!b) { return; }
    var h = form.querySelector('[name="' + b.dataset.later + '"]');
    if (h) { h.value = '1'; }
    b.closest('.cs-step').classList.add('is-later');
    next.click();
  });
  form.addEventListener('input', function (e) {
    var st = e.target.closest && e.target.closest('.cs-step');
    if (!st || !st.classList.contains('is-later') || e.target.type === 'hidden') { return; }
    st.classList.remove('is-later');
    Array.prototype.forEach.call(st.querySelectorAll('[data-later]'), function (b) { var h = form.querySelector('[name="' + b.dataset.later + '"]'); if (h) { h.value = '0'; } });
  });

  /* ---------- switches ---------- */
  form.addEventListener('change', function (e) {
    var t = e.target;
    if (t.name === 'dup_media' && t.checked && !modOn('duplicate')) { field('mods[duplicate]').checked = true; }
    if (t.name === 'mods[duplicate]' && !t.checked) { var dm = field('dup_media'); if (dm) { dm.checked = false; } }
    previewUI(); previewCookies(); dots();
    if (t.closest('.cs-step') === cur) { fitHeight(cur, true); }
  });
  dark.addEventListener && dark.addEventListener('change', previewUI);
  document.querySelector('.cs-theme').addEventListener('click', function () { setTimeout(previewUI, 0); });

  /* ---------- steps ---------- */
  /* the size the regular steps settle at: long lists use it too and scroll inside */
  var regular = 0;
  function measure() {
    regular = 0;
    all.forEach(function (st) {
      if (st.classList.contains('cs-step--scroll') || st.querySelector('.cs-split') || st.dataset.step === 'hello') { return; }
      regular = Math.max(regular, st.scrollHeight);
    });
    regular = Math.max(regular, 420);
  }
  function fitHeight(step, animate) {
    var max = window.innerHeight - 96 - form.querySelector('.cs-nav').offsetHeight;
    if (!animate) { vp.style.transition = 'none'; }
    var want = step.classList.contains('cs-step--scroll') ? regular : step.scrollHeight;
    vp.style.height = Math.min(want, Math.max(240, max)) + 'px';
    if (!animate) { void vp.offsetHeight; vp.style.transition = ''; }
  }
  function where() { $$('[data-where]').forEach(function (li) { li.hidden = !modOn(li.dataset.where); }); }
  function dots() {
    var list = steps(), i = list.indexOf(cur);
    if (dotsBox.children.length !== list.length) { dotsBox.innerHTML = list.map(function () { return '<i></i>'; }).join(''); }
    [].forEach.call(dotsBox.children, function (d, k) { d.classList.toggle('is-on', k === i); });
    back.classList.toggle('is-hidden', i <= 0);
    next.textContent = i === 0 ? (form.dataset.first || 'Get started') : i === list.length - 1 ? (form.dataset.last || 'Start using WordPress') : 'Continue';
  }
  function go(dir) {
    var list = steps(), i = list.indexOf(cur), step = list[i + dir];
    if (lock || !step) { return; }
    lock = true;
    var from = cur, fwd = dir > 0;
    if (step.dataset.step === 'done') { where(); }
    step.style.transition = 'none'; step.classList.remove('is-left');
    if (!fwd) { step.classList.add('is-left'); }
    void step.offsetWidth; step.style.transition = '';
    from.classList.remove('is-on'); from.classList.toggle('is-left', fwd);
    step.classList.remove('is-left'); step.classList.add('is-on');
    step.scrollTop = 0; cur = step;
    form.classList.toggle('is-wide', !!step.querySelector('.cs-split'));
    dots();
    setTimeout(function () { fitHeight(step, true); }, form.classList.contains('is-wide') !== !!from.querySelector('.cs-split') ? 120 : 0);
    fitHeight(step, true);
    greeting(step.dataset.step === 'hello');
    setTimeout(function () { lock = false; fitHeight(step, true); var f = step.querySelector('input:not([type=radio])') || step.querySelector('input:checked'); if (f && step.dataset.step !== 'done') { f.focus({ preventScroll: true }); } else { next.focus({ preventScroll: true }); } }, reduce ? 0 : 620);
  }
  function finish() {
    next.disabled = true; next.textContent = form.dataset.finish || 'Setting up…';
    form.classList.add('is-leaving');
    setTimeout(function () { form.submit(); }, reduce ? 0 : 420);
  }
  form.querySelectorAll('.cs-copy').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = b.dataset.copy, done = function () { b.textContent = 'Copied'; setTimeout(function () { b.textContent = 'Copy'; }, 1600); };
      if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(done, function () {}); return; }
      var ta = document.createElement('textarea'); ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); done(); } catch (e) {} document.body.removeChild(ta);
    });
  });
  next.addEventListener('click', function () { var l = steps(); if (l.indexOf(cur) === l.length - 1) { finish(); } else { go(1); } });
  back.addEventListener('click', function () { go(-1); });
  form.addEventListener('submit', function (e) { var l = steps(); if (l.indexOf(cur) !== l.length - 1) { e.preventDefault(); go(1); } });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !/BUTTON|A/.test(document.activeElement.tagName)) { e.preventDefault(); next.click(); }
    if (e.key === 'ArrowRight' && e.altKey) { go(1); }
    if (e.key === 'ArrowLeft' && e.altKey) { go(-1); }
  });
  window.addEventListener('resize', function () { measure(); fitHeight(cur, false); });

  previewUI(); previewCookies(); dots(); measure();
  fitHeight(cur, false);
  art();
  var start = function () { doc.classList.add('is-ready'); measure(); fitHeight(cur, false); greeting(true); next.focus({ preventScroll: true }); };
  (document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()).then(function () { setTimeout(start, reduce ? 0 : 180); });
})();
