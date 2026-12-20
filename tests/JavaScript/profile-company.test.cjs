'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const M = require('../../public/assets/model.js');
const reference = (handle='example') => ({profileId:'org_'+handle,handle,url:'https://profiles.example/'+handle});
const publicReference = (handle='example') => ({profileId:'org_'+handle,url:'https://profiles.example/'+handle});
function person() {
  const draft=M.empty();
  Object.assign(draft,{handle:'cammie',firstName:'Cameron',lastName:'Morgan',organization:'Example Studio',organizationProfile:reference()});
  draft.visibility.organization=true;
  draft.extensions.career={...M.emptyCareer(),enabled:true,experience:[{id:'current-role',role:'Co-founder',organization:'Example Studio',organizationProfile:reference(),startDate:'2025-06',current:true,public:true},{id:'old-role',role:'Director',organization:'Previous Studio',organizationProfile:reference('previous-studio'),startDate:'2012',endDate:'2022-06',current:false,public:true}]};
  return draft;
}
const project=draft=>M.project(draft,{id:'per_company_test'});

test('manual company values remain valid and old drafts do not gain public link fields',()=>{
  const draft=person();delete draft.organizationProfile;
  draft.extensions.career.experience.forEach(entry=>delete entry.organizationProfile);
  const normalized=M.normalize(draft),payload=project(draft);
  assert.equal(normalized.organizationProfile,null);
  assert.equal(normalized.extensions.career.experience[0].organizationProfile,null);
  assert.equal(payload.organization,'Example Studio');
  assert.equal(Object.hasOwn(payload,'organizationProfile'),false);
  assert.ok(payload.extensions.career.experience.every(entry=>!Object.hasOwn(entry,'organizationProfile')));
  assert.deepEqual(M.jsonld({...payload,extensions:{}}).worksFor,{'@type':'Organization',name:'Example Studio'});
  assert.equal(M.jscontact(payload).links.company,undefined);
});

test('main Company and each public Career employer project independently without private linkage metadata',()=>{
  const draft=person();
  draft.extensions.career.experience.push({id:'secret',role:'PRIVATE_ROLE',organization:'PRIVATE_COMPANY',organizationProfile:reference('private-company'),public:false});
  let payload=project(draft);
  assert.deepEqual(payload.organizationProfile,publicReference());
  assert.deepEqual(payload.extensions.career.experience[0].organizationProfile,publicReference());
  assert.equal(payload.extensions.career.experience.length,2);
  assert.equal(JSON.stringify(payload).includes('PRIVATE_'),false);
  assert.equal(JSON.stringify(payload).includes('"handle":"example"'),false);
  draft.visibility.organization=false;payload=project(draft);
  assert.equal(payload.organization,undefined);assert.equal(payload.organizationProfile,undefined);
  assert.deepEqual(payload.extensions.career.experience[0].organizationProfile,publicReference());
  draft.extensions.career.enabled=false;payload=project(draft);
  assert.equal(payload.extensions?.career,undefined);
  assert.equal(JSON.stringify(M.formats(payload)).includes('org_example'),false);
  const org=M.organizationEmpty();Object.assign(org,{handle:'organization',organizationName:'Organization',organization:'Example Studio',organizationProfile:reference()});org.visibility.organization=true;org.extensions.career=draft.extensions.career;
  assert.equal(M.normalize(org).organizationProfile,undefined);
  assert.equal(project(org).organizationProfile,undefined);
  assert.equal(project(org).extensions?.career,undefined);
});

test('selecting, unlinking or changing only a public employer reference changes Publish eligibility',()=>{
  const draft=person(),published=project(draft);
  assert.equal(M.publicationState({savedDraft:draft,published,savedAt:'2026-12-09'}).reason,'unchanged');
  for(const change of [d=>d.organizationProfile=null,d=>d.organizationProfile=reference('another-company'),d=>d.extensions.career.experience[0].organizationProfile=null,d=>d.extensions.career.experience[1].organizationProfile=reference('another-company')]){
    const changed=M.clone(draft);change(changed);
    assert.equal(M.samePublication(project(changed),published),false);
    assert.equal(M.publicationState({savedDraft:changed,published,savedAt:'2026-12-09'}).reason,'ready');
  }
  draft.visibility.organization=false;draft.extensions.career.experience[0].public=false;
  const privatePublished=project(draft);draft.organizationProfile=reference('another-company');draft.extensions.career.experience[0].organizationProfile=null;
  assert.equal(M.samePublication(project(draft),privatePublished),true);
});

