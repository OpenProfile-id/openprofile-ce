/* Profile export, import and instance moves.
 * This static frontend never contacts another instance. Migration endpoints,
 * signatures, redirects and ownership checks belong to the authenticated backend.
 */
(() => {
  'use strict';
  if (document.body.dataset.page !== 'profile-id') return;
  const M = window.OpenProfileModel;
  const Demo = window.OpenProfileDemo;
  const Profiles=window.OpenProfileProfiles;
  const $ = id => document.getElementById(id);
  const publicBase = () => String(window.OpenProfileRuntime?.baseUrl || (globalThis.location?.origin || 'https://profiles.example')).replace(/\/+$/, '');
  if (!M || !Demo || !$('identity-panel-portability')) return;

  const currentURL = () => {
    const state = Demo.getState();
    const draft = state?.savedDraft || state?.draft || {};
    const handle = M.single(draft.handle || 'profile');
    return publicBase() + '/' + encodeURIComponent(handle);
  };
  function renderCurrent() {
    $('portability-current-url').textContent = currentURL();
  }
  function feedback(id, message, error = false) {
    const el = $(id); if (!el) return;
    el.textContent = message || '';
    el.classList.toggle('error', !!error);
  }
  async function copy(value, label) {
    try { await navigator.clipboard.writeText(value); feedback('portability-export-feedback', label || 'Copied.'); }
    catch (_) {
      const ta = document.createElement('textarea'); ta.value = value; ta.setAttribute('readonly',''); ta.style.position='fixed'; ta.style.opacity='0'; document.body.append(ta); ta.select();
      const ok = document.execCommand('copy'); ta.remove(); feedback('portability-export-feedback', ok ? (label || 'Copied.') : 'Copy failed.');
    }
  }
  document.querySelectorAll('[data-portability-copy="current-url"]').forEach(btn => btn.addEventListener('click', () => copy(currentURL(), 'Profile URL copied.')));

  function migrationPackage() {
    const state = Demo.getState();
    const saved = M.normalize(state.savedDraft || state.draft || M.empty(Profiles?.type));
    const profileId = state.published?.payload?.id || Demo.publicDraft().id;
    return {
      format: 'openprofile-migration',
      version: 1,
      exportedAt: new Date().toISOString(),
      source: { profileUrl: currentURL(), profileId },
      profile: {
        draft: saved,
        published: state.published || null,
        savedAt: state.savedAt || null
      }
    };
  }
  $('portability-export')?.addEventListener('click', () => {
    if (Demo.getState().deleted) return;
    const pkg = migrationPackage();
    const blob = new Blob([JSON.stringify(pkg, null, 2) + '\n'], {type:'application/json;charset=utf-8'});
    const url = URL.createObjectURL(blob); const a = document.createElement('a');
    const handle = M.single(pkg.profile.draft.handle || 'profile');
    a.href = url; a.download = handle + '.openprofile.json'; document.body.append(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    feedback('portability-export-feedback', 'Migration package downloaded. Keep it private.');
  });

  let importedPackage = null;
  function resetImport(message = '') {
    importedPackage = null; $('portability-import-preview').hidden = true;
    feedback('portability-import-feedback', message, !!message);
  }
  $('portability-import-file')?.addEventListener('change', async event => {
    resetImport(); const file = event.target.files?.[0]; if (!file) return;
    if (file.size > 5 * 1024 * 1024) { resetImport('This package is larger than 5 MB.'); event.target.value=''; return; }
    try {
      const raw = JSON.parse(await file.text());
      if (raw?.format !== 'openprofile-migration' || raw?.version !== 1 || !raw?.profile?.draft) throw new Error('Unsupported migration package.');
      const draft = M.normalize(raw.profile.draft); const errors = M.validate(draft);
      if (errors.firstName || errors.lastName || errors.organizationName || errors.handle) throw new Error('This package does not contain a valid profile identity.');
      importedPackage = raw;
      $('portability-import-name').textContent = M.profileName(draft) || '—';
      $('portability-import-handle').textContent = draft.handle || '—';
      $('portability-import-id').textContent = M.single(raw?.source?.profileId || raw?.profile?.published?.payload?.id || '—');
      $('portability-import-published').textContent = raw.profile.published?.payload ? 'Included' : 'Not included';
      $('portability-import-preview').hidden = false;
      feedback('portability-import-feedback', 'Package is readable. This is a local preview only; importing is not available yet.');
    } catch (error) {
      resetImport(error?.message || 'This migration package could not be read.'); event.target.value='';
    }
  });

  document.addEventListener('openprofile:legal-notice-change', renderCurrent);
  window.addEventListener('storage', renderCurrent);
  renderCurrent();
})();
