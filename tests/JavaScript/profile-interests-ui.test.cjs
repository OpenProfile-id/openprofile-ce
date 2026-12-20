 'use strict';
const assert=require('node:assert/strict');
const {test}=require('node:test');
const {readFileSync}=require('node:fs');
const {resolve}=require('node:path');
const vm=require('node:vm');
const M=require('../../public/assets/model.js');
const appScript=readFileSync(resolve(__dirname,'../../public/assets/app.js'),'utf8');
const extensionScript=readFileSync(resolve(__dirname,'../../public/assets/extensions.js'),'utf8');
const teamScript=readFileSync(resolve(__dirname,'../../public/assets/team.js'),'utf8');
const editorTemplate=readFileSync(resolve(__dirname,'../../templates/workspace/editor.html.twig'),'utf8');
const savedAt='2026-12-10T09:00:00Z';
const plain=value=>JSON.parse(JSON.stringify(value));
const tick=()=>new Promise(resolve=>setImmediate(resolve));

// Execute the complete editor and extensions controllers against their real
// Interests panel, row template and profile-preview markup.
class Element {
  constructor(tag,doc){this.tagName=tag.toUpperCase();this.ownerDocument=doc;this.children=[];this.attributes={};this.dataset={};this.listeners={};this._text='';this.value='';this.style={};this.className='';this.hidden=false;this.open=false;this.classList={add:(...names)=>{this.className=[...new Set([...this.className.split(' '),...names])].filter(Boolean).join(' ');},remove:name=>{this.className=this.className.split(' ').filter(x=>x!==name).join(' ');},toggle:(name,on)=>{if(on)this.classList.add(name);else this.classList.remove(name);},contains:name=>this.className.split(' ').includes(name)};}
  setAttribute(name,value){this.attributes[name]=String(value);if(name.startsWith('data-'))this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())]=String(value);if(name==='class')this.className=String(value);if(name==='value')this.value=String(value);if(name==='hidden')this.hidden=true;}
  getAttribute(name){if(name==='class')return this.className;if(name.startsWith('data-')){const value=this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())];return value===undefined?null:String(value);}return this.attributes[name]??null;}
  removeAttribute(name){delete this.attributes[name];}
  hasAttribute(name){return this.getAttribute(name)!==null;}
  set disabled(value){if(value)this.setAttribute('disabled','');else this.removeAttribute('disabled');}
  get disabled(){return this.hasAttribute('disabled');}
  set id(value){this.setAttribute('id',value);}get id(){return this.getAttribute('id')||'';}
  set name(value){this.setAttribute('name',value);}get name(){return this.getAttribute('name')||'';}
  set innerHTML(value){this.replaceChildren();parse(this,String(value));}
  get innerHTML(){return this._text;}
  set textContent(value){this.replaceChildren();this._text=String(value);}
  get textContent(){return this._text+this.children.map(x=>x.textContent).join('');}
  get firstElementChild(){return this.children[0]||null;}get firstChild(){return this.firstElementChild;}
  append(...nodes){for(const node of nodes){node.remove();node.parentElement=this;this.children.push(node);}}
  prepend(...nodes){for(const node of [...nodes].reverse()){node.remove();node.parentElement=this;this.children.unshift(node);}}
  remove(){if(this.parentElement)this.parentElement.children=this.parentElement.children.filter(x=>x!==this);this.parentElement=null;}
  replaceChildren(...nodes){for(const child of this.children)child.parentElement=null;this.children=[];this._text='';this.append(...nodes);}
  matches(selector){return selector.split(',').some(raw=>{let s=raw.trim();const descendant=/^(#[\w-]+)\s+(.+)$/.exec(s);if(descendant)return !!this.parentElement?.closest(descendant[1])&&this.matches(descendant[2]);const not=s.match(/:not\(\[([^\]]+)\]\)$/);if(not){if(this.hasAttribute(not[1]))return false;s=s.slice(0,not.index);}if(s.startsWith('#'))return this.id===s.slice(1);if(s.startsWith('.'))return this.classList.contains(s.slice(1));const m=/^(?:([a-z]+))?\[([^=\]]+)(?:="([^"]*)"|=([^\]]+))?\]$/i.exec(s);if(m){if(m[1]&&this.tagName!==m[1].toUpperCase())return false;const val=this.getAttribute(m[2]),expected=m[3]??m[4];return expected===undefined?val!==null:val===expected;}return this.tagName===s.toUpperCase();});}
  closest(selector){return this.matches(selector)?this:this.parentElement?.closest(selector)||null;}
  contains(node){for(;node;node=node.parentElement)if(node===this)return true;return false;}
  querySelectorAll(selector){return this.children.flatMap(x=>[...(x.matches(selector)?[x]:[]),...x.querySelectorAll(selector)]);}
  querySelector(selector){return this.querySelectorAll(selector)[0]||null;}
  cloneNode(deep){const node=new Element(this.tagName,this.ownerDocument);for(const [key,value]of Object.entries(this.attributes))node.setAttribute(key,value);Object.assign(node.dataset,this.dataset);node._text=this._text;node.value=this.value;if(deep)node.append(...this.children.map(x=>x.cloneNode(true)));return node;}
  addEventListener(type,fn,options){(this.listeners[type]??=[]).push({fn,once:options?.once});}
  dispatchEvent(event){for(const entry of [...this.listeners[event.type]||[]]){entry.fn(event);if(entry.once)this.listeners[event.type]=this.listeners[event.type].filter(value=>value!==entry);}}
  focus(){this.ownerDocument.activeElement=this;}
  after(node){const parent=this.parentElement,index=parent.children.indexOf(this);node.parentElement=parent;parent.children.splice(index+1,0,node);}
  showModal(){this.open=true;}close(){this.open=false;}
}
function parse(parent,html){
  const stack=[parent];
  for(const token of html.matchAll(/<\/?[a-z][^>]*>|[^<]+/gi)){
    const value=token[0];
    if(value.startsWith('</')){stack.pop();continue;}
    if(!value.startsWith('<')){stack.at(-1)._text+=value;continue;}
    const match=/^<([a-z0-9-]+)([\s\S]*?)\/?>(?:$)/i.exec(value),node=new Element(match[1],parent.ownerDocument);
    for(const attr of match[2].matchAll(/([^\s=]+)(?:="([^"]*)"|'([^']*)'|=([^\s]+))?/g))node.setAttribute(attr[1],attr[2]??attr[3]??attr[4]??'');
    stack.at(-1).append(node);
    if(!value.endsWith('/>')&&!['input','meta','img','br','hr','link'].includes(match[1].toLowerCase()))stack.push(node);
  }
}
function storage(){const values=new Map();return {getItem:key=>values.get(key)??null,setItem:(key,value)=>values.set(key,String(value)),removeItem:key=>values.delete(key)};}
function initialDraft(type='person'){
  const draft=M.empty(type);Object.assign(draft,{firstName:'Test',lastName:'Person',organizationName:'Test Organization',handle:'interests-test'});return M.normalize(draft);
}
function editor({type='person',ref=type==='organization'?'org_first':'personal',store=storage(),transient=storage(),initial=initialDraft(type),requested='interests',page='editor'}={}){
  const key='openprofile.frontend.v04',document=new Element('document',null);document.ownerDocument=document;document.body=new Element('body',document);document.body.dataset.page=page;document.append(document.body);
  document.createElement=tag=>new Element(tag,document);document.createTextNode=value=>{const el=new Element('text',document);el.textContent=value;return el;};
  const form=document.createElement('form');form.id='profile-form';document.body.append(form);
  function node(tag,id,parent=document.body){const el=document.createElement(tag);el.id=id;parent.append(el);return el;}
  const sectionTab=node('button','tab-extensions',form);sectionTab.dataset.section='extensions';
  const section=node('section','panel-extensions',form);section.className='form-panel';
  const panels=editorTemplate.match(/<div aria-label="Extensions"[\s\S]*?(?=<\/section>\s*<\/form>)/);
  assert.ok(panels);parse(section,panels[0]);
  for(const id of ['interest-row-template','wallet-row-template']){
    const template=node('template',id);template.content=new Element('fragment',document);
    const rowHtml=editorTemplate.match(new RegExp('<template id="'+id+'">([\\s\\S]*?)</template>'));
    assert.ok(rowHtml);parse(template.content,rowHtml[1]);
  }
  const previewRoot=node('div','preview-card');const article=node('article','preview',previewRoot);article.dataset.profileCard='';const sections=node('div','preview-sections',article);sections.className='card-sections';
  const previewHtml=readFileSync(resolve(__dirname,'../../templates/workspace/_profile-preview.html.twig'),'utf8').match(/<section aria-labelledby="preview-interests-heading"[\s\S]*?<\/section>/);assert.ok(previewHtml);parse(sections,previewHtml[0]);
  const contact=node('section','contact',sections);contact.dataset.cardSection='contact';node('div','contacts',contact).dataset.cardContactLinks='';
  const links=node('section','links',sections);links.dataset.cardSection='links';node('div','link-items',links).dataset.cardLinks='';
  if(page==='profile-id'){
    const appearancePanel=node('section','identity-panel-appearance');
    const appearanceForm=node('form','appearance-form',appearancePanel);
    parse(appearanceForm,readFileSync(resolve(__dirname,'../../templates/workspace/_appearance.html.twig'),'utf8'));
  }
  for(const id of ['app-dialog','dialog-title','dialog-content','dialog-icon','dialog-actions','form-alert'])node('div',id);
  const save=node('button','save');save.dataset.action='save';const publish=node('button','publish');publish.dataset.action='publish';
  if(!store.getItem(key))store.setItem(key,JSON.stringify({version:4,profileId:M.ID,profileType:type,generation:'g0',savedAt,draft:initial,published:{payload:M.project(initial,{id:M.ID}),at:savedAt}}));
  let published=JSON.parse(store.getItem(key)).published,revision=0;
  const queue=[],window=new Element('window',document);
  const profiles={current:()=>({ref,type,profileId:type==='organization'?ref:M.ID}),workingKey:value=>'openprofile.workspace.working.1.'+value};
  Object.assign(window,{OpenProfileModel:M,OpenProfileIcons:{},OpenProfileWorkspaceStorage:store,__OPENPROFILE_BOOTSTRAP__:{serverBacked:true},OpenProfileProfiles:profiles,OpenProfileServer:{syncState:state=>new Promise((resolve,reject)=>queue.push({state,resolve,reject}))}});
  const context=vm.createContext({window,document,localStorage:store,sessionStorage:transient,location:{search:page==='profile-id'?'?section=appearance':'?section=extensions&extension='+requested,origin:'https://profiles.example',href:'https://profiles.example/'+page},navigator:{platform:'Mac'},URLSearchParams,URL,Blob,TextEncoder,CustomEvent:class{constructor(type,options){this.type=type;Object.assign(this,options);}},setTimeout:()=>0,clearTimeout(){},console});
  vm.runInContext(appScript,context);
  if(page==='editor'){vm.runInContext(extensionScript,context);vm.runInContext(teamScript,context);}
  const q=selector=>document.querySelector(selector),row=index=>q('[data-interest-row="'+index+'"]');
  function dispatch(type,target){assert.ok(target);const event={type,target,preventDefault(){}};let el=target;while(el){el.dispatchEvent(event);el=el.parentElement;}}
  const click=target=>dispatch('click',target),enable=value=>{q('#interests-enabled').checked=value;dispatch('change',q('#interests-enabled'));};
  const input=(index,value)=>{const target=row(index).querySelector('[data-interest-key="name"]');target.value=value;dispatch('input',target);return target;};
  function succeed(){const request=queue.shift();assert.ok(request);if(request.state.publicationAction==='publish')published={payload:M.project(request.state.draft,{id:M.ID}),theme:M.normalizeTheme(request.state.draft.theme),at:savedAt};request.resolve({draft:M.normalize(request.state.draft),published,savedAt:'2026-12-10T09:00:'+String(++revision).padStart(2,'0')+'Z',generation:'g'+revision});}
  return {document,window,form,row,q,queue,store,transient,save,publish,input,click,enable,succeed,dispatch,state:()=>plain(window.OpenProfileDemo.getState())};
}

function assertExtension(page,kind){
  for(const tab of page.document.querySelectorAll('[data-extension-tab]')){
    const active=tab.dataset.extensionTab===kind;
    assert.equal(tab.getAttribute('aria-selected'),String(active));
    assert.equal(tab.tabIndex,active?0:-1);
    if(active)assert.equal(tab.hidden,false);
  }
  for(const panel of page.document.querySelectorAll('[data-extension-panel]'))assert.equal(panel.hidden,panel.dataset.extensionPanel!==kind);
  assert.equal(page.transient.getItem(page.window.OpenProfileEditorBridge.extensionTabKey),kind);
}

test('Extensions starts on the first tab of each profile and remembers each choice independently',()=>{
  const transient=storage();
  transient.setItem('openprofile.editor.extensionTab','projects'); // Old, unscoped preference.
  const open=ref=>editor({type:ref==='personal'?'person':'organization',ref,requested:'',transient});
  const person=open('personal');
  assertExtension(person,'interests');
  person.click(person.q('[data-extension-tab="projects"]'));
  const first=open('org_first');
  assertExtension(first,'team');
  first.click(first.q('[data-extension-tab="services"]'));
  assertExtension(open('org_second'),'team');
  assertExtension(open('personal'),'projects');
  assertExtension(open('org_first'),'services');
  assertExtension(editor({type:'organization',ref:'org_first',requested:'projects',transient}),'projects');
  assertExtension(open('org_first'),'projects');
  assertExtension(open('org_second'),'team');
});

test('Unavailable extensions fall back to the first tab for the current profile type',()=>{
  for(const requested of ['career','interests','unknown'])assertExtension(editor({type:'organization',requested}),'team');
  assertExtension(editor({requested:'team'}),'interests');
  const org=editor({type:'organization',requested:'wallet'});
  org.transient.setItem(org.window.OpenProfileEditorBridge.extensionTabKey,'interests');
  assertExtension(editor({type:'organization',requested:'',transient:org.transient}),'team');
});

test('Extension keyboard navigation follows visible tabs and keeps focus with the selected panel',()=>{
  const org=editor({type:'organization',requested:''});
  function key(page,value,expected){
    const target=page.document.querySelectorAll('[data-extension-tab]').find(tab=>tab.getAttribute('aria-selected')==='true');
    let prevented=false;page.document.dispatchEvent({type:'keydown',key:value,target,preventDefault(){prevented=true;}});
    assert.equal(prevented,true);assertExtension(page,expected);assert.equal(page.document.activeElement.dataset.extensionTab,expected);
  }
  key(org,'ArrowRight','projects');key(org,'ArrowRight','publications');key(org,'ArrowRight','services');key(org,'ArrowRight','wallet');key(org,'Home','team');key(org,'End','wallet');key(org,'ArrowRight','team');
  const person=editor({requested:''});key(person,'End','wallet');key(person,'Home','interests');key(person,'ArrowRight','career');key(person,'ArrowRight','projects');key(person,'ArrowRight','publications');key(person,'ArrowRight','services');key(person,'ArrowRight','wallet');key(person,'ArrowRight','interests');
});

test('Changing extension visibility preserves the list, the focused button and adjacent draft entries',()=>{
  const selectors={team:'[data-team-public]',career:'[data-career-public="experience"]',wallet:'[data-wallet-toggle]'};
  for(const kind of ['projects','team','publications','services','career','wallet']){
    const type=kind==='career'?'person':'organization';
    const initial=initialDraft(type);
    const rows=[1,2,3].map(i=>({id:kind+i,name:'Member '+i,title:'Entry '+i,role:'Role '+i,provider:'paypal',value:'https://paypal.me/test'+i,public:false}));
    if(kind==='wallet')initial.wallets=rows;
    else if(kind==='career')initial.extensions.career.experience=rows;
    else initial.extensions[kind].items=rows;
    initial.extensions[kind].enabled=true;
    const page=editor({type,initial,requested:kind});
    const selector=selectors[kind]||'[data-extension-public="'+kind+'"]';
    const buttons=()=>page.document.querySelectorAll(selector);
    const original=buttons();
    assert.equal(original.length,3,kind);
    const target=original[1];
    for(const on of [true,false]){
      page.click(target.querySelector('.visibility-word'));
      const current=buttons();
      assert.ok(original.every((button,i)=>current[i]===button),kind+' should keep the list mounted');
      assert.ok(page.document.activeElement===target,kind+' should retain focus');
      assert.equal(target.getAttribute('aria-pressed'),String(on));
      assert.equal(target.querySelector('.visibility-word').textContent,on?'public':'private');
      if(kind==='team')assert.equal(target.getAttribute('aria-label'),'Make team member 2 '+(on?'private':'public'));
      if(kind==='wallet')assert.equal(target.getAttribute('aria-label'),'Make PayPal entry 2 '+(on?'private':'public'));
      const draft=page.state().draft;
      const entries=kind==='wallet'?draft.wallets:kind==='career'?draft.extensions.career.experience:draft.extensions[kind].items;
      assert.deepEqual(entries.map(entry=>entry.public),[false,on,false]);
    }
  }
});

test('Interests uses the actual Expertise-style rows, starts private and preserves spaces while typing',()=>{
  const page=editor();
  assert.equal(page.q('#interests-panel').hidden,false);assert.equal(page.q('#interests-tab').getAttribute('aria-selected'),'true');
  assert.match(page.q('#interests-builder').textContent,/Share your hobbies and favourite topics\./);
  assert.equal(page.q('#interest-count').textContent,'0 of 10');assert.equal(page.q('#interests-enabled').checked,false);
  page.enable(true);page.click(page.q('#add-interest'));
  let row=page.row(0);assert.equal(row.className,'expertise-row');assert.equal(page.document.activeElement.id,'interest-name-0');
  assert.equal(row.querySelector('[data-interest-key="name"]').getAttribute('maxlength'),'80');
  assert.equal(row.querySelector('[data-interest-toggle]').getAttribute('aria-pressed'),'false');
  const input=page.input(0,'Watch ');assert.equal(input.value,'Watch ');assert.equal(page.q('#interest-name-0'),input,'Typing does not replace the input node.');
  page.input(0,'Watch collecting & design');
  const privateEntry=page.state().draft.extensions.interests.items[0];assert.equal(privateEntry.public,false);
  assert.equal(page.q('[data-card-section="interests"]').hidden,true);
  const toggle=page.row(0).querySelector('[data-interest-toggle]');
  page.click(toggle);
  assert.ok(page.row(0).querySelector('[data-interest-toggle]')===toggle);
  assert.ok(page.document.activeElement===toggle);
  assert.equal(toggle.getAttribute('aria-pressed'),'true');
  assert.equal(toggle.getAttribute('aria-label'),'Make interest 1 private');
  assert.equal(page.state().draft.extensions.interests.items[0].id,privateEntry.id);
  assert.equal(page.q('[data-card-section="interests"]').hidden,false);
  assert.equal(page.q('[data-card-interests]').textContent,'Watch collecting & design');
  assert.equal(page.q('[data-card-interests]').children[0].hasAttribute('itemprop'),false,'Hobbies are not a knowsAbout expertise claim.');
  page.enable(false);assert.equal(page.q('[data-card-section="interests"]').hidden,true);assert.equal(page.state().draft.extensions.interests.items.length,1);
  page.enable(true);assert.equal(page.q('[data-card-interests]').textContent,'Watch collecting & design');
  page.click(page.row(0).querySelector('[data-interest-remove]'));assert.equal(page.state().draft.extensions.interests.items.length,0);assert.equal(page.document.activeElement,page.q('#add-interest'));
});

test('Interests follows acknowledged Save then Publish, preserves private rows and survives navigation',async()=>{
  const page=editor(),before=page.state().published;
  page.enable(true);page.click(page.q('#add-interest'));page.input(0,'Photography');page.click(page.row(0).querySelector('[data-interest-toggle]'));
  page.click(page.q('#add-interest'));page.input(1,'PRIVATE_HOBBY');
  assert.equal(page.publish.disabled,true);page.click(page.save);assert.equal(page.queue.length,1);page.succeed();await tick();
  assert.deepEqual(page.state().published,before);assert.equal(page.publish.disabled,false);
  const restored=editor({store:page.store,transient:page.transient});assert.deepEqual(restored.state().draft.extensions.interests,page.state().draft.extensions.interests);
  assert.equal(restored.row(1).querySelector('[data-interest-key="name"]').value,'PRIVATE_HOBBY');
  page.click(page.publish);page.click(page.q('#dialog-confirm'));page.succeed();await tick();
  const payload=page.state().published.payload;assert.deepEqual(payload.extensions.interests.items.map(x=>x.name),['Photography']);
  for(const text of Object.values(M.formats(payload))){assert.match(text,/Photography/);assert.doesNotMatch(text,/PRIVATE_HOBBY/);}
  const published=page.state().published;page.input(0,'Hiking');assert.deepEqual(page.state().published,published);assert.equal(page.q('[data-card-interests]').textContent,'Hiking');
});

test('Interests enforces the ten-row limit and focuses invalid entries in the correct extension tab',()=>{
  const page=editor();page.enable(true);page.click(page.q('#add-interest'));
  page.click(page.q('[data-extension-tab="wallet"]'));page.click(page.save);
  assert.equal(page.queue.length,0);assert.equal(page.q('#interests-panel').hidden,false);assert.equal(page.q('#interest-name-0').getAttribute('aria-invalid'),'true');
  assert.equal(page.q('#error-interest0').hidden,false);
  page.input(0,'Hobby 1');
  for(let i=1;i<10;i++){page.click(page.q('#add-interest'));page.input(i,'Hobby '+(i+1));}
  assert.equal(page.q('#interest-count').textContent,'10 of 10');assert.equal(page.q('#add-interest').disabled,true);
  page.click(page.q('#add-interest'));assert.equal(page.state().draft.extensions.interests.items.length,10);
  page.click(page.row(4).querySelector('[data-interest-remove]'));assert.equal(page.q('#add-interest').disabled,false);assert.equal(page.q('#interest-count').textContent,'9 of 10');
});

test('organization profiles cannot activate Interests and stale editor revisions cannot write them',()=>{
  const org=editor({type:'organization'});assert.equal(org.q('#interests-tab').hidden,true);assert.equal(org.q('#interests-panel').hidden,true);
  assert.equal(org.window.OpenProfileEditorBridge.setExtension('interests',{enabled:true,items:[{id:'forged',name:'FORGED',public:true}]}),false);
  assert.equal(org.state().draft.extensions.interests,undefined);
  const page=editor();page.enable(true);page.click(page.q('#add-interest'));page.input(0,'Photography');
  const before=page.state().draft;
  page.store.isStale=()=>true;
  page.window.dispatchEvent({type:'storage',key:'openprofile.frontend.v04'});
  assert.equal(page.window.OpenProfileEditorBridge.setExtension('interests',{enabled:false,items:[]}),false);
  assert.deepEqual(page.state().draft,before);
  assert.equal(page.q('#add-interest').disabled,true);
});

test('deleted profiles clear private interest inputs and preview text',()=>{
  const page=editor();page.enable(true);page.click(page.q('#add-interest'));page.input(0,'PRIVATE_HOBBY');
  page.store.removeItem('openprofile.frontend.v04');page.window.dispatchEvent({type:'storage',key:'openprofile.frontend.v04'});
  assert.equal(page.state().deleted,true);assert.equal(page.q('#interest-list').children.length,0);
  assert.equal(page.q('[data-card-interests]').textContent,'');assert.equal(page.q('#add-interest').disabled,true);
});


test('Profile ID Appearance updates the preview, retains unsaved choice and publishes only after save',async()=>{
  for(const type of ['person','organization']){
    const page=editor({type,page:'profile-id'});
    const before=page.state().published;
    const radio=page.document.querySelectorAll('[name="profile-theme"]').find(el=>el.value==='1337');
    assert.ok(radio);radio.checked=true;page.dispatch('change',radio);
    assert.equal(page.state().draft.theme,'1337');
    assert.equal(page.q('#preview-card').dataset.profileTheme,'1337');
    assert.equal(page.state().savedDraft.theme,'original');
    assert.deepEqual(page.state().published,before);
    assert.equal(page.publish.disabled,true);
    const reloaded=editor({type,page:'profile-id',store:page.store,transient:page.transient});
    assert.equal(reloaded.state().draft.theme,'1337');
    assert.equal(reloaded.q('#preview-card').dataset.profileTheme,'1337');
    reloaded.click(reloaded.save);assert.equal(reloaded.queue.length,1);
    assert.equal(reloaded.queue[0].state.draft.theme,'1337');
    reloaded.succeed();await tick();
    assert.equal(reloaded.state().savedDraft.theme,'1337');
    assert.deepEqual(reloaded.state().published,before);
    assert.equal(reloaded.publish.disabled,false);
    reloaded.click(reloaded.publish);reloaded.click(reloaded.q('#dialog-confirm'));
    reloaded.succeed();await tick();
    assert.equal(reloaded.state().published.theme,'1337');
    assert.equal(reloaded.publish.disabled,true);
  }
});
