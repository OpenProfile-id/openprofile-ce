(() => {
  'use strict';
  if (!window.isSecureContext || !window.PublicKeyCredential ||
      !navigator.credentials?.create || !navigator.credentials?.get) return;

  // Older WebAuthn browsers expose ArrayBuffers but lack the JSON helpers.
  const decode = value => Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
  const encode = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)))
    .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

  function publicKey(options, register) {
    if (register && PublicKeyCredential.parseCreationOptionsFromJSON) {
      return PublicKeyCredential.parseCreationOptionsFromJSON(options);
    }
    if (!register && PublicKeyCredential.parseRequestOptionsFromJSON) {
      return PublicKeyCredential.parseRequestOptionsFromJSON(options);
    }
    options.challenge = decode(options.challenge);
    if (register) options.user.id = decode(options.user.id);
    for (const item of options.excludeCredentials || []) item.id = decode(item.id);
    return options;
  }

  function serialize(credential) {
    if (credential.toJSON) return credential.toJSON();
    const data = credential.response;
    const response = {clientDataJSON: encode(data.clientDataJSON)};
    if (data.attestationObject) {
      response.attestationObject = encode(data.attestationObject);
      response.transports = data.getTransports?.() || [];
    } else {
      response.authenticatorData = encode(data.authenticatorData);
      response.signature = encode(data.signature);
      if (data.userHandle) response.userHandle = encode(data.userHandle);
    }
    return {type: credential.type, id: credential.id, rawId: encode(credential.rawId), response};
  }

  class PasskeyError extends Error {}

  async function post(url, body) {
    const response = await fetch(url, {
      method: 'POST', credentials: 'same-origin', redirect: 'error',
      headers: {Accept: 'application/json'}, body, cache: 'no-store'
    });
    if (response.status === 429) throw new PasskeyError('Too many attempts. Please try again later.');
    const data = await response.json();
    if (!response.ok) throw new PasskeyError(data.error || 'Refresh the page and try again.');
    return data;
  }

  for (const form of document.querySelectorAll('[data-passkey]')) {
    const register = form.dataset.passkey === 'register';
    const button = form.querySelector('button');
    const error = form.querySelector('[data-passkey-error]');
    const target = register ? form : button;
    target.addEventListener(register ? 'submit' : 'click', async event => {
      event.preventDefault();
      if (button.disabled) return;
      button.disabled = true;
      error.hidden = true;
      form.setAttribute('aria-busy', 'true');
      try {
        const start = register ? new FormData(form) : new FormData();
        if (!register) start.set('_token', form.dataset.token);
        const options = await post(register ? form.action : form.dataset.options, start);
        if (register) form.elements.current_password.value = '';
        const request = {publicKey: publicKey(options, register)};
        const credential = register ? await navigator.credentials.create(request) : await navigator.credentials.get(request);
        if (!credential) throw new PasskeyError('No passkey selected. Please try again.');
        const proof = new FormData();
        proof.set('_token', start.get('_token'));
        proof.set('credential', JSON.stringify(serialize(credential)));
        const result = await post(form.dataset.verify, proof);
        const next = new URL(result.next, location.origin);
        if (next.origin !== location.origin) throw new Error();
        location.assign(next.href);
      } catch (reason) {
        if (reason instanceof PasskeyError) error.textContent = reason.message;
        else if (reason.name === 'NotAllowedError' || reason.name === 'AbortError') {
          error.textContent = register ? 'Passkey setup was cancelled or timed out.' : 'No passkey selected. Try again or use your password.';
        } else if (reason.name === 'InvalidStateError') error.textContent = 'This device already has a passkey for your account.';
        else error.textContent = register ? 'Could not add a passkey. Please try again.' : 'Could not sign in with a passkey. Try again or use your password.';
        error.hidden = false;
      } finally {
        if (register) form.elements.current_password.value = '';
        button.disabled = false;
        form.removeAttribute('aria-busy');
      }
    });
    form.closest('[data-passkey-ui]').hidden = false;
    const unsupported = document.querySelector('[data-passkey-unsupported]');
    if (unsupported) unsupported.hidden = true;
  }
})();
