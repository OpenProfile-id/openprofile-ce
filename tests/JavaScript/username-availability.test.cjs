'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const vm = require('node:vm');
const root = resolve(__dirname, '../..');
const script = readFileSync(resolve(root, 'public/assets/username-availability.js'), 'utf8');
const policy = JSON.parse(readFileSync(resolve(root, 'config/reserved_handles.json'), 'utf8'));
const registerTemplate = readFileSync(resolve(root, 'templates/security/register.html.twig'), 'utf8');

class Element {
  constructor() { this.value = ''; this.dataset = {}; this.attributes = {}; this.listeners = {}; this.hidden = true; this.textContent = ''; }
  addEventListener(type, handler) { (this.listeners[type] ??= []).push(handler); }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  removeAttribute(name) { delete this.attributes[name]; }
  emit(type, extra = {}) {
    const event = {type, target: this, prevented: false, preventDefault() { this.prevented = true; }, ...extra};
    for (const listener of this.listeners[type] || []) listener(event);
    return event;
  }
  focus() { this.focused = true; }
}

function page({value = '', names = policy, fetchAvailable = true, endpoint = '/profiles/site/username-availability', missingOutput = false, run = true} = {}) {
  const form = new Element(), input = new Element(), output = new Element(), serverErrors = new Element();
  input.value = value;
  serverErrors.hidden = false;
  form.dataset.usernameAvailability = endpoint;
  form.querySelector = selector => ({'[data-username-input]': input, '[data-username-status]': missingOutput ? null : output, '[data-username-server-errors]': serverErrors})[selector] || null;
  const document = {querySelectorAll: selector => selector === 'form[data-username-availability]' ? [form] : [], querySelector: selector => ({'#username-form': form, '#username': input, '#username-error': output})[selector] || null};
  let now = 0, nextTimer = 1;
  const timers = new Map(), requests = [];
  const context = vm.createContext({
    document, URL, AbortController,
    location: {href: 'https://profiles.example/profiles/register', origin: 'https://profiles.example'},
    OpenProfileReservedHandles: names,
    setTimeout(callback, delay) { const id = nextTimer++; timers.set(id, {at: now + delay, callback}); return id; },
    clearTimeout(id) { timers.delete(id); },
  });
  context.window = context;
  if (fetchAvailable) context.fetch = (url, options) => new Promise((resolve, reject) => {
    requests.push({url, options, reject, respond(result, status = 200) { resolve({status, ok: status >= 200 && status < 300, json: async () => result}); }, invalidJson() { resolve({status: 200, ok: true, json: async () => { throw new Error('Invalid JSON'); }}); }});
  });
  async function advance(ms) {
    const until = now + ms;
    for (;;) {
      const due = [...timers.entries()].filter(([, timer]) => timer.at <= until).sort((a, b) => a[1].at - b[1].at)[0];
      if (!due) break;
      now = due[1].at;
      timers.delete(due[0]);
      due[1].callback();
      await settle();
    }
    now = until;
    await settle();
  }
  const start = () => vm.runInContext(script, context);
  if (run) start();
  return {form, input, output, serverErrors, context, requests, timers, advance, start, type(value, event) { input.value = value; return input.emit('input', event); }};
}

async function settle() { for (let i = 0; i < 6; i++) await Promise.resolve(); }
function response(username, status = 'available', message = status === 'available' ? 'This username is available.' : 'This username is already in use.') {
  return {username, status, available: ['error', 'rate_limited'].includes(status) ? null : status === 'available', message};
}

