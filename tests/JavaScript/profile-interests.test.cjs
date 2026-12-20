'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const M = require('../../public/assets/model.js');

const topic=(id='reading',name='Reading',visibility=true)=>({id,name,public:visibility});
function person(items=[topic()],enabled=true) {
  const draft=M.empty();draft.handle='interest-person';draft.extensions.interests={enabled,items};return draft;
}
const project=draft=>M.project(draft,{id:'per_interests_test'});
const parsedJson=payload=>JSON.parse(M.formats(payload).json);

// The profile stores a private draft separately from its saved public projection.
test('Interests defaults preserve old profiles and remain personal-only',()=>{
  assert.equal(M.MAX_INTERESTS,10);
  assert.deepEqual(M.emptyInterests(),{enabled:false,items:[]});
  const old=M.empty();delete old.extensions.interests;
  assert.deepEqual(M.normalize(old).extensions.interests,M.emptyInterests());
  assert.equal(project(old).extensions?.interests,undefined);
  const organization=M.organizationEmpty();organization.handle='example-company';organization.organizationName='Example Company';organization.extensions.interests={enabled:true,items:[topic()]};
  assert.equal(M.normalize(organization).extensions.interests,undefined);
  assert.equal(project(organization).extensions?.interests,undefined);
  assert.equal(M.empty('organization').extensions.interests,undefined);
  for(const profileType of ['organization','unsupported',false,1])assert.deepEqual(M.interestEntries({profileType,extensions:{interests:{enabled:true,items:[{name:'PRIVATE_ORG_INTEREST'}]}}}),[]);
});

test('draft private/default and disabled topics never become public; disabling retains editable values',()=>{
  for(const entry of [{id:'missing',name:'PRIVATE_TOPIC'},topic('private','PRIVATE_TOPIC',false),topic('string','PRIVATE_TOPIC','true'),topic('number','PRIVATE_TOPIC',1),topic('null','PRIVATE_TOPIC',null)]) {
    const draft=M.normalize(person([entry]));
    assert.equal(draft.extensions.interests.items[0].public,false);
    assert.equal(project(draft).extensions?.interests,undefined);
  }
  const disabled=M.normalize(person([topic()],false));
  assert.equal(disabled.extensions.interests.items[0].name,'Reading');
  assert.equal(project(disabled).extensions?.interests,undefined);
  for(const enabled of [false,null,1,'true',undefined])assert.equal(M.publicInterests({enabled,items:[topic()]}),null);
  for(const items of [[],[topic('blank',' \u00a0\ufeff\t ')],null,{},'INVALID'])assert.equal(M.publicInterests({enabled:true,items}),null);
});

test('public interests preserve saved row order and IDs without visibility or unexpected properties',()=>{
  const draft=person([topic('watches','Mechanical watches'),topic('private','PRIVATE_TOPIC',false),{...topic('travel','Slow travel'),url:'javascript:PRIVATE_URL',notes:'PRIVATE_NOTES'}]);
  const saved=M.normalize(JSON.parse(JSON.stringify(draft))),payload=project(saved);
  assert.deepEqual(payload.extensions.interests,{enabled:true,items:[{id:'watches',name:'Mechanical watches'},{id:'travel',name:'Slow travel'}]});
  assert.deepEqual(M.publicInterests(saved.extensions.interests),payload.extensions.interests);
  assert.deepEqual(M.interestEntries(payload),payload.extensions.interests.items);
  assert.ok(M.publicLabels(payload).includes('Interest: Mechanical watches'));
  assert.equal(M.publicLabels(payload).some(value=>value.includes('PRIVATE_')),false);
  assert.equal(payload.extensions.interests.url,undefined);
});

test('normalization bounds Unicode names, source positions and duplicate IDs without coercing invalid rows',()=>{
  const long='a'.repeat(100);
  const input={enabled:true,items:[
    {id:long,name:'  Hiking\r\n  &\t music \ufeff\u0085\u180e ',public:true},
    {id:long,name:'😀'.repeat(85),public:true},
    null,'PRIVATE_STRING',7,[],
    {id:'__proto__',name:'A\0B\nC',public:true},
    {id:'line\n',name:123,public:true},
    {id:long,name:'Third',public:true},
    {name:'Tenth',public:true},
    {name:'PRIVATE_OVER_LIMIT',public:true},
  ]};
  const normalized=M.normalizeInterests(input);
  assert.equal(normalized.items.length,6);
  assert.equal(normalized.items[0].name,'Hiking & music');
  assert.equal(normalized.items[1].name,'😀'.repeat(80));
  assert.equal(normalized.items[1].id,long.slice(0,98)+'_2');
  assert.equal(normalized.items[4].id,long.slice(0,98)+'_3');
  assert.equal(normalized.items[2].id,'interest-7');
  assert.equal(normalized.items[2].name,'AB C');
  assert.equal(normalized.items[3].id,'interest-8');
  assert.equal(normalized.items[3].name,'');
  assert.equal(normalized.items[5].id,'interest-10');
  assert.deepEqual(M.normalizeInterests(normalized),normalized,'Generated IDs stay stable after a save/reload normalization.');
  assert.equal(JSON.stringify(normalized).includes('PRIVATE_'),false);
});

test('enabled interest validation reports the exact editor row and ignores a disabled extension',()=>{
  const draft=person([topic('one',' '),topic('two','𠮷'.repeat(81)),topic('three','𠮷'.repeat(80))]);
  assert.equal(M.validate(draft).interest0,'Please add an interest.');
  assert.equal(M.validate(draft).interest1,'Use 80 characters or fewer.');
  assert.equal(M.validate(draft).interest2,undefined);
  draft.extensions.interests.enabled=false;
  assert.equal(Object.keys(M.validate(draft)).some(key=>key.startsWith('interest')),false);
});

