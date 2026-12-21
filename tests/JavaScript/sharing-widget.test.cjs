const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const vm = require('node:vm');
const root = resolve(__dirname, '../..');
const source = readFileSync(resolve(root, 'public/assets/profile-card.js'), 'utf8');
const base = 'https://profiles.example/installation/';
const payload = {name:'Nora Winter', initials:'NW', descriptor:'Product designer', location:'Cologne, Germany', bio:'A biography', photo:true, organization:false, handle:'nora-winter', url:base+'nora-winter'};
const tick = () => new Promise(resolve => setImmediate(resolve));

// Run the actual production widget. Keep the fixtures independent of npm or a
// browser installation; the real Shadow DOM layout also has Chromium coverage.
function runtime(version = '1.0.0') {
  const pending = [], definitions = new Map(), nodes = [];
  class Element {
    constructor(tag = 'openprofile-card') { this.tagName = tag; this.children = []; this.attributes = {}; this.events = {}; this.isConnected = false; this.className = ''; this.textContent = ''; nodes.push(this); }
    attachShadow() { return this.shadowRoot = new Element('shadow-root'); }
    setAttribute(key, value) { const old = this.getAttribute(key); this.attributes[key] = String(value); if (this.constructor.observedAttributes?.includes(key)) this.attributeChangedCallback(key, old, String(value)); }
    getAttribute(key) { return this.attributes[key] ?? null; }
    removeAttribute(key) { delete this.attributes[key]; }
    append(...children) { for (const child of children) { this.children.push(child); child.parentNode = this; } }
    replaceChildren(...children) { for (const child of this.children) child.parentNode = null; this.children = []; this.append(...children); }
    replaceWith(node) { const parent = this.parentNode; parent.children[parent.children.indexOf(this)] = node; node.parentNode = parent; this.parentNode = null; }
    addEventListener(event, callback) { this.events[event] = callback; }
    fire(event) { this.events[event]?.(); }
    find(predicate) { for (const child of this.children) { if (predicate(child)) return child; const found = child.find(predicate); if (found) return found; } }
  }
  const registry = {get:key=>definitions.get(key), define:(key,value)=>definitions.set(key,value)};
  const document = {currentScript:{src:base+'assets/profile-card.js?v='+version},createElement:tag=>new Element(tag)};
  const context = vm.createContext({document,window:{customElements:registry},customElements:registry,HTMLElement:Element,URL,AbortController,setTimeout:()=>0,clearTimeout(){},fetch:(url,options)=>new Promise((resolve,reject)=>pending.push({url,options,resolve,reject}))});
  vm.runInContext(source,context);
  function create(id) { const item = new (definitions.get('openprofile-card'))(); item.setAttribute('profile-id', id); item.isConnected = true; item.connectedCallback(); return item; }
  function reply(index, data, status=200) { pending[index].resolve({status,ok:status===200,json:async()=>data}); }
  return {create,reply,pending,nodes,definitions,context};
}
const cls = name => node => node.className.split(' ').includes(name);

test('the widget uses its asset fingerprint for CSS and discards invalid version strings', () => {
  const version = '0ddba11a55e7cafe';
  const style = value => runtime(value).create('per_demo').shadowRoot.children[0].href;
  assert.equal(style(version), base+'assets/sharing-widget.css?v='+version);
  assert.equal(style('unrelated'), base+'assets/sharing-widget.css');
});

