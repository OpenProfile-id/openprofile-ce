'use strict';

const assert = require('node:assert/strict');
const {readFileSync, readdirSync} = require('node:fs');
const {resolve, join} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');
const root = resolve(__dirname, '../..');
const configured = JSON.parse(readFileSync(join(root, 'config/reserved_handles.json'), 'utf8'));
const Model = require('../../public/assets/model.js');
const source = readFileSync(join(root, 'public/assets/model.js'), 'utf8');

function browser(names) {
  const context = vm.createContext({
    OpenProfileWallet: require('../../public/assets/wallet.js'),
    OpenProfilePGP: require('../../public/assets/pgp.js'),
    OpenProfileReservedHandles: names,
    URL, TextEncoder, Blob,
  });
  context.window = context;
  vm.runInContext(source, context);
  return context;
}

test('Node and browser validation consume the entire central editable configuration', () => {
  const client = browser(configured).OpenProfileModel;
  const normalized = [...new Set(configured.map(name => name.trim().toLowerCase()))];
  assert.deepEqual([...Model.RESERVED], normalized);
  assert.deepEqual([...client.RESERVED], normalized);
  for (const handle of normalized) {
    assert.notEqual(Model.validateHandle(handle), '', handle + ' is blocked in Node.');
    assert.equal(client.validateHandle(handle), Model.validateHandle(handle));
  }
  for (const handle of ['openprofile', 'team', 'contact', 'official', 'editor', 'career', 'wallet', 'formats', 'profile-new']) {
    assert.ok(Model.RESERVED.has(handle));
    assert.match(client.validateHandle(handle), /reserved/);
  }
  assert.equal(Model.validateHandle('cammie'), '');
  assert.equal(Model.validateHandle('admin-team'), '', 'Reservations match the entire name, not a prefix.');
});

test('normalization and the current-handle exception apply consistently without bypassing syntax', () => {
  const client = browser(configured).OpenProfileModel;
  for (const model of [Model, client]) {
    assert.match(model.validateHandle(' \tOfFiCiAl\r\n'), /reserved/);
    assert.equal(model.validateHandle(' Cammie '), '');
    assert.equal(model.validateHandle(' TEAM ', 'team'), '');
    assert.match(model.validateHandle('official', 'team'), /reserved/);
    assert.match(model.validateHandle('cv', 'cv'), /3–30/);
    assert.match(model.validateHandle('bad handle', 'bad handle'), /3–30/);
    assert.match(model.validateHandle('poo\u0000lie'), /3–30/);
    const data = {...model.empty(), handle: 'team'};
    assert.match(model.validate(data).handle, /reserved/);
    assert.equal(model.validate(data, 'team').handle, undefined);
    assert.equal(model.publicationState({savedDraft: data, savedAt: '2026-12-10', currentHandle: 'team'}).canPublish, true);
    assert.equal(model.publicationState({savedDraft: data, savedAt: '2026-12-10'}).reason, 'invalid');
  }
});

test('operator additions are consumed from the injected configuration without a JavaScript list update', () => {
  const client = browser([...configured, 'future-route', ' FUTURE-ROUTE ']).OpenProfileModel;
  assert.match(client.validateHandle('future-route'), /reserved/);
  assert.match(client.validateHandle(' FUTURE-ROUTE '), /reserved/);
  assert.equal([...client.RESERVED].filter(name => name === 'future-route').length, 1);
  assert.equal(client.validateHandle('future-route-person'), '');
});

test('missing or malformed browser policy cannot silently pass a username check', () => {
  for (const names of [undefined, null, [], {}, ['good', 42], ['good', 'bad/name'], ['\ufeffadmin']]) {
    const client = browser(names).OpenProfileModel;
    assert.ok(client.empty(), 'Read-only profile rendering remains available.');
    assert.match(client.validateHandle('cammie'), /Reload the page/);
    assert.match(client.validateHandle('team', 'team'), /Reload the page/);
    assert.match(client.validateHandle('invalid handle'), /3–30/);
  }
});

test('all pages using the model include the shared server policy before the deferred model script', () => {
  const files = [];
  function walk(directory) {
    for (const entry of readdirSync(directory, {withFileTypes: true})) {
      const path = join(directory, entry.name);
      if (entry.isDirectory()) walk(path);
      else if (entry.name.endsWith('.twig')) files.push(path);
    }
  }
  walk(join(root, 'templates'));
  let pages = 0;
  for (const path of files) {
    const html = readFileSync(path, 'utf8');
    const script = /<script\b[^>]*src="\{\{ asset\('assets\/model\.js'\) \}\}"[^>]*>/.exec(html);
    if (!script) continue;
    pages++;
    const includes = [...html.matchAll(/\{% include '_handle_policy\.html\.twig' %\}/g)];
    assert.equal(includes.length, 1, path);
    assert.ok(includes[0].index < script.index, path);
  }
  assert.ok(pages > 0);
  const include = readFileSync(join(root, 'templates/_handle_policy.html.twig'), 'utf8');
  assert.match(include, /nonce="\{\{ app\.request\.attributes\.get\('_csp_nonce'\) \}\}"/);
  assert.match(include, /openprofile_handle_policy\.reservedNames\|json_encode\|e\('js'\)/);
});
