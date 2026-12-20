'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const vm = require('node:vm');
const M = require('../../public/assets/model.js');
const appScript = readFileSync(resolve(__dirname, '../../public/assets/app.js'), 'utf8');
const template = readFileSync(resolve(__dirname, '../../templates/workspace/formats.html.twig'), 'utf8');
const sharingTemplate = readFileSync(resolve(__dirname, '../../templates/workspace/sharing.html.twig'), 'utf8');
const cardTemplate = readFileSync(resolve(__dirname, '../../templates/workspace/card.html.twig'), 'utf8');
const savedAt = '2026-12-10T09:00:00Z';
const tick = () => new Promise(resolve => setImmediate(resolve));

// Run the actual workspace controller against its actual formats markup.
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
  after(node){const parent=this.parentElement,index=parent.children.indexOf(this);node.parentElement=parent;parent.children.splice(index+1,0,node);}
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

function page({format='json',source='draft',type='person',id='per_assigned_37',handle='current-name',published=true,deleted=false,base='https://profiles.example/profiles/',payloadId=id,draftId='per_untrusted_draft',publishedHandle=handle,assignedHandle=publishedHandle,includeCardActions=false,workspace='formats',sharingTab='signature'}={}) {
  const document=new Element('document',null);document.ownerDocument=document;
  document.body=new Element('body',document);document.body.dataset.page=workspace;document.append(document.body);
  document.createElement=tag=>new Element(tag,document);
  document.createTextNode=value=>{const el=new Element('text',document);el.textContent=value;return el;};
  const main=template.match(/<main\b[^>]*>[\s\S]*?<\/main>/);assert.ok(main);
  if(workspace==='sharing') {
    if(sharingTab==='signature') parse(document.body,sharingTemplate.match(/<section class="email-signature-panel"[\s\S]*?<\/section>/)[0]);
    else { const section=document.createElement('section'); parse(section,sharingTemplate.match(/<div class="sharing-code-head"[\s\S]*?<\/textarea>/)[0]); document.body.append(section); const code=section.querySelector('#sharing-code'); code.value='<a href="https://profiles.example/current-name" rel="me">OpenProfile</a>'; }
  } else parse(document.body,main[0]);
  if(includeCardActions){
    const article=document.createElement('article');article.setAttribute('data-profile-card','');
    const nav=cardTemplate.match(/<nav\b[^>]*data-card-actions[^>]*>[\s\S]*?<\/nav>/);assert.ok(nav);
    parse(article,nav[0]);document.body.append(article);
  }
  for(const name of ['app-dialog','dialog-title','dialog-content','dialog-icon','dialog-actions','toast','toast-message']){const el=document.createElement('div');el.id=name;document.body.append(el);}
  const ref=type==='organization'?id:'personal',key='test-profile-'+ref;
  const draft=M.normalize(Object.assign(M.empty(type),{id:draftId,handle,firstName:'Nora',lastName:'Winter',organizationName:'Studio Morgen',bio:'UNPUBLISHED_DRAFT_CANARY',visibility:{...M.empty(type).visibility,bio:true}}));
  const publishedPayload={...M.project({...draft,handle:publishedHandle,bio:'Published biography'},{id:payloadId}),id:payloadId};
  const record={version:4,profileId:id,profileType:type,generation:'g1',draft,published:published?{payload:publishedPayload,at:savedAt}:null,savedAt,deleted};
  const store=storage(),transient=storage();store.setItem(key,JSON.stringify(record));
  const copied=[],window=new Element('window',document);
  Object.assign(window,{OpenProfileModel:M,OpenProfileIcons:{},OpenProfileRuntime:{baseUrl:base},OpenProfileWorkspaceStorage:store,
    __OPENPROFILE_BOOTSTRAP__:{serverBacked:true,source,currentRef:ref,states:{[ref]:{profileId:id,handle:assignedHandle}}},
    OpenProfileProfiles:{current:()=>({ref,type,profileId:id}),storageKey:()=>key,workingKey:()=>key+'.working',decorateHref:(href,value)=>href+(value==='personal'?'':'&profile='+encodeURIComponent(value))},
    OpenProfileServer:{syncState(){throw new Error('No writes should occur while viewing or copying format URLs.');}},
  });
  const context=vm.createContext({window,document,localStorage:store,sessionStorage:transient,location:{search:workspace==='sharing'?'?tab='+sharingTab:'?format='+format,origin:'https://preview.example',href:'https://preview.example/'+(workspace==='sharing'?'app/sharing?tab='+sharingTab:'formats?format='+format)},
    navigator:{platform:'Mac',clipboard:{writeText:async value=>{copied.push(value);}}},URLSearchParams,URL,Blob,TextEncoder,CustomEvent:class{constructor(type,options){this.type=type;Object.assign(this,options);}},setTimeout:()=>0,clearTimeout(){},console});
  vm.runInContext(appScript,context);
  const q=selector=>document.querySelector(selector);
  const click=async selector=>{const target=q(selector);assert.ok(target);document.dispatchEvent({type:'click',target,preventDefault(){}});await tick();};
  return {q,click,copied,window,document,record,store,key};
}

