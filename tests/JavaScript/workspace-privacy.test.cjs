'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../public/assets/server-bridge.js'), 'utf8');
const PERSONAL_KEY = 'openprofile.frontend.v04';
const ORG_KEY = 'openprofile.organization.profile.org_old.v1';
const secret = 'SYNTHETIC-PRIVATE-MARKER';

function storage(values = new Map()) {
  return {
    get length() { return values.size; },
    key(index) { return [...values.keys()][index] ?? null; },
    getItem(key) { return values.get(key) ?? null; },
    setItem(key, value) { values.set(key, String(value)); },
    removeItem(key) { values.delete(key); },
    values,
  };
}

function boot(account = '1', withPersonal = true) {
  const state = {type:'person',profileId:'per_'+account,generation:'server-'+account,savedAt:'2026-10-22T00:00:00Z',draft:{firstName:secret,email:secret+'@example.org'},published:null};
  return {serverBacked:true,account:{id:account},currentRef:withPersonal?'personal':'org_new',states:withPersonal?{personal:state}:{org_new:{...state,type:'organization',profileId:'org_new'}},organizations:withPersonal?[]:[{id:'org_new',name:'New account organization'}]};
}

function page(bootstrap, persistent = storage(), transient = storage(), options = {}) {
  const listeners = {window:new Map(),document:new Map()};
  const on = (target, type, callback) => { const list=listeners[target].get(type)||[];list.push(callback);listeners[target].set(type,list); };
  const emit = (target, event) => (listeners[target].get(event.type)||[]).forEach(fn=>fn(event));
  const location = {href:'https://profiles.example/editor',origin:'https://profiles.example',replace(value){this.redirect=value;}};
  const document = {currentScript:options.script || null,body:{cleared:false,replaceChildren(){this.cleared=true;}},querySelectorAll(){return[];},addEventListener(type,fn){on('document',type,fn);},dispatchEvent(event){emit('document',event);}};
  const window = {__OPENPROFILE_BOOTSTRAP__:bootstrap,addEventListener(type,fn){on('window',type,fn);},dispatchEvent(event){emit('window',event);}};
  const sandbox = {window,document,location,localStorage:persistent,sessionStorage:transient,URL,console,setTimeout,clearTimeout,StorageEvent:class {constructor(type,props){this.type=type;Object.assign(this,props);}},CustomEvent:class {constructor(type,props){this.type=type;Object.assign(this,props);}}};
  if (options.denyStorage) for (const name of ['localStorage','sessionStorage']) Object.defineProperty(sandbox,name,{get(){throw new Error('Storage access denied');}});
  vm.runInNewContext(source, sandbox);
  return {window,document,location,persistent,transient,emit,store:window.OpenProfileWorkspaceStorage};
}

test('authorized saved snapshots live in memory and legacy private browser copies are removed', () => {
  const persistent = storage(new Map([[PERSONAL_KEY,secret],[ORG_KEY,secret],['openprofile.account.organizations.v2',secret],['openprofile.sidebar.collapsed','true']]));
  const transient = storage(new Map([[PERSONAL_KEY+'.working',secret],['openprofile.workspace.working.2.personal',secret]]));
  const p = page(boot(),persistent,transient);
  assert.match(p.store.getItem(PERSONAL_KEY),new RegExp(secret));
  assert.equal(persistent.getItem(PERSONAL_KEY),null);
  assert.equal(persistent.getItem(ORG_KEY),null);
  assert.equal(persistent.getItem('openprofile.sidebar.collapsed'),'true');
  assert.equal([...persistent.values.values()].some(v=>v.includes(secret)),false);
  assert.equal([...transient.values.values()].some(v=>v.includes(secret)),false);
  assert.equal(p.store.workingKey('personal'),'openprofile.workspace.working.1.personal');
  p.store.setItem(PERSONAL_KEY,JSON.stringify({generation:'server-1',draft:{email:secret}}));
  assert.equal([...persistent.values.values()].some(v=>v.includes(secret)),false);
});

test('extension tabs survive navigation only while the profile belongs to the active workspace', () => {
  const persistent=storage(),transient=storage();
  const key=page(boot(),persistent,transient).store.workingKey('personal')+'.extensionTab';
  transient.setItem(key,'projects');
  page(boot(),persistent,transient);
  assert.equal(transient.getItem(key),'projects');
  page(boot('2'),persistent,transient);
  assert.equal(transient.getItem(key),null);
});

