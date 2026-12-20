'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');
const Model = require('../../public/assets/model.js');

const savedAt='2026-12-08T12:00:00+00:00';
function draft() {
  const data=Object.assign(Model.empty(),{firstName:'Test',lastName:'Person',handle:'test-person',bio:'Public description',region:'Berlin'});
  data.visibility.bio=true;
  return data;
}

test('Publish requires a valid saved public change and blocks unsaved, pending, failed and unavailable state', () => {
  const data=draft(),published=Model.project(data);
  assert.equal(Model.publicationState({savedDraft:data,published,savedAt}).reason,'unchanged');
  data.bio='Changed public description';
  const ready={savedDraft:data,published,savedAt};
  assert.equal(Model.publicationState(ready).canPublish,true);
  for(const [key,reason] of [['dirty','unsaved'],['pending','pending'],['failed','failed'],['unavailable','unavailable']]) {
    assert.deepEqual(Model.publicationState({...ready,[key]:true}),{canPublish:false,reason,publicChanges:true});
  }
  assert.equal(Model.publicationState({...ready,savedAt:null}).reason,'save-first');
  assert.equal(Model.publicationState({...ready,savedDraft:{...data,handle:'invalid handle'}}).reason,'invalid');
});

test('private-only saved changes do not enable Publish, but a first publication or re-publication can', () => {
  const data=draft(),published=Model.project(data);
  data.region='Changed private region';data.emails[0].address='private@example.org';
  assert.equal(Model.publicationState({savedDraft:data,published,savedAt}).canPublish,false);
  assert.equal(Model.publicationState({savedDraft:data,published:null,savedAt}).canPublish,true);
  assert.equal(Model.publicationState({savedDraft:data,published:null,savedAt,dirty:true}).canPublish,false);
  data.visibility.region=true;
  assert.equal(Model.publicationState({savedDraft:data,published,savedAt}).canPublish,true);
  assert.equal(Model.publicationState({savedDraft:data,published:Model.project(data),savedAt}).canPublish,false);
});

test('publication comparison ignores server metadata and legacy contact representation, preserving actual public edits', () => {
  const data=draft();data.emails=[{id:'new-id',address:'test@example.org',label:'Work',public:true}];
  data.links=[{id:'link-new',label:'Site',url:'https://example.org',public:true}];
  const modern=Model.project(data),legacy=Model.clone(modern);
  delete legacy.emails;delete legacy.firstName;delete legacy.lastName;
  legacy.schemaVersion='0.1';legacy.updatedAt='2020-01-01';legacy.verification={worldId:{verified:true}};
  legacy.links[0]={id:'old-id',label:'Site',url:'https://example.org'};
  assert.equal(Model.samePublication(modern,legacy),true);
  legacy.email='changed@example.org';
  assert.equal(Model.samePublication(modern,legacy),false);
  const before=Model.project({...data,emails:[{id:'old',address:'test@example.org',label:'Home',public:true}]});
  const after=Model.project({...data,emails:[{id:'new',address:'test@example.org',label:'Private',public:true}]});
  assert.equal(Model.samePublication(before,after),true);
});

test('empty optional extension fields and object order do not create perpetual unpublished changes', () => {
  const data=draft();
  data.extensions.projects={enabled:true,items:[{id:'project',title:'Project',description:'  Project description.  ',role:'',organization:'',startDate:'',endDate:'',current:false,url:'https://example.org',public:true}]};
  const projected=Model.project(data),server=Model.clone(projected);
  server.extensions.projects.items=[{url:'https://example.org',description:'Project description.',title:'Project'}];
  server.updatedAt=savedAt;
  assert.equal(Model.samePublication(projected,server),true);
  server.extensions.projects.items[0].title='Updated project';
  assert.equal(Model.samePublication(projected,server),false);
});

function storage() {
  const values=new Map();
  return {get length(){return values.size;},key:i=>[...values.keys()][i]??null,getItem:key=>values.get(key)??null,setItem:(key,value)=>values.set(key,String(value)),removeItem:key=>values.delete(key)};
}
function bridge() {
  const calls=[],events=[],initial=draft();
  const window={__OPENPROFILE_BOOTSTRAP__:{serverBacked:true,account:{id:'test'},currentRef:'personal',states:{personal:{type:'person',profileId:'per_test',generation:'server-before',draft:initial,published:null,savedAt}},api:{sync:'/api/profiles/per_test/state'},csrf:{profileState:'csrf-token'}},addEventListener(){}};
  const context=vm.createContext({window,Response,URL,location:{href:'https://openprofile.test/editor',origin:'https://openprofile.test'},console:{warn(){},error(){}},
    document:{querySelectorAll(){return[];},addEventListener(){},dispatchEvent:event=>events.push(event)},
    localStorage:storage(),sessionStorage:storage(),
    CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail;}},
    fetch:(url,options)=>new Promise((resolve,reject)=>calls.push({url,options,resolve,reject})),
  });
  vm.runInContext(readFileSync(resolve(__dirname,'../../public/assets/server-bridge.js'),'utf8'),context);
  return {api:window.OpenProfileServer,store:window.OpenProfileWorkspaceStorage,calls,events};
}
const tick=()=>new Promise(resolve=>setImmediate(resolve));

