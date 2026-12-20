'use strict';

const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const {inflateSync} = require('node:zlib');
const vm = require('node:vm');
const Model = require('../../public/assets/model.js');

const base = 'https://profiles.example';
const photo = `${base}/media/profiles/per_test_photo/${'a'.repeat(64)}.png`;
// A one-pixel RGBA PNG: RGB 120/70/220, alpha 0 (fully transparent).
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGOocLvDAAAEbwGbjIl4ZwAAAABJRU5ErkJggg==', 'base64');

function publicPhotoPayload(visible = true) {
  const draft = Model.empty();
  Object.assign(draft, {firstName:'Test', lastName:'Person', handle:'test-person', photo});
  draft.visibility.photo = visible;
  return Model.project(draft, {id:'per_test_photo'});
}

function exportedPhoto(value, format) {
  if (format === 'vcf') return value.replace(/\r\n /g, '').match(/^PHOTO:(.*)\r?$/m)?.[1].replace(/\r$/, '');
  const data = JSON.parse(value);
  if (format === 'json') return data.photo;
  if (format === 'jsonld') return data.image;
  return data.media?.photo.uri;
}

test('original-photo URL survives draft normalization, publication and exports', () => {
  const draft = Model.empty();
  Object.assign(draft, {firstName: 'Test', lastName: 'Person', handle: 'test-person', photo});
  draft.visibility.photo = true;
  const normalized = Model.normalize(draft);
  assert.equal(normalized.photo, photo);
  const published = Model.project(normalized, {id: 'per_test_photo'});
  assert.equal(published.photo, photo);
  assert.equal(Model.jsonld(published).image, photo);
  assert.equal(Model.jscontact(published).media.photo.uri, photo);
  assert.equal(Model.jscontact(published).media.photo.mediaType, 'image/png');
  assert.ok(Model.vcard(published).replace(/\r\n /g, '').includes(`PHOTO:${photo}`));

  normalized.visibility.photo = false;
  assert.equal(Model.project(normalized).photo, undefined);
});

test('photo URLs are limited to this instance and the generated image path', () => {
  assert.equal(Model.safePhoto(photo), photo);
  for (const unsafe of [
    photo.replace(base, 'https://other.example'),
    photo.replace('/media/profiles/', '/assets/'),
    photo + '?download=1', photo + '#image',
    photo.replace('.png', '.svg'), photo.replace('.png', '.php'),
    photo.replace('/per_test_photo/', '/../per_test_photo/'),
    photo.replace('/per_test_photo/', '/%2e%2e/'),
    photo.replace(`${base}/`, `${base}@other.example/`),
    'javascript:alert(1)',
  ]) assert.equal(Model.safePhoto(unsafe), '', unsafe);
  const legacy = `data:image/png;base64,${png.toString('base64')}`;
  assert.equal(Model.safePhoto(legacy), legacy);
  for (const [extension, mime] of [['png', 'image/png'], ['jpg', 'image/jpeg'], ['webp', 'image/webp']]) {
    const url = photo.replace(/\.png$/, '.' + extension);
    assert.equal(Model.jscontact({displayName: 'Test Person', photo: url}).media.photo.mediaType, mime);
  }
});

test('upload sends the original PNG file bytes in an authenticated multipart request', async () => {
  const original = new File([png], 'transparent.png', {type: 'image/png'});
  const boot = {serverBacked: true, instance: {baseUrl: base}, api: {photoUpload: '/api/profiles/per_test_photo/photo'}, csrf: {profileState: 'test-csrf'}};
  let uploaded;
  const window = {__OPENPROFILE_BOOTSTRAP__: boot, addEventListener() {}};
  const context = vm.createContext({
    window, FormData, Response, console,
    document: {querySelectorAll() { return []; }, addEventListener() {}},
    localStorage: {setItem() {}},
    sessionStorage: {length: 0},
    fetch: async (url, options) => {
      assert.equal(url, boot.api.photoUpload);
      assert.equal(options.method, 'POST');
      assert.equal(options.credentials, 'same-origin');
      assert.equal(options.headers['X-CSRF-TOKEN'], 'test-csrf');
      assert.equal(options.headers['Content-Type'], undefined);
      uploaded = options.body.get('photo');
      return new Response(JSON.stringify({ok: true, photo}), {status: 201});
    },
  });
  vm.runInContext(readFileSync(resolve(__dirname, '../../public/assets/server-bridge.js'), 'utf8'), context);
  assert.equal(await window.OpenProfileServer.uploadPhoto(original), photo);
  assert.equal(uploaded.name, original.name);
  assert.equal(uploaded.type, 'image/png');
  assert.deepEqual(Buffer.from(await uploaded.arrayBuffer()), png);
});

