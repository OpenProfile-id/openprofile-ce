/* Account context and canonical workspace URLs. */
(() => {
  'use strict';
  const storage = window.OpenProfileWorkspaceStorage || localStorage;
  const ORG_STORE='openprofile.account.organizations.v2';
  const LEGACY_ORG_STORE='openprofile.account.organizations.v1';
  const PERSONAL_REF='personal';
  const boot=window.__OPENPROFILE_BOOTSTRAP__||{};
  const params=new URLSearchParams(location.search);
  // The server has already resolved and authorized this profile. Its canonical
  // reference wins over URL aliases such as a numeric database ID.
  const rawRef=boot.serverBacked?(boot.currentRef||PERSONAL_REF):(params.get('profile')||PERSONAL_REF);
  const normalizeRef=value=>value&&value!==PERSONAL_REF?String(value):PERSONAL_REF;
  const readRaw=key=>{try{const x=JSON.parse(storage.getItem(key)||'[]');return Array.isArray(x)?x:[];}catch(_){return[];}};
  const migrate=()=>{
    const current=readRaw(ORG_STORE); if(current.length)return current;
    const legacy=readRaw(LEGACY_ORG_STORE);
    if(!legacy.length)return [];
    const next=legacy.filter(o=>o&&typeof o.id==='string').map(o=>({
      id:o.id,
      type:'organization',
      name:String(o.name||''),
      handle:String(o.handle||''),
      profileId:String(o.profileId||o.id),
      createdAt:o.createdAt||new Date().toISOString(),
      updatedAt:o.updatedAt||o.createdAt||new Date().toISOString(),
      legacyWebsite:String(o.website||''),legacyDescription:String(o.description||'')
    }));
    try{
      storage.setItem(ORG_STORE,JSON.stringify(next));
      const M=window.OpenProfileModel;
      if(M)for(const org of next){const key='openprofile.organization.profile.'+org.id+'.v1';if(storage.getItem(key))continue;const draft=M.organizationFromMeta({name:org.name,handle:org.handle,website:org.legacyWebsite});draft.bio=org.legacyDescription||'';if(draft.bio)draft.visibility.bio=true;storage.setItem(key,JSON.stringify({version:4,profileType:'organization',profileId:org.profileId,generation:M.newId('profile'),draft,published:null,savedAt:org.updatedAt||new Date().toISOString()}));}
    }catch(_){}
    return next;
  };
  const readOrganizations=()=>{
    const list=readRaw(ORG_STORE); return (list.length?list:migrate()).filter(o=>o&&typeof o.id==='string'&&typeof o.name==='string');
  };
  const writeOrganizations=list=>{storage.setItem(ORG_STORE,JSON.stringify(list));document.dispatchEvent(new CustomEvent('openprofile:organizations-change'));};
  const findOrganization=id=>readOrganizations().find(o=>o.id===id)||null;
  const urlBase=()=>{try{return new URL('.',location.href).href;}catch(_){return 'https://openprofile.invalid/';}};
  const requested=normalizeRef(rawRef);
  const org=requested===PERSONAL_REF?null:findOrganization(requested);
  const ref=org?org.id:PERSONAL_REF;
  const type=org?'organization':'person';
  const current=()=>boot.current&&boot.current.ref===ref?boot.current:{ref,type,organization:org,profileId:type==='organization'?(org.profileId||org.id):(boot.personal?.profileId||'per_demo_7b4132e8')};
  const storageKey=value=>value&&value!==PERSONAL_REF?'openprofile.organization.profile.'+value+'.v1':'openprofile.frontend.v04';
  const workingKey=value=>window.OpenProfileWorkspaceStorage?.workingKey(value)||storageKey(value)+'.working';
  const workspacePages=new Set(['editor','formats','verification','profile-id','settings','card','imprint','career','wallet','projects','publications']);
  const workspacePage=url=>{
    // Match only this instance's workspace routes. A public profile
    // extension or external page must never receive a workspace profile query.
    if(url.origin!==new URL(urlBase()).origin)return '';
    // Keep /team available as a public handle; its workspace preview is nested.
    if(url.pathname==='/app/team')return 'app/team';
    if(url.pathname==='/app/services')return 'app/services';
    if(url.pathname==='/app/sharing')return 'app/sharing';
    const match=/^\/([a-z-]+)(?:\.html)?$/.exec(url.pathname);
    return match&&workspacePages.has(match[1])?match[1]:'';
  };
  const profileURL=(path='/editor',value=ref)=>decorateHref(path,value);
  const workspacePath=(page,url)=>{
    if(url.searchParams.get('source')==='draft')url.searchParams.delete('source');
    return '/'+page+url.search+url.hash;
  };
  const switcherPath=()=>{
    const u=new URL(location.href);
    const page=workspacePage(u);
    // Keep the editor section, but let the destination profile select its own tab.
    if(page==='editor')u.searchParams.delete('extension');
    const sections=new Set(['editor','formats','app/sharing','verification','profile-id','settings']);
    return sections.has(page)?workspacePath(page,u):'/editor';
  };
  const decorateHref=(href,value=ref)=>{
    try{
      const u=new URL(href,urlBase());
      const page=workspacePage(u);
      if(!page)return href;
      if(value&&value!==PERSONAL_REF)u.searchParams.set('profile',value); else u.searchParams.delete('profile');
      return workspacePath(page,u);
    }catch(_){return href;}
  };
  const addOrganization=meta=>{
    const list=readOrganizations();
    const entry={id:meta.id,type:'organization',name:meta.name,handle:meta.handle,profileId:meta.profileId||meta.id,createdAt:meta.createdAt||new Date().toISOString(),updatedAt:meta.updatedAt||new Date().toISOString()};
    writeOrganizations([...list.filter(o=>o.id!==entry.id),entry]); return entry;
  };
  const updateOrganization=(id,patch)=>{
    const list=readOrganizations();let updated=null;
    const next=list.map(o=>o.id===id?(updated={...o,...patch,id:o.id,type:'organization',updatedAt:new Date().toISOString()}):o);
    if(updated)writeOrganizations(next);return updated;
  };
  const removeOrganization=id=>{const list=readOrganizations();writeOrganizations(list.filter(o=>o.id!==id));try{storage.removeItem(storageKey(id));sessionStorage.removeItem(workingKey(id));}catch(_){};};
  window.OpenProfileProfiles=Object.freeze({ORG_STORE,PERSONAL_REF,ref,type,org,current,readOrganizations,writeOrganizations,findOrganization,storageKey,workingKey,profileURL,switcherPath,decorateHref,addOrganization,updateOrganization,removeOrganization});
})();
