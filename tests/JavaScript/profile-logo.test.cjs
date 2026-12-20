'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const vm = require('node:vm');
const M = require('../../public/assets/model.js');
const read = name => readFileSync(resolve(__dirname, '../../public/assets/' + name), 'utf8');
const orgPhoto = 'https://profiles.example/media/profiles/org_logo/' + 'a'.repeat(64) + '.png';
const personPhoto = 'https://profiles.example/media/profiles/per_logo/' + 'b'.repeat(64) + '.jpg';

class Element {
  constructor(tag = 'div') {
    this.tagName = tag.toUpperCase(); this.attributes = {}; this.dataset = {}; this.children = []; this.listeners = {}; this.className = ''; this.style = {}; this._text = '';
    this.classList = {
      contains: name => this.className.split(' ').includes(name),
      add: name => { this.className = [...new Set([...this.className.split(' '), name])].filter(Boolean).join(' '); },
      remove: name => { this.className = this.className.split(' ').filter(x => x !== name).join(' '); },
      toggle: (name, value) => value ? this.classList.add(name) : this.classList.remove(name),
    };
  }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  getAttribute(name) { return this.attributes[name] ?? null; }
  hasAttribute(name) { return this.getAttribute(name) !== null; }
  removeAttribute(name) { delete this.attributes[name]; }
  set textContent(value) { this.children = []; this._text = String(value); }
  get textContent() { return this._text + this.children.map(node => node.textContent).join(''); }
  append(...nodes) { for (const node of nodes) { node.parent = this; this.children.push(node); } }
  replaceChildren(...nodes) { this.children = []; this._text = ''; this.append(...nodes); }
  addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
  dispatchEvent(event) { for (const fn of this.listeners[event.type] || []) fn(event); }
  matches(selector) {
    if (selector.startsWith('#')) return this.getAttribute('id') === selector.slice(1);
    if (selector.startsWith('.')) return this.classList.contains(selector.slice(1));
    const attr = /^\[([^=\]]+)(?:="([^"]+)")?\]$/.exec(selector);
    if (attr) return attr[2] ? this.getAttribute(attr[1]) === attr[2] : this.hasAttribute(attr[1]);
    return this.tagName === selector.toUpperCase();
  }
  querySelectorAll(selector) { return this.children.flatMap(node => [...(node.matches(selector) ? [node] : []), ...node.querySelectorAll(selector)]); }
  querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
  closest(selector) { return this.matches(selector) ? this : this.parent?.closest(selector) || null; }
}

function switcher(accountMode = false) {
  const document = new Element('document'); document.createElement = tag => new Element(tag);
  document.body = {dataset: {page: accountMode ? 'account' : 'editor'}};
  const node = (tag, attribute, value = '') => { const el = new Element(tag); el.setAttribute(attribute, value); return el; };
  const wrapper = node('div', 'data-profile-switcher'), trigger = node('button', 'data-profile-switcher-trigger'), menu = node('div', 'data-profile-switcher-menu');
  const current = node('span', 'id', 'sidebar-avatar'), personal = node('span', 'data-switcher-personal-avatar'), list = node('div', 'data-organization-list');
  current.style.backgroundImage = 'url(stale-background)'; current.textContent = 'ES';
  const personalItem = new Element('a'); personalItem.className = 'profile-switcher-personal';
  const check = new Element('span'); check.className = 'profile-switcher-check';
  personalItem.append(personal, check); trigger.append(current); menu.append(personalItem, list); wrapper.append(trigger, menu); document.append(wrapper);
  const org = {id: 'org_logo', name: 'Example Studio'};
  const records = {
    personal: {draft: {firstName: 'Nora', lastName: 'Winter', photo: personPhoto}},
    org_logo: {draft: {organizationName: org.name, photo: orgPhoto}},
  };
  const window = {
    OpenProfileModel: M,
    OpenProfileWorkspaceStorage: {getItem: key => JSON.stringify(records[key])},
    OpenProfileProfiles: {ref: org.id, type: 'organization', storageKey: ref => ref, findOrganization: () => org, readOrganizations: () => [org], switcherPath: () => '/editor', profileURL: (path, ref) => path + '?profile=' + ref, decorateHref: value => value},
    addEventListener() {},
  };
  vm.runInNewContext(read('profile-switcher.js'), {window, document, setTimeout, clearTimeout});
  const update = detail => document.dispatchEvent({type: 'openprofile:name-change', detail});
  return {current, personal, personalItem, check, list, update};
}

