'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const vm = require('node:vm');
const M = require('../../public/assets/model.js');
const appScript = readFileSync(resolve(__dirname, '../../public/assets/app.js'), 'utf8');
const editorTemplate = readFileSync(resolve(__dirname, '../../templates/workspace/editor.html.twig'), 'utf8');
const savedAt = '2026-12-10T09:00:00Z';
const kinds = {email:{list:'emails',key:'address'},phone:{list:'phones',key:'number'},link:{list:'links',key:'url'}};
const plain = value => JSON.parse(JSON.stringify(value));
const tick = () => new Promise(resolve => setImmediate(resolve));

// A DOM/event harness for the complete app.js and its actual row templates.
// This keeps the controls and rendered indexes under test without dependencies.
class Element {
  constructor(tag,doc){this.tagName=tag.toUpperCase();this.ownerDocument=doc;this.children=[];this.attributes={};this.dataset={};this.listeners={};this._text='';this.value='';this.style={};this.className='';this.hidden=false;this.open=false;this.classList={add:(...names)=>{this.className=[...new Set([...this.className.split(' '),...names])].filter(Boolean).join(' ');},remove:name=>{this.className=this.className.split(' ').filter(x=>x!==name).join(' ');},toggle:(name,on)=>{if(on)this.classList.add(name);else this.classList.remove(name);},contains:name=>this.className.split(' ').includes(name)};}
  setAttribute(name,value){this.attributes[name]=String(value);if(name.startsWith('data-'))this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())]=String(value);if(name==='class')this.className=String(value);if(name==='value')this.value=String(value);}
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
  matches(selector){return selector.split(',').some(raw=>{let s=raw.trim();const not=s.match(/:not\(\[([^\]]+)\]\)$/);if(not){if(this.hasAttribute(not[1]))return false;s=s.slice(0,not.index);}if(s.startsWith('#'))return this.id===s.slice(1);if(s.startsWith('.'))return this.classList.contains(s.slice(1));const m=/^(?:([a-z]+))?\[([^=\]]+)(?:="([^"]*)"|=([^\]]+))?\]$/i.exec(s);if(m){if(m[1]&&this.tagName!==m[1].toUpperCase())return false;const val=this.getAttribute(m[2]),expected=m[3]??m[4];return expected===undefined?val!==null:val===expected;}return this.tagName===s.toUpperCase();});}
  closest(selector){return this.matches(selector)?this:this.parentElement?.closest(selector)||null;}
  querySelectorAll(selector){return this.children.flatMap(x=>[...(x.matches(selector)?[x]:[]),...x.querySelectorAll(selector)]);}
  querySelector(selector){return this.querySelectorAll(selector)[0]||null;}
  cloneNode(deep){const node=new Element(this.tagName,this.ownerDocument);for(const [key,value]of Object.entries(this.attributes))node.setAttribute(key,value);Object.assign(node.dataset,this.dataset);node._text=this._text;node.value=this.value;if(deep)node.append(...this.children.map(x=>x.cloneNode(true)));return node;}
  addEventListener(type,fn,options){(this.listeners[type]??=[]).push({fn,once:options?.once});}
  dispatchEvent(event){for(const entry of [...this.listeners[event.type]||[]]){entry.fn(event);if(entry.once)this.listeners[event.type]=this.listeners[event.type].filter(value=>value!==entry);}}
  focus(){this.ownerDocument.activeElement=this;}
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
  const draft=M.empty(type);Object.assign(draft,{firstName:'Test',lastName:'Person',organizationName:'Test Organization',handle:'ordering-test'});
  draft.emails=[{id:'email-a',label:'Work',address:'a@example.org',public:true},{id:'email-b',label:'Private',address:'b@example.org',public:false},{id:'email-c',label:'Other',address:'c@example.org',public:true}];
  draft.phones=[{id:'phone-a',label:'Work',number:'+49 221 1111',public:true},{id:'phone-b',label:'Home',number:'+49 221 2222',public:false},{id:'phone-c',label:'Mobile',number:'+49 221 3333',public:true}];
  draft.links=[{id:'link-a',label:'A',url:'https://a.example.org',public:true},{id:'link-b',label:'B',url:'https://b.example.org',public:false},{id:'link-c',label:'C',url:'https://c.example.org',public:true}];
  return M.normalize(draft);
}
function editor({type='person',store=storage(),transient=storage(),initial=initialDraft(type)}={}){
  const key='openprofile.frontend.v04',document=new Element('document',null);document.ownerDocument=document;document.body=new Element('body',document);document.body.dataset.page='editor';document.append(document.body);
  document.createElement=tag=>new Element(tag,document);
  const form=document.createElement('form');form.id='profile-form';document.body.append(form);
  function node(tag,id,parent=document.body){const el=document.createElement(tag);el.id=id;parent.append(el);return el;}
  for(const kind of Object.keys(kinds)){
    node('div',kind+'-list',form);node('span',kind+'-count',form);
    const add=node('button','add-'+kind,form);add.dataset.action='add-'+kind;
    const template=node('template',kind+'-row-template');template.content=new Element('fragment',document);
    const html=editorTemplate.match(new RegExp('<template id="'+kind+'-row-template">([\\s\\S]*?)</template>'));
    assert.ok(html,'The real '+kind+' row template exists.');parse(template.content,html[1]);
  }
  for(const id of ['app-dialog','dialog-title','dialog-content','dialog-icon','dialog-actions'])node('div',id);
  const save=node('button','save');save.dataset.action='save';const publish=node('button','publish');publish.dataset.action='publish';
  if(!store.getItem(key))store.setItem(key,JSON.stringify({version:4,profileId:M.ID,profileType:type,generation:'g0',savedAt,draft:initial,published:{payload:M.project(initial,{id:M.ID}),at:savedAt}}));
  let published=JSON.parse(store.getItem(key)).published,revision=0;
  const queue=[],window=new Element('window',document);
  Object.assign(window,{OpenProfileModel:M,OpenProfileIcons:{},OpenProfileWorkspaceStorage:store,__OPENPROFILE_BOOTSTRAP__:{serverBacked:true},OpenProfileProfiles:{current:()=>({ref:'personal',type,profileId:M.ID})},OpenProfileServer:{syncState:state=>new Promise((resolve,reject)=>queue.push({state,resolve,reject}))}});
  vm.runInNewContext(appScript,{window,document,localStorage:store,sessionStorage:transient,location:{search:'',origin:'https://profiles.example',href:'https://profiles.example/editor'},navigator:{platform:'Mac'},URLSearchParams,URL,Blob,TextEncoder,CustomEvent:class{constructor(type,options){this.type=type;Object.assign(this,options);}},setTimeout:()=>0,clearTimeout(){},console});
  const row=(kind,index)=>document.querySelector('[data-'+kind+'-row="'+index+'"]');
  const control=(kind,index,direction)=>row(kind,index).querySelector('[data-row-move="'+direction+'"]');
  function click(target){assert.ok(target);const event={type:'click',target,preventDefault(){}};target.dispatchEvent(event);document.dispatchEvent(event);}
  function input(kind,index,key,value){const target=row(kind,index).querySelector('[data-'+kind+'-key="'+key+'"]');target.value=value;form.dispatchEvent({type:'input',target});}
  function succeed(){const request=queue.shift();assert.ok(request);if(request.state.publicationAction==='publish')published={payload:M.project(request.state.draft,{id:M.ID}),at:savedAt};request.resolve({draft:M.normalize(request.state.draft),published,savedAt:'2026-12-10T09:00:'+String(++revision).padStart(2,'0')+'Z',generation:'g'+revision});}
  return {document,window,form,row,control,queue,store,transient,save,publish,input,click,succeed,state:()=>plain(window.OpenProfileDemo.getState())};
}