test('a queued save retains the photo snapshot from the save click', async () => {
  let sent;
  const window = {__OPENPROFILE_BOOTSTRAP__: {serverBacked: true, instance: {baseUrl: base}, api: {sync: '/api/profiles/per_test_photo/state'}}, addEventListener() {}};
  const context = vm.createContext({
    window, Response, console,
    document: {querySelectorAll() { return []; }, dispatchEvent() {}, addEventListener() {}},
    CustomEvent: class { constructor(type, options) { this.type = type; this.detail = options.detail; } },
    localStorage: {setItem() {}},
    sessionStorage: {length: 0},
    fetch: async (_url, options) => {
      sent = JSON.parse(options.body);
      return new Response(JSON.stringify({ok: true}), {status: 200});
    },
  });
  vm.runInContext(readFileSync(resolve(__dirname, '../../public/assets/server-bridge.js'), 'utf8'), context);
  const draft = {photo: '', firstName: 'Saved'};
  const saved = window.OpenProfileServer.syncState({draft, publicationAction: 'preserve'});
  draft.photo = photo;
  draft.firstName = 'Unsaved';
  await saved;
  assert.equal(sent.draft.photo, '');
  assert.equal(sent.draft.firstName, 'Saved');
});

test('explicit photo downloads embed byte-identical transparent PNGs in every photo format', async () => {
  assert.deepEqual([...inflateSync(png.subarray(41, 41 + png.readUInt32BE(33)))], [0, 120, 70, 220, 0]);
  const payload = publicPhotoPayload();
  const before = JSON.stringify(payload);
  for (const format of ['vcf', 'jscontact', 'json', 'jsonld']) {
    const file = await Model.downloadFormat(payload, format, {origin:base, fetcher:async (url, options) => {
      assert.equal(url, photo);
      assert.equal(options.credentials, 'same-origin');
      assert.equal(options.mode, 'same-origin');
      assert.equal(options.redirect, 'error');
      assert.equal(options.cache, 'no-store');
      return new Response(png, {headers:{'Content-Type':'image/png'}});
    }});
    const uri = exportedPhoto(file.value, format);
    assert.ok(uri.startsWith('data:image/png;base64,'), format);
    assert.deepEqual(Buffer.from(uri.split(',')[1], 'base64'), png, format);
    assert.equal(file.filename, 'test-person.' + Model.EXTENSIONS[format]);
  }
  assert.equal(JSON.stringify(payload), before, 'export must not replace the draft/public payload URL');
});

test('only explicit JSContact downloads accept a fetched 4 MiB original beyond the legacy data URI cap', async () => {
  const original = Buffer.concat([png, Buffer.alloc(4 * 1024 * 1024 - png.length)]);
  const payload = publicPhotoPayload();
  const file = await Model.downloadFormat(payload, 'jscontact', {origin:base, fetcher:async () => new Response(original, {
    headers:{'Content-Type':'image/png', 'Content-Length':String(original.length)},
  })});
  const card = JSON.parse(file.value);
  const uri = card.media.photo.uri;
  assert.ok(uri.length > 900000);
  assert.equal(card.media.photo.mediaType, 'image/png');
  assert.deepEqual(Buffer.from(uri.split(',')[1], 'base64'), original);
  assert.equal(payload.photo, photo);
  assert.equal(Model.safePhoto(uri), '', 'storage and ordinary photo validation retain their legacy cap');
  assert.equal(Model.normalize({...Model.empty(), photo:uri}).photo, '');
  assert.equal(Model.jscontact({...payload, photo:uri}).media, undefined, 'ordinary preview/copy serialization retains its cap');
  await assert.rejects(Model.downloadFormat({...payload, photo:uri}, 'jscontact', {origin:base}), /not a valid OpenProfile image/);
});

test('a private photo absent from the public projection is never fetched or exported', async () => {
  const payload = publicPhotoPayload(false);
  assert.equal(payload.photo, undefined);
  for (const format of ['vcf', 'jscontact', 'json', 'jsonld', 'md']) {
    const file = await Model.downloadFormat(payload, format, {origin:base, fetcher:() => assert.fail('private photos must not be fetched')});
    assert.ok(!file.value.includes(photo), format);
    assert.ok(!file.value.includes('data:image/'), format);
    if (format !== 'md') assert.equal(exportedPhoto(file.value, format), undefined, format);
  }
});

