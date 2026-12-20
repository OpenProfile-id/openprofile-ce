'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const vm = require('node:vm');
const script = readFileSync(resolve(__dirname, '../../public/assets/card-actions.js'), 'utf8');
const templates = ['public/profile', 'workspace/card'].map(name => ({
  name,
  source: readFileSync(resolve(__dirname, '../../templates/' + name + '.html.twig'), 'utf8'),
}));

// Exercise the real card markup and controller, including bubbling to the
// existing download handlers. No browser package is needed for these events.
class Element {
  constructor(tag, document) {
    this.tagName = tag.toUpperCase(); this.ownerDocument = document;
    this.attributes = {}; this.children = []; this.listeners = {};
    this.classList = {
      contains: name => (this.getAttribute('class') || '').split(/\s+/).includes(name),
      add: name => this.setAttribute('class', [this.getAttribute('class'), name].filter(Boolean).join(' ')),
    };
  }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  getAttribute(name) { return this.attributes[name] ?? null; }
  get id() { return this.getAttribute('id') || ''; }
  get hidden() { return Object.hasOwn(this.attributes, 'hidden'); }
  set hidden(value) { if (value) this.setAttribute('hidden', ''); else delete this.attributes.hidden; }
  append(node) { node.parentElement = this; this.children.push(node); }
  contains(node) { return !!node && (node === this || this.children.some(child => child.contains(node))); }
  matches(selector) {
    if (selector.startsWith('.')) return this.classList.contains(selector.slice(1));
    const attribute = /^\[([^\]]+)\]$/.exec(selector);
    if (attribute) return this.getAttribute(attribute[1]) !== null;
    return this.tagName === selector.toUpperCase();
  }
  querySelectorAll(selector) { return this.children.flatMap(child => [...(child.matches(selector) ? [child] : []), ...child.querySelectorAll(selector)]); }
  querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
  closest(selector) { return this.matches(selector) ? this : this.parentElement?.closest(selector) || null; }
  addEventListener(type, handler) { (this.listeners[type] ??= []).push(handler); }
  dispatch(event) { for (const handler of this.listeners[event.type] || []) handler(event); this.parentElement?.dispatch(event); }
  focus() { this.ownerDocument.activeElement = this; }
}

function parse(parent, html) {
  const stack = [parent];
  for (const match of html.matchAll(/<\/?([a-z0-9-]+)([^>]*?)>/gi)) {
    if (match[0].startsWith('</')) { stack.pop(); continue; }
    const node = new Element(match[1], parent.ownerDocument);
    for (const attr of match[2].matchAll(/([^\s=]+)(?:="([^"]*)"|'([^']*)'|=([^\s]+))?/g)) {
      node.setAttribute(attr[1], attr[2] ?? attr[3] ?? attr[4] ?? '');
    }
    stack.at(-1).append(node);
    stack.push(node);
  }
}

function card(template, {mobile = true, run = true, matchMedia = true, legacy = false} = {}) {
  const document = new Element('document', null); document.ownerDocument = document;
  document.activeElement = null;
  const html = template.source.match(/<nav\b[^>]*data-card-actions[^>]*>[\s\S]*?<\/nav>/);
  assert.ok(html, template.name + ' has the actual format actions');
  parse(document, html[0]);
  const nav = document.querySelector('[data-card-actions]');
  const toggle = nav.querySelector('[data-card-formats-toggle]');
  const panel = nav.querySelector('[data-card-formats-panel]');
  const save = nav.querySelector('.card-save');
  const outside = new Element('button', document); document.append(outside);
  const mediaHandlers = [];
  const media = {matches: mobile};
  if (legacy) media.addListener = handler => mediaHandlers.push(handler);
  else media.addEventListener = (name, handler) => { assert.equal(name, 'change'); mediaHandlers.push(handler); };
  const window = {};
  if (matchMedia) window.matchMedia = query => { assert.equal(query, '(max-width: 740px)'); return media; };
  const context = vm.createContext({window, document});
  const start = () => vm.runInContext(script, context);
  if (run) start();
  function event(type, target, key) {
    const result = {type, target, key, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }};
    target.dispatch(result); return result;
  }
  return {
    document, nav, toggle, panel, save, outside, start,
    links: panel.querySelectorAll('a'),
    click: target => event('click', target),
    escape: target => event('keydown', target, 'Escape'),
    resize(matches) { media.matches = matches; for (const handler of mediaHandlers) handler({matches}); },
  };
}

