'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const vm = require('node:vm');

const rootPath = resolve(__dirname, '../..');
const script = readFileSync(resolve(rootPath, 'public/assets/registration-turnstile.js'), 'utf8');
const template = readFileSync(resolve(rootPath, 'templates/security/register.html.twig'), 'utf8');
const css = readFileSync(resolve(rootPath, 'public/assets/registration-turnstile.css'), 'utf8');

class Element {
    constructor() {
        this.dataset = {};
        this.listeners = {};
        this.attributes = {};
        this.hidden = false;
        this.disabled = false;
        this.value = '';
        this.textContent = '';
    }
    addEventListener(type, handler) { (this.listeners[type] ??= []).push(handler); }
    emit(type, properties = {}) {
        const event = {type, target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...properties};
        for (const listener of this.listeners[type] || []) listener(event);
        return event;
    }
    focus() { this.focused = true; }
    remove() { this.removed = true; }
    replaceChildren() { this.replacements = (this.replacements || 0) + 1; }
}

function page({enabled = true, width = 360, run = true} = {}) {
    const root = new Element(), form = new Element(), widget = new Element();
    const status = new Element(), retry = new Element(), submit = new Element(), response = new Element();
    const apiScript = new Element();
    apiScript.nonce = 'test-csp-nonce';
    apiScript.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=OpenProfileTurnstileReady';
    root.dataset = {siteKey: 'public-site-key', action: 'register'};
    root.closest = selector => selector === 'form' ? form : null;
    root.querySelector = selector => ({'[data-turnstile-widget]': widget, '[data-turnstile-status]': status, '[data-turnstile-retry]': retry})[selector] || null;
    const queriedFields = [];
    form.querySelector = selector => {
        queriedFields.push(selector);
        if (selector === 'button[type="submit"]') return submit;
        if (selector === 'input[name="cf-turnstile-response"]') return response;
        throw new Error(`Unexpected form access: ${selector}`);
    };
    let widgetWidth = width;
    widget.getBoundingClientRect = () => ({width: widgetWidth});
    const scripts = [], observations = [], windowEvents = {};
    const document = {
        querySelector: selector => selector === '[data-registration-turnstile]' && enabled ? root : null,
        getElementById: id => id === 'registration-turnstile-api' ? apiScript : null,
        createElement(tag) { assert.equal(tag, 'script'); return new Element(); },
        head: {appendChild(element) { scripts.push(element); }},
    };
    let now = 0, timerId = 0;
    const timers = new Map(), renders = [], resets = [], removals = [];
    const flags = {renderThrows: false, renderReturnsNothing: false, resetThrows: false};
    const api = {
        render(container, options) {
            if (flags.renderThrows) throw new Error('Provider failed');
            const id = `widget-${renders.length + 1}`;
            renders.push({container, options, id});
            response.value = '';
            return flags.renderReturnsNothing ? undefined : id;
        },
        reset(id) {
            resets.push(id);
            if (flags.resetThrows) throw new Error('Reset failed');
            response.value = '';
        },
        remove(id) { removals.push(id); response.value = ''; },
    };
    const context = vm.createContext({
        document,
        Date: {now: () => now},
        setTimeout(callback, delay) { const id = ++timerId; timers.set(id, {at: now + delay, callback}); return id; },
        clearTimeout(id) { timers.delete(id); },
        addEventListener(type, callback) { (windowEvents[type] ??= []).push(callback); },
        ResizeObserver: class {
            constructor(callback) { this.callback = callback; }
            observe(element) { observations.push({element, callback: this.callback}); }
        },
    });
    context.window = context;
    function advance(ms) {
        const until = now + ms;
        for (;;) {
            const next = [...timers.entries()].filter(([, timer]) => timer.at <= until).sort((a, b) => a[1].at - b[1].at)[0];
            if (!next) break;
            timers.delete(next[0]);
            now = next[1].at;
            next[1].callback();
        }
        now = until;
    }
    const start = () => vm.runInContext(script, context);
    if (run) start();
    return {
        root, form, widget, status, retry, submit, response, apiScript, scripts, observations, queriedFields,
        context, renders, resets, removals, flags, timers, advance, start,
        load() { context.turnstile = api; context.OpenProfileTurnstileReady(); apiScript.emit('load'); },
        options() { return renders.at(-1).options; },
        solve(token = 'opaque-verification-token') { response.value = token; this.options().callback(token); },
        resize(nextWidth) { widgetWidth = nextWidth; for (const item of observations) item.callback(); },
        jump(ms) { now += ms; },
        showFromHistory() { for (const callback of windowEvents.pageshow || []) callback({persisted: true}); },
    };
}

