/* Essentials UI+ product editor (beta): a way back to Products, and Cmd/Ctrl+S saves. WooCommerce does everything else. */
(function () {
  'use strict';
  var P = window.CE_PRODUCT || {}, wrap = document.querySelector('#wpbody-content .wrap');
  if (!wrap || wrap.dataset.cePe) { return; }
  wrap.dataset.cePe = '1';
  var h1 = wrap.querySelector('h1.wp-heading-inline');
  if (h1 && P.list) {
    var a = document.createElement('a');
    a.className = 'ce-pe-crumb'; a.href = P.list; a.innerHTML = (P.back || '') + 'All products';
    wrap.insertBefore(a, h1);
  }
  var mac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
  var hint = document.createElement('p');
  hint.className = 'ce-pe-hint';
  hint.innerHTML = 'Press <kbd>' + (mac ? '⌘' : 'Ctrl') + '</kbd> <kbd>S</kbd> to save.';
  var end = wrap.querySelector('.wp-header-end');
  if (end) { end.parentNode.insertBefore(hint, end.nextSibling); }
  document.addEventListener('keydown', function (e) {
    if ((e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 's') {
      var btn = document.getElementById('publish') || document.getElementById('save-post');
      if (btn && !btn.disabled) { e.preventDefault(); btn.click(); }
    }
  });
})();
