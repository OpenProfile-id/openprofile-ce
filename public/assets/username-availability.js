/* Progressive username feedback. Registration remains a normal server-validated POST. */
(() => {
  'use strict';
  if (typeof fetch !== 'function') return;

  const normalize = value => String(value).trim().toLowerCase();
  const reserved = new Set((Array.isArray(window.OpenProfileReservedHandles) ? window.OpenProfileReservedHandles : [])
    .filter(value => typeof value === 'string').map(normalize));
  const syntaxMessage = 'Use 3–30 lowercase letters, numbers or hyphens. Start and end with a letter or number.';
  const failureMessage = 'Availability could not be checked. You can still continue; your username will be checked when you register.';
  const invalidStates = new Set(['invalid', 'reserved', 'taken']);

  document.querySelectorAll('form[data-username-availability]').forEach(form => {
    if (form.dataset.usernameAvailabilityEnhanced === 'true') return;
    const input = form.querySelector('[data-username-input]');
    const output = form.querySelector('[data-username-status]');
    const serverErrors = form.querySelector('[data-username-server-errors]');
    if (!input || !output) return;

    let endpoint;
    try { endpoint = new URL(form.dataset.usernameAvailability, window.location.href); }
    catch (_) { return; }
    if (endpoint.origin !== window.location.origin) return;

    let timer = null;
    let activeRequest = null;
    let generation = 0;
    let lastCandidate = '';
    let lastResult = null;
    let composing = false;
    const initialCandidate = normalize(input.value);

    function show(state, message = '') {
      output.dataset.state = state;
      output.textContent = message;
      output.hidden = !message;
      if (invalidStates.has(state)) input.setAttribute('aria-invalid', 'true');
      else input.removeAttribute('aria-invalid');
      if (state === 'checking') input.setAttribute('aria-busy', 'true');
      else input.removeAttribute('aria-busy');
    }

    function localProblem(username) {
      if (!/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/.test(username)) return ['invalid', syntaxMessage];
      if (reserved.has(username)) return ['reserved', 'This username is reserved for OpenProfile.'];
      return null;
    }

    function cancel() {
      clearTimeout(timer);
      timer = null;
      if (activeRequest) {
        clearTimeout(activeRequest.timeout);
        activeRequest.done = true;
        if (activeRequest.controller) activeRequest.controller.abort();
        activeRequest = null;
      }
    }

    function current(version, username) {
      return generation === version && normalize(input.value) === username;
    }

    async function check(username, version) {
      if (!current(version, username)) return;
      const request = {controller: typeof AbortController === 'function' ? new AbortController() : null, done: false, timeout: null};
      activeRequest = request;
      request.timeout = setTimeout(() => {
        if (request.done || !current(version, username)) return;
        request.done = true;
        if (request.controller) request.controller.abort();
        if (activeRequest === request) activeRequest = null;
        show('error', failureMessage);
      }, 8000);

      try {
        const url = new URL(endpoint.href);
        url.searchParams.set('username', username);
        const options = {method: 'GET', headers: {Accept: 'application/json'}, credentials: 'omit', cache: 'no-store'};
        if (request.controller) options.signal = request.controller.signal;
        const response = await fetch(url.href, options);
        const result = await response.json();
        if (request.done || !current(version, username)) return;
        if (!result || result.username !== username || typeof result.message !== 'string') throw new Error('Unexpected availability response');

        if (response.status === 429 && result.status === 'rate_limited' && result.available === null) {
          show('rate_limited', result.message);
          return;
        }
        if (!response.ok || !['available', 'taken', 'reserved', 'invalid'].includes(result.status)
          || result.available !== (result.status === 'available')) throw new Error('Availability check failed');

        lastResult = {username, status: result.status};
        show(result.status, result.message);
      } catch (_) {
        if (!request.done && current(version, username)) show('error', failureMessage);
      } finally {
        request.done = true;
        clearTimeout(request.timeout);
        if (activeRequest === request) activeRequest = null;
      }
    }

    function schedule() {
      generation++;
      cancel();
      lastResult = null;
      lastCandidate = normalize(input.value);
      if (serverErrors) serverErrors.hidden = lastCandidate !== initialCandidate;
      if (composing || !lastCandidate) { show('idle'); return; }
      const problem = localProblem(lastCandidate);
      if (problem) { show(...problem); return; }
      show('checking', 'Checking availability…');
      const candidate = lastCandidate;
      const version = generation;
      timer = setTimeout(() => { timer = null; check(candidate, version); }, 300);
    }

    input.addEventListener('input', event => { composing = Boolean(event.isComposing); schedule(); });
    input.addEventListener('compositionstart', () => { composing = true; schedule(); });
    input.addEventListener('compositionend', () => { composing = false; schedule(); });
    input.addEventListener('change', () => { if (normalize(input.value) !== lastCandidate) schedule(); });
    input.addEventListener('blur', () => {
      input.value = normalize(input.value);
      if (input.value !== lastCandidate) schedule();
    });
    form.addEventListener('submit', event => {
      input.value = normalize(input.value);
      const problem = localProblem(input.value);
      if (problem) {
        generation++;
        cancel();
        show(...problem);
        event.preventDefault();
        input.focus();
      } else if (lastResult && lastResult.username === input.value && invalidStates.has(lastResult.status)) {
        event.preventDefault();
        input.focus();
      }
      // Pending or failed lookups never block the real server-side form validation.
    });

    form.noValidate = true;
    form.dataset.usernameAvailabilityEnhanced = 'true';
    schedule();
  });
})();
