/* Account and profile switching with public name visibility. */
(() => {
  'use strict';
  const storage = window.OpenProfileWorkspaceStorage || localStorage;
  const Profiles=window.OpenProfileProfiles, M=window.OpenProfileModel; if(!Profiles||!M)return;
  const $=(s,r=document)=>r.querySelector(s), $$=(s,r=document)=>[...r.querySelectorAll(s)];
  const wrappers=$$('[data-profile-switcher]'); if(!wrappers.length)return;
  const accountMode=document.body?.dataset?.page==='account';
  const isActive=ref=>!accountMode&&Profiles.ref===ref;
  const switchPath=()=>accountMode?'/editor':Profiles.switcherPath();
  function initials(name){return String(name||'').trim().split(/\s+/).slice(0,2).map(x=>x[0]||'').join('').toUpperCase()||'OR';}
  let activeProfileState=null;
  function personal(){let name='Your profile',photo='';try{const s=JSON.parse(storage.getItem(Profiles.storageKey('personal'))||'null');if(s?.draft){const d=s.draft;name=M.profileName(M.normalize(d))||name;photo=typeof d.photo==='string'?d.photo:'';}}catch(_){}return activeProfileState?.ref==='personal'?activeProfileState:{name,photo};}
  function organizationProfile(org){let name=org?.name||'Organization',photo='';try{const s=JSON.parse(storage.getItem(Profiles.storageKey(org?.id))||'null');if(s?.draft){const d=s.draft;name=String(d.organizationName||d.displayName||name);photo=typeof d.photo==='string'?d.photo:'';}}catch(_){}return org?.id&&activeProfileState?.ref===org.id?activeProfileState:{name,photo};}
  function currentLabel(){const organization=Profiles.type==='organization';const p=activeProfileState?.ref===Profiles.ref?activeProfileState:organization?organizationProfile(Profiles.findOrganization(Profiles.ref)):personal();return{name:p.name,subtitle:organization?'Organization':'Your profile',photo:p.photo};}
  function decorateWorkspaceLinks(){if(accountMode||Profiles.ref==='personal')return;$$('a[href]').forEach(a=>{
    // Switcher entries deliberately target a DIFFERENT profile. Decorating them
    // with the active organization would turn every entry into a self-link.
    if(a.closest('[data-profile-switcher-menu]')||a.hasAttribute('data-public-profile-link'))return;
    const original=a.getAttribute('href');const next=Profiles.decorateHref(original,Profiles.ref);if(next!==original)a.setAttribute('href',next);
  });}
  function renderAvatar(el,name,photo,organization=false){
    const safe=M.safePhoto(photo);
    el.style.backgroundImage='';
    el.classList.toggle('has-photo',!!safe);
    el.classList.toggle('organization-avatar',organization);
    if(safe){
      if(el.querySelector('img')?.src===safe)return;
      const image=document.createElement('img');image.src=safe;image.alt='';el.replaceChildren(image);
    }else if(el.textContent!==initials(name))el.textContent=initials(name);
  }
  function profileItem(ref,name,subtitle,photo,active){const a=document.createElement('a');a.className='profile-switcher-item'+(active?' active':'');a.href=Profiles.profileURL(switchPath(),ref);a.setAttribute('role','menuitem');a.dataset.profileRef=ref;if(active)a.setAttribute('aria-current','true');const av=document.createElement('span');av.className='avatar avatar-menu';renderAvatar(av,name,photo,ref!=='personal');const copy=document.createElement('span');copy.className='profile-switcher-item-copy';const strong=document.createElement('strong');strong.textContent=name;const sub=document.createElement('span');sub.textContent=subtitle;copy.append(strong,sub);a.append(av,copy);if(active){const check=document.createElement('span');check.className='profile-switcher-check';check.setAttribute('aria-hidden','true');check.textContent='✓';a.append(check);}return a;}
  function renderIdentity(){
    const p=personal();
    if(!accountMode){
      const current=currentLabel();
      $$('#sidebar-name').forEach(el=>el.textContent=current.name);$$('.sidebar-profile-copy > span:last-child').forEach(el=>el.textContent=current.subtitle);
      $$('#sidebar-avatar').forEach(el=>renderAvatar(el,current.name,current.photo,Profiles.type==='organization'));
    }
    $$('[data-switcher-personal-name]').forEach(el=>el.textContent=p.name);$$('[data-switcher-personal-avatar]').forEach(el=>renderAvatar(el,p.name,p.photo));
  }
  function render(){
    renderIdentity();
    $$('.profile-switcher-personal').forEach(a=>{const active=isActive('personal');a.href=Profiles.profileURL(switchPath(),'personal');a.dataset.profileRef='personal';a.classList.toggle('active',active);if(active)a.setAttribute('aria-current','true');else a.removeAttribute('aria-current');const check=a.querySelector('.profile-switcher-check');if(check)check.hidden=!active;});
    $$('[data-organization-list]').forEach(host=>{host.replaceChildren();for(const org of Profiles.readOrganizations()){const p=organizationProfile(org);host.append(profileItem(org.id,p.name,'Organization profile',p.photo,isActive(org.id)));}});
    decorateWorkspaceLinks();
  }
  function setOpen(wrapper,on){wrapper.classList.toggle('open',on);$('[data-profile-switcher-trigger]',wrapper)?.setAttribute('aria-expanded',String(on));}
  wrappers.forEach(wrapper=>{const trigger=$('[data-profile-switcher-trigger]',wrapper),menu=$('[data-profile-switcher-menu]',wrapper);if(!trigger||!menu)return;let closeTimer=null;const cancelClose=()=>{if(closeTimer){clearTimeout(closeTimer);closeTimer=null;}};const scheduleClose=()=>{cancelClose();closeTimer=setTimeout(()=>{if(!wrapper.matches(':focus-within'))setOpen(wrapper,false);},220);};wrapper.addEventListener('mouseenter',()=>{cancelClose();setOpen(wrapper,true);});menu.addEventListener('mouseenter',cancelClose);wrapper.addEventListener('mouseleave',scheduleClose);menu.addEventListener('mouseleave',scheduleClose);trigger.addEventListener('click',e=>{e.stopPropagation();cancelClose();setOpen(wrapper,!wrapper.classList.contains('open'));});trigger.addEventListener('keydown',e=>{if(['ArrowDown','Enter',' '].includes(e.key)){e.preventDefault();cancelClose();setOpen(wrapper,true);menu.querySelector('[role="menuitem"]')?.focus();}if(e.key==='Escape'){cancelClose();setOpen(wrapper,false);}});menu.addEventListener('keydown',e=>{const items=$$('[role="menuitem"]',menu),i=items.indexOf(document.activeElement);if(e.key==='Escape'){cancelClose();setOpen(wrapper,false);trigger.focus();}else if(e.key==='ArrowDown'){e.preventDefault();items[(i+1+items.length)%items.length]?.focus();}else if(e.key==='ArrowUp'){e.preventDefault();items[(i-1+items.length)%items.length]?.focus();}});});
  document.addEventListener('openprofile:name-change',event=>{
    const state=event.detail;
    if(!state||state.profileRef!==Profiles.ref)return;
    // Keep the entire current identity together. Re-reading only the saved
    // photo or organization name here would overwrite unsaved editor changes.
    const name=state.deleted?'No profile':M.single(state.displayName)||M.single(state.handle)||(Profiles.type==='organization'?'Organization':'Your profile');
    const photo=state.deleted?'':M.safePhoto(state.photo);
    if(activeProfileState?.name===name && activeProfileState.photo===photo)return;
    activeProfileState={ref:state.profileRef,name,photo};
    // A name edit should not rebuild the menu or replace any unchanged logos.
    renderIdentity();
    if(Profiles.type==='organization'){
      $$('[data-organization-list]').forEach(host=>{
        const item=$$('a',host).find(el=>el.dataset.profileRef===Profiles.ref);
        if(!item)return;
        $('strong',item).textContent=name;
        renderAvatar($('.avatar',item),name,photo,true);
      });
    }
  });
  document.addEventListener('click',e=>wrappers.forEach(w=>{if(!w.contains(e.target))setOpen(w,false);}));window.addEventListener('storage',e=>{if([Profiles.ORG_STORE,Profiles.storageKey('personal'),Profiles.storageKey(Profiles.ref)].includes(e.key))render();});document.addEventListener('openprofile:organizations-change',render);document.addEventListener('openprofile:identity-tab-change',render);render();
})();