test('WebFinger copies its own published address and stops after unpublishing', async () => {
  const p = page({format:'webfinger',handle:'pending-draft',assignedHandle:'public-name',publishedHandle:'public-name'});
  assert.equal(p.q('[data-code-format=webfinger]').getAttribute('aria-current'),'true');
  assert.equal(p.q('[data-code-format=json]').hasAttribute('aria-current'),false);
  p.q('#webfinger-address').textContent = 'public-name@profiles.example';
  assert.equal(p.q('#webfinger-row').hidden, false);
  assert.equal(p.q('#webfinger-status').hidden, true);
  await p.click('[data-action=copy-webfinger-address]');
  assert.deepEqual(p.copied, ['public-name@profiles.example']);
  p.store.setItem(p.key, JSON.stringify({...p.record, published:null}));
  p.window.dispatchEvent({type:'pageshow', persisted:true});
  assert.equal(p.q('#webfinger-row').hidden, true);
  assert.equal(p.q('#webfinger-status').hidden, false);
  await p.click('[data-action=copy-webfinger-address]');
  assert.equal(p.copied.length, 1);
});

test('a change in another tab stops a stale WebFinger address being copied', async () => {
  const p = page({format:'webfinger'});
  p.store.isStale = () => true;
  await p.click('[data-action=copy-webfinger-address]');
  assert.deepEqual(p.copied, []);
  assert.equal(p.q('#webfinger-row').hidden, true);
  assert.equal(p.q('#webfinger-status').hidden, false);
  assert.match(p.q('#webfinger-status').textContent, /Reload/);
});

test('WebFinger keeps the selected organization and never invents a download URL', async () => {
  const p = page({format:'webfinger',source:'published',type:'organization',id:'org_navigation_48'});
  assert.equal(p.q('[data-code-format=qr]').href,'/formats?format=qr&source=published&profile=org_navigation_48');
  assert.equal(p.q('[data-code-format=webfinger]').href,'/formats?format=webfinger&source=published&profile=org_navigation_48');
  await p.click('[data-action=copy-format-url]');
  await p.click('[data-action=copy-format-id-url]');
  assert.deepEqual(p.copied,[]);
});

test('all five public formats separate labeled URL copies from the matching file content',async()=>{
  for(const [format,extension]of Object.entries({json:'json',jsonld:'jsonld',md:'md',vcf:'vcf',jscontact:'jscontact.json'})){
    const p=page({format});
    const handleURL='https://profiles.example/profiles/current-name.'+extension;
    const idURL='https://profiles.example/profiles/id/per_assigned_37.'+extension;
    assert.equal(p.q('#format-url-inline').textContent,handleURL);
    assert.equal(p.q('#format-id-url-inline').textContent,idURL);
    assert.equal(p.q('[data-action=copy-format-url]').disabled,false);
    assert.equal(p.q('[data-action=copy-format-id-url]').disabled,false);
    assert.equal(p.q('[data-action=copy-format-url]').textContent,'Copy URL');
    assert.equal(p.q('[data-action=copy-format-id-url]').textContent,'Copy URL');
    assert.equal(p.q('[data-action=copy-format]').textContent,'Copy content');
    assert.equal(p.q('[data-action=copy-format]').closest('.format-code-toolbar'),p.q('.format-code-toolbar'));
    assert.equal(p.q('[data-action=copy-format]').closest('.format-code-bar'),null);
    await p.click('[data-action=copy-format-url]');await p.click('[data-action=copy-format-id-url]');await p.click('[data-action=copy-format]');
    assert.deepEqual(p.copied,[handleURL,idURL,p.q('#format-code').textContent]);
    assert.match(p.q('#format-urls-note').textContent,/published details/);
    assert.equal(p.q('[data-standard-format-output]').hidden,false);
  }
});

