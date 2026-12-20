'use strict';
const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {resolve}=require('node:path');
const vm=require('node:vm');
const M=require('../../public/assets/model.js');
const proofScript=readFileSync(resolve(__dirname,'../../public/assets/proofs.js'),'utf8');
const appScript=readFileSync(resolve(__dirname,'../../public/assets/app.js'),'utf8');
const iso=time=>new Date(time).toISOString().replace(/\.\d{3}Z$/,'Z');
const website=()=>({id:'a'.repeat(32),kind:'website',subject:'https://website.example.org/',url:'https://website.example.org/',verifiedAt:iso(Date.now()-60000),expiresAt:iso(Date.now()+3600000)});

// Run the actual preview controller and proof renderer with an element/event
// harness. Public Twig rendering is separately covered by HTTP integration tests.
class Element {
  constructor(tag,doc){this.tagName=tag.toUpperCase();this.ownerDocument=doc;this.children=[];this.attributes={};this.dataset={};this.listeners={};this.hidden=false;this._text='';this.className='';this.style={};this.value='';this.classList={add:(...names)=>{this.className=[...new Set([...this.className.split(' '),...names])].filter(Boolean).join(' ');},remove:name=>{this.className=this.className.split(' ').filter(x=>x!==name).join(' ');},toggle:(name,on)=>{if(on)this.classList.add(name);else this.classList.remove(name);}};}
  setAttribute(name,value){this.attributes[name]=String(value);if(name==='class')this.className=String(value);if(name.startsWith('data-'))this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())]=String(value);}
  getAttribute(name){if(name==='class')return this.className;if(name.startsWith('data-'))return this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())]??null;return this.attributes[name]??null;}
  removeAttribute(name){delete this.attributes[name];}
  hasAttribute(name){return this.getAttribute(name)!==null;}
  set href(value){this.setAttribute('href',value);}
  get href(){return this.getAttribute('href');}
  set textContent(value){this._text=String(value);this.children=[];}
  get textContent(){return this._text+this.children.map(x=>x.textContent).join('');}
  get firstChild(){return this.children[0]||null;}
  append(...nodes){for(const node of nodes){node.remove?.();node.parentElement=this;this.children.push(node);}}
  prepend(...nodes){for(const node of [...nodes].reverse()){node.remove?.();node.parentElement=this;this.children.unshift(node);}}
  replaceChildren(...nodes){for(const child of this.children)child.parentElement=null;this.children=[];this._text='';this.append(...nodes);}
  remove(){if(this.parentElement)this.parentElement.children=this.parentElement.children.filter(x=>x!==this);this.parentElement=null;}
  before(node){const parent=this.parentElement,index=parent.children.indexOf(this);node.parentElement=parent;parent.children.splice(index,0,node);}
  after(node){const parent=this.parentElement,index=parent.children.indexOf(this);node.parentElement=parent;parent.children.splice(index+1,0,node);}
  matches(selector){return selector.split(',').some(raw=>{const s=raw.trim();if(s.startsWith('#'))return this.getAttribute('id')===s.slice(1);if(s.startsWith('.'))return this.className.split(' ').includes(s.slice(1));const m=/^(?:([a-z]+))?\[([^=\]]+)(?:="([^"]*)"|=([^\]]+))?\]$/i.exec(s);if(m){if(m[1]&&this.tagName!==m[1].toUpperCase())return false;const val=this.getAttribute(m[2]),expected=m[3]??m[4];return expected===undefined?val!==null:val===expected;}return this.tagName===s.toUpperCase();});}
  querySelectorAll(selector){return this.children.flatMap(x=>[...(x.matches(selector)?[x]:[]),...x.querySelectorAll(selector)]);}
  querySelector(selector){return this.querySelectorAll(selector)[0]||null;}
  addEventListener(type,fn){(this.listeners[type]??=[]).push(fn);}
  dispatchEvent(event){for(const fn of this.listeners[event.type]||[])fn(event);}
  focus(){}
}
function storage(){const values=new Map();return {getItem:key=>values.get(key)??null,setItem:(key,value)=>values.set(key,String(value)),removeItem:key=>values.delete(key)};}
function page(payload,{workspace='card',source='',draft,withModel=true,ssr=false,cardHeader=false,extensionTabs=false}={}){
  const document=new Element('document',null);document.ownerDocument=document;document.head=new Element('head',document);document.append(document.head);document.body=new Element('body',document);document.body.dataset.page=workspace;document.append(document.body);
  document.createElement=tag=>new Element(tag,document);document.getElementById=id=>document.querySelector('#'+id);document.hidden=false;
  const article=document.createElement('article');article.setAttribute('data-profile-card','');
  const header=cardHeader?Object.assign(document.createElement('div'),{className:'card-header'}):null;
  if(header)article.append(header);
  const heading=Object.assign(document.createElement('h2'),{className:'card-name'});(header||article).append(heading);
  const tabs=extensionTabs?Object.assign(document.createElement('nav'),{className:'profile-extension-tabs'}):null;
  if(tabs){
    tabs.setAttribute('data-profile-extension-tabs','');
    for (const kind of ['profile','career','projects','publications','services','team','wallet']) {
      const link=document.createElement('a');
      link.setAttribute('data-profile-extension-link',kind);
      tabs.append(link);
    }
    article.append(tabs);
  }
  const links=document.createElement('div');links.setAttribute('data-card-links','');article.append(links);document.body.append(article);
  const window=new Element('window',document),clock={now:Date.now()},timers=new Map();let sequence=0;
  const windowDate=class extends Date{static now(){return clock.now;}};
  const store=storage(),transient=storage();
  const initial=draft||M.normalize({...M.empty(),handle:'website-person',links:(payload?.links||[]).map(l=>({...l,public:true}))});
  store.setItem('openprofile.frontend.v04',JSON.stringify({version:4,draft:initial,published:payload?{payload,at:iso(Date.now()-10000)}:null,savedAt:iso(Date.now()-10000)}));
  if(withModel)window.OpenProfileModel=M;
  window.OpenProfileIcons={};window.OpenProfileWorkspaceStorage=store;
  const search=source?'?source='+source:'';
  const context=vm.createContext({window,document,Date:windowDate,localStorage:store,sessionStorage:transient,location:{search,origin:'https://profiles.example',href:'https://profiles.example/'+workspace+search},navigator:{platform:'Mac'},URLSearchParams,URL,Blob,TextEncoder,CustomEvent:class{constructor(type,options){this.type=type;Object.assign(this,options);}},setTimeout:(fn,delay)=>{timers.set(++sequence,{fn,delay});return sequence;},clearTimeout:id=>timers.delete(id),console});
  vm.runInContext(proofScript,context);
  if(!ssr)vm.runInContext(appScript,context);
  return {window,document,article,header,heading,tabs,links,clock,timers};
}
function payload(proofs=[website()]){return {...M.project(M.normalize({...M.empty(),handle:'website-person'})),links:[{label:'Website',url:'https://website.example.org'},{label:'Other page',url:'https://website.example.org/about'}],proofs};}

test('the actual preview controller puts one green check beside the matching link and keeps account badges',()=>{
  for(const layout of [{},{extensionTabs:true},{cardHeader:true,extensionTabs:true}]) {
    const p=payload([website(),{...website(),kind:'github',subject:'octocat',url:'https://github.com/octocat'}]),view=page(p,layout);
    const links=view.article.querySelectorAll('[data-card-website-link]');
    assert.equal(links.length,2);
    for(const [index,link] of links.entries()) {
      assert.equal(link.href,M.safeURL(p.links[index].url));
      assert.equal(link.rel,'me ugc nofollow noopener noreferrer');
    }
    assert.equal(links[0].querySelectorAll('[data-website-proof]').length,1);
    assert.equal(links[1].querySelectorAll('[data-website-proof]').length,0);
    const marker=links[0].querySelector('[data-website-proof]');
    assert.equal(marker.getAttribute('aria-label'),'Verified website link');
    assert.equal(marker.getAttribute('role'),'img');
    assert.equal(marker.className,'card-link-verified');
    const badge=view.article.querySelector('[data-proof-kind="github"]'),container=view.article.querySelector('[data-card-proofs]');
    assert.ok(badge);assert.equal(badge.querySelectorAll('a').length,1);
    assert.equal(badge.querySelector('.card-proof-subject').textContent,'octocat');
    assert.equal(container.parentElement,view.header||view.article);
    if(!view.header&&view.tabs)assert.equal(view.article.children.indexOf(container),view.article.children.indexOf(view.tabs)-1);
    if(!view.header&&!view.tabs)assert.equal(view.article.children.indexOf(container),view.article.children.indexOf(view.heading)+1);
    assert.equal(view.article.querySelectorAll('[data-proof-kind="website"]').length,0);
    view.window.OpenProfileProofs.mount(view.article,p);
    assert.equal(links[0].querySelectorAll('[data-website-proof]').length,1,'Repeated renders do not duplicate a check.');
    assert.equal(view.article.querySelectorAll('[data-card-proofs]').length,1);
    view.window.OpenProfileProofs.mount(view.article,{...p,proofs:[]});
    assert.equal(view.article.querySelectorAll('[data-website-proof]').length,0);
    assert.equal(view.article.querySelectorAll('[data-card-website-link]').length,2,'Hiding evidence keeps authored links.');
  }
});

test('website-only previews have no standalone badge and expiry removes the marker without removing its link',()=>{
  const view=page(payload());
  assert.equal(view.article.querySelectorAll('[data-card-proofs]').length,0);
  assert.equal(view.article.querySelectorAll('[data-website-proof]').length,1);
  view.clock.now=Date.now()+7200000;
  for(const {fn} of [...view.timers.values()])fn();
  assert.equal(view.article.querySelectorAll('[data-website-proof]').length,0);
  assert.equal(view.article.querySelectorAll('[data-card-website-link]').length,2);
});

test('ORCID account preview links only the authenticated iD without an icon or a website check',()=>{
  const identifier='0000-0002-1694-233X',url='https://orcid.org/'+identifier;
  const row={...website(),kind:'orcid',subject:identifier,url},p=payload([row]);
  p.links=[{label:'Research',url}];
  const view=page(p),badge=view.article.querySelector('[data-proof-kind="orcid"]');
  assert.ok(badge);assert.match(badge.textContent,/ORCID/);assert.match(badge.textContent,/authenticated through ORCID sign-in/);
  const link=badge.querySelector('a');assert.equal(link.href,url);assert.equal(link.rel,'me ugc nofollow noopener noreferrer');
  assert.equal(badge.querySelectorAll('a').length,1);assert.equal(link.className,'card-proof-subject');assert.equal(link.textContent,identifier);
  assert.equal(link.getAttribute('aria-label'),'View ORCID record — '+identifier);
  assert.equal(badge.querySelectorAll('img').length,0);
  assert.equal(view.article.querySelectorAll('[data-website-proof]').length,0);
  view.window.OpenProfileProofs.mount(view.article,{...p,proofs:[]});
  assert.equal(view.article.querySelectorAll('[data-proof-kind="orcid"]').length,0);
  assert.equal(view.article.querySelectorAll('[data-card-website-link]').length,1);
});

test('LinkedIn preview uses one published profile slug and retains the account-only fallback and scope',()=>{
  const row={...website(),kind:'linkedin',subject:'SECRET_PROVIDER_ID',url:'https://linkedin.com/in/SECRET-PROVIDER',profileLinkSource:'self_published'};
  for(const profileLink of ['https://linkedin.com/in/Public-person','https://www.linkedin.com/in/Public-person/','HTTPS://WWW.LINKEDIN.COM/IN/Public-person/']) {
    const view=page(payload([{...row,profileLink}]),{cardHeader:true}),badge=view.article.querySelector('[data-proof-kind="linkedin"]');
    const link=badge.querySelector('a');
    assert.equal(badge.querySelectorAll('a').length,1);assert.equal(link.className,'card-proof-subject');
    assert.equal(link.href,profileLink);assert.equal(link.textContent,'Public-person');
    assert.equal(link.target,'_blank');assert.equal(link.rel,'ugc nofollow noopener noreferrer');
    assert.equal(badge.querySelector('.card-proof-counterparty'),null);
    assert.doesNotMatch(badge.textContent,/SECRET_PROVIDER_ID|SECRET-PROVIDER|LinkedIn profile/);
    assert.match(badge.textContent,/profile link is supplied by the owner and is outside that check/);
    view.clock.now=Date.now()+7200000;
    for(const {fn} of [...view.timers.values()])fn();
    assert.equal(view.article.querySelector('[data-proof-kind="linkedin"]'),null);
    assert.equal(view.article.querySelector('[data-card-proofs]').hidden,true);
  }
  for(const change of [
    {},{profileLinkSource:'provider',profileLink:'https://linkedin.com/in/public-person'},
    {profileLink:'https://linkedin.com.attacker.example/in/public-person'},
    {profileLink:'https://linkedin.com/company/public-person'},
    {profileLink:'https://linkedin.com/in/person?private=SECRET'},
    {profileLink:'javascript:alert(1)'},
  ]) {
    const view=page(payload([{...row,...change}])),badge=view.article.querySelector('[data-proof-kind="linkedin"]');
    assert.equal(badge.querySelectorAll('a').length,0);
    assert.equal(badge.querySelector('strong').textContent,'LinkedIn account');
    assert.match(badge.textContent,/A public LinkedIn URL and personal identity are outside this check/);
    assert.doesNotMatch(badge.textContent,/SECRET|attacker|javascript/);
  }
});

test('unpublished draft flags cannot create checks and published preview ignores changed draft links',()=>{
  const p=payload(),draft=M.normalize({...M.empty(),handle:'website-person',links:[{label:'Draft',url:'https://different.example.org',public:true,verified:true}],proofs:[website()]});
  const published=page(p,{draft});
  assert.equal(published.links.querySelectorAll('[data-website-proof]').length,1);
  assert.match(published.links.textContent,/Website/);assert.doesNotMatch(published.links.textContent,/Draft/);
  const draftOnly=page(null,{workspace:'editor',draft});
  assert.equal(draftOnly.links.querySelectorAll('[data-website-proof]').length,0);
  assert.match(draftOnly.links.textContent,/Draft/);
  assert.doesNotMatch(page(null,{source:'draft',draft}).links.textContent,/Draft/);
});

test('editor links use published sections, leaving draft-only and empty tabs without a URL',()=>{
  const draft=M.normalize({...M.empty(),handle:'website-person',extensions:{
    projects:{enabled:true,items:[{title:'Unsaved',public:true}]},
    publications:{enabled:true,items:[{title:'Draft article',public:true}]},
  }});
  const snapshot=payload([]);
  snapshot.extensions={projects:{enabled:true,items:[{title:'Published'}],url:'https://stale.example/old/projects'}};
  for (const workspace of ['editor','profile-id']) {
    const render=p=>page(p,{workspace,draft,extensionTabs:true}).tabs;
    const tab=(tabs,name)=>tabs.querySelector('[data-profile-extension-link="'+name+'"]');
    const tabs=render(snapshot);
    assert.equal(tab(tabs,'profile').href,'https://profiles.example/website-person');
    const project=tab(tabs,'projects');
    assert.equal(project.href,'https://profiles.example/website-person/projects');
    assert.equal(project.target,'_blank');
    assert.equal(project.rel,'noopener noreferrer');
    assert.equal(tab(tabs,'publications').hidden,false);
    assert.equal(tab(tabs,'publications').href,null);
    for (const state of [null, {...snapshot,extensions:{projects:{enabled:true,items:[]}}}]) {
      const preview=render(state);
      assert.equal(tab(preview,'projects').hidden,false);
      assert.equal(tab(preview,'projects').href,null);
      assert.equal(tab(preview,'projects').getAttribute('aria-disabled'),'true');
      if (!state) assert.equal(tab(preview,'profile').href,null);
    }
  }
});

test('server-rendered markers expire without loading model.js and the authored anchor survives',()=>{
  const view=page(null,{withModel:false,ssr:true});
  const link=view.document.createElement('a');link.href='https://website.example.org';
  const marker=view.document.createElement('span');marker.setAttribute('data-website-proof','');marker.dataset.proofExpires=iso(Date.now()-1000);link.append(marker);view.links.append(link);
  view.window.dispatchEvent({type:'focus'});
  assert.equal(view.links.querySelectorAll('[data-website-proof]').length,0);
  assert.equal(view.links.querySelector('a').href,'https://website.example.org');
});
