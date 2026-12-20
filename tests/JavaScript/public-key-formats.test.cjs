'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const Model = require('../../public/assets/model.js');
const PGP = require('../../public/assets/pgp.js');

const retiredKeys = ['verification','worldId','world_id','verified','verifiedHuman'];
function draft() { return Object.assign(Model.empty(), {handle:'public-key-owner',firstName:'Key',lastName:'Owner'}); }

test('legacy verification claims are excluded from every exported format without changing the saved snapshot', () => {
  const payload=Model.project(draft());
  for(const key of retiredKeys)payload[key]={marker:'RETIRED_VERIFICATION_CANARY',worldId:{verified:true}};
  const original=JSON.stringify(payload);
  Object.freeze(payload);
  const formats=Model.formats(payload),json=JSON.parse(formats.json);
  for(const key of retiredKeys)assert.equal(Object.hasOwn(json,key),false);
  for(const value of Object.values(formats))assert.equal(value.includes('RETIRED_VERIFICATION_CANARY'),false);
  assert.equal(json.displayName,'Key Owner');
  assert.equal(JSON.stringify(payload),original);
  const input={...draft(),...Object.fromEntries(retiredKeys.map(key=>[key,{marker:'RETIRED_VERIFICATION_CANARY'}]))};
  assert.equal(JSON.stringify(Model.project(input)).includes('RETIRED_VERIFICATION_CANARY'),false);
});

test('public PGP key inspection and export remain independent of retired verification metadata', async () => {
  // A synthetic structurally complete public certificate. The importer does
  // not validate signatures or ownership; this test exercises that same scope.
  const primary=Buffer.from([4,0,0,0,1,1,0,8,0x83,0,2,3]);
  const identity=Buffer.from('Key Owner <key@example.org>');
  const packets=Buffer.concat([Buffer.from([0xc6,primary.length]),primary,Buffer.from([0xcd,identity.length]),identity,Buffer.from([0xc2,1,4])]);
  const armor='-----BEGIN PGP PUBLIC KEY BLOCK-----\n\n'+packets.toString('base64')+'\n-----END PGP PUBLIC KEY BLOCK-----\n';
  const key=await PGP.inspect(armor);
  assert.match(key.fingerprint,/^[A-F0-9]{40}$/);
  assert.equal(key.public,false);
  const data=draft();data.pgp={...key,public:true};
  const payload=Model.project(data);
  payload.verification={worldId:{marker:'RETIRED_VERIFICATION_CANARY'}};
  const formats=Model.formats(payload),json=JSON.parse(formats.json),jsonld=JSON.parse(formats.jsonld),card=JSON.parse(formats.jscontact);
  assert.equal(json.pgp.fingerprint,key.fingerprint);
  assert.equal(jsonld['op:pgpPublicKey']['op:fingerprint'],key.fingerprint);
  assert.ok(formats.md.includes(key.armored.trim()));
  assert.ok(formats.vcf.replace(/\r\n /g,'').includes('KEY;MEDIATYPE=application/pgp-keys:'));
  assert.equal(card.cryptoKeys.pgp.mediaType,PGP.MIME);
  for(const value of Object.values(formats))assert.equal(value.includes('RETIRED_VERIFICATION_CANARY'),false);
  data.pgp.public=false;
  assert.equal(Model.project(data).pgp,undefined);
});