test('organization context and the configured mount win over snapshot IDs, drafts and request host',async()=>{
  const p=page({type:'organization',id:'org_assigned_37',source:'published',payloadId:'per_foreign_snapshot',draftId:'per_foreign_draft',base:'https://organization.example/profile-host///'});
  const expected='https://organization.example/profile-host/id/org_assigned_37.json';
  assert.equal(p.q('#format-id-url-inline').textContent,expected);
  await p.click('[data-action=copy-format-id-url]');assert.deepEqual(p.copied,[expected]);
  for(const value of ['per_foreign_snapshot','per_foreign_draft','preview.example','profile-host/profile-host'])assert.equal(p.q('#format-id-url-inline').textContent.includes(value),false);
});

test('the same assigned ID URL survives username changes while the username URL follows the chosen source',()=>{
  const before=page({handle:'before-name'}),after=page({handle:'after-name'});
  assert.notEqual(before.q('#format-url-inline').textContent,after.q('#format-url-inline').textContent);
  assert.equal(before.q('#format-id-url-inline').textContent,after.q('#format-id-url-inline').textContent);
  const source=page({handle:'unsaved-name',publishedHandle:'published-name',source:'published'});
  assert.equal(source.q('#format-url-inline').textContent,'https://profiles.example/profiles/published-name.json');
  assert.equal(source.q('#format-code').textContent.includes('UNPUBLISHED_DRAFT_CANARY'),false);
  assert.equal(source.q('#format-id-url-inline').textContent,before.q('#format-id-url-inline').textContent);
});

test('an unpublished draft can copy its future ID URL with a publication note, but published mode never substitutes that draft',async()=>{
  const draft=page({published:false});
  assert.match(draft.q('#format-urls-note').textContent,/Publish your profile/);
  assert.match(draft.q('#format-code').textContent,/UNPUBLISHED_DRAFT_CANARY/);
  await draft.click('[data-action=copy-format-id-url]');assert.equal(draft.copied.length,1);
  const missing=page({published:false,source:'published'});
  assert.equal(missing.q('[data-action=copy-format-url]').disabled,true);
  assert.equal(missing.q('[data-action=copy-format-id-url]').disabled,true);
  assert.match(missing.q('#format-id-url-inline').textContent,/No published version/);
  assert.equal(missing.q('#format-code').textContent.includes('UNPUBLISHED_DRAFT_CANARY'),false);
  await missing.click('[data-action=copy-format-url]');await missing.click('[data-action=copy-format-id-url]');assert.deepEqual(missing.copied,[]);
});

test('malformed or missing assigned IDs disable only their URL, while valid legacy IDs keep working',async()=>{
  for(const id of ['', 'per_', 'per_bad/name', 'per_'+('a'.repeat(37)), 'other_valid', 'per_UPPERCASE']){
    const p=page({id});
    assert.equal(p.q('[data-action=copy-format-id-url]').disabled,true,id);
    assert.equal(p.q('[data-action=copy-format-url]').disabled,false,id);
    await p.click('[data-action=copy-format-id-url]');assert.deepEqual(p.copied,[]);
  }
  for(const id of ['per_demo_7b4132e8','org_'+('a'.repeat(36))]){
    const p=page({id});
    assert.equal(p.q('[data-action=copy-format-id-url]').disabled,false);
    assert.equal(p.q('#format-id-url-inline').textContent,'https://profiles.example/profiles/id/'+id+'.json');
  }
});