test('both editors keep ten links across saves, then allow another only after removal',async()=>{
  for(const type of ['person','organization']){
    const page=editor({type}),add=page.document.querySelector('#add-link');
    for(let i=3;i<10;i++){
      assert.equal(add.disabled,false);
      page.click(add);
      page.input('link',i,'label','Website '+(i+1));
      page.input('link',i,'url','https://website'+(i+1)+'.example.org');
    }
    assert.equal(page.document.querySelector('#link-count').textContent,'10 of 10');
    assert.equal(add.disabled,true);
    page.click(add);
    assert.equal(page.state().draft.links.length,10);
    assert.equal(page.state().draft.links[9].public,false);
    page.click(page.row('link',9).querySelector('[data-link-toggle]'));
    page.click(page.save);page.succeed();await tick();
    const reloaded=editor({type,store:page.store,transient:page.transient});
    assert.equal(reloaded.state().savedDraft.links.length,10);
    assert.equal(reloaded.state().savedDraft.links[9].url,'https://website10.example.org');
    assert.equal(reloaded.state().savedDraft.links[9].public,true);
    reloaded.click(reloaded.row('link',4).querySelector('[data-link-remove]'));
    assert.equal(reloaded.document.querySelector('#link-count').textContent,'9 of 10');
    assert.equal(reloaded.document.querySelector('#add-link').disabled,false);
  }
});