test('server acknowledgement is awaitable and a pending write cannot replace confirmed workspace snapshots', async () => {
  const b=bridge(),data=draft();data.bio='Saved click snapshot';
  const before=b.store.getItem('openprofile.frontend.v04');
  let confirmed=false;
  const promise=b.api.syncState({draft:data,publicationAction:'preserve'}).then(value=>{confirmed=true;return value;});
  data.bio='Later unsaved input';
  await tick();
  assert.equal(confirmed,false);
  assert.equal(b.store.getItem('openprofile.frontend.v04'),before);
  assert.equal(JSON.parse(b.calls[0].options.body).draft.bio,'Saved click snapshot');
  assert.equal(b.calls[0].options.credentials,'same-origin');
  assert.equal(b.calls[0].options.headers['X-CSRF-TOKEN'],'csrf-token');
  const acknowledged={ok:true,draft:JSON.parse(b.calls[0].options.body).draft,published:null,generation:'server-after',savedAt};
  b.calls[0].resolve(new Response(JSON.stringify(acknowledged),{status:200}));
  assert.deepEqual(await promise,acknowledged);
  assert.equal(confirmed,true);
  assert.equal(b.events.at(-1).type,'openprofile:server-saved');
  // app.js owns the commit after awaiting this authoritative response.
  assert.equal(b.store.getItem('openprofile.frontend.v04'),before);
});

test('explicit writes stay ordered, failures reject, and a later retry is not swallowed or dropped', async () => {
  const b=bridge();
  const first=b.api.syncState({draft:draft(),publicationAction:'preserve'});
  const rejected=assert.rejects(first,/Save rejected/);
  const retry=b.api.syncState({draft:{...draft(),bio:'Retry snapshot'},publicationAction:'preserve'});
  await tick();assert.equal(b.calls.length,1);
  b.calls[0].resolve(new Response(JSON.stringify({error:'Save rejected'}),{status:409}));
  await rejected;await tick();
  assert.equal(b.events[0].type,'openprofile:server-error');
  assert.equal(b.calls.length,2);
  assert.equal(JSON.parse(b.calls[1].options.body).draft.bio,'Retry snapshot');
  b.calls[1].resolve(new Response(JSON.stringify({ok:true,generation:'retry-confirmed'}),{status:200}));
  assert.equal((await retry).generation,'retry-confirmed');
  assert.equal(b.events.at(-1).type,'openprofile:server-saved');
});

