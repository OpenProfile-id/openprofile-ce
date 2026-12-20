'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const M = require('../../public/assets/model.js');

const linked = () => ({id:'team-linked',name:'Cameron Morgan',position:'Managing Director',public:true,profileId:'per_cameron',profileHandle:'cammie',profileUrl:'https://profiles.example/cammie'});
const manual = () => ({id:'team-manual',name:'Jordan Lee',position:'Designer',public:true});
function organization(items = [linked(), manual()]) {
  const draft=M.organizationEmpty();
  Object.assign(draft,{handle:'example-studio',organizationName:'Example Studio'});
  draft.extensions.team={enabled:true,items};
  return draft;
}
const project = draft => M.project(draft,{id:'org_team_test'});

test('Team is organization-only and an empty or private-only list does not create public content', () => {
  for(const input of [{enabled:false,items:[linked()]},{enabled:true,items:[]},{enabled:true,items:[{...linked(),public:false}]},{enabled:true,items:[{...linked(),public:'true'}]},{enabled:true,items:[{...manual(),name:' \u00a0\ufeff\t '}]}]) {
    const draft=organization();draft.extensions.team=input;
    assert.equal(project(draft).extensions?.team,undefined);
  }
  const personal=M.empty();Object.assign(personal,{handle:'person-profile',extensions:{team:{enabled:true,items:[linked()]}}});
  assert.equal(M.normalize(personal).extensions.team,undefined);
  assert.equal(project(personal).extensions?.team,undefined);
  assert.deepEqual(M.emptyTeam(),{enabled:false,items:[]});
});

test('public Team rows preserve manual names and derive links only from a safe local selected-profile cache', () => {
  const rows=[linked(),manual(),{id:'empty-role',name:'Freelance Person',public:true},{...linked(),id:'private',name:'PRIVATE_TEAM_NAME',position:'PRIVATE_ROLE',public:false}];
  const payload=project(organization(rows));
  assert.equal(payload.extensions.team.url,'https://profiles.example/example-studio/team');
  assert.deepEqual(payload.extensions.team.items,[
    {id:'team-linked',name:'Cameron Morgan',position:'Managing Director',profileId:'per_cameron',url:'https://profiles.example/cammie'},
    {id:'team-manual',name:'Jordan Lee',position:'Designer'},
    {id:'empty-role',name:'Freelance Person',position:''},
  ]);
  assert.equal(JSON.stringify(payload).includes('PRIVATE_'),false);
  assert.ok(M.publicLabels(payload).includes('Team: Jordan Lee'));
  for(const change of [
    {profileUrl:'javascript:alert(1)'},{profileUrl:'https://outside.example/cammie'},
    {profileUrl:'https://profiles.example.evil.example/cammie'},{profileUrl:'https://profiles.example/cammie?token=SECRET'},
    {profileUrl:'https://profiles.example/cammie/extra'},{profileId:'org_another'},
    {profileHandle:'different-person'},{profileId:''},{profileHandle:'../cammie'},
  ]) {
    const row=project(organization([{...linked(),...change}])).extensions.team.items[0];
    assert.equal(row.url,undefined);
    assert.equal(row.profileId,undefined);
    assert.equal(row.name,'Cameron Morgan');
  }
});

test('draft text is bounded by Unicode code points and keeps typed spaces until public projection', () => {
  const normalized=M.normalizeTeam({enabled:true,items:[{name:'  Alex ',position:' Lead ',public:true},{id:'__proto__',name:'A\0B\r\nC',position:123,public:true},{id:'duplicate',name:'😀'.repeat(170),public:true},{id:'duplicate',name:'Second',public:false},null,7]});
  assert.equal(normalized.items[0].name,'  Alex ');
  assert.equal(M.publicTeam(normalized).items[0].name,'Alex');
  assert.equal(M.publicTeam(normalized).items[1].name,'AB C');
  assert.equal(normalized.items[1].position,'');
  assert.notEqual(normalized.items[1].id,'__proto__');
  assert.equal(Array.from(normalized.items[2].name).length,160);
  assert.notEqual(normalized.items[2].id,normalized.items[3].id);
  assert.equal(M.normalizeTeam({enabled:true,items:Array.from({length:75},(_,i)=>({name:'Member '+i,public:true}))}).items.length,50);
});

