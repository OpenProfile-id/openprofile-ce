'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {test} = require('node:test');
const read = file => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
const settings = read('templates/account/settings.html.twig');
const security = read('templates/security/two_factor.html.twig');
const css = read('public/assets/two-factor.css');

test('account MFA settings render an inline security icon without scripts', () => {
  const panel = settings.match(/<section aria-labelledby="settings-mfa-title"[\s\S]*?<\/section>/)?.[0];
  assert.ok(panel);
  assert.match(panel, /class="settings-icon" data-icon="shield"><svg[^>]*><path d="[^"]+"/);
  assert.doesNotMatch(panel, /Required for access to administration/);
  assert.match(panel, /class="settings-mfa-actions"><a class="button button-blue" href="\{\{ path\('app_two_factor_settings'\) \}\}"/);
  assert.match(css, /\.settings-mfa-actions\s*\{\s*margin-top:\s*16px;/);
});
test('MFA sign-out is a neutral styled POST button with CSRF protection', () => {
  const header = security.match(/<header\b[\s\S]*?<\/header>/)?.[0];
  assert.ok(header);
  assert.match(header, /<form action="\{\{ path\('app_logout'\) \}\}" method="post">/);
  assert.match(header, /name="_csrf_token" value="\{\{ csrf_token\('logout'\) \}\}"/);
  assert.match(header, /<button class="site-nav-link text-link account-signout" type="submit">Sign out/);
  assert.match(read('public/assets/app.css'), /\.account-signout\s*\{[^}]*appearance:none;[^}]*background:transparent/);
  for (const template of [settings, security]) assert.match(template, /asset\('assets\/two-factor\.css'\)/);
});
