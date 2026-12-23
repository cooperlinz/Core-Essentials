/* Unsaved Essentials UI+ appearance preview. Preferences are stored by the normal Save changes form. */
(function () {
  'use strict';
  var defaults = window.CE_UI_PREVIEW, cleanup = null;
  if (!defaults) { return; }
  function appearance(o) {
    var b = document.body, dyn = o.sidebar !== 'classic';
    b.classList.toggle('ce-dyn', dyn);
    b.classList.toggle('ce-island', o.sidebar === 'island');
    b.classList.toggle('ce-attached', o.sidebar === 'attached');
    b.classList.toggle('ce-menuscroll', dyn || !!o.menu_scroll);
    document.dispatchEvent(new CustomEvent('ce:sidebar'));
    if (window.CECoreUI && window.CECoreUI.setDarkMode && o.dark) { window.CECoreUI.setDarkMode(o.dark); }
  }
  function init() {
    var form = document.querySelector('.ce-coreui-form');
    if (form && form.__cePreview) { return; }
    if (cleanup) { cleanup(); cleanup = null; }
    var user = window.CECoreUI && window.CECoreUI.dark ? window.CECoreUI.dark.user : '';
    if (!form) { appearance({ sidebar: defaults.sidebar, menu_scroll: defaults.menu_scroll, dark: user }); return; }
    var darkTouched = false;
    form.__cePreview = true;
    var mock = form.querySelector('.cs-mock'), status = form.querySelector('[data-ce-preview-status]'), view = 'settings';
    if (!mock) { return; }
    function value(n) {
      var fields = form.querySelectorAll('[name="ce[' + n + ']"]');
      for (var i = fields.length - 1; i >= 0; i--) {
        if (fields[i].type === 'checkbox') { return fields[i].checked; }
        if (fields[i].type !== 'radio' || fields[i].checked) { return fields[i].value; }
      }
      return '';
    }
    function draw(changed) {
      var o = { sidebar: value('sidebar'), menu_scroll: value('menu_scroll'), dark: darkTouched ? value('dark') : '' };
      appearance(o);
      mock.classList.toggle('is-design', !!value(view === 'lists' ? 'lists' : 'settings'));
      mock.classList.toggle('is-list', view === 'lists');
      mock.classList.toggle('is-groups', !!value('menu_groups'));
      mock.classList.toggle('is-icons', !!value('menu_icons'));
      mock.classList.toggle('is-tp', !!value('third_party'));
      mock.classList.toggle('is-scroll', o.sidebar !== 'classic' || !!o.menu_scroll);
      mock.classList.toggle('is-dark', document.documentElement.classList.contains('ce-dark'));
      mock.classList.toggle('is-island', o.sidebar === 'island');
      mock.classList.toggle('is-attached', o.sidebar === 'attached');
      Array.prototype.forEach.call(mock.querySelectorAll('[data-c], [data-o]'), function (item) {
        item.style.setProperty('--o', value('menu_groups') ? item.dataset.o : item.dataset.c);
      });
      if (status) { status.textContent = changed ? 'Preview updated. Select Save changes to keep your preferences.' : 'Point at the preview sidebar to expand it.'; }
    }
    form.addEventListener('change', function (e) {
      if (e.target.name === 'ce[dark]') { darkTouched = true; }
      if (/^ce\[(sidebar|menu_scroll|dark|settings|lists|menu_groups|menu_icons|third_party)\]$/.test(e.target.name)) { draw(true); }
    });
    form.addEventListener('click', function (e) {
      var button = e.target.closest('[data-ce-preview-view]');
      if (!button) { return; }
      view = button.dataset.cePreviewView;
      Array.prototype.forEach.call(form.querySelectorAll('[data-ce-preview-view]'), function (item) { item.setAttribute('aria-pressed', item === button ? 'true' : 'false'); });
      draw(false);
    });
    var media = window.matchMedia('(prefers-color-scheme: dark)');
    function systemTheme() {
      if (form.isConnected) { draw(false); }
      else if (media.removeEventListener) { media.removeEventListener('change', systemTheme); }
    }
    if (media.addEventListener) { media.addEventListener('change', systemTheme); }
    cleanup = function () { if (media.removeEventListener) { media.removeEventListener('change', systemTheme); } };
    draw(false);
  }
  document.addEventListener('ce:swap', init);
  init();
})();