test('signature is now only rendered in Sharing and uses the selected snapshot',async()=>{
  assert.doesNotMatch(template,/data-code-format="signature"|id="email-signature-panel"/);
  const signature=page({workspace:'sharing',source:'published'});
  assert.equal(signature.q('[data-standard-format-output]'),null);
  assert.ok(signature.q('#email-signature-panel'));
  assert.match(signature.q('#email-signature-preview').textContent,/Nora Winter/);
  await signature.click('[data-action=copy-signature-plain]');
  assert.match(signature.copied[0],/Nora Winter/);
  assert.doesNotMatch(signature.copied[0],/UNPUBLISHED_DRAFT_CANARY/);
  const unpublished=page({workspace:'sharing',source:'published',published:false});
  assert.equal(unpublished.q('[data-action=copy-signature-plain]').disabled,true);
});
test('Sharing copies the literal embed HTML, never markup interpreted by the editor',async()=>{
  const sharing=page({workspace:'sharing',sharingTab:'badges'});
  await sharing.click('[data-action=copy-sharing-html]');
  assert.deepEqual(sharing.copied,['<a href="https://profiles.example/current-name" rel="me">OpenProfile</a>']);
});
test('deleted profiles cannot copy an invented public ID endpoint',async()=>{
  const deleted=page({deleted:true});
  await deleted.click('[data-action=copy-format-id-url]');assert.deepEqual(deleted.copied,[]);
  assert.equal(deleted.q('[data-action=copy-format-id-url]').disabled,true);
});

test('QR displays an image of the assigned public address and offers an SVG download after loading',async()=>{
  const p=page({format:'qr',handle:'unsaved-draft-name',publishedHandle:'old-snapshot-name',assignedHandle:'assigned-name',includeCardActions:true});
  const url='https://profiles.example/profiles/assigned-name',image=p.q('#format-qr-image'),download=p.q('[data-qr-download]');
  assert.equal(p.q('[data-code-format=qr]').getAttribute('aria-current'),'true');
  assert.equal(p.q('#qr-format-panel').hidden,false);
  assert.equal(p.q('[data-text-format-content]').hidden,true);
  assert.equal(p.q('#email-signature-panel'),null);
  assert.equal(p.q('#format-code').textContent,'');
  assert.equal(p.q('#format-url-inline').textContent,url+'.qr');
  assert.equal(p.q('#format-id-url-inline').textContent,'https://profiles.example/profiles/id/per_assigned_37.qr');
  assert.equal(p.q('#format-qr-profile-url').textContent,url);
  assert.equal(image.getAttribute('src'),url+'.qr');
  assert.equal(p.q('[data-card-qr]').getAttribute('href'),url+'.qr');
  assert.equal(p.q('[data-card-qr]').hasAttribute('data-card-download'),false);
  let prevented=false;p.document.dispatchEvent({type:'click',target:p.q('[data-card-qr]'),preventDefault(){prevented=true;}});
  assert.equal(prevented,false,'The QR card link keeps its normal image navigation.');
  assert.equal(download.hasAttribute('href'),false);
  image.dispatchEvent({type:'load',target:image});
  assert.equal(image.hidden,false);
  assert.equal(download.getAttribute('href'),url+'.qr?download=1');
  assert.equal(download.getAttribute('download'),'assigned-name-qr.svg');
  assert.equal(download.getAttribute('aria-disabled'),'false');
  assert.match(p.q('#format-qr-status').textContent,/Scan to open/);
  await p.click('[data-action=copy-format-url]');await p.click('[data-action=copy-format-id-url]');await p.click('[data-action=copy-format]');
  assert.deepEqual(p.copied,[url+'.qr','https://profiles.example/profiles/id/per_assigned_37.qr']);
});

test('organization QR keeps the authorized profile and deployment mount in both URLs',()=>{
  const p=page({format:'qr',source:'published',type:'organization',id:'org_assigned_48',handle:'studio-morgen',publishedHandle:'old-studio',assignedHandle:'studio-morgen',payloadId:'per_foreign_snapshot',base:'https://organization.example/profile-host///',includeCardActions:true});
  assert.equal(p.q('#format-qr-image').getAttribute('src'),'https://organization.example/profile-host/studio-morgen.qr');
  assert.equal(p.q('#format-id-url-inline').textContent,'https://organization.example/profile-host/id/org_assigned_48.qr');
  assert.equal(p.q('[data-code-format=qr]').href,'/formats?format=qr&source=published&profile=org_assigned_48');
  assert.equal(p.q('#format-qr-profile-url').textContent,'https://organization.example/profile-host/studio-morgen');
  assert.equal(p.q('[data-card-qr]').getAttribute('href'),'https://organization.example/profile-host/studio-morgen.qr');
});

