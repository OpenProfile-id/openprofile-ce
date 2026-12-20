'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync, existsSync} = require('node:fs');
const {resolve} = require('node:path');
const M = require('../../public/assets/model.js');
const root = resolve(__dirname, '../..');
const read = p => readFileSync(resolve(root,p),'utf8');

function draft() {
  const d = M.empty();
  Object.assign(d,{handle:'career-example',firstName:'Nora',lastName:'Winter'});
  d.extensions.career = {...M.emptyCareer(),enabled:true,
    experience:[{id:'public-role',role:'Product designer',organization:'Studio',startDate:'2025-01',current:true,public:true},{id:'private-role',role:'PRIVATE_CAREER_ENTRY',public:false}],
    skills:[{id:'skill',name:'Design',public:true}]};
  return d;
}

test('Career has exactly the new native key, page URL and public format links',()=>{
  const p=M.project(draft()), f=M.formats(p);
  assert.ok(p.extensions.career.enabled);
  assert.equal(p.extensions.career.url,p.url+'/career');
  assert.deepEqual(p.extensions.career.experience.map(e=>e.role),['Product designer']);
  assert.ok(!Object.hasOwn(p.extensions,'cv'));
  assert.equal(JSON.parse(f.json).extensions.career.url,p.url+'/career');
  assert.match(f.md,/Product designer/);
  assert.ok(JSON.parse(f.jsonld).knowsAbout.includes('Design'));
  assert.ok(f.vcf.replace(/\r\n /g,'').includes(p.url+'/career'));
  assert.deepEqual(JSON.parse(f.jscontact).links.career,{uri:p.url+'/career',label:'Career'});
  for(const value of Object.values(f)){assert.ok(!value.includes('PRIVATE_CAREER_ENTRY'));assert.ok(!value.includes('/cv'));}
});

test('Career changes affect publication, but organizations cannot expose the extension',()=>{
  const d=draft(),p=M.project(d);d.extensions.career.experience[0].role='Lead designer';
  assert.equal(M.samePublication(M.project(d),p),false);
  const org=M.organizationEmpty();org.handle='demo-org';org.organizationName='Demo';org.extensions.career=d.extensions.career;
  assert.equal(M.project(org).extensions?.career,undefined);
});

test('Career validation keys and editor focus use the same prefix',()=>{
  const d=draft();d.extensions.career.experience=[{id:'empty',public:true}];
  assert.ok(M.validate(d).careerExperience0);
  for(const key of ['careerExperience','careerEducation','careerSkill','careerCertification','careerAward']){
    assert.ok(read('public/assets/app.js').includes(`key.slice('${key}'.length)`));
  }
});

test('Career routes, templates, schema and preview use only the renamed extension',()=>{
  const schema=JSON.parse(read('public/assets/schema/0.8/profile.schema.json'));
  assert.ok(schema.$defs.career);assert.ok(!schema.$defs.cv);
  assert.ok(schema.$defs.extensions.properties.career);
  assert.match(read('src/Controller/PublicProfileController.php'),/Route\('\/\{handle\}\/career'/);
  assert.match(read('src/Controller/WorkspaceController.php'),/Route\('\/career'/);
  assert.doesNotMatch(read('src/Controller/PublicProfileController.php'),/\/cv'/);
  assert.doesNotMatch(read('src/Controller/WorkspaceController.php'),/\/cv'/);
  assert.match(read('templates/public/_profile_tabs.html.twig'),/<span>Career<\/span>/);
  for(const path of ['public/assets/cv-public.js','templates/public/cv.html.twig','templates/workspace/cv.html.twig'])assert.equal(existsSync(resolve(root,path)),false);
  assert.ok(JSON.parse(read('config/reserved_handles.json')).includes('career'));
});
