'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const M = require('../../public/assets/model.js');
const read = file => readFileSync(resolve(__dirname,'../..',file),'utf8');

test('all eight themes are available in the picker, CSS and model',()=>{
  const keys=['original','dark','paper','midnight','ocean','forest','rose','1337'];
  assert.deepEqual(M.THEMES,keys);
  const picker=read('templates/workspace/_appearance.html.twig');
  const css=read('public/assets/profile-themes.css');
  assert.deepEqual([...picker.matchAll(/name="profile-theme" value="([^"]+)"/g)].map(m=>m[1]),keys);
  for(const key of keys){assert.ok(css.includes(`[data-profile-theme="${key}"]`));assert.equal(M.normalize({theme:key}).theme,key);}
  for(const value of [undefined,null,{},[],1337,'<script>','__proto__','DARK'])assert.equal(M.normalizeTheme(value),'original');
  assert.equal(M.normalizeTheme('matrix'),'1337');
});
test('theme-only change enables publication after saving and never changes projected contact data',()=>{
  for(const type of ['person','organization']){
    const draft=Object.assign(M.empty(type),{handle:'demo-profile',firstName:'Nora',lastName:'Winter',organizationName:'Demo Studio'});
    const published=M.project(draft);
    const savedAt='2026-12-14T07:00:00+01:00';
    const themed={...draft,theme:'1337'};
    assert.deepEqual(M.project(themed),published);
    assert.deepEqual(M.formats(M.project(themed)),M.formats(published));
    assert.equal(M.publicationState({savedDraft:themed,published,savedAt,dirty:true}).reason,'unsaved');
    assert.equal(M.publicationState({savedDraft:themed,published,savedAt}).canPublish,true);
    assert.equal(M.publicationState({savedDraft:themed,published,savedAt,publishedTheme:'1337'}).reason,'unchanged');
    assert.equal(M.publicationState({savedDraft:draft,published,savedAt,publishedTheme:'1337'}).canPublish,true);
  }
});

test('Appearance and its shared live preview belong only to Profile ID',()=>{
  const editor=read('templates/workspace/editor.html.twig');
  const identity=read('templates/workspace/profile-id.html.twig');
  const preview="{% include 'workspace/_profile-preview.html.twig' %}";
  assert.doesNotMatch(editor,/data-section="appearance"|_appearance\.html\.twig/);
  assert.ok(editor.includes(preview));
  assert.ok(identity.includes(preview));
  assert.match(identity,/id="identity-panel-appearance"[\s\S]*id="appearance-form"[\s\S]*_appearance\.html\.twig/);
  assert.match(identity,/id="savebar" \{% if identitySection not in \['address', 'appearance'\]/);
  assert.match(identity,/data-mobile-view="preview"/);
  const app=read('public/assets/app.js');
  assert.match(app,/\$\('#appearance-form'\)\?\.addEventListener\('change'/);
  assert.match(app,/\$\('#identity-panel-appearance'\)\?\.hidden === false/);
});
