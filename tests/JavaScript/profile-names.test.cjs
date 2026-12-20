'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const Model = require('../../public/assets/model.js');

function draft() {
  return Object.assign(Model.empty(), {firstName:'  Cameron  ',lastName:'  Morgan  ',handle:'cammie',nickname:'Another nickname'});
}

for (const [firstPublic,lastPublic,display,first,last,initials] of [
  [true,true,'Cameron Morgan','Cameron','Morgan','CM'],
  [true,false,'Cameron','Cameron','','C'],
  [false,true,'Morgan','','Morgan','M'],
  [false,false,'cammie','','','C'],
]) {
  test(`name visibility ${firstPublic}/${lastPublic} applies to public projection, initials and every export`, () => {
    const data=draft();Object.assign(data.visibility,{firstName:firstPublic,lastName:lastPublic});
    const payload=Model.project(data);
    assert.equal(Model.normalize(data).displayName,display);
    assert.equal(Model.profileName(data),display);
    assert.deepEqual([payload.displayName,payload.firstName,payload.lastName],[display,first,last]);
    assert.equal(Model.initials(payload.displayName),initials);
    const formats=Model.formats(payload),json=JSON.parse(formats.json),jsonld=JSON.parse(formats.jsonld),card=JSON.parse(formats.jscontact);
    assert.equal(json.displayName,display);
    assert.equal(jsonld.name,display);
    assert.equal(jsonld.givenName,first||undefined);
    assert.equal(jsonld.familyName,last||undefined);
    assert.ok(formats.md.startsWith('# '+display+'\n'));
    assert.ok(formats.vcf.includes('\r\nFN:'+display+'\r\n'));
    const structuredLine=formats.vcf.split('\r\n').find(line=>line.startsWith('N:'));
    assert.equal(structuredLine,first||last?'N:'+last+';'+first+';;;':undefined);
    assert.equal(card.name.full,display);
    const components=[...(first?[{kind:'given',value:first}]:[]),...(last?[{kind:'surname',value:last}]:[])];
    assert.deepEqual(card.name.components,components.length?components:undefined);
    const exported=JSON.stringify(formats);
    if(!firstPublic)assert.equal(exported.includes('Cameron'),false);
    if(!lastPublic)assert.equal(exported.includes('Morgan'),false);
    assert.equal(exported.includes('Another nickname'),false,'Nickname never becomes the automatic replacement name.');
  });
}

test('empty names are valid and use the username even when the fields are public', () => {
  const data=draft();Object.assign(data,{firstName:' \n ',lastName:'\t'});
  assert.deepEqual(Model.validate(data),{});
  assert.equal(Model.project(data).displayName,'cammie');
  assert.ok(Model.publicLabels(Model.project(data)).includes('Username & profile address'));
  data.firstName='Cameron';data.visibility.firstName=false;
  assert.equal(Model.project(data).displayName,'cammie','A private first name plus an empty public last name uses the username.');
  data.handle='';
  assert.equal(typeof Model.validate(data).handle,'string','Username remains mandatory.');
});

test('public name spacing is canonical across previews, exports and publication comparison', () => {
  const data=draft();Object.assign(data,{firstName:'  Jean   Luc  ',lastName:'  Van\t Dyke\n '});
  const payload=Model.project(data);
  assert.deepEqual([payload.firstName,payload.lastName,payload.displayName],['Jean Luc','Van Dyke','Jean Luc Van Dyke']);
  assert.equal(Model.profileName(data),'Jean Luc Van Dyke');
  assert.equal(Model.samePublication(payload,{...payload,firstName:' Jean   Luc ',lastName:'Van\tDyke'}),true);
  assert.equal(data.firstName,'  Jean   Luc  ','Public formatting does not rewrite working input.');
});

test('missing name flags preserve existing public names while explicit malformed flags remain private', () => {
  const legacy={firstName:'Cameron',lastName:'Morgan',handle:'cammie',visibility:{}};
  const normalized=Model.normalize(legacy);
  assert.equal(normalized.visibility.firstName,true);
  assert.equal(normalized.visibility.lastName,true);
  assert.equal(Model.project(normalized).displayName,'Cameron Morgan');
  assert.equal(Model.empty().visibility.firstName,true);
  assert.equal(Model.empty().visibility.lastName,true);
  for(const flag of [false,null,undefined,0,1,'true','false',[],{}]) {
    const data={...legacy,visibility:{firstName:flag,lastName:flag}};
    const projected=Model.project(data);
    assert.equal(projected.displayName,'cammie');
    assert.equal(projected.firstName,'');assert.equal(projected.lastName,'');
  }
  assert.equal(Model.project({...legacy,visibility:{lastName:false}}).displayName,'Cameron');
});

test('explicit empty or malformed structured names never reconstruct a stale display name', () => {
  for(const fields of [{firstName:'',lastName:''},{firstName:null,lastName:null},{firstName:[],lastName:false}]) {
    const data={...fields,displayName:'Old Private Name',handle:'cammie'};
    const normalized=Model.normalize(data);
    assert.deepEqual([normalized.firstName,normalized.lastName,normalized.displayName],['','','cammie']);
    assert.equal(JSON.stringify(Model.formats(Model.project(data))).includes('Old Private Name'),false);
  }
  const legacy={displayName:'Cameron Morgan',handle:'cammie'};
  assert.equal(Model.project(legacy).displayName,'Cameron Morgan','A genuine old display-only draft still migrates.');
});

test('publication comparison honors name visibility and explicit blanks without re-inflating names', () => {
  const data=draft(),original=Model.project(data),savedAt='2026-12-09T12:00:00Z';
  data.visibility.lastName=false;
  assert.equal(Model.publicationState({savedDraft:data,published:original,savedAt}).canPublish,true);
  const firstOnly=Model.project(data);
  data.lastName='A different private last name';
  assert.equal(Model.publicationState({savedDraft:data,published:firstOnly,savedAt}).canPublish,false);
  data.visibility.firstName=false;
  const anonymous=Model.project(data);
  data.firstName='A different private first name';
  assert.equal(Model.publicationState({savedDraft:data,published:anonymous,savedAt}).canPublish,false);
  assert.equal(Model.samePublication(anonymous,{...anonymous,displayName:'Stale Private Name'}),true);
  const comparison=Model.publicationContent({...anonymous,displayName:'Stale Private Name'});
  assert.equal(comparison.firstName,undefined);assert.equal(comparison.lastName,undefined);
  assert.equal(comparison.displayName,'cammie');
  data.handle='new-cammie';
  assert.equal(Model.publicationState({savedDraft:data,published:anonymous,savedAt}).canPublish,true);
});

test('legacy published names compare equivalently while modern explicit name choices stay authoritative', () => {
  const data=draft(),modern=Model.project(data),legacy=Model.clone(modern);
  delete legacy.firstName;delete legacy.lastName;
  assert.equal(Model.samePublication(modern,legacy),true);
  const onlyFirst={...modern,firstName:'Cameron Morgan',lastName:''};
  assert.equal(Model.samePublication(onlyFirst,legacy),false,'The published structured name changes even when the formatted name stays the same.');
  const organization=Object.assign(Model.organizationEmpty(),{organizationName:'OpenProfile',handle:'openprofile-team',firstName:'Private',lastName:'Name'});
  const projected=Model.project(organization);
  assert.equal(projected.displayName,'OpenProfile');
  assert.equal(projected.firstName,undefined);assert.equal(projected.lastName,undefined);
});
