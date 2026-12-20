/* Public Career page with the shared profile header. */
(() => {
  'use strict';
  const storage = window.OpenProfileWorkspaceStorage || localStorage;
  const M=window.OpenProfileModel, Profiles=window.OpenProfileProfiles;
  if(!M||!Profiles)return;
  const $=(s,r=document)=>r.querySelector(s), $$=(s,r=document)=>[...r.querySelectorAll(s)];
  let state=null;
  try { state=JSON.parse(storage.getItem(Profiles.storageKey(Profiles.ref))||'null'); } catch(_) {}
  let payload=state?.published?.payload||null;
  const theme=state?.published?.theme;
  const themeRoot=document.querySelector('.full-card-view');if(themeRoot)themeRoot.dataset.profileTheme=M.normalizeTheme(theme);
  if(payload)payload=M.withProofs(M.safeOrganizationReferences(payload),state?.published?.payload?.proofs||window.__OPENPROFILE_BOOTSTRAP__?.states?.[Profiles.ref]?.proofs);
  if(payload?.profileType==='organization')payload=null;
  const career=payload?.extensions?.career?.enabled?payload.extensions.career:null;
  const main=$('#career-main'), unavailable=$('#career-unavailable');
  if(!payload||!career){if(main)main.hidden=true;if(unavailable){unavailable.hidden=false;$('#career-unavailable-title').textContent='Career not published.';}return;}
  window.OpenProfileProofs?.mount(document.querySelector('.profile-card'),payload);
  document.title=(payload.displayName||'Profile')+' · Career · OpenProfile';
  const set=(sel,value)=>{const el=$(sel);if(el)el.textContent=value||'';};
  set('[data-career-name]',payload.displayName);set('[data-career-handle]','/'+payload.handle);const profilePath=$('[data-career-handle]');if(profilePath)profilePath.href=Profiles.decorateHref('/card',Profiles.ref);
  const nickname=$('[data-career-nickname]');const nicknameValue=$('[data-career-nickname-value]');if(nicknameValue)nicknameValue.textContent=payload.nickname||'';if(nickname)nickname.hidden=!payload.nickname;
  const role=$('[data-career-role]'),organization=$('[data-career-organization]'),roleCompany=$('[data-career-role-company]'),separator=$('[data-career-role-company-separator]');
  function companyText(element,name,reference){
    if(!element)return;
    element.textContent=name||'';
    const base=typeof payload.url==='string'?payload.url.slice(0,payload.url.lastIndexOf('/')):undefined;
    const url=name?M.organizationProfileURL(reference,base):'';
    if(url){const link=document.createElement('a');link.className='organization-profile-link';link.href=url;link.textContent=name;element.replaceChildren(link);}
  }
  const hasRole=Boolean(payload.jobTitle),hasOrganization=Boolean(payload.organization);
  if(role)role.textContent=payload.jobTitle||'';companyText(organization,payload.organization,payload.organizationProfile);if(separator)separator.hidden=!(hasRole&&hasOrganization);if(roleCompany)roleCompany.hidden=!hasRole&&!hasOrganization;
  function show(sel,on){const el=$(sel);if(el)el.hidden=!on;}
  const avatar=$('[data-career-avatar]');if(avatar){if(payload.photo){avatar.style.backgroundImage='url('+payload.photo+')';avatar.classList.add('has-photo');avatar.textContent='';}else avatar.textContent=M.initials(payload.displayName);}
  const profile=$('[data-career-profile-link]');if(profile)profile.href=Profiles.decorateHref('/card',Profiles.ref);
  const profileTab=$('[data-public-extension-link="profile"]');if(profileTab)profileTab.href=Profiles.decorateHref('/card',Profiles.ref);
  const careerTab=$('[data-public-extension-link="career"]');if(careerTab)careerTab.href=Profiles.decorateHref('/career',Profiles.ref);
  const walletTab=$('[data-public-extension-link="wallet"]');if(walletTab){const hasWallet=M.publicWallets(payload).length>0;walletTab.hidden=!hasWallet;if(hasWallet)walletTab.href=Profiles.decorateHref('/wallet',Profiles.ref);}
  for(const kind of ['projects','publications','services']){const link=$('[data-public-extension-link="'+kind+'"]');if(link){const on=payload.extensions?.[kind]?.enabled===true;link.hidden=!on;if(on)link.href=Profiles.decorateHref((kind==='services'?'/app/services':'/'+kind),Profiles.ref);}}
  const teamTab=$('[data-public-extension-link="team"]');if(teamTab){const total=M.teamEntries(payload).length,on=total>0;teamTab.hidden=!on;const count=$('[data-team-tab-count]',teamTab);if(count){count.textContent=on?String(total):'';count.hidden=!on;}if(on)teamTab.href=Profiles.decorateHref('/app/team',Profiles.ref);}
  const months=value=>{if(!value)return '';const [y,m]=String(value).split('-');if(!m)return y;const date=new Date(Number(y),Number(m)-1,1);return date.toLocaleDateString('en-GB',{month:'short',year:'numeric'});};
  function period(entry){const start=months(entry.startDate),end=entry.current?'Present':months(entry.endDate);return [start,end].filter(Boolean).join(' – ');}
  function renderExperience(){const host=$('[data-career-public-list="experience"]'),list=career.experience||[];if(!host)return;host.replaceChildren();for(const e of list){const article=document.createElement('article');article.className='career-public-entry';const top=document.createElement('div');top.className='career-public-entry-top';const h=document.createElement('h3');if(e.role)h.textContent=e.role;else companyText(h,e.organization,e.organizationProfile);const date=document.createElement('span');date.className='career-public-date';date.textContent=period(e);top.append(h,date);article.append(top);if(e.role&&e.organization){const org=document.createElement('p');org.className='career-public-org';companyText(org,e.organization,e.organizationProfile);article.append(org);}if(e.location){const loc=document.createElement('p');loc.className='career-public-meta';loc.textContent=e.location;article.append(loc);}if(e.description){const d=document.createElement('p');d.className='career-public-description';d.textContent=e.description;article.append(d);}host.append(article);}show('[data-career-public-section="experience"]',list.length>0);}
  function renderEducation(){const host=$('[data-career-public-list="education"]'),list=career.education||[];if(!host)return;host.replaceChildren();for(const e of list){const article=document.createElement('article');article.className='career-public-entry';const top=document.createElement('div');top.className='career-public-entry-top';const h=document.createElement('h3');h.textContent=[e.degree,e.field].filter(Boolean).join(', ')||e.institution;const date=document.createElement('span');date.className='career-public-date';date.textContent=period(e);top.append(h,date);article.append(top);if(e.institution&&h.textContent!==e.institution){const org=document.createElement('p');org.className='career-public-org';org.textContent=e.institution;article.append(org);}if(e.location){const loc=document.createElement('p');loc.className='career-public-meta';loc.textContent=e.location;article.append(loc);}if(e.description){const d=document.createElement('p');d.className='career-public-description';d.textContent=e.description;article.append(d);}host.append(article);}show('[data-career-public-section="education"]',list.length>0);}
  function renderSimple(kind,title){const host=$('[data-career-public-list="'+kind+'"]'),list=career[kind]||[];if(!host)return;host.replaceChildren();for(const e of list){const item=document.createElement('div');item.className='career-public-simple';const strong=document.createElement('strong');strong.textContent=e.name;item.append(strong);const meta=[e.issuer,months(e.date)].filter(Boolean).join(' · ');if(meta){const span=document.createElement('span');span.textContent=meta;item.append(span);}if(e.url){const a=document.createElement('a');a.href=e.url;a.target='_blank';a.rel='ugc nofollow noopener noreferrer';a.textContent='Source ↗';item.append(a);}if(e.description){const p=document.createElement('p');p.textContent=e.description;item.append(p);}host.append(item);}show('[data-career-public-section="'+kind+'"]',list.length>0);}
  function renderSkills(){const host=$('[data-career-public-list="skills"]'),list=career.skills||[];if(!host)return;host.replaceChildren();for(const e of list){const span=document.createElement('span');span.className='career-skill';span.textContent=e.name;host.append(span);}show('[data-career-public-section="skills"]',list.length>0);}
  renderExperience();renderEducation();renderSkills();renderSimple('certifications');renderSimple('awards');
  const jsonld=$('#career-structured-data');if(jsonld)jsonld.textContent=M.jsonldScript(payload);
})();
