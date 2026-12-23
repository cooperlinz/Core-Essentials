/*
 * Form designer. A full-screen workspace like Marketing Essentials' email designer:
 * top bar (name, screen size, edit/preview, undo/redo, save), a field library you drag from or click,
 * the real form drawn in a frame with only the site's form styles, and an inspector on the right.
 * The data model and the save request are the same as the classic builder.
 */
jQuery(function ($) {
  'use strict';
  var A = window.CE_ADMIN || {};
  var D = JSON.parse(document.getElementById('ce-builder-data').textContent);
  var S = D.form, root = document.getElementById('ce-builder');
  var ICONS = window.CE_ICONS || {};
  var sel = null, panel = 'field', view = 'edit', device = 'desktop', dirty = false;
  var undo = [], redo = [], lastMerge = '', lastAt = 0, dragging = null, previewSent = false;

  var OPTION_TYPES = ['select', 'radio', 'checkbox'];
  var TYPES = { // short names, one line each; the toolbar and panel use the same names
    text: ['Text', 'type'], email: ['Email', 'mail'], textarea: ['Long text', 'pilcrow'], number: ['Number', 'hash'],
    tel: ['Phone', 'phone'], url: ['Website', 'link'], date: ['Date', 'calendar'], select: ['Dropdown', 'square-chevron-down'],
    radio: ['Pick one', 'circle-dot'], checkbox: ['Pick many', 'square-check'], consent: ['Consent', 'shield-check'], file: ['Upload', 'paperclip'],
    hidden: ['Hidden', 'eye-off'], heading: ['Heading', 'heading'], paragraph: ['Note', 'align-left']
  };
  var GROUPS = [['Answers', ['text', 'email', 'textarea', 'number', 'tel', 'url', 'date', 'file']], ['Choices', ['select', 'radio', 'checkbox', 'consent']], ['Layout', ['heading', 'paragraph', 'hidden']]];
  var DESC = { text: 'One line', textarea: 'Several lines', radio: 'Radio buttons', checkbox: 'Checkboxes', consent: 'A box to check', file: 'File upload', hidden: 'Sent, not shown', heading: 'Section title', paragraph: 'Text on the form' };
  var THEMES = [['inherit', 'My theme', '#ffffff', '#1f6bff', '#1e1e1e'], ['glass', 'Glass', 'rgba(255,255,255,.7)', '#1f6bff', '#1d1d1f'], ['light', 'Light', '#f6f8fc', '#1f6bff', '#14171f'], ['dark', 'Dark', '#0e1118', '#1f6bff', '#eef1f7'], ['blue', 'Midnight', '#05070d', '#4d8dff', '#ffffff']];

  function ico(n) { return ICONS[n] ? '<svg class="fd-i" viewBox="0 0 24 24" aria-hidden="true">' + ICONS[n] + '</svg>' : ''; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function uid() { return 'f' + Math.random().toString(36).slice(2, 8); }
  function slug(s) { return (s || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '') || 'field'; }
  function unique(base, skipId) {
    var n = base, i = 2, taken = function (x) { return S.fields.some(function (f) { return f.id !== skipId && f.name === x; }); };
    while (taken(n)) n = base + '_' + i++;
    return n;
  }
  function find(id) { return S.fields.filter(function (f) { return f.id === id; })[0]; }
  function getPath(p) { var o = S; p.split('.').forEach(function (k) { o = o ? o[k] : ''; }); return o; }
  function setPath(p, v) { var parts = p.split('.'), o = S; while (parts.length > 1) o = o[parts.shift()]; o[parts[0]] = v; }
  S.settings.after = S.settings.after || 'reset';

  /* ------------------------------------------------------------ history */
  var snap = JSON.stringify(S);
  function change(fn, opt) {
    opt = opt || {};
    var before = snap; fn();
    var after = JSON.stringify(S);
    if (after === before) return;
    var now = Date.now();
    if (!(opt.merge && opt.merge === lastMerge && now - lastAt < 1200)) { undo.push(before); if (undo.length > 100) undo.shift(); }
    lastMerge = opt.merge || ''; lastAt = now; redo = []; snap = after; dirty = true;
    histBtns(); saveDot();
    if (!opt.quiet) drawCanvas();
  }
  function travel(from, to) {
    if (!from.length) return;
    to.push(JSON.stringify(S)); S = JSON.parse(from.pop()); snap = JSON.stringify(S); dirty = true;
    if (sel && sel !== '@button' && !find(sel)) sel = null;
    histBtns(); saveDot(); drawCanvas(); drawPanel();
  }

  /* ----------------------------------------------------------- skeleton */
  var dev = [['desktop', 'Desktop', 'monitor'], ['tablet', 'Tablet', 'tablet'], ['mobile', 'Phone', 'smartphone']];
  root.innerHTML =
    '<div class="fd-top">' +
      '<a class="fd-ib fd-back" href="' + esc(D.list) + '" title="Back to forms" aria-label="Back to forms">' + ico('arrow-left') + '</a>' +
      '<div class="fd-name"><input class="fd-title" type="text" aria-label="Form name" placeholder="Name this form" maxlength="190" value="' + esc(D.title) + '"><span class="fd-sc"></span></div>' +
      '<div class="fd-mid"><div class="fd-seg" role="group" aria-label="Screen size">' + dev.map(function (d) { return '<button type="button" data-dev="' + d[0] + '" title="' + d[1] + '" aria-label="' + d[1] + '">' + ico(d[2]) + '</button>'; }).join('') + '</div>' +
      '<div class="fd-seg fd-seg--txt" role="group" aria-label="Mode"><button type="button" data-view="edit" aria-label="Edit">' + ico('pen-line') + '<span>Edit</span></button><button type="button" data-view="preview" aria-label="Preview">' + ico('eye') + '<span>Preview</span></button></div></div>' +
      '<div class="fd-act"><button type="button" class="fd-ib" id="fd-undo" title="Undo (Ctrl+Z)" aria-label="Undo">' + ico('undo-2') + '</button><button type="button" class="fd-ib" id="fd-redo" title="Redo (Ctrl+Shift+Z)" aria-label="Redo">' + ico('redo-2') + '</button>' +
      (D.entries ? '<a class="fd-btn fd-btn--ghost" href="' + esc(D.entries) + '" title="Entries">' + ico('layers') + '<span>Entries</span></a>' : '') +
      '<button type="button" class="fd-btn" id="fd-save" aria-label="Save">' + ico('save') + '<span>Save</span></button></div>' +
    '</div>' +
    '<div class="fd-body">' +
      '<aside class="fd-left" aria-label="Fields"><div class="fd-search">' + ico('search') + '<input type="search" placeholder="Find a field" aria-label="Find a field"></div><div class="fd-lib"></div>' +
        '</aside>' +
      '<div class="fd-stage" role="region" aria-label="Form canvas" tabindex="0"><div class="fd-device"><iframe class="fd-frame" title="Form preview"></iframe></div></div>' +
      '<aside class="fd-right" aria-label="Settings"><div class="fd-tabs" role="tablist">' +
        [['field', 'Field', 'sliders-horizontal', 'The selected field'], ['design', 'Design', 'palette', 'Theme, labels and button'], ['after', 'Submit', 'circle-check', 'What happens when someone sends it'], ['spam', 'Spam', 'shield', 'Spam protection'], ['emails', 'Email', 'send', 'Emails for each entry']].map(function (t) {
          return '<button type="button" role="tab" data-panel="' + t[0] + '" title="' + t[3] + '">' + ico(t[2]) + '<span>' + t[1] + '</span></button>';
        }).join('') +
      '</div><div class="fd-panel"></div></aside>' +
    '</div><div class="fd-toasts" aria-live="polite"></div>';
  var lib = root.querySelector('.fd-lib'), pnl = root.querySelector('.fd-panel'), frame = root.querySelector('.fd-frame');

  function libDraw(q) {
    q = (q || '').toLowerCase();
    var h = '';
    GROUPS.forEach(function (g) {
      var items = g[1].filter(function (k) { return !q || (TYPES[k][0] + ' ' + (DESC[k] || '') + ' ' + k).toLowerCase().indexOf(q) > -1; });
      if (!items.length) return;
      h += '<h3 aria-level="2">' + g[0] + '</h3><div class="fd-tiles">' + items.map(function (k) {
        return '<div role="button" tabindex="0" class="fd-tile" draggable="true" data-add="' + k + '" title="' + esc(TYPES[k][0] + (DESC[k] ? ' · ' + DESC[k] : '')) + '. Click to add, or drag into the form.">' + ico(TYPES[k][1]) + '<span>' + TYPES[k][0] + '</span></div>';
      }).join('') + '</div>';
    });
    lib.innerHTML = h || '<p class="fd-tip">No field matches.</p>';
  }
  libDraw();
  root.querySelector('.fd-search input').addEventListener('input', function () { libDraw(this.value); });

  function sc() {
    root.querySelector('.fd-sc').innerHTML = D.id ? '<button type="button" class="fd-chip" data-copy="[cooper_form id=&quot;' + D.id + '&quot;]" title="Copy the shortcode">[cooper_form id="' + D.id + '"]</button>' : '<span class="fd-muted">Save to get a shortcode</span>';
  }
  sc();
  function histBtns() { root.querySelector('#fd-undo').disabled = !undo.length; root.querySelector('#fd-redo').disabled = !redo.length; }
  function saveDot() { root.querySelector('#fd-save').classList.toggle('is-dirty', dirty); }

  function toast(text, action, fn) {
    var box = root.querySelector('.fd-toasts'), t = document.createElement('div');
    t.className = 'fd-toast'; t.innerHTML = '<span>' + esc(text) + '</span>' + (action ? '<button type="button">' + esc(action) + '</button>' : '');
    if (action) t.querySelector('button').onclick = function () { fn(); t.remove(); };
    box.appendChild(t); setTimeout(function () { t.classList.add('is-out'); setTimeout(function () { t.remove(); }, 300); }, action ? 6000 : 2600);
  }

  /* --------------------------------------------------- the form, as it looks */
  function optsOf(f) { return (f.options || '').split(/\r?\n/).map(function (x) { return x.trim(); }).filter(Boolean); }
  function fieldHTML(f) {
    var s = S.settings, id = 'cef_' + f.id, req = f.required ? ' required' : '', edit = view === 'edit';
    var ph = f.placeholder || '';
    if (!ph && s.label_pos === 'inside' && ['text', 'email', 'textarea', 'number', 'tel', 'url'].indexOf(f.type) > -1) ph = f.label + (f.required ? ' *' : '');
    var phA = ph ? ' placeholder="' + esc(ph) + '"' : '';
    var cls = 'ce-f__field ce-f__w-' + (f.width || 'full') + (edit ? ' fd-it' + (f.id === sel ? ' is-sel' : '') : '');
    var head = '<div class="' + cls + '" data-id="' + f.id + '" data-field="' + f.id + '" data-name="' + esc(f.name) + '" data-type="' + f.type + '"' + (f.cond && f.cond.field ? ' data-cond="' + esc(JSON.stringify(f.cond)) + '"' : '') + '>';
    var tools = edit ? toolsHTML(f) : '', badge = '';
    if (edit && f.cond && f.cond.field) badge = '<span class="fd-badge">' + ico('eye') + 'Shown only sometimes</span>';
    var lbl = '<label class="ce-f__label" for="' + id + '"><span class="fd-lbl">' + esc(f.label) + '</span>' + (f.required ? ' <span class="ce-f__req" aria-hidden="true">*</span>' : '') + '</label>';
    var body = '';
    switch (f.type) {
      case 'heading': return head + tools + badge + '<h3 class="ce-f__heading"><span class="fd-txt">' + esc(f.content) + '</span></h3></div>';
      case 'paragraph': return head + tools + badge + '<div class="ce-f__text"><span class="fd-txt">' + esc(f.content) + '</span></div></div>';
      case 'hidden': return edit ? head + tools + '<div class="fd-hidden">' + ico('eye-off') + '<span><strong>' + esc(f.label || 'Hidden value') + '</strong> · ' + esc(f['default'] || 'empty') + '</span><em>Visitors don’t see this</em></div></div>' : '';
      case 'textarea': body = '<textarea id="' + id + '" rows="5"' + phA + req + '>' + esc(f['default']) + '</textarea>'; break;
      case 'select': body = '<select id="' + id + '"' + req + '><option value="">' + esc(f.placeholder || 'Choose…') + '</option>' + optsOf(f).map(function (o) { return '<option' + (f['default'] === o ? ' selected' : '') + '>' + esc(o) + '</option>'; }).join('') + '</select>'; break;
      case 'radio': case 'checkbox':
        body = '<div class="ce-f__opts" role="group">' + optsOf(f).map(function (o) { return '<label class="ce-f__opt"><input type="' + f.type + '" name="' + f.id + '" value="' + esc(o) + '"> <span>' + esc(o) + '</span></label>'; }).join('') + '</div>'; break;
      case 'consent': lbl = ''; body = '<label class="ce-f__opt"><input type="checkbox"' + req + '> <span class="fd-lbl">' + consentHTML(f) + '</span>' + (f.required ? ' <span class="ce-f__req">*</span>' : '') + '</label>'; break;
      case 'file': body = '<input type="file" id="' + id + '">'; break;
      default: body = '<input type="' + (['email', 'number', 'tel', 'url', 'date'].indexOf(f.type) > -1 ? f.type : 'text') + '" id="' + id + '" value="' + esc(f['default']) + '"' + phA + req + '>';
    }
    return head + tools + badge + lbl + body + (f.help ? '<small class="ce-f__help">' + esc(f.help) + '</small>' : '') + '<span class="ce-f__err"></span></div>';
  }
  // the same as the live form: each link's words become a link where they first appear, or are added after the text
  function pageUrl(id) { var p = (D.pages || []).filter(function (x) { return x.id === +id; })[0]; return p ? p.url : ''; }
  function consentHTML(f) {
    var h = esc(f.label);
    (f.links || []).forEach(function (l) {
      var href = l.page ? pageUrl(l.page) : l.url, w = esc(l.text || '');
      if (!href || !w) return;
      var a = '<a href="' + esc(href) + '" target="_blank" rel="noopener">', i = h.toLowerCase().indexOf(w.toLowerCase());
      h = i < 0 ? h + ' (' + a + w + '</a>)' : h.slice(0, i) + a + h.slice(i, i + w.length) + '</a>' + h.slice(i + w.length);
    });
    return h;
  }
  function toolsHTML(f) {
    if (f.id !== sel) return '';
    var w = f.width || 'full', i = S.fields.indexOf(f);
    return '<div class="fd-tb" contenteditable="false"><span class="fd-tb__grip" draggable="true" title="Drag to move" data-grip="' + f.id + '">' + ico('grip-vertical') + '</span>' +
      '<span class="fd-tb__lbl">' + ico(TYPES[f.type][1]) + esc(TYPES[f.type][0]) + '</span>' +
      (f.type !== 'hidden' ? '<span class="fd-tb__w">' + [['full', 'Full'], ['half', '½'], ['third', '⅓']].map(function (x) { return '<button type="button" data-w="' + x[0] + '" class="' + (w === x[0] ? 'is-on' : '') + '" title="' + (x[0] === 'full' ? 'Full width' : x[0] === 'half' ? 'Half width' : 'A third of the width') + '">' + x[1] + '</button>'; }).join('') + '</span>' : '') +
      '<button type="button" data-act="up" title="Move up (Alt+↑)"' + (i === 0 ? ' disabled' : '') + '>' + ico('arrow-up') + '</button>' +
      '<button type="button" data-act="down" title="Move down (Alt+↓)"' + (i === S.fields.length - 1 ? ' disabled' : '') + '>' + ico('arrow-down') + '</button>' +
      '<button type="button" data-act="dup" title="Duplicate (Ctrl+D)">' + ico('copy') + '</button>' +
      '<button type="button" data-act="del" title="Delete (Delete key)">' + ico('trash-2') + '</button></div>';
  }
  function formHTML() {
    var s = S.settings, edit = view === 'edit';
    var h = '<div class="fd-paper fd-paper--' + esc(s.theme) + '"><div class="ce-f ce-f--' + esc(s.theme) + ' ce-f--lbl-' + esc(s.label_pos || 'top') + (previewSent && !edit ? ' is-sent' : '') + '"><div class="ce-f__grid">';
    h += S.fields.map(fieldHTML).join('');
    h += '</div>';
    if (edit && !S.fields.length) h += '<div class="fd-empty">' + ico('plus') + '<strong>Drag fields here</strong><span>or click one in the library on the left.</span></div>';
    var cap = (s.captcha === 'on' || (s.captcha !== 'off' && D.captcha && D.captcha.provider && D.captcha.provider !== 'none' && D.captcha.scope === 'all'));
    if (cap) h += '<div class="ce-f__cap fd-cap">' + ico('shield-check') + 'Spam check appears here</div>';
    h += '<div class="ce-f__msg' + (previewSent && !edit ? ' is-ok' : '') + '" role="status">' + (previewSent && !edit ? esc(s.success) + (s.after === 'hide' ? '<br><button type="button" class="fd-again">Show the form again (preview only)</button>' : '') : '') + '</div>';
    h += '<button type="' + (edit ? 'button' : 'submit') + '" class="ce-f__btn' + (edit ? ' fd-it fd-btnit' + (sel === '@button' ? ' is-sel' : '') : '') + '" data-id="@button"><span class="fd-lbl">' + esc(s.submit || 'Send') + '</span></button>';
    return h + '</div></div>';
  }

  /* the frame: only the form's own stylesheet, so it looks the way visitors see it */
  var fdoc = null, frameCss =
    'html,body{margin:0;background:transparent}body{font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#1e1e1e;padding:28px 20px 80px}' +
    '.fd-paper{max-width:720px;margin:0 auto;background:#fff;border-radius:16px;padding:32px;box-shadow:0 1px 2px rgba(0,0,0,.06),0 12px 40px -18px rgba(0,0,0,.25)}' +
    '.fd-paper--dark,.fd-paper--blue{background:#e9ebef}.fd-paper--glass{background:linear-gradient(135deg,#c9d6ff,#f2e1ff 55%,#ffe7d1)}' +
    'body.is-phone{padding:12px 0 60px}body.is-phone .fd-paper{border-radius:0;padding:20px 16px;box-shadow:none}' +
    '.fd-it{position:relative;cursor:pointer;border-radius:8px;outline:1.5px dashed transparent;outline-offset:6px;transition:outline-color .12s}' +
    '.fd-it:hover{outline-color:color-mix(in srgb,var(--fd-a) 45%,transparent)}.fd-it.is-sel{outline:2px solid var(--fd-a)}' +
    '.fd-edit .fd-it input,.fd-edit .fd-it select,.fd-edit .fd-it textarea,.fd-edit .fd-it .ce-f__opt{pointer-events:none}' +
    '.fd-edit .ce-f__btn.fd-it{outline-offset:4px}.fd-edit .ce-f__msg:empty{display:none}' +
    '.fd-tb{position:absolute;left:-8px;top:-44px;z-index:5;display:flex;align-items:center;gap:1px;height:32px;padding:0 4px;border-radius:9px 9px 9px 2px;background:#1d2327;color:#f0f0f1;box-shadow:0 6px 18px rgba(0,0,0,.25);white-space:nowrap;font:600 12px/1 system-ui,sans-serif}' +
    '.fd-tb button,.fd-tb__grip{display:inline-flex;align-items:center;justify-content:center;width:28px;height:26px;border:0;border-radius:6px;background:none;color:inherit;cursor:pointer;padding:0;font:inherit}' +
    '.fd-tb button:hover,.fd-tb__grip:hover{background:rgba(255,255,255,.14)}.fd-tb button:disabled{opacity:.35;cursor:default;background:none}.fd-tb__grip{cursor:grab}' +
    '.fd-tb__lbl{display:inline-flex;align-items:center;gap:6px;padding:0 8px 0 2px;opacity:.85}.fd-tb__w{display:inline-flex;margin:0 4px;padding:2px;border-radius:6px;background:rgba(255,255,255,.1)}.fd-tb__w button{width:auto;min-width:30px;padding:0 6px;height:22px}.fd-tb__w button.is-on{background:var(--fd-a);color:#fff}' +
    '.fd-i{width:15px;height:15px;flex:none;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}' +
    '.fd-badge{position:absolute;right:0;top:-2px;display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:99px;background:color-mix(in srgb,var(--fd-a) 14%,#fff);color:var(--fd-a);font:600 11px/1.4 system-ui,sans-serif}' +
    '.fd-hidden{display:flex;align-items:center;gap:10px;padding:10px 12px;border:1px dashed rgba(128,128,128,.5);border-radius:10px;font-size:13px;opacity:.85}.fd-hidden em{margin-left:auto;font-size:12px;opacity:.7}' +
    '.fd-empty{display:flex;flex-direction:column;align-items:center;gap:4px;padding:44px 16px;border:2px dashed rgba(128,128,128,.35);border-radius:14px;text-align:center;font-size:14px;color:inherit;opacity:.75}.fd-empty .fd-i{width:22px;height:22px;margin-bottom:4px}' +
    '.fd-cap{display:flex;align-items:center;gap:8px;padding:12px 14px;border:1px dashed rgba(128,128,128,.45);border-radius:10px;font-size:13px;opacity:.75}' +
    '.fd-drop{position:absolute;height:4px;border-radius:4px;background:var(--fd-a);box-shadow:0 0 0 3px color-mix(in srgb,var(--fd-a) 30%,transparent);pointer-events:none;z-index:6;display:none}' +
    '.fd-again{margin-top:10px;padding:0;border:0;background:none;color:inherit;text-decoration:underline;cursor:pointer;font:inherit;font-size:.9em;opacity:.8}' +
    '[contenteditable=true]{outline:2px solid var(--fd-a);outline-offset:3px;border-radius:3px;cursor:text}' +
    '.ce-f__field.is-dragging{opacity:.35}';
  function frameInit() {
    frame.srcdoc = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="' + esc(D.css) + '"><style>' + frameCss + '</style></head><body class="fd-edit"><div id="fd-root"></div><div class="fd-drop"></div></body></html>';
    frame.addEventListener('load', function () {
      fdoc = frame.contentDocument;
      fdoc.documentElement.style.setProperty('--fd-a', getComputedStyle(root).getPropertyValue('--a').trim() || '#3858e9');
      bindFrame(); drawCanvas();
      if (window.ResizeObserver) new ResizeObserver(fit).observe(fdoc.body);
    }, { once: true });
  }
  function fit() { if (fdoc) frame.style.height = Math.max(fdoc.body.scrollHeight, 480) + 'px'; }
  function drawCanvas() {
    if (!fdoc) return;
    fdoc.body.className = (view === 'edit' ? 'fd-edit' : 'fd-preview') + (device === 'mobile' ? ' is-phone' : '');
    fdoc.getElementById('fd-root').innerHTML = formHTML();
    if (view === 'preview') runConditions();
    fit();
  }

  /* preview mode: conditions and a pretend send, so you can see what visitors get */
  function valueOf(name) {
    var els = fdoc.querySelectorAll('[data-name="' + name + '"] input,[data-name="' + name + '"] select,[data-name="' + name + '"] textarea'), out = [];
    if (!els.length) return '';
    if (els[0].type === 'checkbox' || els[0].type === 'radio') { els.forEach(function (e) { if (e.checked) out.push(e.value); }); return els.length > 1 ? out : (out[0] || ''); }
    return els[0].value;
  }
  function runConditions() {
    fdoc.querySelectorAll('[data-cond]').forEach(function (w) {
      var c; try { c = JSON.parse(w.getAttribute('data-cond')); } catch (e) { return; }
      var src = find(c.field); if (!src) return;
      var v = valueOf(src.name), show;
      if (c.op === 'filled') show = Array.isArray(v) ? v.length > 0 : v !== '';
      else { var m = Array.isArray(v) ? v.indexOf(c.val) > -1 : String(v) === String(c.val); show = c.op === 'is' ? m : !m; }
      w.hidden = !show;
    });
    fit();
  }

  /* ------------------------------------------------------- canvas editing */
  function select(id, toPanel) {
    sel = id;
    if (toPanel) panel = toPanel; else if (id && id !== '@button') panel = 'field';
    drawCanvas(); drawPanel();
  }
  function addField(type, at) {
    var n = TYPES[type][0];
    var f = { id: uid(), type: type, label: n, name: '', placeholder: '', help: '', 'default': '', required: false, width: 'full', options: OPTION_TYPES.indexOf(type) > -1 ? 'Option 1\nOption 2\nOption 3' : '', content: type === 'heading' ? 'Section heading' : (type === 'paragraph' ? 'Add some text here.' : ''), cond: { field: '', op: 'is', val: '' } };
    if (type === 'email') { f.label = 'Email address'; f.required = true; }
    if (type === 'consent') { f.label = 'I agree to the privacy policy'; f.required = true; f.links = D.privacy ? [{ text: 'privacy policy', page: D.privacy, url: '' }] : []; }
    if (type === 'hidden') f.label = 'Hidden value';
    f.name = unique(slug(f.label), f.id);
    if (at == null) { var cur = find(sel); at = cur ? S.fields.indexOf(cur) + 1 : S.fields.length; }
    change(function () { S.fields.splice(at, 0, f); }, { quiet: true });
    select(f.id, 'field');
    var el = fdoc && fdoc.querySelector('[data-id="' + f.id + '"]'); if (el) el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }
  function moveTo(id, at) {
    var f = find(id); if (!f) return;
    var from = S.fields.indexOf(f);
    if (at > from) at--;
    if (at === from) return;
    change(function () { S.fields.splice(from, 1); S.fields.splice(at, 0, f); });
    drawPanel();
  }
  function act(a, id) {
    var f = find(id); if (!f) return;
    var i = S.fields.indexOf(f);
    if (a === 'up' && i > 0) moveTo(id, i - 1);
    else if (a === 'down' && i < S.fields.length - 1) moveTo(id, i + 2);
    else if (a === 'dup') {
      var c = JSON.parse(JSON.stringify(f)); c.id = uid(); c.name = unique(f.name + '_copy', c.id);
      change(function () { S.fields.splice(i + 1, 0, c); }, { quiet: true }); select(c.id);
    } else if (a === 'del') {
      change(function () { S.fields.splice(i, 1); }, { quiet: true });
      sel = null; drawCanvas(); drawPanel();
      toast((f.label || TYPES[f.type][0]) + ' deleted.', 'Undo', function () { travel(undo, redo); });
    }
  }

  /* drag: library → form, field → new place. The drop goes before the field under the pointer. */
  function dropIndex(x, y) {
    var items = [].slice.call(fdoc.querySelectorAll('#fd-root .ce-f__grid > .fd-it'));
    for (var i = 0; i < items.length; i++) {
      var r = items[i].getBoundingClientRect();
      if (y < r.top) return { i: i, el: items[i] };
      if (y <= r.bottom && (y < r.top + r.height / 2 || (x < r.left + r.width / 2 && r.width < fdoc.body.clientWidth * 0.7))) return { i: i, el: items[i] };
    }
    return { i: items.length, el: items[items.length - 1] || null, end: true };
  }
  function showDrop(t) {
    var line = fdoc.querySelector('.fd-drop'), grid = fdoc.querySelector('.ce-f__grid');
    if (!t) { line.style.display = 'none'; return; }
    var g = grid.getBoundingClientRect(), r = t.el ? t.el.getBoundingClientRect() : g;
    var y = t.end ? (t.el ? r.bottom + 9 : g.top + 20) : r.top - 11;
    line.style.display = 'block';
    line.style.top = (y + fdoc.defaultView.scrollY) + 'px';
    line.style.left = (t.el && !t.end ? r.left : g.left) + 'px';
    line.style.width = (t.el && !t.end ? r.width : g.width) + 'px';
  }
  lib.addEventListener('dragstart', function (e) {
    var t = e.target.closest('[data-add]'); if (!t) return;
    dragging = { add: t.dataset.add }; e.dataTransfer.effectAllowed = 'copy'; e.dataTransfer.setData('text/plain', t.dataset.add);
    root.classList.add('is-dragging');
  });
  lib.addEventListener('dragend', function () { dragging = null; root.classList.remove('is-dragging'); if (fdoc) showDrop(null); });
  /* Safari cannot drag a <button>, so the tiles are role=button divs; keys still work. */
  lib.addEventListener('keydown', function (e) { if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('[data-add]')) { e.preventDefault(); e.target.click(); } });
  lib.addEventListener('click', function (e) { var t = e.target.closest('[data-add]'); if (t) { if (view !== 'edit') setView('edit'); addField(t.dataset.add); } });

  function bindFrame() {
    fdoc.addEventListener('click', function (e) {
      if (view === 'preview') {
        if (e.target.closest('.fd-again')) { previewSent = false; drawCanvas(); }
        return;
      }
      var w = e.target.closest('[data-w]'); if (w) { var f = find(sel); change(function () { f.width = w.dataset.w; }); drawPanel(); return; }
      var a = e.target.closest('[data-act]'); if (a) { act(a.dataset.act, sel); return; }
      if (e.target.closest('[contenteditable=true]')) return;
      var it = e.target.closest('.fd-it');
      if (!it) { if (sel) select(null); return; }
      var id = it.dataset.id;
      if (id === '@button') { if (sel === '@button' && e.target.closest('.fd-lbl')) { inline(e.target.closest('.fd-lbl'), 'settings.submit'); return; } select('@button', 'after'); return; }
      if (sel === id) {
        var lb = e.target.closest('.fd-lbl'), tx = e.target.closest('.fd-txt');
        if (lb) { inline(lb, null, 'label'); return; }
        if (tx) { inline(tx, null, 'content'); return; }
      }
      if (sel !== id) select(id);
    });
    fdoc.addEventListener('input', function () { if (view === 'preview') runConditions(); });
    fdoc.addEventListener('change', function () { if (view === 'preview') runConditions(); });
    fdoc.addEventListener('submit', function (e) { e.preventDefault(); });
    fdoc.addEventListener('click', function (e) {
      if (view !== 'preview' || !e.target.closest('.ce-f__btn')) return;
      e.preventDefault(); previewSent = true;
      if (S.settings.after !== 'hide') { drawCanvas(); previewSent = false; var m = fdoc.querySelector('.ce-f__msg'); if (m) { m.className = 'ce-f__msg is-ok'; m.textContent = S.settings.success; } return; }
      drawCanvas();
    });
    fdoc.addEventListener('dragstart', function (e) {
      var g = e.target.closest('[data-grip]'); if (!g) return;
      dragging = { move: g.dataset.grip }; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', g.dataset.grip);
      var it = fdoc.querySelector('[data-id="' + g.dataset.grip + '"]'); if (it) { try { e.dataTransfer.setDragImage(it, 20, 20); } catch (x) {} setTimeout(function () { it.classList.add('is-dragging'); }, 0); }
    });
    fdoc.addEventListener('dragend', function () { dragging = null; showDrop(null); fdoc.querySelectorAll('.is-dragging').forEach(function (x) { x.classList.remove('is-dragging'); }); });
    fdoc.addEventListener('dragover', function (e) {
      if (!dragging || view !== 'edit') return;
      e.preventDefault(); e.dataTransfer.dropEffect = dragging.add ? 'copy' : 'move';
      showDrop(dropIndex(e.clientX, e.clientY));
    });
    fdoc.addEventListener('dragleave', function (e) { if (!e.relatedTarget) showDrop(null); });
    fdoc.addEventListener('drop', function (e) {
      if (!dragging) return;
      e.preventDefault();
      var t = dropIndex(e.clientX, e.clientY), d = dragging; dragging = null; showDrop(null); root.classList.remove('is-dragging');
      if (d.add) addField(d.add, t.i); else if (d.move) moveTo(d.move, t.i);
    });
    fdoc.addEventListener('keydown', keys);
  }

  /* inline editing: click the label, heading or button text of the selected field */
  function inline(el, path, key) {
    el.setAttribute('contenteditable', 'true'); el.focus();
    var r = fdoc.createRange(); r.selectNodeContents(el); var s = fdoc.getSelection(); s.removeAllRanges(); s.addRange(r);
    var f = find(sel), done = false;
    var commit = function () {
      if (done) return; done = true;
      var v = el.textContent.replace(/\s+/g, ' ').trim();
      el.removeAttribute('contenteditable');
      if (path) { if (v) change(function () { setPath(path, v); }); else drawCanvas(); }
      else if (f && v) change(function () { f[key] = v; if (key === 'label' && f._auto !== false && f.type !== 'consent') f.name = unique(slug(v), f.id); });
      else drawCanvas();
      drawPanel();
    };
    el.addEventListener('blur', commit, { once: true });
    el.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && (key !== 'content' || !e.shiftKey)) { e.preventDefault(); el.blur(); }
      if (e.key === 'Escape') { done = true; el.removeAttribute('contenteditable'); drawCanvas(); }
      e.stopPropagation();
    });
  }

  /* -------------------------------------------------------------- inspector */
  function row(label, inner, hint) { return '<div class="fd-f"><label class="fd-f__l">' + label + '</label>' + inner + (hint ? '<p class="fd-f__h">' + hint + '</p>' : '') + '</div>'; }
  function inP(path, ph) { return '<input type="text" data-p="' + path + '" value="' + esc(getPath(path)) + '"' + (ph ? ' placeholder="' + esc(ph) + '"' : '') + '>'; }
  function taP(path, rows) { return '<textarea rows="' + (rows || 4) + '" data-p="' + path + '">' + esc(getPath(path)) + '</textarea>'; }
  function swP(path, label) { return '<label class="fd-sw"><span>' + label + '</span><span class="ce-switch"><input type="checkbox" data-p="' + path + '"' + (getPath(path) ? ' checked' : '') + '><i></i></span></label>'; }
  function selP(path, opts) { var v = getPath(path); return '<select data-p="' + path + '">' + opts.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (v === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select>'; }
  function segP(path, opts) { var v = getPath(path) || opts[0][0]; return '<div class="fd-seg fd-seg--full">' + opts.map(function (o) { return '<button type="button" data-seg="' + path + '" data-v="' + o[0] + '" class="' + (v === o[0] ? 'is-on' : '') + '">' + esc(o[1]) + '</button>'; }).join('') + '</div>'; }
  function sec(title, body, hint) { return '<section class="fd-sec"><h3 aria-level="2">' + title + '</h3>' + body + (hint ? '<p class="fd-f__h">' + hint + '</p>' : '') + '</section>'; }
  // a folded section: its open state is remembered while you work
  var openFold = {};
  function fold(key, title, body, summary) {
    return '<details class="fd-fold" data-fold="' + key + '"' + (openFold[key] ? ' open' : '') + '><summary><span>' + title + '</span>' + (summary ? '<em>' + esc(summary) + '</em>' : '') + '</summary><div class="fd-fold__b">' + body + '</div></details>';
  }

  function fieldPanel() {
    var f = find(sel);
    if (!f) return sec('Field', '<div class="fd-none">' + ico('sliders-horizontal') + '<p>Select a field to edit it.</p></div>');
    var t = f.type, k = function (key, label, ph, hint) { return row(label, '<input type="text" data-k="' + key + '" value="' + esc(f[key]) + '"' + (ph ? ' placeholder="' + esc(ph) + '"' : '') + '>', hint); };
    var layout = t === 'heading' || t === 'paragraph';
    var head = '<div class="fd-ph">' + ico(TYPES[t][1]) + '<div><strong>' + esc(TYPES[t][0]) + '</strong>' + (DESC[t] ? '<span>' + esc(DESC[t]) + '</span>' : '') + '</div></div>';
    // essentials
    var h = '';
    if (layout) h += row(t === 'heading' ? 'Heading' : 'Text', '<textarea rows="4" data-k="content">' + esc(f.content) + '</textarea>');
    else {
      h += k('label', t === 'consent' ? 'Checkbox text' : 'Label');
      if (t === 'consent') h += linksHTML(f);
      if (OPTION_TYPES.indexOf(t) > -1) h += row('Options', '<textarea rows="4" data-k="options">' + esc(f.options) + '</textarea>');
      if (t === 'hidden') h += k('default', 'Value');
      if (t !== 'hidden') h += '<label class="fd-sw"><span>Required</span><span class="ce-switch"><input type="checkbox" data-k="required"' + (f.required ? ' checked' : '') + '><i></i></span></label>';
    }
    if (t !== 'hidden') h += row('Width', '<div class="fd-seg fd-seg--full">' + [['full', 'Full'], ['half', 'Half'], ['third', 'Third']].map(function (w) { return '<button type="button" data-kw="' + w[0] + '" class="' + ((f.width || 'full') === w[0] ? 'is-on' : '') + '">' + w[1] + '</button>'; }).join('') + '</div>');
    var out = head + '<section class="fd-sec">' + h + '</section>';
    // more options, folded
    if (!layout && t !== 'hidden') {
      var m = '', shown = ['help'];
      if (['text', 'email', 'textarea', 'number', 'tel', 'url', 'select'].indexOf(t) > -1) shown.push('placeholder');
      if (['text', 'email', 'textarea', 'number', 'tel', 'url', 'date', 'select'].indexOf(t) > -1) shown.push('default');
      if (shown.indexOf('placeholder') > -1) m += k('placeholder', 'Placeholder');
      m += k('help', 'Help text');
      if (['text', 'email', 'textarea', 'number', 'tel', 'url', 'date', 'select'].indexOf(t) > -1) m += k('default', 'Starts filled with');
      var filled = shown.filter(function (x) { return f[x]; }).length;
      out += fold('more', 'More options', m, filled ? filled + ' set' : '');
    }
    // conditions, folded
    var others = S.fields.filter(function (x) { return x.id !== f.id && ['heading', 'paragraph'].indexOf(x.type) < 0; });
    var c = '<select data-k="cond.field" aria-label="Show this field"><option value="">Always</option>' + others.map(function (o) { return '<option value="' + o.id + '"' + (f.cond.field === o.id ? ' selected' : '') + '>When “' + esc(o.label || o.name) + '”…</option>'; }).join('') + '</select>';
    if (f.cond.field) {
      c += '<select data-k="cond.op" aria-label="Condition"><option value="is"' + (f.cond.op === 'is' ? ' selected' : '') + '>is</option><option value="is_not"' + (f.cond.op === 'is_not' ? ' selected' : '') + '>is not</option><option value="filled"' + (f.cond.op === 'filled' ? ' selected' : '') + '>has any answer</option></select>';
      if (f.cond.op !== 'filled') c += '<input type="text" data-k="cond.val" value="' + esc(f.cond.val) + '" placeholder="Answer" aria-label="Answer">';
    }
    var src = f.cond.field && find(f.cond.field);
    out += fold('cond', 'Show this field', '<div class="fd-stack">' + c + '</div>', src ? 'Only sometimes' : 'Always');
    if (!layout) out += fold('adv', 'Name in emails and exports', row('Field name', '<input type="text" data-k="name" value="' + esc(f.name) + '" spellcheck="false" class="fd-mono">'), f.name);
    out += '<div class="fd-sec fd-sec--row"><button type="button" class="fd-btn fd-btn--ghost" data-fact="dup">' + ico('copy') + 'Duplicate</button><button type="button" class="fd-btn fd-btn--danger" data-fact="del">' + ico('trash-2') + 'Delete</button></div>';
    return out;
  }
  function linksHTML(f) {
    var links = f.links || [], pages = D.pages || [];
    var rows = links.map(function (l, i) {
      var mode = l.page ? String(l.page) : (l.url || l._url ? 'url' : '');
      var sel = '<select data-li="' + i + '" data-lk="page" aria-label="Link to"><option value="">Choose a page…</option>' + pages.map(function (p) { return '<option value="' + p.id + '"' + (String(p.id) === mode ? ' selected' : '') + '>' + esc(p.title) + '</option>'; }).join('') + '<option value="url"' + (mode === 'url' ? ' selected' : '') + '>Web address…</option></select>';
      var inLabel = !l.text || f.label.toLowerCase().indexOf(l.text.toLowerCase()) > -1;
      return '<div class="fd-link"><div class="fd-link__row"><input type="text" data-li="' + i + '" data-lk="text" value="' + esc(l.text) + '" placeholder="Words to link" aria-label="Words to link"><button type="button" class="fd-ib" data-ldel="' + i + '" title="Remove link" aria-label="Remove link">' + ico('x') + '</button></div>' + sel +
        (mode === 'url' ? '<input type="text" data-li="' + i + '" data-lk="url" value="' + esc(l.url) + '" placeholder="https://" aria-label="Web address">' : '') +
        (inLabel ? '' : '<p class="fd-f__h">Not in the checkbox text, so it’s added after it.</p>') + '</div>';
    }).join('');
    return '<div class="fd-f"><label class="fd-f__l">Links</label>' + rows + '<button type="button" class="fd-btn fd-btn--ghost fd-btn--sm" data-ladd>' + ico('plus') + 'Add a link</button></div>';
  }
  function designPanel() {
    var s = S.settings;
    var cards = '<div class="fd-themes">' + THEMES.map(function (t) {
      return '<button type="button" class="fd-theme' + (s.theme === t[0] ? ' is-on' : '') + '" data-seg="settings.theme" data-v="' + t[0] + '"><span class="fd-theme__sw" style="background:' + t[2] + ';color:' + t[4] + '"><i style="background:' + t[3] + '"></i><b></b><b></b></span>' + esc(t[1]) + '</button>';
    }).join('') + '</div>';
    var h = sec('Design', cards);
    h += sec('Labels', segP('settings.label_pos', [['top', 'Above fields'], ['inside', 'Inside fields']]));
    h += sec('Button text', inP('settings.submit', 'Send'));
    if (D.elementor) h += sec('Elementor', '<div class="fd-note">' + ico('sparkles') + '<p>Add the <strong>Core Form</strong> widget (in the Core Essentials group) to place this form and restyle it for one page: colors, fonts, spacing, the button and messages.</p></div>');
    return h;
  }
  function afterPanel() {
    var h = '';
    h += sec('After someone sends it', '<div class="fd-choices">' +
      choice('settings.after', 'reset', 'Show the message and clear the form') +
      choice('settings.after', 'hide', 'Show only the message') + '</div>');
    h += sec('Thank-you message', taP('settings.success', 3));
    h += sec('Or open a page instead', inP('settings.redirect', 'https://'));
    h += sec('Entries', swP('settings.store', 'Save entries on this site'));
    return h;
  }
  function choice(path, v, title) { return '<button type="button" class="fd-choice' + ((getPath(path) || 'reset') === v ? ' is-on' : '') + '" data-seg="' + path + '" data-v="' + v + '"><strong>' + esc(title) + '</strong></button>'; }
  var CAP = D.captcha || {};
  function spamPanel() {
    var conf = CAP.configured || {}, names = CAP.names || {}, keys = Object.keys(conf);
    var site = CAP.provider && CAP.provider !== 'none' && conf[CAP.provider] ? names[CAP.provider] : '';
    var note = site ? (CAP.scope === 'all' ? 'Site-wide: ' + site + ' on every form.' : 'Site-wide: ' + site + ' on forms set to Always on.') : 'No captcha set up yet.';
    var mode = getPath('settings.captcha') || 'default', prov = getPath('settings.captcha_provider') || CAP.provider;
    var h = sec('Hidden spam trap', swP('settings.honeypot', 'Catch robots with a hidden field'));
    var c = segP('settings.captcha', [['default', 'Site-wide'], ['on', 'Always on'], ['off', 'Off']]) + '<p class="fd-f__h">' + esc(note) + ' <a href="' + esc(CAP.url) + '">Captcha settings</a></p>';
    if (keys.length && mode !== 'off') {
      c += row('Provider for this form', selP('settings.captcha_provider', [['', 'Same as site-wide']].concat(keys.map(function (k) { return [k, conf[k]]; }))));
      if (prov === 'recaptcha3') c += row('Lowest reCAPTCHA v3 score', inP('settings.captcha_score', String(CAP.score || 0.5)), '0.1 to 0.9');
    }
    return h + sec('Captcha', c);
  }
  function fieldOpts(types) { var o = [['', 'None']]; S.fields.forEach(function (f) { if (types.indexOf(f.type) > -1) o.push([f.name, f.label]); }); return o; }
  function senderSec() {
    var M = D.mail || {}, mode = getPath('notify.sender') || 'default';
    var b = segP('notify.sender', [['default', 'Site default'], ['noreply', 'No-reply'], ['custom', 'Custom']]);
    if (mode === 'default') b += '<p class="fd-f__h">From ' + esc(M.name) + ' &lt;' + esc(M.from) + '&gt;</p>';
    if (mode === 'noreply') b += '<p class="fd-f__h">' + (M.noreply ? 'From ' + esc(M.name) + ' &lt;' + esc(M.noreply) + '&gt;. Replies to confirmations go nowhere.' : 'Your site’s address can’t make a no-reply address, so the site default is used.') + '</p>';
    if (mode === 'custom') b += row('From name', inP('notify.from_name', M.name)) + row('From address', inP('notify.from_email', 'support@example.com'), 'Your email service must be allowed to send from this address, or emails may land in spam.') + row('Replies to confirmations go to', inP('notify.reply_email', 'Same as from address'));
    return sec('Sent from', b, 'Used for both emails on this form.');
  }
  /* ------------------------------------------------------------- email tags
     One button per field, by its label, inserts its tag where the cursor is (subject or message). Tags are matched
     on the server by field name or label in any case, so {Name} and {order_number} both work; one that matches
     nothing is flagged here so a typo never reaches a real email. */
  var FIXED_TAGS = [['all_fields', 'All answers'], ['form_title', 'Form title'], ['entry_id', 'Entry number'], ['date', 'Date'], ['site_name', 'Site name']];
  function tagFields() { return S.fields.filter(function (f) { return ['heading', 'paragraph'].indexOf(f.type) < 0 && f.name; }); }
  function tagKey(t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, ''); }
  function unknownTags(text) {
    var known = {}; FIXED_TAGS.forEach(function (t) { known[t[0]] = 1; });
    tagFields().forEach(function (f) { known[tagKey(f.name)] = 1; known[tagKey(f.label)] = 1; });
    var out = [], re = /\{([^{}\r\n]{1,80})\}/g, m;
    while ((m = re.exec(text || ''))) { if (!known[tagKey(m[1])] && out.indexOf(m[0]) < 0) out.push(m[0]); }
    return out;
  }
  function tagWarn(subj, msg) {
    var bad = unknownTags((getPath(subj) || '') + '\n' + (getPath(msg) || ''));
    return bad.length ? 'No field matches ' + bad.map(function (b) { return '<code>' + esc(b) + '</code>'; }).join(', ') + ', so ' + (bad.length > 1 ? 'they will' : 'it will') + ' be sent as written.' : '';
  }
  function tagBar(subj, msg) {
    var chip = function (tag, label, cls) { return '<button type="button" class="fd-tag' + (cls ? ' ' + cls : '') + '" data-tag="' + esc(tag) + '" data-tag-for="' + msg + '" title="{' + esc(tag) + '}">' + esc(label) + '</button>'; };
    var f = tagFields().map(function (x) { return chip(x.name, x.label || x.name); }).join('');
    return '<div class="fd-tags" data-tags="' + subj + '|' + msg + '"><span class="fd-tags__l">Insert</span>' + (f || '<span class="fd-tags__none">Add fields to the form to use their answers</span>') + FIXED_TAGS.map(function (t) { return chip(t[0], t[1], 'fd-tag--x'); }).join('') + '</div>'
      + '<p class="fd-f__h fd-tags__warn" data-tagwarn="' + subj + '|' + msg + '">' + tagWarn(subj, msg) + '</p>';
  }
  function emailsPanel() {
    var h = senderSec() + sec('To you', swP('notify.enabled', 'Email me each new entry') + '<div class="fd-dep" data-dep="notify.enabled">' + row('Send to', inP('notify.to', 'you@example.com, team@example.com')) + row('Subject', inP('notify.subject')) + row('Reply goes to the address in', selP('notify.reply_to', fieldOpts(['email']))) + row('Message', taP('notify.message', 5)) + tagBar('notify.subject', 'notify.message') + '</div>');
    h += sec('To the person who sent it', swP('notify.auto', 'Send them a confirmation') + '<div class="fd-dep" data-dep="notify.auto">' + row('Their address is in', selP('notify.auto_field', fieldOpts(['email']))) + row('Subject', inP('notify.auto_subject')) + row('Message', taP('notify.auto_message', 7)) + tagBar('notify.auto_subject', 'notify.auto_message') + '</div>');
    return h;
  }
  function drawPanel() {
    root.querySelectorAll('.fd-tabs [data-panel]').forEach(function (b) { b.classList.toggle('is-on', b.dataset.panel === panel); b.setAttribute('aria-selected', b.dataset.panel === panel); });
    var keep = pnl.scrollTop;
    pnl.innerHTML = { field: fieldPanel, design: designPanel, after: afterPanel, spam: spamPanel, emails: emailsPanel }[panel]();
    pnl.querySelectorAll('[data-dep]').forEach(function (d) { d.hidden = !getPath(d.dataset.dep); });
    pnl.scrollTop = keep;
    root.classList.toggle('has-panel', true);
  }
  pnl.addEventListener('toggle', function (e) { var d = e.target; if (d.dataset && d.dataset.fold) openFold[d.dataset.fold] = d.open; }, true);
  root.querySelector('.fd-tabs').addEventListener('click', function (e) { var b = e.target.closest('[data-panel]'); if (b) { panel = b.dataset.panel; drawPanel(); pnl.scrollTop = 0; } });

  // field properties
  $(pnl).on('input change', '[data-k]', function () {
    var f = find(sel); if (!f) return;
    var k = this.dataset.k, v = this.type === 'checkbox' ? this.checked : this.value, el = this;
    change(function () {
      if (k.indexOf('cond.') === 0) f.cond[k.slice(5)] = v;
      else {
        f[k] = v;
        if (k === 'name') f._auto = false;
        if (k === 'label' && f._auto !== false && f.type !== 'consent') { f.name = unique(slug(v), f.id); var n = pnl.querySelector('[data-k="name"]'); if (n) n.value = f.name; }
      }
    }, { merge: f.id + k });
    if (k === 'cond.field' || k === 'cond.op' || el.type === 'checkbox' || el.tagName === 'SELECT') drawPanel();
  });
  // form settings
  $(pnl).on('input change', '[data-p]', function () {
    var p = this.dataset.p, v = this.type === 'checkbox' ? this.checked : this.value, el = this;
    change(function () { setPath(p, v); }, { merge: p });
    if (el.type === 'checkbox' || el.tagName === 'SELECT') drawPanel();
    pnl.querySelectorAll('[data-tagwarn]').forEach(function (w) { var k = w.dataset.tagwarn.split('|'); if (k.indexOf(p) > -1) w.innerHTML = tagWarn(k[0], k[1]); });
  });
  var tagTarget = {};
  pnl.addEventListener('focusin', function (e) {
    var t = e.target, bar;
    if (!t.dataset || !t.dataset.p) return;
    pnl.querySelectorAll('[data-tags]').forEach(function (b) { if (b.dataset.tags.split('|').indexOf(t.dataset.p) > -1) bar = b; });
    if (bar) tagTarget[bar.dataset.tags] = t.dataset.p;
  });
  pnl.addEventListener('mousedown', function (e) { if (e.target.closest('[data-tag]')) e.preventDefault(); }); // keep the caret where it was
  pnl.addEventListener('click', function (e) {
    var b = e.target.closest('[data-tag]'); if (!b) return;
    var bar = b.closest('[data-tags]'), keys = bar.dataset.tags.split('|');
    var el = pnl.querySelector('[data-p="' + (tagTarget[bar.dataset.tags] || keys[1]) + '"]'); if (!el) return;
    var tag = '{' + b.dataset.tag + '}', a = el.selectionStart == null ? el.value.length : el.selectionStart, z = el.selectionEnd == null ? a : el.selectionEnd;
    el.value = el.value.slice(0, a) + tag + el.value.slice(z);
    el.focus(); el.setSelectionRange(a + tag.length, a + tag.length);
    el.dispatchEvent(new Event('input', { bubbles: true }));
  });
  $(pnl).on('input change', '[data-lk]', function () {
    var f = find(sel); if (!f) return;
    var i = +this.dataset.li, k = this.dataset.lk, v = this.value, el = this;
    change(function () {
      f.links = f.links || []; var l = f.links[i];
      if (k === 'page') { if (v === 'url') { l.page = 0; l._url = true; } else { l.page = +v || 0; l.url = ''; l._url = false; } }
      else l[k] = v;
    }, { merge: f.id + 'link' + i + k });
    if (k === 'page' || (el.type === 'text' && k === 'text' && el.dataset.warn !== undefined)) drawPanel();
  });
  $(pnl).on('blur', '[data-lk=text]', function () { drawPanel(); });
  pnl.addEventListener('click', function (e) {
    var la = e.target.closest('[data-ladd]'), ld = e.target.closest('[data-ldel]'), f0 = find(sel);
    if (la && f0) { change(function () { f0.links = (f0.links || []).concat([{ text: '', page: D.privacy && !(f0.links || []).some(function (l) { return l.page === D.privacy; }) ? D.privacy : 0, url: '' }]); }); drawPanel(); var ins = pnl.querySelectorAll('[data-lk=text]'); if (ins.length) ins[ins.length - 1].focus(); return; }
    if (ld && f0) { change(function () { f0.links.splice(+ld.dataset.ldel, 1); }); drawPanel(); return; }
  });
  pnl.addEventListener('click', function (e) {
    var b = e.target.closest('[data-seg]');
    if (b) { change(function () { setPath(b.dataset.seg, b.dataset.v); }); drawPanel(); return; }
    var w = e.target.closest('[data-kw]');
    if (w) { var f = find(sel); change(function () { f.width = w.dataset.kw; }); drawPanel(); return; }
    var fa = e.target.closest('[data-fact]'); if (fa) act(fa.dataset.fact, sel);
  });

  /* ------------------------------------------------------- top bar actions */
  function setView(v) {
    view = v; previewSent = false;
    root.querySelectorAll('[data-view]').forEach(function (b) { b.classList.toggle('is-on', b.dataset.view === v); b.setAttribute('aria-pressed', b.dataset.view === v); });
    root.classList.toggle('is-preview', v === 'preview');
    drawCanvas();
  }
  function setDevice(d) {
    device = d; root.dataset.device = d;
    root.querySelectorAll('[data-dev]').forEach(function (b) { b.classList.toggle('is-on', b.dataset.dev === d); });
    drawCanvas(); setTimeout(fit, 260);
  }
  root.querySelector('.fd-top').addEventListener('click', function (e) {
    var b;
    if ((b = e.target.closest('[data-view]'))) setView(b.dataset.view);
    else if ((b = e.target.closest('[data-dev]'))) setDevice(b.dataset.dev);
    else if (e.target.closest('#fd-undo')) travel(undo, redo);
    else if (e.target.closest('#fd-redo')) travel(redo, undo);
    else if (e.target.closest('#fd-save')) save();
    else if ((b = e.target.closest('[data-copy]'))) { navigator.clipboard && navigator.clipboard.writeText(b.dataset.copy).then(function () { toast('Shortcode copied.'); }); }
  });
  var titleEl = root.querySelector('.fd-title');
  titleEl.addEventListener('input', function () { dirty = true; saveDot(); });

  var saving = false;
  function save() {
    if (saving) return;
    saving = true;
    var btn = root.querySelector('#fd-save'), was = dirty;
    btn.disabled = true; btn.querySelector('span').textContent = 'Saving…';
    var payload = JSON.parse(JSON.stringify(S)); payload.title = titleEl.value;
    payload.fields.forEach(function (f) { delete f._auto; (f.links || []).forEach(function (l) { delete l._url; }); });
    dirty = false;
    $.post(A.ajax, { action: 'ce_form_save', nonce: A.nonce, id: D.id, payload: JSON.stringify(payload) })
      .done(function (r) {
        if (!r.success) { dirty = dirty || was; toast((r.data && r.data.message) || 'Could not save the form.'); return; }
        if (!D.id) { dirty = false; window.location.replace(r.data.url); return; }
        toast('Form saved.');
      })
      .fail(function () { dirty = dirty || was; toast('Could not save the form. Check your connection and try again.'); })
      .always(function () { saving = false; btn.disabled = false; btn.querySelector('span').textContent = 'Save'; saveDot(); });
  }

  /* -------------------------------------------------------------- keyboard */
  function keys(e) {
    var mod = e.metaKey || e.ctrlKey, k = (e.key || '').toLowerCase();
    if (mod && k === 's') { e.preventDefault(); save(); return; }
    var typing = e.target.closest && e.target.closest('input,textarea,select,[contenteditable=true]');
    if (mod && k === 'z' && !typing) { e.preventDefault(); e.shiftKey ? travel(redo, undo) : travel(undo, redo); return; }
    if (mod && k === 'y' && !typing) { e.preventDefault(); travel(redo, undo); return; }
    if (typing || view !== 'edit' || !sel || sel === '@button') { if (e.key === 'Escape' && sel && !typing) select(null); return; }
    if (e.key === 'Escape') select(null);
    else if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); act('del', sel); }
    else if (mod && k === 'd') { e.preventDefault(); act('dup', sel); }
    else if (e.altKey && e.key === 'ArrowUp') { e.preventDefault(); act('up', sel); }
    else if (e.altKey && e.key === 'ArrowDown') { e.preventDefault(); act('down', sel); }
  }
  document.addEventListener('keydown', keys);
  window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  /* ----------------------------------------------------------------- start */
  if (!S.fields.length) { // a friendly start: name, email, message
    var mk = function (t, label, name, w, req) { return { id: uid(), type: t, label: label, name: name, placeholder: '', help: '', 'default': '', required: req, width: w, options: '', content: '', cond: { field: '', op: 'is', val: '' } }; };
    S.fields = [mk('text', 'Your name', 'name', 'half', true), mk('email', 'Email address', 'email', 'half', true), mk('textarea', 'Message', 'message', 'full', true)];
    snap = JSON.stringify(S);
  }
  document.body.classList.add('cb-open');
  setDevice('desktop'); setView('edit'); histBtns(); drawPanel(); frameInit();
});