test('both real card templates retain all exports and an accessible no-JavaScript fallback', () => {
  for (const template of templates) {
    const page = card(template, {run: false});
    assert.equal(page.toggle.hidden, true);
    assert.equal(page.toggle.getAttribute('type'), 'button');
    assert.equal(page.toggle.getAttribute('aria-label'), 'More formats');
    assert.equal(page.toggle.getAttribute('aria-controls'), page.panel.id);
    assert.equal(page.toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(page.panel.hidden, false);
    assert.equal(page.nav.querySelectorAll('a').length, 6);
    assert.equal(page.links.length, 5);
    assert.ok(page.save.getAttribute('download').endsWith('.vcf'));
    assert.match(template.source, /asset\('assets\/card-actions\.js'\)/);
    if (template.name === 'workspace/card') {
      assert.deepEqual(page.links.slice(0, 4).map(link => link.getAttribute('data-card-download')), ['json', 'jsonld', 'md', 'jscontact']);
      assert.deepEqual(page.links.slice(0, 4).map(link => link.getAttribute('download')), ['nora-winter.json', 'nora-winter.jsonld', 'nora-winter.md', 'nora-winter.jscontact.json']);
      assert.equal(page.links[4].getAttribute('data-card-qr'), '');
      assert.equal(page.links[4].getAttribute('href'), null);
      assert.equal(page.links[4].getAttribute('aria-disabled'), 'true');
    } else {
      assert.deepEqual(page.links.slice(0, 3).map(link => link.getAttribute('href').match(/format: '([^']+)'/)[1]), ['json', 'jsonld', 'md']);
      assert.ok(page.links[3].getAttribute('href').includes('public_profile_jscontact'));
      assert.ok(page.links[4].getAttribute('href').includes('public_profile_qr'));
    }
    assert.equal(page.links[4].getAttribute('type'), 'image/svg+xml');
  }
});

test('mobile disclosure reveals formats, toggles closed, and Escape restores focus', () => {
  for (const template of templates) {
    const page = card(template);
    assert.equal(page.nav.classList.contains('card-formats--enhanced'), true);
    assert.equal(page.toggle.hidden, false);
    assert.equal(page.panel.hidden, true);
    assert.equal(page.save.hidden, false);
    page.toggle.focus();
    assert.equal(page.click(page.toggle.querySelector('span')).defaultPrevented, false);
    assert.equal(page.panel.hidden, false);
    assert.equal(page.toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(page.document.activeElement, page.toggle);
    page.links[0].focus();
    assert.equal(page.escape(page.links[0]).defaultPrevented, true);
    assert.equal(page.panel.hidden, true);
    assert.equal(page.document.activeElement, page.toggle);
    assert.equal(page.toggle.getAttribute('aria-expanded'), 'false');
    page.click(page.toggle); page.click(page.toggle);
    assert.equal(page.panel.hidden, true);
    assert.equal(page.escape(page.toggle).defaultPrevented, false, 'A closed disclosure does not consume Escape.');
  }
});

test('choosing each format closes the disclosure without cancelling or changing its download', () => {
  for (const template of templates) {
    const page = card(template), received = [];
    page.document.addEventListener('click', event => { if (event.target.closest('a')) received.push(event.target); });
    for (const link of page.links) {
      const attributes = {...link.attributes};
      page.click(page.toggle); link.focus();
      const event = page.click(link);
      assert.equal(event.defaultPrevented, false);
      assert.equal(page.panel.hidden, true);
      assert.equal(page.document.activeElement, page.toggle);
      assert.deepEqual(link.attributes, attributes);
    }
    assert.deepEqual(received, page.links, 'Every original link click still bubbles once to the app download handler.');
  }
});

test('outside clicks close the disclosure and respect focus on another control', () => {
  for (const template of templates) {
    const page = card(template);
    page.click(page.toggle); page.links[0].focus(); page.outside.focus();
    page.click(page.outside);
    assert.equal(page.panel.hidden, true);
    assert.equal(page.document.activeElement, page.outside);
    page.click(page.toggle); page.links[0].focus(); page.click(page.document);
    assert.equal(page.document.activeElement, page.toggle, 'A hidden link cannot retain focus.');
    page.click(page.toggle); page.save.focus();
    assert.equal(page.click(page.save).defaultPrevented, false);
    assert.equal(page.panel.hidden, true);
    assert.equal(page.document.activeElement, page.save);
  }
});

test('desktop stays expanded and viewport changes preserve a visible focus target', () => {
  for (const template of templates) {
    const page = card(template, {mobile: false});
    assert.equal(page.toggle.hidden, true);
    assert.equal(page.panel.hidden, false);
    page.links[2].focus(); page.click(page.links[2]);
    assert.equal(page.panel.hidden, false);
    assert.equal(page.document.activeElement, page.links[2]);
    page.resize(true);
    assert.equal(page.panel.hidden, true);
    assert.equal(page.toggle.hidden, false);
    assert.equal(page.document.activeElement, page.toggle);
    page.click(page.toggle); page.resize(false);
    assert.equal(page.panel.hidden, false);
    assert.equal(page.toggle.hidden, true);
    assert.equal(page.document.activeElement, page.save);
    page.click(page.toggle);
    assert.equal(page.panel.hidden, false, 'A stale trigger click cannot hide desktop formats.');
    page.resize(true);
    assert.equal(page.panel.hidden, true, 'Returning to mobile starts collapsed.');
    assert.equal(page.toggle.getAttribute('aria-expanded'), 'false');
  }
});

test('unavailable matchMedia leaves the usable fallback and legacy listeners support resize', () => {
  for (const template of templates) {
    const fallback = card(template, {matchMedia: false});
    assert.equal(fallback.toggle.hidden, true);
    assert.equal(fallback.panel.hidden, false);
    assert.equal(fallback.nav.classList.contains('card-formats--enhanced'), false);
    const legacy = card(template, {legacy: true});
    legacy.resize(false);
    assert.equal(legacy.toggle.hidden, true);
    assert.equal(legacy.panel.hidden, false);
  }
});

test('a repeated script inclusion does not attach competing disclosure handlers', () => {
  for (const template of templates) {
    const page = card(template); page.start(); page.click(page.toggle);
    assert.equal(page.panel.hidden, false);
    page.click(page.toggle);
    assert.equal(page.panel.hidden, true);
  }
});
