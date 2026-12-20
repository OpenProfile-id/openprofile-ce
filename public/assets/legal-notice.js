/* Optional, separately published profile legal notice.
 * Account forms and credentials are intentionally not accessed by this module.
 * The standalone page uses the same frozen payload as its referring card.
 * Authenticated persistence and /{handle}/imprint routing belong to the backend.
 */
(() => {
  'use strict';
  const M=window.OpenProfileModel, bridge=window.OpenProfileLegalNotice;
  if(!M || !bridge)return;
  const $=id=>document.getElementById(id);

  // Text stays text. Only explicit HTTP(S) URLs and email tokens become links;
  // markup, scripts, data: and javascript: are never interpreted as HTML.
  function linkedText(value) {
    const fragment=document.createDocumentFragment();
    const re=/https?:\/\/[^\s<>"']+|[A-Za-z0-9._%+\-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,63}\b/g;
    let previous=0;
    for(const match of value.matchAll(re)) {
      fragment.append(document.createTextNode(value.slice(previous,match.index)));
      const original=match[0];
      const url=/^https?:\/\//i.test(original);
      const token=url ? original.replace(/[.,;:!?\)\]\}]+$/g,'') : original;
      const safe=url ? M.safeURL(token) : 'mailto:'+encodeURIComponent(token).replace(/%40/g,'@');
      if(safe) {
        const a=document.createElement('a');a.textContent=token;a.href=safe;
        if(url){a.target='_blank';a.rel='noopener noreferrer';}
        fragment.append(a,document.createTextNode(original.slice(token.length)));
      } else fragment.append(document.createTextNode(original));
      previous=match.index+original.length;
    }
    fragment.append(document.createTextNode(value.slice(previous)));
    return fragment;
  }

  if(document.body.dataset.page==='imprint') {
    function renderPage() {
      const {payload}=bridge.getState();
      const notice=M.publicLegalNotice(payload), body=$('legal-notice-body');
      body.replaceChildren();body.hidden=!notice;
      $('legal-notice-empty').hidden=!!notice;
      $('legal-profile-name').textContent=notice ? (payload.displayName || 'Profile') : '';
      document.title=notice ? 'Legal notice · '+(payload.displayName || 'Profile')+' · OpenProfile' : 'Legal notice · OpenProfile';
      if(notice)body.append(linkedText(notice.text));
    }
    document.addEventListener('openprofile:legal-notice-change',renderPage);
    renderPage();return;
  }

  if(document.body.dataset.page!=='profile-id')return;
  const form=$('legal-notice-form'), enabled=$('legal-notice-enabled'), input=$('legal-notice-text');
  if(!form || !enabled || !input)return;
  function render() {
    const state=bridge.getState(),notice=state.legalNotice;
    enabled.checked=notice.enabled;
    enabled.setAttribute('aria-checked',String(notice.enabled));
    // Do not reset selection while the user types, or lose unsaved edits on tab switches.
    if(input.value!==notice.text)input.value=notice.text;
    const count=M.bioLength(notice.text),error=M.validateLegalNotice(notice);
    // Let people correct a stored notice without making it public or losing focus.
    $('legal-notice-fields').hidden=!notice.enabled && !error && document.activeElement!==input;
    form.querySelector('.legal-disclosure').hidden=!notice.enabled;
    $('legal-notice-count').textContent=count.toLocaleString('en-US')+' / '+M.LEGAL_NOTICE_MAX_LENGTH.toLocaleString('en-US');
    $('legal-notice-error').textContent=error;
    $('legal-notice-error').hidden=!error;
    input.toggleAttribute('required',notice.enabled);
    input.setAttribute('aria-describedby','legal-notice-hint legal-notice-count legal-notice-error');
    if(error)input.setAttribute('aria-invalid','true');else input.removeAttribute('aria-invalid');
    const status=$('legal-notice-save-status');
    status.textContent=state.pending ? (state.pending==='publish'?'Publishing… Waiting for confirmation.':'Saving draft… Waiting for confirmation.')
      : state.failed ? 'This change could not be confirmed. Save your draft again before publishing.'
      : !state.storageAvailable ? 'Browser storage is unavailable. This change has not been saved.'
      : state.dirty ? 'Unsaved changes. Your published profile stays unchanged.'
      : state.savedAt ? 'Draft saved. '+state.publicationHint : 'Draft ready. Save before publishing.';
    $('legal-notice-save').disabled=!!state.pending||state.unavailable;
    $('legal-notice-publish').disabled=!state.canPublish;
    $('legal-notice-publish').title=state.publicationHint;
    // A disabled option retains its draft text, but cannot keep a public link
    // alive once the newly disabled state is explicitly published.
    const published=state.publishedNotice;
    $('legal-notice-view-published').hidden=!published || state.unavailable;
    $('legal-notice-publication').textContent=!published
      ? (notice.enabled && !error ? 'Not published yet. Your notice is only in your draft.' : 'No legal notice published.')
      : !notice.enabled ? 'Your previous notice is still public. Publish again to remove it.'
      : published.text!==M.clean(notice.text) ? 'A previous version is public. Publish to apply your changes.'
      : 'Your legal notice is included in your published profile.';
  }
  function syncDraft() {bridge.setDraft({enabled:enabled.checked,text:input.value});}
  enabled.addEventListener('change',syncDraft);
  input.addEventListener('input',syncDraft);
  form.addEventListener('submit',event=>{event.preventDefault();bridge.save();});
  $('legal-notice-publish').addEventListener('click',()=>bridge.publish());
  // Stop native submissions before enabling fields. Existing Settings CSP also
  // blocks form-action and network requests on static hosting.
  form.querySelector('fieldset').disabled=false;
  document.addEventListener('openprofile:legal-notice-change',render);
  render();
})();