test('a download retains its click snapshot while the original photo is loading', async () => {
  const payload = publicPhotoPayload();
  let finish;
  const pending = Model.downloadFormat(payload, 'json', {origin:base, fetcher:() => new Promise(resolve => { finish = resolve; })});
  payload.photo = photo.replace('a'.repeat(64), 'b'.repeat(64));
  payload.handle = 'later-handle';
  payload.displayName = 'Later edit';
  finish(new Response(png, {headers:{'Content-Type':'image/png'}}));
  const file = await pending;
  const data = JSON.parse(file.value);
  assert.equal(file.filename, 'test-person.json');
  assert.equal(data.handle, 'test-person');
  assert.equal(data.displayName, 'Test Person');
  assert.deepEqual(Buffer.from(data.photo.split(',')[1], 'base64'), png);
  assert.equal(payload.handle, 'later-handle');
  assert.equal(payload.photo, photo.replace('a'.repeat(64), 'b'.repeat(64)));
});

test('exports reject third-party images and refuse to fetch a configured image from another browser origin', async () => {
  const noFetch = () => assert.fail('a foreign image must not be fetched');
  await assert.rejects(Model.downloadFormat(publicPhotoPayload(), 'json', {origin:'https://other.example', fetcher:noFetch}), /this OpenProfile instance/);
  await assert.rejects(Model.downloadFormat({...publicPhotoPayload(), photo:photo.replace(base, 'https://other.example')}, 'json', {origin:base, fetcher:noFetch}), /not a valid OpenProfile image/);
  await assert.rejects(Model.downloadFormat({...publicPhotoPayload(), photo:photo + '?redirect=1'}, 'json', {origin:base, fetcher:noFetch}), /not a valid OpenProfile image/);
});

test('photo exports fail instead of producing files for HTTP, network or MIME errors', async () => {
  const payload = publicPhotoPayload();
  const options = fetcher => ({origin:base, fetcher});
  await assert.rejects(Model.downloadFormat(payload, 'jscontact', options(async () => new Response('Unavailable', {status:503}))), /original image could not be loaded/);
  await assert.rejects(Model.downloadFormat(payload, 'vcf', options(async () => { throw new TypeError('Failed to fetch'); })), /Check your connection/);
  for (const mediaType of ['text/html', 'image/svg+xml', 'image/jpeg']) {
    await assert.rejects(Model.downloadFormat(payload, 'json', options(async () => new Response(png, {headers:{'Content-Type':mediaType}}))), /not a supported JPG, PNG or WebP/);
  }
});

test('photo exports enforce 4 MiB using both declared length and streamed bytes', async () => {
  const maxBytes = 4 * 1024 * 1024;
  let headerCancelled = false;
  const declared = new ReadableStream({start(controller) { controller.enqueue(png); }, cancel() { headerCancelled = true; }});
  await assert.rejects(Model.downloadFormat(publicPhotoPayload(), 'json', {origin:base, fetcher:async () => new Response(declared, {
    headers:{'Content-Type':'image/png', 'Content-Length':String(maxBytes + 1)},
  })}), /4 MB download limit/);
  assert.equal(headerCancelled, true);

  let streamCancelled = false;
  const streamed = new ReadableStream({
    start(controller) { controller.enqueue(new Uint8Array(maxBytes)); controller.enqueue(new Uint8Array(1)); },
    cancel() { streamCancelled = true; },
  });
  await assert.rejects(Model.downloadFormat(publicPhotoPayload(), 'jscontact', {origin:base, fetcher:async () => new Response(streamed, {
    headers:{'Content-Type':'image/png', 'Content-Length':'1'},
  })}), /4 MB download limit/);
  assert.equal(streamCancelled, true, 'a misleading content length cannot bypass the stream limit');
});

test('Markdown and legacy embedded-photo exports need no authenticated photo request', async () => {
  const noFetch = () => assert.fail('no photo request is needed');
  const markdown = await Model.downloadFormat(publicPhotoPayload(), 'md', {origin:base, fetcher:noFetch});
  assert.ok(markdown.value.includes('Test Person'));
  const embedded = `data:image/png;base64,${png.toString('base64')}`;
  const file = await Model.downloadFormat({...publicPhotoPayload(), photo:embedded}, 'jscontact', {origin:base, fetcher:noFetch});
  assert.equal(JSON.parse(file.value).media.photo.uri, embedded);
});