test('widget uses the stable ID and anonymous read-only fetch; the server handle controls the current profile link', async () => {
  const r = runtime(), card = r.create('per_demo');
  assert.equal(r.pending[0].url,base+'id/per_demo/embed.json');
  const o = r.pending[0].options;
  assert.equal(o.credentials,'omit'); assert.equal(o.mode,'cors'); assert.equal(o.cache,'no-cache'); assert.equal(o.redirect,'error'); assert.equal(o.referrerPolicy,'no-referrer');
  assert.equal(card.shadowRoot.children[0].href,base+'assets/sharing-widget.css?v=1.0.0');
  r.reply(0,{...payload,handle:'renamed-nora',url:'javascript:alert(1)',name:'<img src=x onerror=alert(1)>'}); await tick();
  assert.equal(card.shadowRoot.find(node=>node.tagName==='h2').textContent,'<img src=x onerror=alert(1)>');
  const footer = card.shadowRoot.find(node=>node.tagName==='footer');
  assert.equal(footer.children.length,1);
  assert.equal(footer.children[0].textContent,'View profile ↗');
  assert.equal(footer.find(node=>node.tagName==='a').href,base+'renamed-nora');
  const identity = card.shadowRoot.find(cls('h-card'));
  assert.equal(identity.find(cls('u-uid')),footer.children[0]);
  assert.equal(identity.find(cls('u-url')),footer.children[0]);
  assert.equal(identity.find(cls('p-name')).textContent,'<img src=x onerror=alert(1)>');
  assert.equal(identity.find(cls('p-note')).textContent,payload.bio);
  assert.equal(identity.find(cls('p-adr')).textContent,payload.location);
  const image = r.nodes.find(node=>node.src===base+'id/per_demo/embed/photo');
  assert.equal(image.crossOrigin,'anonymous'); assert.equal(image.referrerPolicy,'no-referrer');
  assert.equal(card.shadowRoot.find(cls('embed-initials')).textContent,'NW'); image.fire('load');
  assert.equal(card.shadowRoot.find(cls('embed-avatar')),image);
  assert.equal(identity.find(cls('u-photo')),image);
  assert.equal(identity.find(cls('u-logo')),undefined);
  assert.equal(card.getAttribute('aria-busy'),null);
});

test('several widgets coexist and reloading the same script does not redefine the component', async () => {
  const r=runtime(), first=r.create('per_first'), second=r.create('org_second');
  const definition=r.definitions.get('openprofile-card'); vm.runInContext(source,r.context); assert.equal(r.definitions.get('openprofile-card'),definition);
  r.reply(1,{...payload,name:'Studio Morgen',handle:'studio-morgen',organization:true,photo:false}); r.reply(0,{...payload,photo:false}); await tick();
  assert.equal(first.shadowRoot.find(n=>n.tagName==='h2').textContent,'Nora Winter'); assert.equal(second.shadowRoot.find(n=>n.tagName==='h2').textContent,'Studio Morgen');
  assert.ok(first.shadowRoot.find(cls('embed-initials'))); assert.ok(second.shadowRoot.find(cls('embed-initials')));
  assert.equal(second.shadowRoot.find(cls('p-org')).textContent,'Studio Morgen');
  assert.equal(second.shadowRoot.find(cls('u-photo')),undefined);
});

test('stale requests are canceled and unavailable profiles do not retain previously loaded identity', async () => {
  const r=runtime(), card=r.create('per_first'); card.setAttribute('profile-id','per_second');
  assert.equal(r.pending[0].options.signal.aborted,true);
  r.reply(1,{...payload,photo:false}); await tick(); r.reply(0,{...payload,name:'Stale data'}); await tick();
  assert.equal(card.shadowRoot.find(n=>n.tagName==='h2').textContent,'Nora Winter');
  card.setAttribute('profile-id','per_deleted'); assert.equal(card.shadowRoot.find(n=>n.tagName==='h2'),undefined);
  r.reply(2,{},404); await tick(); assert.ok(card.shadowRoot.find(cls('embed-unavailable'))); assert.equal(card.shadowRoot.find(cls('embed-avatar')),undefined);
  assert.equal(card.shadowRoot.find(cls('h-card')),undefined);
  card.setAttribute('profile-id','../../account'); assert.equal(r.pending.length,3); assert.ok(card.shadowRoot.find(cls('embed-unavailable')));
});

test('network errors and invalid responses produce a neutral unavailable card', async () => {
  const r=runtime(), card=r.create('per_demo'); r.pending[0].reject(new Error('offline')); await tick(); assert.ok(card.shadowRoot.find(cls('embed-unavailable')));
  card.setAttribute('profile-id','per_invalid'); r.reply(1,{...payload,handle:'../account'}); await tick(); assert.ok(card.shadowRoot.find(cls('embed-unavailable')));
  card.setAttribute('profile-id','per_another'); card.isConnected=false; card.disconnectedCallback(); assert.equal(r.pending[2].options.signal.aborted,true);
});
