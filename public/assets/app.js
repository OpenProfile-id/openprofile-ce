/* OpenProfile workspace, progressively enhanced.
 * Symfony persists account/profile state; JavaScript provides editing, previews and exports.
 */
(() => {
  'use strict';
  const storage = window.OpenProfileWorkspaceStorage || localStorage;
  const publicBase = () => String(window.OpenProfileRuntime?.baseUrl || (globalThis.location?.origin || 'https://profiles.example')).replace(/\/+$/, '');
  document.body.classList.add('js-enabled');
  const M = window.OpenProfileModel;
  const $ = (s, root = document) => root.querySelector(s);
  const $$ = (s, root = document) => [...root.querySelectorAll(s)];
  const text = (selector, value) => { const el = $(selector); if (el) el.textContent = value; };
  const show = (selector, on) => { const el = $(selector); if (el) el.hidden = !on; };
  const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const icon = name => '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">' + (window.OpenProfileIcons[name] || window.OpenProfileIcons.info) + '</svg>';
  const Profiles = window.OpenProfileProfiles;
  const params = new URLSearchParams(location.search);
  const PROFILE = Profiles?.current?.() || {ref:'personal',type:'person',profileId:M.ID,organization:null};
  const PROFILE_TYPE = PROFILE.type === 'organization' ? 'organization' : 'person';
  const KEY = Profiles?.storageKey?.(PROFILE.ref) || 'openprofile.frontend.v04';
  const WORK = Profiles?.workingKey?.(PROFILE.ref) || KEY + '.working';
  const MIME = M.MIME;
  const extension = format => M.EXTENSIONS[format] || format;
  const LABELS = {firstName:'First name',lastName:'Last name',nickname:'Nickname',photo:PROFILE_TYPE==='organization'?'Logo':'Photo',jobTitle:'Role',organization:'Company',legalName:'Legal name',tagline:'Tagline',industry:'Industry',location:'Location',region:'State / region',street:'Street',postalCode:'ZIP / postal code',bio:PROFILE_TYPE==='organization'?'Description':'Bio',email:'Email'};
  const PAGE = document.body.dataset.page;
  const EDITOR_SECTIONS = ['about','contact','links','extensions'];
  const SOURCE = ['card','imprint'].includes(PAGE) ? 'published'
    : window.__OPENPROFILE_BOOTSTRAP__?.source || (PAGE === 'formats' && params.get('source') === 'published' ? 'published' : 'draft');
  const FORMAT_KEYS = new Set([...Object.keys(MIME), 'qr', 'webfinger']);
  const codeFormat = FORMAT_KEYS.has(params.get('format')) ? params.get('format') : 'json';
  let savedDraft = PROFILE_TYPE === 'organization' ? M.organizationFromMeta(PROFILE.organization || {}) : M.example(), workingDraft, published = null, savedAt = null;
  let profileDeleted = false, generation = null;
  let profileStale = false, restoreStaleDraft = false;
  let storageAvailable = true, transientAvailable = true, toastTimer;
  let writePending = null, writeFailed = false, writeFailureAction = 'preserve';
  let verificationInputDirty = false;
  let photoUploadSequence = 0;
  let pgpURL = '', pgpAsset = '';
  const PGP = M.PGP;

  function readSaved() {
    const raw = storage.getItem(KEY);
    if (!raw) return;
    const state = JSON.parse(raw);
    if (state?.version !== 4) return;
    generation = state.generation || null;
    profileDeleted = state.deleted === true;
    if (profileDeleted) { savedDraft = M.empty(); published = null; savedAt = null; return; }
    savedDraft = M.normalize(PROFILE_TYPE==='organization'?{...(state.draft||{}),profileType:'organization'}:state.draft);
    savedAt = typeof state.savedAt === 'string' ? state.savedAt : null;
    // Store only the projected public snapshot, never a private draft as publication.
    published = state.published?.payload && typeof state.published.at === 'string' ? state.published : null;
  }
  try { readSaved(); } catch (_) { storageAvailable = false; }
  // Only an assigned server address, then an acknowledged save, can retain a
  // name reserved after the profile was created. Working input is never proof.
  let assignedHandle = M.single(window.__OPENPROFILE_BOOTSTRAP__?.states?.[PROFILE.ref]?.handle);
  const currentHandle = () => window.__OPENPROFILE_BOOTSTRAP__?.serverBacked === true ? assignedHandle : M.single(savedDraft.handle);
  workingDraft = M.clone(savedDraft);
  try {
    const pending = JSON.parse(sessionStorage.getItem(WORK) || 'null');
    if (!profileDeleted && pending?.draft && pending.stale === true && pending.profileId === PROFILE.profileId) {
      workingDraft = M.normalize(PROFILE_TYPE==='organization'?{...pending.draft,profileType:'organization'}:pending.draft);
      restoreStaleDraft = true;
    } else if (!profileDeleted && pending?.draft && pending.baseSavedAt === savedAt && (pending.generation || null) === generation) workingDraft = M.normalize(PROFILE_TYPE==='organization'?{...pending.draft,profileType:'organization'}:pending.draft);
    else if (profileDeleted || (pending && (pending.generation || null) !== generation)) sessionStorage.removeItem(WORK);
  } catch (_) { transientAvailable = false; }

  const publicDraft = () => M.withProofs(M.project(workingDraft,{id:PROFILE.profileId}), published?.payload?.proofs || window.__OPENPROFILE_BOOTSTRAP__?.states?.[PROFILE.ref]?.proofs);
  const currentPayload = () => profileDeleted ? null : SOURCE === 'published' ? published?.payload || null : publicDraft();
  const dirty = () => JSON.stringify(workingDraft) !== JSON.stringify(savedDraft);
  const unpublishedChanges = () => !!published && (!M.samePublication(publicDraft(),published.payload) || M.normalizeTheme(workingDraft.theme)!==M.normalizeTheme(published.theme));
  const publicationStatus = () => M.publicationState({savedDraft,published:published?.payload||null,publishedTheme:published?.theme,savedAt,currentHandle:currentHandle(),dirty:dirty()||verificationInputDirty,pending:!!writePending,failed:writeFailed,unavailable:profileDeleted||profileStale||!storageAvailable||(window.__OPENPROFILE_BOOTSTRAP__?.serverBacked===true&&typeof window.OpenProfileServer?.syncState!=='function')});
  const publicationHint = status => ({pending:'Wait for the current save to finish.',failed:'Save the draft successfully before publishing.',unsaved:'Save your changes before publishing.','save-first':'Save this draft before publishing.',invalid:'Check and save the draft before publishing.',unchanged:'Your saved public details are already published.',unavailable:'Reload the current profile before publishing.',ready:'Publish your saved public changes.'})[status.reason];

  function toast(message) {
    clearTimeout(toastTimer);
    text('#toast-message', message); show('#toast', true);
    toastTimer = setTimeout(() => show('#toast', false), 5200);
  }
  async function writeSaved(draft, publication, at, publicationAction = 'preserve') {
    if (writePending || !ensureLiveProfile()) return false;
    const snapshot=M.clone(draft),workingAtStart=JSON.stringify(workingDraft);
    const replacesWorking=JSON.stringify(snapshot)===workingAtStart;
    writePending=publicationAction;writeFailed=false;updateUI();
    try {
      if(window.__OPENPROFILE_BOOTSTRAP__?.serverBacked===true&&typeof window.OpenProfileServer?.syncState!=='function')throw new Error('Server saving is unavailable. Reload the page before saving or publishing.');
      const acknowledgement=window.OpenProfileServer?.syncState
        ? await window.OpenProfileServer.syncState({draft:snapshot,published:publication,publicationAction,savedAt:at,generation})
        : {draft:snapshot,published:publication,savedAt:at,generation};
      if(profileDeleted||profileStale||storage.isStale?.(KEY))throw new Error('This profile changed while saving. Reload the latest version before publishing.');
      if(!acknowledgement || !acknowledgement.draft || !Object.hasOwn(acknowledgement,'published'))throw new Error('The saved profile could not be confirmed. Reload the page before publishing.');
      const nextDraft=M.normalize(acknowledgement.draft);
      const nextPublished=acknowledgement.published?M.clone(acknowledgement.published):null;
      const nextAt=acknowledgement.savedAt||at,nextGeneration=acknowledgement.generation||generation;
      storage.setItem(KEY, JSON.stringify({version:4,profileType:PROFILE_TYPE,profileId:PROFILE.profileId,generation:nextGeneration,draft:nextDraft,published:nextPublished,savedAt:nextAt}));
      savedDraft=nextDraft;published=nextPublished;savedAt=nextAt;generation=nextGeneration;
      assignedHandle = M.single(nextDraft.handle);
      // Input entered during the request stays unsaved; only the click snapshot
      // was accepted by the server. Rebase that input onto the new saved revision.
      if(replacesWorking&&JSON.stringify(workingDraft)===workingAtStart){workingDraft=M.clone(savedDraft);loadForm();}
      storageAvailable = true;
      syncProfileDirectory(savedDraft);rememberWorking();
      return true;
    } catch (error) {
      writeFailed=true;writeFailureAction=publicationAction;
      toast(error instanceof Error?error.message:'This change could not be saved. Try saving your draft again.');
      return false;
    } finally {
      writePending=null;updateUI();
    }
  }
  function rememberWorking() {
    if (!ensureLiveProfile()) return;
    workingDraft.displayName=M.profileName(workingDraft);
    workingDraft.email=workingDraft.emails[0]?.address || '';
    workingDraft.visibility.email=workingDraft.emails[0]?.public===true;
    try {
      // Incomplete/invalid wallet input stays in this editor's memory only.
      // Do not persist a pasted recovery phrase or private key as a working draft.
      const transient=M.clone(workingDraft);
      transient.wallets=transient.wallets.map(w=>({...w,value:M.Wallet.parse(w.provider,w.value)?w.value:''}));
      transient.pgp=PGP.normalize(transient.pgp);
      sessionStorage.setItem(WORK, JSON.stringify({draft:transient, baseSavedAt:savedAt, generation, profileId:PROFILE.profileId}));
      transientAvailable = true;
    } catch (_) { transientAvailable = false; }
  }
  function storedRecord() { return JSON.parse(storage.getItem(KEY) || 'null'); }
  function ensureLiveProfile() {
    if (profileDeleted) return false;
    if (profileStale || storage.isStale?.(KEY)) { markProfileStale(); return false; }
    try {
      const state = storedRecord();
      if (state?.deleted === true || (state?.generation || null) !== generation || (!state && savedAt)) {
        discardProfile(); return false;
      }
      return true;
    } catch (_) { toast('Profile storage could not be checked. No change was saved.'); return false; }
  }
  function markProfileStale() {
    if (profileDeleted || profileStale) return;
    profileStale = true;
    const retained = M.clone(workingDraft);
    retained.wallets = retained.wallets.map(w => ({...w,value:M.Wallet.parse(w.provider,w.value)?w.value:''}));
    retained.pgp = PGP.normalize(retained.pgp);
    try { sessionStorage.setItem(WORK, JSON.stringify({draft:retained,baseSavedAt:savedAt,generation,profileId:PROFILE.profileId,stale:true})); } catch (_) {}
    const notice = document.createElement('section');
    notice.id = 'workspace-stale-notice'; notice.className = 'form-alert'; notice.setAttribute('role','status');
    const title = document.createElement('strong'); title.textContent = 'This profile was updated in another tab.';
    const explanation = document.createElement('p');
    explanation.textContent = 'Your unsaved edits are still available in this tab. Download a private draft copy before reloading. Reloading replaces this tab’s edits with the latest saved version.';
    const backup = document.createElement('button'); backup.type = 'button'; backup.className = 'button button-quiet'; backup.textContent = 'Download private draft';
    backup.addEventListener('click', () => {
      const body = {format:'openprofile-draft-backup',version:1,exportedAt:new Date().toISOString(),profileId:PROFILE.profileId,draft:retained};
      const url = URL.createObjectURL(new Blob([JSON.stringify(body,null,2)+'\n'],{type:'application/json;charset=utf-8'}));
      const link = document.createElement('a'); link.href = url; link.download = 'openprofile-private-draft.json'; document.body.append(link); link.click(); link.remove();
      setTimeout(() => URL.revokeObjectURL(url),1000);
    });
    const reload = document.createElement('button'); reload.type = 'button'; reload.className = 'button button-quiet'; reload.textContent = 'Reload latest saved version';
    reload.addEventListener('click', () => { try { sessionStorage.removeItem(WORK); } catch (_) {} location.reload(); });
    notice.append(title,explanation,backup,reload);
    const host = $('#main .view') || $('#main') || document.body;
    host.prepend(notice);
    // Keep the values visible for review/copy; stale writes are blocked until a
    // fresh authoritative snapshot is loaded. No ordinary save is a deletion.
    $$('#profile-form input, #profile-form textarea, #profile-form select, #profile-form button, #appearance-form input, #appearance-form button, #legal-notice-form input, #legal-notice-form textarea, #legal-notice-form button, #pgp-form input, #pgp-form textarea, #pgp-form button').forEach(el => el.disabled = true);
    updatePublicationControls();
    if (PAGE === 'formats' && (codeFormat === 'qr' || codeFormat === 'webfinger')) updateFormats();
  }
  function discardProfile() {
    profileDeleted = true;
    profileStale = false;
    $('#workspace-stale-notice')?.remove();
    savedDraft = M.empty(PROFILE_TYPE); workingDraft = M.empty(PROFILE_TYPE); published = null; savedAt = null;
    try { sessionStorage.removeItem(WORK); } catch (_) { transientAvailable = false; }
    if (pgpURL) URL.revokeObjectURL(pgpURL);
    pgpURL = ''; pgpAsset = '';
    $$('dialog[open]').forEach(dialog => dialog.close());
    // Blank profile controls and outputs rather than merely concealing old text.
    $$('#pgp-form input, #pgp-form textarea').forEach(input => { input.value = ''; });
    loadForm();
    const article = $('[data-profile-card]');
    if (article) {
      $$('[data-value], [data-card-name], [data-card-nickname], [data-card-handle], [data-card-address]', article).forEach(el => el.textContent = '');
      $$('[data-card-links], [data-card-contact-links], [data-card-wallets], [data-card-expertise], [data-card-interests]', article).forEach(el => el.replaceChildren());
      avatar($('[data-card-avatar]', article), '', '');
    }
    document.dispatchEvent(new CustomEvent('openprofile:profile-deleted'));
    updateUI();
  }
  function renderDeletedState() {
    if (!profileDeleted) return;
    text('#sidebar-name', 'No profile');
    show('.sidebar-address', false); show('.sidebar-section-label', false);
    $$('[data-profile-id]').forEach(el => el.textContent = '');
    if (['card','imprint','account','organization-new','organization'].includes(PAGE)) return;
    const host = PAGE === 'profile-id' ? $('#identity-deleted-state') : $('#main .view');
    if (!host) return;
    let notice = $('#profile-deleted-state');
    if (!notice) {
      notice = document.createElement('section');
      notice.id = 'profile-deleted-state'; notice.className = 'settings-panel profile-deleted-state';
      notice.setAttribute('aria-labelledby', 'profile-deleted-title');
      notice.innerHTML = '<span class="eyebrow">// PUBLIC PROFILE</span><h2 id="profile-deleted-title" tabindex="-1">Profile deleted.</h2><p id="profile-deleted-description">The profile, its draft and its published version have been removed from this OpenProfile instance.</p><p class="field-hint">Downloaded files and copies saved elsewhere are not affected.</p><div class="settings-actions"><a class="button button-blue" href="/profile-new">Create a personal profile</a><a class="text-link" href="/">Back to home <span aria-hidden="true">↗</span></a></div><p id="profile-deletion-storage-error" class="field-error" hidden role="alert"></p>';
      host.append(notice);
    }
    if (PAGE === 'profile-id') {
      host.hidden = false;
      $('#workspace-stale-notice')?.remove();
      for (const panel of $$('#view-profile-id [role="tabpanel"], .identity-tabs, #form-alert, #savebar')) {
        panel.hidden = true;
        panel.setAttribute('inert', '');
      }
    }
    for (const child of [...host.children]) {
      if (child === notice || child.classList.contains('page-heading')) continue;
      child.classList.add('profile-removed-content'); child.setAttribute('inert', '');
    }
    try {
      const state = storedRecord();
      if (state && !state.deleted) {
        text('#profile-deleted-title', 'This profile has changed.');
        text('#profile-deleted-description', 'Another tab started a different profile. Reload this page to view the current state. The old draft has been discarded.');
      }
    } catch (_) {}
  }
  function deletionTarget() {
    if (writePending || !ensureLiveProfile()) return null;
    const state = storedRecord();
    // Match the saved username, not a potentially unfinished replacement.
    const username = M.single(state?.draft?.handle || savedDraft.handle || workingDraft.handle);
    return {username, confirmation:username || 'DELETE', savedAt:state?.savedAt || null, generation};
  }
  async function deleteProfile(confirmation, expected) {
    if (PAGE !== 'profile-id' || writePending || !expected || !ensureLiveProfile()) return {ok:false, message:'No current profile is available to delete. Reload and review your settings.'};
    try {
      const current = deletionTarget();
      if (!current || current.confirmation !== expected.confirmation || current.savedAt !== expected.savedAt || current.generation !== expected.generation) {
        return {ok:false, message:'Your profile changed in another tab. Cancel and open this confirmation again.'};
      }
      if (confirmation !== current.confirmation) return {ok:false, message:'Enter the exact username shown above to confirm deletion.'};
      if (!window.OpenProfileServer?.deleteProfile) {
        return {ok:false, message:'The server connection is unavailable. Reload the page before trying again.'};
      }

      await window.OpenProfileServer.deleteProfile();

      // Keep only a local tombstone after the server confirms deletion. Never
      // clear unrelated account/site storage.
      const nextGeneration = M.newId('deleted');
      try {
        storage.setItem(KEY, JSON.stringify({version:4, profileType:PROFILE_TYPE, profileId:PROFILE.profileId, deleted:true, generation:nextGeneration}));
        sessionStorage.removeItem(WORK);
      } catch (_) {
        // The server has already deleted the profile. Navigation below reloads
        // authoritative state even when local browser cleanup is unavailable.
      }
      generation = nextGeneration;
      discardProfile();
      if (PROFILE_TYPE === 'organization') Profiles?.removeOrganization?.(PROFILE.ref);

      return {
        ok: true,
        redirect: PROFILE_TYPE === 'organization' ? '/editor' : '/profile-new'
      };
    } catch (error) {
      return {ok:false, message:error instanceof Error ? error.message : 'The profile could not be deleted. Please try again.'};
    }
  }
  function avatar(el, name, photo, schemaProperty='image') {
    if (!el) return;
    const safe = M.safePhoto(photo);
    el.style.backgroundImage = '';
    el.classList.toggle('has-photo', !!safe);
    el.classList.toggle('organization-avatar', PROFILE_TYPE === 'organization' || schemaProperty === 'logo');
    if (safe) {
      // Typing and visibility changes refresh the whole preview. Keep the decoded photo.
      if (el.querySelector('img')?.src === safe) return;
      const img = document.createElement('img'); img.src = safe; img.alt = '';
      if(el.closest?.('[data-profile-card]')) img.setAttribute('itemprop',schemaProperty);
      el.replaceChildren(img);
    } else {
      const initials = M.initials(name);
      if (el.textContent !== initials) el.textContent = initials;
    }
  }
  function bindExportLinks(payload) {
    $$('[data-card-qr]').forEach(a => {
      const qr = payload ? publishedQr() : null;
      if (qr) {
        a.setAttribute('href', qr.imageURL);
        a.removeAttribute('aria-disabled'); a.removeAttribute('tabindex');
        a.title = 'Open a QR code for the published profile';
      } else {
        a.removeAttribute('href'); a.setAttribute('aria-disabled', 'true'); a.setAttribute('tabindex', '-1');
        a.title = 'Publish your profile to make its QR code available';
      }
    });
    $$('[data-card-download]').forEach(a => {
      const format = a.dataset.cardDownload;
      if (!payload || !Object.hasOwn(MIME, format)) {
        a.removeAttribute('href'); a.setAttribute('aria-disabled','true');
      } else {
        // Prepare a complete file on click, including an unpublished original
        // photo when it is already present in this public projection.
        a.href = '#'; a.removeAttribute('download');
        a.removeAttribute('aria-disabled');
        a.title = 'Download .' + extension(format) + ' · ' + (SOURCE === 'published' ? 'published version' : 'current public draft');
      }
    });
  }
  // Describe exactly the visible card. Never mix a current private draft into
  // a published snapshot, and remove stale markup when no card is available.
  function updateStructuredData(payload) {
    if (PAGE !== 'card') return;
    let script = $('#profile-structured-data');
    if (!payload) { script?.remove(); return; }
    if (!script) {
      script = document.createElement('script');
      script.id = 'profile-structured-data';
      script.type = 'application/ld+json';
      document.head.append(script);
    }
    script.textContent = M.jsonldScript(payload);
  }
  function setCardMicrodataActive(article, active) {
    if (!article) return;
    const nodes = [article, ...$$('[itemprop], [itemscope], [data-schema-itemprop], [data-schema-itemscope]', article)];
    for (const el of nodes) {
      if (!active) {
        if (el.hasAttribute('itemprop')) { el.dataset.schemaItemprop = el.getAttribute('itemprop'); el.removeAttribute('itemprop'); }
        if (el.hasAttribute('itemscope')) { el.dataset.schemaItemscope = '1'; el.removeAttribute('itemscope'); }
        if (el.hasAttribute('itemtype')) { el.dataset.schemaItemtype = el.getAttribute('itemtype'); el.removeAttribute('itemtype'); }
      } else {
        if (el.dataset.schemaItemprop) { el.setAttribute('itemprop',el.dataset.schemaItemprop); delete el.dataset.schemaItemprop; }
        if (el.dataset.schemaItemscope) { el.setAttribute('itemscope',''); delete el.dataset.schemaItemscope; }
        if (el.dataset.schemaItemtype) { el.setAttribute('itemtype',el.dataset.schemaItemtype); delete el.dataset.schemaItemtype; }
      }
    }
    if (!active) {
      if (article.hasAttribute('itemid')) { article.dataset.schemaItemid = article.getAttribute('itemid'); article.removeAttribute('itemid'); }
    } else if (article.dataset.schemaItemid) {
      article.setAttribute('itemid',article.dataset.schemaItemid); delete article.dataset.schemaItemid;
    }
  }
  // The draft controls which tabs are visible. Only a published page with
  // public entries may be linked, using the assigned handle on this instance.
  function publishedSectionURL(section) {
    const url = publishedProfileURL();
    if (!url || section === 'profile') return url;
    const snapshot = published.payload;
    if (section === 'imprint') return M.publicLegalNotice(snapshot) ? url + '/imprint' : null;
    const extension = snapshot.extensions?.[section];
    if (extension?.enabled !== true) return null;
    let hasEntries;
    if (section === 'team') hasEntries = M.teamEntries(snapshot).length > 0;
    else if (section === 'wallet') hasEntries = M.publicWallets(snapshot).length > 0;
    else if (section === 'career') hasEntries = ['experience','education','skills','certifications','awards'].some(key => extension[key]?.length);
    else hasEntries = extension.items?.length > 0;
    return hasEntries ? url + '/' + section : null;
  }
  function setPreviewLink(link, url) {
    if (!link) return;
    if (url) {
      link.href = url;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.removeAttribute('aria-disabled');
    } else {
      link.removeAttribute('href');
      link.removeAttribute('target');
      link.removeAttribute('rel');
      link.setAttribute('aria-disabled', 'true');
    }
  }
  // Updates the existing card nodes. The article and its layout are in each HTML file.
  function updateCard(payload) {
    updateStructuredData(payload);
    const legal=M.publicLegalNotice(payload);
    $$('[data-card-legal-notice]').forEach(el=>{el.hidden=!legal;});
    $$('[data-legal-notice-link]').forEach(a => setPreviewLink(a, legal && publishedSectionURL('imprint')));
    setPreviewLink($('#legal-notice-view-published'), publishedSectionURL('imprint'));
    const article = $('[data-profile-card]');
    if (!article) return;
    setCardMicrodataActive(article, Boolean(payload));
    article.hidden = !payload;
    if (!payload) window.OpenProfileProofs?.mount(article,null);
    let empty = $('.empty-card-message');
    if (!payload) {
      const interests = $('[data-card-interests]', article); if (interests) interests.replaceChildren();
      const interestSection = $('[data-card-section="interests"]', article); if (interestSection) interestSection.hidden = true;
      if (!empty) {
        empty = document.createElement('p'); empty.className = 'empty-card-message';
        article.after(empty);
      }
      empty.textContent = profileDeleted ? 'This profile is no longer available.' : 'No published version is available. Your private draft has not been substituted.';
      empty.hidden = false;
      renderCardPgp(article,null);
      bindExportLinks(null);
      return;
    }
    if (empty) empty.hidden = true;
    const org = payload.profileType === 'organization';
    article.setAttribute('aria-label', (org ? 'Organization profile for ' : 'Profile card for ') + (payload.displayName || (org?'Organization':'Your name')));
    article.setAttribute('itemtype', org ? 'https://schema.org/Organization' : 'https://schema.org/Person');
    const profileURL = payload.url || (publicBase() + '/' + (payload.handle || 'your-name'));
    article.setAttribute('itemid', profileURL);
    const schemaURL = $('[data-schema-profile-url]', article); if (schemaURL) schemaURL.href = profileURL;
    const schemaID = $('[data-schema-identifier]', article); if (schemaID) schemaID.content = payload.id || '';
    const schemaIsic = $('[data-schema-isic-v4]', article); if (schemaIsic) { const code=org&&payload.industry?.isicV4?String(payload.industry.isicV4):''; schemaIsic.content=code; schemaIsic.hidden=!code; if(org&&code)schemaIsic.setAttribute('itemprop','isicV4');else schemaIsic.removeAttribute('itemprop'); }
    const schemaGiven = $('[data-schema-given-name]', article); if (schemaGiven) {schemaGiven.content = org ? '' : (payload.firstName || ''); if(org)schemaGiven.removeAttribute('itemprop');else schemaGiven.setAttribute('itemprop','givenName');}
    const schemaFamily = $('[data-schema-family-name]', article); if (schemaFamily) {schemaFamily.content = org ? '' : (payload.lastName || ''); if(org)schemaFamily.removeAttribute('itemprop');else schemaFamily.setAttribute('itemprop','familyName');}
    const typeLabel = $('[data-card-profile-type]', article);
    if (typeLabel) { typeLabel.hidden = !org; typeLabel.textContent = 'Organization'; }
    const nameTarget = $('[data-card-name-text]', article) || $('[data-card-name]', article);
    if (nameTarget) nameTarget.textContent = payload.displayName || (org?'Organization':'Your name');
    text('[data-card-handle]', '/' + (payload.handle || 'your-name'));
    text('[data-card-address]', publicBase().replace(/^https?:\/\//,'') + '/' + (payload.handle || 'your-name'));
    avatar($('[data-card-avatar]'), payload.displayName, payload.photo, org?'logo':'image');
    $$('[data-card-field]').forEach(el => {
      const key = el.dataset.cardField;
      const value = key === 'location' ? M.addressText(payload.location) : key === 'industry' ? M.industryName(payload.industry) : payload[key];
      el.hidden = !value;
      const out = $('[data-value]', el) || el;
      out.textContent = value || '';
      if (key === 'organization' && !org && value) {
        const url = M.organizationProfileURL(payload.organizationProfile);
        if (url) {
          const link = document.createElement('a');
          link.className = 'organization-profile-link';
          link.href = url;
          link.textContent = value;
          link.setAttribute('itemprop', 'url');
          out.replaceChildren(link);
        }
      }
    });
    const roleCompany = $('[data-card-role-company]', article);
    if (roleCompany) {
      const role = $('[data-card-field="jobTitle"]', roleCompany);
      const company = $('[data-card-field="organization"]', roleCompany);
      const separator = $('[data-role-company-separator]', roleCompany);
      const hasRole = !org && Boolean(role && !role.hidden);
      const hasCompany = !org && Boolean(company && !company.hidden);
      roleCompany.hidden = !hasRole && !hasCompany;
      if(role){if(org)role.removeAttribute('itemprop');else role.setAttribute('itemprop','jobTitle');}
      if(company){if(org){company.removeAttribute('itemprop');company.removeAttribute('itemscope');company.removeAttribute('itemtype');}else{company.setAttribute('itemprop','worksFor');company.setAttribute('itemscope','');company.setAttribute('itemtype','https://schema.org/Organization');}}
      if (separator) separator.hidden = !(hasRole && hasCompany);
    }
    const orgMeta=$('[data-card-organization-meta]',article);
    if(orgMeta){const tagline=$('[data-card-field="tagline"]',orgMeta),industry=$('[data-card-field="industry"]',orgMeta),separator=$('[data-org-meta-separator]',orgMeta);if(tagline){if(org)tagline.setAttribute('itemprop','slogan');else tagline.removeAttribute('itemprop');}if(industry)industry.removeAttribute('itemprop');const hasTagline=org&&Boolean(tagline&&!tagline.hidden),hasIndustry=org&&Boolean(industry&&!industry.hidden);orgMeta.hidden=!hasTagline&&!hasIndustry;if(separator)separator.hidden=!(hasTagline&&hasIndustry);}
    const legalNameRow=$('[data-card-organization-legal]',article);if(legalNameRow){const value=$('[data-value]',legalNameRow);const shown=org&&Boolean(payload.legalName);legalNameRow.hidden=!shown;if(org)legalNameRow.setAttribute('itemprop','legalName');else legalNameRow.removeAttribute('itemprop');if(value)value.textContent=shown?payload.legalName:'';}
    const location = payload.location || {};
    const schemaAddress = {
      '[data-schema-street]': location.street || '',
      '[data-schema-postal]': location.postalCode || '',
      '[data-schema-city]': location.city || '',
      '[data-schema-region]': location.region || '',
      '[data-schema-country]': location.country || ''
    };
    for (const [selector,value] of Object.entries(schemaAddress)) {
      const node = $(selector, article); if (node) node.content = value;
    }
    const contactLinks = [], socialLinks = [];
    for (const email of M.publicEmails(payload)) contactLinks.push({url:M.emailURL(email.address), label:email.address, tag:email.label, icon:'mail', schemaProperty:'email'});
    for (const n of M.publicPhones(payload)) {
      const parts = n.number.split(/(?:ext\.?|x|;ext=)\s*/i);
      const base = parts[0].replace(/[^+\d*#]/g,'');
      const ext = parts[1]?.replace(/[^\d]/g,'');
      contactLinks.push({url:'tel:' + base + (ext ? ';ext=' + ext : ''), label:n.number, tag:n.label, icon:'phone', schemaProperty:'telephone'});
    }
    for (const l of payload.links || []) {
      const safe = M.safeURL(l.url); if (!safe) continue;
      const host = new URL(safe).hostname;
      const siteIcon = host === 'linkedin.com' || host.endsWith('.linkedin.com') ? 'linkedin' : host === 'github.com' || host.endsWith('.github.com') ? 'github' : 'globe';
      socialLinks.push({...l, url:safe, icon:siteIcon, external:true, schemaSubjectOf:true});
    }
    const expertiseSection = $('[data-card-section="expertise"]', article);
    const expertiseContainer = $('[data-card-expertise]', article);
    if(expertiseContainer){expertiseContainer.replaceChildren();for(const topic of (Array.isArray(payload.expertise)?payload.expertise:[])){const item=document.createElement('span');item.className='card-expertise-item';item.textContent=topic;if(org)item.setAttribute('itemprop','knowsAbout');expertiseContainer.append(item);} }
    if(expertiseSection)expertiseSection.hidden=!org||!Array.isArray(payload.expertise)||payload.expertise.length===0;
    const interestsSection = $('[data-card-section="interests"]', article);
    const interestsContainer = $('[data-card-interests]', article);
    const interests = M.interestEntries(payload);
    if(interestsContainer){interestsContainer.replaceChildren();for(const interest of interests){const item=document.createElement('span');item.className='card-expertise-item';item.textContent=interest.name;interestsContainer.append(item);}}
    if(interestsSection)interestsSection.hidden=interests.length===0;
    const addressSection = $('[data-card-section="address"]', article);
    const contactSection = $('[data-card-section="contact"]', article);
    const socialSection = $('[data-card-section="links"]', article);
    const pgpSection = $('[data-card-section="pgp"]', article);
    renderCardPgp(article,PGP.fromPayload(payload));
    const walletEntries = M.publicWallets(payload);
    if (contactSection && socialSection) {
      // Standalone card: headings and sections live in the card template. Render only
      // the already-public payload, including for frozen published snapshots.
      renderCardLinks($('[data-card-contact-links]', article), contactLinks);
      renderCardLinks($('[data-card-links]', article), socialLinks);
      const hasAddress = Boolean(M.addressText(payload.location));
      if (addressSection) addressSection.hidden = !hasAddress;
      // Keep Contact visible when it also contains the address.
      contactSection.hidden = contactLinks.length === 0 && !(hasAddress && !addressSection);
      socialSection.hidden = socialLinks.length === 0;
      const sections = $('.card-sections', article);
      if (sections) sections.hidden = [expertiseSection, interestsSection, addressSection, contactSection, socialSection, pgpSection]
        .filter(Boolean).every(section => section.hidden);
    } else {
      // Preserve the editor's existing live-preview layout.
      renderCardLinks($('[data-card-links]', article), [...contactLinks, ...socialLinks]);
    }
    const careerEnabled=!org&&payload.extensions?.career?.enabled===true;
    const walletEnabled=payload.extensions?.wallet?.enabled===true || (!payload.extensions?.wallet && walletEntries.length>0);
    const teamCount=M.teamEntries(payload).length;
    const publicExtensions={career:careerEnabled,wallet:walletEnabled,projects:payload.extensions?.projects?.enabled===true,publications:payload.extensions?.publications?.enabled===true,services:payload.extensions?.services?.enabled===true,team:teamCount>0};
    const extensionTabs=$('[data-profile-extension-tabs]',article);
    if(extensionTabs){
      extensionTabs.hidden=!Object.values(publicExtensions).some(Boolean);
      const profileLink=$('[data-profile-extension-link="profile"]',extensionTabs);
      setPreviewLink(profileLink, publishedSectionURL('profile'));
      for(const [kind,on] of Object.entries(publicExtensions)){
        const link=$('[data-profile-extension-link="'+kind+'"]',extensionTabs);if(!link)continue;link.hidden=!on;
        if(kind==='team'){const count=$('[data-team-tab-count]',link);if(count){count.textContent=teamCount?String(teamCount):'';count.hidden=teamCount===0;}}
        setPreviewLink(link, on && publishedSectionURL(kind));
      }
    }
    window.OpenProfileProofs?.mount(article,payload);
    bindExportLinks(payload);
  }
  function renderCardPgp(article, key) {
    const section = $('[data-card-section="pgp"]', article);
    if(!section)return;
    section.hidden=!key;
    if(!key){
      if(pgpURL)URL.revokeObjectURL(pgpURL);pgpURL='';pgpAsset='';
      $('[data-pgp-key-text]',section)?.replaceChildren();
      const download=$('[data-pgp-download]',section);download?.removeAttribute('href');
      return;
    }
    const fingerprint=$('[data-pgp-fingerprint]',section);
    if(fingerprint)fingerprint.textContent=PGP.fingerprintText(key.fingerprint);
    const code=$('[data-pgp-key-text]',section);if(code)code.textContent=key.armored;
    if(pgpAsset!==key.armored){
      if(pgpURL)URL.revokeObjectURL(pgpURL);
      pgpURL=URL.createObjectURL(new Blob([key.armored],{type:PGP.MIME}));pgpAsset=key.armored;
    }
    const a=$('[data-pgp-download]',section);
    if(a){a.href=pgpURL;a.download=(currentPayload()?.handle||'profile')+'.asc';}
    const copy=$('[data-pgp-copy]',section);if(copy)copy.onclick=()=>copyText(key.fingerprint,'PGP fingerprint copied.');
  }
  function renderCardWallets(container, entries) {
    if(!container)return;
    container.replaceChildren();
    for(const w of entries){
      const row=document.createElement('div');row.className='card-wallet';row.dataset.walletProvider=w.provider;
      const body=document.createElement(w.url?'a':'div');body.className='card-wallet-main';
      if(w.url){body.href=w.url;body.target='_blank';body.rel='ugc nofollow noopener noreferrer';}
      const mark=document.createElement('span');mark.className='wallet-provider-mark';mark.setAttribute('aria-hidden','true');mark.textContent=M.Wallet.PROVIDERS[w.provider].mark;
      const info=document.createElement('span');info.className='card-wallet-info';
      const name=document.createElement('strong');name.textContent=w.label;
      const detail=document.createElement('span');detail.className=w.address?'wallet-address':'wallet-link-detail';
      detail.textContent=w.address||(w.provider==='paypal'?'paypal.me/'+new URL(w.url).pathname.split('/').at(-1):w.url.replace(/^https:\/\/(www\.)?/,''));
      info.append(name,detail);
      if(w.address){const network=document.createElement('small');network.textContent='Bitcoin mainnet';network.className='wallet-network';info.append(network);}
      body.append(mark,info);
      if(w.url){const arrow=document.createElement('span');arrow.innerHTML=icon('arrow-up-right');arrow.className='wallet-link-arrow';body.append(arrow);}
      row.append(body);
      if(w.address){
        const copy=document.createElement('button');copy.type='button';copy.className='wallet-copy';
        copy.setAttribute('aria-label','Copy Bitcoin receiving address');copy.innerHTML=icon('copy')+'<span>Copy address</span>';
        copy.addEventListener('click',()=>copyText(w.address,'Bitcoin address copied. Check the recipient before sending.'));
        row.append(copy);
      }
      container.append(row);
    }
  }
  function renderCardLinks(container, links) {
    if (!container) return;
    container.replaceChildren();
    container.hidden = links.length === 0;
    for (const l of links) {
      const a = document.createElement('a'); a.className = 'card-link'; a.href = l.url;
      if (l.external) { a.target = '_blank'; a.rel = (l.schemaSubjectOf ? 'me ' : '') + 'ugc nofollow noopener noreferrer'; }
      if (l.schemaSubjectOf) {
        a.setAttribute('data-card-website-link','');
        a.setAttribute('itemprop','subjectOf');
        a.setAttribute('itemscope','');
        a.setAttribute('itemtype','https://schema.org/WebPage');
        const meta = document.createElement('meta'); meta.setAttribute('itemprop','url'); meta.content = l.url; a.append(meta);
      }
      const leading = document.createElement('span'); leading.innerHTML = icon(l.icon); while (leading.firstChild) a.append(leading.firstChild);
      const body = document.createElement('span');
      if (l.schemaSubjectOf) body.setAttribute('data-card-link-label','');
      const value = document.createElement('span'); value.textContent = l.label;
      if (l.schemaProperty) value.setAttribute('itemprop',l.schemaProperty);
      if (l.schemaSubjectOf) value.setAttribute('itemprop','name');
      body.append(value);
      if (l.tag) {
        const label = document.createElement('small'); label.className = 'phone-link-label';
        label.textContent = l.tag; body.append(label);
      }
      a.append(body);
      const trailing = document.createElement('span'); trailing.innerHTML = icon('arrow-up-right'); while (trailing.firstChild) a.append(trailing.firstChild);
      container.append(a);
    }
  }
  function visibilityMarkup(on) { return icon(on ? 'eye' : 'eye-off') + '<span class="visibility-word">' + (on ? 'public' : 'private') + '</span>'; }
  function renderEntryVisibility(button, on, label) {
    button.setAttribute('aria-pressed', String(on));
    if (label) button.setAttribute('aria-label', 'Make ' + label + (on ? ' private' : ' public'));
    button.innerHTML = visibilityMarkup(on);
  }
  // Replacing a long list resets its scroll position in WebKit. Keep the row and its button mounted.
  function toggleEntryVisibility(button, entry, commit, label) {
    if (!entry || button.disabled) return;
    const previous = entry.public;
    entry.public = !previous;
    if (commit() === false) {
      entry.public = previous;
      return;
    }
    renderEntryVisibility(button, entry.public, label);
    if (document.activeElement !== button) button.focus({preventScroll:true});
  }
  function updateVisibility() {
    $$('[data-visibility]').forEach(b => {
      const on = workingDraft.visibility[b.dataset.visibility];
      b.setAttribute('aria-pressed', String(on)); b.innerHTML = visibilityMarkup(on);
      b.title = on ? 'Public. Click to make private.' : 'Private. Click to make public.';
      b.setAttribute('aria-label', 'Make ' + (LABELS[b.dataset.visibility] || b.dataset.visibility).toLowerCase() + (on ? ' private' : ' public'));
    });
    show('[data-visibility=photo]', !!workingDraft.photo);
    show('#remove-photo', !!workingDraft.photo);
    $$('.photo-copy [data-action=upload-photo]').forEach(b => b.textContent = workingDraft.photo ? (PROFILE_TYPE==='organization'?'Change logo':'Change photo') : (PROFILE_TYPE==='organization'?'Add organization logo':'Add profile photo'));
  }
  function updateRowOrder(row, kind, entries, index) {
    row.dataset.reorderKind = kind;
    row.dataset.reorderId = entries[index].id;
    $$('[data-row-move]', row).forEach(button => {
      const direction = button.dataset.rowMove;
      button.disabled = direction === 'up' ? index === 0 : index === entries.length - 1;
      button.setAttribute('aria-label', 'Move ' + kind + ' ' + (index + 1) + ' ' + direction);
    });
  }
  function moveRow(button) {
    const row = button.closest('[data-reorder-kind]');
    const kind = row?.dataset.reorderKind;
    const lists = {email:workingDraft.emails, phone:workingDraft.phones, link:workingDraft.links};
    const renderers = {email:updateEmails, phone:updatePhones, link:updateLinks};
    if (!Object.hasOwn(lists, kind)) return;
    const entries = lists[kind], index = entries.findIndex(entry => entry.id === row.dataset.reorderId);
    const direction = button.dataset.rowMove;
    const target = index + (direction === 'up' ? -1 : direction === 'down' ? 1 : 0);
    if (button.disabled || index < 0 || target === index || target < 0 || target >= entries.length) return;
    // Move the existing record. Its stable ID, values and visibility travel
    // together, including input that has not been saved yet.
    const [entry] = entries.splice(index, 1);
    entries.splice(target, 0, entry);
    clearErrors(); rememberWorking(); renderers[kind](); updateUI();
    const movedRow = $$('[data-reorder-kind="' + kind + '"]').find(node => node.dataset.reorderId === entry.id);
    let next = movedRow && $('[data-row-move="' + direction + '"]', movedRow);
    if (!next || next.disabled) next = movedRow && $('[data-row-move]:not([disabled])', movedRow);
    next?.focus({preventScroll:true});
  }
  function updateLinks() {
    const list = $('#link-list'); if (!list) return;
    const template = $('#link-row-template');
    list.replaceChildren();
    workingDraft.links.forEach((link, index) => {
      const row = template.content.firstElementChild.cloneNode(true);
      row.dataset.linkRow = index;
      updateRowOrder(row, 'link', workingDraft.links, index);
      const label = $('label', row); label.htmlFor = 'link-label-' + index;
      label.innerHTML = icon('link') + ' Link ' + (index + 1);
      for (const key of ['label','url']) {
        const input = $('[data-link-key=' + key + ']', row);
        input.id = 'link-' + key + '-' + index; input.dataset.linkIndex = index;
        input.value = link[key]; input.setAttribute('aria-label', (key === 'label' ? 'Label' : 'URL') + ' for link ' + (index + 1));
      }
      const toggle = $('[data-link-toggle]', row); toggle.dataset.linkToggle = index;
      toggle.setAttribute('aria-label','Make link ' + (index + 1) + (link.public ? ' private' : ' public'));
      toggle.setAttribute('aria-pressed',String(link.public)); toggle.innerHTML = visibilityMarkup(link.public);
      const remove = $('[data-link-remove]', row); remove.dataset.linkRemove = index;
      remove.setAttribute('aria-label','Remove link ' + (index + 1));
      const error = $('[data-error]', row); error.dataset.error = 'link' + index; error.id = 'error-link' + index;
      list.append(row);
    });
    text('#link-count', workingDraft.links.length + ' of ' + M.MAX_LINKS);
    if ($('#add-link')) $('#add-link').disabled = workingDraft.links.length >= M.MAX_LINKS;
  }
  function updateExpertise() {
    const list=$('#expertise-list'),template=$('#expertise-row-template');
    if(!list||!template)return;
    list.replaceChildren();
    workingDraft.expertise.forEach((entry,index)=>{
      const row=template.content.firstElementChild.cloneNode(true);row.dataset.expertiseRow=index;
      const heading=$('[data-expertise-heading]',row);heading.textContent='Expertise '+(index+1);heading.htmlFor='expertise-name-'+index;
      const input=$('[data-expertise-key="name"]',row);input.id='expertise-name-'+index;input.name='expertise['+index+'][name]';input.dataset.expertiseIndex=index;input.value=entry.name;
      const toggle=$('[data-expertise-toggle]',row);toggle.dataset.expertiseToggle=index;toggle.setAttribute('aria-pressed',String(entry.public));toggle.setAttribute('aria-label','Make expertise '+(index+1)+(entry.public?' private':' public'));toggle.innerHTML=visibilityMarkup(entry.public);
      const remove=$('[data-expertise-remove]',row);remove.dataset.expertiseRemove=index;remove.setAttribute('aria-label','Remove expertise '+(index+1));
      const error=$('[data-error]',row);error.dataset.error='expertise'+index;error.id='error-expertise'+index;
      list.append(row);
    });
    text('#expertise-count',workingDraft.expertise.length+' of '+M.MAX_EXPERTISE);
    if($('#add-expertise'))$('#add-expertise').disabled=workingDraft.expertise.length>=M.MAX_EXPERTISE;
  }

  function updateEmails() {
    const list=$('#email-list'),template=$('#email-row-template');
    if(!list||!template)return;
    list.replaceChildren();
    workingDraft.emails.forEach((email,index)=>{
      const row=template.content.firstElementChild.cloneNode(true);
      row.dataset.emailRow=index;
      updateRowOrder(row, 'email', workingDraft.emails, index);
      const heading=$('[data-email-heading]',row);heading.textContent='Email '+(index+1);heading.htmlFor='email-address-'+index;
      for(const key of ['label','address']){
        const field=$('[data-email-key='+key+']',row);
        field.id='email-'+key+'-'+index;field.dataset.emailIndex=index;
        field.name='emails['+index+']['+key+']';field.value=email[key];
        field.setAttribute('aria-label',(key==='label'?'Type':'Address')+' for email '+(index+1));
      }
      const toggle=$('[data-email-toggle]',row);toggle.dataset.emailToggle=index;
      toggle.setAttribute('aria-pressed',String(email.public));toggle.innerHTML=visibilityMarkup(email.public);
      toggle.setAttribute('aria-label','Make email '+(index+1)+(email.public?' private':' public'));
      const remove=$('[data-email-remove]',row);remove.dataset.emailRemove=index;remove.setAttribute('aria-label','Remove email '+(index+1));
      const error=$('[data-error]',row);error.dataset.error='email'+index;error.id='error-email'+index;
      list.append(row);
    });
    text('#email-count',workingDraft.emails.length+' of '+M.MAX_EMAILS);
    if($('#add-email'))$('#add-email').disabled=workingDraft.emails.length>=M.MAX_EMAILS;
  }
  function updatePhones() {
    const list = $('#phone-list'), template = $('#phone-row-template');
    if (!list || !template) return;
    list.replaceChildren();
    workingDraft.phones.forEach((phone,index) => {
      const row = template.content.firstElementChild.cloneNode(true);
      row.dataset.phoneRow = index;
      updateRowOrder(row, 'phone', workingDraft.phones, index);
      const heading = $('[data-phone-heading]',row); heading.textContent = 'Phone ' + (index+1);
      for (const key of ['label','number']) {
        const field = $('[data-phone-key=' + key + ']',row);
        field.id = 'phone-' + key + '-' + index; field.dataset.phoneIndex = index;
        field.name = 'phones[' + index + '][' + key + ']'; field.value = phone[key];
        field.setAttribute('aria-label',(key==='label' ? 'Type' : 'Number')+' for phone '+(index+1));
      }
      heading.htmlFor = 'phone-number-' + index;
      const toggle = $('[data-phone-toggle]',row); toggle.dataset.phoneToggle = index;
      toggle.setAttribute('aria-pressed',String(phone.public)); toggle.innerHTML = visibilityMarkup(phone.public);
      toggle.setAttribute('aria-label','Make phone '+(index+1)+(phone.public ? ' private' : ' public'));
      const remove = $('[data-phone-remove]',row); remove.dataset.phoneRemove = index;
      remove.setAttribute('aria-label','Remove phone '+(index+1));
      const err=$('[data-error]',row);err.dataset.error='phone'+index;err.id='error-phone'+index;
      list.append(row);
    });
    text('#phone-count',workingDraft.phones.length+' of '+M.MAX_PHONES);
    if ($('#add-phone')) $('#add-phone').disabled = workingDraft.phones.length >= M.MAX_PHONES;
  }
  function walletVisibilityLabel(wallet, index) {
    return (M.Wallet.PROVIDERS[wallet.provider]?.name || 'Unknown service') + ' entry ' + (index + 1);
  }
  function updateWalletRow(row, wallet, index) {
    // Share the Links & Social row pattern; each entry owns its service selector.
    // Keep IDs, values and visibility intact when the list is rebuilt.
    row.dataset.walletRow = index;
    const provider = M.Wallet.PROVIDERS[wallet.provider] || {
      name:'Unknown service', field:'Receiving details',
      hint:'Choose a supported service for this entry.', placeholder:''
    };
    const select = $('[data-wallet-provider-select]', row);
    select.id = 'wallet-provider-' + index;
    select.name = 'wallets[' + index + '][provider]';
    select.dataset.walletProviderSelect = index;
    select.value = wallet.provider;
    select.setAttribute('aria-label', 'Service for payment method ' + (index + 1));
    $('[data-wallet-heading]', row).htmlFor = select.id;
    $('[data-wallet-number]', row).textContent = 'Payment method ' + (index + 1);
    const input = $('[data-wallet-value]', row);
    input.id = 'wallet-value-' + index;
    input.name = 'wallets[' + index + '][value]';
    input.dataset.walletValue = index;
    input.value = wallet.value;
    input.placeholder = provider.placeholder;
    input.setAttribute('inputmode', wallet.provider === 'bitcoin' ? 'text' : 'url');
    const label = $('[data-wallet-label]', row);
    label.htmlFor = input.id;
    label.textContent = provider.field + ' for payment method ' + (index + 1);
    const hint = $('[data-wallet-hint]', row);
    hint.id = 'wallet-hint-' + index;
    hint.textContent = provider.hint;
    input.setAttribute('aria-describedby', hint.id);
    const toggle = $('[data-wallet-toggle]', row);
    toggle.dataset.walletToggle = index;
    renderEntryVisibility(toggle, wallet.public, walletVisibilityLabel(wallet, index));
    const remove = $('[data-wallet-remove]', row);
    remove.dataset.walletRemove = index;
    remove.setAttribute('aria-label', 'Remove ' + provider.name + ' entry ' + (index + 1));
    const error = $('[data-error]', row);
    error.dataset.error = 'wallet' + index;
    error.id = 'error-wallet' + index;
  }
  function updateWallets() {
    const list = $('#wallet-list'), template = $('#wallet-row-template');
    if (!list || !template) return;
    list.replaceChildren();
    workingDraft.wallets.forEach((wallet, index) => {
      const row = template.content.firstElementChild.cloneNode(true);
      updateWalletRow(row, wallet, index);
      list.append(row);
    });
    show('#wallet-empty', workingDraft.wallets.length === 0);
    text('#wallet-count', workingDraft.wallets.length + ' of ' + M.Wallet.MAX_WALLETS);
    if ($('#add-wallet')) $('#add-wallet').disabled = workingDraft.wallets.length >= M.Wallet.MAX_WALLETS;
  }
  function updateProfileTypeUI() {
    const org=PROFILE_TYPE==='organization';
    $$('[data-person-only]').forEach(el=>{if(org)el.hidden=true;else if(!el.hasAttribute('data-extension-panel'))el.hidden=false;});
    $$('[data-organization-only]').forEach(el=>{if(!org)el.hidden=true;else if(!el.hasAttribute('data-extension-panel'))el.hidden=false;});
    const imageAction=$('[data-profile-image-action]');if(imageAction)imageAction.textContent=workingDraft.photo?(org?'Change logo':'Change photo'):(org?'Add organization logo':'Add profile photo');
    const imageHint=$('[data-profile-image-hint]');if(imageHint)imageHint.textContent=org?'Square image (1:1). JPG, PNG or WebP, up to 4 MB. Or use the organization initials.':'Square image (1:1). JPG, PNG or WebP, up to 4 MB. Or just your initials.';
    const upload=$('#avatar-upload');if(upload)upload.setAttribute('aria-label',org?'Choose organization logo':'Choose profile photo');
    const bioLabel=$('[data-bio-label]');if(bioLabel){const key=bioLabel.querySelector('.schema-key');bioLabel.childNodes[0].textContent=org?'Organization description ':'A little about you ';if(key)key.textContent='bio';}
    const bio=$('#bio');if(bio)bio.placeholder=org?'What should people know about this organization?':'What should people know about you?';
    const heading=$('#greeting');if(heading)heading.textContent=org?'Organization profile.':'Your profile.';
    const editorTitle=$('#editor-title');if(editorTitle?.parentElement?.querySelector('p'))editorTitle.parentElement.querySelector('p').textContent=org?'One organization profile. Readable by people and machines.':'One profile. Readable by people and machines.';
    const formatLabel=$('.format-option[data-code-format="jsonld"] small');if(formatLabel)formatLabel.textContent=org?'Schema.org Organization':'Schema.org Person';
  }
  function loadForm() {
    for (const key of ['firstName','lastName','nickname','handle','jobTitle','organization','organizationName','legalName','tagline','city','country','region','street','postalCode','bio']) {
      const input = $('#' + key); if (input) input.value = workingDraft[key];
    }
    const industrySelect=$('#industryId');if(industrySelect)industrySelect.value=workingDraft.industryId||'';
    const industryOther=$('#industryOther');if(industryOther)industryOther.value=workingDraft.industryOther||'';
    show('[data-industry-other]',workingDraft.industryId==='other');
    updateProfileTypeUI(); updateLinks(); updateExpertise(); updateEmails(); updatePhones(); updateWallets(); updateVisibility();
  }
  function signatureLink(url, label) {
    const safe = M.safeURL(url);
    if (!safe) return '';
    return '<a href="' + escape(safe) + '" style="color:#262623;text-decoration:underline;text-decoration-color:#b9b9af;text-underline-offset:2px;">' + escape(label) + '</a>';
  }
  function emailSignature(payload) {
    if (!payload) return {html:'', text:''};
    const org = payload.profileType === 'organization';
    const name = M.single(payload.displayName);
    const descriptor = org
      ? [M.single(payload.tagline), M.industryName(payload.industry)].filter(Boolean).join(' · ')
      : [M.single(payload.jobTitle), M.single(payload.organization)].filter(Boolean).join(', ');
    const lines = [];
    for(const email of M.publicEmails(payload)) lines.push('<a href="'+escape(M.emailURL(email.address))+'" style="color:#262623;text-decoration:underline;text-decoration-color:#b9b9af;text-underline-offset:2px;">'+escape(email.address)+'</a>');
    for (const phone of M.publicPhones(payload)) {
      const number = M.single(phone.number); if (!number) continue;
      const tel = 'tel:' + number.replace(/[^+0-9]/g, '');
      lines.push('<span style="color:#76766d;">' + escape(phone.label) + ':</span> ' + '<a href="' + escape(tel) + '" style="color:#262623;text-decoration:none;">' + escape(number) + '</a>');
    }
    const address = payload.location ? M.addressText(payload.location) : '';
    if (address) lines.push(escape(address).replace(/\n/g, '<br>'));
    const links = [];
    for (const link of payload.links || []) {
      const html = signatureLink(link.url, M.single(link.label) || link.url);
      if (html) links.push(html);
    }
    const profile = signatureLink(payload.url, 'OpenProfile');
    if (profile) links.push(profile);
    const html = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;font-family:Menlo,Monaco,Consolas,\'Liberation Mono\',monospace;font-size:13px;line-height:1.55;color:#262623;">'
      + '<tr><td style="padding:0 0 3px 0;font-size:16px;line-height:1.4;font-weight:700;color:#262623;">' + escape(name || (org ? 'Organization' : 'Profile')) + '</td></tr>'
      + (descriptor ? '<tr><td style="padding:0 0 11px 0;color:#6f6f66;">' + escape(descriptor) + '</td></tr>' : '')
      + (lines.length ? '<tr><td style="padding:0 0 3px 0;">' + lines.join('<br>') + '</td></tr>' : '')
      + (links.length ? '<tr><td style="padding:' + (lines.length ? '9px' : '2px') + ' 0 0 0;">' + links.join('<span style="color:#aaa99f;"> · </span>') + '</td></tr>' : '')
      + '</table>';
    const plain=[];
    if(name) plain.push(name);
    if(descriptor) plain.push(descriptor);
    for(const email of M.publicEmails(payload)) plain.push(email.address);
    for(const phone of M.publicPhones(payload)) plain.push(phone.label + ': ' + phone.number);
    if(address) plain.push(address);
    if((payload.links||[]).length) {
      plain.push('');
      for(const link of payload.links||[]) if(M.safeURL(link.url)) plain.push((M.single(link.label)||'Link') + ': ' + link.url);
    }
    if(payload.url) plain.push('OpenProfile: ' + payload.url);
    return {html, text:plain.join('\n')};
  }
  async function copyRichSignature(payload) {
    const signature = emailSignature(payload);
    if (!signature.html) return;
    try {
      if (navigator.clipboard?.write && typeof ClipboardItem !== 'undefined') {
        const item = new ClipboardItem({
          'text/html': new Blob([signature.html], {type:'text/html'}),
          'text/plain': new Blob([signature.text], {type:'text/plain'})
        });
        await navigator.clipboard.write([item]);
        toast('Email signature copied. Paste it into your mail client.');
        return;
      }
    } catch (_) {}
    const host=document.createElement('div');
    host.contentEditable='true'; host.setAttribute('aria-hidden','true');
    host.style.cssText='position:fixed;left:-10000px;top:0;width:600px;background:white;';
    host.innerHTML=signature.html; document.body.append(host);
    const range=document.createRange(); range.selectNodeContents(host);
    const selection=getSelection(); selection.removeAllRanges(); selection.addRange(range);
    let ok=false; try { ok=document.execCommand('copy'); } catch (_) {}
    selection.removeAllRanges(); host.remove();
    if(ok) toast('Email signature copied. Paste it into your mail client.');
    else openDialog('Copy your signature','<p>Automatic rich-text copying is unavailable in this browser. Use the plain-text copy button or select the preview manually.</p>',{symbol:'copy'});
  }

  // Canonical export address, independent of localhost, query parameters and
  // download Blob URLs. Published mode uses only the published snapshot's handle.
  function publishedProfileURL() {
    if (profileDeleted || profileStale || !published?.payload) return null;
    const handle = currentHandle();
    if (!handle || M.validateHandle(handle, handle)) return null;
    return publicBase() + '/' + encodeURIComponent(handle);
  }
  function publishedQr() {
    const profileURL = publishedProfileURL();
    return profileURL ? {handle:currentHandle(), profileURL, imageURL:profileURL + '.qr'} : null;
  }
  function publicFormatURL(payload) {
    if (codeFormat === 'qr') return publishedQr()?.imageURL || '';
    if (!payload || !Object.hasOwn(MIME, codeFormat)) return '';
    const handle = M.single(payload.handle);
    if (M.validateHandle(handle, currentHandle())) return '';
    return publicBase() + '/' + encodeURIComponent(handle) + '.' + extension(codeFormat);
  }
  function profileIdFormatURL(payload) {
    if (!payload || !['json', 'jsonld', 'md', 'vcf', 'jscontact', 'qr'].includes(codeFormat) || (codeFormat === 'qr' && !publishedQr())) return '';
    // The selected profile's assigned ID comes from its authorized context,
    // never from editable draft fields or an exported snapshot's ID.
    const id = M.single(PROFILE.profileId);
    if (!/^(?:per|org)_[a-z0-9_]{1,36}$/.test(id)) return '';
    return publicBase() + '/id/' + encodeURIComponent(id) + '.' + extension(codeFormat);
  }
  function setQrDownload(qr, ready) {
    const link = $('[data-qr-download]');
    if (!link) return;
    link.setAttribute('aria-disabled', String(!ready));
    if (qr && ready) {
      link.setAttribute('href', qr.imageURL + '?download=1');
      link.setAttribute('download', qr.handle + '-qr.svg');
      link.removeAttribute('tabindex');
    } else {
      link.removeAttribute('href'); link.removeAttribute('download');
      link.setAttribute('tabindex', '-1');
    }
  }
  function updateQrPreview() {
    const qr = publishedQr(), image = $('#format-qr-image');
    if (!image) return;
    text('#format-qr-profile-url', qr?.profileURL || '');
    show('#format-qr-profile-address', !!qr);
    show('.qr-format-image-wrap', !!qr);
    if (!qr) {
      image.hidden = true; image.removeAttribute('src'); image.dataset.state = 'unavailable';
      text('#format-qr-status', profileDeleted || profileStale ? 'Reload your current profile to view its QR code.' : 'Publish your profile to preview and download its QR code.');
      setQrDownload(null, false);
      return;
    }
    image.setAttribute('alt', 'QR code for ' + qr.profileURL);
    if (image.getAttribute('src') !== qr.imageURL) {
      image.hidden = true; image.dataset.state = 'loading';
      text('#format-qr-status', 'Loading your QR code…');
      image.setAttribute('src', qr.imageURL);
    }
    setQrDownload(qr, image.dataset.state === 'ready');
  }
  function updateSharingSignature() {
    const preview = $('#email-signature-preview');
    if (!preview) return;
    const payload = currentPayload();
    const available = !!payload;
    preview.innerHTML = available ? emailSignature(payload).html : '<p class="email-signature-empty">No published version is available.</p>';
    $$('[data-action=copy-signature], [data-action=copy-signature-plain]').forEach(b => b.disabled = !available);
  }
  function updateFormats() {
    $$('[data-code-format]').forEach(a => {
      const on = a.dataset.codeFormat === codeFormat;
      a.classList.toggle('active', on);
      if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
      const href='/formats?format=' + a.dataset.codeFormat + (SOURCE === 'published' ? '&source=published' : ''); a.href = Profiles?.decorateHref?.(href,PROFILE.ref) || href;
    });
    if (codeFormat === 'webfinger') {
      const available = !!publishedProfileURL() && !!$('#webfinger-address');
      show('#webfinger-row', available);
      show('#webfinger-status', !available);
      if (!available && (profileStale || published?.payload)) {
        text('#webfinger-status', 'Reload the page to see the current WebFinger address.');
      }
      return;
    }
    const payload = currentPayload();
    const available = payload !== null;
    const qrMode = codeFormat === 'qr';
    show('[data-text-format-content]', !qrMode);
    show('#qr-format-panel', qrMode);
    const formatURL = publicFormatURL(payload);
    text('#format-url-inline', formatURL || (qrMode ? 'No published profile address available.' : available ? 'Choose a valid username first.' : 'No published version available.'));
    const copyURL = $('[data-action=copy-format-url]');
    if (copyURL) copyURL.disabled = !formatURL;
    const idURL = profileIdFormatURL(payload);
    text('#format-id-url-inline', idURL || (qrMode ? 'No published Profile ID URL available.' : available ? 'No profile ID is available.' : 'No published version available.'));
    const copyIdURL = $('[data-action=copy-format-id-url]');
    if (copyIdURL) copyIdURL.disabled = !idURL;
    if (qrMode) {
      text('#format-urls-note', publishedQr() ? 'The QR code opens your public profile. The Profile ID URL stays the same when your username changes.' : 'Publish your profile to make its QR code available.');
      text('#format-code', '');
      updateQrPreview();
      return;
    }
    text('#format-urls-note', !available ? 'No published version is available.' : published
      ? 'The Profile ID URL stays the same when your username changes. Public URLs show published details.'
      : 'Publish your profile to make these URLs available. The Profile ID URL stays the same when your username changes.');
    const formatted = available ? M.formats(payload)[codeFormat] : '';
    text('#format-code', available ? formatted : 'No published version is available.\n\nYour private draft has not been substituted.');
    $$('#view-formats [data-action=copy-format], #view-formats [data-action=download-format]').forEach(b => b.disabled = !available);
    text('.code-footer > span', available ? new TextEncoder().encode(formatted).length + ' bytes · ' + (SOURCE === 'published' ? 'published version' : 'draft preview') : 'No published snapshot');
  }
  function updatePublication() {
    show('.profile-id-publication', !!published);
    show('#unpublish', !!published);
    text('#identity-publication-status', published ? 'Published' : 'Not published');
    show('#identity-unpublished-hint', !published);
  }
  function updatePublicationControls(){
    const status=publicationStatus();
    $$('[data-action="publish"], #legal-notice-publish').forEach(button=>{
      button.disabled=!status.canPublish;button.title=publicationHint(status);
      button.setAttribute('aria-busy',String(writePending==='publish'));
    });
    $$('[data-action="save"], #legal-notice-save').forEach(button=>{
      button.disabled=!!writePending||profileDeleted||profileStale;
      button.setAttribute('aria-busy',String(writePending==='preserve'));
    });
    $$('[data-action="unpublish"], #delete-profile-open').forEach(button=>button.disabled=!!writePending||profileDeleted||profileStale);
  }
  function updateBioLimit() {
    const input = $('#bio');
    if (!input) return;
    const length = M.bioLength(workingDraft.bio);
    const overLimit = length > M.BIO_MAX_LENGTH;
    text('#bio-count', length.toLocaleString('en-US') + ' / ' + M.BIO_MAX_LENGTH.toLocaleString('en-US'));
    text('#error-bio', overLimit ? 'Use 5,000 characters or fewer.' : '');
    show('#error-bio', overLimit);
    if (overLimit) input.setAttribute('aria-invalid', 'true');
    else input.removeAttribute('aria-invalid');
    input.setAttribute('aria-describedby', 'bio-hint bio-count' + (overLimit ? ' error-bio' : ''));
  }
  function updateUI() {
    const draftName = M.profileName(workingDraft);
    text('#sidebar-name', draftName || 'Your profile');
    avatar($('#sidebar-avatar'),draftName,workingDraft.photo);
    avatar($('#editor-avatar'),draftName,workingDraft.photo);
    $$('[data-handle]').forEach(el => el.textContent = workingDraft.handle || 'your-name');
    $$('[data-profile-id]').forEach(el => el.textContent = publicDraft().id);
    updateBioLimit();
    const badge = $('#profile-state');
    if (badge) {
      const changed = dirty() || unpublishedChanges();
      badge.className = 'state-pill' + (changed ? ' dirty' : published ? ' published' : '');
      badge.innerHTML = '<span class="status-dot"></span>' + (dirty() ? 'Unsaved' : published ? (unpublishedChanges() ? 'Draft changes' : 'Published') : 'Draft');
    }
    const status = $('.save-status'); if (status) status.classList.toggle('unsaved',dirty());
    text('#save-label',writePending?(writePending==='publish'?'Publishing…':writePending==='unpublish'?'Unpublishing…':'Saving draft…'):writeFailed?(writeFailureAction==='publish'?'Publication failed':'Save failed'):!storageAvailable?'Browser storage unavailable':dirty()?'Unsaved changes':savedAt?'Draft saved':'Draft ready');
    text('#save-hint',writeFailed?'Save your draft again before publishing.':writePending?'Waiting for confirmation.':dirty()?'Your published profile stays unchanged.':publicationHint(publicationStatus()));
    if ($('#save-status-icon')) $('#save-status-icon').innerHTML = icon(dirty() ? 'pencil' : 'check-circle');
    const payload = profileDeleted ? null : PAGE === 'card' ? currentPayload() : publicDraft();
    const theme = M.normalizeTheme(SOURCE === 'published' ? published?.theme : workingDraft.theme);
    const themeRoot = ['editor','profile-id'].includes(PAGE) ? $('#preview-card') : ['card','imprint'].includes(PAGE) ? $('.full-card-view') : null;
    if(themeRoot) themeRoot.dataset.profileTheme = theme;
    $$('[name=profile-theme]').forEach(input=>{input.checked=input.value===M.normalizeTheme(workingDraft.theme);});
    updateCard(payload);
    const nameHint=$('#name-fallback-hint');
    if(nameHint){
      const handle=M.single(workingDraft.handle);
      nameHint.textContent='Your username'+(handle?' “'+handle+'”':'')+' will be used as your public name and in contact downloads.';
      nameHint.hidden=PROFILE_TYPE!=='person'||profileDeleted||!!(payload?.firstName||payload?.lastName);
    }
    // Keep the text node in place so WebKit doesn't briefly shrink the last line at the scroll limit.
    const count = $('#public-field-count');
    if (count) {
      const summary = M.publicLabels(publicDraft()).length + ' public details. Everything else stays private.';
      if (count.firstChild?.nodeType === Node.TEXT_NODE) count.firstChild.data = summary;
      else count.textContent = summary;
    }
    if (PAGE === 'editor' && !profileDeleted) {
      const careerEnabled=PROFILE_TYPE==='person'&&workingDraft.extensions?.career?.enabled===true;
      $$('[data-career-extension-status]').forEach(el=>{el.textContent=careerEnabled?'Enabled':'Available';el.classList.toggle('enabled',careerEnabled);});
      document.dispatchEvent(new CustomEvent('openprofile:career-draft-change',{detail:{career:M.clone(workingDraft.extensions?.career||M.emptyCareer())}}));
      document.dispatchEvent(new CustomEvent('openprofile:extensions-draft-change',{detail:{extensions:M.clone(workingDraft.extensions||{})}}));
      document.dispatchEvent(new CustomEvent('openprofile:company-draft-change'));
    }
    if (PAGE === 'formats') updateFormats();
    if (PAGE === 'sharing') updateSharingSignature();
    updatePublication();
    updatePublicationControls();
    renderDeletedState();
    document.dispatchEvent(new CustomEvent('openprofile:name-change',{detail:{displayName:draftName,handle:workingDraft.handle,photo:workingDraft.photo,profileRef:PROFILE.ref,deleted:profileDeleted}}));
    if (PAGE === 'profile-id') document.dispatchEvent(new CustomEvent('openprofile:profile-state-change'));
    if (PAGE === 'verification') document.dispatchEvent(new CustomEvent('openprofile:verification-change'));
    if (['profile-id','imprint'].includes(PAGE)) document.dispatchEvent(new CustomEvent('openprofile:legal-notice-change'));
    if (PAGE === 'card') {
      document.title = (payload?.displayName || (PROFILE_TYPE==='organization'?'Organization profile':'Profile card')) + ' · OpenProfile';
    }
  }
  function selectSection(section, focus = false) {
    if (PAGE !== 'editor' || !EDITOR_SECTIONS.includes(section)) return;
    $$('[data-section]').forEach(b => {
      const on = b.dataset.section === section; b.classList.toggle('active',on);
      b.setAttribute('aria-selected',String(on)); b.tabIndex = on ? 0 : -1;
    });
    $$('.form-panel').forEach(el => el.hidden = el.id !== 'panel-' + section);
    if (focus) $('#tab-' + section)?.focus();
  }
  function mobileView(view) {
    if ($('#editor-grid')) $('#editor-grid').dataset.view = view;
    $$('[data-mobile-view]').forEach(b => { const on = b.dataset.mobileView === view; b.classList.toggle('active',on); b.setAttribute('aria-pressed',String(on)); });
  }
  function clearErrors() {
    $$('[data-error]').forEach(el => { el.hidden = true; el.textContent = ''; });
    $$('[aria-invalid=true]').forEach(el => { el.removeAttribute('aria-invalid'); el.removeAttribute('aria-describedby'); });
    if ($('#handle')) $('#handle').setAttribute('aria-describedby','handle-hint');
    for(const key of ['firstName','lastName'])if($('#'+key))$('#'+key).setAttribute('aria-describedby','name-fallback-hint');
    $$('[data-team-description]').forEach(input=>input.setAttribute('aria-describedby',input.dataset.teamDescription));
    $$('[data-company-description]').forEach(input=>input.setAttribute('aria-describedby',input.dataset.companyDescription));
    show('#form-alert',false);
  }
  function errorInput(key) {
    const input = (key === 'legalNotice' ? $('#legal-notice-text') : key === 'industry' ? $('#industryOther') : $('#' + key))
      || (key.startsWith('link') ? $('#link-url-' + key.slice(4))
      : key.startsWith('email') ? $('#email-address-' + key.slice(5))
      : key.startsWith('phone') ? $('#phone-number-' + key.slice(5))
      : key.startsWith('wallet') ? $('#wallet-value-' + key.slice(6))
      : key.startsWith('expertise') ? $('#expertise-name-' + key.slice(9))
      : key.startsWith('interest') ? $('#interest-name-' + key.slice(8))
      : key.startsWith('careerExperience') ? $('[data-career-row="experience"][data-career-index="'+key.slice('careerExperience'.length)+'"] input')
      : key.startsWith('careerEducation') ? $('[data-career-row="education"][data-career-index="'+key.slice('careerEducation'.length)+'"] input')
      : key.startsWith('careerSkill') ? $('[data-career-row="skills"][data-career-index="'+key.slice('careerSkill'.length)+'"] input')
      : key.startsWith('careerCertification') ? $('[data-career-row="certifications"][data-career-index="'+key.slice('careerCertification'.length)+'"] input')
      : key.startsWith('careerAward') ? $('[data-career-row="awards"][data-career-index="'+key.slice('careerAward'.length)+'"] input')
      : key.startsWith('project') ? $('[data-extension-row="projects"][data-extension-index="'+key.slice(7)+'"] input')
      : key.startsWith('service') ? $('[data-extension-row="services"][data-extension-index="'+key.slice(7)+'"] input')
      : key.startsWith('publication') ? $('[data-extension-row="publications"][data-extension-index="'+key.slice(11)+'"] input')
      : key.startsWith('team') ? $('#team-name-'+key.slice(4))
      : null);
    // For multi-field rows, focus the actual offending input, including descriptions.
    const row = input?.closest?.('[data-link-row], [data-career-row], [data-extension-row], [data-team-row]');
    return (row && $$('input, textarea', row).find(field => M.containsEmoji(field.value))) || input;
  }
  function sectionForError(key) {
    return key.startsWith('link') ? 'links' : key.startsWith('wallet') ? 'extensions' : key.startsWith('expertise') ? 'about'
      : key.startsWith('career') || key.startsWith('project') || key.startsWith('service') || key.startsWith('publication') || key.startsWith('team') || key.startsWith('interest') ? 'extensions' : key.startsWith('email') || key.startsWith('phone') ? 'contact' : 'about';
  }
  function valid() {
    clearErrors();
    const errors = M.validate(workingDraft, currentHandle());
    const keys = Object.keys(errors);
    if (!keys.length) return true;
    const local = [], elsewhere = new Map();
    for (const [key,message] of Object.entries(errors)) {
      const input = errorInput(key);
      const out = $('[data-error=' + key + ']');
      if (out) { out.textContent = message; out.hidden = false; }
      if (input) {
        local.push(key);
        input.setAttribute('aria-invalid','true');
        if (out?.id) input.setAttribute('aria-describedby',
          (key === 'handle' ? 'handle-hint ' : key==='firstName'||key==='lastName' ? 'name-fallback-hint ' : key.startsWith('team') ? (input.dataset.teamDescription||'team-help')+' ' : '') + out.id);
      } else {
        // A moved field must never fail invisibly on a different page.
        const target = key === 'legalNotice' ? 'legal-notice' : key === 'handle' ? 'address' : 'editor';
        if (!elsewhere.has(target)) elsewhere.set(target, {
          href: key === 'legalNotice' ? '/profile-id?section=legal-notice' : key === 'handle' ? '/profile-id?section=address' : '/editor?section=' + sectionForError(key),
          label: key === 'legalNotice' ? 'Profile ID · Legal notice' : key === 'handle' ? 'Profile ID' : 'Edit profile',
          message
        });
      }
    }
    if (PAGE === 'editor' && local.length) {
      const firstKey = local[0];
      const targetSection = sectionForError(firstKey);
      selectSection(targetSection);
      if (targetSection === 'extensions') {
        const extension = firstKey.startsWith('career') ? 'career' : firstKey.startsWith('project') ? 'projects' : firstKey.startsWith('publication') ? 'publications' : firstKey.startsWith('service') ? 'services' : firstKey.startsWith('team') ? 'team' : firstKey.startsWith('interest') ? 'interests' : 'wallet';
        document.dispatchEvent(new CustomEvent('openprofile:extension-select',{detail:{extension}}));
        const careerRow = errorInput(firstKey)?.closest?.('[data-career-row]');
        if (careerRow) $('[data-career-tab="' + careerRow.dataset.careerRow + '"]')?.click();
      }
      mobileView('edit');
    }
    if (PAGE === 'profile-id' && local.length) {
      document.dispatchEvent(new CustomEvent('openprofile:identity-section', {detail:{section:local[0] === 'legalNotice' ? 'legal-notice' : 'address'}}));
    }
    const intro = local.length && errors[local[0]] === M.EMOJI_MESSAGE ? M.EMOJI_MESSAGE
      : local.length ? 'Please check the highlighted fields before continuing.'
      : 'Please correct these profile details before continuing.';
    const alert = $('#form-alert');
    if (alert) {
      alert.replaceChildren(document.createTextNode(intro));
      for (const destination of elsewhere.values()) {
        const a = document.createElement('a');
        a.className = 'validation-link'; a.href = Profiles?.decorateHref?.(destination.href, PROFILE.ref) || destination.href;
        a.textContent = destination.label + ': ' + destination.message;
        alert.append(a);
      }
      alert.hidden = false; alert.tabIndex = -1;
      if (local.length) errorInput(local[0])?.focus(); else alert.focus();
    } else {
      // Publication can also be triggered on Sharing and Verification.
      const links = [...elsewhere.values()].map(d => '<p><a class="text-link" href="'
        + escape(Profiles?.decorateHref?.(d.href, PROFILE.ref) || d.href) + '">' + escape(d.label + ': ' + d.message) + '</a></p>').join('');
      openDialog('Check your profile', '<p>' + escape(intro) + '</p>' + links);
    }
    return false;
  }
  function syncProfileDirectory(draft = workingDraft) {
    if(PROFILE_TYPE!=='organization' || !Profiles?.updateOrganization)return;
    Profiles.updateOrganization(PROFILE.ref,{name:M.profileName(draft),handle:M.single(draft.handle)});
  }
  async function save() {
    if (writePending || !ensureLiveProfile() || !valid()) return false;
    const now = new Date().toISOString();
    if (await writeSaved(M.clone(workingDraft),published,now)) {
      toast('Draft saved. Your published profile has not changed.');
      return true;
    }
    return false;
  }
  function openDialog(title, content, {symbol='info',confirmText,confirm,cancelText='Close',danger=false} = {}) {
    const dialog = $('#app-dialog'); if (dialog.open) dialog.close();
    text('#dialog-title',title); $('#dialog-content').innerHTML = content;
    $('#dialog-icon').innerHTML = icon(symbol);
    $('#dialog-actions').innerHTML = '<button class="button button-quiet" type="button" data-action="close-dialog">' + escape(cancelText) + '</button>' + (confirmText ? '<button class="button ' + (danger ? 'button-quiet danger' : 'button-blue') + '" type="button" id="dialog-confirm">' + escape(confirmText) + '</button>' : '');
    $('#dialog-confirm')?.addEventListener('click',() => { dialog.close(); confirm?.(); },{once:true});
    dialog.showModal();
  }
  function publish() {
    if (!ensureLiveProfile()) return;
    const status=publicationStatus();
    if(!status.canPublish){if(status.reason==='invalid')valid();else toast(publicationHint(status));return;}
    // Publication uses the acknowledged saved draft only. A changed draft or
    // revision invalidates this confirmation rather than silently saving it.
    const draft=M.clone(savedDraft),expectedDraft=JSON.stringify(savedDraft),expectedGeneration=generation;
    const p = M.project(draft,{id:PROFILE.profileId});
    const labels = M.publicLabels(p);
    openDialog('Ready to share?', '<p>Only these public details will be included. Saving a draft does not update your published profile.</p>' + (M.publicLegalNotice(p) ? '<p>All details in your legal notice will be public, even if the matching contact fields are private.</p>' : '') + '<div class="publish-summary">' + labels.map(l => '<span>' + escape(l) + '</span>').join('') + '</div>', {
      symbol:'share', cancelText:'Keep editing', confirmText:'Publish profile', confirm:async () => {
        if(!ensureLiveProfile()||!publicationStatus().canPublish||generation!==expectedGeneration||JSON.stringify(savedDraft)!==expectedDraft){toast('The draft changed. Save it and review the publication again.');return;}
        const at = new Date().toISOString();
        const next = {payload:M.project(draft,{id:PROFILE.profileId,updatedAt:at}),theme:M.normalizeTheme(draft.theme),at};
        if (await writeSaved(draft,next,at,'publish'))toast('Published version updated.');
      }
    });
  }
  function unpublish() {
    if (!published||writePending||!ensureLiveProfile()) return;
    const draft=M.clone(savedDraft),expectedGeneration=generation;
    openDialog('Unpublish your profile?', '<p>Your published version will be removed. Your saved draft and current edits stay unchanged. Files already downloaded cannot be recalled.</p>',{
      symbol:'eye-off',cancelText:'Keep published',confirmText:'Unpublish profile',danger:true,confirm:async () => {
        if(writePending||!ensureLiveProfile()||generation!==expectedGeneration){toast('The profile changed. Review it before unpublishing.');return;}
        if(await writeSaved(draft,null,new Date().toISOString(),'unpublish'))toast('Profile unpublished. Your draft is still here.');
      }
    });
  }
  async function copyText(value, success = 'Copied.') {
    try { await navigator.clipboard.writeText(value); toast(success); return; } catch (_) {}
    const area = document.createElement('textarea'); area.value = value; area.style.cssText = 'position:fixed;left:-9999px;top:0';
    document.body.append(area); area.select(); let ok = false;
    try { ok = document.execCommand('copy'); } catch (_) {} area.remove();
    if (ok) toast(success);
    else {
      openDialog('Select and copy','<p>Automatic copying is unavailable. Select this text and use ⌘C or Ctrl+C.</p><textarea readonly class="copy-fallback">' + escape(value) + '</textarea>',{symbol:'copy'});
      $('.copy-fallback')?.select();
    }
  }
  async function download(format, payload = currentPayload()) {
    if (profileDeleted || !ensureLiveProfile()) return;
    if (!payload) { toast('No published version is available.'); return; }
    if (!Object.hasOwn(MIME, format)) return;
    let url;
    try {
      // downloadFormat takes its snapshot before awaiting the original photo.
      const file = await M.downloadFormat(payload, format);
      if (profileDeleted || !ensureLiveProfile()) return;
      url = URL.createObjectURL(new Blob([file.value], {type:MIME[format] + (MIME[format].startsWith('text/') ? ';charset=utf-8' : '')}));
      const a = document.createElement('a'); a.href = url; a.download = file.filename;
      document.body.append(a); a.click(); a.remove();
      toast('Downloaded .' + extension(format) + ' with public fields only.');
    } catch (error) {
      toast('Download failed. ' + (error instanceof Error ? error.message : 'Please try again.') + ' No file was downloaded.');
    } finally {
      if (url) setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
  }
  async function uploadPhoto(file) {
    if (!file) return;
    const sequence = ++photoUploadSequence;
    if ($('#photo-input')) $('#photo-input').value = '';
    if (!['image/jpeg','image/png','image/webp'].includes(file.type) || file.size > 4 * 1024 * 1024) { toast('Choose a JPG, PNG or WebP image up to 4 MB.'); return; }
    const url = URL.createObjectURL(file);
    try {
      const img = new Image(); img.src = url; await img.decode();
      if (!img.naturalWidth || !img.naturalHeight) throw new Error('This image could not be loaded. Please try another file.');
      if (sequence !== photoUploadSequence || !ensureLiveProfile()) return;
      if (img.naturalWidth !== img.naturalHeight) throw new Error(PROFILE_TYPE === 'organization' ? 'Choose a square logo (1:1), with the same width and height.' : 'Choose a square profile photo (1:1), with the same width and height.');
      if (!window.OpenProfileServer?.uploadPhoto) throw new Error('Image uploads could not be loaded. Reload the page and try again.');
      toast('Uploading original image…');
      // Send the File itself: no canvas, crop, resize or format conversion.
      const photo = await window.OpenProfileServer.uploadPhoto(file);
      if (sequence !== photoUploadSequence || !ensureLiveProfile()) return;
      if (!M.safePhoto(photo)) throw new Error('The image could not be saved. Please try again.');
      workingDraft.photo = photo;
      rememberWorking(); updateVisibility(); updateUI(); toast((PROFILE_TYPE==='organization'?'Logo':'Photo')+' added. Use the visibility toggle to make it public.');
    } catch (error) {
      if (sequence === photoUploadSequence) toast(error instanceof Error ? error.message : 'This image could not be uploaded. Please try again.');
    }
    finally { URL.revokeObjectURL(url); }
  }
  function openNav() {
    const sidebar = $('#sidebar'); if (!sidebar) return;
    sidebar.classList.add('nav-open'); show('#nav-scrim',true);
    $('[data-action=open-nav]')?.setAttribute('aria-expanded','true');
    $('.close-sidebar')?.focus();
  }
  function closeNav() {
    const sidebar = $('#sidebar'); if (!sidebar) return;
    const wasOpen = sidebar.classList.contains('nav-open'); sidebar.classList.remove('nav-open'); show('#nav-scrim',false);
    $('[data-action=open-nav]')?.setAttribute('aria-expanded','false');
    if (wasOpen) $('[data-action=open-nav]')?.focus();
  }
  document.addEventListener('click', event => {
    const qrDownload = event.target.closest('[data-qr-download], [data-card-qr]');
    if (qrDownload) {
      if (!ensureLiveProfile() || !publishedQr() || qrDownload.getAttribute('aria-disabled') === 'true') event.preventDefault();
      return;
    }
    const downloadLink = event.target.closest('[data-card-download]');
    if (downloadLink) {
      event.preventDefault();
      if (downloadLink.getAttribute('aria-disabled') !== 'true') download(downloadLink.dataset.cardDownload);
      return;
    }
    const harmless = event.target.closest('[data-action="open-nav"], [data-action="close-nav"], [data-action="close-dialog"]');
    if (!harmless && event.target.closest('[data-action], [data-visibility], [data-row-move], [data-email-toggle], [data-email-remove], [data-phone-toggle], [data-phone-remove], [data-wallet-toggle], [data-wallet-remove], [data-link-toggle], [data-link-remove], [data-expertise-toggle], [data-expertise-remove]') && !ensureLiveProfile()) { event.preventDefault(); return; }
    const visibility = event.target.closest('[data-visibility]');
    if (visibility) {
      const key = visibility.dataset.visibility; workingDraft.visibility[key] = !workingDraft.visibility[key];
      rememberWorking(); updateVisibility(); updateUI(); return;
    }
    const move = event.target.closest('[data-row-move]');
    if (move) { event.preventDefault(); moveRow(move); return; }
    const emailToggle=event.target.closest('[data-email-toggle]');
    if(emailToggle){
      const i=Number(emailToggle.dataset.emailToggle);if(!workingDraft.emails[i])return;
      workingDraft.emails[i].public=!workingDraft.emails[i].public;
      clearErrors();rememberWorking();updateEmails();updateUI();$('[data-email-toggle="'+i+'"]')?.focus();return;
    }
    const emailRemove=event.target.closest('[data-email-remove]');
    if(emailRemove){workingDraft.emails.splice(Number(emailRemove.dataset.emailRemove),1);clearErrors();rememberWorking();updateEmails();updateUI();$('#add-email')?.focus();return;}
    const phoneToggle = event.target.closest('[data-phone-toggle]');
    if (phoneToggle) {
      const i=Number(phoneToggle.dataset.phoneToggle); if (!workingDraft.phones[i]) return;
      workingDraft.phones[i].public=!workingDraft.phones[i].public;
      clearErrors(); rememberWorking(); updatePhones(); updateUI(); $('[data-phone-toggle="'+i+'"]')?.focus(); return;
    }
    const phoneRemove=event.target.closest('[data-phone-remove]');
    if(phoneRemove){ workingDraft.phones.splice(Number(phoneRemove.dataset.phoneRemove),1);clearErrors();rememberWorking();updatePhones();updateUI();$('#add-phone')?.focus();return; }
    const walletToggle=event.target.closest('[data-wallet-toggle]');
    if (walletToggle) {
      const index = Number(walletToggle.dataset.walletToggle);
      const wallet = workingDraft.wallets[index];
      if (!wallet) return;
      toggleEntryVisibility(walletToggle, wallet, () => {
        clearErrors(); rememberWorking(); updateUI();
      }, walletVisibilityLabel(wallet, index));
      return;
    }
    const walletRemove=event.target.closest('[data-wallet-remove]');
    if(walletRemove){workingDraft.wallets.splice(Number(walletRemove.dataset.walletRemove),1);clearErrors();rememberWorking();updateWallets();updateUI();$('#add-wallet')?.focus();return;}
    const toggle = event.target.closest('[data-link-toggle]');
    if (toggle) {
      const i = Number(toggle.dataset.linkToggle); if (!workingDraft.links[i]) return;
      workingDraft.links[i].public = !workingDraft.links[i].public; rememberWorking(); updateLinks(); updateUI(); $('[data-link-toggle="' + i + '"]')?.focus(); return;
    }
    const remove = event.target.closest('[data-link-remove]');
    if (remove) { workingDraft.links.splice(Number(remove.dataset.linkRemove),1); rememberWorking(); updateLinks(); updateUI(); $('#add-link')?.focus(); return; }
    const expertiseToggle=event.target.closest('[data-expertise-toggle]');
    if(expertiseToggle){const i=Number(expertiseToggle.dataset.expertiseToggle);if(!workingDraft.expertise[i])return;workingDraft.expertise[i].public=!workingDraft.expertise[i].public;clearErrors();rememberWorking();updateExpertise();updateUI();$('[data-expertise-toggle="'+i+'"]').focus();return;}
    const expertiseRemove=event.target.closest('[data-expertise-remove]');
    if(expertiseRemove){workingDraft.expertise.splice(Number(expertiseRemove.dataset.expertiseRemove),1);clearErrors();rememberWorking();updateExpertise();updateUI();$('#add-expertise')?.focus();return;}
    const section = event.target.closest('[data-section]'); if (section) { selectSection(section.dataset.section); return; }
    const mobile = event.target.closest('[data-mobile-view]'); if (mobile) { mobileView(mobile.dataset.mobileView); return; }
    const action = event.target.closest('[data-action]'); if (!action) return;
    const actions = {
      'save':save,'publish':publish,'unpublish':unpublish,
      'open-nav':openNav,'close-nav':closeNav,'close-dialog':() => $('#app-dialog').close(),
      'copy-address':() => copyText(publicDraft().url,'Profile address copied.'),
      'copy-format-url':() => {
        if (!ensureLiveProfile()) return;
        const url = publicFormatURL(currentPayload());
        if (url) copyText(url, 'Format URL copied.');
      },
      'copy-webfinger-address':() => {
        if (codeFormat !== 'webfinger' || !ensureLiveProfile() || !publishedProfileURL()) return;
        const address = $('#webfinger-address')?.textContent;
        if (address) copyText(address, 'WebFinger address copied.');
      },
      'copy-format-id-url':() => {
        if (!ensureLiveProfile()) return;
        const url = profileIdFormatURL(currentPayload());
        if (url) copyText(url, 'Profile ID URL copied.');
      },
      'copy-format':() => { if (currentPayload() && Object.hasOwn(MIME, codeFormat)) copyText(M.formats(currentPayload())[codeFormat], 'Public data copied.'); },
      'copy-sharing-html':() => { if (!ensureLiveProfile()) return; const code = $('#sharing-code')?.value; if (code) copyText(code, 'Embed HTML copied.'); },
      'copy-signature':() => { const payload=currentPayload(); if(payload) copyRichSignature(payload); },
      'copy-signature-plain':() => { const payload=currentPayload(); if(payload) copyText(emailSignature(payload).text, 'Plain-text signature copied.'); },
      'download-format':() => download(codeFormat), 'download-vcf':() => download('vcf',publicDraft()),
      'upload-photo':() => $('#photo-input')?.click(),
      'remove-photo':() => { ++photoUploadSequence; workingDraft.photo = ''; workingDraft.visibility.photo = false; rememberWorking(); updateVisibility(); updateUI(); toast((PROFILE_TYPE==='organization'?'Logo':'Photo')+' removed from your draft.'); },
      'add-wallet':() => {
        if (workingDraft.wallets.length >= M.Wallet.MAX_WALLETS) return;
        workingDraft.wallets.push({id:M.newId('wallet'), provider:'paypal', value:'', public:false});
        clearErrors(); rememberWorking(); updateWallets(); updateUI();
        $('#wallet-provider-' + (workingDraft.wallets.length - 1))?.focus();
      },
      'add-email':() => {if(workingDraft.emails.length>=M.MAX_EMAILS)return;workingDraft.emails.push({id:M.newId('email'),label:'Work',address:'',public:false});clearErrors();rememberWorking();updateEmails();updateUI();$('#email-address-'+(workingDraft.emails.length-1))?.focus();},
      'add-phone':() => { if(workingDraft.phones.length>=M.MAX_PHONES)return;workingDraft.phones.push({id:M.newId('phone'),label:'Mobile',number:'',public:false});rememberWorking();updatePhones();updateUI();$('#phone-number-'+(workingDraft.phones.length-1))?.focus(); },
      'add-link':() => { if (workingDraft.links.length >= M.MAX_LINKS) return; workingDraft.links.push({id:M.newId('link'),label:'',url:'',public:false}); rememberWorking(); updateLinks(); updateUI(); $('#link-label-' + (workingDraft.links.length-1))?.focus(); },
      'add-expertise':() => { if (workingDraft.expertise.length >= M.MAX_EXPERTISE) return; workingDraft.expertise.push({id:M.newId('expertise'),name:'',public:false}); rememberWorking(); updateExpertise(); updateUI(); $('#expertise-name-' + (workingDraft.expertise.length-1))?.focus(); },
    };
    if (actions[action.dataset.action]) { event.preventDefault(); actions[action.dataset.action](); }
    // Normal page links are never intercepted. The browser handles navigation.
  });
  // Preserve the user's pasted text for correction. Validation blocks the save.
  $('#profile-form')?.addEventListener('input', event => {
    const input = event.target;
    if (!event.isComposing && input.name !== 'bio' && M.containsEmoji(input.value)) toast(M.EMOJI_MESSAGE);
  }, true);
  $('#profile-form')?.addEventListener('input', event => {
    if (!ensureLiveProfile()) return;
    const input = event.target;
    if (input.hasAttribute('data-wallet-value')) {const wallet=workingDraft.wallets[Number(input.dataset.walletValue)];if(!wallet)return;wallet.value=input.value;}
    else if (input.dataset.emailKey) {const email=workingDraft.emails[Number(input.dataset.emailIndex)];if(!email)return;email[input.dataset.emailKey]=input.value;}
    else if (input.dataset.phoneKey) { const phone=workingDraft.phones[Number(input.dataset.phoneIndex)]; if(!phone)return;phone[input.dataset.phoneKey]=input.value; }
    else if (input.dataset.linkKey) workingDraft.links[Number(input.dataset.linkIndex)][input.dataset.linkKey] = input.value;
    else if (input.dataset.expertiseKey) {const entry=workingDraft.expertise[Number(input.dataset.expertiseIndex)];if(!entry)return;entry[input.dataset.expertiseKey]=input.value;}
    else if (input.name==='industryOther') {workingDraft.industryOther=input.value;workingDraft.industry=M.industryRecord(workingDraft)?.name||'';}
    else if (Object.hasOwn(workingDraft,input.name) && typeof workingDraft[input.name] === 'string') {
      if (input.name === 'organization' && workingDraft.organization !== input.value) workingDraft.organizationProfile = null;
      workingDraft[input.name] = input.value;
      if (input.name === 'firstName' || input.name === 'lastName' || input.name === 'organizationName') workingDraft.displayName = M.profileName(workingDraft);
    }
    else return;
    clearErrors(); rememberWorking(); updateUI();
  });
  $('#profile-form')?.addEventListener('change', event => {
    const select = event.target;
    if(!ensureLiveProfile())return;
    if(select.id==='industryId'){
      workingDraft.industryId=select.value;workingDraft.industryOther=select.value==='other'?workingDraft.industryOther:'';workingDraft.industry=M.industryRecord(workingDraft)?.name||'';
      show('[data-industry-other]',select.value==='other');clearErrors();rememberWorking();updateUI();if(select.value==='other')$('#industryOther')?.focus();return;
    }
    if (!select.hasAttribute('data-wallet-provider-select')) return;
    const index = Number(select.dataset.walletProviderSelect);
    const wallet = workingDraft.wallets[index];
    if (!wallet || !Object.hasOwn(M.Wallet.PROVIDERS, select.value) || wallet.provider === select.value) return;
    wallet.provider = select.value;
    // Do not rewrite or discard a receiving address on a service change.
    // Mismatched values stay out of public outputs and cannot be saved/published.
    clearErrors();
    updateWalletRow(select.closest('[data-wallet-row]'), wallet, index);
    rememberWorking(); updateUI();
    if (wallet.value.trim()) {
      const message = M.validate(workingDraft, currentHandle())['wallet' + index];
      if (message) {
        const input = $('#wallet-value-' + index), error = $('#error-wallet' + index);
        error.textContent = message; error.hidden = false;
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', 'wallet-hint-' + index + ' ' + error.id);
      }
    }
  });
  $('#profile-form')?.addEventListener('submit', event => { event.preventDefault(); save(); });
  $('#appearance-form')?.addEventListener('change', event => {
    const input = event.target;
    if (input.name !== 'profile-theme' || !input.checked || !ensureLiveProfile()) return;
    workingDraft.theme = M.normalizeTheme(input.value);
    clearErrors(); rememberWorking(); updateUI();
  });
  $('#appearance-form')?.addEventListener('submit', event => { event.preventDefault(); save(); });
  $('#photo-input')?.addEventListener('change', event => uploadPhoto(event.target.files?.[0]));
  $('#nav-scrim')?.addEventListener('click', closeNav);
  $('#app-dialog')?.addEventListener('click', event => {
    if (event.target !== $('#app-dialog')) return;
    const rect = event.target.getBoundingClientRect();
    if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) event.target.close();
  });
  document.addEventListener('keydown', event => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's' && (PAGE === 'editor' || (PAGE === 'profile-id' && ($('#identity-panel-address')?.hidden === false || $('#identity-panel-appearance')?.hidden === false || $('#identity-panel-legal-notice')?.hidden === false)))) { event.preventDefault(); save(); }
    if (event.key === 'Escape') closeNav();
    const tab = event.target.closest?.('[data-section]');
    if (tab && ['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) {
      event.preventDefault(); const names = EDITOR_SECTIONS; const index = names.indexOf(tab.dataset.section);
      selectSection(event.key === 'Home' ? 'about' : event.key === 'End' ? names.at(-1) : names[(index + (event.key === 'ArrowRight' ? 1 : names.length - 1)) % names.length], true);
    }
    if (event.key === 'Tab' && $('#sidebar')?.classList.contains('nav-open')) {
      const focusable = $$('a[href],button:not([disabled])', $('#sidebar')).filter(el => el.getClientRects().length);
      const first = focusable[0], last = focusable.at(-1);
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
      if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
    }
  });
  // Publications sync across tabs; deletion always wins over unsaved edits.
  window.addEventListener('storage', event => {
    if (event.key !== KEY && event.key !== null) return;
    if (storage.isStale?.(KEY)) { markProfileStale(); return; }
    try {
      const state = JSON.parse(storage.getItem(KEY) || 'null');
      if (!state || state.deleted === true || (state.generation || null) !== generation) {
        discardProfile(); return;
      }
      if (profileDeleted) return;
      const hadEdits = dirty(); readSaved();
      if (!hadEdits) { workingDraft = M.clone(savedDraft); loadForm(); }
      updateUI();
    } catch (_) { toast('Profile data changed in another tab but could not be read.'); }
  });
  // Recheck on return from a suspended/background tab as well as before writes.
  window.addEventListener('focus', () => { if (!profileDeleted) ensureLiveProfile(); });
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && !profileDeleted) ensureLiveProfile();
  });
  window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    if (!ensureLiveProfile()) { renderDeletedState(); return; }
    try {
      readSaved();
      const pending = JSON.parse(sessionStorage.getItem(WORK) || 'null');
      // Restore the same tab's latest draft after returning from another page.
      // Do not bring back a pre-navigation username from the bfcache.
      workingDraft = pending?.draft && pending.baseSavedAt === savedAt && (pending.generation || null) === generation
        ? M.normalize(PROFILE_TYPE==='organization'?{...pending.draft,profileType:'organization'}:pending.draft) : M.clone(savedDraft);
      clearErrors(); loadForm();
    } catch (_) { toast('Your latest draft could not be restored. Reload before editing.'); }
    updateUI();
  });
  if (!/Mac|iPhone|iPad/.test(navigator.platform)) text('#save-shortcut','Ctrl S');
  $('#format-qr-image')?.addEventListener('load', () => {
    const qr = publishedQr(), image = $('#format-qr-image');
    if (codeFormat !== 'qr' || !qr || image.getAttribute('src') !== qr.imageURL) return;
    image.dataset.state = 'ready'; image.hidden = false;
    text('#format-qr-status', 'Scan to open your public profile.');
    setQrDownload(qr, true);
  });
  $('#format-qr-image')?.addEventListener('error', () => {
    const qr = publishedQr(), image = $('#format-qr-image');
    if (codeFormat !== 'qr' || !qr || image.getAttribute('src') !== qr.imageURL) return;
    image.dataset.state = 'error'; image.hidden = true;
    text('#format-qr-status', 'The QR code could not be loaded. Check that your profile is published, then reload this page.');
    setQrDownload(null, false);
  });
  loadForm(); updateUI();
  if (restoreStaleDraft) markProfileStale();
  if (PAGE === 'editor' && EDITOR_SECTIONS.includes(params.get('section'))) selectSection(params.get('section'));
  if (!storageAvailable || !transientAvailable) toast('Browser storage is unavailable. Unsaved edits may not survive navigation.');

  if(PAGE==='editor')window.OpenProfileEditorBridge=Object.freeze({
    extensionTabKey:WORK+'.extensionTab',
    renderEntryVisibility,
    toggleEntryVisibility,
    getDraft:()=>M.clone(workingDraft),
    setOrganization:(name,profile)=>{
      if(!ensureLiveProfile()||PROFILE_TYPE!=='person')return false;
      workingDraft.organization=typeof name==='string'?name:'';
      workingDraft.organizationProfile=M.single(workingDraft.organization)?M.normalizeOrganizationProfile(profile):null;
      const input=$('#organization');if(input)input.value=workingDraft.organization;
      clearErrors();rememberWorking();updateUI();
      return true;
    },
    getCareer:()=>M.clone(workingDraft.extensions?.career||M.emptyCareer()),
    setCareer:career=>{
      if(!ensureLiveProfile()||PROFILE_TYPE!=='person')return false;
      workingDraft.extensions=workingDraft.extensions||{};
      workingDraft.extensions.career=M.normalizeCareer(career);
      clearErrors();rememberWorking();updateUI();
      document.dispatchEvent(new CustomEvent('openprofile:career-draft-change',{detail:{career:M.clone(workingDraft.extensions.career)}}));
      return true;
    },
    getExtension:name=>M.clone(workingDraft.extensions?.[name]||null),
    setExtension:(name,value)=>{
      if(!ensureLiveProfile()||(name==='team'&&PROFILE_TYPE!=='organization')||(name==='interests'&&PROFILE_TYPE!=='person'))return false;
      const normalizers={wallet:M.normalizeWalletExtension,projects:M.normalizeProjects,publications:M.normalizePublications,services:M.normalizeServices,team:M.normalizeTeam,interests:M.normalizeInterests};
      if(!normalizers[name])return false;
      workingDraft.extensions=workingDraft.extensions||{};
      workingDraft.extensions[name]=normalizers[name](value);
      clearErrors();rememberWorking();updateUI();
      document.dispatchEvent(new CustomEvent('openprofile:extensions-draft-change',{detail:{extensions:M.clone(workingDraft.extensions)}}));
      return true;
    },
    profileType:PROFILE_TYPE,
    toast
  });

  if(PAGE==='verification')window.OpenProfileVerification=Object.freeze({
    getState:()=>M.clone({pgp:workingDraft.pgp,hasPublished:!!published,unpublishedChanges:unpublishedChanges(),pending:writePending,failed:writeFailed,unavailable:profileDeleted||profileStale,canPublish:publicationStatus().canPublish}),
    setInputDirty:value=>{verificationInputDirty=value===true;updatePublicationControls();},
    savePgp:async record=>{
      if (writePending || !ensureLiveProfile()) return false;
      const key=record===null?null:PGP.normalize(record);
      if(record!==null&&!key){toast('Only a checked public key can be saved.');return false;}
      // Refresh the saved snapshot to avoid discarding changes from another page.
      try{readSaved();}catch(_){toast('Profile storage could not be read. No key was saved.');return false;}
      const at=new Date().toISOString(),next={...savedDraft,pgp:key},previous=JSON.stringify(workingDraft.pgp);
      if(!await writeSaved(next,published,at))return false;
      if(JSON.stringify(workingDraft.pgp)===previous)workingDraft.pgp=M.clone(savedDraft.pgp);
      rememberWorking();updateUI();
      return true;
    },
    toast,
    confirm:(title,content,confirmText,callback)=>openDialog(title,content,{confirmText,confirm:callback,cancelText:'Cancel',symbol:'lock'})
  });
  if(['profile-id','imprint'].includes(PAGE))window.OpenProfileLegalNotice=Object.freeze({
    getState:()=>M.clone({legalNotice:workingDraft.legalNotice,savedLegalNotice:savedDraft.legalNotice,
      publicDraft:publicDraft(),payload:currentPayload(),
      publishedNotice:M.publicLegalNotice(published?.payload),hasPublished:!!published,
      dirty:dirty(),unpublishedChanges:unpublishedChanges(),storageAvailable,savedAt,
      pending:writePending,failed:writeFailed,unavailable:profileDeleted||profileStale,canPublish:publicationStatus().canPublish,publicationHint:publicationHint(publicationStatus())}),
    setDraft:notice=>{
      if(PAGE!=='profile-id' || !ensureLiveProfile())return;
      workingDraft.legalNotice=M.normalizeLegalNotice(notice);
      clearErrors();rememberWorking();updateUI();
    },
    save:()=>PAGE==='profile-id'?save():Promise.resolve(false),
    publish:()=>{if(PAGE==='profile-id')publish();}
  });
  if (PAGE === 'profile-id') window.OpenProfileDeletion = Object.freeze({
    getTarget:deletionTarget,
    isDeleted:() => profileDeleted,
    canDelete:() => !writePending && !profileDeleted && !profileStale,
    remove:deleteProfile
  });

  document.addEventListener('openprofile:server-error', event => {
    toast(event.detail?.message || 'The profile could not be saved on the server.');
  });

  // Read-only helpers for the supplied tests; no backdoor or production API.
  window.OpenProfileDemo = Object.freeze({getState:() => M.clone({profile:PROFILE,draft:workingDraft,savedDraft,published,savedAt,generation,deleted:profileDeleted,pending:writePending,failed:writeFailed,publication:publicationStatus()}), publicDraft, currentPayload, key:KEY});
})();