test('unpublished and deleted profiles never load or download a QR for a draft',async()=>{
  for(const options of [{published:false},{published:false,source:'published'},{deleted:true},{assignedHandle:'invalid/name'}]){
    const p=page({format:'qr',includeCardActions:true,...options}),image=p.q('#format-qr-image'),download=p.q('[data-qr-download]');
    assert.equal(image.hasAttribute('src'),false);
    assert.equal(image.hidden,true);
    assert.equal(p.q('.qr-format-image-wrap').hidden,true);
    assert.equal(download.hasAttribute('href'),false);
    assert.equal(download.getAttribute('aria-disabled'),'true');
    assert.equal(p.q('#format-qr-profile-url').textContent,'');
    await p.click('[data-action=copy-format-url]');await p.click('[data-action=copy-format-id-url]');
    assert.deepEqual(p.copied,[]);
    let prevented=false;p.document.dispatchEvent({type:'click',target:download,preventDefault(){prevented=true;}});
    assert.equal(prevented,true);
    const cardQr=p.q('[data-card-qr]');assert.equal(cardQr.hasAttribute('href'),false);assert.equal(cardQr.getAttribute('aria-disabled'),'true');
    prevented=false;p.document.dispatchEvent({type:'click',target:cardQr,preventDefault(){prevented=true;}});assert.equal(prevented,true);
  }
});

test('a QR load failure explains recovery and keeps the failed image out of the download action',()=>{
  const p=page({format:'qr'}),image=p.q('#format-qr-image');
  image.dispatchEvent({type:'error',target:image});
  assert.equal(image.hidden,true);
  assert.match(p.q('#format-qr-status').textContent,/could not be loaded/);
  assert.equal(p.q('[data-qr-download]').hasAttribute('href'),false);
  assert.equal(p.q('[data-qr-download]').getAttribute('aria-disabled'),'true');
});

test('a stale QR download is stopped and the old image is cleared before browser navigation',()=>{
  const p=page({format:'qr',includeCardActions:true}),image=p.q('#format-qr-image'),download=p.q('[data-qr-download]');
  image.dispatchEvent({type:'load',target:image});
  const replacement={...p.record,generation:'g2',published:null};p.store.setItem(p.key,JSON.stringify(replacement));
  let prevented=false;p.document.dispatchEvent({type:'click',target:p.q('[data-card-qr]'),preventDefault(){prevented=true;}});
  assert.equal(prevented,true);
  assert.equal(image.hasAttribute('src'),false);
  assert.equal(download.hasAttribute('href'),false);
  assert.equal(p.q('[data-card-qr]').hasAttribute('href'),false);
});

test('QR, JSON and QR page navigation preserve format context without requesting hidden QR images',()=>{
  for(const format of ['qr','json','qr']){
    const p=page({format,source:'published',type:'organization',id:'org_navigation_48'}),qr=format==='qr';
    assert.equal(p.q('#qr-format-panel').hidden,!qr);
    assert.equal(p.q('[data-text-format-content]').hidden,qr);
    assert.equal(p.q('#format-qr-image').hasAttribute('src'),qr);
    assert.equal(p.q('[data-code-format=qr]').href,'/formats?format=qr&source=published&profile=org_navigation_48');
    assert.equal(p.q('[data-code-format=json]').href,'/formats?format=json&source=published&profile=org_navigation_48');
    if(!qr)assert.equal(JSON.parse(p.q('#format-code').textContent).handle,'current-name');
  }
});

test('returning to QR after unpublishing removes the cached image and disables both public URLs',()=>{
  const p=page({format:'qr'}),image=p.q('#format-qr-image');
  image.dispatchEvent({type:'load',target:image});
  p.store.setItem(p.key,JSON.stringify({...p.record,published:null}));
  p.window.dispatchEvent({type:'pageshow',persisted:true});
  assert.equal(image.hasAttribute('src'),false);
  assert.equal(image.hidden,true);
  assert.equal(p.q('[data-qr-download]').hasAttribute('href'),false);
  assert.equal(p.q('[data-action=copy-format-url]').disabled,true);
  assert.equal(p.q('[data-action=copy-format-id-url]').disabled,true);
  assert.match(p.q('#format-qr-status').textContent,/Publish your profile/);
});