test('the actual template loads provider assets only when enabled and ready and displays root form errors', () => {
    const guardedAssets = template.match(/\{% if turnstile\.enabled %\}([\s\S]*?)\{% endif %\}\s*\{% endif %\}/);
    assert.ok(guardedAssets);
    assert.match(guardedAssets[1], /\{% if turnstile\.ready %\}[\s\S]*registration-turnstile\.js[\s\S]*challenges\.cloudflare\.com/);
    assert.ok(guardedAssets[1].indexOf('registration-turnstile.js') < guardedAssets[1].indexOf('challenges.cloudflare.com'));
    assert.match(guardedAssets[1], /nonce="\{\{ app\.request\.attributes\.get\('_csp_nonce'\) \}\}"/);
    assert.match(template, /form\.vars\.errors\|length[\s\S]*role="alert">\{\{ form_errors\(form\) \}\}/);
    assert.match(template, /data-turnstile-status[^>]*role="status"[^>]*aria-live="polite"[^>]*aria-atomic="true"/);
    assert.match(template, /<noscript>[\s\S]*Enable JavaScript/);
    assert.doesNotMatch(template, /\son(?:load|error|click)="/i);
    assert.doesNotMatch(template, /turnstile\.(?:secret|secretKey)/);
    assert.match(template, /create-account[^>]*\{% if turnstile\.enabled %\} disabled\{% endif %\}/);
    assert.match(css, /min-height: 65px/);
    assert.match(css, /data-size="compact"[\s\S]*min-height: 140px/);
});

test('disabled mode is a complete no-op, without provider loading or form listeners', () => {
    const view = page({enabled: false});
    assert.equal(view.scripts.length, 0);
    assert.equal(view.context.OpenProfileTurnstileReady, undefined);
    assert.equal(view.queriedFields.length, 0);
    assert.equal(view.timers.size, 0);
    assert.equal(view.form.emit('submit').defaultPrevented, false);
});

test('initial state blocks submission and one explicit widget renders with the intended public configuration', () => {
    const view = page();
    assert.equal(view.root.dataset.state, 'loading');
    assert.equal(view.submit.disabled, true);
    assert.equal(view.retry.hidden, true);
    assert.equal(view.form.emit('submit').defaultPrevented, true);
    assert.equal(view.status.focused, true);
    view.load();
    view.context.OpenProfileTurnstileReady();
    assert.equal(view.renders.length, 1, 'The callback and script load do not render duplicate widgets.');
    const options = view.options();
    assert.equal(options.sitekey, 'public-site-key');
    assert.equal(options.action, 'register');
    assert.equal(options.theme, 'light');
    assert.equal(options.size, 'flexible');
    assert.equal(options.appearance, 'always');
    assert.equal(options['response-field'], true);
    assert.equal(options['response-field-name'], 'cf-turnstile-response');
    assert.equal(options['refresh-expired'], 'manual');
    assert.equal(view.root.dataset.state, 'checking');
});

test('a completed check permits submission without inspecting account fields or submitting automatically', () => {
    const view = page();
    view.load();
    view.solve();
    assert.equal(view.root.dataset.state, 'verified');
    assert.equal(view.submit.disabled, false);
    assert.equal(view.retry.hidden, true);
    assert.equal(view.form.emit('submit').defaultPrevented, false);
    assert.equal(view.response.value, 'opaque-verification-token');
    assert.deepEqual(view.queriedFields, ['button[type="submit"]']);
});

test('the username script can block first without losing a valid security check or changing its focus', () => {
    const view = page({run: false});
    let usernameFocused = false;
    view.form.addEventListener('submit', event => { event.preventDefault(); usernameFocused = true; });
    view.start();
    view.load();
    view.solve();
    assert.equal(view.form.emit('submit').defaultPrevented, true);
    assert.equal(usernameFocused, true);
    assert.equal(view.status.focused, undefined);
    assert.equal(view.root.dataset.state, 'verified');
    assert.equal(view.response.value, 'opaque-verification-token');
});

test('expiry clears the token and retry resets the same widget before a new verification', () => {
    const view = page();
    view.load();
    view.solve();
    view.options()['expired-callback']();
    assert.equal(view.root.dataset.state, 'expired');
    assert.equal(view.response.value, '');
    assert.equal(view.submit.disabled, true);
    assert.equal(view.retry.hidden, false);
    assert.equal(view.form.emit('submit').defaultPrevented, true);
    view.retry.emit('click');
    assert.deepEqual(view.resets, ['widget-1']);
    assert.equal(view.renders.length, 1);
    assert.equal(view.root.dataset.state, 'checking');
    view.solve('new-token');
    assert.equal(view.form.emit('submit').defaultPrevented, false);
});

test('local expiry and a suspended browser both prevent posting a stale token', () => {
    const view = page();
    view.load();
    view.solve();
    view.advance(285000);
    assert.equal(view.root.dataset.state, 'expired');
    assert.equal(view.response.value, '');
    view.retry.emit('click');
    view.solve();
    view.jump(285001);
    assert.equal(view.form.emit('submit').defaultPrevented, true);
    assert.equal(view.root.dataset.state, 'expired');
    assert.equal(view.response.value, '');
});

test('provider errors, challenge timeout, and unsupported browsers explain recovery and remain blocked', () => {
    for (const [callback, message] of [
        ['error-callback', /connection.*challenges\.cloudflare\.com.*try again/],
        ['timeout-callback', /timed out.*try again/],
        ['unsupported-callback', /Update your browser or try another browser/],
    ]) {
        const view = page();
        view.load();
        view.solve();
        view.options()[callback]('raw-provider-diagnostic');
        assert.equal(view.root.dataset.state, 'error');
        assert.match(view.status.textContent, message);
        assert.doesNotMatch(view.status.textContent, /raw-provider-diagnostic/);
        assert.equal(view.submit.disabled, true);
        assert.equal(view.retry.hidden, false);
        assert.equal(view.response.value, '');
        assert.equal(view.form.emit('submit').defaultPrevented, true);
    }
});

test('a blocked provider script can be reloaded with the same nonce without reading or clearing account fields', () => {
    const view = page();
    view.apiScript.emit('error');
    assert.equal(view.root.dataset.state, 'error');
    assert.match(view.status.textContent, /could not load.*reload this page/);
    view.retry.emit('click');
    assert.equal(view.apiScript.removed, true);
    assert.equal(view.scripts.length, 1);
    assert.equal(view.scripts[0].nonce, 'test-csp-nonce');
    assert.equal(view.scripts[0].src, 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=OpenProfileTurnstileReady');
    assert.equal(view.root.dataset.state, 'loading');
    assert.deepEqual(view.queriedFields, ['button[type="submit"]', 'input[name="cf-turnstile-response"]']);
    view.load();
    view.solve();
    assert.equal(view.form.emit('submit').defaultPrevented, false);
});

test('missing script load events and a stuck widget both end with actionable retry guidance', () => {
    const view = page();
    view.advance(20000);
    assert.equal(view.root.dataset.state, 'error');
    assert.match(view.status.textContent, /could not load.*try again/);
    assert.equal(view.retry.hidden, false);
    view.load();
    view.advance(45000);
    assert.equal(view.root.dataset.state, 'error');
    assert.match(view.status.textContent, /could not connect.*try again/);
});

test('interactive challenges keep waiting for the person, then verification resumes', () => {
    const view = page();
    view.load();
    view.options()['before-interactive-callback']();
    view.advance(60000);
    assert.equal(view.root.dataset.state, 'checking');
    assert.match(view.status.textContent, /Please complete/);
    view.options()['after-interactive-callback']();
    assert.match(view.status.textContent, /Checking your response/);
    view.solve();
    view.advance(45000);
    assert.equal(view.root.dataset.state, 'verified');
});

test('narrow containers use compact mode and only crossing the width boundary replaces the widget', () => {
    const view = page({width: 250});
    view.load();
    assert.equal(view.options().size, 'compact');
    assert.equal(view.widget.dataset.size, 'compact');
    const staleOptions = view.options();
    view.solve();
    view.resize(280);
    assert.equal(view.renders.length, 1);
    view.resize(340);
    assert.equal(view.renders.length, 2);
    assert.deepEqual(view.removals, ['widget-1']);
    assert.equal(view.options().size, 'flexible');
    assert.equal(view.widget.dataset.size, 'flexible');
    assert.equal(view.root.dataset.state, 'checking');
    staleOptions.callback('stale-widget-token');
    assert.equal(view.root.dataset.state, 'checking', 'A removed widget cannot re-enable submission.');
    view.solve();
    assert.equal(view.root.dataset.state, 'verified');
});

test('restoring the form from browser history requires a fresh check', () => {
    const view = page();
    view.load();
    view.solve();
    view.showFromHistory();
    assert.deepEqual(view.resets, ['widget-1']);
    assert.equal(view.root.dataset.state, 'checking');
    assert.equal(view.submit.disabled, true);
    assert.equal(view.response.value, '');
});

test('render and reset failures can recover without a permanent disabled state', () => {
    const view = page();
    view.flags.renderThrows = true;
    view.load();
    assert.equal(view.root.dataset.state, 'error');
    assert.equal(view.retry.hidden, false);
    view.flags.renderThrows = false;
    view.retry.emit('click');
    view.solve();
    view.options()['expired-callback']();
    view.flags.resetThrows = true;
    view.retry.emit('click');
    assert.deepEqual(view.removals, ['widget-1']);
    assert.equal(view.renders.length, 2);
    view.solve();
    assert.equal(view.submit.disabled, false);
});
