'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const Model = require('../../public/assets/model.js');

function draft(type = 'person') {
  return Object.assign(Model.empty(type), {
    firstName:'Example', lastName:'Person', organizationName:'Example Studio', handle:'example-profile',
  });
}

function email(address, isPublic = true, label = 'Work', id = 'email-primary') {
  return {id, label, address, public:isPublic};
}

test('legacy Home email labels become Private while Home phone labels remain unchanged', () => {
  const data=draft();
  data.emails=[email('private@example.org',true,'Home')];
  data.phones=[{id:'home-phone',label:'Home',number:'+49 221 12345',public:true}];
  const normalized=Model.normalize(data),payload=Model.project(data);
  assert.deepEqual(Model.EMAIL_LABELS,['Work','Private','Other']);
  assert.equal(normalized.emails[0].label,'Private');
  assert.equal(normalized.phones[0].label,'Home');
  assert.equal(Model.publicEmails({emails:[{id:'old',address:'old@example.org',label:'Home'}]})[0].label,'Private');
  assert.equal(payload.emails[0].label,'Private');
  assert.equal(payload.phones[0].label,'Home');
  assert.deepEqual(Model.jscontact(payload).emails['email-primary'].contexts,{private:true});
  assert.match(Model.vcard(payload),/EMAIL;TYPE=home:private@example\.org/);
  assert.match(Model.vcard(payload),/TEL;VALUE=text;TYPE=home:/);
});

test('legacy single email migrates without changing its privacy and survives a save/reload round trip', () => {
  for (const isPublic of [false, true]) {
    const old = draft(); delete old.emails;
    old.email = ' Legacy@Example.org '; old.visibility.email = isPublic;
    const normalized = Model.normalize(old);
    assert.deepEqual(normalized.emails, [email('Legacy@Example.org', isPublic)]);
    assert.equal(normalized.email, 'Legacy@Example.org');
    assert.equal(normalized.visibility.email, isPublic);
    const reloaded = Model.normalize(JSON.parse(JSON.stringify(normalized)));
    assert.deepEqual(reloaded, normalized);
    const payload = Model.project(reloaded);
    assert.equal(payload.email, isPublic ? 'legacy@example.org' : undefined);
    assert.equal(payload.emails?.length, isPublic ? 1 : undefined);
  }
});

test('person and organization publish only explicitly public email rows, independently of the legacy alias', () => {
  for (const type of ['person', 'organization']) {
    const data = draft(type);
    data.email = 'stale-alias@example.org'; data.visibility.email = true;
    data.emails = [
      email('private@example.org', false),
      email(' WORK@example.org ', true, 'Work', 'work'),
      email('home@example.org', true, 'Home', 'home'),
      email('string-flag@example.org', 'true', 'Other', 'string-flag'),
      email('integer-flag@example.org', 1, 'Other', 'integer-flag'),
    ];
    const payload = Model.project(data);
    assert.deepEqual(payload.emails, [
      {id:'work', label:'Work', address:'work@example.org'},
      {id:'home', label:'Private', address:'home@example.org'},
    ]);
    assert.equal(payload.email, 'work@example.org');
    assert.deepEqual(Model.publicLabels(payload).filter(label => label.endsWith(' email')), ['Work email', 'Private email']);
    const exports = JSON.stringify(Model.formats(payload));
    for (const hidden of ['private@example.org','stale-alias@example.org','string-flag@example.org','integer-flag@example.org']) {
      assert.equal(exports.includes(hidden), false, hidden);
    }
    assert.equal(JSON.stringify(payload).includes('"public"'), false);
  }
});

test('empty, malformed and all-private email lists never resurrect a legacy email', () => {
  for (const emails of [[], null, {}, 'invalid', [email('private@example.org', false)]]) {
    const data = Object.assign(draft(), {email:'stale@example.org', emails});
    data.visibility.email = true;
    const payload = Model.project(data);
    assert.equal(payload.email, undefined);
    assert.equal(payload.emails, undefined);
    assert.deepEqual(Model.publicEmails({email:'stale@example.org', emails}), []);
    if (!Array.isArray(emails) || emails.length === 0) {
      const normalized = Model.normalize(data);
      assert.deepEqual(normalized.emails, []);
      assert.equal(normalized.email, '');
      assert.equal(normalized.visibility.email, false);
    }
  }
});

test('removing the first email updates compatibility aliases and removing every row stays empty after reload', () => {
  let data = Object.assign(draft(), {emails:[email('first@example.org'), email('second@example.org', false, 'Home', 'second')]});
  data = Model.normalize(data);
  data.emails.shift(); data = Model.normalize(data);
  assert.equal(data.email, 'second@example.org');
  assert.equal(data.visibility.email, false);
  assert.equal(Model.project(data).email, undefined);
  data.emails.splice(0); data = Model.normalize(JSON.parse(JSON.stringify(data)));
  assert.deepEqual(data.emails, []);
  assert.equal(data.email, '');
  assert.equal(Model.project(data).email, undefined);
});

