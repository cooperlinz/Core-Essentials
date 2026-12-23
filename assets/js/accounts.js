/* Core Essentials: Users › Spam accounts. Select accounts, confirm, and delete them in small batches. */
(function () {
  'use strict';
  var box = document.querySelector('[data-acc]'); if (!box || !window.CE_ACC) { return; }
  var cfg = JSON.parse(box.getAttribute('data-acc'));
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var rows = $$('[data-acc-row]', box), page = $('[data-acc-page]', box), del = $('[data-acc-delete]', box);
  var allbar = $('[data-acc-allbar]', box), alltext = $('[data-acc-alltext]', box), allbtn = $('[data-acc-all]', box);
  var dlg = $('[data-acc-dlg]');
  if (!dlg || !rows.length) { return; }
  var everything = false, BATCH = Math.max(1, parseInt(CE_ACC.batch, 10) || 50);
  var nf = function (n) { return Number(n).toLocaleString(); };
  var plural = function (n, one, many) { return nf(n) + ' ' + (n === 1 ? one : many); };

  function chosen() { return rows.filter(function (r) { return r.checked; }).map(function (r) { return +r.value; }); }
  function count() { return everything ? cfg.total : chosen().length; }
  function refresh() {
    var n = chosen().length;
    rows.forEach(function (r) { r.closest('tr').classList.toggle('is-sel', r.checked); });
    if (page) { page.checked = n > 0 && n === rows.length; page.indeterminate = n > 0 && n < rows.length; }
    if (n < rows.length) { everything = false; }
    var c = count();
    del.disabled = c === 0;
    $('span', del).textContent = c ? 'Delete ' + plural(c, 'account', 'accounts') : 'Delete selected';
    if (allbar) {
      var show = n === rows.length && cfg.total > rows.length;
      allbar.hidden = !show;
      if (show) {
        alltext.textContent = everything ? 'All ' + plural(cfg.total, 'matching account is', 'matching accounts are') + ' selected.' : 'All ' + nf(rows.length) + ' on this page are selected.';
        allbtn.hidden = everything;
      }
    }
  }
  rows.forEach(function (r) { r.addEventListener('change', refresh); });
  if (page) { page.addEventListener('change', function () { rows.forEach(function (r) { r.checked = page.checked; }); everything = false; refresh(); }); }
  if (allbtn) { allbtn.addEventListener('click', function () { everything = true; refresh(); }); }

  function post(action, data) {
    var body = new URLSearchParams(); body.append('action', action); body.append('nonce', CE_ACC.nonce);
    Object.keys(data).forEach(function (k) {
      if (Array.isArray(data[k])) { data[k].forEach(function (v) { body.append(k + '[]', v); }); } else { body.append(k, data[k]); }
    });
    return fetch(CE_ACC.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
      return r.json().catch(function () { throw new Error('The server answered with an error (' + r.status + ').'); });
    }).then(function (j) { if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || 'The server refused the request.'); } return j.data; });
  }

  var dt = $('[data-acc-dt]', dlg), ok = $('[data-acc-ok]', dlg), prog = $('[data-acc-prog]', dlg), bar = $('[data-acc-bar]', dlg), pt = $('[data-acc-pt]', dlg);
  var acts = $('[data-acc-acts]', dlg), opts = $('.ce-acc__opts', dlg), cmts = $('[data-acc-cmts]', dlg), blk = $('[data-acc-block]', dlg), blkrow = $('[data-acc-blockrow]', dlg);
  var busy = false;
  del.addEventListener('click', function () {
    var n = count(); if (!n) { return; }
    dt.textContent = 'Delete ' + plural(n, 'account', 'accounts') + '?';
    ok.textContent = 'Delete ' + plural(n, 'account', 'accounts');
    if (cfg.block) { blkrow.hidden = false; $('[data-acc-bd]', dlg).textContent = '@' + cfg.block; }
    prog.hidden = true; opts.hidden = false; acts.hidden = false; ok.disabled = false;
    dlg.showModal();
  });
  dlg.addEventListener('cancel', function (e) { if (busy) { e.preventDefault(); } });

  function finish(msg) {
    busy = false;
    pt.textContent = msg;
    acts.hidden = false;
    acts.innerHTML = '';
    var b = document.createElement('button'); b.type = 'button'; b.className = 'ce-btn'; b.textContent = 'Done';
    b.addEventListener('click', function () { location.reload(); });
    acts.appendChild(b); b.focus();
  }
  ok.addEventListener('click', function () {
    if (busy) { return; }
    busy = true; ok.disabled = true; opts.hidden = true; acts.hidden = true; prog.hidden = false;
    bar.style.width = '0%'; pt.textContent = 'Getting ready…';
    var run = Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    var getIds = everything ? post('ce_acc_ids', { f: 1, q: cfg.q, domain: cfg.domain, role: cfg.role, from: cfg.from, to: cfg.to, quiet: cfg.quiet ? 1 : '', spam: cfg.spam ? 1 : '' }).then(function (d) { return d.ids; }) : Promise.resolve(chosen());
    var deleted = 0, skipped = 0, comments = 0, first = true;
    getIds.then(function (ids) {
      var total = ids.length, i = 0;
      function next() {
        if (i >= total) {
          bar.style.width = '100%';
          var m = 'Deleted ' + plural(deleted, 'account', 'accounts') + '.';
          if (comments) { m += ' ' + plural(comments, 'comment was', 'comments were') + ' also deleted.'; }
          if (skipped) { m += ' ' + plural(skipped, 'account was', 'accounts were') + ' skipped (staff, or accounts with posts or orders).'; }
          finish(m + ' No emails were sent.');
          return;
        }
        var chunk = ids.slice(i, i + BATCH);
        var data = { ids: chunk, run: run, label: cfg.label, comments: cmts.checked ? 1 : '' };
        if (first && cfg.block && blk.checked) { data.block = cfg.block; }
        first = false;
        post('ce_acc_delete', data).then(function (d) {
          deleted += d.deleted; comments += d.comments;
          Object.keys(d.skipped || {}).forEach(function (k) { skipped += d.skipped[k]; });
          i += chunk.length;
          bar.style.width = Math.round(100 * i / total) + '%';
          pt.textContent = 'Deleted ' + nf(deleted) + ' of ' + nf(total) + '…';
          next();
        }).catch(function (e) {
          finish('Stopped after deleting ' + plural(deleted, 'account', 'accounts') + ': ' + e.message + ' Run it again to carry on.');
        });
      }
      if (!total) { finish('There was nothing left to delete.'); return; }
      next();
    }).catch(function (e) { finish('Nothing was deleted: ' + e.message); });
  });
  refresh();
})();