test('private-only roster edits leave Publish unchanged while public name, role and membership changes count', () => {
  const saved=organization([linked(),{...manual(),public:false}]),published=project(saved);
  const privateEdit=M.clone(saved);privateEdit.extensions.team.items[1].name='Changed private name';
  assert.equal(M.samePublication(project(privateEdit),published),true);
  assert.equal(M.publicationState({savedDraft:privateEdit,published,savedAt:'2026-12-09'}).reason,'unchanged');
  for(const mutate of [d=>d.extensions.team.items[0].name='Cameron',d=>d.extensions.team.items[0].position='Founder',d=>d.extensions.team.items[1].public=true,d=>d.extensions.team.enabled=false]) {
    const draft=M.clone(saved);mutate(draft);
    assert.equal(M.samePublication(project(draft),published),false);
  }
  const normalized=M.normalize(saved);
  assert.equal(M.samePublication(project(normalized),published),true);
  const blank=organization([]),privateOnly=organization([{...manual(),public:false}]);
  assert.equal(M.samePublication(project(blank),project(privateOnly)),true);
});

test('public Team data reaches every format without invented organization membership relationships', () => {
  const payload=project(organization()),formats=M.formats(payload),json=JSON.parse(formats.json),jsonld=JSON.parse(formats.jsonld),card=JSON.parse(formats.jscontact);
  assert.equal(json.extensions.team.items.length,2);
  assert.deepEqual(jsonld.employee,[
    {'@type':'Person',name:'Cameron Morgan',jobTitle:'Managing Director',identifier:'per_cameron',url:'https://profiles.example/cammie'},
    {'@type':'Person',name:'Jordan Lee',jobTitle:'Designer'},
  ]);
  assert.ok(formats.md.includes('## Team'));
  assert.ok(formats.md.includes('[Cameron Morgan](https://profiles.example/cammie) · Managing Director'));
  assert.ok(formats.md.includes('Jordan Lee · Designer'));
  const vcard=formats.vcf.replace(/\r\n /g,'');
  assert.ok(vcard.includes('Team\\nCameron Morgan — Managing Director (https://profiles.example/cammie)\\nJordan Lee — Designer'));
  assert.ok(vcard.includes('URL:https://profiles.example/example-studio/team'));
  assert.equal(/\r\n(?:MEMBER|RELATED)/.test(vcard),false);
  assert.equal(card.notes.team.note,'Cameron Morgan — Managing Director (https://profiles.example/cammie)\nJordan Lee — Designer');
  assert.deepEqual(card.links.team,{uri:'https://profiles.example/example-studio/team',label:'Team'});
  assert.equal(card.relatedTo,undefined);
});

test('public snapshot readers reject hidden rows, unsafe links, disabled lists and personal-profile Team injection', async () => {
  const payload=project(organization());
  payload.extensions.team.items.push({id:'private',name:'PRIVATE_PUBLIC_SNAPSHOT',public:false});
  payload.extensions.team.items[0].url='javascript:PRIVATE_SCRIPT';
  const formats=M.formats(payload);
  for(const output of Object.values(formats)) assert.equal(output.includes('PRIVATE_'),false);
  assert.equal(JSON.parse(formats.json).extensions.team.items[0].url,undefined);
  const download=await M.downloadFormat(payload,'json');
  assert.equal(download.value.includes('PRIVATE_'),false);
  for(const variant of [{...payload,profileType:'person'},{...payload,extensions:{team:{...payload.extensions.team,enabled:false}}}]) {
    for(const output of Object.values(M.formats(variant)))assert.equal(output.includes('Jordan Lee'),false);
    assert.deepEqual(M.teamEntries(variant),[]);
  }
});

