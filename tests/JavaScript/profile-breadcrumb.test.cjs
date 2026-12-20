'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const read = p => readFileSync(resolve(__dirname,'../..',p),'utf8');
const pages = ['career','projects','publications','services','team','wallet'];
const cardCss = "asset('assets/app.css')";
test('all public extension pages link their handle back to the canonical profile, not to the current extension',()=>{
  const header = read('templates/public/_profile_header.html.twig');
  assert.match(header, /{% if suffix %}<a class="card-identifier-link" href="{{ path\('public_profile', \{handle: profile.handle\}\) }}">\/{{ profile.handle }}<\/a>{{ suffix }}{% else %}\/{{ profile.handle }}{% endif %}/);
  assert.match(read('templates/public/base.html.twig'), /{{ profileHeader }}/);
  assert.match(read('src/Controller/PublicProfileController.php'), /renderView\('public\/_profile_header\.html\.twig'/);
  for(const page of pages) assert.ok(read(`templates/public/${page}.html.twig`).includes(`{% set pathSuffix = '/${page}' %}`),page);
  assert.match(read('templates/public/profile.html.twig'), /{% set pathSuffix = '' %}/);
});
test('workspace breadcrumbs preserve profile identity without linking to a draft',()=>{
  for(const page of pages){
    const kind = ['career','wallet'].includes(page)?page:'extension';
    const html = read(`templates/workspace/${page}.html.twig`);
    assert.match(html,new RegExp(`<a class="card-identifier-link" data-${kind}-handle href="/card">/[^/]+</a>/${page}</span>`));
    const js = read(`public/assets/${kind}-public.js`);
    assert.ok(js.includes(`set('[data-${kind}-handle]','/'+payload.handle);`),page);
    assert.ok(js.includes(`const profilePath=$('[data-${kind}-handle]');if(profilePath)profilePath.href=Profiles.decorateHref('/card',Profiles.ref);`),page);
    assert.doesNotMatch(js, /sessionStorage|[?&]source=|state\?\.draft/);
    assert.ok(html.includes("asset('assets/"+kind+"-public.js')"),page);
    assert.ok(html.includes(cardCss),page);
  }
});
test('organization headings use the same label spacing on the profile and extension pages',()=>{
  const css = read('public/assets/app.css');
  assert.match(css,/\.card-profile-type\s*\{[^}]*margin:\s*0 0 7px;/);
  assert.match(css,/\.card-role-company\s*\{[^}]*margin:\s*15px 0 0;/);
  assert.match(css,/\.card-organization-legal\s*\{[^}]*margin:\s*13px 0 0;/);
  assert.doesNotMatch(css,/\.extension-public-card\s+\.card-profile-type\s*\{[^}]*margin/);
});
test('the tab bar supplies one gap before the profile and each extension',()=>{
  const css = read('public/assets/app.css');
  assert.match(css,/\.profile-extension-tabs\s*\{[^}]*margin:\s*20px 0 23px;/);
  assert.doesNotMatch(css,/\.profile-extension-tabs--public\s*\{[^}]*margin(?:-bottom)?:/);
  assert.doesNotMatch(css,/\.extension-public-card\s+\.profile-extension-tabs\s*\{[^}]*margin/);
  assert.doesNotMatch(css,/\.(?:structured-public-section|wallet-public-content)\s*\{[^}]*padding(?:-top)?:\s*[1-9]/);
  for(const list of ['structured-public-list','wallet-public-list']){
    assert.ok(css.includes('.'+list+':first-child > :first-child'));
  }
  assert.match(css,/\.career-public-section:nth-child\(1 of :not\(\[hidden\]\)\)\s*\{\s*padding-top: 0;/);
  for(const page of ['card','profile-id']){
    assert.ok(read('templates/workspace/'+page+'.html.twig').includes(cardCss),page);
  }
});
test('breadcrumb links have no underline and retain theme colors and visible keyboard focus',()=>{
  const css = read('public/assets/app.css');
  assert.ok(read('templates/public/base.html.twig').includes(cardCss));
  assert.match(css,/\.card-identifier-link:hover\s*\{[^}]*color: var\(--ink\);/);
  assert.match(css,/\.card-identifier-link\s*\{[^}]*color: inherit;[^}]*text-decoration: none;/);
  assert.match(css,/\.card-identifier-link:focus-visible\s*\{[^}]*outline: 2px solid currentColor;/);
});