test('actual email, phone and link controls disable boundaries and move stable rows with their unsaved fields and privacy',()=>{
  for(const type of ['person','organization'])for(const [kind,{list,key}]of Object.entries(kinds)){
    const page=editor({type}),before=page.state(),original=before.draft[list];
    assert.equal(page.control(kind,0,'up').disabled,true);
    assert.equal(page.control(kind,2,'down').disabled,true);
    assert.equal(page.control(kind,1,'up').disabled,false);
    assert.equal(page.control(kind,1,'down').disabled,false);
    const unsaved=kind==='email'?'changed@example.org':kind==='phone'?'+49 221 4444':'https://changed.example.org';
    page.input(kind,1,key,unsaved);
    page.click(page.control(kind,1,'up'));
    const moved=page.state();
    assert.deepEqual(moved.draft[list].map(x=>x.id),[original[1].id,original[0].id,original[2].id]);
    assert.deepEqual(moved.draft[list][0],{...original[1],[key]:unsaved});
    assert.deepEqual(moved.savedDraft,before.savedDraft);
    assert.deepEqual(moved.published,before.published);
    assert.equal(moved.publication.reason,'unsaved');
    assert.equal(page.document.activeElement,page.control(kind,0,'down'),'At the first row focus switches to its enabled down control.');
    assert.equal(page.control(kind,0,'up').getAttribute('aria-label'),'Move '+kind+' 1 up');
    assert.equal(page.row(kind,0).querySelector('[data-'+kind+'-key="'+key+'"]').value,unsaved);
    assert.equal(page.row(kind,0).querySelector('[data-'+kind+'-toggle]').getAttribute('aria-pressed'),'false');
    page.click(page.control(kind,0,'down'));
    assert.equal(page.document.activeElement,page.control(kind,1,'down'));
    page.click(page.control(kind,1,'down'));
    assert.equal(page.document.activeElement,page.control(kind,2,'up'),'At the last row focus follows the moved item.');
    const snapshot=page.state();page.click(page.control(kind,2,'down'));
    assert.deepEqual(page.state(),snapshot,'A disabled boundary cannot change the draft even if a click is dispatched.');
    const restored=editor({type,store:page.store,transient:page.transient});
    assert.deepEqual(restored.state().draft,page.state().draft,'Working draft order survives navigation before Save.');
  }
});

