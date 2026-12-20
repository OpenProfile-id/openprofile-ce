/* Profile deletion confirmation. The Symfony API must confirm deletion before local state is removed. */
(() => {
  'use strict';
  if (document.body.dataset.page !== 'profile-id') return;
  const bridge = window.OpenProfileDeletion;
  const byId = id => document.getElementById(id);
  const openButton = byId('delete-profile-open'), dialog = byId('delete-profile-dialog');
  if (!bridge || !openButton || !dialog || typeof dialog.showModal !== 'function') return;
  const form = byId('delete-profile-form'), input = byId('delete-profile-confirmation');
  const confirm = byId('delete-profile-confirm'), error = byId('delete-profile-error');
  let target = null, busy = false;
  function clearError() { error.textContent=''; error.hidden=true; input.removeAttribute('aria-invalid'); }
  function updateButton() { confirm.disabled = busy || !target || input.value !== target.confirmation; }
  function reset() { target=null;busy=false;input.value='';clearError();confirm.disabled=true; }
  function restoreFocus() {
    if (bridge.isDeleted()) byId('profile-deleted-title')?.focus();
    else openButton.focus();
  }
  openButton.addEventListener('click', () => {
    reset();
    try { target=bridge.getTarget(); } catch (_) { target=null; }
    if (!target) { openButton.disabled=true; return; }
    byId('delete-profile-confirm-word').textContent=target.confirmation;
    byId('delete-profile-confirmation-hint').textContent=target.username
      ? 'Enter your username exactly as shown. Do not enter a password.'
      : 'This profile has no username yet. Type DELETE, not a password.';
    input.disabled=false; updateButton(); dialog.showModal();
    dialog.querySelector('.dialog-actions [data-delete-cancel]').focus();
  });
  input.addEventListener('input', () => { clearError(); updateButton(); });
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !target) return;
    if (input.value !== target.confirmation) {
      error.textContent='Enter the exact text shown above to confirm deletion.';
      error.hidden=false;input.setAttribute('aria-invalid','true');input.focus();return;
    }
    busy=true;updateButton();confirm.textContent='Deleting…';
    const result=await bridge.remove(input.value, target);
    busy=false;confirm.textContent='Delete profile permanently';
    if (result.ok || result.deleted) {
      if (dialog.open) dialog.close();
      const redirect=result.redirect; reset();
      if(redirect){location.assign(redirect);return;}
      restoreFocus();return;
    }
    error.textContent=result.message;error.hidden=false;updateButton();input.focus();
  });
  dialog.querySelectorAll('[data-delete-cancel]').forEach(button => button.addEventListener('click', () => { if(!busy)dialog.close(); }));
  dialog.addEventListener('cancel', event => { if(busy)event.preventDefault(); });
  dialog.addEventListener('close', () => { reset();restoreFocus(); });
  // No outside-click dismissal: an explicit Keep profile or Escape cancels.
  window.addEventListener('pagehide', () => { if(dialog.open)dialog.close();reset(); });
  window.addEventListener('pageshow', event => { if(event.persisted)reset(); });
  document.addEventListener('openprofile:profile-state-change', () => { openButton.disabled=!bridge.canDelete(); });
  openButton.disabled=!bridge.canDelete();
})();
