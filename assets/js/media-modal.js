/* Media Studio mini (beta): WordPress's media picker — the one Elementor, the block editor, featured images and
   most plugins open — with type chips, a clearer search, file names on every tile and a size slider.
   Presentation only: the chips drive WordPress's own filter, and the selection is WordPress's own. */
(function () {
  'use strict';
  var C = window.CE_MSM || {}, KEY = 'ce-msm-size', IC = C.icons || {};
  function I(n) { return IC[n] ? '<svg class="ce-i" viewBox="0 0 24 24" aria-hidden="true">' + IC[n] + '</svg>' : ''; }
  function size() { try { return +localStorage.getItem(KEY) || 150; } catch (e) { return 150; } }
  function enhance(modal) {
    if (!modal || modal.__ceMsm) { return; }
    var title = modal.querySelector('.media-frame-title');
    if (!title) { return; }
    modal.__ceMsm = true;
    modal.style.setProperty('--msm-size', size() + 'px');
    var tools = document.createElement('div');
    tools.className = 'ce-msm__tools';
    tools.innerHTML = '<span class="ce-msm__badge">Media Studio</span><label class="ce-msm__zoom">' + I('layout-grid') + '<input type="range" min="100" max="260" step="10" aria-label="Thumbnail size" value="' + size() + '"></label>' + (C.studio ? '<a href="' + C.studio + '" target="_blank" rel="noopener">' + I('external-link') + 'Open Studio</a>' : '');
    tools.querySelector('input').addEventListener('input', function () {
      modal.style.setProperty('--msm-size', this.value + 'px');
      try { localStorage.setItem(KEY, this.value); } catch (e) { /* private mode */ }
    });
    (modal.querySelector('.media-modal-content') || modal).appendChild(tools);
    if (window.MutationObserver) { // the toolbar is rebuilt when the picker changes tab
      var t = 0;
      new MutationObserver(function () { if (t) { return; } t = requestAnimationFrame(function () { t = 0; scan(); }); }).observe(modal, { childList: true, subtree: true });
    }
  }
  /* type chips, added to every media browser WordPress builds; they set its query, so results are WordPress's own */
  var KINDS = [['', 'All', 'layout-grid']].concat((C.kinds || []).map(function (k) { return [k.k, k.l, k.i]; }));
  function addChips(view) {
    var props = view.collection && view.collection.props;
    if (!props || props.get('type') || view.el.querySelector('.ce-msm__kinds')) { return; } // a picker limited to one type (e.g. an image field) needs no chips
    var row = document.createElement('div');
    row.className = 'ce-msm__kinds'; row.setAttribute('role', 'radiogroup'); row.setAttribute('aria-label', 'Type');
    row.innerHTML = KINDS.map(function (k) { return '<button type="button" role="radio" data-v="' + k[0] + '" aria-checked="' + (k[0] === '') + '">' + (k[2].charAt(0) === '<' ? k[2] : I(k[2])) + '<span>' + k[1] + '</span></button>'; }).join('');
    row.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) { return; }
      var v = b.dataset.v;
      Array.prototype.forEach.call(row.children, function (x) { x.setAttribute('aria-checked', x === b); });
      var next = { type: /^(image|video|audio)$/.test(v) ? v : undefined, ce_kind: /^(documents|archives)$/.test(v) ? v : undefined };
      props.set(next);
    });
    var sel = view.el.querySelector('select.attachment-filters:not(#media-attachment-date-filters)');
    if (sel) { sel.classList.add('ce-msm__hidden'); var lab = view.el.querySelector('label[for="' + sel.id + '"]'); if (lab) { lab.classList.add('ce-msm__hidden'); } }
    view.el.classList.add('ce-msm__has-kinds');
    view.el.insertBefore(row, view.el.firstChild);
    place(view.el);
  }
  /* WordPress positions the toolbar and the grid absolutely: put the chips between them, whatever the toolbar's height */
  function place(el) {
    var tb = el.querySelector(':scope > .media-toolbar'), row = el.querySelector(':scope > .ce-msm__kinds');
    if (!tb || !row) { return; }
    var t = tb.offsetTop + tb.offsetHeight;
    if (!tb.offsetHeight) { return; }
    el.style.setProperty('--ce-kt', t + 'px');
    el.style.setProperty('--ce-kw', (t + row.offsetHeight + 4) + 'px');
  }
  window.addEventListener('resize', function () { [].forEach.call(document.querySelectorAll('.ce-msm__has-kinds'), place); });
  function scan() {
    [].forEach.call(document.querySelectorAll('.media-modal'), enhance);
    [].forEach.call(document.querySelectorAll('.ce-msm__has-kinds'), place);
    [].forEach.call(document.querySelectorAll('.media-modal .media-toolbar input[type=search]'), function (i) {
      if (i.__ce) { return; }
      i.__ce = true; i.placeholder = 'Search names, files, alt text';
      var w = document.createElement('span'); w.className = 'ce-msm__search'; w.innerHTML = I('search');
      i.parentNode.insertBefore(w, i); w.appendChild(i);
    });
  }

  /* Photo editing inside the picker: an "Edit photo" button on every image's details. The editor (the Studio's own) is
     fetched the first time it is used, so the picker costs nothing extra until then. */
  var editorLoading = null;
  function loadEditor() {
    if (window.CE_MEDIA_EDITOR) { return Promise.resolve(); }
    if (editorLoading) { return editorLoading; }
    window.CE_MEDIA_PICK = C.pick;
    editorLoading = new Promise(function (ok, no) {
      var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = C.editCss; document.head.appendChild(l);
      var s = document.createElement('script'); s.src = C.editJs; s.onload = function () { window.CE_MEDIA_EDITOR ? ok() : no(); }; s.onerror = no;
      document.head.appendChild(s);
    });
    editorLoading.catch(function () { editorLoading = null; });
    return editorLoading;
  }
  /* what to do in the picker once a photo is saved: a copy appears first in the library and is selected; a replaced one refreshes */
  function saved(frame, n, mode) {
    var att = wp.media.model.Attachment.get(n.id);
    att.fetch().always(function () {
      var st = frame && frame.state && frame.state(), lib = st && st.get && st.get('library'), sel = st && st.get && st.get('selection');
      if (lib && lib.add) { lib.add(att, { at: 0 }); }
      if (sel) { if (!sel.multiple) { sel.reset(); } sel.add(att); }
    });
  }
  function patchDetails() {
    var D = window.wp && wp.media && wp.media.view && wp.media.view.Attachment && wp.media.view.Attachment.Details;
    if (!D || D.prototype.__ceEdit || !C.editJs) { return; }
    var render = D.prototype.render;
    D.prototype.render = function () {
      var r = render.apply(this, arguments), m = this.model, view = this;
      try {
        var can = m.get('can') || {};
        if (m.get('type') === 'image' && /^(jpeg|png|webp|gif)$/.test(m.get('subtype') || '') && can.save !== false && !this.$('.ce-msm-edit').length) {
          var a = this.el.querySelector('.attachment-actions') || this.el.querySelector('.attachment-info');
          if (a) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'button ce-msm-edit'; b.innerHTML = I('wand-sparkles') + '<span>Edit photo</span>';
            b.addEventListener('click', function (e) {
              e.preventDefault(); e.stopPropagation();
              b.disabled = true;
              loadEditor().then(function () {
                window.CE_MEDIA_EDITOR.open(m.id, { saved: function (n, mode) { saved(view.controller, n, mode); } });
              }, function () { window.alert('The photo editor could not be loaded.'); }).then(function () { b.disabled = false; });
            });
            a.insertBefore(b, a.firstChild);
          }
        }
      } catch (e) { /* leave WordPress's details as they are */ }
      return r;
    };
    D.prototype.__ceEdit = true;
  }
  function boot() {
    document.body.classList.add('ce-msm');
    scan();
    patchDetails();
    var AB = window.wp && wp.media && wp.media.view && wp.media.view.AttachmentsBrowser;
    if (AB && !AB.prototype.__ceMsm) {
      var render = AB.prototype.render || function () { return this; };
      AB.prototype.render = function () { var r = render.apply(this, arguments); try { addChips(this); } catch (e) { /* leave WordPress's browser as it is */ } return r; };
      var ct = AB.prototype.createToolbar;
      AB.prototype.createToolbar = function () { var r = ct.apply(this, arguments); var v = this; setTimeout(function () { try { addChips(v); } catch (e) { /* ignore */ } }, 0); return r; };
      AB.prototype.__ceMsm = true;
    }
    var M = window.wp && wp.media && wp.media.view && wp.media.view.Modal;
    if (M && !M.prototype.__ceMsm) { // every picker opens through here, wherever it was created
      var open = M.prototype.open;
      M.prototype.open = function () { var r = open.apply(this, arguments); setTimeout(scan, 0); setTimeout(scan, 400); return r; };
      M.prototype.__ceMsm = true;
    }
    if (window.MutationObserver) {
      new MutationObserver(function (list) {
        for (var i = 0; i < list.length; i++) { if (list[i].addedNodes.length) { scan(); return; } }
      }).observe(document.body, { childList: true });
    }
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
