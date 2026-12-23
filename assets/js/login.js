/* Core Essentials sign-in page: light/dark and the artwork fading in. The captcha is in login-captcha.js. */
(function () {
  'use strict';
  var root = document.documentElement, body = document.body;

  /* ---------- look ---------- */
  var win = document.getElementById('login'); if (win && !document.querySelector('main,[role=main]')) { win.setAttribute('role', 'main'); }
  requestAnimationFrame(function () { requestAnimationFrame(function () { body.classList.add('is-ready'); }); });
  var art = document.querySelector('.cs-art'), credit = document.querySelector('.cs-credit');
  function show() { if (art) { art.classList.add('is-in'); } if (credit) { credit.classList.add('is-in'); } }
  if (art) { if (art.complete && art.naturalWidth) { show(); } else { art.addEventListener('load', show); art.addEventListener('error', function () { art.remove(); if (credit) { credit.remove(); } }); } }
  var theme = document.querySelector('.cs-theme');
  if (theme) {
    theme.addEventListener('click', function () {
      var dark = root.dataset.theme ? root.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
      root.dataset.theme = dark ? 'light' : 'dark';
      try { localStorage.setItem('ce-setup-theme', root.dataset.theme); } catch (e) { /* private window */ }
    });
  }
})();
