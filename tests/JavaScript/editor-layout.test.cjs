'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {test} = require('node:test');
const read = file => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
const settings = read('templates/account/settings.html.twig');
const editor = read('templates/workspace/editor.html.twig');
const css = read('public/assets/app.css');

test('account settings omit profile navigation and show account context', () => {
  const sidebar = settings.match(/<aside\b[^>]*id="sidebar"[\s\S]*?<\/aside>/)?.[0];
  assert.ok(sidebar);
  assert.doesNotMatch(sidebar, /PROFILE ADDRESS|sidebar-address|copy-address|data-handle|nora-winter/i);
  assert.doesNotMatch(sidebar, /data-nav=|id="sidebar-avatar"|id="sidebar-name"/);
  assert.match(sidebar, /profile-switcher-account active[^>]+aria-current="page"/);
  assert.match(sidebar, /class="profile-switcher-icon account-context-icon"/);
  assert.match(sidebar, /href="\/editor"/);
  assert.match(editor, /class="sidebar-address"/);
});

test('inline editor preview defaults to hidden and is only side by side when both columns fit', () => {
  assert.match(css, /#view-editor\s*\{\s*container:\s*editor-layout\s*\/\s*inline-size/);
  assert.match(css, /#view-editor \.editor-grid > \.preview-column\s*\{\s*display:\s*none/);
  const layout = css.match(/@container editor-layout \(min-width:\s*(\d+)px\)\s*\{\s*#view-editor \.editor-grid\s*\{\s*grid-template-columns:\s*minmax\((\d+)px,1\.18fr\) minmax\((\d+)px,\.88fr\);\s*gap:\s*(\d+)px/);
  assert.ok(layout);
  assert.equal(Number(layout[1]), Number(layout[2]) + Number(layout[3]) + Number(layout[4]));
  assert.ok(Number(layout[2]) >= 600 && Number(layout[3]) >= 500);
  assert.match(editor, /class="editor-grid" data-view="edit"/);
  assert.match(editor, /data-mobile-view="preview"/);
  assert.match(css, /\.editor-grid\[data-view="preview"\] > \.editor-column\s*\{\s*display: none/);
  assert.match(css, /\.editor-grid\[data-view="preview"\] > \.preview-column\s*\{\s*display: block/);
  assert.match(editor, /asset\('assets\/app\.css'\)/);
});