test('reordering public contact and link rows requires Save, survives acknowledgement and reload, and publishes in the chosen order',async()=>{
  const page=editor(),before=page.state().published;
  for(const kind of Object.keys(kinds)){page.click(page.control(kind,2,'up'));page.click(page.control(kind,1,'up'));}
  assert.equal(page.publish.disabled,true);page.click(page.publish);assert.equal(page.queue.length,0);
  page.click(page.save);assert.equal(page.queue.length,1);
  for(const [kind,{list}]of Object.entries(kinds))assert.deepEqual(page.queue[0].state.draft[list].map(x=>x.id),[kind+'-c',kind+'-a',kind+'-b']);
  page.succeed();await tick();
  assert.deepEqual(page.state().published,before,'Saving does not alter the published snapshot.');
  assert.equal(page.publish.disabled,false);
  const reloaded=editor({store:page.store,transient:page.transient});
  for(const {list}of Object.values(kinds))assert.deepEqual(reloaded.state().draft[list],page.state().draft[list]);
  page.click(page.publish);page.click(page.document.querySelector('#dialog-confirm'));page.succeed();await tick();
  const payload=page.state().published.payload;
  assert.deepEqual(payload.emails.map(x=>x.id),['email-c','email-a']);
  assert.equal(payload.email,'c@example.org');
  assert.deepEqual(payload.phones.map(x=>x.id),['phone-c','phone-a']);
  assert.deepEqual(payload.links.map(x=>x.label),['C','A']);
  const formats=M.formats(payload),jsonld=JSON.parse(formats.jsonld),card=JSON.parse(formats.jscontact);
  assert.deepEqual(jsonld.email,['c@example.org','a@example.org']);
  assert.deepEqual(Object.values(card.emails).map(x=>x.address),['c@example.org','a@example.org']);
  for(const [first,last]of [['c@example.org','a@example.org'],['3333','1111'],['c.example.org','a.example.org']])for(const format of ['json','jsonld','md','vcf','jscontact']){
    const text=formats[format].replace(/\\\./g,'.').replace(/\r\n /g,'');
    assert.ok(text.includes(first)&&text.includes(last),format+' has both values');
    assert.ok(text.indexOf(first)<text.indexOf(last),format+' preserves the chosen order');
  }
  for(const value of Object.values(formats))for(const hidden of ['b@example','2222','b.example'])assert.equal(value.includes(hidden),false);
});

test('moving private rows alone does not change public order or require republication after Save',async()=>{
  const page=editor(),before=page.state().published;
  for(const kind of Object.keys(kinds))page.click(page.control(kind,1,'up'));
  page.click(page.save);page.succeed();await tick();
  assert.deepEqual(page.state().published,before);
  assert.equal(page.publish.disabled,true);
  assert.equal(page.state().publication.reason,'unchanged');
  assert.equal(page.state().draft.email,'b@example.org');
  assert.equal(page.state().draft.visibility.email,false);
  assert.equal(page.state().published.payload.email,'a@example.org','Compatibility aliases respect visibility and public order.');
});

test('single rows have both arrows disabled, and mutations are refused after the profile revision changes',()=>{
  const initial=initialDraft();for(const {list}of Object.values(kinds))initial[list]=initial[list].slice(0,1);
  const single=editor({initial});
  for(const kind of Object.keys(kinds)){assert.equal(single.control(kind,0,'up').disabled,true);assert.equal(single.control(kind,0,'down').disabled,true);}
  const page=editor(),before=page.state().draft,record=JSON.parse(page.store.getItem('openprofile.frontend.v04'));record.generation='replaced';page.store.setItem('openprofile.frontend.v04',JSON.stringify(record));
  page.click(page.control('email',1,'up'));
  assert.equal(page.state().deleted,true);
  assert.notDeepEqual(page.state().draft,before);
  assert.deepEqual(page.state().draft.emails,M.empty().emails,'A stale button cannot reorder a different profile.');
  assert.equal(page.queue.length,0);
});