test('organization references reject malformed IDs, remote URLs, credentials and noncanonical paths',()=>{
  const invalid=[null,[],7,{profileId:'org_example'},...[
    {profileId:'per_someone'},{profileId:'org_example\n'},{profileId:'org_'},{profileId:'org_'+('x'.repeat(61))},{handle:'other-company'},
    {url:'https://profiles.example/example\n'},{url:'javascript:alert(1)'},{url:'https://outside.example/example'},{url:'https://profiles.example.evil.example/example'},
    {url:'https://attacker@profiles.example/example'},{url:'https://profiles.example/example?secret=1'},{url:'https://profiles.example/example#secret'},
    {url:'https://profiles.example/example/extra'},{url:'https://profiles.example/example/'},{url:'https://profiles.example/%65mperon'},
  ].map(change=>({...reference(),...change}))];
  for(const value of invalid){
    assert.equal(M.normalizeOrganizationProfile(value),null,JSON.stringify(value));
    const draft=person();draft.organizationProfile=value;draft.extensions.career.experience[0].organizationProfile=value;
    const payload=project(draft);assert.equal(payload.organizationProfile,undefined);assert.equal(payload.extensions.career.experience[0].organizationProfile,undefined);assert.equal(payload.organization,'Example Studio');
  }
  assert.equal(M.organizationProfileURL(publicReference()),'https://profiles.example/example');
  assert.equal(M.organizationProfileURL({profileId:'org_abc',url:'https://profiles.example/subpath/company'},'https://profiles.example/subpath'),'https://profiles.example/subpath/company');
  assert.equal(M.organizationProfileURL({profileId:'org_abc',url:'https://profiles.example/company'},'https://profiles.example/subpath'),'');
});

test('company names use the same 200 Unicode code point limit in the profile and career',()=>{
  const draft=person();draft.organization='😀'.repeat(210);draft.extensions.career.experience[0].organization=draft.organization;
  const normalized=M.normalize(draft);
  assert.equal(Array.from(normalized.organization).length,200);
  assert.equal(Array.from(normalized.extensions.career.experience[0].organization).length,200);
  draft.organization=' \t ';draft.extensions.career.experience[0].organization='\n';
  const payload=project(draft);assert.equal(payload.organizationProfile,undefined);assert.equal(payload.extensions.career.experience[0].organizationProfile,undefined);
});

test('linked company names survive formats and historical roles retain their dates',()=>{
  const payload=project(person()),formats=M.formats(payload),json=JSON.parse(formats.json),ld=JSON.parse(formats.jsonld),card=JSON.parse(formats.jscontact);
  assert.deepEqual(json.organizationProfile,publicReference());
  assert.equal(json.extensions.career.experience[1].organizationProfile.url,'https://profiles.example/previous-studio');
  assert.deepEqual(ld.worksFor[0],{'@type':'Organization',name:'Example Studio','@id':'https://profiles.example/example#identity',identifier:'org_example',url:'https://profiles.example/example'});
  assert.equal(ld.worksFor[1]['@type'],'EmployeeRole');assert.equal(ld.worksFor[1].roleName,'Co-founder');assert.equal(ld.worksFor[1].startDate,'2025-06');assert.equal(ld.worksFor[1].endDate,undefined);
  assert.equal(ld.worksFor[2].startDate,'2012');assert.equal(ld.worksFor[2].endDate,'2022-06');assert.equal(ld.worksFor[2].worksFor.identifier,'org_previous-studio');
  assert.ok(formats.md.includes('[Example Studio](https://profiles.example/example)'));
  assert.ok(formats.md.includes('[Previous Studio](https://profiles.example/previous-studio)'));
  assert.ok(formats.vcf.replace(/\r\n /g,'').includes('ORG:Example Studio\r\n'));
  assert.ok(formats.vcf.replace(/\r\n /g,'').includes('URL;TYPE=work:https://profiles.example/example\r\n'));
  assert.deepEqual(card.links.company,{uri:'https://profiles.example/example',label:'Example Studio',contexts:{work:true}});
  assert.deepEqual(card.organizations.company,{name:'Example Studio'});
});

test('public snapshots sanitize reference metadata and private rows without consulting private drafts',async()=>{
  const payload=project(person());payload.organizationProfile={...publicReference(),handle:'SECRET_CACHE',privateEmail:'SECRET_EMAIL'};
  payload.extensions.career.experience[0].organizationProfile={profileId:'org_example',url:'javascript:SECRET_SCRIPT'};
  payload.extensions.career.experience.push({organization:'SECRET_COMPANY',organizationProfile:reference(),public:false});
  const before=JSON.stringify(payload);
  for(const format of Object.values(M.formats(payload)))assert.equal(format.includes('SECRET_'),false);
  const download=await M.downloadFormat(payload,'json');assert.equal(download.value.includes('SECRET_'),false);
  assert.equal(JSON.stringify(payload),before);
  const sanitized=JSON.parse(M.formats(payload).json);assert.deepEqual(sanitized.organizationProfile,publicReference());assert.equal(sanitized.extensions.career.experience[0].organizationProfile,undefined);
  const privateRoot={...payload,visibility:{organization:false},organization:'SECRET_MAIN_COMPANY'};
  for(const format of Object.values(M.formats(privateRoot)))assert.equal(format.includes('SECRET_'),false);
});

test('company-only career headings remain linked in Markdown and unsafe organization links are omitted',()=>{
  const draft=person();draft.extensions.career.experience[0].role='';draft.organizationProfile=null;
  const formats=M.formats(project(draft));assert.ok(formats.md.includes('**[Example Studio](https://profiles.example/example)**'));
  const payload=project(draft);payload.organizationProfile={profileId:'per_wrong',url:'https://profiles.example/example'};
  assert.equal(JSON.parse(M.formats(payload).json).organizationProfile,undefined);
});
