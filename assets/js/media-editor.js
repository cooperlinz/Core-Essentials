/* Media Studio image editor: crop, straighten, light and color, looks, resize, export. No dependencies.
   Loaded by the Studio library and, on demand, by the media picker (window.CE_MEDIA_EDITOR.open(id, { saved })). */
(function () {
  'use strict';
  var M = window.CE_MEDIA || window.CE_MEDIA_PICK;
  if (!M || window.CE_MEDIA_EDITOR) { return; }
  var I = M.icons || {};
  function ico(n) { return I[n] ? '<svg class="ce-i" viewBox="0 0 24 24" aria-hidden="true">' + I[n] + '</svg>' : ''; }
  function $(s, c) { return (c || document).querySelector(s); }
  function $$(s, c) { return Array.prototype.slice.call((c || document).querySelectorAll(s)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function size(b) { if (!b) { return ''; } var u = ['B', 'KB', 'MB', 'GB'], i = 0; while (b >= 1024 && i < 3) { b /= 1024; i++; } return (i ? b.toFixed(b < 10 ? 1 : 0) : b) + ' ' + u[i]; }
  function toast(m) {
    if (window.CE_toast) { return window.CE_toast(m); }
    var t = document.createElement('div'); t.className = 'ce-toast'; t.setAttribute('role', 'status'); t.textContent = m; document.body.appendChild(t);
    setTimeout(function () { t.remove(); }, 2600);
  }
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* REST address for a path like "media?per_page=60". Sites without pretty permalinks use ?rest_route=, so a second "?" must become "&". */
  function rurl(path) {
    var base = M.rest, q = '', i = path.indexOf('?');
    if (i > -1) { q = path.slice(i + 1); path = path.slice(0, i); }
    var u = base + path;
    return q ? u + (u.indexOf('?') > -1 ? '&' : '?') + q : u;
  }
  function api(path, opt) {
    opt = opt || {};
    opt.credentials = 'same-origin';
    opt.headers = Object.assign({ 'X-WP-Nonce': M.restNonce }, opt.headers || {});
    return fetch(rurl(path), opt).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!r.ok) { throw new Error((j && j.message) || 'The request failed.'); }
        return { data: j, total: +r.headers.get('X-WP-Total') || 0, pages: +r.headers.get('X-WP-TotalPages') || 1 };
      });
    });
  }
  function ajax(data) {
    var f = data instanceof FormData ? data : Object.keys(data).reduce(function (fd, k) { fd.append(k, data[k]); return fd; }, new FormData());
    return fetch(M.ajax, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || 'Something went wrong.'); }
      return j.data;
    });
  }

  function fetchItem(id) { return api('media/' + id + '?context=edit').then(function (r) { return r.data; }); }
  function name(it) { return (it.title && (it.title.raw != null ? it.title.raw : it.title.rendered)) || file(it); }
  function file(it) { return decodeURIComponent((it.source_url || '').split('/').pop().split('?')[0]); }
  function isImg(it) { return /^image\/(jpeg|png|webp|gif)$/.test(it.mime_type || ''); }

  /* =========================================================== EDITOR */
  var SLIDERS = [
    ['Light', [['exposure', 'Exposure'], ['brightness', 'Brightness'], ['contrast', 'Contrast'], ['highlights', 'Highlights'], ['shadows', 'Shadows']]],
    ['Color', [['saturation', 'Saturation'], ['vibrance', 'Vibrance'], ['warmth', 'Warmth'], ['tint', 'Tint']]],
    ['Effects', [['fade', 'Fade', 0], ['vignette', 'Vignette', 0], ['grain', 'Grain', 0], ['sharpen', 'Sharpen', 0]]]
  ];
  var KEYS = ['exposure', 'brightness', 'contrast', 'highlights', 'shadows', 'saturation', 'vibrance', 'warmth', 'tint', 'fade', 'vignette', 'grain', 'sharpen'];
  var LOOKS = {
    none: ['Original', {}],
    vivid: ['Vivid', { saturation: 30, vibrance: 25, contrast: 14 }],
    pop: ['Pop', { saturation: 45, contrast: 22, brightness: 4, highlights: -10 }],
    warm: ['Warm', { warmth: 32, saturation: 8, exposure: 4 }],
    cool: ['Cool', { warmth: -30, tint: -4, contrast: 6 }],
    film: ['Film', { fade: 24, contrast: 10, warmth: 10, grain: 18, saturation: -8 }],
    vintage: ['Vintage', { warmth: 26, fade: 38, saturation: -24, vignette: 34, grain: 14, contrast: -6 }],
    dramatic: ['Dramatic', { contrast: 42, shadows: -18, highlights: -24, saturation: -12, vignette: 30 }],
    fade: ['Matte', { fade: 50, contrast: -14, saturation: -14 }],
    mono: ['Mono', { saturation: -100, contrast: 12 }],
    noir: ['Noir', { saturation: -100, contrast: 48, exposure: -8, vignette: 44, grain: 10 }],
    silver: ['Silver', { saturation: -100, fade: 30, brightness: 8, contrast: -6 }]
  };
  var RATIOS = [['free', 'Free'], ['orig', 'Original'], [1, 'Square'], [4 / 5, '4:5'], [3 / 2, '3:2'], [4 / 3, '4:3'], [16 / 9, '16:9'], [9 / 16, '9:16']];

  /* range fill: from the zero point for -/+ sliders, from the left for 0..max sliders */
  function fill(r) {
    var mn = +r.min, mx = +r.max, v = +r.value, p = (v - mn) / (mx - mn) * 100, z = mn < 0 ? (-mn) / (mx - mn) * 100 : 0;
    r.style.setProperty('--a', Math.min(p, z) + '%'); r.style.setProperty('--b', Math.max(p, z) + '%');
    r.classList.toggle('is-bi', mn < 0);
  }
  function blank() { var a = {}; KEYS.forEach(function (k) { a[k] = 0; }); return a; }

  /* ---- pixel pipeline ---- */
  function params(st) {
    var a = blank(), l = LOOKS[st.look] ? LOOKS[st.look][1] : {}, amt = st.lookAmt / 100;
    KEYS.forEach(function (k) { a[k] = (st.adj[k] || 0) + (l[k] || 0) * amt; });
    return a;
  }
  function neutral(a) { return KEYS.every(function (k) { return !a[k]; }); }
  function process(ctx, w, h, a) {
    if (neutral(a)) { return; }
    var img = ctx.getImageData(0, 0, w, h), d = img.data, n = d.length;
    var L = new Float32Array(256), ex = Math.pow(2, a.exposure / 100 * 1.4), c = a.contrast * 1.27, cf = (259 * (c + 255)) / (255 * (259 - c)), fd = a.fade / 100;
    for (var i = 0; i < 256; i++) {
      var v = i * ex + a.brightness * 0.9;
      v = cf * (v - 128) + 128;
      v = v * (1 - fd * 0.24) + 255 * fd * 0.13;
      L[i] = v;
    }
    var sat = 1 + a.saturation / 100, vib = a.vibrance / 100, wr = a.warmth * 0.32, ti = a.tint * 0.28, hl = a.highlights / 100, sh = a.shadows / 100;
    var vg = a.vignette / 100, gr = a.grain / 100 * 38, cx = w / 2, cy = h / 2, md = cx * cx + cy * cy;
    var needPix = sat !== 1 || vib || wr || ti || hl || sh, x = 0, y = 0;
    for (var p = 0; p < n; p += 4) {
      var r = L[d[p]], g = L[d[p + 1] ], b = L[d[p + 2]];
      if (needPix) {
        if (hl || sh) {
          var lum = (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255; lum = lum < 0 ? 0 : lum > 1 ? 1 : lum;
          var dl = sh * 70 * (1 - lum) * (1 - lum) + hl * 70 * lum * lum; r += dl; g += dl; b += dl;
        }
        if (sat !== 1 || vib) {
          var mx = Math.max(r, g, b), mn = Math.min(r, g, b), s0 = mx > 0 ? (mx - mn) / Math.max(mx, 1) : 0;
          var f = sat * (1 + vib * (1 - s0) * 1.1), gy = 0.2126 * r + 0.7152 * g + 0.0722 * b;
          r = gy + (r - gy) * f; g = gy + (g - gy) * f; b = gy + (b - gy) * f;
        }
        r += wr; b -= wr; g -= ti; r += ti * 0.25; b += ti * 0.25;
      }
      if (vg) {
        var dx = x - cx, dy = y - cy, t = (dx * dx + dy * dy) / md;
        if (t > 0.2) { var k = 1 - vg * 0.85 * Math.pow((t - 0.2) / 0.8, 1.4); r *= k; g *= k; b *= k; }
      }
      if (gr) { var no = (Math.random() - 0.5) * gr; r += no; g += no; b += no; }
      d[p] = r; d[p + 1] = g; d[p + 2] = b;
      if (++x === w) { x = 0; y++; }
    }
    if (a.sharpen > 0) { sharpen(d, w, h, a.sharpen / 100 * 0.7); }
    ctx.putImageData(img, 0, 0);
  }
  function sharpen(d, w, h, k) {
    var src = new Uint8ClampedArray(d), row = w * 4;
    for (var y = 1; y < h - 1; y++) {
      for (var x = 1; x < w - 1; x++) {
        var p = (y * w + x) * 4;
        for (var c = 0; c < 3; c++) {
          var q = p + c;
          d[q] = src[q] * (1 + 4 * k) - k * (src[q - 4] + src[q + 4] + src[q - row] + src[q + row]);
        }
      }
    }
  }

  /* geometry: draw the oriented, straightened source so that crop rect fills (tw x th) */
  function frame(st, W, H) { return st.rot % 180 ? { w: H, h: W } : { w: W, h: H }; }
  function cover(st, F) {
    var a = Math.abs(st.angle) * Math.PI / 180, c = Math.cos(a), s = Math.sin(a);
    return Math.max((F.w * c + F.h * s) / F.w, (F.w * s + F.h * c) / F.h);
  }
  function draw(ctx, src, st, crop, tw, th) {
    var W = src.naturalWidth || src.width, H = src.naturalHeight || src.height, F = frame(st, W, H), cw = crop.w * F.w, k = tw / cw;
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0); ctx.clearRect(0, 0, tw, th);
    ctx.imageSmoothingEnabled = true; ctx.imageSmoothingQuality = 'high';
    ctx.scale(k, k); ctx.translate(-crop.x * F.w, -crop.y * F.h);
    ctx.translate(F.w / 2, F.h / 2); ctx.scale(st.flipH ? -1 : 1, st.flipV ? -1 : 1);
    ctx.rotate((st.rot + st.angle) * Math.PI / 180);
    var z = cover(st, F); ctx.scale(z, z);
    ctx.drawImage(src, -W / 2, -H / 2, W, H);
    ctx.restore();
  }

  function initial(src) { return { rot: 0, angle: 0, flipH: false, flipV: false, crop: { x: 0, y: 0, w: 1, h: 1 }, ratio: 'free', adj: blank(), look: 'none', lookAmt: 100, outW: 0, fmt: 'auto', q: M.quality }; }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }

  var ED = null, OPT = {};
  function edit(id, opt) {
    if (!M.editor || ED) { return; }
    OPT = opt || {};
    var it = OPT.item;
    (it ? Promise.resolve(it) : fetchItem(id)).then(function (item) { if (!isImg(item)) { toast('Only images can be edited.'); return; } open(item); }, function (e) { toast(e.message); });
  }
  window.CE_MEDIA_EDITOR = { open: edit };

  function open(it) {
    var el = document.createElement('div');
    el.className = 'mse'; el.setAttribute('role', 'dialog'); el.setAttribute('aria-modal', 'true'); el.setAttribute('aria-label', 'Edit image');
    var sliders = SLIDERS.map(function (g) {
      return '<div class="mse-group"><h4>' + g[0] + '</h4>' + g[1].map(function (s) {
        var min = s[2] === 0 ? 0 : -100;
        return '<label class="mse-sl"><span>' + s[1] + '<output data-o="' + s[0] + '">0</output></span><input type="range" min="' + min + '" max="100" value="0" data-adj="' + s[0] + '"></label>';
      }).join('') + '</div>';
    }).join('');
    el.innerHTML =
      '<header class="mse-top">' +
        '<button type="button" class="mse-b" data-a="close">' + ico('arrow-left') + '<span>Done</span></button>' +
        '<div class="mse-title"><strong>' + esc(name(it)) + '</strong><span class="mse-dims"></span></div>' +
        '<div class="mse-hist"><button type="button" class="mse-ib" data-a="undo" title="Undo (Ctrl+Z)" aria-label="Undo">' + ico('undo-2') + '</button><button type="button" class="mse-ib" data-a="redo" title="Redo (Ctrl+Shift+Z)" aria-label="Redo">' + ico('redo-2') + '</button><button type="button" class="mse-ib" data-a="compare" title="Hold to compare with the original" aria-label="Compare">' + ico('columns-2') + '</button><button type="button" class="mse-ib" data-a="reset" title="Revert all edits" aria-label="Revert all">' + ico('history') + '</button></div>' +
        '<div class="mse-save"><div class="mse-seg" role="radiogroup" aria-label="Save as"><button type="button" data-mode="copy">New image</button><button type="button" data-mode="replace">Replace</button></div><button type="button" class="mse-primary" data-a="save">Save</button></div>' +
      '</header>' +
      '<div class="mse-body">' +
        '<div class="mse-stage"><div class="mse-canvas"><canvas></canvas><div class="mse-crop" hidden><i class="g"></i><b data-h="nw"></b><b data-h="n"></b><b data-h="ne"></b><b data-h="e"></b><b data-h="se"></b><b data-h="s"></b><b data-h="sw"></b><b data-h="w"></b></div></div><div class="mse-badge" hidden>Original</div><div class="mse-load">' + ico('loader-circle') + '</div></div>' +
        '<aside class="mse-panel">' +
          '<nav class="mse-tabs" role="tablist"><button type="button" data-t="adjust" class="is-active">' + ico('sliders-horizontal') + 'Adjust</button><button type="button" data-t="looks">' + ico('wand-sparkles') + 'Looks</button><button type="button" data-t="crop">' + ico('crop') + 'Crop</button><button type="button" data-t="export">' + ico('scaling') + 'Export</button></nav>' +
          '<div class="mse-pane is-active" data-p="adjust">' + sliders + '<button type="button" class="mse-link" data-a="resetadj">Reset adjustments</button></div>' +
          '<div class="mse-pane" data-p="looks"><div class="mse-looks"></div><label class="mse-sl"><span>Strength<output data-o="lookAmt">100</output></span><input type="range" min="0" max="100" value="100" data-look-amt></label></div>' +
          '<div class="mse-pane" data-p="crop">' +
            '<div class="mse-group"><h4>Aspect ratio</h4><div class="mse-chips">' + RATIOS.map(function (r) { return '<button type="button" data-ratio="' + r[0] + '">' + r[1] + '</button>'; }).join('') + '</div></div>' +
            '<div class="mse-group"><h4>Rotate and flip</h4><div class="mse-row"><button type="button" class="mse-tb" data-a="rotl" title="Rotate left">' + ico('rotate-ccw') + '</button><button type="button" class="mse-tb" data-a="rotr" title="Rotate right">' + ico('rotate-cw') + '</button><button type="button" class="mse-tb" data-a="fliph" title="Flip horizontally">' + ico('flip-horizontal-2') + '</button><button type="button" class="mse-tb" data-a="flipv" title="Flip vertically">' + ico('flip-vertical-2') + '</button></div></div>' +
            '<div class="mse-group"><label class="mse-sl"><span>Straighten<output data-o="angle">0°</output></span><input type="range" min="-45" max="45" step="0.5" value="0" data-angle></label></div>' +
            '<button type="button" class="mse-link" data-a="resetcrop">Reset crop and rotation</button>' +
          '</div>' +
          '<div class="mse-pane" data-p="export">' +
            '<div class="mse-group"><h4>Size</h4><div class="mse-size"><label><span>Width</span><input type="number" min="16" data-out="w"></label><span class="mse-x">×</span><label><span>Height</span><input type="number" min="16" data-out="h"></label></div><p class="mse-note" data-note></p></div>' +
            '<div class="mse-group"><h4>Format</h4><div class="mse-chips" data-fmts><button type="button" data-fmt="auto">Same as original</button><button type="button" data-fmt="image/jpeg">JPEG</button><button type="button" data-fmt="image/webp">WebP</button><button type="button" data-fmt="image/png">PNG</button></div></div>' +
            '<div class="mse-group" data-qbox><label class="mse-sl"><span>Quality<output data-o="q"></output></span><input type="range" min="40" max="100" data-q></label></div>' +
            '<div class="mse-group"><button type="button" class="mse-b mse-b--wide" data-a="download">' + ico('download') + '<span>Download a copy</span></button><p class="mse-note">Saves to your computer without touching the library.</p></div>' +
          '</div>' +
        '</aside>' +
      '</div>';
    document.body.appendChild(el);
    document.documentElement.classList.add('mse-open');
    requestAnimationFrame(function () { el.classList.add('is-in'); });

    var cv = $('canvas', el), ctx = cv.getContext('2d', { willReadFrequently: true }), stage = $('.mse-stage', el), holder = $('.mse-canvas', el), cropEl = $('.mse-crop', el);
    var src = new Image(), st = initial(), hist = [], fut = [], tab = 'adjust', base = null, dirty = false, mode = M.saveMode === 'replace' ? 'replace' : 'copy', busy = false, url = null;
    var origMime = /^image\/(jpeg|png|webp)$/.test(it.mime_type) ? it.mime_type : 'image/png';
    ED = { el: el };

    function setMode(m) { mode = m; $$('[data-mode]', el).forEach(function (b) { b.classList.toggle('is-on', b.dataset.mode === m); b.setAttribute('aria-checked', b.dataset.mode === m); }); }
    setMode(mode);

    function load() {
      var u = M.ajax + '?action=ce_media_file&id=' + it.id + '&nonce=' + encodeURIComponent(M.nonce);
      return fetch(u, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) { throw 0; } return r.blob(); }).then(function (b) {
        url = URL.createObjectURL(b); return new Promise(function (ok, no) { src.onload = ok; src.onerror = no; src.src = url; });
      }).catch(function () { return new Promise(function (ok, no) { src.crossOrigin = 'anonymous'; src.onload = ok; src.onerror = no; src.src = it.source_url; }); });
    }
    load().then(function () { $('.mse-load', el).remove(); el.classList.add('is-ready'); fit(); paintUI(); }, function () { toast('Could not open this image.'); close(true); });

    /* ---- render ---- */
    function F() { return frame(st, src.naturalWidth, src.naturalHeight); }
    function viewCrop() { return tab === 'crop' ? { x: 0, y: 0, w: 1, h: 1 } : st.crop; }
    function fit() {
      if (!src.naturalWidth) { return; }
      var f = F(), c = viewCrop(), cw = c.w * f.w, ch = c.h * f.h;
      var sw = stage.clientWidth - 64, sh = stage.clientHeight - 64, k = Math.min(sw / cw, sh / ch, 1);
      var dpr = Math.min(window.devicePixelRatio || 1, 2), w = Math.max(1, Math.round(cw * k)), h = Math.max(1, Math.round(ch * k));
      holder.style.width = w + 'px'; holder.style.height = h + 'px';
      var pw = Math.min(Math.round(w * dpr), Math.round(cw)), ph = Math.max(1, Math.round(pw * ch / cw));
      cv.width = pw; cv.height = ph;
      draw(ctx, src, st, c, pw, ph);
      base = ctx.getImageData(0, 0, pw, ph);
      paint();
      if (tab === 'crop') { placeCrop(); }
      $('.mse-dims', el).textContent = Math.round(st.crop.w * f.w) + ' × ' + Math.round(st.crop.h * f.h);
    }
    var raf = 0;
    function paint() { cancelAnimationFrame(raf); raf = requestAnimationFrame(function () { if (!base) { return; } ctx.putImageData(base, 0, 0); process(ctx, cv.width, cv.height, params(st)); }); }
    function before(on) {
      $('.mse-badge', el).hidden = !on;
      if (!on) { return paint(); }
      var W = src.naturalWidth, H = src.naturalHeight, k = Math.min(cv.width / W, cv.height / H), w = W * k, h = H * k;
      ctx.save(); ctx.setTransform(1, 0, 0, 1, 0, 0); ctx.fillStyle = '#161618'; ctx.fillRect(0, 0, cv.width, cv.height);
      ctx.imageSmoothingQuality = 'high'; ctx.drawImage(src, (cv.width - w) / 2, (cv.height - h) / 2, w, h); ctx.restore();
    }
    var ro = window.ResizeObserver ? new ResizeObserver(function () { fit(); }) : null; if (ro) { ro.observe(stage); } else { addEventListener('resize', fit); }

    /* ---- history ---- */
    function snap() { return clone(st); }
    function commit() { hist.push(lastSnap); if (hist.length > 60) { hist.shift(); } fut = []; lastSnap = snap(); dirty = true; paintUI(); }
    var lastSnap = snap();
    function undo() { if (!hist.length) { return; } fut.push(snap()); st = hist.pop(); lastSnap = snap(); dirty = true; fit(); paintUI(); }
    function redo() { if (!fut.length) { return; } hist.push(snap()); st = fut.pop(); lastSnap = snap(); fit(); paintUI(); }

    /* ---- UI state ---- */
    function outSize() {
      var f = F(), cw = Math.round(st.crop.w * f.w), ch = Math.round(st.crop.h * f.h), w = st.outW && st.outW < cw ? st.outW : cw;
      return { w: w, h: Math.max(1, Math.round(w * ch / cw)), cw: cw, ch: ch };
    }
    function fmt() { return st.fmt === 'auto' ? origMime : st.fmt; }
    function paintUI() {
      $$('[data-adj]', el).forEach(function (r) { r.value = st.adj[r.dataset.adj] || 0; $('[data-o="' + r.dataset.adj + '"]', el).textContent = Math.round(r.value); fill(r); });
      $$('[data-look]', el).forEach(function (b) { b.classList.toggle('is-on', b.dataset.look === st.look); });
      var la = $('[data-look-amt]', el); la.value = st.lookAmt; $('[data-o=lookAmt]', el).textContent = st.lookAmt; la.closest('.mse-sl').hidden = st.look === 'none';
      fill(la);
      $$('[data-ratio]', el).forEach(function (b) { b.classList.toggle('is-on', String(st.ratio) === b.dataset.ratio); });
      var an = $('[data-angle]', el); an.value = st.angle; $('[data-o=angle]', el).textContent = st.angle + '°'; fill(an);
      if (src.naturalWidth) { var o = outSize(); $('[data-out=w]', el).value = o.w; $('[data-out=h]', el).value = o.h; $('[data-out=w]', el).max = o.cw; $('[data-note]', el).textContent = o.w < o.cw ? 'Scaled down from ' + o.cw + ' × ' + o.ch + '.' : 'Full size. Images can only be made smaller.'; }
      $$('[data-fmt]', el).forEach(function (b) { b.classList.toggle('is-on', b.dataset.fmt === st.fmt); });
      var q = $('[data-q]', el); q.value = st.q; $('[data-o=q]', el).textContent = st.q; fill(q); $('[data-qbox]', el).hidden = fmt() === 'image/png';
      $('[data-a=undo]', el).disabled = !hist.length; $('[data-a=redo]', el).disabled = !fut.length;
    }

    /* looks thumbnails */
    function looks() {
      var box = $('.mse-looks', el), f = F(), c = st.crop, cw = c.w * f.w, ch = c.h * f.h, tw = 132, th = Math.max(1, Math.round(tw * Math.min(ch / cw, 1.25)));
      var tmp = document.createElement('canvas'); tmp.width = tw; tmp.height = th; var tctx = tmp.getContext('2d', { willReadFrequently: true });
      var adj = clone(st.adj);
      box.innerHTML = '';
      Object.keys(LOOKS).forEach(function (k) {
        draw(tctx, src, st, c, tw, Math.round(tw * ch / cw));
        var s2 = { adj: adj, look: k, lookAmt: 100 }; process(tctx, tw, th, params(s2));
        var b = document.createElement('button'); b.type = 'button'; b.dataset.look = k; b.className = k === st.look ? 'is-on' : '';
        var im = document.createElement('img'); im.alt = ''; im.src = tmp.toDataURL('image/jpeg', 0.8);
        b.appendChild(im); b.insertAdjacentHTML('beforeend', '<span>' + LOOKS[k][0] + '</span>'); box.appendChild(b);
      });
    }

    /* ---- crop box ---- */
    function ratioVal() { if (st.ratio === 'free') { return 0; } var f = F(); return st.ratio === 'orig' ? f.w / f.h : +st.ratio; }
    function placeCrop() {
      cropEl.hidden = false; var c = st.crop;
      cropEl.style.left = c.x * 100 + '%'; cropEl.style.top = c.y * 100 + '%'; cropEl.style.width = c.w * 100 + '%'; cropEl.style.height = c.h * 100 + '%';
    }
    function applyRatio() {
      var r = ratioVal(); if (!r) { return; }
      var f = F(), c = st.crop, cx = c.x + c.w / 2, cy = c.y + c.h / 2, rn = r * f.h / f.w; // width/height in normalised units
      var w = c.w, h = w / rn; if (h > c.h) { h = c.h; w = h * rn; }
      if (w > 1) { w = 1; h = w / rn; } if (h > 1) { h = 1; w = h * rn; }
      st.crop = clampC({ x: cx - w / 2, y: cy - h / 2, w: w, h: h });
    }
    function clampC(c) { c.w = Math.min(1, c.w); c.h = Math.min(1, c.h); c.x = Math.min(Math.max(0, c.x), 1 - c.w); c.y = Math.min(Math.max(0, c.y), 1 - c.h); return c; }
    var drag = null;
    cropEl.addEventListener('pointerdown', function (e) {
      e.preventDefault(); cropEl.setPointerCapture(e.pointerId);
      drag = { h: e.target.dataset.h || 'move', sx: e.clientX, sy: e.clientY, c: clone(st.crop), W: holder.clientWidth, H: holder.clientHeight };
      el.classList.add('is-cropping');
    });
    cropEl.addEventListener('pointermove', function (e) {
      if (!drag) { return; }
      var dx = (e.clientX - drag.sx) / drag.W, dy = (e.clientY - drag.sy) / drag.H, c = clone(drag.c), h = drag.h, min = 0.04, r = ratioVal(), f = F(), rn = r ? r * f.h / f.w : 0;
      if (h === 'move') { c.x += dx; c.y += dy; st.crop = clampC(c); placeCrop(); return; }
      var L = c.x, T = c.y, R = c.x + c.w, B = c.y + c.h;
      if (/w/.test(h)) { L = Math.min(Math.max(0, L + dx), R - min); }
      if (/e/.test(h)) { R = Math.max(Math.min(1, R + dx), L + min); }
      if (/n/.test(h)) { T = Math.min(Math.max(0, T + dy), B - min); }
      if (/s/.test(h)) { B = Math.max(Math.min(1, B + dy), T + min); }
      var w = R - L, hh = B - T;
      if (rn) {
        if (h === 'n' || h === 's') { w = hh * rn; } else if (h === 'e' || h === 'w') { hh = w / rn; } else { if (w / hh > rn) { w = hh * rn; } else { hh = w / rn; } }
        if (w > 1) { w = 1; hh = w / rn; } if (hh > 1) { hh = 1; w = hh * rn; }
        if (/w/.test(h)) { L = R - w; } else if (h === 'n' || h === 's') { L = drag.c.x + drag.c.w / 2 - w / 2; }
        if (/n/.test(h)) { T = B - hh; } else if (h === 'e' || h === 'w') { T = drag.c.y + drag.c.h / 2 - hh / 2; }
      }
      st.crop = clampC({ x: L, y: T, w: w, h: hh }); placeCrop();
    });
    function endDrag() { if (!drag) { return; } drag = null; el.classList.remove('is-cropping'); commit(); var f = F(); $('.mse-dims', el).textContent = Math.round(st.crop.w * f.w) + ' × ' + Math.round(st.crop.h * f.h); }
    cropEl.addEventListener('pointerup', endDrag); cropEl.addEventListener('pointercancel', endDrag);

    /* ---- tabs ---- */
    function setTab(t) {
      var wasCrop = tab === 'crop'; tab = t;
      $$('[data-t]', el).forEach(function (b) { b.classList.toggle('is-active', b.dataset.t === t); });
      $$('[data-p]', el).forEach(function (p) { p.classList.toggle('is-active', p.dataset.p === t); });
      cropEl.hidden = t !== 'crop'; el.classList.toggle('is-crop', t === 'crop');
      if (t === 'crop' || wasCrop) { fit(); }
      if (t === 'looks') { looks(); }
      paintUI();
    }

    /* ---- events ---- */
    el.addEventListener('input', function (e) {
      var t = e.target;
      if (t.dataset.adj) { st.adj[t.dataset.adj] = +t.value; paint(); paintUI(); }
      if (t.hasAttribute('data-look-amt')) { st.lookAmt = +t.value; paint(); paintUI(); }
      if (t.hasAttribute('data-angle')) { st.angle = +t.value; fit(); paintUI(); }
      if (t.hasAttribute('data-q')) { st.q = +t.value; paintUI(); }
      if (t.dataset.out) {
        var o = outSize(), v = +t.value || 0;
        st.outW = t.dataset.out === 'w' ? v : Math.round(v * o.cw / o.ch);
        var other = $('[data-out=' + (t.dataset.out === 'w' ? 'h' : 'w') + ']', el), w = Math.min(st.outW || o.cw, o.cw);
        other.value = t.dataset.out === 'w' ? Math.round(w * o.ch / o.cw) : w;
      }
    });
    el.addEventListener('change', function (e) { var t = e.target; if (t.dataset.adj || t.hasAttribute('data-look-amt') || t.hasAttribute('data-angle') || t.hasAttribute('data-q')) { commit(); } if (t.dataset.out) { commit(); } });
    el.addEventListener('dblclick', function (e) { var r = e.target.closest('[data-adj]'); if (r) { st.adj[r.dataset.adj] = 0; paint(); commit(); } var a = e.target.closest('[data-angle]'); if (a) { st.angle = 0; fit(); commit(); } });
    el.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b || b.disabled) { return; }
      if (b.dataset.t) { return setTab(b.dataset.t); }
      if (b.dataset.mode) { return setMode(b.dataset.mode); }
      if (b.dataset.look) { st.look = b.dataset.look; paint(); commit(); return; }
      if (b.dataset.ratio) { st.ratio = b.dataset.ratio === 'free' || b.dataset.ratio === 'orig' ? b.dataset.ratio : +b.dataset.ratio; applyRatio(); placeCrop(); commit(); return; }
      if (b.dataset.fmt) { st.fmt = b.dataset.fmt; commit(); return; }
      var a = b.dataset.a;
      if (a === 'close') { close(false); }
      if (a === 'undo') { undo(); }
      if (a === 'redo') { redo(); }
      if (a === 'reset') { if (dirty && !window.confirm('Revert every edit?')) { return; } st = initial(); fit(); commit(); if (tab === 'looks') { looks(); } }
      if (a === 'resetadj') { st.adj = blank(); paint(); commit(); }
      if (a === 'resetcrop') { st.rot = 0; st.angle = 0; st.flipH = st.flipV = false; st.crop = { x: 0, y: 0, w: 1, h: 1 }; st.outW = 0; fit(); commit(); }
      if (a === 'rotl' || a === 'rotr') { st.rot = (st.rot + (a === 'rotr' ? 90 : 270)) % 360; st.crop = { x: 0, y: 0, w: 1, h: 1 }; st.outW = 0; applyRatio(); spin(a === 'rotr' ? 1 : -1); commit(); }
      if (a === 'fliph') { st.flipH = !st.flipH; st.crop.x = 1 - st.crop.x - st.crop.w; fit(); commit(); }
      if (a === 'flipv') { st.flipV = !st.flipV; st.crop.y = 1 - st.crop.y - st.crop.h; fit(); commit(); }
      if (a === 'save') { save(); }
      if (a === 'download') { download(); }
    });
    function spin(dir) {
      if (reduce) { return fit(); }
      holder.style.transition = 'transform .28s cubic-bezier(.3,.7,.3,1), opacity .28s'; holder.style.transform = 'rotate(' + (dir * 90) + 'deg) scale(.86)'; holder.style.opacity = '.4';
      setTimeout(function () { holder.style.transition = 'none'; holder.style.transform = ''; holder.style.opacity = ''; fit(); void holder.offsetWidth; holder.style.transition = ''; }, 280);
    }
    var cmp = $('[data-a=compare]', el);
    cmp.addEventListener('pointerdown', function () { before(true); });
    ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (n) { cmp.addEventListener(n, function () { if (!$('.mse-badge', el).hidden) { before(false); } }); });
    function key(e) {
      if (busy) { return; }
      var mod = e.metaKey || e.ctrlKey, typing = /INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName) && document.activeElement.type !== 'range';
      if (e.key === 'Escape') { e.preventDefault(); close(false); }
      if (mod && e.key.toLowerCase() === 'z' && !typing) { e.preventDefault(); if (e.shiftKey) { redo(); } else { undo(); } }
      if (mod && e.key.toLowerCase() === 'y' && !typing) { e.preventDefault(); redo(); }
      if (mod && e.key.toLowerCase() === 's') { e.preventDefault(); save(); }
      if (e.key === '\\' && !typing && !e.repeat) { before(true); }
    }
    function keyup(e) { if (e.key === '\\') { before(false); } }
    document.addEventListener('keydown', key); document.addEventListener('keyup', keyup);

    /* ---- output ---- */
    function render() {
      var o = outSize(), c = document.createElement('canvas'), x;
      var MAX = 50e6; if (o.w * o.h > MAX) { var s = Math.sqrt(MAX / (o.w * o.h)); o.w = Math.floor(o.w * s); o.h = Math.floor(o.h * s); }
      c.width = o.w; c.height = o.h; x = c.getContext('2d', { willReadFrequently: true });
      var type = fmt();
      draw(x, src, st, st.crop, o.w, o.h);
      if (type === 'image/jpeg') { x.globalCompositeOperation = 'destination-over'; x.fillStyle = '#fff'; x.fillRect(0, 0, o.w, o.h); x.globalCompositeOperation = 'source-over'; }
      process(x, o.w, o.h, params(st));
      return new Promise(function (ok, no) { c.toBlob(function (b) { if (b) { ok(b); } else { no(new Error('Your browser could not create the image.')); } }, type, st.q / 100); });
    }
    function extFor(t) { return { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' }[t] || 'png'; }
    function working(on, label) { busy = on; el.classList.toggle('is-busy', on); var b = $('[data-a=save]', el); b.disabled = on; b.textContent = on ? (label || 'Saving…') : 'Save'; }
    function download() {
      working(true, 'Preparing…');
      setTimeout(function () {
        render().then(function (b) {
          var a = document.createElement('a'); a.href = URL.createObjectURL(b); a.download = file(it).replace(/\.[^.]+$/, '') + '-edited.' + extFor(b.type);
          document.body.appendChild(a); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 2000);
        }).catch(function (e) { toast(e.message); }).then(function () { working(false); });
      }, 30);
    }
    function save() {
      if (busy) { return; }
      if (mode === 'replace' && !window.confirm('Replace this image everywhere it is used? You can restore the original later from the details panel.')) { return; }
      working(true);
      setTimeout(function () {
        render().then(function (b) {
          var fd = new FormData(); fd.append('action', 'ce_media_save'); fd.append('nonce', M.nonce); fd.append('id', it.id); fd.append('mode', mode);
          fd.append('image', b, file(it).replace(/\.[^.]+$/, '') + '.' + extFor(b.type));
          return ajax(fd);
        }).then(function (d) {
          return fetchItem(d.id).then(function (n) {
            n._v = Date.now();
            toast(d.mode === 'copy' ? 'Saved as a new image' : 'Image replaced');
            dirty = false; close(true);
            if (OPT.saved) { OPT.saved(n, d.mode, it.id); }
          });
        }).catch(function (e) { toast(e.message); working(false); });
      }, 30);
    }
    function close(force) {
      if (!force && dirty && !window.confirm('Close without saving your edits?')) { return; }
      document.removeEventListener('keydown', key); document.removeEventListener('keyup', keyup);
      if (ro) { ro.disconnect(); }
      el.classList.remove('is-in'); el.classList.add('is-out');
      setTimeout(function () { el.remove(); document.documentElement.classList.remove('mse-open'); if (url) { URL.revokeObjectURL(url); } }, reduce ? 0 : 240);
      ED = null;
      if (M.edit) {
        M.edit = 0;
        try { var u = new URL(location.href); u.searchParams.delete('edit'); history.replaceState(null, '', u); } catch (er) { /* old browser */ }
        if (M.library === false) { location.href = M.classic; }
      }
    }
    paintUI();
  }
})();