test('registration uses the accessible username check and CSRF-backed form', () => {
  assert.match(registerTemplate, /form_start\(form,[^\n]*'data-username-availability': path\('app_username_availability'\)/);
  assert.match(registerTemplate, /form_widget\(form\.handle,[^\n]*'data-username-input': ''[^\n]*'aria-describedby': 'register-username-status'/);
  assert.match(registerTemplate, /form_end\(form\)/);
  assert.doesNotMatch(registerTemplate, /src="[^\"]*\/site\.js/);
  assert.doesNotMatch(registerTemplate, /<fieldset[^>]*disabled/);
  assert.match(registerTemplate, /create-account[^>]*\{% if turnstile\.enabled %\} disabled\{% endif %\}/, 'Only the explicitly enabled security check gates the submit button.');
  for (const template of [registerTemplate]) {
    assert.equal((template.match(/username-availability\.js/g) || []).length, 1);
    assert.ok(template.indexOf("include '_handle_policy.html.twig'") < template.indexOf('username-availability.js'));
    assert.match(template, /<script defer src="\{\{ asset\('assets\/username-availability\.js'\) \}\}"/);
  }
});

test('typing debounces one normalized same-origin query and clears old success immediately', async () => {
  const view = page();
  assert.equal(view.output.hidden, true);
  assert.equal(view.requests.length, 0);
  view.type(' Poo');
  await view.advance(200);
  view.type(' Cammie ');
  assert.equal(view.output.dataset.state, 'checking');
  assert.equal(view.input.attributes['aria-busy'], 'true');
  await view.advance(299);
  assert.equal(view.requests.length, 0);
  await view.advance(1);
  assert.equal(view.requests.length, 1);
  const request = view.requests[0], url = new URL(request.url);
  assert.equal(url.origin, 'https://profiles.example');
  assert.equal(url.pathname, '/profiles/site/username-availability');
  assert.deepEqual([...url.searchParams], [['username', 'cammie']]);
  assert.equal(request.options.method, 'GET');
  assert.equal(request.options.credentials, 'omit');
  assert.equal(request.options.cache, 'no-store');
  assert.equal(request.options.body, undefined);
  request.respond(response('cammie'));
  await settle();
  assert.equal(view.output.dataset.state, 'available');
  assert.match(view.output.textContent, /available/);
  assert.equal(view.input.attributes['aria-invalid'], undefined);
  assert.equal(view.input.attributes['aria-busy'], undefined);
  view.type('new-name');
  assert.equal(view.output.dataset.state, 'checking');
  assert.doesNotMatch(view.output.textContent, /is available/);
});

test('invalid and centrally reserved names are explained locally without sending a lookup', async () => {
  const view = page({names: [...policy, 'future-route']});
  for (const [value, state] of [['ab', 'invalid'], ['bad name', 'invalid'], ['poo\u0000lie', 'invalid'], ['-invalid', 'invalid'], ['OFFICIAL', 'reserved'], [' FUTURE-ROUTE ', 'reserved']]) {
    view.type(value);
    await view.advance(400);
    assert.equal(view.output.dataset.state, state, value);
    assert.equal(view.input.attributes['aria-invalid'], 'true');
    assert.equal(view.requests.length, 0);
    assert.equal(view.form.emit('submit').prevented, true);
  }
  view.type('');
  assert.equal(view.output.hidden, true);
  assert.equal(view.input.attributes['aria-invalid'], undefined);
  assert.equal(view.form.emit('submit').prevented, true, 'An empty username remains required.');
});

test('a prefilled registration checks automatically and known unavailability blocks only that current name', async () => {
  const view = page({value: 'Cammie'});
  await view.advance(300);
  assert.equal(view.requests.length, 1);
  view.requests[0].respond(response('cammie', 'taken'));
  await settle();
  assert.equal(view.output.dataset.state, 'taken');
  assert.equal(view.input.attributes['aria-invalid'], 'true');
  view.input.emit('blur');
  assert.equal(view.input.value, 'cammie');
  assert.equal(view.form.emit('submit').prevented, true);
  assert.equal(view.input.focused, true);
  view.type('another-name');
  assert.equal(view.serverErrors.hidden, true, 'An earlier server error is hidden only after changing its username.');
  assert.equal(view.form.emit('submit').prevented, false, 'Pending checks retain final server validation.');
  await view.advance(300);
  view.requests[1].respond(response('another-name'));
  await settle();
  assert.equal(view.form.emit('submit').prevented, false);
});

test('superseded requests are aborted and out-of-order results never overwrite the latest input', async () => {
  const view = page();
  view.type('first-name');
  await view.advance(300);
  view.type('second-name');
  assert.equal(view.requests[0].options.signal.aborted, true);
  assert.equal(view.output.dataset.state, 'checking');
  await view.advance(300);
  view.requests[1].respond(response('second-name', 'taken'));
  await settle();
  view.requests[0].respond(response('first-name'));
  await settle();
  assert.equal(view.output.dataset.state, 'taken');
  assert.equal(view.form.emit('submit').prevented, true);
  view.type('');
  assert.equal(view.output.hidden, true);
  assert.equal(view.input.attributes['aria-invalid'], undefined);
});

test('network, throttling and malformed responses cannot report availability and do not deadlock registration', async () => {
  const cases = [
    request => request.reject(new Error('Network failed')),
    request => request.respond(response('cammie', 'error'), 503),
    request => request.respond(response('cammie', 'rate_limited', 'Too many checks. Please try again shortly.'), 429),
    request => request.invalidJson(),
    request => request.respond(response('different-name')),
    request => request.respond({...response('cammie'), available: false}),
  ];
  for (const fail of cases) {
    const view = page({value: 'cammie'});
    await view.advance(300);
    fail(view.requests[0]);
    await settle();
    assert.ok(['error', 'rate_limited'].includes(view.output.dataset.state));
    assert.equal(view.input.attributes['aria-invalid'], undefined);
    assert.equal(view.input.attributes['aria-busy'], undefined);
    assert.equal(view.form.emit('submit').prevented, false);
    view.type('recovered-name');
    await view.advance(300);
    view.requests[1].respond(response('recovered-name'));
    await settle();
    assert.equal(view.output.dataset.state, 'available');
  }
});

test('a timed-out request loses its checking state and a later response cannot revive it', async () => {
  const view = page({value: 'cammie'});
  await view.advance(300);
  await view.advance(8000);
  assert.equal(view.requests[0].options.signal.aborted, true);
  assert.equal(view.output.dataset.state, 'error');
  assert.equal(view.input.attributes['aria-busy'], undefined);
  assert.equal(view.form.emit('submit').prevented, false);
  view.requests[0].respond(response('cammie'));
  await settle();
  assert.equal(view.output.dataset.state, 'error');
});

test('composition waits for committed input and repeated script loads keep one listener', async () => {
  const view = page();
  view.start();
  assert.equal(view.input.listeners.input.length, 1);
  view.input.emit('compositionstart');
  view.type('cammie', {isComposing: true});
  await view.advance(600);
  assert.equal(view.requests.length, 0);
  assert.equal(view.output.hidden, true);
  view.input.emit('compositionend');
  await view.advance(300);
  assert.equal(view.requests.length, 1);
  view.requests[0].respond(response('cammie', 'reserved', '<strong>Reserved</strong>'));
  await settle();
  assert.equal(view.output.dataset.state, 'reserved');
  assert.equal(view.output.textContent, '<strong>Reserved</strong>', 'Server feedback is copied as text, never HTML.');
});

test('missing enhancement support or markup leaves the normal form usable', async () => {
  for (const options of [{fetchAvailable: false}, {missingOutput: true}, {endpoint: 'https://elsewhere.example/check'}]) {
    const view = page(options);
    assert.equal(view.form.dataset.usernameAvailabilityEnhanced, undefined);
    assert.equal(view.form.emit('submit').prevented, false);
    assert.equal(view.requests.length, 0);
  }
});
