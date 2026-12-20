'use strict';

const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {resolve}=require('node:path');
const {test}=require('node:test');
const vm=require('node:vm');
const template=readFileSync(resolve(__dirname,'../../templates/workspace/verification.html.twig'),'utf8');
const script=readFileSync(resolve(__dirname,'../../public/assets/profile-verification.js'),'utf8');
const editorTemplate=readFileSync(resolve(__dirname,'../../templates/workspace/editor.html.twig'),'utf8');
const profileScript=readFileSync(resolve(__dirname,'../../public/assets/profiles.js'),'utf8');

// Exercise the real template and complete controller with a dependency-free
// element/event harness. This covers interactions, not CSS layout or rendering.
class Element {
  constructor(tag,document){this.tagName=tag.toUpperCase();this.ownerDocument=document;this.attributes={};this.dataset={};this.children=[];this.listeners={};this._text='';this.value='';this.hidden=false;this.disabled=false;this.scrollLeft=0;this.tabIndex=-1;this.classList={add:name=>{this.className=[this.className,name].filter(Boolean).join(' ');}};}
  setAttribute(name,value){this.attributes[name]=String(value);if(name==='id')this.id=String(value);if(name==='class')this.className=String(value);if(name==='tabindex')this.tabIndex=Number(value);if(name==='hidden')this.hidden=true;if(name==='disabled')this.disabled=true;if(name.startsWith('data-'))this.dataset[name.slice(5).replace(/-([a-z])/g,(_,letter)=>letter.toUpperCase())]=String(value);}
  getAttribute(name){return this.attributes[name]??null;}
  hasAttribute(name){return Object.hasOwn(this.attributes,name);}
  removeAttribute(name){delete this.attributes[name];}
  append(...nodes){for(const node of nodes){const child=typeof node==='string'?this.ownerDocument.createTextNode(node):node;child.parentElement=this;this.children.push(child);}}
  prepend(...nodes){for(const node of [...nodes].reverse()){node.parentElement=this;this.children.unshift(node);}}
  replaceChildren(...nodes){for(const child of this.children)child.parentElement=null;this.children=[];this._text='';this.append(...nodes);}
  set textContent(value){this._text=String(value);this.children=[];}
  get textContent(){return this._text+this.children.map(child=>child.textContent).join('');}
  matches(selector){return selector.split(',').some(part=>{const value=part.trim();if(value.startsWith('#'))return this.id===value.slice(1);const attribute=/^\[([a-z0-9-]+)(?:="([^"]*)")?\]$/i.exec(value);if(attribute){const [_,name,expected]=attribute;const actual=name.startsWith('data-')?this.dataset[name.slice(5).replace(/-([a-z])/g,(_,letter)=>letter.toUpperCase())]:this.getAttribute(name);return expected===undefined?actual!==undefined&&actual!==null:actual===expected;}return this.tagName===value.toUpperCase();});}
  querySelectorAll(selector){return this.children.flatMap(child=>[...(child.matches(selector)?[child]:[]),...child.querySelectorAll(selector)]);}
  querySelector(selector){return this.querySelectorAll(selector)[0]||null;}
  closest(selector){return this.matches(selector)?this:this.parentElement?.closest(selector)||null;}
  contains(node){return node===this||this.children.some(child=>child.contains(node));}
  addEventListener(type,listener){(this.listeners[type]??=[]).push(listener);}
  async emit(type,options={}){const event={type,target:this,preventDefault(){},...options};for(let current=this;current;current=current.parentElement)for(const listener of current.listeners[type]||[])await listener(event);}
  getBoundingClientRect(){return {left:0,right:300};}
  focus(){this.ownerDocument.activeElement=this;}
  scrollIntoView(){}
}
function documentFromTemplate(markup=template){
  const document=new Element('document',null);document.ownerDocument=document;
  document.createElement=tag=>new Element(tag,document);
  document.createElementNS=(_,tag)=>document.createElement(tag);
  document.createTextNode=value=>{const node=document.createElement('#text');node.textContent=value;return node;};
  document.getElementById=id=>document.querySelector('#'+id);
  const stack=[document],voidTags=new Set(['area','base','br','col','embed','hr','img','input','link','meta','param','source','track','wbr']);
  for(const match of markup.matchAll(/<(\/?)([a-z][a-z0-9-]*)\b([^>]*)>/gi)){
    const [,closing,tag,attributes]=match;
    if(closing){for(let index=stack.length-1;index>0;index--)if(stack[index].tagName===tag.toUpperCase()){stack.splice(index);break;}continue;}
    const element=document.createElement(tag);
    for(const attribute of attributes.matchAll(/([^\s=/>]+)(?:="([^"]*)"|'([^']*)'|=([^\s>]+))?/g))element.setAttribute(attribute[1],attribute[2]??attribute[3]??attribute[4]??'');
    stack.at(-1).append(element);if(!voidTags.has(tag.toLowerCase()))stack.push(element);
  }
  return document;
}
const id=value=>value.repeat(32);
const fixtures={
  github:{id:id('a'),kind:'github',subject:'example',url:'https://github.com/example',status:'verified',public:false},
  linkedin:{id:id('b'),kind:'linkedin',subject:'LinkedIn account',status:'verified',public:false,profileLink:'https://www.linkedin.com/in/example-person/',profileLinkSource:'self_published'},
  orcid:{id:id('c'),kind:'orcid',subject:'0000-0002-1825-0097',url:'https://orcid.org/0000-0002-1825-0097',status:'verified',public:false},
};
async function workspace({type='person',query='',evidence=[],websites=[],verified=true,providers={github:{available:true},linkedin:{available:true},orcid:{available:true}},legacyState={}}={}){
  const document=documentFromTemplate(),location=new URL('https://profiles.example/verification'+query),requests=[];
  let records=structuredClone(evidence);
  const currentRef=type==='person'?'personal':'org_example';
  const boot={instance:{baseUrl:location.origin},api:{verification:'/api/verification'},csrf:{verification:'fixture'},current:{type},currentRef,account:{verified},states:{[currentRef]:{handle:'example-person',published:{}}}};
  const window={OpenProfileModel:require('../../public/assets/model.js'),__OPENPROFILE_BOOTSTRAP__:boot,location:{assign(url){requests.push({navigation:url});}}};
  const fetch=async(url,options={})=>{
    const path=new URL(url).pathname.replace('/api/verification',''),payload=options.body?JSON.parse(options.body):null;
    requests.push({path,method:options.method,payload});
    if(options.method==='GET')return {ok:true,status:200,json:async()=>structuredClone({evidence:records,providers,websites:websites.map(link=>({...link,evidenceIds:records.filter(proof=>proof.kind==='website'&&proof.url===link.url).map(proof=>proof.id)})),...legacyState})};
    if(path==='/orcid/start')return {ok:true,status:200,json:async()=>({authorizationUrl:'https://orcid.org/oauth/authorize?client_id=APP-TEST&scope=%2Fauthenticate&state=state'})};
    if(path==='/website/check'){
      const saved=websites.find(link=>link.id===payload.linkId);
      if(!saved||Object.hasOwn(payload,'url'))return {ok:false,status:400,json:async()=>({error:'Choose a saved profile link.'})};
      if(saved.url.includes('fails.example'))return {ok:false,status:422,json:async()=>({error:'The profile link was not found.'})};
      records=records.filter(proof=>proof.kind!=='website'||proof.url!==saved.url);
      records.push({id:id('d'),kind:'website',status:'verified',subject:saved.url,url:saved.url,public:false});
    }
    if(path.startsWith('/evidence/')&&options.method==='PATCH')records=records.map(row=>path.endsWith(row.id)?{...row,public:payload.public}:row);
    if(path.startsWith('/evidence/')&&options.method==='DELETE')records=records.filter(row=>!path.endsWith(row.id));
    return {ok:true,status:200,json:async()=>({ok:true})};
  };
  const history={state:null,replaceState(state,_,url){this.state=state;location.href=new URL(url,location).href;}};
  const copied=[];
  vm.runInNewContext(script,{window,document,location,history,fetch,URL,URLSearchParams,AbortController,setTimeout,clearTimeout,navigator:{clipboard:{writeText:async text=>{copied.push(text);}}},console});
  const tick=async()=>{for(let index=0;index<4;index++)await new Promise(resolve=>setImmediate(resolve));};
  await tick();
  return {document,location,requests,copied,records:()=>records,id:name=>document.getElementById(name),root:document.querySelector('[data-profile-verification]'),tick};
}
function selected(page,name){
  assert.equal(page.id('verification-tab-'+name).getAttribute('aria-selected'),'true');
  assert.equal(page.id('proof-refresh').hidden,name==='websites','The general Refresh action is hidden on Websites.');
  assert.equal(page.document.querySelectorAll('[role="tabpanel"]').filter(panel=>!panel.hidden).length,1);
  assert.equal(page.document.querySelectorAll('[role="tab"]').filter(tab=>!tab.hidden&&tab.tabIndex===0).length,1);
}

test('verification defaults and keyboard tabs keep only relevant sections, including legacy Overview links',async()=>{
  const page=await workspace({query:'?section=overview#overview',websites:[{id:'home',label:'Home',url:'https://example.com/about',public:false,checkable:true}]});selected(page,'accounts');
  assert.equal(page.document.querySelectorAll('[role="tab"]').filter(tab=>!tab.hidden).length,3);
  assert.equal(page.id('verification-panel-overview'),null);
  assert.equal(page.id('proof-list'),null);
  assert.equal(page.location.hash,'');
  const websites=await workspace({query:'?section=websites'});selected(websites,'websites');
  await page.id('verification-tab-accounts').emit('keydown',{key:'ArrowRight'});selected(page,'websites');
  assert.equal(page.id('proof-website-links').children.length,1);
  await page.id('verification-tab-websites').emit('keydown',{key:'End'});selected(page,'pgp');
  page.id('pgp-armored').value='Unfinished public key';
  await page.id('verification-tab-pgp').emit('keydown',{key:'Home'});selected(page,'accounts');
  await page.id('verification-tab-accounts').emit('keydown',{key:'ArrowLeft'});selected(page,'pgp');
  assert.equal(page.id('pgp-armored').value,'Unfinished public key');
  assert.equal(page.id('proof-website-links').children[0].querySelector('a').href,'https://example.com/about');
  const org=await workspace({type:'organization',query:'?profile=org_example&section=accounts'});selected(org,'websites');
  assert.equal(org.document.querySelectorAll('[role="tab"]').filter(tab=>!tab.hidden).length,2);
  assert.equal(org.location.searchParams.get('profile'),'org_example');
  await org.id('verification-tab-websites').emit('keydown',{key:'ArrowRight'});selected(org,'pgp');
});

test('each provider keeps its own link, visibility and disconnect action inside its card',async()=>{
  const page=await workspace({query:'?verification=connected&provider=github',evidence:Object.values(fixtures)});selected(page,'accounts');
  const github=page.id('proof-github-evidence'),linkedin=page.id('proof-linkedin-evidence');
  assert.equal(github.children.length,1);assert.equal(linkedin.children.length,1);
  assert.equal(github.querySelector('a').href,fixtures.github.url);
  assert.equal(github.querySelector('h4').textContent,fixtures.github.subject);
  assert.equal(linkedin.querySelector('a').href,fixtures.linkedin.profileLink);
  assert.equal(linkedin.querySelector('h4').textContent,'example-person');
  assert.equal(linkedin.querySelector('h4').querySelector('a'),linkedin.querySelector('a'));
  assert.equal(linkedin.querySelectorAll('a').length,1,'LinkedIn has one identifier link, just like GitHub.');
  assert.match(linkedin.textContent,/supplied by you/);
  assert.match(linkedin.textContent,/does not verify this profile URL/);
  assert.equal(page.id('proof-website-evidence').children.length,0);
  await github.querySelector('[data-proof-action="proof-visibility"]').emit('click');await page.tick();
  assert.equal(page.records().find(row=>row.kind==='github').public,true);
  assert.equal(github.querySelector('[data-proof-action="proof-visibility"]').getAttribute('aria-pressed'),'true');
  assert.equal(linkedin.querySelector('[data-proof-action="proof-visibility"]').getAttribute('aria-pressed'),'false');
  await github.querySelector('[data-proof-action="proof-remove"]').emit('click');await page.tick();
  assert.equal(github.children.length,0);assert.equal(linkedin.children.length,1);
  assert.equal(page.root.querySelector('[data-provider-connect="github"]').textContent,'Connect GitHub');
  assert.equal(page.location.searchParams.has('verification'),false);
});

test('LinkedIn identifiers come only from an accepted owner-published profile URL',async()=>{
  for(const url of ['https://linkedin.com/in/Example-person','https://www.linkedin.com/in/Example-person/']) {
    const page=await workspace({evidence:[{...fixtures.linkedin,profileLink:url}]});
    const heading=page.id('proof-linkedin-evidence').querySelector('h4');
    assert.equal(heading.textContent,'Example-person');
    assert.equal(heading.querySelector('a').href,url);
  }
  for(const change of [
    {profileLink:undefined},
    {profileLinkSource:'verified'},
    {profileLink:'https://linkedin.com.attacker.example/in/example-person'},
    {profileLink:'https://www.linkedin.com/company/example-person'},
    {profileLink:'https://www.linkedin.com/in/<script>alert(1)</script>'},
  ]) {
    const page=await workspace({evidence:[{...fixtures.linkedin,...change}]});
    const card=page.id('proof-linkedin-evidence'),heading=card.querySelector('h4');
    assert.equal(heading.textContent,'LinkedIn account');
    assert.equal(heading.querySelector('a'),null);
    assert.equal(card.querySelector('a').href,'/editor');
    assert.match(card.textContent,/Add your public LinkedIn profile link/);
  }
});

test('Websites places the copy button above the snippet and copies the full backlink HTML',async()=>{
  const page=await workspace({query:'?section=websites'});
  const button=page.id('proof-copy-relme'),snippet=page.id('proof-relme-link');
  assert.equal(button.parentElement.children[0],button);
  assert.equal(button.parentElement.children[1],snippet);
  assert.ok(button.querySelector('[data-icon="copy"]'));
  assert.equal(button.disabled,false);
  await button.emit('click');
  assert.deepEqual(page.copied,['<a href="https://profiles.example/example-person" rel="me">My OpenProfile</a>']);
  assert.equal(page.id('proof-feedback').textContent,'Copied to clipboard.');
});

test('Website cards distinguish initial, renewed, failed and expired checks without changing provider dates',async()=>{
  const websites=['initial','renewed','failed','expired'].map(name=>({id:name,label:name,url:'https://'+name+'.example.org/',checkable:true}));
  const dates={verifiedAt:'2026-12-17T12:00:00Z',expiresAt:'2099-01-16T12:00:00Z'};
  const evidence=websites.map((site,i)=>({id:id('abcd'[i]),kind:'website',status:'verified',subject:site.url,url:site.url,...dates}));
  evidence[1].renewal='renewed';
  evidence[2].renewal='failed';
  evidence[3].renewal='renewed';
  evidence[3].expiresAt='2000-01-16T12:00:00Z';
  evidence.push({...fixtures.github,...dates,renewal:'renewed'});
  const page=await workspace({query:'?section=websites',evidence,websites});
  const [initial,renewed,failed,expired]=page.id('proof-website-links').children;
  assert.match(initial.textContent,/Last checked .*2026 · Renews automatically/);
  assert.match(renewed.textContent,/Last checked .*2026 · Automatically renewed/);
  for(const card of [initial,renewed])assert.doesNotMatch(card.textContent,/Valid until|2099/);
  assert.match(failed.textContent,/Last checked .*2026 · Automatic renewal failed · Valid until .*2099/);
  assert.equal(failed.querySelector('[data-proof-action="website-check"]').textContent,'Check again');
  assert.match(expired.textContent,/Expired .*2000/);
  assert.doesNotMatch(expired.textContent,/Automatically renewed|Renews automatically|Valid until/);
  assert.match(page.id('proof-github-evidence').textContent,/Checked .*2026 · Valid until .*2099/);
});

test('Websites lists ten saved links in order and can check the tenth',async()=>{
  const websites=Array.from({length:11},(_,i)=>({id:'url-'+i,label:'Link '+i,url:'https://site'+i+'.example.org',checkable:true}));
  const page=await workspace({query:'?section=websites',websites});
  const list=page.id('proof-website-links');
  assert.deepEqual(list.children.map(row=>row.dataset.websiteLinkId),websites.slice(0,10).map(link=>link.id));
  await list.children[9].querySelector('[data-proof-action="website-check"]').emit('click');await page.tick();
  assert.equal(list.children[9].dataset.status,'verified');
  assert.equal(page.requests.find(r=>r.path==='/website/check').payload.linkId,'url-9');
});

test('Website checks select saved links and keep results, visibility and removal with the link',async()=>{
  const websites=[
    {id:'failing',label:'Failure example',url:'https://fails.example/about',public:false,checkable:true},
    {id:'home',label:'Homepage',url:'https://example.com/about',public:true,checkable:true},
  ];
  const page=await workspace({query:'?section=websites',websites});
  for(const name of ['proof-domain-form','proof-domain-evidence','proof-website-form','proof-website-url'])assert.equal(page.id(name),null);
  const list=page.id('proof-website-links');
  const instructions=page.id('proof-website-instructions');
  assert.equal(instructions.contains(page.id('proof-relme-link')),true);
  assert.equal(instructions.contains(page.id('proof-copy-relme')),true);
  assert.equal(instructions.contains(list),false,'Saved websites sit below the instruction card, outside its border.');
  assert.equal(list.closest('[data-proof-card]'),instructions.closest('[data-proof-card]'),'The separate areas retain their shared website behavior context.');
  assert.deepEqual(list.children.map(row=>row.dataset.websiteLinkId),['failing','home']);
  assert.deepEqual(list.children.map(row=>row.dataset.status),['unchecked','unchecked']);
  assert.equal(page.id('proof-website-empty').hidden,true);
  await list.children[0].querySelector('[data-proof-action="website-check"]').emit('click');await page.tick();selected(page,'websites');
  assert.match(page.id('proof-error').textContent,/profile link was not found/);
  assert.deepEqual(list.children.map(row=>row.dataset.websiteLinkId),['failing','home']);
  assert.equal(list.children[0].dataset.status,'unchecked','A failed check never gives a website the confirmed tint.');
  await list.children[1].querySelector('[data-proof-action="website-check"]').emit('click');await page.tick();selected(page,'websites');
  let website=list.children[1];
  assert.equal(website.dataset.status,'verified','The entire website card is confirmed even while its proof is private.');
  assert.equal(website.querySelector('a').href,'https://example.com/about');
  assert.equal(website.closest('[data-proof-card]').dataset.proofCard,'website');
  assert.equal(website.querySelector('[data-proof-action="proof-visibility"]').getAttribute('aria-pressed'),'false');
  assert.equal(website.querySelector('[data-proof-action="website-check"]').textContent,'Check again');
  assert.equal(page.id('proof-website-previous').hidden,true);
  await website.querySelector('[data-proof-action="proof-visibility"]').emit('click');await page.tick();
  assert.equal(page.records().find(row=>row.kind==='website').public,true);
  website=list.children[1];
  assert.equal(website.dataset.status,'verified','Changing visibility preserves the confirmation state.');
  await website.querySelector('[data-proof-action="proof-remove"]').emit('click');await page.tick();
  assert.equal(list.children.length,2);
  assert.equal(list.children[1].dataset.status,'unchecked','Removing confirmation also removes the confirmed card state.');
  assert.equal(list.children[1].querySelector('[data-proof-action="proof-visibility"]'),null);
  assert.equal(list.children[1].querySelector('[data-proof-action="website-check"]').textContent,'Check website');
  assert.equal(page.records().length,0);
  assert.deepEqual(page.requests.filter(request=>request.path==='/website/check').map(request=>request.payload),[{linkId:'failing'},{linkId:'home'}]);
  assert.doesNotMatch(JSON.stringify(page.requests),/domain|TXT|_openprofile/);
});

test('website card confirmation state follows expiry and excludes removed or unsupported evidence',async()=>{
  const saved={id:'home',label:'Homepage',url:'https://example.com/about',public:true,checkable:true};
  const evidence={id:id('d'),kind:'website',subject:saved.url,url:saved.url,status:'verified',public:false,expiresAt:'2099-01-01T00:00:00Z'};
  const page=await workspace({websites:[saved],evidence:[evidence]});
  assert.equal(page.id('proof-website-links').children[0].dataset.status,'verified');
  page.records()[0].expiresAt='2000-01-01T00:00:00Z';
  await page.id('verification-tab-accounts').emit('click');
  await page.id('proof-refresh').emit('click');await page.tick();
  await page.id('verification-tab-websites').emit('click');selected(page,'websites');
  const expired=page.id('proof-website-links').children[0];
  assert.equal(expired.dataset.status,'expired');
  assert.equal(expired.querySelector('[data-proof-action="proof-visibility"]'),null);
  for(const status of ['revoked','pending','failed']) {
    const inactive=await workspace({websites:[saved],evidence:[{...evidence,status}]});
    const row=inactive.id('proof-website-links').children[0];
    assert.equal(row.dataset.status,'unchecked',status);
    assert.equal(row.querySelector('[data-proof-action="proof-visibility"]'),null,status);
  }
});

test('empty and unsupported saved links are clear and cannot submit a URL',async()=>{
  const empty=await workspace({query:'?section=websites'});
  assert.equal(empty.id('proof-website-empty').hidden,false);
  assert.equal(empty.id('proof-website-links').children.length,0);
  const page=await workspace({query:'?section=websites',websites:[{id:'old',label:'Old link',url:'http://old.example.org',public:false,checkable:false,reason:'Use a public HTTPS page.'}]});
  const row=page.id('proof-website-links').children[0],check=row.querySelector('[data-proof-action="website-check"]');
  assert.equal(check.disabled,true);assert.match(row.textContent,/HTTPS/);assert.match(row.textContent,/private in your saved draft/);
  await check.emit('click');await page.tick();
  const stale=page.document.createElement('button');stale.dataset.proofAction='website-check';stale.dataset.url='https://arbitrary.example.org';stale.dataset.linkId='foreign';page.root.append(stale);
  await stale.emit('click');await page.tick();
  assert.equal(page.requests.length,1);
});

test('previous website confirmations retain privacy and removal controls without arbitrary rechecks',async()=>{
  const evidence={id:id('d'),kind:'website',subject:'https://old.example.org/',url:'https://old.example.org/',status:'verified',public:true};
  const page=await workspace({query:'?section=websites',verified:false,evidence:[evidence],websites:[{id:'new',label:'New link',url:'https://new.example.org/',public:true,checkable:true}]});
  const previous=page.id('proof-website-evidence');
  assert.equal(page.id('proof-website-previous').hidden,false);
  assert.equal(previous.children.length,1);
  assert.equal(previous.querySelector('a').href,evidence.url);
  assert.equal(previous.querySelector('[data-proof-action="website-check"]'),null);
  assert.equal(page.id('proof-website-links').querySelector('[data-proof-action="website-check"]').disabled,true);
  await previous.querySelector('[data-proof-action="proof-visibility"]').emit('click');await page.tick();
  assert.equal(page.records()[0].public,false);
  await previous.querySelector('[data-proof-action="proof-remove"]').emit('click');await page.tick();
  assert.equal(page.records().length,0);
  assert.equal(page.id('proof-website-previous').hidden,true);
});

test('ORCID uses its authenticated iD as a plain record link, with branding only in the card header',async()=>{
  const page=await workspace({query:'?verification=connected&provider=orcid',evidence:[fixtures.orcid]});selected(page,'accounts');
  const card=page.id('proof-orcid-evidence'),link=card.querySelector('a');
  assert.equal(link.href,fixtures.orcid.url);
  assert.equal(link.textContent,fixtures.orcid.subject);
  assert.equal(link.getAttribute('aria-label'),'View ORCID record — '+fixtures.orcid.subject);
  assert.equal(link.querySelector('img'),null);
  assert.equal(card.closest('[data-proof-card]').querySelectorAll('img').length,1,'The provider header keeps its ORCID icon.');
  assert.match(page.id('proof-feedback').textContent,/ORCID connected/);
  assert.equal(page.root.querySelector('[data-provider-connect="orcid"]').textContent,'Reconnect ORCID');
  await card.querySelector('[data-proof-action="proof-visibility"]').emit('click');await page.tick();
  assert.equal(page.records()[0].public,true);
  await card.querySelector('[data-proof-action="proof-remove"]').emit('click');await page.tick();
  assert.equal(card.children.length,0);
  await page.root.querySelector('[data-provider-connect="orcid"]').emit('click');await page.tick();
  assert.equal(page.requests.at(-1).navigation,'https://orcid.org/oauth/authorize?client_id=APP-TEST&scope=%2Fauthenticate&state=state');
  const unavailable=await workspace({providers:{orcid:{available:false,reason:'Not configured yet.'}}});
  assert.equal(unavailable.root.querySelector('[data-provider-connect="orcid"]').disabled,true);
  assert.equal(unavailable.id('proof-orcid-note').textContent,'Not configured yet.');
  const organization=await workspace({type:'organization'});
  assert.equal(organization.id('verification-tab-accounts').hidden,true);
  assert.equal(organization.root.querySelector('[data-provider-connect="orcid"]').disabled,true);
});

test('retired DNS state and stale action buttons cannot restore domain controls or send DNS requests',async()=>{
  assert.doesNotMatch(template,/Websites &amp; domains|WEBSITES &amp; DOMAINS|DNS|TXT|proof-domain|data-proof-card="domain"/);
  const page=await workspace({query:'?section=websites',evidence:[
    {id:id('c'),kind:'domain',status:'pending',public:false,subject:'PRIVATE_RETIRED_DOMAIN',challenge:{recordName:'_openprofile.PRIVATE_RETIRED_DOMAIN',recordValue:'PRIVATE_RETIRED_TXT'}},
    {id:id('e'),kind:'domain',status:'verified',public:true,subject:'PRIVATE_RETIRED_DOMAIN'},
    {...fixtures.github},
  ]});
  selected(page,'websites');
  assert.doesNotMatch(page.root.textContent,/PRIVATE_RETIRED_|TXT|DNS/);
  assert.equal(page.root.querySelectorAll('[data-proof-card]').length,4);
  assert.equal(page.id('proof-website-evidence').children.length,0);
  for(const action of ['domain-check','domain-restart','copy-challenge']) {
    const stale=page.document.createElement('button');stale.dataset.proofAction=action;stale.dataset.id=id('c');stale.dataset.domain='example.org';
    page.root.append(stale);await stale.emit('click');await page.tick();
  }
  assert.equal(page.requests.length,1);
  assert.equal(page.requests[0].method,'GET');
  assert.equal(page.requests[0].path,'');
});

test('the Links & Social hint opens Websites for the server-selected personal or organization profile',async()=>{
  const hint=documentFromTemplate(editorTemplate).querySelector('[data-website-verification-link]');
  assert.ok(hint);
  assert.ok(hint.closest('#panel-links'));
  const href=hint.getAttribute('href');
  assert.equal(href,'/verification?section=websites');
  const organizations=[{id:'org_example',profileId:'org_example',name:'Example organization'}];
  for(const [type,currentRef] of [['person','personal'],['organization','org_example']]) {
    const window={__OPENPROFILE_BOOTSTRAP__:{serverBacked:true,currentRef,personal:{profileId:'per_example'}}};
    vm.runInNewContext(profileScript,{window,location:new URL('https://profiles.example/editor?profile=stale-alias&section=links'),URL,URLSearchParams,
      localStorage:{getItem:key=>key==='openprofile.account.organizations.v2'?JSON.stringify(organizations):null},sessionStorage:{removeItem(){}},document:{dispatchEvent(){}}});
    const destination=new URL(window.OpenProfileProfiles.decorateHref(href),'https://profiles.example');
    assert.equal(destination.pathname,'/verification');
    assert.equal(destination.searchParams.get('profile'),type==='person'?null:'org_example');
    assert.equal(destination.searchParams.get('section'),'websites');
    const page=await workspace({type,query:destination.search});selected(page,'websites');
    assert.equal(page.location.searchParams.get('profile'),type==='person'?null:'org_example');
  }
});

test('existing public evidence can still be hidden without a verified account',async()=>{
  const unverified=await workspace({verified:false,evidence:[{...fixtures.github,public:true},fixtures.linkedin]});
  const publicToggle=unverified.id('proof-github-evidence').querySelector('[data-proof-action="proof-visibility"]');
  const privateToggle=unverified.id('proof-linkedin-evidence').querySelector('[data-proof-action="proof-visibility"]');
  assert.equal(publicToggle.disabled,false);assert.equal(privateToggle.disabled,true);
  await publicToggle.emit('click');await unverified.tick();
  assert.equal(unverified.records().find(row=>row.kind==='github').public,false);
  assert.equal(unverified.id('proof-github-evidence').querySelector('[data-proof-action="proof-visibility"]').disabled,true);
});


test('removed Work email and Affiliations tabs, forms and capabilities cannot be revived by old links',async()=>{
  assert.doesNotMatch(template,/Work email|Affiliations|company email|data-proof-picker|proof-confirm-email/);
  for(const [type,query,expected] of [
    ['person','?section=work-email#work-email-token=PRIVATE_RETIRED_CAPABILITY','accounts'],
    ['person','?section=affiliations','accounts'],
    ['organization','?profile=org_example&section=work-email#work-email-token=PRIVATE_RETIRED_CAPABILITY','websites'],
    ['organization','?profile=org_example&section=affiliations','websites'],
    ['person','?section=pgp#work-email-token=PRIVATE_RETIRED_CAPABILITY','pgp'],
    ['person','#verification-panel-work-email','accounts'],
    ['person','#affiliations','accounts'],
  ]) {
    const page=await workspace({type,query,evidence:[
      fixtures.github,
      {id:id('f'),kind:'work_email',status:'verified',public:true,subject:'PRIVATE_RETIRED_MAILBOX'},
      {id:id('e'),kind:'affiliation',status:'verified',public:true,subject:'PRIVATE_RETIRED_AFFILIATION'},
    ],legacyState:{affiliations:{confirmed:[{id:id('e'),status:'confirmed',public:true,counterparty:{name:'PRIVATE_RETIRED_ORGANIZATION'}}]}}});
    selected(page,expected);
    assert.equal(page.location.hash,'');
    assert.equal(page.location.searchParams.get('section'),expected);
    for(const element of ['verification-tab-work-email','verification-tab-affiliations','verification-panel-work-email','verification-panel-affiliations','proof-work-form','proof-affiliation-form','proof-confirm-email','proof-work-email-evidence','proof-affiliations'])assert.equal(page.id(element),null,element);
    assert.doesNotMatch(page.root.textContent,/PRIVATE_RETIRED_/);
    assert.equal(page.requests.length,1);
    assert.equal(page.requests[0].method,'GET');
    assert.equal(page.requests[0].path,'');
    assert.doesNotMatch(JSON.stringify(page.requests),/PRIVATE_RETIRED_|work-email|affiliations|organizations/);
  }
});
