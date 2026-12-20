'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const Model = require('../../public/assets/model.js');

function draft(type = 'person') {
  return Object.assign(Model.empty(type), {firstName:'Test',lastName:'Person',organizationName:'Test Company',handle:'test-profile',city:'Cologne',country:'Germany',region:'North Rhine-Westphalia'});
}

test('region is private by default and has independent strict visibility for people and organizations', () => {
  for (const type of ['person','organization']) {
    const data=draft(type);
    data.visibility.location=true;
    assert.deepEqual(Model.project(data).location,{city:'Cologne',country:'Germany'});
    data.visibility.location=false;data.visibility.region=true;
    const payload=Model.project(data);
    assert.deepEqual(payload.location,{region:'North Rhine-Westphalia'});
    assert.ok(Model.publicLabels(payload).includes('State / region'));
    for (const value of [false,'true',1]) {
      data.visibility.region=value;
      assert.equal(Model.project(data).location,undefined);
    }
  }
});

test('legacy drafts keep their address and region is bounded without becoming public', () => {
  const old=draft();delete old.region;delete old.visibility.region;
  const normalized=Model.normalize(old);
  assert.equal(normalized.region,'');assert.equal(normalized.visibility.region,false);
  const data=draft();data.region='x'.repeat(121);
  assert.equal(Model.validate(data).region,'Use 120 characters or fewer.');
  assert.equal(Model.normalize(data).region.length,120);
  assert.equal(Model.project(data).location,undefined);
});

test('short and full addresses preserve the requested city, region and country order', () => {
  assert.equal(Model.addressText({city:'Cologne',country:'Germany'}),'Cologne, Germany');
  assert.equal(Model.addressText({city:'Cologne',region:'North Rhine-Westphalia',country:'Germany'}),'Cologne, North Rhine-Westphalia, Germany');
  assert.equal(Model.addressText({region:'North Rhine-Westphalia'}),'North Rhine-Westphalia');
  assert.equal(Model.addressText({street:'Test Street 1',postalCode:'50667',city:'Cologne',region:'North Rhine-Westphalia',country:'Germany'}),'Test Street 1\n50667 Cologne\nNorth Rhine-Westphalia\nGermany');
});

test('all address exports include public region in the corresponding structured field', () => {
  const data=draft();
  Object.assign(data,{street:'Test Street 1',postalCode:'50667'});
  Object.assign(data.visibility,{location:true,region:true,street:true,postalCode:true});
  const payload=Model.project(data),jsonld=Model.jsonld(payload),card=Model.jscontact(payload);
  assert.equal(jsonld.address.addressRegion,data.region);
  assert.equal(jsonld.address.addressLocality,data.city);
  assert.equal(Model.vcard(payload).replace(/\r\n /g,'' ).includes('ADR:;;Test Street 1;Cologne;North Rhine-Westphalia;50667;Germany'),true);
  assert.deepEqual(card.addresses.address.components,[
    {kind:'locality',value:'Cologne'},
    {kind:'region',value:'North Rhine-Westphalia'},
    {kind:'postcode',value:'50667'},
    {kind:'country',value:'Germany'},
  ]);
  assert.equal(card.addresses.address.isOrdered,false);
  assert.equal(card.addresses.address.full,Model.addressText(payload.location));
  assert.ok(Model.markdown(payload).includes('North Rhine'));
  data.visibility.region=false;
  const privateExports=JSON.stringify(Model.formats(Model.project(data)));
  assert.equal(privateExports.includes(data.region),false);
});