test('normalization bounds email rows and addresses and keeps safe unique IDs', () => {
  const data = draft();
  data.emails = Array.from({length:7}, (_, i) => email('person'+i+'@example.org', true, i === 1 ? 'Unexpected' : 'Work', 'same'));
  data.emails[0].address = 'x'.repeat(300);
  data.emails[2].id = '__proto__';
  const normalized = Model.normalize(data);
  assert.equal(normalized.emails.length, Model.MAX_EMAILS);
  assert.equal(normalized.emails[0].address.length, 254);
  assert.equal(normalized.emails[1].label, 'Other');
  assert.equal(new Set(normalized.emails.map(entry => entry.id)).size, Model.MAX_EMAILS);
  assert.equal(normalized.emails.some(entry => ['__proto__','constructor','prototype'].includes(entry.id)), false);
  assert.ok(Object.hasOwn(Model.validate(normalized), 'email0'));
});

test('validation points at individual rows and preview omits invalid addresses and duplicate public entries', () => {
  const data = draft();
  data.emails = [
    email('bad@@example.org'), email('', true, 'Home', 'empty'),
    email(' Person@Example.org ', true, 'Work', 'first'),
    email('person@example.org', true, 'Home', 'duplicate'),
    email('other@example.org', true, 'Other', 'other'),
  ];
  const errors = Model.validate(data);
  assert.deepEqual(Object.keys(errors), ['email0','email1']);
  const payload = Model.project(data);
  assert.deepEqual(payload.emails.map(entry => entry.address), ['person@example.org','other@example.org']);
  assert.deepEqual(payload.emails.map(entry => entry.id), ['first','other']);
  assert.equal(payload.email, 'person@example.org');
});

test('all public export formats contain every email with its label/context and no duplicate alias', async () => {
  const data = draft();
  data.emails = [email('work@example.org'), email('home@example.org', true, 'Home', 'home'), email('other@example.org', true, 'Other', 'other')];
  const payload = Model.project(data);
  assert.deepEqual(Model.jsonld(payload).email, ['work@example.org','home@example.org','other@example.org']);
  const card = Model.jscontact(payload);
  assert.deepEqual(Object.values(card.emails).map(entry => entry.address), ['work@example.org','home@example.org','other@example.org']);
  assert.deepEqual(card.emails['email-primary'].contexts, {work:true});
  assert.deepEqual(card.emails.home.contexts, {private:true});
  assert.equal(card.emails.other.contexts, undefined);
  const vcard = Model.vcard(payload).replace(/\r\n /g, '');
  assert.equal(vcard.match(/^EMAIL/gm).length, 3);
  assert.match(vcard, /EMAIL;TYPE=work:work@example\.org/);
  assert.match(vcard, /EMAIL;TYPE=home:home@example\.org/);
  assert.match(vcard, /EMAIL:other@example\.org/);
  const markdown = Model.markdown(payload);
  assert.match(markdown, /Email \(Work\): work@example\\\.org/);
  assert.match(markdown, /Email \(Private\): home@example\\\.org/);
  for (const format of ['json','jsonld','md','vcf','jscontact']) {
    const download = await Model.downloadFormat(payload, format);
    for (const address of ['work','home','other']) assert.ok(download.value.includes(address+'@example'), format+' '+address);
  }
});

test('old public snapshots still render/export without any current private draft data', () => {
  const old = {schemaVersion:'0.8',profileType:'person',id:'per_old',handle:'old-profile',url:'https://profiles.example/old-profile',displayName:'Old Profile',email:'legacy@example.org'};
  assert.deepEqual(Model.publicEmails(old), [{id:'email-primary', label:'Work', address:'legacy@example.org'}]);
  assert.equal(Model.jsonld(old).email, 'legacy@example.org');
  assert.equal(Model.jscontact(old).emails['email-primary'].address, 'legacy@example.org');
  assert.match(Model.vcard(old), /EMAIL;TYPE=work:legacy@example\.org/);
  assert.deepEqual(Model.publicLabels(old), ['Name & profile address','Work email']);
  const poisoned = {...old, emails:[email('hidden@example.org', false), email('shown@example.org', true, 'Other', 'shown')]};
  assert.deepEqual(Model.publicEmails(poisoned).map(entry => entry.address), ['shown@example.org']);
});

test('valid legacy quoted/literal recipients survive and mailto punctuation cannot become headers or fragments', () => {
  for (const address of [
    '"quoted\\ local"@example.org', '"user@host"@example.org',
    'user?subject=unexpected@example.org', 'user#tag@example.org', 'user%name@example.org',
    'user@[127.0.0.1]', 'user@[IPv6:2001:db8::1]',
  ]) {
    const old = {email:address};
    const emails = Model.publicEmails(old);
    assert.equal(emails.length, 1, address);
    assert.equal(emails[0].address, address.toLowerCase());
    const url = new URL(Model.emailURL(emails[0].address));
    assert.equal(url.protocol, 'mailto:');
    assert.equal(url.search, '', address);
    assert.equal(url.hash, '', address);
    assert.equal(decodeURIComponent(url.pathname), address.toLowerCase());
    const data = Object.assign(draft(), {emails:[email(address)]});
    assert.deepEqual(Model.validate(data), {}, address);
    assert.equal(Model.project(data).email, address.toLowerCase());
  }
  const invalidQuoted = '"quoted local"@example.org';
  assert.deepEqual(Model.publicEmails({email:invalidQuoted}), []);
  assert.equal(Model.validate(Object.assign(draft(), {emails:[email(invalidQuoted)]})).email0, 'Please enter a valid email address.');
});