test('editor and card reuse the same image until its photo or visibility changes', () => {
  const document = {createElement: tag => new Element(tag)};
  const render = read('app.js').split('  function avatar(')[1].split('  function bindExportLinks(')[0];
  for (const [type, photo, property] of [['person', personPhoto, 'image'], ['organization', orgPhoto, 'logo']]) {
    const avatar = vm.runInNewContext('(function avatar(' + render + ')', {document, M, PROFILE_TYPE:type});
    const editor = new Element('span'), card = new Element('div');
    card.setAttribute('data-profile-card', '');
    avatar(editor, 'Alex Example', photo);
    avatar(card, 'Alex Example', photo, property);
    const original = editor.querySelector('img'), preview = card.querySelector('img');
    assert.equal(preview.getAttribute('itemprop'), property);
    assert.equal(original.getAttribute('itemprop'), null);
    for (const name of ['Alex Example', 'Alex Edited', 'Alex Edited']) {
      avatar(editor, name, photo);
      avatar(card, name, photo, property);
      assert.equal(editor.querySelector('img'), original);
      assert.equal(card.querySelector('img'), preview);
    }
    avatar(card, 'New Name', '', property);
    assert.equal(card.querySelector('img'), null);
    assert.equal(card.textContent, 'NN');
    assert.equal(editor.querySelector('img'), original);
    const replacement = photo.replace(/[ab]{64}/, 'c'.repeat(64));
    for (const target of [editor, card]) {
      avatar(target, 'New Name', replacement, property);
      assert.equal(target.querySelector('img').src, replacement);
      avatar(target, 'New Name', 'https://other.example/photo.png', property);
      assert.equal(target.querySelector('img'), null);
    }
  }
});

test('edits keep switcher images in place even when the organization name changes', () => {
  const view = switcher();
  const current = view.current.querySelector('img'), menu = view.list.querySelector('img'), personal = view.personal.querySelector('img');
  for (const displayName of ['Original', 'Changed', 'Changed']) {
    view.update({profileRef:'org_logo', displayName, photo:orgPhoto});
    assert.equal(view.current.querySelector('img'), current);
    assert.equal(view.list.querySelector('img'), menu);
    assert.equal(view.list.querySelector('strong').textContent, displayName);
    assert.equal(view.personal.querySelector('img'), personal);
  }
});

test('switcher logos use a single image without initials or stale backgrounds and revert cleanly on removal', () => {
  const view = switcher();
  for (const avatar of [view.current, view.list.querySelector('.avatar')]) {
    assert.equal(avatar.textContent, '');
    assert.equal(avatar.children.length, 1);
    assert.equal(avatar.querySelector('img').src, orgPhoto);
    assert.equal(avatar.style.backgroundImage, '');
    assert.equal(avatar.classList.contains('organization-avatar'), true);
  }
  assert.equal(view.personal.querySelector('img').src, personPhoto);
  assert.equal(view.personal.classList.contains('organization-avatar'), false);
  view.update({profileRef: 'different-profile', displayName: 'Unrelated', photo: ''});
  assert.equal(view.current.querySelector('img').src, orgPhoto, 'A different profile cannot replace the active logo.');
  view.update({profileRef: 'org_logo', displayName: 'Example Studio', photo: ''});
  for (const avatar of [view.current, view.list.querySelector('.avatar')]) {
    assert.equal(avatar.textContent, 'ES');
    assert.equal(avatar.querySelector('img'), null);
    assert.equal(avatar.classList.contains('has-photo'), false);
    assert.equal(avatar.style.backgroundImage, '');
  }
  view.update({profileRef: 'org_logo', displayName: 'Example Studio', photo: 'https://foreign.example/logo.png'});
  assert.equal(view.current.querySelector('img'), null, 'Unaccepted image URLs remain initials.');
});

