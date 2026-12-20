'use strict';
const assert = require('node:assert/strict');
const {readFileSync,readdirSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const vm = require('node:vm');
const root=resolve(__dirname,'../..');
const read=path=>readFileSync(resolve(root,path),'utf8');
const sections=['address','appearance','portability','legal-notice','manage-profile'];
function fixture(selected='address', deleted=false){
  const events=new Map(), els=new Map();
  const location={href:'https://openprofile.test/profile-id?profile=org_test'+(selected==='address'?'':'&section='+selected)};
  const history={state:null,replaceState(_state,_title,href){location.href=href;}};
  const tabs=sections.map(name=>{
    const attrs=new Map([['aria-selected',String(name===selected)],['aria-controls','identity-panel-'+name]]);
    const listeners=new Map();
    const panel={hidden:name!==selected};els.set('identity-panel-'+name,panel);
    return {dataset:{identityTab:name},listeners,focused:false,getAttribute:key=>attrs.get(key),setAttribute:(key,value)=>attrs.set(key,value),addEventListener:(key,cb)=>listeners.set(key,cb),focus(){this.focused=true;}};
  });
  els.set('savebar',{hidden:!['address','appearance'].includes(selected)});
  const document={body:{dataset:{page:'profile-id'}},querySelectorAll:()=>tabs,getElementById:id=>els.get(id)||null,addEventListener:(type,fn)=>events.set(type,fn),dispatchEvent:event=>events.get(event.type)?.(event)};
  const window={OpenProfileDemo:{getState:()=>({deleted})}};
  vm.runInNewContext(read('public/assets/identity-tabs.js'),{window,document,URL,location,history,CustomEvent:class{constructor(type,options){this.type=type;this.detail=options.detail;}}});
  const click=name=>tabs[sections.indexOf(name)].listeners.get('click')();
  return {tabs,els,events,click,location};
}
test('five main navigation items remain and all five identity panels are present once',()=>{
  const template=read('templates/workspace/profile-id.html.twig');
  for(const name of sections){assert.match(template,new RegExp('data-identity-tab="'+name+'"')); assert.equal([...template.matchAll(new RegExp('id="identity-panel-'+name+'"','g'))].length,1);}
  assert.equal([...template.matchAll(/id="form-alert"/g)].length,1);
  assert.equal([...template.matchAll(/id="unpublish"/g)].length,1);
  assert.match(template,/id="identity-panel-manage-profile"[\s\S]*id="unpublish"[\s\S]*id="delete-profile-open"/);
  assert.match(template,/Preview only|PREVIEW ONLY/);assert.match(template,/Not yet available/);
  for(const name of readdirSync(resolve(root,'templates/workspace')).filter(name=>name.endsWith('.twig'))){assert.doesNotMatch(read('templates/workspace/'+name),/data-nav="settings"/);}
  const account=read('templates/account/settings.html.twig');assert.doesNotMatch(account,/data-nav="settings"/);assert.doesNotMatch(account,/data-nav=/);assert.match(account,/profile-switcher-account active/);
});
test('tabs preserve organization context, existing input elements and address and appearance savebar',()=>{
  const f=fixture();const savedInput=f.els.get('identity-panel-legal-notice');savedInput.value='Unsaved text';
  for(const name of ['appearance','portability','legal-notice','manage-profile','address','appearance','legal-notice']){
    f.click(name);for(const section of sections)assert.equal(f.els.get('identity-panel-'+section).hidden,section!==name);
    assert.equal(f.els.get('savebar').hidden,!['address','appearance'].includes(name));
    const url=new URL(f.location.href);assert.equal(url.searchParams.get('profile'),'org_test');assert.equal(url.searchParams.get('section'),name==='address'?null:name);
  }
  assert.equal(f.els.get('identity-panel-legal-notice').value,'Unsaved text');
});
test('keyboard and validation select the intended panel, including direct entry',()=>{
  const f=fixture('manage-profile');assert.equal(f.els.get('identity-panel-manage-profile').hidden,false);
  let prevented=false;f.tabs[4].listeners.get('keydown')({key:'ArrowRight',preventDefault(){prevented=true;}});
  assert.equal(prevented,true);assert.equal(f.tabs[0].focused,true);assert.equal(f.els.get('identity-panel-address').hidden,false);
  f.events.get('openprofile:identity-section')({detail:{section:'legal-notice'}});
  assert.equal(f.els.get('identity-panel-legal-notice').hidden,false);
  assert.equal(f.tabs[3].getAttribute('aria-selected'),'true');
});
test('a deleted profile cannot reopen hidden management panels via the tab controller',()=>{
  const f=fixture('manage-profile',true);f.click('address');assert.equal(f.els.get('identity-panel-address').hidden,true);
});
