/* Organization profiles and workspace navigation. */
(() => {
  'use strict';
  const storage = window.OpenProfileWorkspaceStorage || localStorage;
  if(!['organization-new','organization'].includes(document.body.dataset.page))return;
  const Profiles=window.OpenProfileProfiles,M=window.OpenProfileModel; if(!Profiles||!M)return;
  const $=id=>document.getElementById(id);const safeURL=value=>!value.trim()||M.safeURL(value.trim());
  function error(id,msg){const el=$(id);if(!el)return;el.textContent=msg;el.hidden=!msg;}
  function uniqueHandle(handle,id=''){const personal=(()=>{try{return M.normalize(JSON.parse(storage.getItem(Profiles.storageKey('personal'))||'null')?.draft||{}).handle;}catch(_){return'';}})();return handle!==personal&&!Profiles.readOrganizations().some(o=>o.id!==id&&o.handle===handle);}
  if(document.body.dataset.page==='organization-new'){
    $('organization-create-form')?.addEventListener('submit',e=>{e.preventDefault();const name=$('organization-name').value.trim(),handle=$('organization-handle').value.trim().toLowerCase(),website='';let bad=false;error('organization-name-error','');error('organization-handle-error','');if(!name){error('organization-name-error','Enter the organization name.');bad=true;}const h=M.validateHandle(handle);if(h){error('organization-handle-error',h);bad=true;}else if(!uniqueHandle(handle)){error('organization-handle-error','This profile address is already used by another profile.');bad=true;}if(bad)return;
      const id='org_'+(crypto.randomUUID?.()||Date.now().toString(36)),profileId='org_'+(crypto.randomUUID?.()||Date.now().toString(36));const now=new Date().toISOString();const meta=Profiles.addOrganization({id,profileId,name,handle,createdAt:now,updatedAt:now});const draft=M.organizationFromMeta({name,handle,website});const generation=M.newId('profile');storage.setItem(Profiles.storageKey(id),JSON.stringify({version:4,profileType:'organization',profileId,generation,draft,published:null,savedAt:now}));location.href=Profiles.profileURL('/editor',meta.id);
    });
  }
  if(document.body.dataset.page==='organization'){
    const id=new URLSearchParams(location.search).get('id')||new URLSearchParams(location.search).get('profile')||'';if(Profiles.findOrganization(id)){location.replace(Profiles.profileURL('/editor',id));}else{const alert=$('organization-alert');if(alert){alert.textContent='This organization profile could not be found.';alert.hidden=false;}}
  }
})();