// Execute the complete editor script with a small DOM/event harness. The real
// template is also checked separately; these tests exercise asynchronous state
// transitions without requiring a browser or an additional npm dependency.
class EditorNode {
  constructor(){this.listeners={};this.dataset={};this.attributes={};this.classList={add(){},remove(){},toggle(){}};this.innerHTML='';this.textContent='';this.value='';this.open=false;}
  addEventListener(type,fn,options){(this.listeners[type]??=[]).push({fn,once:options?.once});}
  emit(type,event={}){for(const entry of [...this.listeners[type]||[]]){entry.fn(event);if(entry.once)this.listeners[type]=this.listeners[type].filter(value=>value!==entry);}}
  setAttribute(key,value){this.attributes[key]=value;}
  removeAttribute(key){delete this.attributes[key];}
  hasAttribute(key){return key in this.attributes;}
  querySelector(){return null;}
  querySelectorAll(){return[];}
  focus(){}
  showModal(){this.open=true;}
  close(){this.open=false;}
  replaceChildren(){}
  append(){}
  prepend(){}
}
function editor({handle='test-person',assignedHandle=handle,page='editor'}={}) {
  const key='openprofile.frontend.v04',store=storage(),transient=storage(),initial=Model.normalize({...draft(),handle});
  let published={payload:Model.project(initial,{id:Model.ID}),at:savedAt},revision=0;
  store.setItem(key,JSON.stringify({version:4,profileId:Model.ID,profileType:'person',generation:'g0',savedAt,draft:initial,published}));
  const form=new EditorNode(),publish=new EditorNode(),save=new EditorNode();
  const nodes=new Map([['#profile-form',form],['#publish',publish],['#save-draft',save]]);
  nodes.set('#name-fallback-hint',new EditorNode());
  nodes.set('#format-url-inline',new EditorNode());
  for(const id of ['app-dialog','dialog-title','dialog-content','dialog-icon','dialog-actions','dialog-confirm'])nodes.set('#'+id,new EditorNode());
  const document=new EditorNode();document.body=new EditorNode();document.body.dataset.page=page;
  document.querySelector=selector=>nodes.get(selector)||null;
  document.querySelectorAll=selector=>selector==='[data-action="publish"], #legal-notice-publish'?[publish]:selector==='[data-action="save"], #legal-notice-save'?[save]:[];
  document.dispatchEvent=event=>document.emit(event.type,event);
  const queue=[],window=new EditorNode();
  Object.assign(window,{__OPENPROFILE_BOOTSTRAP__:{serverBacked:true,states:{personal:{handle:assignedHandle}}},OpenProfileModel:Model,OpenProfileIcons:{},OpenProfileWorkspaceStorage:store,OpenProfileServer:{syncState:state=>new Promise((resolve,reject)=>queue.push({state,resolve,reject}))}});
  vm.runInNewContext(readFileSync(resolve(__dirname,'../../public/assets/app.js'),'utf8'),{window,document,localStorage:store,sessionStorage:transient,location:{search:'',origin:'https://profiles.example',href:'https://profiles.example/editor'},navigator:{platform:'Mac'},URLSearchParams,URL,Blob,TextEncoder,CustomEvent:class{constructor(type,options){this.type=type;Object.assign(this,options);}},setTimeout:()=>0,clearTimeout(){},console});
  function click(action){const target={dataset:{action},closest(selector){return selector==='[data-action]'||selector.includes('[data-action],')?this:null;}};document.emit('click',{target,preventDefault(){}});}
  function input(name,value){form.emit('input',{target:{name,value,dataset:{},hasAttribute(){return false;}}});}
  function visibility(key){const target={dataset:{visibility:key},closest(selector){return selector==='[data-visibility]'||selector.includes('[data-action], [data-visibility]')?this:null;}};document.emit('click',{target,preventDefault(){}});}
  function succeed(){
    const request=queue.shift();assert.ok(request,'A write must be pending.');
    if(request.state.publicationAction==='publish')published={payload:Model.project(request.state.draft,{id:Model.ID}),at:savedAt};
    else if(request.state.publicationAction==='unpublish')published=null;
    request.resolve({ok:true,draft:Model.normalize(request.state.draft),published,savedAt:'2026-12-08T12:00:'+String(++revision).padStart(2,'0')+'+00:00',generation:'g'+revision});
  }
  return {window,queue,publish,save,transient,click,input,visibility,succeed,nameHint:nodes.get('#name-fallback-hint'),formatURL:nodes.get('#format-url-inline'),state:()=>window.OpenProfileDemo.getState(),confirm:()=>nodes.get('#dialog-confirm').emit('click')};
}

test('a newly reserved assigned handle remains editable and publishable, but another reserved handle is refused', async () => {
  const page=editor({handle:'team'});
  page.input('bio','Edited existing profile');page.click('save');
  assert.equal(page.queue.length,1);
  page.succeed();await tick();
  assert.equal(page.publish.disabled,false);
  page.click('publish');page.confirm();page.succeed();await tick();
  assert.equal(page.state().published.payload.bio,'Edited existing profile');
  page.input('handle','official');page.click('save');
  assert.equal(page.queue.length,0,'A pending reserved handle cannot grant its own exception.');
  assert.equal(page.state().savedDraft.handle,'team');
});

test('the assigned server address, not a corrupt saved draft, grants the reserved-handle exception', async () => {
  const page=editor({handle:'team',assignedHandle:'actual-handle'});
  page.input('bio','An unrelated change');page.click('save');
  assert.equal(page.queue.length,0);
  assert.equal(page.state().publication.reason,'unsaved');
  page.input('handle','actual-handle');page.click('save');
  assert.equal(page.queue.length,1);
  page.succeed();await tick();
  assert.equal(page.state().savedDraft.handle,'actual-handle');
});

test('renaming away from a newly reserved address removes the old exception after acknowledgement', async () => {
  const page=editor({handle:'team'});
  page.input('handle','my-new-name');page.click('save');page.succeed();await tick();
  page.input('handle','team');page.click('save');
  assert.equal(page.queue.length,0);
  assert.equal(page.state().savedDraft.handle,'my-new-name');
});

test('format links remain usable for the existing assigned reserved handle', () => {
  const page=editor({handle:'team',page:'formats'});
  assert.equal(page.formatURL.textContent,'https://profiles.example/team.json');
});

