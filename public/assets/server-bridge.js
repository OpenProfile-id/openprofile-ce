/* OpenProfile Symfony bridge: seeds the final frontend templates with server data
 * and synchronizes draft/published state with the Symfony API.
 */
(() => {
  'use strict';
  const boot = window.__OPENPROFILE_BOOTSTRAP__;
  const browserLocal = (() => { try { return localStorage; } catch (_) { return null; } })();
  const browserSession = (() => { try { return sessionStorage; } catch (_) { return null; } })();
  const ACTIVE_ACCOUNT_KEY = 'openprofile.workspace.account';
  const REVISION_PREFIX = 'openprofile.workspace.revision.';
  const WORKING_PREFIX = 'openprofile.workspace.working.';
  const PERSONAL_KEY = 'openprofile.frontend.v04';
  const ORG_STORE = 'openprofile.account.organizations.v2';
  const isProfileKey = key => key === PERSONAL_KEY || key.startsWith('openprofile.organization.profile.');
  const isLegacyPrivateKey = key => isProfileKey(key) || key === ORG_STORE || key === 'openprofile.account.organizations.v1';
  const storageKey = ref => ref && ref !== 'personal' ? `openprofile.organization.profile.${ref}.v1` : PERSONAL_KEY;
  const removeMatching = (storage, predicate) => {
    try {
      const keys = [];
      for (let i = 0; i < storage.length; i++) { const key = storage.key(i); if (key && predicate(key)) keys.push(key); }
      keys.forEach(key => storage.removeItem(key));
    } catch (_) { /* Browser storage is optional; server authorization still applies. */ }
  };
  const clearPrivateBrowserData = () => {
    removeMatching(browserLocal, key => isLegacyPrivateKey(key) || key === ACTIVE_ACCOUNT_KEY || key.startsWith(REVISION_PREFIX));
    removeMatching(browserSession, key => isLegacyPrivateKey(key.replace(/\.working$/, '')) || key.startsWith(WORKING_PREFIX));
  };

  // This guard also runs on the profile-creation page, whose logout form exists
  // before an account has a profile/complete workspace bootstrap.
  document.addEventListener('submit', event => {
    const form = event.target;
    try {
      const action = new URL(form.action, location.href);
      if (form.method.toLowerCase() === 'post' && action.origin === location.origin && action.pathname === '/logout') {
        clearPrivateBrowserData();
        window.OpenProfileWorkspaceStorage?.clear();
      }
    } catch (_) {}
  }, true);
  if (!boot?.serverBacked) {
    if (document.currentScript?.dataset.privateStorageCleanup === 'true') {
      removeMatching(browserLocal, isLegacyPrivateKey);
      if (document.currentScript.dataset.signedOut === 'true') clearPrivateBrowserData();
    }
    return;
  }

  const accountId = String(boot.account?.id || '');
  const accountScope = encodeURIComponent(accountId);
  const workingScope = WORKING_PREFIX + accountScope + '.';
  const workingKey = ref => workingScope + encodeURIComponent(ref || 'personal');
  const records = new Map();
  const revisions = new Map();
  let accountInvalidated = false;
  let signingOut = false;
  const revisionKey = key => REVISION_PREFIX + accountScope + '.' + encodeURIComponent(key);
  const newRevision = () => globalThis.crypto?.randomUUID?.() || Date.now().toString(36) + Math.random().toString(36).slice(2);
  const readPersistent = key => { try { return browserLocal?.getItem(key) ?? null; } catch (_) { return null; } };
  const writePersistent = (key, value) => { try { browserLocal?.setItem(key, value); } catch (_) {} };

  // Clear persistent drafts and any temporary drafts belonging to other accounts.
  const allowedWorkingKeys = new Set(Object.keys(boot.states || {}).flatMap(ref => {
    const key = workingKey(ref);
    return [key, key + '.extensionTab'];
  }));
  removeMatching(browserLocal, isLegacyPrivateKey);
  removeMatching(browserSession, key => isLegacyPrivateKey(key.replace(/\.working$/, '')) || (key.startsWith(WORKING_PREFIX) && !allowedWorkingKeys.has(key)));
  writePersistent(ACTIVE_ACCOUNT_KEY, accountId);
  const persistentAccountStored = readPersistent(ACTIVE_ACCOUNT_KEY) === accountId;

  function markRevision(key, generation, reuse = false, deleted = false) {
    let record = null;
    try { record = JSON.parse(readPersistent(revisionKey(key)) || 'null'); } catch (_) {}
    const value = reuse && record?.generation === generation
      ? JSON.stringify(record) : JSON.stringify({generation, revision:newRevision(), deleted});
    // Only opaque revision metadata survives this page. Never persist drafts,
    // published snapshots, account emails, names, photos or organization lists.
    revisions.set(key, value);
    writePersistent(revisionKey(key), value);
  }
  function validRecord(key) {
    if (accountInvalidated || signingOut) return false;
    const active = readPersistent(ACTIVE_ACCOUNT_KEY);
    if (persistentAccountStored && active !== accountId) return false;
    return true;
  }
  function staleRecord(key) {
    const current = readPersistent(revisionKey(key));
    return current !== null && current !== revisions.get(key);
  }
  const privateStorage = Object.freeze({
    getItem(key) {
      if (accountInvalidated || signingOut || (isProfileKey(key) && !validRecord(key))) return null;
      return records.get(key) ?? null;
    },
    setItem(key, value) {
      if (accountInvalidated || signingOut) throw new Error('This workspace session has ended. Reload the page to sign in.');
      value = String(value);
      records.set(key, value);
      if (isProfileKey(key)) {
        let state = null;
        try { state = JSON.parse(value); } catch (_) {}
        markRevision(key, state?.generation || null, false, state?.deleted === true);
      }
    },
    removeItem(key) {
      records.delete(key);
      if (isProfileKey(key)) markRevision(key, 'removed-' + newRevision(), false, true);
    },
    clear() { signingOut = true; records.clear(); },
    workingKey,
    isStale(key) { return staleRecord(key); },
  });
  window.OpenProfileWorkspaceStorage = privateStorage;

  function invalidateAccount() {
    if (accountInvalidated) return;
    accountInvalidated = true;
    records.clear();
    removeMatching(browserSession, key => key.startsWith(WORKING_PREFIX));
    // A different account or logout in another tab must immediately remove the
    // old account's visible data as well as preventing subsequent client writes.
    document.body?.replaceChildren();
    location.replace('/login');
  }
  function checkAccount() {
    const active = readPersistent(ACTIVE_ACCOUNT_KEY);
    if (signingOut || (persistentAccountStored && active !== accountId)) invalidateAccount();
  }
  window.addEventListener('storage', event => {
    if (event.key === null || (event.key === ACTIVE_ACCOUNT_KEY && event.newValue !== accountId)) { invalidateAccount(); return; }
    const prefix = REVISION_PREFIX + accountScope + '.';
    if (!event.key?.startsWith(prefix)) return;
    let key;
    try { key = decodeURIComponent(event.key.slice(prefix.length)); } catch (_) { return; }
    if (records.has(key) && event.newValue !== revisions.get(key)) {
      let changed = null;
      try { changed = JSON.parse(event.newValue || 'null'); } catch (_) {}
      if (changed?.deleted === true) {
        records.set(key, JSON.stringify({version:4,deleted:true,generation:changed.generation}));
        revisions.set(key, event.newValue);
      }
      // Deletion clears the editor. An ordinary update preserves this tab's
      // work and offers a private backup before loading a fresh server snapshot.
      window.dispatchEvent(new StorageEvent('storage', {key}));
    }
  });
  window.addEventListener('focus', checkAccount);
  window.addEventListener('pageshow', checkAccount);
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') checkAccount(); });

  window.OpenProfileRuntime = Object.freeze({
    baseUrl: String(boot.instance?.baseUrl || (globalThis.location?.origin || 'https://profiles.example')).replace(/\/+$/, ''),
    publicDomain: boot.instance?.publicDomain || (globalThis.location?.host || 'profiles.example'),
    instanceName: boot.instance?.name || 'OpenProfile',
  });

  document.querySelectorAll('.sidebar-address > span:nth-child(2) > span:first-child').forEach(node => {
    node.textContent = window.OpenProfileRuntime.publicDomain + '/';
  });

  function updatePublicProfileLinks(handle) {
    if (typeof handle !== 'string' || !/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/.test(handle)) return;
    const href = window.OpenProfileRuntime.baseUrl + '/' + encodeURIComponent(handle);
    document.querySelectorAll('[data-public-profile-link]').forEach(link => {
      link.href = href;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
    });
  }

  updatePublicProfileLinks(boot.states?.[boot.currentRef]?.handle);

  try {
    records.set(ORG_STORE, JSON.stringify(boot.organizations || []));
    for (const [ref, state] of Object.entries(boot.states || {})) {
      const key = storageKey(ref);
      // Symfony is the source of truth for saved state. Unsaved edits live in
      // sessionStorage and are restored separately by app.js when their base
      // revision still matches this server snapshot.
      records.set(key, JSON.stringify({
        version: 4,
        profileType: state.type,
        profileId: state.profileId,
        generation: state.generation,
        draft: state.draft,
        published: state.published,
        savedAt: state.savedAt,
      }));
      markRevision(key, state.generation || null, true);
    }
  } catch (error) {
    console.warn('OpenProfile could not seed local workspace state.', error);
  }

  let syncChain = Promise.resolve();
  async function sendState(state) {
    if (accountInvalidated || signingOut) throw new Error('This workspace session has ended. Reload the page to sign in.');
    if (!boot.api?.sync) throw new Error('Profile saving is unavailable. Reload the page and try again.');
    const response = await fetch(boot.api.sync, {
      method: 'PUT',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': boot.csrf?.profileState || '',
      },
      body: JSON.stringify(state),
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || data.ok !== true) throw new Error(data.error || 'The profile could not be saved on the server.');
    // An edited handle is only a real destination once Symfony accepts it.
    // Failed saves keep the existing published-profile link intact.
    updatePublicProfileLinks(data.handle);
    document.dispatchEvent(new CustomEvent('openprofile:server-saved', {detail: data}));
    return data;
  }

  function syncState(state) {
    // Every explicit save owns a frozen snapshot and an acknowledgement.
    // Never debounce away a draft save or resolve it before the server replies.
    const snapshot = JSON.parse(JSON.stringify(state));
    const request = syncChain.then(() => sendState(snapshot));
    syncChain = request.catch(error => {
      console.error(error);
      document.dispatchEvent(new CustomEvent('openprofile:server-error', {detail: {message: error.message}}));
    });
    return request;
  }

  async function deleteProfile() {
    const response = await fetch(boot.api.delete, {
      method: 'DELETE',
      credentials: 'same-origin',
      headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': boot.csrf?.profileDelete || ''},
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'The profile could not be deleted on the server.');
    return data;
  }

  async function uploadPhoto(file) {
    if (!boot.api?.photoUpload) throw new Error('Image uploads could not be loaded. Reload the page and try again.');
    const body = new FormData();
    body.append('photo', file);
    const response = await fetch(boot.api.photoUpload, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': boot.csrf?.profileState || ''},
      body,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || data.ok !== true || typeof data.photo !== 'string') {
      throw new Error(typeof data.error === 'string' ? data.error : 'The image could not be uploaded. Reload the page and try again.');
    }
    return data.photo;
  }

  window.OpenProfileServer = Object.freeze({boot, syncState, deleteProfile, uploadPhoto});
})();