test('account switch prunes previous transient drafts and exposes only the new authorized states', () => {
  const persistent=storage(), transient=storage();
  const a=page(boot('1'),persistent,transient);
  transient.setItem(a.store.workingKey('personal'),secret);
  const b=page(boot('2',false),persistent,transient);
  assert.equal(b.store.getItem(PERSONAL_KEY),null);
  assert.equal(transient.getItem(a.store.workingKey('personal')),null);
  assert.ok(b.store.getItem('openprofile.organization.profile.org_new.v1'));
  a.emit('window',{type:'storage',key:'openprofile.workspace.account',newValue:'2'});
  assert.equal(a.store.getItem(PERSONAL_KEY),null);
  assert.equal(a.document.body.cleared,true);
  assert.equal(a.location.redirect,'/login');
});

test('logout removes transient private data and invalidates other tabs without broadcasting snapshots', () => {
  const persistent=storage(),transient=storage();
  const a=page(boot(),persistent,transient);
  const other=page(boot(),persistent,storage());
  transient.setItem(a.store.workingKey('personal'),secret);
  other.transient.setItem(other.store.workingKey('personal'),secret);
  a.emit('document',{type:'submit',target:{method:'post',action:'https://profiles.example/logout'}});
  assert.equal(a.store.getItem(PERSONAL_KEY),null);
  assert.equal([...transient.values.values()].some(v=>v.includes(secret)),false);
  assert.equal([...persistent.values.values()].some(v=>v.includes(secret)),false);
  other.emit('window',{type:'storage',key:'openprofile.workspace.account',newValue:null});
  assert.equal(other.store.getItem(PERSONAL_KEY),null);
  assert.equal(other.transient.values.size,0);
  assert.equal(other.document.body.cleared,true);
  a.emit('window',{type:'pageshow',persisted:true});
  assert.equal(a.document.body.cleared,true,'Back-forward restoration must not reveal the signed-out page.');
});

test('ordinary revisions preserve the other tab snapshot and signal stale state, while deletion is explicit', () => {
  const persistent=storage();
  const a=page(boot(),persistent),b=page(boot(),persistent);
  const key=[...persistent.values.keys()].find(key=>key.startsWith('openprofile.workspace.revision.'));
  a.store.setItem(PERSONAL_KEY,JSON.stringify({generation:'server-next',draft:{email:secret}}));
  b.emit('window',{type:'storage',key,newValue:persistent.getItem(key)});
  assert.ok(b.store.getItem(PERSONAL_KEY).includes(secret));
  assert.equal(b.store.isStale(PERSONAL_KEY),true);
  a.store.setItem(PERSONAL_KEY,JSON.stringify({generation:'removed-1',deleted:true}));
  b.emit('window',{type:'storage',key,newValue:persistent.getItem(key)});
  assert.equal(JSON.parse(b.store.getItem(PERSONAL_KEY)).deleted,true);
  assert.equal(b.store.isStale(PERSONAL_KEY),false);
  assert.equal([...persistent.values.values()].some(v=>v.includes(secret)),false);
});

test('denied browser-storage getters do not prevent the authorized in-memory workspace', () => {
  const p=page(boot(),storage(),storage(),{denyStorage:true});
  assert.ok(p.store.getItem(PERSONAL_KEY).includes(secret));
});

test('explicit server guest cleanup removes pre-upgrade private data without initializing a workspace', () => {
  const persistent=storage(new Map([[PERSONAL_KEY,secret],['openprofile.sidebar.collapsed','true']]));
  const transient=storage(new Map([['openprofile.workspace.working.1.personal',secret]]));
  const p=page(undefined,persistent,transient,{script:{dataset:{privateStorageCleanup:'true',signedOut:'true'}}});
  assert.equal(p.store,undefined);
  assert.equal(persistent.getItem(PERSONAL_KEY),null);
  assert.equal(transient.values.size,0);
  assert.equal(persistent.getItem('openprofile.sidebar.collapsed'),'true');
});

test('standalone demo storage remains untouched without an explicit server cleanup marker', () => {
  const persistent=storage(new Map([[PERSONAL_KEY,secret]]));
  page(undefined,persistent);
  assert.equal(persistent.getItem(PERSONAL_KEY),secret);
});
