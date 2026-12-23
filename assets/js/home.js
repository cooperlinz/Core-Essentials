/* Essentials UI+ Dashboard: a greeting by your own clock, the weather beside the date, and quick draft without leaving the page. */
(function () {
  'use strict';
  var C = window.CE_HOME;
  if (!C) { return; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;'); }
  function post(data) {
    var f = new FormData(); f.append('nonce', C.nonce);
    Object.keys(data).forEach(function (k) { f.append(k, data[k]); });
    return fetch(C.ajax, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }

  /* ---------------------------------------------------------------- greeting */
  /* The page head already set it before paint; this keeps it right if the tab stays open past a boundary. */
  var hi = document.querySelector('[data-ce-hi]'), today = document.querySelector('[data-ce-today]');
  function greet() {
    var n = new Date(), h = n.getHours();
    if (hi) { hi.textContent = (h < 5 ? 'Good evening' : h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening') + ', ' + hi.getAttribute('data-name'); }
    if (today) { try { today.textContent = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { weekday: 'long', day: 'numeric', month: 'long' }).format(n); } catch (e) { /* keep the server's date */ } }
  }
  greet();
  setInterval(greet, 60000);

  /* ----------------------------------------------------------------- weather */
  /* Follows the person: their device's position when the browser already allows it (never prompting on its own),
     otherwise the server's guess from their internet address, otherwise the site's fallback place. */
  var wx = document.querySelector('[data-ce-wx]');
  if (wx && C.weather) {
    /* WMO weather codes, as Open-Meteo reports them: code => [ kind, day label, night label ] */
    var CODES = {
      0: ['clear', 'Sunny', 'Clear'], 1: ['partly', 'Mostly sunny', 'Mostly clear'], 2: ['partly', 'Partly cloudy'], 3: ['cloud', 'Cloudy'],
      45: ['fog', 'Foggy'], 48: ['fog', 'Frosty fog'],
      51: ['drizzle', 'Light drizzle'], 53: ['drizzle', 'Drizzle'], 55: ['drizzle', 'Heavy drizzle'], 56: ['drizzle', 'Freezing drizzle'], 57: ['drizzle', 'Freezing drizzle'],
      61: ['rain', 'Light rain'], 63: ['rain', 'Rain'], 65: ['rain', 'Heavy rain'], 66: ['rain', 'Freezing rain'], 67: ['rain', 'Freezing rain'],
      71: ['snow', 'Light snow'], 73: ['snow', 'Snow'], 75: ['snow', 'Heavy snow'], 77: ['snow', 'Snow grains'],
      80: ['rain', 'Showers'], 81: ['rain', 'Showers'], 82: ['rain', 'Heavy showers'], 85: ['snow', 'Snow showers'], 86: ['snow', 'Snow showers'],
      95: ['storm', 'Thunderstorm'], 96: ['storm', 'Thunder and hail'], 99: ['storm', 'Thunder and hail']
    };
    var MAP = C.wxMap || {}, ICONS = C.wxIcons || {};
    /* The same Lucide line icons as the sidebar, drawn in the text color */
    function icon(kind, day) {
      var name = (!day && MAP[kind + '-night']) || MAP[kind] || 'cloud';
      return '<svg class="ce-i wx wx--' + kind + (day ? '' : ' wx--night') + '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + (ICONS[name] || '') + '</svg>';
    }
    var granted = false;
    function deg(v) { return v == null ? '' : v + '°'; }
    function render(w) {
      var c = CODES[w.code] || ['cloud', 'Cloudy'];
      var label = (!w.day && c[2]) ? c[2] : c[1];
      var from = w.src === 'device' ? 'Your device’s location.' : w.src === 'ip' ? 'Roughly where your internet connection is.' : 'The site’s location.';
      var tip = label + (w.place ? ' in ' + w.place : '') + '. ' + deg(w.temp) + (w.unit === 'f' ? 'F' : 'C') + ', feels like ' + deg(w.feels) + '. High ' + deg(w.hi) + ', low ' + deg(w.lo) + '.'
        + (w.rain != null ? ' ' + w.rain + '% chance of rain today.' : '') + ' Wind ' + w.wind + ' ' + w.speed + '. ' + from
        + (w.src === 'device' ? '' : ' Select to use your device’s location.');
      wx.className = 'ce-wx is-' + c[0] + ' is-' + (w.src || 'site');
      wx.innerHTML = '<button type="button" class="ce-wx__btn" data-ce-wx-locate title="' + esc(tip) + '" aria-label="' + esc(tip) + '">'
        + icon(c[0], w.day)
        + '<b class="ce-wx__t">' + esc(deg(w.temp)) + '</b>'
        + '<span class="ce-wx__txt">' + esc(label) + (w.place ? '<span class="ce-wx__pl"> · ' + esc(w.place) + '</span>' : '') + '</span>'
        + (w.hi != null ? '<span class="ce-wx__hl" aria-hidden="true">' + esc(deg(w.hi)) + ' / ' + esc(deg(w.lo)) + '</span>' : '')
        + '</button>';
    }
    function ask(msg) {
      wx.className = 'ce-wx is-ask';
      wx.innerHTML = '<button type="button" class="ce-wx__btn" data-ce-wx-locate>' + icon('partly', 1) + '<span class="ce-wx__txt">' + esc(msg || 'Show the weather where you are') + '</span></button>'
        + (C.wxSettings ? '<a class="ce-wx__set" href="' + esc(C.wxSettings) + '">or set a place</a>' : '');
    }
    function oops(msg) {
      wx.className = 'ce-wx is-off';
      wx.innerHTML = '<span class="ce-wx__txt">' + esc(msg) + '</span>';
    }
    function load(extra) {
      wx.classList.add('is-loading');
      return post(Object.assign({ action: 'ce_weather' }, extra || {})).then(function (r) {
        wx.classList.remove('is-loading');
        if (!r || !r.success) { oops((r && r.data && r.data.message) || 'Weather is unavailable right now.'); return; }
        if (r.data.need) { ask(); return; }
        render(r.data);
      }, function () { wx.classList.remove('is-loading'); oops('Weather is unavailable right now.'); });
    }
    /* prompt: true only when the person asked (selected the weather); otherwise this never shows a permission prompt */
    function locate(prompt) {
      if (!navigator.geolocation) { if (prompt) { ask('Your browser cannot share a location'); } else { load(); } return; }
      wx.classList.add('is-loading');
      navigator.geolocation.getCurrentPosition(function (pos) {
        granted = true;
        load({ lat: pos.coords.latitude, lon: pos.coords.longitude });
      }, function (err) {
        wx.classList.remove('is-loading');
        if (!prompt) { load(); return; }
        if (wx.classList.contains('is-ask')) { ask(err && err.code === 1 ? 'Location is blocked in your browser' : 'Could not find where you are'); }
        else { var b = wx.querySelector('.ce-wx__btn'); if (b) { b.title = (err && err.code === 1 ? 'Location is blocked in this browser, so the weather follows your internet connection.' : 'Could not find where you are.'); } }
      }, { timeout: 10000, maximumAge: 15 * 60 * 1000 });
    }
    function refresh() {
      if (granted) { locate(false); return; }
      load();
    }
    wx.addEventListener('click', function (e) { if (e.target.closest('[data-ce-wx-locate]')) { e.preventDefault(); locate(true); } });
    if (typeof C.weather === 'object') { render(C.weather); }   // the cached forecast for this connection, at once
    var perm = navigator.permissions && navigator.permissions.query ? navigator.permissions.query({ name: 'geolocation' }) : Promise.reject();
    perm.then(function (st) {
      if (st.state === 'granted') { granted = true; locate(false); }
      else if (typeof C.weather !== 'object') { load(); }
    }, function () { if (typeof C.weather !== 'object') { load(); } });
    setInterval(function () { if (!document.hidden) { refresh(); } }, 30 * 60 * 1000);
  }

  /* -------------------------------------------------------------- quick draft */
  var form = document.querySelector('[data-ce-qd]');
  if (!form) { return; }
  var msg = form.querySelector('[data-ce-qd-msg]'), btn = form.querySelector('button');
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = new FormData(form);
    f.append('action', 'ce_quick_draft'); f.append('nonce', C.nonce);
    btn.disabled = true; msg.textContent = 'Saving…';
    fetch(C.ajax, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
      btn.disabled = false;
      if (!r || !r.success) { msg.textContent = (r && r.data && r.data.message) || 'Could not save the draft.'; return; }
      form.reset(); msg.textContent = 'Saved to drafts.';
      var box = document.querySelector('[data-ce-drafts]'), list = box && box.querySelector('.ce-dash__list');
      if (box && !list) { box.innerHTML = '<ul class="ce-dash__list"></ul>'; list = box.querySelector('.ce-dash__list'); }
      if (list) {
        var li = document.createElement('li'); li.className = 'is-new';
        li.innerHTML = '<a href="' + esc(r.data.url) + '"><span class="ce-dash__lt">' + esc(r.data.title) + '</span><span class="ce-dash__lm">Post · just now</span></a>';
        list.insertBefore(li, list.firstChild);
        while (list.children.length > 5) { list.removeChild(list.lastChild); }
      }
      setTimeout(function () { msg.textContent = ''; }, 3000);
    }, function () { btn.disabled = false; msg.textContent = 'Could not save the draft.'; });
  });
  form.addEventListener('keydown', function (e) { if ((e.metaKey || e.ctrlKey) && e.key === 'Enter') { form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); } });
})();
