/* OpenProfile profile data and public formats.
 * Only an explicit download may fetch an original photo from this instance.
 * Visibility is an allowlist. The production backend must independently enforce it.
 * JSContact: RFC 9553 + RFC 9982 (2.0); JMAP sync is deliberately NOT implemented.
 */
(function (root, factory) {
  const commonJS = typeof module === 'object' && module.exports;
  const api = factory(commonJS ? require('./wallet.js') : root.OpenProfileWallet, commonJS ? require('./pgp.js') : root.OpenProfilePGP,
    commonJS ? require('../../config/reserved_handles.json') : root.OpenProfileReservedHandles);
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.OpenProfileModel = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function (Wallet, PGP, reservedHandles) {
  'use strict';
  // The server and Node tools read the same config file. Browser pages receive
  // its normalized contents from Twig before this deferred script executes.
  const normalizeHandle = value => String(value ?? '').replace(/^[\x00\t\n\v\r ]+|[\x00\t\n\v\r ]+$/g, '').toLowerCase();
  const policyNames = Array.isArray(reservedHandles) && reservedHandles.length > 0
    && reservedHandles.every(name => typeof name === 'string' && /^[a-z0-9](?:[a-z0-9-]{0,28}[a-z0-9])?$/.test(normalizeHandle(name)))
    ? reservedHandles.map(normalizeHandle) : null;
  const RESERVED = new Set(policyNames || []);
  const THEMES = Object.freeze(['original','dark','paper','midnight','ocean','forest','rose','1337']);
  const normalizeTheme = value => value === 'matrix' ? '1337' : THEMES.includes(value) ? value : 'original';
  const VISIBILITY = ['firstName','lastName','nickname','photo','jobTitle','organization','legalName','tagline','industry','location','region','street','postalCode','bio','email'];
  const TEXT = ['firstName','lastName','nickname','handle','jobTitle','organization','organizationName','legalName','tagline','city','country','region','street','postalCode','bio','email'];
  // Match ProfileEmojiPolicy in PHP, including keycaps and emoji variants of text symbols.
  const EMOJI = /\p{Emoji}\uFE0F|[#*0-9]\u20E3|(?![#*0-9©®™‼⁉ℹ↔-↙])\p{Emoji}/u;
  const EMOJI_MESSAGE = 'Emojis are only allowed in the bio.';
  const containsEmoji = value => typeof value === 'string' && EMOJI.test(value);
  const ID = 'per_demo_7b4132e8';
  const MAX_EMAILS = 5;
  const MAX_PHONES = 5;
  const MAX_LINKS = 10;
  const MAX_EXPERTISE = 10;
  const MAX_INTERESTS = 10;
  const MAX_CAREER_EXPERIENCE = 20;
  const MAX_CAREER_EDUCATION = 12;
  const MAX_CAREER_SKILLS = 30;
  const MAX_CAREER_CERTIFICATIONS = 20;
  const MAX_CAREER_AWARDS = 20;
  const MAX_PROJECTS = 30;
  const MAX_PUBLICATIONS = 30;
  const MAX_TEAM = 50;
  const PUBLICATION_TYPES = ['Article','Book','Paper','Report','Newsletter','Podcast','Other'];
  const INDUSTRIES = [
    {id:'advertising-market-research',name:'Advertising & Market Research',isicV5:'73',isicV4:'73'},
    {id:'architecture-engineering',name:'Architecture & Engineering',isicV5:'71',isicV4:'71'},
    {id:'arts-performing-arts',name:'Arts & Performing Arts',isicV5:'90',isicV4:'90'},
    {id:'banking-financial-services',name:'Banking & Financial Services',isicV5:'64',isicV4:'64'},
    {id:'business-management-consulting',name:'Business & Management Consulting',isicV5:'70',isicV4:'70'},
    {id:'data-hosting-information-services',name:'Data, Hosting & Information Services',isicV5:'63',isicV4:'63'},
    {id:'education',name:'Education',isicV5:'85',isicV4:'85'},
    {id:'employment-hr',name:'Employment & HR Services',isicV5:'78',isicV4:'78'},
    {id:'food-beverage-services',name:'Food & Beverage Services',isicV5:'56',isicV4:'56'},
    {id:'healthcare',name:'Healthcare',isicV5:'86',isicV4:'86'},
    {id:'hospitality-accommodation',name:'Hospitality & Accommodation',isicV5:'55',isicV4:'55'},
    {id:'insurance-pensions',name:'Insurance & Pensions',isicV5:'65',isicV4:'65'},
    {id:'legal-accounting',name:'Legal & Accounting',isicV5:'69',isicV4:'69'},
    {id:'logistics-warehousing',name:'Logistics & Warehousing',isicV5:'52',isicV4:'52'},
    {id:'media-production',name:'Media Production',isicV5:'59',isicV4:'59'},
    {id:'public-administration',name:'Government & Public Administration',isicV5:'84',isicV4:'84'},
    {id:'publishing',name:'Publishing',isicV5:'58',isicV4:'58'},
    {id:'real-estate',name:'Real Estate',isicV5:'68',isicV4:'68'},
    {id:'research-development',name:'Research & Development',isicV5:'72',isicV4:'72'},
    {id:'retail',name:'Retail',isicV5:'47',isicV4:'47'},
    {id:'security-investigation',name:'Security & Investigation',isicV5:'80',isicV4:'80'},
    {id:'software-it',name:'Software & IT',isicV5:'62',isicV4:'62'},
    {id:'sports-recreation',name:'Sports & Recreation',isicV5:'93',isicV4:'93'},
    {id:'telecommunications',name:'Telecommunications',isicV5:'61',isicV4:'61'},
    {id:'travel-tourism-services',name:'Travel & Tourism Services',isicV5:'79',isicV4:'79'},
    {id:'veterinary',name:'Veterinary Services',isicV5:'75',isicV4:'75'},
    {id:'other',name:'Other',isicV5:'',isicV4:''}
  ];
  const INDUSTRY_BY_ID = Object.fromEntries(INDUSTRIES.map(item=>[item.id,item]));
  const BIO_MAX_LENGTH = 5000;
  const LEGAL_NOTICE_MAX_LENGTH = 10000;
  // Match validation and the live counter; do not split Unicode surrogate pairs.
  const bioLength = value => Array.from(String(value ?? '')).length;
  const PHONE_LABELS = ['Mobile','Work','Home','Other'];
  const EMAIL_LABELS = ['Work','Private','Other'];
  const emailLabel = value => value === 'Home' ? 'Private' : EMAIL_LABELS.includes(value) ? value : value === undefined ? 'Work' : 'Other';
  const EXTENSIONS = {json:'json',jsonld:'jsonld',md:'md',vcf:'vcf',jscontact:'jscontact.json'};
  const MIME = {json:'application/json',jsonld:'application/ld+json',md:'text/markdown',vcf:'text/vcard',jscontact:'application/jscontact+json'};
  const MAX_DOWNLOAD_PHOTO_BYTES = 4 * 1024 * 1024;
  const publicBase = () => String(globalThis.OpenProfileRuntime?.baseUrl || (globalThis.location?.origin || 'https://profiles.example')).replace(/\/+$/, '');
  const clone = obj => JSON.parse(JSON.stringify(obj));
  const clean = value => String(value ?? '').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '').trim();
  const single = value => clean(value).replace(/[\r\n]+/g, ' ');
  const nameText = value => typeof value==='string' ? single(value).replace(/\s+/gu,' ') : '';
  const emailText = value => typeof value === 'string' ? single(value).slice(0,254) : '';
  function emailAddress(value) {
    const address = typeof value === 'string' ? single(value).toLowerCase() : '';
    if (!address || address.length > 254) return '';
    const at = address.lastIndexOf('@'), local = address.slice(0,at), domain = address.slice(at+1);
    if(at < 1 || local.length > 64)return '';
    const atom=/^[a-z0-9!#$%&'*+/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&'*+/=?^_`{|}~-]+)*$/i;
    const quoted=/^"(?:[\x21\x23-\x5b\x5d-\x7e]|\\[\x20-\x7e])*"$/;
    if(!atom.test(local) && !quoted.test(local))return '';
    if(domain.startsWith('[') && domain.endsWith(']')){
      const literal=domain.slice(1,-1);
      if(/^(?:\d{1,3}\.){3}\d{1,3}$/.test(literal))return literal.split('.').every(part=>Number(part)<=255)?address:'';
      if(literal.startsWith('ipv6:')){
        try { new URL('http://['+literal.slice(5)+']/'); return address; } catch (_) { return ''; }
      }
      return '';
    }
    const labels = domain.split('.');
    return labels.length > 1 && labels.every(label => /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(label)) ? address : '';
  }
  // Encode recipient punctuation so a valid ?/#/% local part cannot become a
  // mailto query, fragment or pre-decoded header. Public addresses are validated.
  const emailURL = address => 'mailto:' + encodeURIComponent(address).replace(/%40/g,'@');
  function emailRows(input) {
    if (input && Object.hasOwn(input, 'emails')) return Array.isArray(input.emails) ? input.emails : [];
    return [{id:'email-primary',label:'Work',address:emailText(input?.email),public:input?.visibility?.email===true}];
  }
  function newId(prefix) {
    const suffix = globalThis.crypto?.randomUUID?.() || Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
    return prefix + '-' + suffix;
  }
  function rowId(value, fallback, seen) {
    let id = typeof value === 'string' && /^[A-Za-z0-9_-]{1,100}$/.test(value) && !['__proto__','constructor','prototype'].includes(value) ? value : fallback;
    while (seen.has(id)) id += '_';
    seen.add(id); return id;
  }
  function safeURL(value) {
    try { const u = new URL(single(value)); return ['https:', 'http:'].includes(u.protocol) && !u.username && !u.password ? u.href : ''; }
    catch (_) { return ''; }
  }
  function safePhoto(value) {
    if (typeof value !== 'string') return '';
    // Accept small embedded photos or a photo URL on this instance.
    if (value.length <= 900000 && /^data:image\/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$/.test(value)) return value;
    const prefix = publicBase() + '/media/profiles/';
    return value.startsWith(prefix) && /^[A-Za-z0-9_-]{1,40}\/[a-f0-9]{64}\.(png|jpg|webp)$/.test(value.slice(prefix.length)) ? value : '';
  }
  function photoMimeType(value) {
    if (!safePhoto(value)) return '';
    if (value.startsWith('data:')) return value.slice(5, value.indexOf(';'));
    return value.endsWith('.png') ? 'image/png' : value.endsWith('.webp') ? 'image/webp' : 'image/jpeg';
  }
  // Legal notices are authored independently. Never derive these details from
  // a private account email, address field or contact object.
  function normalizeLegalNotice(input) {
    return {enabled:input?.enabled === true, text:typeof input?.text === 'string' ? input.text : ''};
  }
  function validateLegalNotice(input) {
    const n=normalizeLegalNotice(input);
    if(containsEmoji(n.text))return EMOJI_MESSAGE;
    if(!n.enabled)return '';
    if(!clean(n.text))return 'Enter your legal notice or switch it off.';
    if(bioLength(n.text)>LEGAL_NOTICE_MAX_LENGTH)return 'Use 10,000 characters or fewer.';
    return '';
  }
  function publicLegalNotice(payload) {
    const text=typeof payload?.legalNotice?.text === 'string' ? clean(payload.legalNotice.text) : '';
    if(!text || bioLength(text)>LEGAL_NOTICE_MAX_LENGTH)return null;
    return {text, url:publicBase()+'/'+encodeURIComponent(single(payload.handle))+'/imprint'};
  }
  function fullName(value) {
    const first = nameText(value?.firstName);
    const last = nameText(value?.lastName);
    return [first,last].filter(Boolean).join(' ');
  }
  // Names default to public. An explicit visibility flag must be true.
  function nameIsPublic(value, key) {
    return !Object.hasOwn(value?.visibility || {}, key) || value.visibility[key] === true;
  }
  function publicNameParts(value) {
    return {firstName:nameIsPublic(value,'firstName') ? nameText(value?.firstName) : '',lastName:nameIsPublic(value,'lastName') ? nameText(value?.lastName) : ''};
  }
  function profileType(value) { return value?.profileType === 'organization' ? 'organization' : 'person'; }
  function profileName(value) { return profileType(value) === 'organization' ? single(value?.organizationName || value?.displayName) : fullName(publicNameParts(value)) || single(value?.handle); }
  function industryOption(id) { return INDUSTRY_BY_ID[single(id)] || null; }
  function industryName(value) {
    if (!value) return '';
    if (typeof value === 'string') return single(value);
    return single(value.name || value.label);
  }
  function industryRecord(draft) {
    const id=single(draft?.industryId);
    const option=industryOption(id);
    if (!option) return null;
    const name=id==='other' ? single(draft?.industryOther) : option.name;
    if (!name) return null;
    return {id,name,classification:'ISIC',revision:'5',...(option.isicV5?{code:option.isicV5}:{}),...(option.isicV4?{isicV4:option.isicV4}:{})};
  }

  function emptyWalletExtension() { return {enabled:false}; }
  function normalizeWalletExtension(input, wallets=[]) {
    const source=input&&typeof input==='object'?input:null;
    // Infer visibility from public entries only if the wallet setting is absent.
    const legacyEnabled=!source && Array.isArray(wallets) && wallets.some(entry=>entry?.public===true);
    return {enabled:source?source.enabled===true:legacyEnabled};
  }
  function emptyCareer() {
    return {enabled:false,experience:[],education:[],skills:[],certifications:[],awards:[]};
  }
  function careerDate(value) {
    const v=single(value);
    return /^\d{4}(?:-(?:0[1-9]|1[0-2]))?$/.test(v)?v:'';
  }
  const organizationProfileId = value => typeof value==='string' && /^org_[A-Za-z0-9_-]{1,60}(?![\s\S])/.test(value) ? value : '';
  function organizationProfileURL(value, base=publicBase()) {
    if(!value||typeof value!=='object'||Array.isArray(value)||!organizationProfileId(value.profileId)||typeof value.url!=='string')return '';
    const url=teamProfileURL(value.url,base);
    return url===value.url?url:'';
  }
  function normalizeOrganizationProfile(value) {
    const url=organizationProfileURL(value),handle=typeof value?.handle==='string'?value.handle:'';
    if(!url||!(/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/).test(handle)||url!==safeURL(publicBase()+'/'+encodeURIComponent(handle)))return null;
    return {profileId:value.profileId,handle,url};
  }
  function publicOrganizationProfile(value, base=publicBase()) {
    const url=organizationProfileURL(value,base);
    return url?{profileId:value.profileId,url}:null;
  }
  // Public snapshots never consult a private draft. Keep only the selected
  // organization's stable ID and safe local address in published references.
  function safeOrganizationReferences(payload) {
    const p={...payload},person=profileType(p)==='person';
    const base=typeof p.url==='string'?p.url.slice(0,p.url.lastIndexOf('/')):publicBase();
    delete p.organizationProfile;
    if(person&&p.visibility&&Object.hasOwn(p.visibility,'organization')&&p.visibility.organization!==true)delete p.organization;
    const reference=person&&single(p.organization)?publicOrganizationProfile(payload?.organizationProfile,base):null;
    if(reference)p.organizationProfile=reference;
    const career=p.extensions?.career;
    if(career&&Array.isArray(career.experience)){
      p.extensions={...p.extensions,career:{...career,experience:career.experience.filter(entry=>entry&&typeof entry==='object'&&!Array.isArray(entry)&&(!Object.hasOwn(entry,'public')||entry.public===true)).map(entry=>{
        const row={...entry};delete row.organizationProfile;
        const ref=person&&career.enabled===true&&single(row.organization)?publicOrganizationProfile(entry.organizationProfile,base):null;
        if(ref)row.organizationProfile=ref;
        return row;
      })}};
    }
    return p;
  }
  function normalizeCareer(input) {
    const source=input&&typeof input==='object'?input:{};
    const ids={experience:new Set(),education:new Set(),skills:new Set(),certifications:new Set(),awards:new Set()};
    const text=(value,max=240)=>single(value).slice(0,max);
    const experience=(Array.isArray(source.experience)?source.experience:[]).slice(0,MAX_CAREER_EXPERIENCE).map((entry,i)=>({
      id:rowId(entry?.id,'experience-'+(i+1),ids.experience),role:text(entry?.role,160),organization:Array.from(single(entry?.organization)).slice(0,200).join(''),organizationProfile:single(entry?.organization)?normalizeOrganizationProfile(entry?.organizationProfile):null,location:text(entry?.location,160),startDate:careerDate(entry?.startDate),endDate:entry?.current===true?'':careerDate(entry?.endDate),current:entry?.current===true,description:typeof entry?.description==='string'?entry.description.slice(0,3000):'',public:entry?.public===true
    }));
    const education=(Array.isArray(source.education)?source.education:[]).slice(0,MAX_CAREER_EDUCATION).map((entry,i)=>({
      id:rowId(entry?.id,'education-'+(i+1),ids.education),degree:text(entry?.degree,180),field:text(entry?.field,180),institution:text(entry?.institution,200),location:text(entry?.location,160),startDate:careerDate(entry?.startDate),endDate:careerDate(entry?.endDate),description:typeof entry?.description==='string'?entry.description.slice(0,3000):'',public:entry?.public===true
    }));
    const skills=(Array.isArray(source.skills)?source.skills:[]).slice(0,MAX_CAREER_SKILLS).map((entry,i)=>({
      id:rowId(entry?.id,'skill-'+(i+1),ids.skills),name:text(typeof entry==='string'?entry:entry?.name,100),public:typeof entry==='string'?true:entry?.public===true
    }));
    const certifications=(Array.isArray(source.certifications)?source.certifications:[]).slice(0,MAX_CAREER_CERTIFICATIONS).map((entry,i)=>({
      id:rowId(entry?.id,'certification-'+(i+1),ids.certifications),name:text(entry?.name,200),issuer:text(entry?.issuer,200),date:careerDate(entry?.date),url:single(entry?.url).slice(0,2000),public:entry?.public===true
    }));
    const awards=(Array.isArray(source.awards)?source.awards:[]).slice(0,MAX_CAREER_AWARDS).map((entry,i)=>({
      id:rowId(entry?.id,'award-'+(i+1),ids.awards),name:text(entry?.name,200),issuer:text(entry?.issuer,200),date:careerDate(entry?.date),description:typeof entry?.description==='string'?entry.description.slice(0,2000):'',public:entry?.public===true
    }));
    return {enabled:source.enabled===true,experience,education,skills,certifications,awards};
  }
  function publicCareer(career) {
    const data=normalizeCareer(career);
    if(!data.enabled)return null;
    const strip=entry=>{const {public:_,...copy}=entry;return copy;};
    const pick=list=>list.filter(entry=>entry.public).map(strip);
    const certifications=pick(data.certifications).map(entry=>({...entry,url:safeURL(entry.url)}));
    const experience=pick(data.experience).map(entry=>{const {organizationProfile,...row}=entry,reference=entry.organization?publicOrganizationProfile(organizationProfile):null;return {...row,...(reference?{organizationProfile:reference}:{})};});
    return {enabled:true,experience,education:pick(data.education),skills:pick(data.skills),certifications,awards:pick(data.awards)};
  }

  const SERVICE_PRICE_TYPES=['Not specified','Fixed price','Starting at','Price range','On request','Free'];
  const MAX_SERVICES=30;
  function emptyServices(){return {enabled:false,items:[]};}
  function normalizeServices(input){
    const source=input&&typeof input==='object'?input:{},seen=new Set();
    const str=(v,n)=>typeof v==='string'?single(v).slice(0,n):'';
    return {enabled:source.enabled===true,items:(Array.isArray(source.items)?source.items:[]).slice(0,MAX_SERVICES).filter(e=>e&&typeof e==='object'&&!Array.isArray(e)).map((e,i)=>({id:rowId(e.id,'service-'+(i+1),seen),name:str(e.name,200),description:typeof e.description==='string'?clean(e.description).replace(/\r\n?/g,'\n').slice(0,3000):'',duration:str(e.duration,100),priceType:SERVICE_PRICE_TYPES.includes(e.priceType)?e.priceType:'Not specified',price:str(e.price,30),maxPrice:str(e.maxPrice,30),currency:str(e.currency,3).toUpperCase(),priceUnit:str(e.priceUnit,100),url:str(e.url,2000),public:e.public===true}))};
  }
  const pricedService=e=>['Fixed price','Starting at','Price range'].includes(e.priceType);
  const validServicePrice=e=>/^\d{1,12}(?:\.\d{1,4})?$/.test(e.price)&&/^[A-Z]{3}$/.test(e.currency)&&(e.priceType!=='Price range'||(/^\d{1,12}(?:\.\d{1,4})?$/.test(e.maxPrice)&&Number(e.maxPrice)>=Number(e.price)));
  function publicServices(input){const s=normalizeServices(input);if(!s.enabled)return null;const items=s.items.filter(e=>e.public&&e.name).map(e=>{const {public:_,...r}=e;if(pricedService(r)&&!validServicePrice(r))r.priceType='Not specified';if(!pricedService(r)){delete r.price;delete r.currency;}if(r.priceType!=='Price range')delete r.maxPrice;r.url=safeURL(r.url);return Object.fromEntries(Object.entries(r).filter(([,v])=>v!==''));});return items.length?{enabled:true,items}:null;}
  function servicePrice(e){if(e.priceType==='Free')return 'Free';if(e.priceType==='On request')return 'On request';if(!pricedService(e)||!validServicePrice(e))return '';return (e.priceType==='Starting at'?'From ':'')+e.price+(e.priceType==='Price range'?'–'+e.maxPrice:'')+' '+e.currency+(e.priceUnit?' / '+e.priceUnit:'');}
  function serviceOffers(p){return (p.extensions?.services?.enabled?p.extensions.services.items||[]:[]).map(e=>{const offer={'@type':'Offer','op:priceType':e.priceType,itemOffered:{'@type':'Service',name:e.name,provider:{'@id':p.url},...(e.duration?{'op:duration':e.duration}:{}),...(e.description?{description:e.description}:{}),...(e.url?{url:e.url}:{})}};if(pricedService(e)&&validServicePrice(e)){offer.priceCurrency=e.currency;if(e.priceType==='Fixed price')offer.price=e.price;else offer.priceSpecification={'@type':'PriceSpecification',minPrice:e.price,priceCurrency:e.currency,...(e.priceType==='Price range'?{maxPrice:e.maxPrice}:{})};if(e.priceUnit){offer.priceSpecification={...(offer.priceSpecification||{'@type':'UnitPriceSpecification',price:e.price,priceCurrency:e.currency}),unitText:e.priceUnit};}}if(e.priceType==='Free')offer.price='0';return offer;});}
  function emptyProjects() { return {enabled:false,items:[]}; }
  function emptyPublications() { return {enabled:false,items:[]}; }
  function normalizeProjects(input) {
    const source=input&&typeof input==='object'?input:{}; const seen=new Set();
    const items=(Array.isArray(source.items)?source.items:[]).slice(0,MAX_PROJECTS).map((entry,i)=>({
      id:rowId(entry?.id,'project-'+(i+1),seen), title:single(entry?.title).slice(0,200), role:single(entry?.role).slice(0,160), organization:single(entry?.organization).slice(0,200),
      startDate:careerDate(entry?.startDate), endDate:entry?.current===true?'':careerDate(entry?.endDate), current:entry?.current===true,
      url:single(entry?.url).slice(0,2000), description:typeof entry?.description==='string'?entry.description.slice(0,3000):'', public:entry?.public===true
    }));
    return {enabled:source.enabled===true,items};
  }
  function publicProjects(input) {
    const data=normalizeProjects(input); if(!data.enabled)return null;
    return {enabled:true,items:data.items.filter(entry=>entry.public).map(entry=>{const {public:_,...copy}=entry;copy.url=safeURL(copy.url);return copy;})};
  }
  function normalizePublications(input) {
    const source=input&&typeof input==='object'?input:{}; const seen=new Set();
    const items=(Array.isArray(source.items)?source.items:[]).slice(0,MAX_PUBLICATIONS).map((entry,i)=>({
      id:rowId(entry?.id,'publication-'+(i+1),seen), title:single(entry?.title).slice(0,240), type:PUBLICATION_TYPES.includes(entry?.type)?entry.type:'Article',
      publisher:single(entry?.publisher).slice(0,200), date:careerDate(entry?.date), url:single(entry?.url).slice(0,2000), description:typeof entry?.description==='string'?entry.description.slice(0,3000):'', public:entry?.public===true
    }));
    return {enabled:source.enabled===true,items};
  }
  function publicPublications(input) {
    const data=normalizePublications(input); if(!data.enabled)return null;
    return {enabled:true,items:data.items.filter(entry=>entry.public).map(entry=>{const {public:_,...copy}=entry;copy.url=safeURL(copy.url);return copy;})};
  }
  function emptyInterests() { return {enabled:false,items:[]}; }
  const interestName=value=>typeof value==='string'?Array.from(single(value).replace(/[\s\u0085\u180E]+/gu,' ').trim()).slice(0,80).join(''):'';
  function interestId(value,fallback,seen) {
    const base=typeof value==='string'&&/^[A-Za-z0-9_-]{1,100}$/.test(value)&&!/[\r\n]/.test(value)&&!['__proto__','constructor','prototype'].includes(value)?value:fallback;
    let id=base,number=2;
    while(seen.has(id)){const suffix='_'+number++;id=base.slice(0,100-suffix.length)+suffix;}
    seen.add(id);return id;
  }
  function interestRows(value,published=false) {
    const seen=new Set();
    return (Array.isArray(value)?value:[]).slice(0,MAX_INTERESTS).map((entry,index)=>{
      if(!entry||typeof entry!=='object'||Array.isArray(entry)||!Object.keys(entry).length)return null;
      return {id:interestId(entry.id,'interest-'+(index+1),seen),name:interestName(entry.name),public:Object.hasOwn(entry,'public')?entry.public===true:published};
    }).filter(Boolean);
  }
  function normalizeInterests(input) {
    const source=input&&typeof input==='object'&&!Array.isArray(input)?input:{};
    return {enabled:source.enabled===true,items:interestRows(source.items)};
  }
  function publicInterests(input) {
    const data=normalizeInterests(input);if(!data.enabled)return null;
    const items=data.items.filter(entry=>entry.public===true&&entry.name).map(({id,name})=>({id,name}));
    return items.length?{enabled:true,items}:null;
  }
  // Public snapshots use already-published rows without importing private data.
  function interestEntries(payload) {
    if((payload?.profileType??'person')!=='person'||payload?.extensions?.interests?.enabled!==true)return [];
    return interestRows(payload.extensions.interests.items,true).filter(entry=>entry.public===true&&entry.name).map(({id,name})=>({id,name}));
  }
  function safeInterests(payload) {
    if(!payload||!Object.hasOwn(payload.extensions||{},'interests'))return payload;
    const copy={...payload,extensions:{...payload.extensions}},items=interestEntries(payload);
    if(items.length)copy.extensions.interests={enabled:true,items};else delete copy.extensions.interests;
    if(!Object.keys(copy.extensions).length)delete copy.extensions;
    return copy;
  }
  function emptyTeam() { return {enabled:false,items:[]}; }
  const teamText = value => typeof value==='string' ? Array.from(value.replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g,'').replace(/[\r\n]+/g,' ')).slice(0,160).join('') : '';
  const teamProfileId = value => typeof value==='string' && /^per_[A-Za-z0-9_-]{1,60}$/.test(value) ? value : '';
  function teamProfileURL(value, base=publicBase()) {
    const url=safeURL(value),root=safeURL(base).replace(/\/+$/,'');
    if(!url || !root || !url.startsWith(root+'/'))return '';
    return /^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/.test(url.slice(root.length+1)) ? url : '';
  }
  function normalizeTeam(input) {
    const source=input&&typeof input==='object'&&!Array.isArray(input)?input:{},seen=new Set();
    const items=(Array.isArray(source.items)?source.items:[]).slice(0,MAX_TEAM).map((entry,i)=>{
      if(!entry||typeof entry!=='object'||Array.isArray(entry))return null;
      const profileId=teamProfileId(entry.profileId),profileHandle=typeof entry.profileHandle==='string'&&/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/.test(entry.profileHandle)?entry.profileHandle:'';
      const profileUrl=profileId&&profileHandle&&teamProfileURL(entry.profileUrl)===safeURL(publicBase()+'/'+encodeURIComponent(profileHandle))?teamProfileURL(entry.profileUrl):'';
      return {id:rowId(entry.id,'team-'+(i+1),seen),name:teamText(entry.name),position:teamText(entry.position),public:entry.public===true,profileId,profileHandle:profileUrl?profileHandle:'',profileUrl};
    }).filter(Boolean);
    return {enabled:source.enabled===true,items};
  }
  function publicTeam(input) {
    const team=normalizeTeam(input);
    if(!team.enabled)return null;
    const items=team.items.filter(entry=>entry.public===true&&single(entry.name)).map(entry=>({id:entry.id,name:single(entry.name),position:single(entry.position),...(entry.profileId&&entry.profileUrl?{profileId:entry.profileId,url:entry.profileUrl}:{})}));
    return items.length?{enabled:true,items}:null;
  }
  // Re-read published Team data without consulting private drafts or links.
  function teamEntries(payload) {
    if(profileType(payload)!=='organization'||payload?.extensions?.team?.enabled!==true)return [];
    const source=payload.extensions.team.items,seen=new Set();
    const base=typeof payload.url==='string'?payload.url.slice(0,payload.url.lastIndexOf('/')):publicBase();
    return (Array.isArray(source)?source:[]).slice(0,MAX_TEAM).map((entry,i)=>{
      if(!entry||typeof entry!=='object'||Array.isArray(entry)||(Object.hasOwn(entry,'public')&&entry.public!==true)||!single(teamText(entry.name)))return null;
      const profileId=teamProfileId(entry.profileId),url=profileId?teamProfileURL(entry.url,base):'';
      return {id:rowId(entry.id,'team-'+(i+1),seen),name:single(teamText(entry.name)),position:single(teamText(entry.position)),...(profileId&&url?{profileId,url}:{})};
    }).filter(Boolean);
  }
  function teamSummary(payload) {
    return teamEntries(payload).map(entry=>entry.name+(entry.position?' — '+entry.position:'')+(entry.url?' ('+entry.url+')':'')).join('\n');
  }
  function legacyNameParts(value) {
    const display = single(value);
    if (!display) return {firstName:'',lastName:''};
    const parts = display.split(/\s+/u).filter(Boolean);
    if (parts.length === 1) return {firstName:parts[0],lastName:''};
    return {firstName:parts.slice(0,-1).join(' '),lastName:parts.at(-1)};
  }
  function empty(type='person') {
    const organization = type === 'organization';
    return {profileType:organization?'organization':'person',theme:'original',firstName:'',lastName:'',displayName:'',nickname:'',handle:'',jobTitle:'',organization:'',...(organization?{}:{organizationProfile:null}),organizationName:'',legalName:'',tagline:'',industry:'',industryId:'',industryOther:'',city:'',country:'',region:'',street:'',postalCode:'',bio:'',email:'',emails:[{id:'email-primary',label:'Work',address:'',public:false}],photo:'',phones:[{id:'phone-primary',label:'Mobile',number:'',public:false}],links:[],expertise:[],wallets:[],pgp:null,legalNotice:{enabled:false,text:''},extensions:{wallet:emptyWalletExtension(),career:emptyCareer(),projects:emptyProjects(),publications:emptyPublications(),services:emptyServices(),...(organization?{team:emptyTeam()}:{interests:emptyInterests()})},visibility:Object.fromEntries(VISIBILITY.map(k=>[k,k==='firstName'||k==='lastName']))};
  }
  function organizationEmpty() { return empty('organization'); }
  function organizationFromMeta(meta={}) {
    const d=organizationEmpty();
    d.organizationName=single(meta.name);d.displayName=d.organizationName;d.handle=single(meta.handle);
    if(meta.website)d.links=[{id:'link-website',label:'Website',url:single(meta.website),public:false}];
    d.visibility={...d.visibility,tagline:true,industry:true,bio:true};
    return d;
  }
  function example() {
    const d = empty('person');
    return Object.assign(d, {firstName:'Nora',lastName:'Winter',displayName:'Nora Winter',handle:'nora-winter',jobTitle:'Product Designer',organization:'Studio Morgen',city:'Cologne',country:'Germany',bio:'I design digital products that feel simple. And work beautifully.',email:'hello@example.org',emails:[{id:'email-primary',label:'Work',address:'hello@example.org',public:false}],links:[{id:'link-1',label:'Portfolio',url:'https://example.org',public:true},{id:'link-2',label:'LinkedIn',url:'https://www.linkedin.com/',public:false}],visibility:{...d.visibility,jobTitle:true,organization:true,location:true,bio:true}});
  }
  function normalize(input) {
    const type = profileType(input);
    const d = empty(type);
    d.theme = normalizeTheme(input?.theme);
    const hasStructuredName = Object.hasOwn(input || {},'firstName') || Object.hasOwn(input || {},'lastName');
    const legacy = type==='person' && !hasStructuredName ? legacyNameParts(input?.displayName) : null;
    for (const k of TEXT) {
      let value = typeof input?.[k] === 'string' ? input[k] : '';
      if (type==='person' && !hasStructuredName && (k === 'firstName' || k === 'lastName')) value = legacy[k];
      d[k] = k === 'bio' ? value : k==='organization'?Array.from(value).slice(0,200).join(''):value.slice(0, k==='email'?254:k==='region'?120:k==='postalCode'?24:k==='legalName'||k==='organizationName'?200:200);
    }
    if(type==='organization' && !d.organizationName) d.organizationName=single(input?.name || input?.displayName);
    if(type==='organization') {
      const explicitId=single(input?.industryId);
      const explicit=industryOption(explicitId);
      const legacyIndustry=typeof input?.industry==='string'?single(input.industry):industryName(input?.industry);
      const matched=INDUSTRIES.find(item=>item.id!=='other'&&item.name.toLowerCase()===legacyIndustry.toLowerCase());
      d.industryId=explicit?.id || matched?.id || (legacyIndustry?'other':'');
      d.industryOther=d.industryId==='other' ? single(input?.industryOther || legacyIndustry).slice(0,120) : '';
      d.industry=industryRecord(d)?.name || '';
    }
    if(type==='person')d.organizationProfile=single(d.organization)?normalizeOrganizationProfile(input?.organizationProfile):null;
    d.photo = safePhoto(input?.photo);
    for (const k of VISIBILITY) d.visibility[k] = k==='firstName'||k==='lastName' ? nameIsPublic(input,k) : input?.visibility?.[k] === true;
    d.displayName = profileName(d);
    const emailIds = new Set();
    d.emails = emailRows(input).slice(0,MAX_EMAILS).filter(e=>e && typeof e==='object' && !Array.isArray(e)).map((e,i)=>({id:rowId(e.id,'email-'+(i+1),emailIds),label:emailLabel(e.label),address:emailText(e.address),public:e.public===true}));
    // Derive the single email fields from the authoritative list.
    d.email = d.emails[0]?.address || '';
    d.visibility.email = d.emails[0]?.public === true;
    const phones = Array.isArray(input?.phones) ? input.phones : [{id:'phone-primary',label:'Mobile',number:input?.phone||'',public:input?.visibility?.phone===true}];
    const phoneIds = new Set(), linkIds = new Set(), expertiseIds = new Set(), walletIds = new Set();
    d.phones = phones.slice(0,MAX_PHONES).map((p,i)=>({id:rowId(p?.id,'phone-'+(i+1),phoneIds),label:PHONE_LABELS.includes(p?.label)?p.label:'Other',number:typeof p?.number==='string'?p.number.slice(0,80):'',public:p?.public===true}));
    d.links = Array.isArray(input?.links) ? input.links.slice(0,MAX_LINKS).map((l,i)=>({id:rowId(l?.id,'link-'+(i+1),linkIds),label:single(l?.label).slice(0,50),url:single(l?.url).slice(0,2000),public:l?.public===true})) : [];
    d.expertise = Array.isArray(input?.expertise) ? input.expertise.slice(0,MAX_EXPERTISE).map((e,i)=>({id:rowId(e?.id,'expertise-'+(i+1),expertiseIds),name:single(typeof e==='string'?e:e?.name).slice(0,80),public:typeof e==='string'?true:e?.public===true})) : [];
    d.wallets = Array.isArray(input?.wallets) ? input.wallets.slice(0,Wallet.MAX_WALLETS).map((w,i)=>({
      id:rowId(w?.id,'wallet-'+(i+1),walletIds),
      provider:Object.hasOwn(Wallet.PROVIDERS,w?.provider)?w.provider:'',
      value:typeof w?.value==='string'?w.value.slice(0,512):'',public:w?.public===true
    })) : [];
    d.pgp = PGP.normalize(input?.pgp);
    d.legalNotice = normalizeLegalNotice(input?.legalNotice);
    d.extensions = {wallet:normalizeWalletExtension(input?.extensions?.wallet,d.wallets),career:normalizeCareer(input?.extensions?.career),projects:normalizeProjects(input?.extensions?.projects),publications:normalizePublications(input?.extensions?.publications),services:normalizeServices(input?.extensions?.services),...(type==='organization'?{team:normalizeTeam(input?.extensions?.team)}:{interests:normalizeInterests(input?.extensions?.interests)})};
    return d;
  }
  function validateHandle(value, currentHandle = '') {
    const handle = normalizeHandle(value);
    if (!/^[a-z0-9][a-z0-9-]{1,28}[a-z0-9]$/.test(handle)) return 'Use 3–30 lowercase letters, numbers or hyphens. Start and end with a letter or number.';
    if (!policyNames) return 'Username checks are unavailable. Reload the page and try again.';
    if (RESERVED.has(handle) && handle !== normalizeHandle(currentHandle)) return 'This username is reserved for OpenProfile.';
    return '';
  }
  function validateEmojiFields(d, errors) {
    for (const key of TEXT) {
      if (key !== 'bio' && key !== 'email' && containsEmoji(d[key])) errors[key] = EMOJI_MESSAGE;
    }
    if (containsEmoji(d.industryOther) || containsEmoji(d.industry)) errors.industry = EMOJI_MESSAGE;

    // Keep the editor's row error keys, including private and disabled entries.
    const ext = d.extensions || {}, career = ext.career || {};
    const groups = {
      email: emailRows(d), phone: d.phones, link: d.links, wallet: d.wallets, expertise: d.expertise,
      interest: ext.interests?.items, project: ext.projects?.items, service: ext.services?.items,
      publication: ext.publications?.items, team: ext.team?.items,
      careerExperience: career.experience, careerEducation: career.education, careerSkill: career.skills,
      careerCertification: career.certifications, careerAward: career.awards,
    };
    for (const [prefix, rows] of Object.entries(groups)) {
      if (!Array.isArray(rows)) continue;
      rows.forEach((row, i) => {
        if (typeof row === 'string' ? containsEmoji(row) : Object.values(row || {}).some(containsEmoji)) {
          errors[prefix + i] = EMOJI_MESSAGE;
        }
      });
    }
  }
  function validate(d, currentHandle = '') {
    const errors = {};
    const type=profileType(d);
    if(type==='organization'){
      if(!single(d.organizationName))errors.organizationName='Enter the organization name.';
      if(single(d.organizationName).length>200)errors.organizationName='Use 200 characters or fewer.';
      if(single(d.legalName).length>200)errors.legalName='Use 200 characters or fewer.';
      if(single(d.tagline).length>200)errors.tagline='Use 200 characters or fewer.';
      if(d.industryId && !industryOption(d.industryId))errors.industry='Choose an industry from the list.';
      if(d.industryId==='other' && !single(d.industryOther))errors.industry='Enter an industry name or choose another option.';
      if(single(d.industryOther).length>120)errors.industry='Use 120 characters or fewer.';
    } else {
      if (single(d.firstName).length>100) errors.firstName='Use 100 characters or fewer.';
      if (single(d.lastName).length>100) errors.lastName='Use 100 characters or fewer.';
      if (Array.from(single(d.nickname)).length>100) errors.nickname='Use 100 characters or fewer.';
    }
    const handleError = validateHandle(d.handle, currentHandle); if (handleError) errors.handle = handleError;
    emailRows(d).slice(0,MAX_EMAILS).forEach((email,i)=>{
      const address=typeof email?.address==='string'?single(email.address):'';
      if (address && !emailAddress(address)) errors['email'+i]='Please enter a valid email address.';
      if (email?.public === true && !address) errors['email'+i]='Enter an email address or keep this field private.';
    });
    if (bioLength(d.bio)>BIO_MAX_LENGTH) errors.bio='Use 5,000 characters or fewer.';
    if (single(d.region).length>120) errors.region='Use 120 characters or fewer.';
    if (single(d.street).length>200) errors.street='Use 200 characters or fewer.';
    if (single(d.postalCode).length>24) errors.postalCode='Use 24 characters or fewer.';
    (d.phones||[]).forEach((p,i)=>{
      const n=single(p.number);
      if (n && (n.length>80 || !/\d/.test(n) || !/^[+\d\s()./#*;,xXeEtTnN-]+$/.test(n))) errors['phone'+i]='Enter a phone number, including its country code where possible.';
      if (p.public && !n) errors['phone'+i]='Enter a number or keep this field private.';
    });
    for (const [i,link] of (d.links||[]).entries()) {
      if (!single(link.label)) errors['link'+i]='Please add a label for this link.';
      if (!safeURL(link.url)) errors['link'+i]='Please enter a full http:// or https:// URL.';
    }
    for (const [i,entry] of (d.expertise||[]).entries()) {
      if (!single(entry.name)) errors['expertise'+i]='Please add an expertise topic.';
      if (Array.from(single(entry.name)).length>80) errors['expertise'+i]='Use 80 characters or fewer.';
    }
    if(type==='person'&&d.extensions?.interests?.enabled===true)(Array.isArray(d.extensions.interests.items)?d.extensions.interests.items:[]).slice(0,MAX_INTERESTS).forEach((entry,index)=>{
      if(!interestName(entry?.name))errors['interest'+index]='Please add an interest.';
      else if(Array.from(single(entry.name).replace(/[\s\u0085\u180E]+/gu,' ').trim()).length>80)errors['interest'+index]='Use 80 characters or fewer.';
    });
    if(type==='person' && d.extensions?.career?.enabled){
      const career=d.extensions.career;
      career.experience.forEach((entry,i)=>{if(!single(entry.role)&&!single(entry.organization))errors['careerExperience'+i]='Add a role or organization.';});
      career.education.forEach((entry,i)=>{if(!single(entry.degree)&&!single(entry.institution))errors['careerEducation'+i]='Add a degree or institution.';});
      career.skills.forEach((entry,i)=>{if(!single(entry.name))errors['careerSkill'+i]='Add a skill.';});
      career.certifications.forEach((entry,i)=>{if(!single(entry.name))errors['careerCertification'+i]='Add a certification name.';else if(single(entry.url)&&!safeURL(entry.url))errors['careerCertification'+i]='Use a full http:// or https:// credential URL.';});
      career.awards.forEach((entry,i)=>{if(!single(entry.name))errors['careerAward'+i]='Add an award name.';});
    }
    if(d.extensions?.projects?.enabled)d.extensions.projects.items.forEach((entry,i)=>{if(!single(entry.title))errors['project'+i]='Add a project title.';else if(single(entry.url)&&!safeURL(entry.url))errors['project'+i]='Use a full http:// or https:// project URL.';});
    if(d.extensions?.services?.enabled)d.extensions.services.items.forEach((e,i)=>{if(!e.name)errors['service'+i]='Add a service name.';else if(pricedService(e)&&!validServicePrice(e))errors['service'+i]='Enter a valid amount, currency and range.';else if(e.url&&!safeURL(e.url))errors['service'+i]='Enter a valid website URL.';});
    if(d.extensions?.publications?.enabled)d.extensions.publications.items.forEach((entry,i)=>{if(!single(entry.title))errors['publication'+i]='Add a publication title.';else if(single(entry.url)&&!safeURL(entry.url))errors['publication'+i]='Use a full http:// or https:// publication URL.';});
    if(type==='organization'&&d.extensions?.team?.enabled===true)(d.extensions.team.items||[]).forEach((entry,i)=>{
      if(entry.public===true&&!single(entry.name))errors['team'+i]='Add a name or keep this team member private.';
      else if(Array.from(single(entry.name)).length>160||Array.from(single(entry.position)).length>160)errors['team'+i]='Use 160 characters or fewer for name and position.';
    });
    (d.wallets||[]).forEach((w,i)=>{const message=Wallet.validate(w.provider,w.value);if(message)errors['wallet'+i]=message;});
    if(d.pgp && !PGP.normalize(d.pgp))errors.pgp='Please replace or remove the invalid public key under Verification.';
    const legalError=validateLegalNotice(d.legalNotice);if(legalError)errors.legalNotice=legalError;
    validateEmojiFields(d, errors);
    return errors;
  }
  /** Explicit allowlist. No verification status, secrets, or private draft metadata. */
  function project(draft, meta={}) {
    const d = normalize(draft), handle = single(d.handle), type=profileType(d);
    const p = {schemaVersion:'0.8',profileType:type,id:meta.id||ID,handle,url:publicBase()+'/'+encodeURIComponent(handle),displayName:profileName(d)};
    if(type==='organization'){
      p.name=single(d.organizationName);
      for(const k of ['legalName','tagline','bio'])if(d.visibility[k]&&clean(d[k]))p[k]=k==='bio'?clean(d[k]):single(d[k]);
      if(d.visibility.industry){const industry=industryRecord(d);if(industry)p.industry=industry;}
      const expertise=(d.expertise||[]).filter(e=>e.public&&single(e.name)).map(e=>single(e.name));if(expertise.length)p.expertise=expertise;
    }else{
      // Explicit empty name parts prevent a fallback to displayName.
      Object.assign(p,publicNameParts(d));
      for (const k of ['nickname','jobTitle','organization','bio']) if (d.visibility[k] && clean(d[k])) p[k]=k==='bio'?clean(d[k]):single(d[k]);
      const organizationProfile=p.organization?publicOrganizationProfile(d.organizationProfile):null;if(organizationProfile)p.organizationProfile=organizationProfile;
    }
    if (meta.updatedAt) p.updatedAt=meta.updatedAt;
    const loc={};
    if(d.visibility.region && single(d.region))loc.region=single(d.region);
    if(d.visibility.street && single(d.street))loc.street=single(d.street);
    if(d.visibility.postalCode && single(d.postalCode))loc.postalCode=single(d.postalCode);
    if(d.visibility.location){if(single(d.city))loc.city=single(d.city);if(single(d.country))loc.country=single(d.country);}
    if(Object.keys(loc).length)p.location=loc;
    if (d.visibility.photo && safePhoto(d.photo)) p.photo=d.photo;
    const emails=publicEmails({emails:d.emails.filter(e=>e.public===true)});if(emails.length){p.emails=emails;p.email=emails[0].address;}
    const phones=d.phones.filter(n=>n.public && single(n.number)).map(n=>({id:n.id,label:n.label,number:single(n.number)}));if(phones.length)p.phones=phones;
    const links=d.links.filter(l=>l.public && single(l.label) && safeURL(l.url)).map(l=>({id:l.id,label:single(l.label),url:safeURL(l.url)}));if(links.length)p.links=links;
    const walletEnabled=d.extensions?.wallet?.enabled===true;const wallets=walletEnabled?d.wallets.filter(w=>w.public).map(w=>{const entry=Wallet.parse(w.provider,w.value);return entry?{id:w.id,...entry}:null;}).filter(Boolean):[];if(wallets.length)p.wallets=wallets;
    const pgp=PGP.publicRecord(d.pgp);if(pgp)p.pgp=pgp;
    const extensions={};
    if(walletEnabled)extensions.wallet={enabled:true,url:p.url+'/wallet'};
    if(type==='person'){
      const interests=publicInterests(d.extensions?.interests);if(interests)extensions.interests=interests;
      const career=publicCareer(d.extensions?.career);
      if(career)extensions.career={...career,url:p.url+'/career'};
    }
    const projects=publicProjects(d.extensions?.projects);if(projects)extensions.projects={...projects,url:p.url+'/projects'};
    const services=publicServices(d.extensions?.services);if(services)extensions.services={...services,url:p.url+'/services'};
    const publications=publicPublications(d.extensions?.publications);if(publications)extensions.publications={...publications,url:p.url+'/publications'};
    if(type==='organization'){const team=publicTeam(d.extensions?.team);if(team)extensions.team={...team,url:p.url+'/team'};}
    if(Object.keys(extensions).length)p.extensions=extensions;
    if(d.legalNotice.enabled && !validateLegalNotice(d.legalNotice))p.legalNotice={text:clean(d.legalNotice.text),url:p.url+'/imprint'};
    return p;
  }
  // Read old PUBLIC snapshots without consulting the current private draft.
  function publicEmails(p) {
    const rows=p && Object.hasOwn(p,'emails')?(Array.isArray(p.emails)?p.emails:[]):[{id:'email-primary',label:'Work',address:p?.email}];
    const addresses=new Set(),ids=new Set(),out=[];
    rows.slice(0,MAX_EMAILS).forEach((email,i)=>{
      if(!email || typeof email!=='object' || Array.isArray(email) || (Object.hasOwn(email,'public') && email.public!==true))return;
      const address=emailAddress(email?.address);
      if(!address || addresses.has(address))return;
      addresses.add(address);
      out.push({id:rowId(email?.id,'email-'+(i+1),ids),label:emailLabel(email?.label),address});
    });
    return out;
  }
  function publicPhones(p) {
    if (Array.isArray(p.phones)) return p.phones.filter(n=>single(n?.number)).map((n,i)=>({id:n.id||'phone-'+(i+1),label:single(n.label)||'Other',number:single(n.number)}));
    return p.phone ? [{id:'phone-primary',label:'Mobile',number:single(p.phone)}] : [];
  }
  // Revalidate public snapshots before displaying links. Never consult a private draft.
  function publicWallets(p) {
    const seen=new Set();
    return (Array.isArray(p?.wallets)?p.wallets:[]).slice(0,Wallet.MAX_WALLETS).map((w,i)=>{
      const entry=Wallet.parse(w?.provider,w?.provider==='bitcoin'?w.address:w?.url);
      return entry?{id:rowId(w?.id,'wallet-'+(i+1),seen),...entry}:null;
    }).filter(Boolean);
  }
  function walletSummary(p) {
    return publicWallets(p).map(w=>w.label+(w.address?' · Bitcoin mainnet: ':': ')+(w.address||w.url)).join('\n');
  }
  function addressText(location) {
    if(!location)return '';
    const l=location;
    if(!l.street&&!l.postalCode)return [l.city,l.region,l.country].filter(Boolean).join(', ');
    return [l.street,[l.postalCode,l.city].filter(Boolean).join(' '),l.region,l.country].filter(Boolean).join('\n');
  }
  function publicLabels(p) {
    const org=p?.profileType==='organization';
    const names=org?{legalName:'Legal name',tagline:'Tagline',industry:'Industry',photo:'Logo',bio:'Description'}:{nickname:'Nickname',photo:'Photo',jobTitle:'Role',organization:'Company',bio:'Bio'};
    const hasName=single(p.firstName)||single(p.lastName)||(!Object.hasOwn(p,'firstName')&&!Object.hasOwn(p,'lastName')&&single(p.displayName));
    const result=[org?'Organization name & profile address':hasName?'Name & profile address':'Username & profile address',...Object.keys(names).filter(k=>p[k]).map(k=>names[k])];
    if(org&&Array.isArray(p.expertise)&&p.expertise.length)result.push(...p.expertise.map(topic=>'Expertise: '+topic));
    if(p.location?.region)result.push('State / region');if(p.location?.street)result.push('Street');if(p.location?.postalCode)result.push('ZIP / postal code');if(p.location?.city||p.location?.country)result.push('Location');
    result.push(...publicEmails(p).map(e=>e.label+' email'),...publicPhones(p).map(n=>n.label+' phone'),...(p.links||[]).map(l=>l.label));
    result.push(...publicWallets(p).map(w=>w.label+' receiving details'));
    if(PGP.fromPayload(p))result.push('PGP public key (including embedded identities)');
    if(publicLegalNotice(p))result.push('Legal notice (all details entered)');
    if(p?.extensions?.wallet?.enabled)result.push('Wallet');
    if(p?.extensions?.career?.enabled)result.push('Career');
    if(p?.extensions?.projects?.enabled)result.push('Projects');
    if(p?.extensions?.services?.enabled)result.push('Services');
    if(p?.extensions?.publications?.enabled)result.push('Publications');
    result.push(...teamEntries(p).map(entry=>'Team: '+entry.name));
    result.push(...interestEntries(p).map(entry=>'Interest: '+entry.name));
    return result;
  }
  // Normalize both public projections before comparing their visible content.
  function publicationContent(payload) {
    if(!payload)return null;
    payload=safeOrganizationReferences(payload);
    const type=profileType(payload),out={profileType:type};
    const keys=['handle','nickname','jobTitle','organization','organizationProfile','legalName','tagline','bio','photo','industry','expertise','location'];
    for(const key of keys)if(payload[key]!==undefined)out[key]=payload[key];
    if(type==='organization')out.displayName=single(payload.name||payload.displayName);
    else {
      const structured=Object.hasOwn(payload,'firstName')||Object.hasOwn(payload,'lastName');
      const parts=structured?payload:legacyNameParts(payload.displayName);
      out.firstName=nameText(parts.firstName);out.lastName=nameText(parts.lastName);
      out.displayName=fullName(parts)||single(payload.handle);
    }
    out.emails=publicEmails(payload).map(({address,label})=>({address,label}));
    out.phones=publicPhones(payload).map(({number,label})=>({number,label}));
    out.links=(payload.links||[]).map(({url,label})=>({url:safeURL(url),label}));
    out.wallets=publicWallets(payload).map(({id,...wallet})=>wallet);
    const pgp=PGP.fromPayload(payload);if(pgp)out.pgp={armored:pgp.armored,fingerprint:pgp.fingerprint};
    const legal=publicLegalNotice(payload);if(legal)out.legalNotice={text:legal.text};
    out.extensions={};
    for(const key of ['wallet','career','projects','publications','services']){
      const entry=payload.extensions?.[key];
      if(entry?.enabled===true){const {url,...content}=entry;out.extensions[key]=content;}
    }
    const team=teamEntries(payload);if(team.length)out.extensions.team={enabled:true,items:team};
    const interests=interestEntries(payload);if(interests.length)out.extensions.interests={enabled:true,items:interests};
    if(out.wallets.length&&!out.extensions.wallet)out.extensions.wallet={enabled:true};
    function canonical(value,key=''){
      if(value===undefined||value===null||value===''||value===false)return undefined;
      if(typeof value==='string'){
        const text=clean(value).replace(/\r\n?/g,'\n');
        return text?(key==='url'?safeURL(text)||text:text):undefined;
      }
      if(Array.isArray(value)){const list=value.map(item=>canonical(item)).filter(item=>item!==undefined);return list.length?list:undefined;}
      if(typeof value==='object'){
        const result={};
        for(const child of Object.keys(value).sort()){
          if(child==='id'||child==='public')continue;
          const item=canonical(value[child],child);if(item!==undefined)result[child]=item;
        }
        return Object.keys(result).length?result:undefined;
      }
      return value;
    }
    return canonical(out);
  }
  function samePublication(left,right) {
    return JSON.stringify(publicationContent(left))===JSON.stringify(publicationContent(right));
  }
  function publicationState({savedDraft,published=null,publishedTheme='original',savedAt=null,dirty=false,pending=false,failed=false,unavailable=false,currentHandle=''}={}) {
    const changes=!published||!samePublication(project(savedDraft),published)||normalizeTheme(savedDraft?.theme)!==normalizeTheme(publishedTheme);
    let reason='ready';
    if(unavailable)reason='unavailable';
    else if(pending)reason='pending';
    else if(failed)reason='failed';
    else if(dirty)reason='unsaved';
    else if(!savedAt)reason='save-first';
    else if(Object.keys(validate(savedDraft||empty(),currentHandle)).length)reason='invalid';
    else if(!changes)reason='unchanged';
    return {canPublish:reason==='ready',reason,publicChanges:changes};
  }
  function organizationSchema(name, reference) {
    return {'@type':'Organization',name,...(reference?{'@id':reference.url+'#identity',identifier:reference.profileId,url:reference.url}:{})};
  }
  const PROOF_LABELS=Object.freeze({github:'GitHub',linkedin:'LinkedIn',orcid:'ORCID',website:'Website confirmed'});
  // Only live server evidence is supplied by the workspace bridge. normalize()
  // and project() deliberately do not accept proofs from an editable draft.
  function publicProofs(payload) {
    const now=Date.now(),out=[];
    for(const row of (Array.isArray(payload?.proofs)?payload.proofs:[]).slice(0,128)) {
      if(!row||!Object.hasOwn(PROOF_LABELS,row.kind)||(Object.hasOwn(row,'public')&&row.public!==true)||(Object.hasOwn(row,'status')&&row.status!=='verified'))continue;
      const datePattern=/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/;
      if(!datePattern.test(row.verifiedAt||'')||!datePattern.test(row.expiresAt||''))continue;
      const checked=Date.parse(row.verifiedAt),expires=Date.parse(row.expiresAt);
      if(!Number.isFinite(checked)||!Number.isFinite(expires)||expires<=now||expires<=checked||checked>now+120000)continue;
      const subject=row.kind==='linkedin'?'LinkedIn account':single(typeof row.subject==='string'?row.subject:'').slice(0,2048);
      if(!subject)continue;
      const proof={id:single(typeof row.id==='string'?row.id:'').slice(0,64),kind:row.kind,label:PROOF_LABELS[row.kind],subject,verifiedAt:row.verifiedAt,expiresAt:row.expiresAt};
      const url=row.kind==='linkedin'?'':row.kind==='website'?websiteUrl(row.url):safeURL(row.url);
      if(row.kind==='orcid'&&(!orcidUrl(row.subject)||row.url!==orcidUrl(row.subject)))continue;
      if(row.kind==='website'&&(!url||url!==websiteUrl(subject)))continue;
      if(url)proof.url=url;
      if(row.kind==='linkedin'&&row.profileLinkSource==='self_published'&&typeof row.profileLink==='string'&&/^https:\/\/(?:www\.)?linkedin\.com\/in\/[A-Za-z0-9][A-Za-z0-9-]{0,199}\/?$/i.test(row.profileLink)&&!/[\r\n]/.test(row.profileLink)) {
        proof.profileLink=row.profileLink;proof.profileLinkSource='self_published';
      }
      out.push(proof);
    }
    return out;
  }
  // Syntax and MOD 11-2 validate the iD; only server evidence authenticates it.
  function orcidUrl(value) {
    if(typeof value!=='string'||value.length!==19||!/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/.test(value))return '';
    const digits=value.replace(/-/g,'');let total=0;
    for(let i=0;i<15;i++)total=(total+Number(digits[i]))*2;
    const check=(12-total%11)%11;
    return digits[15]===(check===10?'X':String(check))?'https://orcid.org/'+value:'';
  }
  // Keep the checked page exact; do not extend a proof to an entire host.
  function websiteUrl(value) {
    if(typeof value!=='string'||value.length>2048||/[\x00-\x20\x7f\\#]/.test(value))return '';
    const match=/^https:\/\/([^/?#]+)(\/[^?#]*)?(\?[^#]*)?$/i.exec(value);
    if(!match)return '';
    const authority=/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)(?::([0-9]+))?$/i.exec(match[1]);
    if(!authority||authority[1].length>253||(authority[2]!==undefined&&authority[2]!=='443'))return '';
    return 'https://'+authority[1].toLowerCase()+(match[2]||'/')+(match[3]||'');
  }
  function websiteLinkProof(payload,url) {
    const key=websiteUrl(url);
    if(!key||!(Array.isArray(payload?.links)?payload.links:[]).slice(0,128).some(link=>link&&(!Object.hasOwn(link,'public')||link.public===true)&&websiteUrl(link.url)===key))return null;
    return publicProofs(payload).find(proof=>proof.kind==='website'&&proof.url===key)||null;
  }
  function withProofs(payload,proofs) {
    if(!payload)return null;
    const result={...payload};delete result.proofs;
    const current=publicProofs({proofs});if(current.length)result.proofs=current;
    return result;
  }
  function proofSummary(payload) {
    const lines=publicProofs(payload).map(p=>p.label+': '+p.subject+(p.url&&p.url!==p.subject?' ('+p.url+')':'')+' — checked '+p.verifiedAt+'; expires '+p.expiresAt);
    if(lines.length)lines.push('These confirm the stated connection only. Check the current profile for revocations.');
    return lines.join('\n');
  }
  function proofJsonLd(payload) {
    return publicProofs(payload).map(p=>({'@type':'op:VerificationEvidence','op:kind':p.kind,'op:label':p.label,'op:subject':p.subject,...(p.url?{'op:url':{'@id':p.url}}:{}),'op:verifiedAt':p.verifiedAt,'op:expiresAt':p.expiresAt}));
  }
  function jsonld(p) {
    p=safeOrganizationReferences(p);
    const org=p?.profileType==='organization';
    const q={'@context':'https://schema.org','@type':org?'Organization':'Person','@id':p.url,name:p.displayName,url:p.url,identifier:p.id};
    if(org){
      if(p.legalName)q.legalName=p.legalName;if(p.tagline)q.slogan=p.tagline;if(p.industry?.isicV4)q.isicV4=p.industry.isicV4;if(Array.isArray(p.expertise)&&p.expertise.length)q.knowsAbout=p.expertise;if(p.photo)q.logo=p.photo;
    }else{
      if(p.firstName)q.givenName=p.firstName;if(p.lastName)q.familyName=p.lastName;if(p.nickname)q.alternateName=p.nickname;if(p.jobTitle)q.jobTitle=p.jobTitle;if(p.organization)q.worksFor=organizationSchema(p.organization,p.organizationProfile);if(p.photo)q.image=p.photo;
      const career=p.extensions?.career;
      if(career?.enabled){
        const employers=(career.experience||[]).filter(entry=>entry.organization&&entry.organizationProfile).map(entry=>({'@type':'EmployeeRole',worksFor:organizationSchema(entry.organization,entry.organizationProfile),...(entry.role?{roleName:entry.role}:{}),...(entry.startDate?{startDate:entry.startDate}:{}),...(!entry.current&&entry.endDate?{endDate:entry.endDate}:{})}));
        if(employers.length){if(q.worksFor)employers.unshift(q.worksFor);q.worksFor=employers.length===1?employers[0]:employers;}
        const current=(career.experience||[]).filter(entry=>entry.current&&entry.role).map(entry=>({'@type':'Occupation',name:entry.role}));
        if(current.length)q.hasOccupation=current.length===1?current[0]:current;
        const institutions=[...new Set((career.education||[]).map(entry=>entry.institution).filter(Boolean))];
        if(institutions.length)q.alumniOf=institutions.map(name=>({'@type':'EducationalOrganization',name}));
        const skills=(career.skills||[]).map(entry=>entry.name).filter(Boolean);if(skills.length)q.knowsAbout=skills;
        const credentials=(career.certifications||[]).filter(entry=>entry.name).map(entry=>({'@type':'EducationalOccupationalCredential',name:entry.name,...(entry.issuer?{recognizedBy:{'@type':'Organization',name:entry.issuer}}:{}),...(entry.url?{url:entry.url}:{})}));
        if(credentials.length)q.hasCredential=credentials;
        const awards=(career.awards||[]).map(entry=>entry.name).filter(Boolean);if(awards.length)q.award=awards;
      }
    }
    const team=teamEntries(p);if(team.length)q.employee=team.map(entry=>({'@type':'Person',name:entry.name,...(entry.position?{jobTitle:entry.position}:{}),...(entry.profileId?{identifier:entry.profileId}:{}),...(entry.url?{url:entry.url}:{})}));
    if(p.bio)q.description=p.bio;const emails=publicEmails(p);if(emails.length)q.email=emails.length===1?emails[0].address:emails.map(e=>e.address);
    const phones=publicPhones(p);if(phones.length)q.telephone=phones.length===1?phones[0].number:phones.map(n=>n.number);
    if(p.location)q.address={'@type':'PostalAddress',...(p.location.street?{streetAddress:p.location.street}:{}),...(p.location.postalCode?{postalCode:p.location.postalCode}:{}),...(p.location.city?{addressLocality:p.location.city}:{}),...(p.location.region?{addressRegion:p.location.region}:{}),...(p.location.country?{addressCountry:p.location.country}:{})};
    if(p.links?.length)q.subjectOf=p.links.map(l=>({'@type':'WebPage',name:l.label,url:l.url}));
    const wallets=publicWallets(p);
    if(wallets.length){q['@context']=['https://schema.org',{op:'https://openprofile.id/ns/'}];q['op:wallets']=wallets.map(w=>({'@type':'op:WalletEntry','op:provider':w.provider,'op:label':w.label,...(w.url?{'op:url':{'@id':w.url}}:{}),...(w.address?{'op:address':w.address,'op:currency':w.currency,'op:network':w.network}:{})}));}
    const interests=interestEntries(p);if(interests.length){q['@context']=['https://schema.org',{op:'https://openprofile.id/ns/'}];q['op:interests']=interests.map(entry=>entry.name);}
    const pgp=PGP.fromPayload(p);if(pgp){q['@context']=['https://schema.org',{op:'https://openprofile.id/ns/'}];q['op:pgpPublicKey']={'@type':'op:PGPPublicKey','op:fingerprint':pgp.fingerprint,'op:armored':pgp.armored};}
    const proofs=proofJsonLd(p);if(proofs.length){q['@context']=['https://schema.org',{op:'https://openprofile.id/ns/'}];q['op:proofs']=proofs;}
    const offers=serviceOffers(p);if(offers.length){q['@context']=['https://schema.org',{op:'https://openprofile.id/ns/'}];q.makesOffer=offers;}
    return q;
  }
  /** Safe for an HTML script element and equivalent to the JSON-LD download.
   * Use ONLY an already-public projection or a published public snapshot.
   * Escape HTML delimiters even when assigning with textContent, so the same
   * serializer can safely be used in a server-rendered script element later.
   */
  function jsonldScript(p) {
    return JSON.stringify(jsonld(p), null, 2)
      .replace(/</g, '\\u003c').replace(/>/g, '\\u003e').replace(/&/g, '\\u0026')
      .replace(/\u2028/g, '\\u2028').replace(/\u2029/g, '\\u2029');
  }
  const md = s => String(s).replace(/([\\`*_{}\[\]<>#+.!|()~-])/g,'\\$1');
  function organizationMarkdown(name,reference) {return reference?'['+md(name)+']('+reference.url+')':md(name);}
  function markdown(p) {
    p=safeOrganizationReferences(p);
    const org=p?.profileType==='organization';
    const lines=['# '+md(p.displayName),''];
    if(org){if(p.legalName)lines.push('Legal name: '+md(p.legalName),'');if(p.tagline)lines.push(md(p.tagline));if(industryName(p.industry))lines.push('Industry: '+md(industryName(p.industry)));if(Array.isArray(p.expertise)&&p.expertise.length){lines.push('','## Expertise','');for(const topic of p.expertise)lines.push('- '+md(topic));}}
    else {if(p.nickname)lines.push('Also known as: '+md(p.nickname),'');if(p.jobTitle)lines.push(md(p.jobTitle));if(p.organization)lines.push(organizationMarkdown(p.organization,p.organizationProfile));
      const career=p.extensions?.career;if(career?.enabled){
        if(career.experience?.length){lines.push('','## Experience','');for(const entry of career.experience){const period=[entry.startDate,entry.current?'Present':entry.endDate].filter(Boolean).join(' – ');lines.push('- **'+(entry.role?md(entry.role):organizationMarkdown(entry.organization,entry.organizationProfile))+'**'+(entry.role&&entry.organization?' · '+organizationMarkdown(entry.organization,entry.organizationProfile):'')+(period?' · '+md(period):'')+(entry.location?' · '+md(entry.location):''));if(entry.description)lines.push('  '+md(entry.description));}}
        if(career.education?.length){lines.push('','## Education','');for(const entry of career.education){const title=[entry.degree,entry.field].filter(Boolean).join(', ');const period=[entry.startDate,entry.endDate].filter(Boolean).join(' – ');lines.push('- **'+md(title||entry.institution)+'**'+(title&&entry.institution?' · '+md(entry.institution):'')+(period?' · '+md(period):''));}}
        if(career.skills?.length){lines.push('','## Skills','',career.skills.map(entry=>md(entry.name)).join(' · '));}
        if(career.certifications?.length){lines.push('','## Certifications','');for(const entry of career.certifications)lines.push('- '+md(entry.name)+(entry.issuer?' · '+md(entry.issuer):'')+(entry.date?' · '+md(entry.date):''));}
        if(career.awards?.length){lines.push('','## Awards','');for(const entry of career.awards)lines.push('- '+md(entry.name)+(entry.issuer?' · '+md(entry.issuer):'')+(entry.date?' · '+md(entry.date):''));}
      }
    }
    const projects=p.extensions?.projects;if(projects?.enabled&&projects.items?.length){lines.push('','## Projects','');for(const entry of projects.items){const period=[entry.startDate,entry.current?'Present':entry.endDate].filter(Boolean).join(' – ');let title='- **'+md(entry.title)+'**';if(entry.role)title+=' · '+md(entry.role);if(entry.organization)title+=' · '+md(entry.organization);if(period)title+=' · '+md(period);lines.push(title);if(entry.description)lines.push('  '+md(entry.description));if(entry.url)lines.push('  '+entry.url);}}
    if(p.extensions?.services?.enabled&&p.extensions.services.items?.length){lines.push('','## Services','');for(const e of p.extensions.services.items){lines.push('- **'+md(e.name)+'**'+(servicePrice(e)?' · '+md(servicePrice(e)):'')+(e.duration?' · '+md(e.duration):''));if(e.description)lines.push('  '+md(e.description));if(e.url)lines.push('  '+e.url);}}
    const publications=p.extensions?.publications;if(publications?.enabled&&publications.items?.length){lines.push('','## Publications','');for(const entry of publications.items){let title='- **'+md(entry.title)+'** · '+md(entry.type);if(entry.publisher)title+=' · '+md(entry.publisher);if(entry.date)title+=' · '+md(entry.date);lines.push(title);if(entry.description)lines.push('  '+md(entry.description));if(entry.url)lines.push('  '+entry.url);}}
    const team=teamEntries(p);if(team.length){lines.push('','## Team','');for(const entry of team)lines.push('- '+(entry.url?'['+md(entry.name)+']('+entry.url+')':md(entry.name))+(entry.position?' · '+md(entry.position):''));}
    const interests=interestEntries(p);if(interests.length){lines.push('','## Interests','');for(const entry of interests)lines.push('- '+md(entry.name));}
    if(p.location)lines.push(md(addressText(p.location)));
    if(p.bio)lines.push('',md(p.bio));for(const e of publicEmails(p))lines.push('','Email ('+md(e.label)+'): '+md(e.address));
    for(const n of publicPhones(p))lines.push('Phone ('+md(n.label)+'): '+md(n.number));
    if(p.links?.length){lines.push('');for(const l of p.links)lines.push('- ['+md(l.label)+']('+l.url.replace(/\(/g,'%28').replace(/\)/g,'%29')+')');}
    const wallets=publicWallets(p);if(wallets.length){lines.push('','## Wallet','');for(const w of wallets)lines.push(w.address?'- '+md(w.label)+' · Bitcoin mainnet: `'+w.address+'`':'- ['+md(w.label)+']('+w.url+')');}
    const legal=publicLegalNotice(p);if(legal)lines.push('','[Legal notice / Impressum]('+legal.url+')');
    const pgp=PGP.fromPayload(p);if(pgp)lines.push('','## PGP public key','','Fingerprint: `'+pgp.fingerprint+'`','','Self-published. Ownership has not been verified.','','```pgp',pgp.armored.trim(),'```');
    const proofs=proofSummary(p);if(proofs)lines.push('','## Confirmed connections','',md(proofs));
    lines.push('','Profile: '+p.url,'Profile ID: '+p.id,'');return lines.join('\n');
  }
  const vc = s => clean(s).replace(/\\/g,'\\\\').replace(/\r\n|\r|\n/g,'\\n').replace(/;/g,'\\;').replace(/,/g,'\\,');
  function fold(line) {
    const encoder=new TextEncoder();let out='',part='',bytes=0;
    for(const ch of line){const n=encoder.encode(ch).length;if(bytes+n>75){out+=part+'\r\n';part=' ';bytes=1;}part+=ch;bytes+=n;}
    return out+part;
  }
  function vcard(p) {
    p=safeOrganizationReferences(p);
    const org=p?.profileType==='organization';
    const l=['BEGIN:VCARD','VERSION:4.0','UID:'+vc(p.id),'FN:'+vc(p.displayName||p.handle),'KIND:'+(org?'org':'individual')];
    if(org){l.push('ORG:'+vc(p.legalName||p.displayName));}
    else {if(p.firstName||p.lastName)l.push('N:'+vc(p.lastName||'')+';'+vc(p.firstName||'')+';;;');if(p.nickname)l.push('NICKNAME:'+vc(p.nickname));if(p.jobTitle)l.push('TITLE:'+vc(p.jobTitle));if(p.organization)l.push('ORG:'+vc(p.organization));}
    l.push('URL:'+p.url);
    if(!org&&p.organization&&p.organizationProfile)l.push('URL;TYPE=work:'+vc(p.organizationProfile.url));
    if(!org&&p.extensions?.career?.enabled)l.push('URL;TYPE=work:'+vc(p.extensions.career.url||p.url+'/career'));
    if(p.extensions?.wallet?.enabled)l.push('URL:'+vc(p.extensions.wallet.url||p.url+'/wallet'));
    for(const key of ['projects','publications','services'])if(p.extensions?.[key]?.enabled)l.push('URL:'+vc(p.extensions[key].url||p.url+'/'+key));
    const team=teamSummary(p);if(team)l.push('URL:'+vc(p.url+'/team'));
    if(p.location)l.push('ADR:'+['','',p.location.street||'',p.location.city||'',p.location.region||'',p.location.postalCode||'',p.location.country||''].map(vc).join(';'));
    const orgMeta=org?[p.tagline&&'Tagline: '+p.tagline,industryName(p.industry)&&'Industry: '+industryName(p.industry),Array.isArray(p.expertise)&&p.expertise.length&&'Expertise: '+p.expertise.join(', ')].filter(Boolean).join('\n'):'';
    const interests=interestEntries(p).map(entry=>entry.name).join(', ');
    const walletNote=walletSummary(p),proofs=proofSummary(p),note=[orgMeta,p.bio,interests?'Interests\n'+interests:'',team?'Team\n'+team:'',walletNote?'Wallet\n'+walletNote:'',proofs?'Confirmed connections\n'+proofs:''].filter(Boolean).join('\n\n');
    if(note)l.push('NOTE:'+vc(note));for(const e of publicEmails(p)){const type={Work:'work',Private:'home'}[e.label];l.push('EMAIL'+(type?';TYPE='+type:'')+':'+vc(e.address));}
    for(const n of publicPhones(p)){const type={Mobile:'cell',Work:'work',Home:'home'}[n.label];l.push('TEL;VALUE=text'+(type?';TYPE='+type:'')+':'+vc(n.number));}
    if(p.photo)l.push('PHOTO:'+p.photo);for(const link of p.links||[])if(link.url!==p.url)l.push('URL:'+vc(link.url));for(const w of publicWallets(p))if(w.url)l.push('URL:'+vc(w.url));
    const pgp=PGP.fromPayload(p);if(pgp)l.push('KEY;MEDIATYPE=application/pgp-keys:'+PGP.dataURI(pgp));l.push('END:VCARD');return l.map(fold).join('\r\n')+'\r\n';
  }
  /** A standalone JSContact 2.0 Card, not a JMAP response or ContactCard object.
   * No invented server id/addressBookIds. Keeps a UID for future syncing.
   * RFC 9553 does not assign an extension: .jscontact.json is our URL convention.
   */
  function jscontact(p) {
    p=safeOrganizationReferences(p);
    const org=p?.profileType==='organization';
    const nameComponents=[];
    if(!org){if(p.firstName)nameComponents.push({kind:'given',value:p.firstName});if(p.lastName)nameComponents.push({kind:'surname',value:p.lastName});}
    const q={'@type':'Card',version:'2.0',uid:p.id,kind:org?'org':'individual',name:{full:p.displayName,...(nameComponents.length?{components:nameComponents,isOrdered:false}:{})}};
    if(p.updatedAt)q.updated=p.updatedAt;
    if(!org&&p.nickname)q.nicknames={nickname:{name:p.nickname}};
    if(!org&&p.organization)q.organizations={company:{name:p.organization}};
    if(!org&&p.jobTitle)q.titles={role:{name:p.jobTitle,...(p.organization?{organizationId:'company'}:{})}};
    const noteParts=[];if(org&&p.legalName&&p.legalName!==p.displayName)noteParts.push('Legal name: '+p.legalName);if(org&&p.tagline)noteParts.push('Tagline: '+p.tagline);if(org&&industryName(p.industry))noteParts.push('Industry: '+industryName(p.industry));if(org&&Array.isArray(p.expertise)&&p.expertise.length)noteParts.push('Expertise: '+p.expertise.join(', '));if(p.bio)noteParts.push(p.bio);if(noteParts.length)q.notes={bio:{note:noteParts.join('\n\n')}};
    const team=teamSummary(p);if(team){q.notes=q.notes||{};q.notes.team={note:team};}
    const interests=interestEntries(p);if(interests.length){q.notes=q.notes||{};q.notes.interests={note:interests.map(entry=>entry.name).join(', ')};}
    const proofs=proofSummary(p);if(proofs){q.notes=q.notes||{};q.notes.proofs={note:'Confirmed connections\n'+proofs};}
    const emails=publicEmails(p);if(emails.length)q.emails=Object.fromEntries(emails.map(e=>[e.id,{address:e.address,label:e.label,...(e.label==='Work'?{contexts:{work:true}}:e.label==='Private'?{contexts:{private:true}}:{})}]));
    const seen=new Set(),phones=publicPhones(p);if(phones.length)q.phones=Object.fromEntries(phones.map((n,i)=>[rowId(n.id,'phone-'+(i+1),seen),{number:n.number,label:n.label,...(n.label==='Work'?{contexts:{work:true}}:n.label==='Home'?{contexts:{private:true}}:{}),...(n.label==='Mobile'?{features:{mobile:true}}:{})}]));
    if(p.location){const address={full:addressText(p.location)};const components=[['city','locality'],['region','region'],['postalCode','postcode'],['country','country']].filter(([field])=>p.location[field]).map(([field,kind])=>({kind,value:p.location[field]}));if(components.length){address.components=components;address.isOrdered=false;}q.addresses={address};}
    const links=[['profile',{uri:p.url,label:'OpenProfile'}]], linkIds=new Set(['profile']);
    if(!org&&p.organization&&p.organizationProfile){links.push(['company',{uri:p.organizationProfile.url,label:p.organization,contexts:{work:true}}]);linkIds.add('company');}
    if(!org&&p.extensions?.career?.enabled)links.push(['career',{uri:p.extensions.career.url||p.url+'/career',label:'Career'}]);
    if(p.extensions?.wallet?.enabled)links.push(['wallet',{uri:p.extensions.wallet.url||p.url+'/wallet',label:'Wallet'}]);
    for(const [key,label] of [['projects','Projects'],['publications','Publications'],['services','Services']])if(p.extensions?.[key]?.enabled)links.push([key,{uri:p.extensions[key].url||p.url+'/'+key,label}]);
    if(team)links.push(['team',{uri:p.url+'/team',label:'Team'}]);
    for(const [i,l] of (p.links||[]).entries())links.push([rowId(l.id,'link-'+(i+1),linkIds),{uri:l.url,label:l.label}]);
    for(const [i,w] of publicWallets(p).entries()){if(w.url)links.push([rowId('wallet-'+w.id,'wallet-'+(i+1),linkIds),{uri:w.url,label:w.label}]);else {q.notes=q.notes||{};q.notes['wallet-'+w.id]={note:w.label+' receiving address (Bitcoin mainnet): '+w.address};}}
    q.links=Object.fromEntries(links);const pgp=PGP.fromPayload(p);if(pgp)q.cryptoKeys={pgp:{uri:PGP.dataURI(pgp),mediaType:PGP.MIME,label:'PGP public key'}};if(p.photo&&safePhoto(p.photo))q.media={photo:{kind:'photo',uri:p.photo,mediaType:photoMimeType(p.photo)}};return q;
  }
  function formats(payload){
    // Only server-provided proofs may appear in downloads. PGP has its own field.
    const p=withProofs(safeInterests(safeOrganizationReferences(payload)),payload?.proofs);
    for(const key of ['verification','worldId','world_id','verified','verifiedHuman'])delete p[key];
    if(p.extensions?.team){p.extensions={...p.extensions};const team=teamEntries(p);if(team.length)p.extensions.team={enabled:true,url:p.url+'/team',items:team};else delete p.extensions.team;}
    return{json:JSON.stringify(p,null,2),jsonld:JSON.stringify(jsonld(p),null,2),md:markdown(p),vcf:vcard(p),jscontact:JSON.stringify(jscontact(p),null,2)};
  }
  async function originalDownloadPhoto(value, {fetcher, origin}) {
    const url = new URL(value);
    if (!['https:', 'http:'].includes(url.protocol) || url.origin !== origin || url.username || url.password) {
      throw new Error('The original image must be loaded from this OpenProfile instance. Reload the page and try again.');
    }
    let response;
    try {
      response = await fetcher(url.href, {credentials:'same-origin', mode:'same-origin', redirect:'error', cache:'no-store'});
    } catch (_) {
      throw new Error('The original image could not be loaded. Check your connection and try the download again.');
    }
    if (!response.ok || response.redirected) throw new Error('The original image could not be loaded. Reload the page and try the download again.');
    const mediaType = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
    const supported = ['image/jpeg', 'image/png', 'image/webp'];
    const declaredSize = Number(response.headers.get('Content-Length'));
    const reader = response.body?.getReader();
    if (!reader) throw new Error('The original image could not be read. Please try the download again.');
    const chunks = [];
    let size = 0;
    try {
      if (!supported.includes(mediaType) || mediaType !== photoMimeType(value)) {
        throw new Error('The original image is not a supported JPG, PNG or WebP file.');
      }
      if (declaredSize > MAX_DOWNLOAD_PHOTO_BYTES) throw new Error('The original image exceeds the 4 MB download limit.');
      while (true) {
        const {done, value:chunk} = await reader.read();
        if (done) break;
        size += chunk.byteLength;
        if (size > MAX_DOWNLOAD_PHOTO_BYTES) throw new Error('The original image exceeds the 4 MB download limit.');
        chunks.push(chunk);
      }
      if (!size) throw new Error('The original image is empty. Please upload it again.');
    } catch (error) {
      try { await reader.cancel(); } catch (_) {}
      throw error;
    } finally { reader.releaseLock(); }
    // Encode the received bytes directly. No image decoding, canvas or conversion.
    const binary = [];
    for (const chunk of chunks) {
      for (let offset = 0; offset < chunk.length; offset += 32768) {
        binary.push(String.fromCharCode(...chunk.subarray(offset, offset + 32768)));
      }
    }
    return {uri:'data:' + mediaType + ';base64,' + btoa(binary.join('')), mediaType};
  }
  /** Explicit file export of a public projection. Preview/copy and stored drafts
   * keep URLs and the inline image limit. Only these fetched bytes
   * may exceed that limit, and are never written back to the source payload.
   */
  async function downloadFormat(payload, format, {fetcher = globalThis.fetch, origin = globalThis.location?.origin} = {}) {
    if (!Object.hasOwn(EXTENSIONS, format)) throw new Error('This download format is not available.');
    const snapshot = withProofs(safeInterests(safeOrganizationReferences(clone(payload))),payload?.proofs);
    if(snapshot.extensions?.team){const team=teamEntries(snapshot);if(team.length)snapshot.extensions.team={enabled:true,url:snapshot.url+'/team',items:team};else delete snapshot.extensions.team;}
    let originalPhoto;
    if (format !== 'md' && snapshot.photo) {
      if (!safePhoto(snapshot.photo)) throw new Error('The photo in this download is not a valid OpenProfile image.');
      if (!snapshot.photo.startsWith('data:')) {
        originalPhoto = await originalDownloadPhoto(snapshot.photo, {fetcher, origin});
        snapshot.photo = originalPhoto.uri;
      }
    }
    let value;
    if (format === 'json') value = JSON.stringify(snapshot, null, 2);
    else if (format === 'jsonld') value = JSON.stringify(jsonld(snapshot), null, 2);
    else if (format === 'md') value = markdown(snapshot);
    else if (format === 'vcf') value = vcard(snapshot);
    else {
      const card = jscontact(snapshot);
      // The general serializer still enforces the inline image limit.
      // This override can only contain the same-origin, size-checked original.
      if (originalPhoto) card.media = {photo:{kind:'photo', ...originalPhoto}};
      value = JSON.stringify(card, null, 2);
    }
    return {value, filename:(snapshot.handle || 'profile') + '.' + EXTENSIONS[format]};
  }
  function initials(name){const parts=single(name).split(/\s+/u).filter(Boolean);return(parts.length>1?[parts[0],parts.at(-1)]:parts).map(s=>Array.from(s)[0]).join('').toUpperCase()||'YOU';}
  return {containsEmoji,EMOJI_MESSAGE,MAX_SERVICES,SERVICE_PRICE_TYPES,emptyServices,normalizeServices,publicServices,servicePrice,THEMES,normalizeTheme,LEGAL_NOTICE_MAX_LENGTH,MAX_EXPERTISE,MAX_INTERESTS,MAX_CAREER_EXPERIENCE,MAX_CAREER_EDUCATION,MAX_CAREER_SKILLS,MAX_CAREER_CERTIFICATIONS,MAX_CAREER_AWARDS,MAX_PROJECTS,MAX_PUBLICATIONS,MAX_TEAM,PUBLICATION_TYPES,INDUSTRIES,industryOption,industryName,industryRecord,emptyWalletExtension,normalizeWalletExtension,emptyCareer,normalizeCareer,publicCareer,normalizeOrganizationProfile,organizationProfileURL,publicOrganizationProfile,safeOrganizationReferences,emptyProjects,normalizeProjects,publicProjects,emptyPublications,normalizePublications,publicPublications,emptyInterests,normalizeInterests,publicInterests,interestEntries,emptyTeam,normalizeTeam,publicTeam,teamEntries,teamProfileURL,teamSummary,normalizeLegalNotice,validateLegalNotice,publicLegalNotice,RESERVED,VISIBILITY,ID,MAX_EMAILS,MAX_PHONES,MAX_LINKS,BIO_MAX_LENGTH,bioLength,EMAIL_LABELS,PHONE_LABELS,EXTENSIONS,MIME,newId,clone,clean,single,emailURL,safeURL,safePhoto,fullName,profileType,profileName,legacyNameParts,empty,organizationEmpty,organizationFromMeta,example,normalize,validateHandle,validate,project,publicEmails,publicPhones,publicWallets,walletSummary,Wallet,PGP,addressText,publicLabels,publicationContent,samePublication,publicationState,PROOF_LABELS,publicProofs,websiteUrl,websiteLinkProof,withProofs,proofSummary,proofJsonLd,jsonld,jsonldScript,markdown,vcard,fold,jscontact,formats,downloadFormat,initials};
});
