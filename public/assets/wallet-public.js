/* Public Wallet page with the shared profile header. */
(() => {
  'use strict';
  const storage = window.OpenProfileWorkspaceStorage || localStorage;
  const M=window.OpenProfileModel, Profiles=window.OpenProfileProfiles;
  if(!M||!Profiles)return;
  const $=(s,r=document)=>r.querySelector(s);
  let state=null;
  try { state=JSON.parse(storage.getItem(Profiles.storageKey(Profiles.ref))||'null'); } catch(_) {}
  let payload=state?.published?.payload||null;
  const theme=state?.published?.theme;
  const themeRoot=document.querySelector('.full-card-view');if(themeRoot)themeRoot.dataset.profileTheme=M.normalizeTheme(theme);
  if(payload)payload=M.withProofs(M.safeOrganizationReferences(payload),state?.published?.payload?.proofs||window.__OPENPROFILE_BOOTSTRAP__?.states?.[Profiles.ref]?.proofs);
  const wallets=payload?M.publicWallets(payload):[];
  const walletEnabled=Boolean(payload&&(payload.extensions?.wallet?.enabled===true || (!payload.extensions?.wallet&&wallets.length)));
  const main=$('#wallet-main'), unavailable=$('#wallet-unavailable');
  if(!payload||!walletEnabled){if(main)main.hidden=true;if(unavailable){unavailable.hidden=false;$('#wallet-unavailable-title').textContent='Wallet not published.';}return;}
  window.OpenProfileProofs?.mount(document.querySelector('.profile-card'),payload);
  document.title=(payload.displayName||'Profile')+' · Wallet · OpenProfile';
  const set=(sel,value)=>{const el=$(sel);if(el)el.textContent=value||'';};
  const show=(sel,on)=>{const el=$(sel);if(el)el.hidden=!on;};
  set('[data-wallet-name]',payload.displayName);set('[data-wallet-handle]','/'+payload.handle);const profilePath=$('[data-wallet-handle]');if(profilePath)profilePath.href=Profiles.decorateHref('/card',Profiles.ref);
  const org=payload.profileType==='organization';
  const typeLabel=$('[data-wallet-profile-type]');if(typeLabel)typeLabel.hidden=!org;
  const nickname=$('[data-wallet-nickname]'),nicknameValue=$('[data-wallet-nickname-value]');if(nicknameValue)nicknameValue.textContent=!org?(payload.nickname||''):'';if(nickname)nickname.hidden=org||!payload.nickname;
  function companyText(element,name,reference){
    if(!element)return;
    element.textContent=name||'';
    const base=typeof payload.url==='string'?payload.url.slice(0,payload.url.lastIndexOf('/')):undefined;
    const url=name?M.organizationProfileURL(reference,base):'';
    if(url){const link=document.createElement('a');link.className='organization-profile-link';link.href=url;link.textContent=name;element.replaceChildren(link);}
  }
  const role=$('[data-wallet-role]'),company=$('[data-wallet-organization]'),roleCompany=$('[data-wallet-role-company]'),roleSep=$('[data-wallet-role-company-separator]');
  const hasRole=!org&&Boolean(payload.jobTitle),hasCompany=!org&&Boolean(payload.organization);if(role)role.textContent=hasRole?payload.jobTitle:'';companyText(company,hasCompany?payload.organization:'',payload.organizationProfile);if(roleSep)roleSep.hidden=!(hasRole&&hasCompany);if(roleCompany)roleCompany.hidden=!hasRole&&!hasCompany;
  const orgMeta=$('[data-wallet-organization-meta]'),tagline=$('[data-wallet-tagline]'),industry=$('[data-wallet-industry]'),orgSep=$('[data-wallet-org-meta-separator]');const industryText=org?M.industryName(payload.industry):'';const hasTagline=org&&Boolean(payload.tagline),hasIndustry=org&&Boolean(industryText);if(tagline)tagline.textContent=hasTagline?payload.tagline:'';if(industry)industry.textContent=hasIndustry?industryText:'';if(orgSep)orgSep.hidden=!(hasTagline&&hasIndustry);if(orgMeta)orgMeta.hidden=!hasTagline&&!hasIndustry;
  const legal=$('[data-wallet-organization-legal]'),legalValue=$('[data-wallet-legal-name]');if(legalValue)legalValue.textContent=org?(payload.legalName||''):'';if(legal)legal.hidden=!org||!payload.legalName;
  const avatar=$('[data-wallet-avatar]');if(avatar){if(payload.photo){avatar.style.backgroundImage='url('+payload.photo+')';avatar.classList.add('has-photo');avatar.textContent='';}else avatar.textContent=M.initials(payload.displayName);}
  const profile=$('[data-wallet-profile-link]');if(profile)profile.href=Profiles.decorateHref('/card',Profiles.ref);
  const profileTab=$('[data-public-extension-link="profile"]');if(profileTab)profileTab.href=Profiles.decorateHref('/card',Profiles.ref);
  const walletTab=$('[data-public-extension-link="wallet"]');if(walletTab)walletTab.href=Profiles.decorateHref('/wallet',Profiles.ref);
  const careerTab=$('[data-public-extension-link="career"]');if(careerTab){const hasCareer=payload.profileType!=='organization'&&payload.extensions?.career?.enabled===true;careerTab.hidden=!hasCareer;if(hasCareer)careerTab.href=Profiles.decorateHref('/career',Profiles.ref);}
  for(const kind of ['projects','publications','services']){const link=$('[data-public-extension-link="'+kind+'"]');if(link){const on=payload.extensions?.[kind]?.enabled===true;link.hidden=!on;if(on)link.href=Profiles.decorateHref((kind==='services'?'/app/services':'/'+kind),Profiles.ref);}}
  const teamTab=$('[data-public-extension-link="team"]');if(teamTab){const total=M.teamEntries(payload).length,on=total>0;teamTab.hidden=!on;const count=$('[data-team-tab-count]',teamTab);if(count){count.textContent=on?String(total):'';count.hidden=!on;}if(on)teamTab.href=Profiles.decorateHref('/app/team',Profiles.ref);}
  const host=$('[data-wallet-public-list]');
  const icon=name=>'<svg aria-hidden="true" class="icon" viewBox="0 0 24 24">'+(window.OpenProfileIcons?.[name]||'')+'</svg>';
  const copy=async value=>{try{await navigator.clipboard.writeText(value);}catch(_){const t=document.createElement('textarea');t.value=value;t.style.position='fixed';t.style.opacity='0';document.body.append(t);t.select();document.execCommand('copy');t.remove();}};
  if(!wallets.length&&host){const empty=document.createElement('p');empty.className='wallet-public-empty';empty.textContent='No public payment methods yet.';host.append(empty);}
  for(const w of wallets){
    const row=document.createElement('article');row.className='wallet-public-entry';
    const mark=document.createElement('span');mark.className='wallet-provider-mark';mark.setAttribute('aria-hidden','true');mark.textContent=M.Wallet.PROVIDERS[w.provider]?.mark||w.label.slice(0,2).toUpperCase();
    const info=document.createElement('div');info.className='wallet-public-info';
    const title=document.createElement('strong');title.textContent=w.label;info.append(title);
    if(w.url){const a=document.createElement('a');a.href=w.url;a.target='_blank';a.rel='ugc nofollow noopener noreferrer';a.textContent=w.provider==='paypal'?'paypal.me/'+new URL(w.url).pathname.split('/').at(-1):w.url.replace(/^https:\/\/(www\.)?/,'');info.append(a);const arrow=document.createElement('span');arrow.className='wallet-public-arrow';arrow.innerHTML=icon('arrow-up-right');row.append(mark,info,arrow);}
    else {const code=document.createElement('code');code.textContent=w.address;info.append(code);const network=document.createElement('span');network.className='wallet-public-network';network.textContent='Bitcoin mainnet';info.append(network);const button=document.createElement('button');button.type='button';button.className='button button-quiet wallet-public-copy';button.innerHTML=icon('copy')+' Copy address';button.addEventListener('click',()=>copy(w.address));row.append(mark,info,button);}
    host?.append(row);
  }
  const jsonld=$('#wallet-structured-data');if(jsonld)jsonld.textContent=M.jsonldScript(payload);
})();
