'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');

const base = 'https://openprofile.test';
const organizations = [
  {id:'org_first', profileId:'org_first', name:'First organization'},
  {id:'org_second', profileId:'org_second', name:'Second organization'},
];
const source = readFileSync(resolve(__dirname, '../../public/assets/profiles.js'), 'utf8');

function profiles(path, currentRef = 'org_first') {
  const window = {__OPENPROFILE_BOOTSTRAP__:{serverBacked:true, currentRef, personal:{profileId:'per_personal'}}};
  vm.runInNewContext(source, {
    window, location:new URL(path, base), URL, URLSearchParams,
    localStorage:{getItem:key=>key==='openprofile.account.organizations.v2'?JSON.stringify(organizations):null},
    sessionStorage:{removeItem(){}},
    document:{dispatchEvent(){}},
  });
  return window.OpenProfileProfiles;
}

test('profile switching retains the editor section/hash and selects the requested profile', () => {
  const p = profiles('/editor?profile=org_first&section=contact#phone');
  assert.equal(p.current().profileId, 'org_first');
  assert.equal(p.switcherPath(), '/editor?profile=org_first&section=contact#phone');
  assert.equal(p.profileURL(p.switcherPath(), 'personal'), '/editor?section=contact#phone');
  assert.equal(p.profileURL(p.switcherPath(), 'org_second'), '/editor?profile=org_second&section=contact#phone');
  assert.equal(p.profileURL(), '/editor?profile=org_first');
});

test('switching profiles keeps Extensions without forcing the previous profile’s subtab', () => {
  const path = '/editor?profile=org_first&section=extensions&extension=projects';
  const p = profiles(path);
  assert.equal(p.profileURL(p.switcherPath(), 'org_second'), '/editor?profile=org_second&section=extensions');
  assert.equal(p.profileURL(p.switcherPath(), 'personal'), '/editor?section=extensions');
  assert.equal(p.decorateHref(path), path);
});

test('formats keep source, format and hash through canonical and legacy URLs', () => {
  const p = profiles('/formats?format=jscontact&source=published&profile=org_first#format-code');
  const expected = '/formats?format=jscontact&source=published&profile=org_second#format-code';
  assert.equal(p.profileURL(p.switcherPath(), 'org_second'), expected);
  assert.equal(p.decorateHref('formats.html?format=jscontact&source=published#format-code', 'org_second'), expected);
  const legacy = profiles('/verification.html?profile=org_first#pgp');
  assert.equal(legacy.profileURL(legacy.switcherPath(), 'personal'), '/verification#pgp');
});

test('workspace and preview links are clean while site, public-profile and external links remain exact', () => {
  const p = profiles('/editor');
  const pages = ['editor','formats','verification','profile-id','settings','card','imprint','career','wallet','projects','publications'];
  for (const page of pages) {
    const expected = '/' + page + '?profile=org_second#section';
    assert.equal(p.decorateHref('/' + page + '?source=draft#section', 'org_second'), expected);
    assert.equal(p.decorateHref(page + '.html?source=draft#section', 'org_second'), expected);
  }
  for (const href of [
    '/site/imprint', '/site/about', '/site/privacy',
    '/cammie', '/cammie/career', '/cammie/imprint', '/cammie.vcf',
    '/account', '/organization-new', '#local-section',
    'https://other.example/editor.html?source=draft',
    'https://www.rfc-editor.org/rfc/rfc9982.html',
  ]) {
    assert.equal(p.decorateHref(href, 'org_second'), href);
  }
});

test('server-authorized profile context wins over a stale URL alias and auxiliary pages fall back to editor', () => {
  const p = profiles('/settings?profile=123&section=profile', 'org_second');
  assert.equal(p.ref, 'org_second');
  assert.equal(p.decorateHref('/card?source=draft'), '/card?profile=org_second');
  assert.equal(profiles('/card?source=draft&profile=org_first').switcherPath(), '/editor');
  const personal = profiles('/editor?profile=org_first', 'personal');
  assert.equal(personal.ref, 'personal');
  assert.equal(personal.decorateHref('/settings?profile=org_first&section=profile'), '/settings?section=profile');
});

test('Team preview links preserve the authorized organization without changing public team addresses', () => {
  const p = profiles('/app/team?profile=org_first&source=draft');
  assert.equal(p.decorateHref('/app/team?source=published#member', 'org_second'), '/app/team?source=published&profile=org_second#member');
  assert.equal(p.decorateHref('/app/team?profile=org_first&source=draft', 'personal'), '/app/team');
  assert.equal(p.switcherPath(), '/editor');
  for (const href of ['/team', '/team/career', '/example/team', 'https://other.example/app/team?source=draft']) {
    assert.equal(p.decorateHref(href, 'org_second'), href);
  }
});

 test('Sharing retains tab, theme, source and the selected organization', () => {
  const p = profiles('/app/sharing?tab=card&theme=dark&profile=org_first&source=published');
  assert.equal(p.switcherPath(), '/app/sharing?tab=card&theme=dark&profile=org_first&source=published');
  assert.equal(p.decorateHref(p.switcherPath(), 'org_second'), '/app/sharing?tab=card&theme=dark&profile=org_second&source=published');
  assert.equal(p.decorateHref('/app/sharing?tab=signature', 'personal'), '/app/sharing?tab=signature');
  assert.equal(p.decorateHref('/id/org_first/embed?theme=dark', 'org_second'), '/id/org_first/embed?theme=dark');
  assert.equal(p.decorateHref('/sharing', 'org_second'), '/sharing');
});

test('Services preview preserves selected profile without taking over a public handle',()=>{
  const p=profiles('/app/services?source=draft&profile=org_first');
  assert.equal(p.decorateHref('/app/services?source=draft','org_second'),'/app/services?profile=org_second');
  assert.equal(p.decorateHref('/services','org_second'),'/services');
  assert.equal(p.decorateHref('/demo/services','org_second'),'/demo/services');
});