test('names and positions remain text in Markdown, JSON-LD script output and folded contact exports', () => {
  const payload=project(organization([{...manual(),name:'<script>[Team](evil)</script>',position:'Lead\r\nTEL:INJECTED'}]));
  const formats=M.formats(payload);
  assert.ok(formats.md.includes('\\<script\\>\\[Team\\]\\(evil\\)\\</script\\>'));
  assert.equal(M.jsonldScript(payload).includes('</script>'),false);
  assert.equal(formats.vcf.includes('\r\nTEL:INJECTED'),false);
  assert.equal(JSON.parse(formats.jscontact).notes.team.note.includes('Lead TEL:INJECTED'),true);
  for(const line of formats.vcf.split('\r\n'))assert.ok(Buffer.byteLength(line)<=75);
});

test('public member reordering changes publication content and survives every formatter', () => {
  const hidden={id:'team-private',name:'PRIVATE_ORDER_CANARY',position:'Hidden',public:false};
  const saved=organization([linked(),hidden,manual()]),published=project(saved);
  const reordered=M.clone(saved);
  reordered.extensions.team.items=[reordered.extensions.team.items[2],reordered.extensions.team.items[1],reordered.extensions.team.items[0]];
  assert.deepEqual(M.normalize(reordered).extensions.team.items.map(row=>row.id),['team-manual','team-private','team-linked']);
  const next=project(reordered);
  assert.deepEqual(next.extensions.team.items.map(row=>row.id),['team-manual','team-linked']);
  assert.equal(next.extensions.team.items[1].url,'https://profiles.example/cammie');
  assert.equal(M.samePublication(next,published),false);
  assert.deepEqual(M.publicationState({savedDraft:reordered,published,savedAt:'2026-12-10'}),{canPublish:true,reason:'ready',publicChanges:true});
  assert.equal(M.publicationState({savedDraft:reordered,published,savedAt:'2026-12-10',dirty:true}).reason,'unsaved');
  assert.deepEqual(M.publicationState({savedDraft:reordered,published:next,savedAt:'2026-12-10'}),{canPublish:false,reason:'unchanged',publicChanges:false});
  const formats=M.formats(next);
  assert.deepEqual(JSON.parse(formats.json).extensions.team.items.map(row=>row.id),['team-manual','team-linked']);
  assert.deepEqual(JSON.parse(formats.jsonld).employee.map(row=>row.name),['Jordan Lee','Cameron Morgan']);
  for(const text of [formats.md,formats.vcf.replace(/\r\n /g,''),JSON.parse(formats.jscontact).notes.team.note]) {
    assert.ok(text.includes('Jordan Lee')&&text.includes('Cameron Morgan'));
    assert.ok(text.indexOf('Jordan Lee')<text.indexOf('Cameron Morgan'));
  }
  for(const text of Object.values(formats))assert.equal(text.includes('PRIVATE_ORDER_CANARY'),false);
});

test('moving only private rows preserves public order and does not enable Publish', () => {
  const hidden={id:'team-private',name:'Private employee',public:false};
  const saved=organization([linked(),hidden,manual()]),published=project(saved);
  for(const order of [[1,0,2],[0,2,1]]) {
    const reordered=M.clone(saved);
    reordered.extensions.team.items=order.map(index=>M.clone(saved.extensions.team.items[index]));
    assert.deepEqual(project(reordered).extensions.team.items,published.extensions.team.items);
    assert.equal(M.samePublication(project(reordered),published),true);
    assert.deepEqual(M.publicationState({savedDraft:reordered,published,savedAt:'2026-12-10'}),{canPublish:false,reason:'unchanged',publicChanges:false});
  }
});
