/* Shared header and content for public extension pages. */
(() => {
  'use strict';
  const storage = window.OpenProfileWorkspaceStorage || localStorage;
  const M=window.OpenProfileModel, Profiles=window.OpenProfileProfiles;if(!M||!Profiles)return;
  const $=(s,r=document)=>r.querySelector(s);const kind=document.body.dataset.extensionKind;if(!['projects','publications','services','team'].includes(kind))return;
  let state=null;
  try { state=JSON.parse(storage.getItem(Profiles.storageKey(Profiles.ref))||'null'); } catch(_) {}
  let payload=state?.published?.payload||null;
  const theme=state?.published?.theme;
  const themeRoot=document.querySelector('.full-card-view');if(themeRoot)themeRoot.dataset.profileTheme=M.normalizeTheme(theme);
  if(payload)payload=M.withProofs(M.safeOrganizationReferences(payload),state?.published?.payload?.proofs||window.__OPENPROFILE_BOOTSTRAP__?.states?.[Profiles.ref]?.proofs);
  const team=M.teamEntries(payload);
  const ext=kind==='team'?(team.length?{enabled:true,items:team}:null):(payload?.extensions?.[kind]?.enabled?payload.extensions[kind]:null),main=$('#extension-main'),unavailable=$('#extension-unavailable');if(!payload||!ext){if(main)main.hidden=true;if(unavailable){unavailable.hidden=false;$('[data-extension-unavailable-title]').textContent=(kind[0].toUpperCase()+kind.slice(1))+' not published.';}return;}
  const label=kind[0].toUpperCase()+kind.slice(1);window.OpenProfileProofs?.mount(document.querySelector('.profile-card'),payload);
  document.title=(payload.displayName||'Profile')+' · '+label+' · OpenProfile';
  const set=(sel,value)=>{const el=$(sel);if(el)el.textContent=value||'';};const org=payload.profileType==='organization';set('[data-extension-name]',payload.displayName);set('[data-extension-handle]','/'+payload.handle);const profilePath=$('[data-extension-handle]');if(profilePath)profilePath.href=Profiles.decorateHref('/card',Profiles.ref);const type=$('[data-extension-profile-type]');if(type)type.hidden=!org;
  const nick=$('[data-extension-nickname]');set('[data-extension-nickname-value]',!org?(payload.nickname||''):'');if(nick)nick.hidden=org||!payload.nickname;
  function companyText(element,name,reference){
    if(!element)return;
    element.textContent=name||'';
    const base=typeof payload.url==='string'?payload.url.slice(0,payload.url.lastIndexOf('/')):undefined;
    const url=name?M.organizationProfileURL(reference,base):'';
    if(url){const link=document.createElement('a');link.className='organization-profile-link';link.href=url;link.textContent=name;element.replaceChildren(link);}
  }
  const role=$('[data-extension-role]'),company=$('[data-extension-organization]'),roleWrap=$('[data-extension-role-company]'),sep=$('[data-extension-role-company-separator]');const hasRole=!org&&!!payload.jobTitle,hasCompany=!org&&!!payload.organization;if(role)role.textContent=hasRole?payload.jobTitle:'';companyText(company,hasCompany?payload.organization:'',payload.organizationProfile);if(sep)sep.hidden=!(hasRole&&hasCompany);if(roleWrap)roleWrap.hidden=!hasRole&&!hasCompany;
  const orgMeta=$('[data-extension-organization-meta]'),tag=$('[data-extension-tagline]'),industry=$('[data-extension-industry]'),orgSep=$('[data-extension-org-meta-separator]');const industryText=org?M.industryName(payload.industry):'',hasTag=org&&!!payload.tagline,hasIndustry=org&&!!industryText;if(tag)tag.textContent=hasTag?payload.tagline:'';if(industry)industry.textContent=hasIndustry?industryText:'';if(orgSep)orgSep.hidden=!(hasTag&&hasIndustry);if(orgMeta)orgMeta.hidden=!hasTag&&!hasIndustry;const legal=$('[data-extension-organization-legal]');set('[data-extension-legal-name]',org?(payload.legalName||''):'');if(legal)legal.hidden=!org||!payload.legalName;
  const avatar=$('[data-extension-avatar]');if(avatar){if(payload.photo){avatar.style.backgroundImage='url('+payload.photo+')';avatar.classList.add('has-photo');avatar.textContent='';}else avatar.textContent=M.initials(payload.displayName);}
  const available={profile:true,career:payload.profileType!=='organization'&&payload.extensions?.career?.enabled===true,wallet:M.publicWallets(payload).length>0,projects:payload.extensions?.projects?.enabled===true,publications:payload.extensions?.publications?.enabled===true,services:payload.extensions?.services?.enabled===true,team:team.length>0};for(const [key,on] of Object.entries(available)){const link=$('[data-public-extension-link="'+key+'"]');if(!link)continue;link.hidden=!on;if(key==='team'){const count=$('[data-team-tab-count]',link);if(count){count.textContent=team.length?String(team.length):'';count.hidden=team.length===0;}}const path=key==='profile'?'/card':['team','services'].includes(key)?'/app/'+key:'/'+key;if(on)link.href=Profiles.decorateHref(path,Profiles.ref);}
  const months=value=>{if(!value)return '';const [y,m]=String(value).split('-');if(!m)return y;return new Date(Number(y),Number(m)-1,1).toLocaleDateString('en-GB',{month:'short',year:'numeric'});};const period=e=>[months(e.startDate),e.current?'Present':months(e.endDate)].filter(Boolean).join(' – ');
  const host=$('[data-extension-public-list]');
  const teamPhotos=window.__OPENPROFILE_BOOTSTRAP__?.teamPhotos || {};
  for(const entry of ext.items||[]){
    const article=document.createElement('article');article.className='structured-public-entry';
    const top=document.createElement('div');top.className='structured-public-entry-top';
    const h=document.createElement('h3');
    if(kind==='team'){
      const content=document.createElement('div');
      content.className='team-member-details';
      if(entry.url){
        const a=document.createElement('a');
        a.className='team-member-link';a.href=entry.url;a.textContent=entry.name;
        const photo=Object.hasOwn(teamPhotos,entry.profileId) ? teamPhotos[entry.profileId] : null;
        if(photo){
          const image=document.createElement('img');
          image.className='team-member-photo';image.alt='';image.width=image.height=60;
          image.loading='lazy';
          image.addEventListener('error',()=>image.remove(),{once:true});
          image.src=photo;
          a.prepend(image);
        }
        h.append(a);
      }
      else h.textContent=entry.name;
      content.append(h);
      if(entry.position){const position=document.createElement('p');position.textContent=entry.position;content.append(position);}
      top.append(content);article.append(top);host?.append(article);continue;
    }
    h.textContent=kind==='services'?entry.name:entry.title;if(kind==='services'){const content=document.createElement('div');content.append(h);if(entry.duration){const duration=document.createElement('p');duration.textContent=entry.duration;content.append(duration);}top.append(content);}else top.append(h);
    const meta=kind==='services'?M.servicePrice(entry):kind==='projects'?[entry.role,entry.organization,period(entry)].filter(Boolean).join(' · '):[entry.type,entry.publisher,months(entry.date)].filter(Boolean).join(' · ');
    if(meta){const span=document.createElement('span');span.className='structured-public-meta';span.textContent=meta;top.append(span);}
    article.append(top);
    if(entry.description){const p=document.createElement('p');p.className='structured-public-description';p.textContent=entry.description;article.append(p);}
    const url=M.safeURL(entry.url);
    if(url){const a=document.createElement('a');a.className='structured-public-link';a.href=url;a.target='_blank';a.rel='ugc nofollow noopener noreferrer';a.textContent=kind==='services'?'Service website ↗':kind==='projects'?'Project website ↗':'Source ↗';article.append(a);}
    host?.append(article);
  }
  const jsonld=$('#extension-structured-data');if(jsonld)jsonld.textContent=M.jsonldScript(payload);
})();
