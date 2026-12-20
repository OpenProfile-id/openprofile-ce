'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const M = require('../../public/assets/model.js');
const row = (data={}) => ({id:'service-1',name:'Logo design',description:'Brand identity',duration:'3–4 weeks',priceType:'Starting at',price:'1400',currency:'USD',priceUnit:'Per project',url:'https://example.org/book',public:true,...data});
const draft = (type='person',items=[row()]) => ({...M.empty(type),handle:'service-demo',firstName:'Nora',lastName:'Winter',organizationName:'Demo Studio',extensions:{services:{enabled:true,items}}});

test('Services default disabled and require explicit per-entry visibility on both profile types',()=>{
  for(const type of ['person','organization']){
    assert.deepEqual(M.empty(type).extensions.services,{enabled:false,items:[]});
    const d=draft(type,[row({public:false,name:'PRIVATE'}),row({id:'s2',public:'true',name:'ALSO PRIVATE'}),row({id:'s3'})]);
    const payload=M.project(d);
    assert.deepEqual(payload.extensions.services.items.map(x=>x.name),['Logo design']);
    assert.equal(payload.extensions.services.url,payload.url+'/services');
    assert.equal(Object.hasOwn(payload.extensions.services.items[0],'public'),false);
    for(const text of Object.values(M.formats(payload)))assert.doesNotMatch(text,/PRIVATE/);
    d.extensions.services.enabled=false;assert.equal(M.project(d).extensions?.services,undefined);
    d.extensions.services.enabled=true;d.extensions.services.items=[row({public:false})];assert.equal(M.project(d).extensions?.services,undefined);
  }
});
test('All six price modes, ranges, and invalid values project predictably',()=>{
  const cases=[['Fixed price','1400 USD / Per project'],['Starting at','From 1400 USD / Per project'],['Price range','1400–2000 USD / Per project'],['Free','Free'],['On request','On request'],['Not specified','']];
  for(const [type,expected] of cases){const e=row({priceType:type,maxPrice:'2000'});const p=M.project(draft('person',[e])).extensions.services.items[0];assert.equal(M.servicePrice(p),expected);assert.equal(Object.hasOwn(p,'maxPrice'),type==='Price range');if(['Free','On request','Not specified'].includes(type)){assert.equal(Object.hasOwn(p,'price'),false);assert.equal(Object.hasOwn(p,'currency'),false);}}
  for(const bad of [{price:'-5'},{price:'NaN'},{currency:'1$!'},{priceType:'Price range',maxPrice:'100'},{price:'1e3'}]){const d=draft('person',[row(bad)]);assert.ok(M.validate(M.normalize(d)).service0);const e=M.project(d).extensions.services.items[0];assert.equal(e.priceType,'Not specified');assert.equal(Object.hasOwn(e,'price'),false);}
});
test('Services stay ordered, bounded, and safe; invalid links are not public',()=>{
  const rows=Array.from({length:35},(_,i)=>row({id:'duplicate',name:'Service '+i,url:i===0?'javascript:alert(1)':''}));
  const d=draft('person',rows);const p=M.project(d);assert.equal(p.extensions.services.items.length,30);assert.equal(new Set(p.extensions.services.items.map(e=>e.id)).size,30);assert.equal(p.extensions.services.items[0].name,'Service 0');assert.equal(p.extensions.services.items[29].name,'Service 29');assert.equal(p.extensions.services.items[0].url,undefined);assert.ok(M.validate(M.normalize(d)).service0);
  assert.equal(M.normalizeServices({enabled:'true',items:[null,'bad']}).enabled,false);
});
test('Structured offers and export links include published price, duration and service identity',()=>{
  const p=M.project(draft('organization',[row({priceType:'Price range',maxPrice:'2000'})]));const f=M.formats(p);const offer=JSON.parse(f.jsonld).makesOffer[0];
  assert.equal(offer.itemOffered['@type'],'Service');assert.equal(offer.itemOffered.name,'Logo design');assert.equal(offer.itemOffered['op:duration'],'3–4 weeks');assert.equal(offer['op:priceType'],'Price range');assert.equal(offer.priceSpecification.minPrice,'1400');assert.equal(offer.priceSpecification.maxPrice,'2000');assert.equal(offer.priceCurrency,'USD');assert.match(f.md,/## Services/);assert.match(f.md,/Logo design/);assert.match(f.vcf,/\/services/);assert.match(f.jscontact,/\/services/);
});
test('Services-only edits participate in publication comparison',()=>{
  const d=draft();const p=M.project(d);const changed=draft('person',[row({price:'1500'})]);assert.equal(M.samePublication(M.project(changed),p),false);assert.equal(M.samePublication(M.project(d),p),true);
});
test('Services preview uses authenticated nested route without reserving the public handle',()=>{
  const read=p=>readFileSync(resolve(__dirname,'../..',p),'utf8');
  assert.match(read('src/Controller/WorkspaceController.php'),/Route\('\/app\/services'/);assert.match(read('src/Controller/PublicProfileController.php'),/Route\('\/\{handle\}\/services'/);assert.ok(!JSON.parse(read('config/reserved_handles.json')).includes('services'));
  assert.match(read('templates/workspace/services.html.twig'),/data-extension-kind="services"/);
  assert.match(read('templates/workspace/editor.html.twig'),/data-extension-enabled="services"/);
});