test('editor name hint responds to visibility, empty names and username edits without exposing private names or changing published state early', async () => {
  const page=editor();
  assert.equal(page.nameHint.hidden,true);
  page.visibility('firstName');
  assert.equal(page.nameHint.hidden,true,'A public last name is enough.');
  page.visibility('lastName');
  assert.equal(page.nameHint.hidden,false);
  assert.equal(page.nameHint.textContent,'Your username “test-person” will be used as your public name and in contact downloads.');
  assert.equal(page.state().draft.displayName,'test-person');
  assert.equal(page.state().published.payload.displayName,'Test Person','Working visibility changes do not rewrite the publication.');
  page.click('save');page.succeed();await tick();
  assert.equal(page.state().published.payload.displayName,'Test Person','Saving remains separate from publishing.');
  assert.equal(page.publish.disabled,false);
  page.click('publish');page.confirm();page.succeed();await tick();
  assert.equal(page.state().published.payload.displayName,'test-person');
  assert.equal(page.state().published.payload.firstName,'');assert.equal(page.state().published.payload.lastName,'');
  page.input('firstName','Changed privately');page.click('save');page.succeed();await tick();
  assert.equal(page.publish.disabled,true,'Editing a private name does not require republication.');
  page.input('handle','new-username');
  assert.equal(page.nameHint.textContent,'Your username “new-username” will be used as your public name and in contact downloads.');
  page.visibility('firstName');assert.equal(page.nameHint.hidden,true);
  page.input('firstName','');assert.equal(page.nameHint.hidden,false,'A blank public field uses the username too.');
});

test('editor keeps late input unsaved, rebases it after acknowledgement, and preserves confirmed state on save failure', async () => {
  const page=editor();
  assert.equal(page.publish.disabled,true);
  page.input('bio','Saved click snapshot');page.click('publish');
  assert.equal(page.queue.length,0,'Publish must not automatically save dirty input.');
  page.click('save');
  assert.equal(page.state().pending,'preserve');
  assert.equal(page.state().savedDraft.bio,'Public description');
  page.input('bio','Later unsaved input');page.succeed();await tick();
  assert.equal(page.state().savedDraft.bio,'Saved click snapshot');
  assert.equal(page.state().draft.bio,'Later unsaved input');
  assert.equal(page.publish.disabled,true);
  const pending=JSON.parse(page.transient.getItem('openprofile.frontend.v04.working'));
  assert.equal(pending.generation,'g1');assert.equal(pending.draft.bio,'Later unsaved input');
  page.click('save');page.queue.shift().reject(new Error('Save failed'));await tick();
  assert.equal(page.state().savedDraft.bio,'Saved click snapshot');
  assert.equal(page.state().failed,true);assert.equal(page.publish.disabled,true);assert.equal(page.save.disabled,false);
  page.click('save');page.succeed();await tick();
  assert.equal(page.state().failed,false);assert.equal(page.publish.disabled,false);
});

test('editor rechecks confirmation, commits publications only after success, and ignores saved private-only changes', async () => {
  const page=editor();page.input('bio','Saved change');page.click('save');page.succeed();await tick();
  page.click('publish');page.input('bio','Input changed after confirmation opened');page.confirm();await tick();
  assert.equal(page.queue.length,0);
  page.click('save');page.succeed();await tick();page.click('publish');page.confirm();
  assert.equal(page.state().pending,'publish');assert.equal(page.state().published.payload.bio,'Public description');
  page.queue.shift().reject(new Error('Publish failed'));await tick();
  assert.equal(page.state().published.payload.bio,'Public description');assert.equal(page.publish.disabled,true);
  page.click('save');page.succeed();await tick();page.click('publish');page.confirm();page.succeed();await tick();
  assert.equal(page.state().published.payload.bio,'Input changed after confirmation opened');assert.equal(page.publish.disabled,true);
  page.input('region','A private region');page.click('save');page.succeed();await tick();
  assert.equal(page.publish.disabled,true,'A private-only saved change must not enable Publish.');
  page.click('unpublish');page.confirm();page.succeed();await tick();
  assert.equal(page.state().published,null);assert.equal(page.publish.disabled,false,'The acknowledged saved draft may be published again.');
});

test('a server-backed editor never substitutes a local success when the server bridge is missing', async () => {
  const page=editor();delete page.window.OpenProfileServer;
  page.input('bio','Cannot save without the bridge');page.click('save');await tick();
  assert.equal(page.queue.length,0);assert.equal(page.state().savedDraft.bio,'Public description');
  assert.equal(page.state().failed,true);assert.equal(page.publish.disabled,true);
  assert.equal(page.state().publication.reason,'unavailable');
});
