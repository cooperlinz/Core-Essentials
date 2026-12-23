/* Core Essentials: add, rename and remove passkeys on a profile. */
(function () {
  'use strict';
  var C = window.CE_PKA || {}, box = document.getElementById('ce-passkeys');
  if (!box) { return; }
  var user = box.getAttribute('data-user');
  function b2u(buf) { var s = '', b = new Uint8Array(buf); for (var i = 0; i < b.length; i++) { s += String.fromCharCode(b[i]); } return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
  function u2b(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) { s += '='; } var d = atob(s), b = new Uint8Array(d.length); for (var i = 0; i < d.length; i++) { b[i] = d.charCodeAt(i); } return b.buffer; }
  function post(action, data) {
    var fd = new FormData(); fd.append('action', action); fd.append('nonce', C.nonce); fd.append('user', user);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json().catch(function () { return { success: false, data: { message: 'Something went wrong. Try again.' } }; }); });
  }
  var status = box.querySelector('.ce-pk-status');
  function say(t) { if (status) { status.textContent = t || ''; } }

  var add = box.querySelector('.ce-pk-add');
  if (add) {
    if (window.PublicKeyCredential && window.isSecureContext) { add.hidden = false; } else { var u = box.querySelector('.ce-pk-unsupported'); if (u) { u.hidden = false; } }
    add.addEventListener('click', function () {
      add.disabled = true; say('Follow the steps from your browser or device…');
      post('ce_pk_reg_opts').then(function (r) {
        if (!r.success) {
          if (r.data && r.data.reauth) { say(r.data.message); setTimeout(function () { location.href = r.data.reauth; }, 1200); }
          throw new Error(r.data && r.data.message || 'Couldn’t start adding a passkey.');
        }
        var pk = r.data.publicKey;
        pk.challenge = u2b(pk.challenge);
        pk.user.id = u2b(pk.user.id);
        pk.excludeCredentials = (pk.excludeCredentials || []).map(function (c) { return { type: 'public-key', id: u2b(c.id) }; });
        return navigator.credentials.create({ publicKey: pk }).then(function (cred) {
          return post('ce_pk_reg', {
            ref: r.data.ref, id: cred.id,
            clientDataJSON: b2u(cred.response.clientDataJSON),
            attestationObject: b2u(cred.response.attestationObject)
          });
        });
      }).then(function (r) {
        if (!r.success) { throw new Error(r.data && r.data.message || 'The passkey couldn’t be added.'); }
        say(r.data.message); setTimeout(function () { location.reload(); }, 700);
      }).catch(function (e) {
        say(e && (e.name === 'NotAllowedError' || e.name === 'AbortError') ? 'Canceled.' : e && e.name === 'InvalidStateError' ? 'This device already has a passkey for your account.' : (e && e.message) || 'The passkey couldn’t be added.');
      }).then(function () { add.disabled = false; });
    });
  }
  box.addEventListener('click', function (e) {
    var row = e.target.closest('tr[data-id]'); if (!row) { return; }
    var id = row.getAttribute('data-id');
    if (e.target.closest('.ce-pk-del')) {
      if (!window.confirm('Remove this passkey? It will stop working for this site.')) { return; }
      post('ce_pk_del', { id: id }).then(function (r) { say(r.data && r.data.message); if (r.success) { row.remove(); } });
    } else if (e.target.closest('.ce-pk-rename')) {
      var cur = row.querySelector('.ce-pk-name').textContent, name = window.prompt('Name this passkey', cur);
      if (!name || name === cur) { return; }
      post('ce_pk_rename', { id: id, name: name }).then(function (r) { say(r.data && r.data.message); if (r.success) { row.querySelector('.ce-pk-name').textContent = name; } });
    }
  });
})();
