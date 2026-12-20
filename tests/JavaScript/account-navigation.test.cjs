'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {test} = require('node:test');
const root = path.join(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const account = read('templates/account/settings.html.twig');

test('workspace static icon placeholders contain inline SVG geometry', () => {
  const templates = ['templates/account/settings.html.twig', ...fs.readdirSync(path.join(root, 'templates/workspace')).filter(name => name.endsWith('.twig')).map(name => 'templates/workspace/' + name)];
  for (const file of templates) {
    assert.doesNotMatch(read(file), /<span\b[^>]*data-icon="[^"]+"[^>]*>\s*<\/span>/, file);
  }
  const identity = read('templates/workspace/profile-id.html.twig');
  for (const [heading, icon] of [['publication-title', 'globe'], ['portability-move-title', 'arrow-right']]) {
    assert.match(identity, new RegExp('class="settings-icon" data-icon="' + icon + '"><svg[^>]*>[^]*?</svg></span><div><h2 id="' + heading + '"'));
  }
});
test('account-only page has no selected profile or profile mutation capabilities', () => {
  assert.match(account, /<body data-page="account">/);
  assert.match(account, /class="profile-switcher-item profile-switcher-account active"[^>]*aria-current="page"/);
  assert.doesNotMatch(account, /data-nav=|Nora Winter|nora-winter|id="sidebar-avatar"|id="sidebar-name"/);
  assert.match(account, /\{% if bootstrap.personal %\}[\s\S]*href="\/editor"[\s\S]*\{% else %\}[\s\S]*href="\/profile-new"/);
  const builder = read('src/Service/WorkspaceBootstrapBuilder.php');
  for (const name of ['current', 'api', 'csrf']) assert.match(builder, new RegExp("'" + name + "' => \\$current === null \\?"));
  assert.match(read('src/Controller/AccountController.php'), /\$bootstrap->build\(\$user, null\)/);
});