test('private changes do not activate Publish, while public topic changes, removal and disabling do',()=>{
  const saved=person([topic(),topic('private','Hidden topic',false)]),published=project(saved);
  const privateEdit=M.clone(saved);privateEdit.extensions.interests.items[1].name='Another hidden topic';
  assert.equal(M.samePublication(project(privateEdit),published),true);
  assert.equal(M.publicationState({savedDraft:privateEdit,published,savedAt:'2026-12-10'}).reason,'unchanged');
  for(const edit of [draft=>draft.extensions.interests.items[0].name='Travel',draft=>draft.extensions.interests.items[1].public=true,draft=>draft.extensions.interests.items.shift(),draft=>draft.extensions.interests.enabled=false]) {
    const changed=M.clone(saved);edit(changed);
    assert.equal(M.samePublication(project(changed),published),false);
    assert.equal(M.publicationState({savedDraft:changed,published,savedAt:'2026-12-10'}).reason,'ready');
    assert.equal(M.publicationState({savedDraft:changed,published,savedAt:'2026-12-10',dirty:true}).reason,'unsaved');
  }
  const regenerated=M.clone(published);regenerated.extensions.interests.items[0].id='another-generated-id';
  assert.equal(M.samePublication(regenerated,published),true,'Generated IDs are not visible content.');
  assert.equal(M.samePublication(project(person([],true)),project(person([topic('private','Hidden',false)],true))),true);
});

test('published snapshot readers and every explicit download reject hidden, disabled and organization topics',async()=>{
  const payload=project(person());
  payload.extensions.interests.items.push({id:'private',name:'PRIVATE_FALSE',public:false},{id:'string',name:'PRIVATE_STRING',public:'true'},{id:'missing',name:'Music'});
  payload.extensions.interests.extra='PRIVATE_EXTRA';
  payload.extensions.interests.items[0].notes='PRIVATE_ROW_DATA';
  const before=JSON.stringify(payload);
  assert.deepEqual(M.interestEntries(payload).map(row=>row.name),['Reading','Music']);
  for(const output of Object.values(M.formats(payload)))assert.doesNotMatch(output,/PRIVATE_/);
  for(const format of ['json','jsonld','md','vcf','jscontact']) {
    const result=await M.downloadFormat(payload,format);
    assert.doesNotMatch(result.value,/PRIVATE_/,format);
    assert.match(result.value,/Reading/,format);
  }
  for(const variant of [{...payload,profileType:'organization'},{...payload,extensions:{interests:{...payload.extensions.interests,enabled:false}}}]) {
    assert.deepEqual(M.interestEntries(variant),[]);
    for(const output of Object.values(M.formats(variant)))assert.doesNotMatch(output,/Reading|Music|PRIVATE_/);
    assert.equal(parsedJson(variant).extensions?.interests,undefined);
    assert.doesNotMatch((await M.downloadFormat(variant,'json')).value,/Reading|Music|PRIVATE_/);
  }
  assert.equal(JSON.stringify(payload),before,'Readers never mutate the published source or editable data.');
});

test('public interests reach every format as interests rather than expertise and add no standalone route',()=>{
  const payload=project(person([topic('reading','Reading'),topic('music','Live music')])),formats=M.formats(payload),jsonld=JSON.parse(formats.jsonld),contact=JSON.parse(formats.jscontact);
  assert.deepEqual(JSON.parse(formats.json).extensions.interests.items,[{id:'reading',name:'Reading'},{id:'music',name:'Live music'}]);
  assert.deepEqual(jsonld['op:interests'],['Reading','Live music']);
  assert.deepEqual(jsonld['@context'],['https://schema.org',{op:'https://openprofile.id/ns/'}]);
  assert.equal(jsonld.knowsAbout,undefined);
  assert.match(formats.md,/## Interests\n\n- Reading\n- Live music/);
  assert.match(formats.vcf.replace(/\r\n /g,''),/NOTE:Interests\\nReading\\, Live music/);
  assert.equal(contact.notes.interests.note,'Reading, Live music');
  assert.equal(contact.links.interests,undefined);
  for(const output of Object.values(formats))assert.equal(output.includes('/interest-person/interests'),false);
  payload.extensions.career={enabled:true,skills:[{name:'PHP'}]};
  assert.deepEqual(M.jsonld(payload).knowsAbout,['PHP']);
  assert.deepEqual(M.jsonld(payload)['op:interests'],['Reading','Live music']);
});

test('interest text is escaped in Markdown and JSON-LD script output and cannot inject vCard fields',()=>{
  const payload=project(person([topic('danger','<script>[Music](evil)</script>\r\nTEL:INJECTED'),topic('unicode','🎵'.repeat(80))])),formats=M.formats(payload);
  assert.ok(formats.md.includes('\\<script\\>\\[Music\\]\\(evil\\)\\</script\\> TEL:INJECTED'));
  assert.equal(M.jsonldScript(payload).includes('</script>'),false);
  assert.equal(formats.vcf.includes('\r\nTEL:INJECTED'),false);
  assert.equal(JSON.parse(formats.jscontact).notes.interests.note.includes(' TEL:INJECTED'),true);
  for(const line of formats.vcf.split('\r\n'))assert.ok(Buffer.byteLength(line)<=75);
});
