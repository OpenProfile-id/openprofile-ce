'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const template = name => readFileSync(resolve(__dirname, '../../templates', name + '.html.twig'), 'utf8');
const editorOrder = ['team', 'interests', 'career', 'projects', 'publications', 'services', 'wallet'];
const cardOrder = ['profile', 'team', 'career', 'projects', 'publications', 'services', 'wallet'];
const cardLabels = {profile: 'Profile', team: 'Team', career: 'Career', projects: 'Projects', publications: 'Publications', services: 'Services', wallet: 'Wallets'};

test('editor extension tabs put Interests first for people and Team first for organizations', () => {
  const html = template('workspace/editor');
  const tabs = html.match(/<div aria-label="Extensions"[^>]*>([\s\S]*?)<\/div>/)[1];
  const buttons = [...tabs.matchAll(/<button\b([^>]*)>([^<]*)<\/button>/g)];
  const key = match => match[1].match(/data-extension-tab="([^"]+)"/)[1];
  assert.deepEqual(buttons.map(key), editorOrder);
  assert.deepEqual(buttons.filter(b => !b[1].includes('data-organization-only')).map(key), ['interests', 'career', 'projects', 'publications', 'services', 'wallet']);
  assert.deepEqual(buttons.filter(b => !b[1].includes('data-person-only')).map(key), ['team', 'projects', 'publications', 'services', 'wallet']);
  assert.deepEqual(buttons.filter(b => b[1].includes('aria-selected="true"')).map(key), ['interests']);
  assert.deepEqual(buttons.map(b => b[2]), ['Team', 'Interests', 'Career', 'Projects', 'Publications', 'Services', 'Wallets']);
});

test('all workspace previews and public card navigation agree on extension order and labels', () => {
  for (const page of ['_profile-preview','card','career','projects','publications','services','wallet','team']) {
    const html = template('workspace/' + page);
    const nav = html.match(/<nav\b[^>]*data-(?:profile|public)-extension-tabs\b[^>]*>([\s\S]*?)<\/nav>/)[1];
    const anchors = [...nav.matchAll(/<a\b([^>]*)>([\s\S]*?)<\/a>/g)];
    const ids = anchors.map(a => a[1].match(/data-(?:profile|public)-extension-link="([^"]+)"/)[1]);
    assert.deepEqual(ids, cardOrder, page);
    assert.deepEqual(anchors.map(a => a[2].match(/<span>([^<]*)<\/span>/)[1]), ids.map(id => cardLabels[id]), page);
    assert.deepEqual(anchors.filter(a => a[1].includes('class="active"')).map(a => a[1].match(/data-(?:profile|public)-extension-link="([^"]+)"/)[1]), [page === '_profile-preview' || page === 'card' ? 'profile' : page]);
  }
  const nav = template('public/_profile_tabs').match(/<nav\b[^>]*>([\s\S]*?)<\/nav>/)[1];
  const anchors = [...nav.matchAll(/<a\b[\s\S]*?<\/a>/g)].map(a => a[0]);
  const ids = anchors.map(a => a.match(/activeExtension == '([^']+)'/)[1]);
  assert.deepEqual(ids, cardOrder);
  assert.deepEqual(anchors.map(a => a.match(/<span>([^<]*)<\/span>/)[1]), ids.map(id => cardLabels[id]));
  for (const id of ['career', 'projects', 'publications', 'services', 'wallet']) assert.match(nav, new RegExp(`{% if extensions\\.${id}\\.enabled\\|default\\(false\\) %}\\s*<a class="{{ activeExtension == '${id}'`));
  assert.match(nav, /{% if hasTeam %}\s*<a class="{{ activeExtension == 'team'/);
  assert.doesNotMatch(nav, /activeExtension == 'interests'/);
});


test('editor extension headers omit duplicate eyebrow labels but preserve headings and controls', () => {
  const html = template('workspace/editor');
  const panel = html.slice(html.indexOf('id="panel-extensions"'), html.indexOf('</form>', html.indexOf('id="panel-extensions"')));
  const headers = [...panel.matchAll(/<div class="career-builder-head[^"]*"><div><h2>([^<]+)<\/h2><p>([^<]+)<\/p><\/div><label class="career-enable">/g)];
  assert.deepEqual(headers.map(h => h[1]), ['Public payment details.', 'Interests', 'Structured career profile.', 'People behind the organization.', 'Selected work.', 'Published work.', 'Services.']);
  assert.doesNotMatch(panel, /class="eyebrow"/);
  assert.match(html, /01 \/ YOUR PUBLIC IDENTITY/i);
});


test('Services uses the same handshake icon on every public and workspace profile tab', () => {
  const icons = [];
  for (const page of ['workspace/_profile-preview','workspace/card','workspace/career','workspace/projects','workspace/publications','workspace/services','workspace/wallet','workspace/team','public/_profile_tabs']) {
    const html = template(page);
    const anchors = [...html.matchAll(/<a\b[\s\S]*?<\/a>/g)].map(m=>m[0]);
    const services = anchors.find(a=>/<span>Services<\/span>/.test(a));
    const publications = anchors.find(a=>/<span>Publications<\/span>/.test(a));
    assert.ok(services && publications, page);
    const svg = services.match(/<svg\b[^>]*>([\s\S]*?)<\/svg>/)[1].trim();
    assert.match(svg,/m11 17 2 2/,page);
    assert.notEqual(svg,publications.match(/<svg\b[^>]*>([\s\S]*?)<\/svg>/)[1].trim(),page);
    icons.push(svg);
  }
  assert.equal(new Set(icons).size,1);
});

test('Career and project dates share the 12px font size', () => {
  const css = readFileSync(resolve(__dirname,'../../public/assets/app.css'),'utf8');
  const size = selector => css.match(new RegExp('\\.'+selector+'\\s*\\{[^}]*font-size:\\s*(\\d+px)'))[1];
  assert.equal(size('career-public-date'),'12px');
  assert.equal(size('structured-public-meta'),size('career-public-date'));
});