test('account settings leave every profile unselected and still offer the correct editor destinations', () => {
  const view = switcher(true);
  assert.equal(view.current.textContent, 'ES', 'Account context does not replace the trigger icon with a profile avatar.');
  assert.equal(view.personalItem.classList.contains('active'), false);
  assert.equal(view.personalItem.hasAttribute('aria-current'), false);
  assert.equal(view.check.hidden, true);
  assert.equal(view.personalItem.href, '/editor?profile=personal');
  const organization = view.list.querySelector('a');
  assert.equal(organization.classList.contains('active'), false);
  assert.equal(organization.hasAttribute('aria-current'), false);
  assert.equal(organization.href, '/editor?profile=org_logo');
  assert.equal(view.personal.querySelector('img').src, personPhoto);
  view.update({profileRef: 'org_logo', displayName: 'Renamed', photo: ''});
  assert.equal(view.current.textContent, 'ES');
  assert.equal(view.list.querySelector('a').classList.contains('active'), false);
});

async function upload({type = 'organization', width = 300, height = 150, mime = 'image/png', duringDecode} = {}) {
  const actual = read('app.js').split('  async function uploadPhoto(file) {')[1].split('  function openNav()')[0];
  const uploaded = [], messages = [], revoked = [], original = {type: mime, size: 1024};
  const context = {
    PROFILE_TYPE: type, photoUploadSequence: 0, workingDraft: {photo: 'previous-logo'}, M,
    $: () => ({value: 'file'}), toast: message => messages.push(message), ensureLiveProfile: () => true,
    URL: {createObjectURL: () => 'blob:logo', revokeObjectURL: url => revoked.push(url)},
    window: {OpenProfileServer: {uploadPhoto: async file => { uploaded.push(file); return orgPhoto; }}},
    rememberWorking() {}, updateVisibility() {}, updateUI() {},
  };
  context.Image = class { constructor() { this.naturalWidth = width; this.naturalHeight = height; } async decode() { if (duringDecode) duringDecode(context); } };
  vm.createContext(context);
  vm.runInContext('async function uploadPhoto(file) {' + actual, context);
  await context.uploadPhoto(original);
  return {context, uploaded, messages, revoked, original};
}

test('new profile photos and organisation logos require square dimensions while accepted files retain their original bytes', async () => {
  for (const mime of ['image/png', 'image/jpeg', 'image/webp']) {
    for (const type of ['organization', 'person']) {
      const rectangle = await upload({mime, type});
      assert.equal(rectangle.uploaded.length, 0);
      assert.equal(rectangle.context.workingDraft.photo, 'previous-logo');
      assert.match(rectangle.messages.at(-1), type === 'organization' ? /square logo \(1:1\)/ : /square profile photo \(1:1\)/);
      assert.deepEqual(rectangle.revoked, ['blob:logo']);
    }
    for (const dimensions of [{width: 200, height: 200}, {type: 'person', width: 200, height: 200}]) {
      const accepted = await upload({...dimensions, mime});
      assert.equal(accepted.uploaded[0], accepted.original, 'The same File is sent without cropping or conversion.');
      assert.equal(accepted.context.workingDraft.photo, orgPhoto);
      assert.deepEqual(accepted.revoked, ['blob:logo']);
    }
  }
  const stale = await upload({width: 200, height: 200, duringDecode: context => ++context.photoUploadSequence});
  assert.equal(stale.uploaded.length, 0);
  assert.equal(stale.context.workingDraft.photo, 'previous-logo');
  assert.deepEqual(stale.revoked, ['blob:logo']);
});
