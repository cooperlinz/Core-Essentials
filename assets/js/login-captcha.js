/* Core Essentials: the captcha chosen in Settings › Security › Captcha on the sign-in, lost-password and register forms.
   Loaded whenever the captcha is on, with or without the custom sign-in look. */
(function () {
  'use strict';
  var root = document.documentElement;

  var FIELD = { turnstile: 'cf-turnstile-response', recaptcha2: 'g-recaptcha-response', recaptcha3: 'g-recaptcha-response', hcaptcha: 'h-captcha-response' };
  var loading = {};
  function load(p, key) {
    if (loading[p]) { return loading[p]; }
    loading[p] = new Promise(function (ok, no) {
      var cb = '__ceLoginCap' + p;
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
    return loading[p];
  }
  function isDark() { return root.dataset.theme ? root.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches; }
  Array.prototype.forEach.call(document.querySelectorAll('.ce-l-cap[data-captcha]'), function (box) {
    var c; try { c = JSON.parse(box.getAttribute('data-captcha')); } catch (e) { return; }
    var form = box.closest('form'); if (!form || !FIELD[c.p]) { return; }
    var theme = c.theme === 'auto' ? (c.p === 'turnstile' ? 'auto' : (isDark() ? 'dark' : 'light')) : c.theme;
    var ready = load(c.p, c.k).then(function () {
      if (c.p === 'turnstile') { window.turnstile.render(box, { sitekey: c.k, theme: theme, size: c.size === 'compact' ? 'compact' : 'normal', appearance: c.ap, action: 'ce_login',
        'error-callback': function (code) { say('The anti-spam check failed (Cloudflare error ' + code + '). Reload the page to try again.'); if (window.console) { console.warn('Turnstile error', code); } },
        'callback': function () { var m = form.querySelector('.ce-l-cap-msg'); if (m) { m.textContent = ''; } } }); }
      else if (c.p === 'recaptcha2') { window.grecaptcha.render(box, { sitekey: c.k, theme: theme, size: c.size === 'compact' ? 'compact' : 'normal' }); }
      else if (c.p === 'hcaptcha') { window.hcaptcha.render(box, { sitekey: c.k, theme: theme, size: c.size === 'compact' ? 'compact' : 'normal' }); }
    });
    function say(m) {
      var el = form.querySelector('.ce-l-cap-msg');
      if (!el) { el = document.createElement('p'); el.className = 'ce-l-cap-msg'; el.setAttribute('role', 'alert'); box.parentNode.insertBefore(el, box.nextSibling); }
      el.textContent = m;
    }
    var passed = false;
    form.addEventListener('submit', function (e) {
      if (passed) { return; }
      if (c.p === 'recaptcha3') {
        e.preventDefault();
        ready.then(function () {
          window.grecaptcha.ready(function () {
            window.grecaptcha.execute(c.k, { action: 'ce_login' }).then(function (t) {
              box.querySelector('[name="g-recaptcha-response"]').value = t; passed = true;
              (form.querySelector('[type=submit]') || {}).disabled = false;
              HTMLFormElement.prototype.submit.call(form);
            });
          });
        }, function () { say('The anti-spam check could not load. Check your connection and reload the page.'); });
        return;
      }
      var el = form.querySelector('[name="' + FIELD[c.p] + '"]');
      if (!el || !el.value) { e.preventDefault(); say('Please complete the anti-spam check.'); }
    });
    ready.catch(function () { say('The anti-spam check could not load. Check your connection and reload the page.'); });
  });
})();
