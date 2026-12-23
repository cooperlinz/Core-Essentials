/* Core Essentials: "Sign in with a passkey" on the sign-in page, and passkeys in the username field's autofill. */
(function () {
  'use strict';
  var C = window.CE_PK || {}, form = document.getElementById('loginform');
  if (!form || !window.PublicKeyCredential || !window.isSecureContext || !navigator.credentials) { return; }

  function b2u(buf) { var s = '', b = new Uint8Array(buf); for (var i = 0; i < b.length; i++) { s += String.fromCharCode(b[i]); } return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
  function u2b(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) { s += '='; } var d = atob(s), b = new Uint8Array(d.length); for (var i = 0; i < d.length; i++) { b[i] = d.charCodeAt(i); } return b.buffer; }
  function post(action, data) {
    var fd = new FormData(); fd.append('action', action);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json().catch(function () { return { success: false, data: { message: 'Something went wrong. Try again.' } }; }); });
  }

  var submit = form.querySelector('.submit');
  var wrap = document.createElement('div');
  wrap.className = 'ce-pk-wrap';
  wrap.innerHTML = '<div class="ce-or"><span>or</span></div><button type="button" class="ce-pk-btn">' + (C.icon || '') + '<span>Sign in with a passkey</span></button><p class="ce-pk-msg" role="status" aria-live="polite" hidden></p>';
  form.appendChild(wrap);
  var btn = wrap.querySelector('.ce-pk-btn'), msg = wrap.querySelector('.ce-pk-msg');
  function say(t, bad) { msg.hidden = !t; msg.textContent = t || ''; msg.classList.toggle('is-bad', !!bad); }

  var pending = null; // the autofill request, canceled when the button is used
  function start(mediation) {
    if (pending) { pending.abort(); pending = null; }
    var ctl = window.AbortController ? new AbortController() : null;
    if (mediation === 'conditional') { pending = ctl; }
    return post('ce_pk_auth_opts').then(function (r) {
      if (!r.success) { throw new Error(r.data && r.data.message || 'Passkeys are not available right now.'); }
      var pk = r.data.publicKey;
      var opts = { publicKey: { challenge: u2b(pk.challenge), rpId: pk.rpId, timeout: pk.timeout, userVerification: pk.userVerification, allowCredentials: [] } };
      if (mediation) { opts.mediation = mediation; }
      if (ctl) { opts.signal = ctl.signal; }
      return navigator.credentials.get(opts).then(function (cred) {
        if (!cred) { throw new Error(''); }
        say('Signing you in…');
        var rem = form.querySelector('#rememberme'), red = form.querySelector('[name="redirect_to"]');
        return post('ce_pk_auth', {
          ref: r.data.ref, id: cred.id,
          clientDataJSON: b2u(cred.response.clientDataJSON),
          authenticatorData: b2u(cred.response.authenticatorData),
          signature: b2u(cred.response.signature),
          userHandle: cred.response.userHandle ? b2u(cred.response.userHandle) : '',
          remember: rem && rem.checked ? '1' : '', redirect_to: red ? red.value : ''
        });
      });
    }).then(function (r) {
      if (r && r.success) { location.href = r.data.redirect; return; }
      throw new Error(r && r.data && r.data.message || 'That passkey couldn’t be used.');
    });
  }
  btn.addEventListener('click', function () {
    btn.disabled = true; say('');
    start(null).catch(function (e) {
      if (e && (e.name === 'NotAllowedError' || e.name === 'AbortError')) { say('Passkey sign-in was canceled.', false); }
      else if (e && e.message) { say(e.message, true); }
    }).then(function () { btn.disabled = false; });
  });

  // Autofill: passkeys appear in the username field's suggestions, where the browser supports it.
  var user = document.getElementById('user_login');
  if (user && PublicKeyCredential.isConditionalMediationAvailable) {
    PublicKeyCredential.isConditionalMediationAvailable().then(function (ok) {
      if (!ok) { return; }
      user.setAttribute('autocomplete', 'username webauthn');
      start('conditional').catch(function () { /* the autofill offer is silent: if this browser can't do it, the button still works */ });
    });
  }
  if (submit) { submit.after(wrap); }
})();
