/* Server-owned confirmations. They never enter editable profile JSON or storage. */
(() => {
  'use strict';
  const providerNames = {github:'GitHub', linkedin:'LinkedIn', orcid:'ORCID'};
  const kinds = new Set([...Object.keys(providerNames), 'website']);
  const statuses = new Set(['verified', 'expired', 'revoked']);
  const titles = {github:'GitHub account connected', linkedin:'LinkedIn account connected', orcid:'ORCID iD connected', website:'Website confirmed'};
  const clean = (value, limit=200) => typeof value === 'string' ? Array.from(value.replace(/[\u0000-\u001f\u007f]/g, ' ').trim()).slice(0, limit).join('') : '';
  const recordId = value => typeof value === 'string' && /^[a-f0-9]{32}$/i.test(value) ? value : '';
  function localURL(value, base) {
    if(typeof value !== 'string'||!value||/[\u0000-\u0020\u007f]/.test(value))return '';
    try { const url = new URL(value, base), origin = new URL(base).origin;
      return /^https?:$/.test(url.protocol) && url.origin === origin && !url.username && !url.password && !url.hash ? url.href : '';
    } catch (_) { return ''; }
  }
  function httpsURL(value) {
    if (typeof value !== 'string' || value.length > 2048 || /[\u0000-\u0020\u007f]/.test(value)) return '';
    try { const url = new URL(value);
      return url.protocol === 'https:' && !url.username && !url.password && !url.hash && (!url.port || url.port === '443') ? url.href : '';
    } catch (_) { return ''; }
  }
  function linkedInProfileURL(value) {
    const url=httpsURL(value);
    return url && /^https:\/\/(?:www\.)?linkedin\.com\/in\/[A-Za-z0-9][A-Za-z0-9-]{0,199}\/?$/i.test(value) ? url : '';
  }
  function authorizationURL(provider, value) {
    const safe = httpsURL(value); if (!safe) return '';
    const url = new URL(safe), expected = {github:['github.com','/login/oauth/authorize'], linkedin:['www.linkedin.com','/oauth/v2/authorization'], orcid:['orcid.org','/oauth/authorize']}[provider];
    return expected && url.hostname === expected[0] && url.pathname === expected[1] ? safe : '';
  }
  function normalizeProof(value, now=Date.now()) {
    if (!value || typeof value !== 'object' || !recordId(value.id) || !kinds.has(value.kind) || !statuses.has(value.status)) return null;
    const expiresAt = clean(value.expiresAt,40), verifiedAt = clean(value.verifiedAt,40);
    const expired = value.status === 'verified' && expiresAt && Number.isFinite(Date.parse(expiresAt)) && Date.parse(expiresAt) <= now;
    const proof = {id:value.id,kind:value.kind,label:clean(value.label)||titles[value.kind],subject:clean(value.subject,2048),url:httpsURL(value.url),status:expired?'expired':value.status,public:value.public === true,verifiedAt,expiresAt};
    if (proof.kind === 'website' && proof.status === 'verified' && ['renewed','failed'].includes(value.renewal)) proof.renewal = value.renewal;
    if (proof.kind === 'linkedin') {
      proof.url = '';
      const profileLink=value.profileLinkSource === 'self_published' ? linkedInProfileURL(value.profileLink) : '';
      if(profileLink) { proof.profileLink=profileLink;proof.profileLinkSource='self_published'; }
    }
    if (proof.kind === 'github' && proof.url && new URL(proof.url).hostname !== 'github.com') proof.url = '';
    if (proof.kind === 'orcid' && (!/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/.test(proof.subject) || proof.url !== 'https://orcid.org/'+proof.subject)) proof.url = '';
    return proof;
  }
  function normalizeSavedLink(value) {
    if(!value||typeof value!=='object')return null;
    const id=typeof value.id==='string'&&/^[A-Za-z0-9_-]{1,100}$/.test(value.id)?value.id:'';
    return {id,label:clean(value.label,50)||'Website',url:clean(value.url,2048),public:value.public===true,
      checkable:!!id&&value.checkable===true&&!!httpsURL(value.url),reason:clean(value.reason,400),
      evidenceIds:Array.isArray(value.evidenceIds)?value.evidenceIds.map(recordId).filter(Boolean).slice(0,100):[]};
  }
  function callbackMessage(status, provider, evidence, diagnostic='') {
    if (status === 'connected') {
      const active = evidence.some(item=>item.kind === provider && item.status === 'verified');
      return active && Object.hasOwn(providerNames,provider) ? providerNames[provider]+' connected. Review the confirmation before making it public.' : 'The account connection did not produce an active confirmation. Try connecting again.';
    }
    if(status === 'failed' && typeof diagnostic === 'string') {
      const [stage,reason,...extra]=diagnostic.split('.');
      const stages=['profile_access','authorization','provider','token_exchange','signing_keys','id_token','provider_profile'];
      const messages={
        invalid_client:'The provider rejected this app’s client ID or secret. Ask the profile operator to check the connection credentials.',
        invalid_grant:'The sign-in code was rejected or expired. Start a new connection. If this keeps happening, ask the profile operator to check the callback URL.',
        redirect_mismatch:'The callback URL does not match the provider configuration. Ask the profile operator to check the registered callback URL.',
        invalid_scope:'The app does not have the requested sign-in permissions. Ask the profile operator to check the provider product and scopes.',
        access_denied:'Access to this connection was denied. Ask the profile operator to check the app permissions and your profile access.',
        provider_unavailable:'The provider is temporarily unavailable. Please try again later.',
        rate_limited:'The provider is receiving too many requests. Please wait a few minutes before trying again.',
        request_failed:'The provider could not be reached or checked. Please try again; if it continues, ask the profile operator to check server connectivity.',
        missing_id_token:'The provider did not return an OpenID Connect token. Ask the profile operator to check that OpenID Connect is enabled for this app.',
        issuer_mismatch:'The token issuer is not supported by this installation. Ask the profile operator to update OpenProfile.',
        audience_mismatch:'The login response belongs to a different app. Ask the profile operator to check the connection credentials.',
        nonce_missing:'The provider’s login response is missing its connection check. Start a new connection; if it repeats, contact the profile operator.',
        nonce_mismatch:'The login response does not match this connection. Start again from the same signed-in browser.',
        invalid_timestamps:'The login response is expired or has an invalid time. Start again; if it repeats, ask the profile operator to check the server clock.',
        signing_key_not_found:'The provider’s signing key could not be found. Try connecting again.',
        invalid_signature:'The provider’s login signature could not be verified. Start a new connection; if it repeats, contact the profile operator.',
        subject_mismatch:'The provider returned inconsistent account details. Start a new connection; if it repeats, contact the profile operator.',
        invalid_response:'The provider returned an unexpected response. Try again; if it repeats, contact the profile operator.',
        invalid_request:'The provider rejected the connection request. Ask the profile operator to check the app configuration.',
        request_rejected:'The provider rejected the connection. Ask the profile operator to check the app configuration.',
        authorization_rejected:'The provider did not authorize this connection. Ask the profile operator to check the app configuration.',
        validation_failed:'The connection could not be validated. Start a new connection; if it repeats, contact the profile operator.',
        invalid_id_token:'The provider’s login response could not be verified. Start a new connection; if it repeats, contact the profile operator.',
        malformed_token:'The provider returned an invalid login token. Try again; if it repeats, contact the profile operator.',
        invalid_context:'The connection details are incomplete. Start a new connection.',
        unsupported_signature:'The provider used an unsupported login signature. Ask the profile operator to check for an OpenProfile update.',
        invalid_signing_keys:'The provider’s signing keys could not be checked. Try again; if it repeats, contact the profile operator.',
        invalid_signing_key:'The provider’s signing key could not be checked. Try again; if it repeats, contact the profile operator.',
        invalid_subject:'The provider did not identify a valid account. Start a new connection.',
        access_token_mismatch:'The provider returned mismatched login tokens. Start a new connection.',
      };
      if(!extra.length&&stages.includes(stage)&&Object.hasOwn(messages,reason))return messages[reason]+' Reference: '+stage+'.'+reason+'.';
    }
    return {cancelled:'Account connection cancelled. Your existing confirmations are unchanged.',expired:'The connection request expired. Start a new connection below.',in_use:'This provider account is already connected to another OpenProfile. Disconnect it there first.',failed:'The account could not be connected. Try again, or ask the profile operator to check the provider configuration.'}[status] || '';
  }
  function privacyRemoval(path,method,payload) {
    if(/^\/evidence\/[a-f0-9]{32}$/.test(path))return method==='DELETE'||method==='PATCH'&&payload?.public===false;
    return false;
  }
  const helpers={clean,recordId,localURL,httpsURL,linkedInProfileURL,authorizationURL,normalizeProof,normalizeSavedLink,callbackMessage,privacyRemoval};
  if (typeof module !== 'undefined' && module.exports) module.exports=helpers;
  if (typeof window === 'undefined' || typeof document === 'undefined') return;
  const root=document.querySelector('[data-profile-verification]'); if(!root) return;
  const boot=window.__OPENPROFILE_BOOTSTRAP__ || {}, $=id=>document.getElementById(id);
  const base=localURL(boot.instance?.baseUrl,location.href), endpoint=localURL(boot.api?.verification,location.href);
  const csrf=typeof boot.csrf?.verification === 'string' ? boot.csrf.verification : '';
  const personal=boot.current?.type === 'person';
  const hasPublished=!!boot.states?.[boot.currentRef]?.published;
  let state={providers:{},evidence:[],websites:[]}, busy=false, loading=true, failed=false, deleted=false, sequence=0, callback=null;
  const tabs=[...document.querySelectorAll('[data-verification-tab]')];
  const availableTabs=tabs.filter(tab=>personal||!tab.hasAttribute('data-proof-person-only'));
  let activeTab=personal?'accounts':'websites';
  function activateTab(name,{focus=false,persist=true}={}) {
    const selected=availableTabs.find(tab=>tab.dataset.verificationTab===name)||availableTabs[0];
    if(!selected)return;
    activeTab=selected.dataset.verificationTab;
    $('proof-refresh').hidden=activeTab==='websites';
    for(const tab of tabs) {
      const active=tab===selected;
      tab.hidden=!availableTabs.includes(tab);
      tab.setAttribute('aria-selected',String(active));tab.tabIndex=active?0:-1;
      const panel=$(tab.getAttribute('aria-controls'));if(panel)panel.hidden=!active;
    }
    // Hide panels without rebuilding them: unfinished forms and PGP input stay intact.
    if(focus)selected.focus({preventScroll:true});
    const strip=selected.parentElement,tabBounds=selected.getBoundingClientRect(),stripBounds=strip.getBoundingClientRect();
    if(tabBounds.left<stripBounds.left)strip.scrollLeft-=stripBounds.left-tabBounds.left;
    else if(tabBounds.right>stripBounds.right)strip.scrollLeft+=tabBounds.right-stripBounds.right;
    if(persist)try {
      const current=new URL(location.href);current.searchParams.set('section',activeTab);
      history.replaceState(history.state,'',current.pathname+current.search+current.hash);
      const profiles=window.OpenProfileProfiles;
      if(profiles)for(const link of document.querySelectorAll('a[data-profile-ref]'))link.href=profiles.profileURL(profiles.switcherPath(),link.dataset.profileRef);
    }catch(_){}
  }
  for(const tab of availableTabs) {
    tab.addEventListener('click',()=>activateTab(tab.dataset.verificationTab));
    tab.addEventListener('keydown',event=>{
      if(event.altKey||event.ctrlKey||event.metaKey)return;
      const index=availableTabs.indexOf(tab);let next;
      if(event.key==='ArrowRight')next=(index+1)%availableTabs.length;
      else if(event.key==='ArrowLeft')next=(index+availableTabs.length-1)%availableTabs.length;
      else if(event.key==='Home')next=0;
      else if(event.key==='End')next=availableTabs.length-1;
      else return;
      event.preventDefault();activateTab(availableTabs[next].dataset.verificationTab,{focus:true});
    });
  }
  function node(tag,className,text) { const el=document.createElement(tag); if(className)el.className=className; if(text !== undefined)el.textContent=text; return el; }
  function button(text,action,attrs={}) { const el=node('button','text-button',text); el.type='button'; el.dataset.proofAction=action; el.dataset.verificationMutator=''; for(const [key,value] of Object.entries(attrs))el.dataset[key]=String(value);
    if(action==='proof-remove'||action==='proof-visibility'&&attrs.public===false)el.dataset.proofPrivacyRemoval='true';
    return el;
  }
  function error(message) { $('proof-error').textContent=message; $('proof-error').hidden=!message; }
  function feedback(message) { $('proof-feedback').textContent=message; }
  function setUnavailable(el,value) { if(el)el.dataset.proofUnavailable=value?'true':'false'; }
  function controls() {
    const blocked=busy||loading||failed||deleted;
    root.setAttribute('aria-busy',String(busy||loading));
    for(const el of root.querySelectorAll('[data-verification-mutator]')) el.disabled=blocked||el.dataset.proofUnavailable === 'true'||boot.account?.verified!==true&&el.dataset.proofPrivacyRemoval!=='true';
    $('proof-refresh').disabled=busy||loading||deleted;
  }
  function safeMessage(body,status) {
    if(status === 401 || status === 403) return clean(body?.error,400) || 'Your session may have expired. Reload the page and sign in again.';
    if(status === 429) return 'Too many verification requests. Please wait a few minutes before trying again.';
    return clean(body?.error,400) || 'This request could not be completed. Please try again.';
  }
  async function api(path='',method='GET',body) {
    if(!endpoint||!csrf||deleted) throw new Error('Verification is unavailable. Reload the page or contact the profile operator.');
    let response;
    try { response=await fetch(endpoint+path,{method,credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json',...(method !== 'GET'?{'Content-Type':'application/json','X-CSRF-TOKEN':csrf}:{})},...(body === undefined?{}:{body:JSON.stringify(body)})}); }
    catch(_) { throw new Error('Could not reach OpenProfile. Check your connection, then refresh to see whether the request was saved.'); }
    let result; try { result=await response.json(); } catch(_) { throw new Error('The server returned an unexpected response. Reload the page and try again.'); }
    if(!response.ok) throw new Error(safeMessage(result,response.status));
    return result;
  }
  async function load(initial=false) {
    const current=++sequence;
    if(initial) { loading=true; controls(); }
    try {
      const result=await api(); if(current !== sequence||deleted)return;
      if(!result || typeof result !== 'object' || !Array.isArray(result.evidence)) throw new Error('Verification returned an unexpected response. Please refresh.');
      if(!Array.isArray(result.websites))throw new Error('Your saved profile links could not be loaded. Refresh this page or ask the profile operator to update OpenProfile.');
      state={providers:result.providers||{},evidence:result.evidence.slice(0,100).map(row=>normalizeProof(row)).filter(Boolean),websites:result.websites.slice(0,window.OpenProfileModel.MAX_LINKS).map(normalizeSavedLink).filter(Boolean)};
      failed=false; render();
      if(callback) { const message=callbackMessage(callback.status,callback.provider,state.evidence,callback.diagnostic);if(callback.status==='failed')error(message);else feedback(message);callback=null; }
    } catch(e) { if(current !== sequence||deleted)return; failed=true; error(e.message); $('proof-load-status').textContent='Your confirmations could not be loaded. Reload this page to try again.'; $('proof-load-status').hidden=false; }
    finally { if(current === sequence){loading=false;controls();} }
  }
  async function mutate(path,method,payload,message,after) {
    if(busy||loading||failed||deleted||boot.account?.verified!==true&&!privacyRemoval(path,method,payload))return null;
    busy=true; error(''); feedback('Working…'); controls();
    try {
      const result=await api(path,method,payload);
      if(deleted)return null;
      if(after) { const navigate=await after(result); if(navigate)return result; }
      await load(); if(!failed)feedback(message||clean(result?.message,400)||'Confirmation updated.');
      return result;
    } catch(e) { error(e.message); feedback(''); return null; }
    finally { busy=false; controls(); }
  }
  function formatDate(value) { const date=new Date(value); return Number.isNaN(date.getTime())?'':date.toLocaleDateString(undefined,{year:'numeric',month:'short',day:'numeric'}); }
  function visibilityButton(isPublic,action,attrs={}) {
    const el=button(isPublic?'Public':'Private',action,attrs); el.className='visibility-control'; el.setAttribute('aria-pressed',String(isPublic)); el.setAttribute('aria-label',isPublic?'Make this confirmation private':'Make this confirmation public');
    const icon=document.createElementNS('http://www.w3.org/2000/svg','svg'); icon.setAttribute('class','icon'); icon.setAttribute('viewBox','0 0 24 24'); icon.setAttribute('aria-hidden','true');
    for(const d of isPublic?['M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z','M9 12a3 3 0 1 0 6 0 3 3 0 1 0-6 0']:['m3 3 18 18','M10.6 5.1A12 12 0 0 1 12 5c6.5 0 10 7 10 7a19 19 0 0 1-3 3.8','M6.3 6.3A20 20 0 0 0 2 12s3.5 7 10 7a12 12 0 0 0 5.7-1.6','M9.9 9.9a3 3 0 0 0 4.2 4.2']) { const path=document.createElementNS('http://www.w3.org/2000/svg','path');path.setAttribute('d',d);icon.append(path); }
    el.prepend(icon); return el;
  }
  function proofSubject(proof) {
    if(proof.kind==='linkedin')return proof.profileLink?new URL(proof.profileLink).pathname.split('/')[2]:'LinkedIn account';
    return proof.subject;
  }
  function renderProof(proof,{showHeading=true}={}) {
    const entry=node('section','proof-entry proof-entry-inline');entry.dataset.proofId=proof.id;
    const heading=node('div','proof-entry-heading'), copy=node('div'), title=node('h4','proof-entry-title'), value=proofSubject(proof);
    const profileURL=proof.kind==='linkedin'?proof.profileLink:proof.url;
    if(profileURL) { const link=node('a','',value||profileURL);link.href=profileURL;link.target='_blank';link.rel='noopener noreferrer';
      if(proof.kind==='orcid')link.setAttribute('aria-label','View ORCID record — '+value);
      title.append(link); } else title.textContent=value||proof.label;
    copy.append(title);
    const badge=node('span','proof-state',{verified:Object.hasOwn(providerNames,proof.kind)?'Connected':'Confirmed',expired:'Expired',revoked:'Removed'}[proof.status]);badge.dataset.status=proof.status;heading.append(copy,badge);if(showHeading)entry.append(heading);
    if(proof.kind==='linkedin') {
      const subject=node('div','proof-entry-subject');
      if(proof.profileLink) {
        subject.append(node('p','proof-link-note','Published profile link supplied by you. LinkedIn sign-in confirms account control; it does not verify this profile URL.'));
      } else {
        subject.append(document.createTextNode('Add your public LinkedIn profile link in '));
        const link=node('a','','Edit profile → Links & social');
        const profiles=window.OpenProfileProfiles;link.href=profiles?profiles.profileURL('/editor',boot.currentRef):'/editor';subject.append(link,document.createTextNode('.'));
      }
      entry.append(subject);
    }
    const dates=[], website=proof.kind==='website';
    if(proof.verifiedAt)dates.push((website?'Last checked ':'Checked ')+formatDate(proof.verifiedAt));
    if(website && proof.status==='verified') {
      if(proof.renewal==='failed') {
        dates.push('Automatic renewal failed');
        if(proof.expiresAt)dates.push('Valid until '+formatDate(proof.expiresAt));
      } else {
        dates.push(proof.renewal==='renewed'?'Automatically renewed':'Renews automatically');
      }
    } else if(proof.expiresAt) {
      dates.push((proof.status==='expired'?'Expired ':'Valid until ')+formatDate(proof.expiresAt));
    }
    if(dates.length)entry.append(node('p','proof-entry-meta',dates.join(' · ')));
    const actions=node('div','proof-actions');
    if(proof.status==='verified') { const toggle=visibilityButton(proof.public,'proof-visibility',{id:proof.id,public:!proof.public});actions.append(toggle);entry.append(node('p','proof-entry-description',proof.public?(hasPublished?'Shown on your published profile and in public exports.':'Will appear on your profile and in exports when you publish your profile.'):'Private. Make this confirmation public when you want to share it.')); }
    if(proof.status==='expired')entry.append(node('p','proof-entry-description','Expired confirmations do not appear publicly. Confirm this connection again to restore it.'));
    const remove=button(Object.hasOwn(providerNames,proof.kind)?'Disconnect':'Remove','proof-remove',{id:proof.id});remove.classList.add('proof-remove');actions.append(remove);
    entry.append(actions);return entry;
  }
  function renderWebsites(active) {
    const list=$('proof-website-links'),previous=$('proof-website-evidence'),matched=new Set();
    list.replaceChildren();previous.replaceChildren();
    for(const website of state.websites) {
      const proofs=active.filter(proof=>proof.kind==='website'&&website.evidenceIds.includes(proof.id));
      proofs.forEach(proof=>matched.add(proof.id));
      const entry=node('section','proof-entry proof-saved-website');entry.dataset.websiteLinkId=website.id;
      const heading=node('div','proof-entry-heading'),title=node('h4','proof-entry-title',website.label);
      const status=proofs.some(proof=>proof.status==='verified')?'verified':proofs.length?'expired':'unchecked';
      entry.dataset.status=status;
      const badge=node('span','proof-state',{verified:'Confirmed',expired:'Expired',unchecked:'Not checked'}[status]);badge.dataset.status=status;heading.append(title,badge);entry.append(heading);
      const address=node('p','proof-entry-subject'),safe=httpsURL(website.url);
      if(safe){const link=node('a','',website.url);link.href=safe;link.target='_blank';link.rel='noopener noreferrer';address.append(link);}else address.textContent=website.url||'No website address saved.';
      entry.append(address,node('p','proof-entry-meta','Profile link: '+(website.public?'public':'private')+' in your saved draft.'));
      for(const proof of proofs)entry.append(renderProof(proof,{showHeading:false}));
      if(!website.checkable)entry.append(node('p','proof-entry-description',website.reason||'Update and save this link in Edit profile before checking it.'));
      const actions=node('div','proof-actions'),check=button(proofs.length?'Check again':'Check website','website-check',{linkId:website.id});
      check.className='button button-quiet';check.setAttribute('aria-label',(proofs.length?'Check again: ':'Check website: ')+website.label);setUnavailable(check,!website.checkable);actions.append(check);entry.append(actions);list.append(entry);
    }
    $('proof-website-empty').hidden=state.websites.length>0;
    for(const proof of active.filter(proof=>proof.kind==='website'&&!matched.has(proof.id)))previous.append(renderProof(proof));
    $('proof-website-previous').hidden=previous.children.length===0;
  }
  function render() {
    const active=state.evidence.filter(row=>row.status!=='revoked');
    for(const list of root.querySelectorAll('[data-proof-evidence]')) {
      list.replaceChildren();
      if(list.dataset.proofEvidence!=='website')for(const proof of active.filter(row=>row.kind===list.dataset.proofEvidence))list.append(renderProof(proof));
    }
    renderWebsites(active);
    $('proof-load-status').hidden=true;
    for(const provider of Object.keys(providerNames)) {
      const config=state.providers[provider]||{}, connected=active.some(proof=>proof.kind===provider&&proof.status==='verified');
      const connect=root.querySelector('[data-provider-connect="'+provider+'"]');setUnavailable(connect,!personal||config.available!==true);
      connect.textContent=(connected?'Reconnect ':'Connect ')+providerNames[provider];
      const note=$('proof-'+provider+'-note');
      note.textContent=config.available===true?'Opens '+providerNames[provider]+' to ask for your permission.':clean(config.reason,200)||'Not configured on this OpenProfile instance yet.';
      note.hidden=connected&&config.available===true;
      root.querySelector('[data-proof-intro="'+provider+'"]').hidden=active.some(proof=>proof.kind===provider);
    }
    controls();
  }
  async function copy(value) {
    try { await navigator.clipboard.writeText(value);feedback('Copied to clipboard.'); }
    catch(_) { feedback('Copy was unavailable. Select the HTML and copy it manually.'); }
  }
  root.addEventListener('click',async event=>{
    const target=event.target.closest?.('[data-provider-connect], [data-proof-action]');if(!target||target.disabled)return;
    if(target.dataset.providerConnect){const provider=target.dataset.providerConnect;
      await mutate('/'+provider+'/start','POST',{},'',result=>{const url=authorizationURL(provider,result?.authorizationUrl);if(!url)throw new Error('The provider returned an invalid authorization address. Please contact the profile operator.');window.location.assign(url);return true;});return;
    }
    const data=target.dataset;
    if(data.proofAction==='proof-visibility'&&recordId(data.id))await mutate('/evidence/'+data.id,'PATCH',{public:data.public==='true'},data.public==='true'?(hasPublished?'Confirmation is public on your published profile.':'Confirmation is ready to appear when you publish your profile.'):'Confirmation is private and no longer appears on your public profile.');
    if(data.proofAction==='proof-remove'&&recordId(data.id))await mutate('/evidence/'+data.id,'DELETE',undefined,'Confirmation removed. It no longer appears on your public profile.');
    if(data.proofAction==='website-check'&&state.websites.some(link=>link.id===data.linkId&&link.checkable))await mutate('/website/check','POST',{linkId:data.linkId},'Website checked. Review its confirmation and visibility below.');
  });
  $('proof-copy-relme').addEventListener('click',()=>copy($('proof-relme-link').textContent));
  $('proof-refresh').addEventListener('click',()=>{error('');feedback('');load(true);});
  for(const section of root.querySelectorAll('[data-proof-person-only]'))section.hidden=!personal;
  $('proof-account-notice').hidden=boot.account?.verified===true;
  const handle=boot.states?.[boot.currentRef]?.handle||'';
  const canonical=base&&/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/.test(handle)?base.replace(/\/$/,'')+'/'+handle:'';
  $('proof-relme-link').textContent=canonical?'<a href="'+canonical+'" rel="me">My OpenProfile</a>':'Your profile address is unavailable. Reload this page.';
  $('proof-copy-relme').disabled=!canonical;
  try {const current=new URL(location.href),fragment=new URLSearchParams(current.hash.slice(1));
    // Strip unsupported email tokens without submitting them.
    if(fragment.has('work-email-token')||['#overview','#verification-panel-overview','#work-email','#verification-panel-work-email','#affiliations','#verification-panel-affiliations'].includes(current.hash))current.hash='';
    const status=current.searchParams.get('verification'),provider=current.searchParams.get('provider');
    if(['connected','cancelled','expired','failed','in_use'].includes(status)){callback={status,provider:Object.hasOwn(providerNames,provider)?provider:'',diagnostic:current.searchParams.get('connection_error')||''};current.searchParams.delete('verification');current.searchParams.delete('provider');}
    current.searchParams.delete('connection_error');
    if(current.href!==location.href)history.replaceState(null,'',current.pathname+current.search+current.hash);
  }catch(_){}
  activateTab(callback?'accounts':new URLSearchParams(location.search).get('section')||activeTab);
  document.addEventListener('openprofile:profile-deleted',()=>{deleted=true;++sequence;state={providers:{},evidence:[],websites:[]};root.querySelectorAll('input').forEach(input=>{input.value='';input.disabled=true;});root.querySelectorAll('[data-proof-evidence]').forEach(list=>list.replaceChildren());$('proof-website-links').replaceChildren();$('proof-website-previous').hidden=true;$('proof-load-status').hidden=true;error('This profile was deleted.');feedback('');controls();});
  load(true);
})();
