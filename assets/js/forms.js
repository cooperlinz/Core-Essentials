(function () {
  'use strict';
  function invalid(w) { w.querySelectorAll('input:not([type=hidden]),select,textarea').forEach(function (x) { x.setAttribute('aria-invalid', 'true'); }); }
  var AJAX = (window.CE_FORMS || {}).ajax;

  function valueOf(form, name) {
    var els = form.querySelectorAll('[name="f[' + name + ']"],[name="f[' + name + '][]"]');
    if (!els.length) return '';
    var t = els[0].type, out = [];
    if (t === 'checkbox' || t === 'radio') {
      els.forEach(function (e) { if (e.checked) out.push(e.value); });
      return els.length > 1 || els[0].name.slice(-2) === '[]' ? out : (out[0] || '');
    }
    return els[0].value;
  }

  function runConditions(form) {
    var fields = {};
    form.querySelectorAll('[data-field]').forEach(function (w) { fields[w.getAttribute('data-field')] = w; });
    form.querySelectorAll('[data-cond]').forEach(function (w) {
      var c; try { c = JSON.parse(w.getAttribute('data-cond')); } catch (e) { return; }
      var src = fields[c.field]; if (!src) return;
      var v = valueOf(form, src.getAttribute('data-name')), show;
      if (c.op === 'filled') show = Array.isArray(v) ? v.length > 0 : v !== '';
      else { var m = Array.isArray(v) ? v.indexOf(c.val) > -1 : String(v) === String(c.val); show = c.op === 'is' ? m : !m; }
      w.hidden = !show;
      w.querySelectorAll('input,select,textarea').forEach(function (i) { i.disabled = !show; });
    });
  }

  /* ---------- captcha: Turnstile, reCAPTCHA v2/v3, hCaptcha. Scripts load only when a protected form is about to be used. ---------- */
  var LOADED = {}, FIELD = { turnstile: 'cf-turnstile-response', recaptcha2: 'g-recaptcha-response', recaptcha3: 'g-recaptcha-response', hcaptcha: 'h-captcha-response' };
  function load(p, key) {
    if (LOADED[p]) return LOADED[p];
    LOADED[p] = new Promise(function (ok, no) {
      var cb = '__ceCap' + p;
      window[cb] = function () { ok(); };
      var src = {
        turnstile: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=' + cb,
        recaptcha2: 'https://www.google.com/recaptcha/api.js?render=explicit&onload=' + cb,
        recaptcha3: 'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(key) + '&onload=' + cb,
        hcaptcha: 'https://js.hcaptcha.com/1/api.js?render=explicit&onload=' + cb
      }[p];
      var s = document.createElement('script'); s.src = src; s.async = true; s.onerror = function () { no(new Error('load')); };
      document.head.appendChild(s);
      setTimeout(function () { no(new Error('timeout')); }, 15000);
    });
    return LOADED[p];
  }
  function captcha(form) {
    var c; try { c = JSON.parse(form.getAttribute('data-captcha') || 'null'); } catch (e) { c = null; }
    if (!c || !FIELD[c.p]) return null;
    var dark = window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches;
    var theme = c.theme === 'auto' ? (c.p === 'turnstile' ? 'auto' : (dark ? 'dark' : 'light')) : c.theme;
    var st = { c: c, id: null, started: false }, done;
    st.ready = new Promise(function (ok) { done = ok; });
    st.start = function () {
      if (st.started) return; st.started = true;
      load(c.p, c.k).then(function () {
        var box = form.querySelector('.ce-f__cap');
        if (c.p === 'turnstile') st.id = window.turnstile.render(box, { sitekey: c.k, theme: theme, size: c.size, appearance: c.ap, action: 'ce_form' });
        else if (c.p === 'recaptcha2') st.id = window.grecaptcha.render(box, { sitekey: c.k, theme: theme, size: c.size });
        else if (c.p === 'hcaptcha') st.id = window.hcaptcha.render(box, { sitekey: c.k, theme: theme, size: c.size });
        done();
      }, function () { st.failed = true; done(); });
    };
    st.token = function () {
      st.start();
      return st.ready.then(function () {
        if (st.failed) throw new Error('load');
        if (c.p === 'recaptcha3') {
          return new Promise(function (ok, no) {
            window.grecaptcha.ready(function () { window.grecaptcha.execute(c.k, { action: 'ce_form' }).then(function (t) { form.querySelector('[name="g-recaptcha-response"]').value = t; ok(); }, no); });
          });
        }
        var tries = c.p === 'turnstile' ? 30 : 0;   // Turnstile may still be checking quietly: give it a few seconds
        return new Promise(function (ok, no) {
          (function wait() {
            var el = form.querySelector('[name="' + FIELD[c.p] + '"]');
            if (el && el.value) return ok();
            if (tries-- > 0) return setTimeout(wait, 200);
            no(new Error('need'));
          })();
        });
      });
    };
    st.reset = function () {
      try {
        if (c.p === 'turnstile') window.turnstile.reset(st.id);
        else if (c.p === 'recaptcha2') window.grecaptcha.reset(st.id);
        else if (c.p === 'hcaptcha') window.hcaptcha.reset(st.id);
      } catch (e) { /* widget not rendered */ }
    };
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (e) { if (e[0].isIntersecting) { io.disconnect(); st.start(); } }, { rootMargin: '300px' });
      io.observe(form);
    } else st.start();
    form.addEventListener('focusin', st.start, { once: true });
    return st;
  }

  // In Elementor's editor the form is for designing: it never sends.
  var editing = function () { return !!(window.elementorFrontend && elementorFrontend.isEditMode && elementorFrontend.isEditMode()); };

  function init(form) {
    if (form.hasAttribute('data-ce-ready')) return;
    form.setAttribute('data-ce-ready', '');
    if (editing()) {
      runConditions(form);
      form.addEventListener('input', function () { runConditions(form); });
      form.addEventListener('change', function () { runConditions(form); });
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var m = form.querySelector('.ce-f__msg'); if (m) { m.className = 'ce-f__msg is-ok'; m.textContent = 'Forms don’t send from the editor. Preview or publish the page to try it.'; }
      });
      return;
    }
    var start = Date.now(), cap = captcha(form);
    form.querySelector('[name="page_url"]').value = location.href;
    runConditions(form);
    form.addEventListener('input', function () { runConditions(form); });
    form.addEventListener('change', function () { runConditions(form); });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = form.querySelector('.ce-f__msg'), btn = form.querySelector('.ce-f__btn');
      form.querySelectorAll('.ce-f__err').forEach(function (x) { x.textContent = ''; });
      form.querySelectorAll('.is-invalid').forEach(function (x) { x.classList.remove('is-invalid'); });
      form.querySelectorAll('[aria-invalid]').forEach(function (x) { x.removeAttribute('aria-invalid'); });
      msg.className = 'ce-f__msg'; msg.textContent = '';

      // quick client-side required check; the server validates everything again
      var bad = null;
      form.querySelectorAll('[data-field]:not([hidden])').forEach(function (w) {
        var inputs = w.querySelectorAll('input[required],select[required],textarea[required]');
        if (!inputs.length) return;
        var ok = true, first = inputs[0];
        if (first.type === 'checkbox' && inputs.length > 1) ok = Array.prototype.some.call(inputs, function (i) { return i.checked; });
        else if (first.type === 'radio') ok = Array.prototype.some.call(inputs, function (i) { return i.checked; });
        else if (first.type === 'checkbox') ok = first.checked;
        else ok = !!first.value.trim();
        if (!ok) { w.classList.add('is-invalid'); invalid(w); w.querySelector('.ce-f__err').textContent = 'This field is required.'; bad = bad || first; }
      });
      if (bad) { bad.focus(); return; }

      form.querySelector('[name="ce_elapsed"]').value = Date.now() - start;
      btn.disabled = true; var label = btn.textContent; btn.textContent = 'Sending…';
      (cap ? cap.token() : Promise.resolve()).then(function () {
        return fetch(AJAX, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
      }, function (er) {
        throw { cap: er && er.message === 'load' ? 'The anti-spam check could not load. If you use a content blocker, allow it for this site and try again.' : 'Please complete the anti-spam check.' };
      })
        .then(function (r) { return r.json(); })
        .then(function (r) {
          if (r.success) {
            if (r.data.redirect) { location.href = r.data.redirect; return; }
            msg.className = 'ce-f__msg is-ok'; msg.textContent = r.data.message;
            form.reset(); runConditions(form); start = Date.now();
            if (form.getAttribute('data-after') === 'hide') {
              // Only the message stays, so nobody wonders whether to send it again.
              form.classList.add('is-sent');
              msg.setAttribute('tabindex', '-1'); msg.focus({ preventScroll: true });
              var top = form.getBoundingClientRect().top;
              if (top < 0 || top > window.innerHeight) form.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
          } else {
            msg.className = 'ce-f__msg is-bad'; msg.textContent = (r.data && r.data.message) || 'Something went wrong.';
            var f = (r.data && r.data.fields) || {};
            Object.keys(f).forEach(function (id) {
              var w = form.querySelector('[data-field="' + id + '"]'); if (!w) return;
              w.classList.add('is-invalid'); invalid(w); var e = w.querySelector('.ce-f__err'); if (e) e.textContent = f[id];
            });
          }
        })
        .catch(function (er) { msg.className = 'ce-f__msg is-bad'; msg.textContent = (er && er.cap) || 'Could not send. Check your connection and try again.'; })
        .then(function () { btn.disabled = false; btn.textContent = label; if (cap && cap.c.p !== 'recaptcha3') cap.reset(); });
    });
  }

  // Start every form on the page, and any added later (page builders, pop-ups): CEForms.init(element).
  function initAll(root) { (root || document).querySelectorAll('form.ce-f').forEach(init); }
  window.CEForms = { init: initAll };
  initAll();
  // Elementor: its editor draws widgets after the page loads, and pop-ups open later.
  var hooked = false;
  function hookElementor() {
    if (hooked || !window.elementorFrontend || !elementorFrontend.hooks) return;
    hooked = true;
    elementorFrontend.hooks.addAction('frontend/element_ready/ce-form.default', function ($el) { initAll($el[0]); });
  }
  if (window.jQuery) {
    jQuery(window).on('elementor/frontend/init', hookElementor);
    jQuery(document).on('elementor/popup/show', function () { initAll(); });
  }
  hookElementor();
})();
