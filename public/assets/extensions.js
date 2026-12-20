/* Tabbed editors for optional profile extensions. */
(() => {
  'use strict';
  const M=window.OpenProfileModel, bridge=window.OpenProfileEditorBridge;
  if(!M||!bridge)return;
  const isPerson=bridge.profileType==='person';
  const $=(s,r=document)=>r.querySelector(s), $$=(s,r=document)=>[...r.querySelectorAll(s)];
  const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const icon=name=>'<svg aria-hidden="true" class="icon" viewBox="0 0 24 24">'+(window.OpenProfileIcons?.[name]||'')+'</svg>';
  const MONTHS=[['01','Jan'],['02','Feb'],['03','Mar'],['04','Apr'],['05','May'],['06','Jun'],['07','Jul'],['08','Aug'],['09','Sep'],['10','Oct'],['11','Nov'],['12','Dec']];
  const YEARS=(()=>{const now=new Date().getFullYear(),out=[];for(let y=now+5;y>=1940;y--)out.push(String(y));return out;})();
  const splitDate=value=>{const [year='',month='']=String(value||'').split('-');return {year:/^\d{4}$/.test(year)?year:'',month:/^(0[1-9]|1[0-2])$/.test(month)?month:''};};
  const composeDate=(year,month)=>year?(month?year+'-'+month:year):'';
  const monthOptions=value=>'<option value="">Month</option>'+MONTHS.map(([v,l])=>'<option value="'+v+'" '+(v===value?'selected':'')+'>'+l+'</option>').join('');
  const yearOptions=value=>'<option value="">Year</option>'+YEARS.map(v=>'<option value="'+v+'" '+(v===value?'selected':'')+'>'+v+'</option>').join('');
  function dateField(label,key,value,opts={}){const d=splitDate(value);return '<label class="career-field '+(opts.className||'')+'"><span>'+esc(label)+'</span><div class="career-date-selects" data-date-key="'+esc(key)+'"><select aria-label="'+esc(label)+' month" data-date-part="month">'+monthOptions(d.month)+'</select><select aria-label="'+esc(label)+' year" data-date-part="year">'+yearOptions(d.year)+'</select></div></label>';}
  function field(label,name,value,opts={}){const type=opts.type||'text',cls=opts.className||'';if(type==='textarea')return '<label class="career-field '+cls+'"><span>'+esc(label)+'</span><textarea data-entry-key="'+esc(name)+'" maxlength="'+(opts.max||3000)+'" placeholder="'+esc(opts.placeholder||'')+'">'+esc(value)+'</textarea></label>';if(type==='select')return '<label class="career-field '+cls+'"><span>'+esc(label)+'</span><select data-entry-key="'+esc(name)+'">'+opts.options.map(v=>'<option value="'+esc(v)+'" '+(v===value?'selected':'')+'>'+esc(v)+'</option>').join('')+'</select></label>';return '<label class="career-field '+cls+'"><span>'+esc(label)+'</span><input data-entry-key="'+esc(name)+'" type="'+type+'" value="'+esc(value)+'" maxlength="'+(opts.max||240)+'" placeholder="'+esc(opts.placeholder||'')+'"/></label>';}
  const visibilityButton=(entry,index,kind,prefix='entry')=>'<button type="button" class="visibility-control" aria-pressed="'+String(entry.public)+'" data-'+prefix+'-public="'+kind+'" data-'+prefix+'-index="'+index+'">'+icon(entry.public?'eye':'eye-off')+'<span class="visibility-word">'+(entry.public?'public':'private')+'</span></button>';
  const removeButton=(index,kind,label,prefix='entry')=>'<button type="button" class="icon-button" aria-label="Remove '+esc(label)+'" data-'+prefix+'-remove="'+kind+'" data-'+prefix+'-index="'+index+'">'+icon('trash')+'</button>';

  // Extension-level tabs.
  const extensionTabs=$$('[data-extension-tab]'), extensionPanels=$$('[data-extension-panel]');
  const defaultExtension=isPerson?'interests':'team';
  function selectExtension(kind,focus=false){
    if(['career','interests'].includes(kind)&&!isPerson)kind=defaultExtension;
    if(kind==='team'&&isPerson)kind=defaultExtension;
    const allowed=extensionTabs.find(button=>button.dataset.extensionTab===kind&&!button.hidden);if(!allowed)kind=defaultExtension;
    extensionTabs.forEach(button=>{const on=button.dataset.extensionTab===kind&&!button.hidden;button.classList.toggle('active',on);button.setAttribute('aria-selected',String(on));button.tabIndex=on?0:-1;});
    extensionPanels.forEach(panel=>{const on=panel.dataset.extensionPanel===kind && !(panel.hasAttribute('data-person-only')&&!isPerson) && !(panel.hasAttribute('data-organization-only')&&isPerson);panel.hidden=!on;});
    try{sessionStorage.setItem(bridge.extensionTabKey,kind);}catch(_){ }
    if(focus)$('[data-extension-tab="'+kind+'"]')?.focus();
  }
  if(!isPerson)$$('[data-extension-tab="career"], [data-extension-panel="career"], [data-extension-tab="interests"], [data-extension-panel="interests"]').forEach(el=>el.hidden=true);
  if(isPerson)$$('[data-extension-tab="team"], [data-extension-panel="team"]').forEach(el=>el.hidden=true);
  const requested=new URLSearchParams(location.search).get('extension');
  let remembered='';
  try{remembered=sessionStorage.getItem(bridge.extensionTabKey)||'';}catch(_){ }
  selectExtension(requested||remembered||defaultExtension);
  document.addEventListener('openprofile:extension-select',event=>selectExtension(event.detail?.extension||defaultExtension));
  extensionTabs.forEach(button=>button.addEventListener('click',()=>selectExtension(button.dataset.extensionTab)));
  document.addEventListener('keydown',event=>{const tab=event.target.closest?.('[data-extension-tab]');if(!tab||!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;const visible=extensionTabs.filter(b=>!b.hidden);if(!visible.length)return;event.preventDefault();const i=visible.indexOf(tab);const next=event.key==='Home'?visible[0]:event.key==='End'?visible.at(-1):visible[(i+(event.key==='ArrowRight'?1:visible.length-1))%visible.length];selectExtension(next.dataset.extensionTab,true);});

  // Wallet. Its entries stay in the shared wallet collection; this flag controls whether the Wallet extension page is exposed.
  const walletEnabled=$('#wallet-enabled');
  if(walletEnabled){
    const current=bridge.getExtension('wallet')||M.emptyWalletExtension();
    walletEnabled.checked=current.enabled===true;
    walletEnabled.addEventListener('change',()=>{
      bridge.setExtension('wallet',{enabled:walletEnabled.checked});
    });
    document.addEventListener('openprofile:extensions-draft-change',event=>{
      const next=event.detail?.extensions?.wallet;
      if(next)walletEnabled.checked=next.enabled===true;
    });
  }

  // Interests reuse the simple topic rows used for organization expertise.
  const interestsBuilder=$('#interests-builder');
  if(interestsBuilder&&isPerson){
    let interests=M.normalizeInterests(bridge.getExtension('interests')||M.emptyInterests()),pushing=false,unavailable=false;
    const list=$('#interest-list'),template=$('#interest-row-template'),add=$('#add-interest'),enabled=$('#interests-enabled');
    const push=()=>{pushing=true;try{const accepted=bridge.setExtension('interests',interests);interests=M.normalizeInterests(bridge.getExtension('interests')||M.emptyInterests());if(accepted===false)render();return accepted!==false;}finally{pushing=false;}};
    function render(){
      enabled.checked=interests.enabled;
      list.replaceChildren();
      interests.items.forEach((entry,index)=>{
        const row=template.content.firstElementChild.cloneNode(true);row.dataset.interestRow=index;
        const heading=$('[data-interest-heading]',row);heading.textContent='Interest '+(index+1);heading.htmlFor='interest-name-'+index;
        const input=$('[data-interest-key="name"]',row);input.id='interest-name-'+index;input.name='interests['+index+'][name]';input.dataset.interestIndex=index;input.value=entry.name;
        const toggle=$('[data-interest-toggle]',row);toggle.dataset.interestToggle=index;
        bridge.renderEntryVisibility(toggle,entry.public,'interest '+(index+1));
        const remove=$('[data-interest-remove]',row);remove.dataset.interestRemove=index;remove.setAttribute('aria-label','Remove interest '+(index+1));
        const error=$('[data-error]',row);error.dataset.error='interest'+index;error.id='error-interest'+index;
        list.append(row);
      });
      $('#interest-count').textContent=interests.items.length+' of '+M.MAX_INTERESTS;
      add.disabled=interests.items.length>=M.MAX_INTERESTS;
      if(unavailable||$('#workspace-stale-notice'))$$('input,button',interestsBuilder).forEach(control=>control.disabled=true);
    }
    enabled.addEventListener('change',()=>{interests.enabled=enabled.checked;push();});
    interestsBuilder.addEventListener('input',event=>{
      const input=event.target.closest?.('[data-interest-key="name"]');if(!input||input.disabled)return;
      const entry=interests.items[Number(input.dataset.interestIndex)];if(!entry)return;
      entry.name=input.value;push();
      // Keep the focused DOM input unchanged while typing. The model stores a
      // normalized value, but a trailing space must not disappear mid-word.
    });
    interestsBuilder.addEventListener('click',event=>{
      const target=event.target.closest?.('[data-interest-toggle], [data-interest-remove], #add-interest');if(!target||target.disabled)return;
      if(target.id==='add-interest'){
        if(interests.items.length>=M.MAX_INTERESTS)return;
        interests.items.push({id:M.newId('interest'),name:'',public:false});
        if(push()){render();$('#interest-name-'+(interests.items.length-1))?.focus();}return;
      }
      if(target.hasAttribute('data-interest-toggle')){
        const index=Number(target.dataset.interestToggle);if(!interests.items[index])return;
        bridge.toggleEntryVisibility(target,interests.items[index],push,'interest '+(index+1));
        return;
      }
      const index=Number(target.dataset.interestRemove);if(!interests.items[index])return;
      interests.items.splice(index,1);if(push()){render();add.focus();}
    });
    document.addEventListener('openprofile:extensions-draft-change',event=>{
      if(pushing)return;
      interests=M.normalizeInterests(event.detail?.extensions?.interests||M.emptyInterests());render();
    });
    document.addEventListener('openprofile:profile-deleted',()=>{unavailable=true;interests=M.emptyInterests();render();});
    render();
  }

  // Career.
  const builder=$('#career-builder');
  if(builder&&isPerson){
    let career=M.normalizeCareer(bridge.getCareer()),pushing=false;
    const limits={experience:M.MAX_CAREER_EXPERIENCE,education:M.MAX_CAREER_EDUCATION,skills:M.MAX_CAREER_SKILLS,certifications:M.MAX_CAREER_CERTIFICATIONS,awards:M.MAX_CAREER_AWARDS};
    const push=()=>{pushing=true;try{const accepted=bridge.setCareer(career);career=M.normalizeCareer(bridge.getCareer());if(accepted===false)renderAll();return accepted!==false;}finally{pushing=false;}};
    function status(){const enabled=$('#career-enabled');if(enabled)enabled.checked=career.enabled;}
    function careerVisibility(entry,index,kind){return visibilityButton(entry,index,kind,'career');}
    function careerRemove(index,kind,label){return removeButton(index,kind,label,'career');}
    function careerField(label,name,value,opts={}){const html=field(label,name,value,opts);return html.replaceAll('data-entry-key','data-career-key');}
    function companyField(e,i){const id='career-company-'+i,description=id+'-status';return '<div class="career-field company-picker" data-company-picker="experience" data-company-entry="'+esc(e.id)+'"><label for="'+id+'">Company</label><input aria-autocomplete="list" aria-controls="'+id+'-options" aria-describedby="'+description+'" aria-expanded="false" autocomplete="off" data-company-description="'+description+'" data-company-input data-career-key="organization" id="'+id+'" maxlength="200" placeholder="Company name or username" role="combobox" type="text" value="'+esc(e.organization)+'"/><div aria-label="Matching public organizations" class="company-suggestions" data-company-options hidden id="'+id+'-options" role="listbox"></div><p aria-atomic="true" aria-live="polite" class="company-search-status" data-company-status id="'+id+'-status" role="status"></p><div class="company-linked-profile" data-company-linked hidden></div></div>';}
    function experienceRow(e,i){return '<article class="career-entry" data-career-row="experience" data-career-entry-id="'+esc(e.id)+'" data-career-index="'+i+'"><div class="career-entry-head"><strong>Experience '+(i+1)+'</strong><div>'+careerVisibility(e,i,'experience')+careerRemove(i,'experience','experience '+(i+1))+'</div></div><div class="career-grid">'+careerField('Role','role',e.role,{placeholder:'Product Designer'})+companyField(e,i)+careerField('Location','location',e.location,{placeholder:'Cologne, Germany'})+dateField('Start','startDate',e.startDate)+dateField('End','endDate',e.endDate,{className:e.current?'career-end-hidden':''})+'<label class="career-current"><input type="checkbox" data-career-key="current" '+(e.current?'checked':'')+'/> <span>Current role</span></label>'+careerField('Description','description',e.description,{type:'textarea',className:'career-span-2',placeholder:'What you worked on, built or were responsible for.'})+'</div></article>';}
    function educationRow(e,i){return '<article class="career-entry" data-career-row="education" data-career-index="'+i+'"><div class="career-entry-head"><strong>Education '+(i+1)+'</strong><div>'+careerVisibility(e,i,'education')+careerRemove(i,'education','education '+(i+1))+'</div></div><div class="career-grid">'+careerField('Degree','degree',e.degree,{placeholder:'B.A., M.Sc., Diploma…'})+careerField('Field of study','field',e.field,{placeholder:'Design, Computer Science…'})+careerField('Institution','institution',e.institution,{placeholder:'University or school'})+careerField('Location','location',e.location,{placeholder:'City, Country'})+dateField('Start','startDate',e.startDate)+dateField('End','endDate',e.endDate)+careerField('Description','description',e.description,{type:'textarea',className:'career-span-2',placeholder:'Optional context.'})+'</div></article>';}
    function skillRow(e,i){return '<article class="career-entry career-entry-compact" data-career-row="skills" data-career-index="'+i+'"><input aria-label="Skill '+(i+1)+'" data-career-key="name" maxlength="100" placeholder="e.g. Product strategy" value="'+esc(e.name)+'"/><div>'+careerVisibility(e,i,'skills')+careerRemove(i,'skills','skill '+(i+1))+'</div></article>';}
    function certificationRow(e,i){return '<article class="career-entry" data-career-row="certifications" data-career-index="'+i+'"><div class="career-entry-head"><strong>Certification '+(i+1)+'</strong><div>'+careerVisibility(e,i,'certifications')+careerRemove(i,'certifications','certification '+(i+1))+'</div></div><div class="career-grid">'+careerField('Certification','name',e.name,{placeholder:'Certification name'})+careerField('Issuer','issuer',e.issuer,{placeholder:'Issuing organization'})+dateField('Date','date',e.date)+careerField('Credential URL','url',e.url,{type:'url',placeholder:'https://…',className:'career-span-2'})+'</div></article>';}
    function awardRow(e,i){return '<article class="career-entry" data-career-row="awards" data-career-index="'+i+'"><div class="career-entry-head"><strong>Award '+(i+1)+'</strong><div>'+careerVisibility(e,i,'awards')+careerRemove(i,'awards','award '+(i+1))+'</div></div><div class="career-grid">'+careerField('Award','name',e.name,{placeholder:'Award or recognition'})+careerField('Issuer','issuer',e.issuer,{placeholder:'Organization'})+dateField('Date','date',e.date)+careerField('Description','description',e.description,{type:'textarea',className:'career-span-2',placeholder:'Optional context.'})+'</div></article>';}
    const renderers={experience:experienceRow,education:educationRow,skills:skillRow,certifications:certificationRow,awards:awardRow};
    function render(kind){
      const list=$('[data-career-list="'+kind+'"]');if(!list)return;
      const active=document.activeElement,row=active?.closest?.('[data-career-row]');
      const focus=row&&list.contains(active)?{id:row.dataset.careerEntryId,index:Number(row.dataset.careerIndex),key:active.dataset.careerKey,date:active.closest('[data-date-key]')?.dataset.dateKey,part:active.dataset.datePart,start:active.selectionStart,end:active.selectionEnd}:null;
      list.innerHTML=career[kind].map(renderers[kind]).join('');
      const count=$('[data-career-count="'+kind+'"]');if(count)count.textContent=career[kind].length+' of '+limits[kind];
      const add=$('[data-career-add="'+kind+'"]');if(add)add.disabled=career[kind].length>=limits[kind];
      if(kind==='experience')document.dispatchEvent(new CustomEvent('openprofile:company-fields-change'));
      if(focus){
        const index=focus.id?career[kind].findIndex(entry=>entry.id===focus.id):focus.index;
        const nextRow=$('[data-career-row="'+kind+'"][data-career-index="'+index+'"]',list);
        const next=nextRow&&(focus.key?$('[data-career-key="'+focus.key+'"]',nextRow):focus.date&&focus.part?$('[data-date-key="'+focus.date+'"] [data-date-part="'+focus.part+'"]',nextRow):null);
        if(next){next.focus({preventScroll:true});if(typeof focus.start==='number')next.setSelectionRange?.(focus.start,focus.end);}
      }
    }
    function renderAll(){status();Object.keys(renderers).forEach(render);}
    function add(kind){if(career[kind].length>=limits[kind])return;const base={id:M.newId(kind.slice(0,-1)||kind),public:false};const value=kind==='experience'?{...base,role:'',organization:'',organizationProfile:null,location:'',startDate:'',endDate:'',current:false,description:''}:kind==='education'?{...base,degree:'',field:'',institution:'',location:'',startDate:'',endDate:'',description:''}:kind==='skills'?{...base,name:''}:kind==='certifications'?{...base,name:'',issuer:'',date:'',url:''}:{...base,name:'',issuer:'',date:'',description:''};career[kind].push(value);push();render(kind);requestAnimationFrame(()=>document.querySelector('[data-career-row="'+kind+'"][data-career-index="'+(career[kind].length-1)+'"] input, [data-career-row="'+kind+'"][data-career-index="'+(career[kind].length-1)+'"] textarea')?.focus());}
    function selectTab(kind){$$('[data-career-tab]').forEach(b=>{const on=b.dataset.careerTab===kind;b.classList.toggle('active',on);b.setAttribute('aria-selected',String(on));});$$('[data-career-panel]').forEach(p=>p.hidden=p.dataset.careerPanel!==kind);}
    $('#career-enabled')?.addEventListener('change',e=>{career.enabled=e.target.checked;push();status();});
    builder.addEventListener('click',e=>{
      const tab=e.target.closest('[data-career-tab]');if(tab){selectTab(tab.dataset.careerTab);return;}
      const addButton=e.target.closest('[data-career-add]');if(addButton){add(addButton.dataset.careerAdd);return;}
      const remove=e.target.closest('[data-career-remove]');if(remove){const kind=remove.dataset.careerRemove,index=Number(remove.dataset.careerIndex);career[kind].splice(index,1);push();render(kind);return;}
      const pub=e.target.closest('[data-career-public]');
      if(pub){
        const kind=pub.dataset.careerPublic,index=Number(pub.dataset.careerIndex);
        bridge.toggleEntryVisibility(pub,career[kind][index],push);
      }
    });
    builder.addEventListener('input',e=>{const row=e.target.closest('[data-career-row]');if(!row||!e.target.dataset.careerKey)return;const kind=row.dataset.careerRow,index=Number(row.dataset.careerIndex),entry=career[kind]?.[index];if(!entry)return;const key=e.target.dataset.careerKey;if(kind==='experience'&&key==='organization'&&entry.organization!==e.target.value)entry.organizationProfile=null;entry[key]=e.target.type==='checkbox'?e.target.checked:e.target.value;if(key==='current'&&entry.current)entry.endDate='';push();if(key==='current')render(kind);});
    builder.addEventListener('change',e=>{const row=e.target.closest('[data-career-row]');if(!row)return;const kind=row.dataset.careerRow,index=Number(row.dataset.careerIndex),entry=career[kind]?.[index];if(!entry)return;const dateWrap=e.target.closest('[data-date-key]');if(dateWrap){const key=dateWrap.dataset.dateKey,month=$('[data-date-part="month"]',dateWrap)?.value||'',year=$('[data-date-part="year"]',dateWrap)?.value||'';entry[key]=composeDate(year,month);push();return;}if(e.target.matches('input[type="url"]')){entry[e.target.dataset.careerKey]=e.target.value;push();}});
    document.addEventListener('openprofile:career-draft-change',event=>{
      if(pushing)return;
      const next=M.normalizeCareer(event.detail?.career||bridge.getCareer());
      const changed=Object.keys(renderers).filter(kind=>JSON.stringify(next[kind])!==JSON.stringify(career[kind]));
      career=next;status();changed.forEach(render);
    });
    renderAll();
  }

  // Projects and Publications.
  const configs={
    projects:{normalize:M.normalizeProjects,empty:M.emptyProjects,limit:M.MAX_PROJECTS,label:'Project',newItem:()=>({id:M.newId('project'),title:'',role:'',organization:'',startDate:'',endDate:'',current:false,url:'',description:'',public:false})},
    services:{normalize:M.normalizeServices,empty:M.emptyServices,limit:M.MAX_SERVICES,label:'Service',newItem:()=>({id:M.newId('service'),name:'',description:'',duration:'',priceType:'Not specified',price:'',maxPrice:'',currency:'',priceUnit:'',url:'',public:false})},
    publications:{normalize:M.normalizePublications,empty:M.emptyPublications,limit:M.MAX_PUBLICATIONS,label:'Publication',newItem:()=>({id:M.newId('publication'),title:'',type:'Article',publisher:'',date:'',url:'',description:'',public:false})}
  };
  const states={};
  for(const [kind,cfg] of Object.entries(configs))states[kind]=cfg.normalize(bridge.getExtension(kind)||cfg.empty());
  function structuredVisibility(entry,index,kind){return visibilityButton(entry,index,kind,'extension');}
  function structuredRemove(index,kind,label){return removeButton(index,kind,label,'extension');}
  function rowHTML(kind,e,i){
    const head='<div class="career-entry-head"><strong>'+configs[kind].label+' '+(i+1)+'</strong><div>'+structuredVisibility(e,i,kind)+structuredRemove(i,kind,configs[kind].label.toLowerCase()+' '+(i+1))+'</div></div>';
    if(kind==='projects')return '<article class="career-entry" data-extension-row="projects" data-extension-index="'+i+'">'+head+'<div class="career-grid">'+field('Project title','title',e.title,{placeholder:'OpenProfile'})+field('Your role','role',e.role,{placeholder:'Product lead'})+field('Organization / client','organization',e.organization,{placeholder:'Organization'})+field('Project URL','url',e.url,{type:'url',placeholder:'https://…'})+dateField('Start','startDate',e.startDate)+dateField('End','endDate',e.endDate,{className:e.current?'career-end-hidden':''})+'<label class="career-current"><input type="checkbox" data-entry-key="current" '+(e.current?'checked':'')+'/> <span>Current project</span></label>'+field('Description / outcome','description',e.description,{type:'textarea',className:'career-span-2',placeholder:'What was built, why it mattered, or what changed.'})+'</div><p class="field-error" data-error="project'+i+'" hidden></p></article>';
    if(kind==='services')return '<article class="career-entry" data-extension-row="services" data-extension-index="'+i+'">'+head+'<div class="career-grid">'+field('Name','name',e.name,{placeholder:'Logo design',max:200})+field('Duration','duration',e.duration,{placeholder:'3–4 weeks',max:100})+field('Price type','priceType',e.priceType,{type:'select',options:M.SERVICE_PRICE_TYPES})+(['Fixed price','Starting at','Price range'].includes(e.priceType)?field('Price','price',e.price,{placeholder:'1400',max:30})+(e.priceType==='Price range'?field('Maximum price','maxPrice',e.maxPrice,{placeholder:'2000',max:30}):'')+field('Currency (ISO code)','currency',e.currency,{placeholder:'USD',max:3})+field('Price unit','priceUnit',e.priceUnit,{placeholder:'Per project',max:100}):'')+field('Booking / website URL','url',e.url,{type:'url',max:2000})+field('Description','description',e.description,{type:'textarea',className:'career-span-2'})+'</div><div><button type="button" class="button button-quiet" data-service-move="-1" '+(i===0?'disabled':'')+'>Move up</button> <button type="button" class="button button-quiet" data-service-move="1" '+(i===states.services.items.length-1?'disabled':'')+'>Move down</button></div><p class="field-error" data-error="service'+i+'" hidden></p></article>';
    if(kind==='publications')return '<article class="career-entry" data-extension-row="publications" data-extension-index="'+i+'">'+head+'<div class="career-grid">'+field('Title','title',e.title,{placeholder:'Publication title'})+field('Type','type',e.type,{type:'select',options:M.PUBLICATION_TYPES})+field('Publisher / venue','publisher',e.publisher,{placeholder:'Publisher, journal or venue'})+dateField('Published','date',e.date)+field('Source URL','url',e.url,{type:'url',placeholder:'https://…',className:'career-span-2'})+field('Description','description',e.description,{type:'textarea',className:'career-span-2',placeholder:'Optional context.'})+'</div><p class="field-error" data-error="publication'+i+'" hidden></p></article>';
    return '';
  }
  function pushStructured(kind){return bridge.setExtension(kind,states[kind]);}
  function renderStructured(kind){const state=states[kind],cfg=configs[kind];const enabled=$('[data-extension-enabled="'+kind+'"]');if(enabled)enabled.checked=state.enabled;const list=$('[data-extension-list="'+kind+'"]');if(list)list.innerHTML=state.items.map((e,i)=>rowHTML(kind,e,i)).join('');const count=$('[data-extension-count="'+kind+'"]');if(count)count.textContent=state.items.length+' of '+cfg.limit;const add=$('[data-extension-add="'+kind+'"]');if(add)add.disabled=state.items.length>=cfg.limit;}
  for(const kind of Object.keys(configs))renderStructured(kind);
  document.addEventListener('change',e=>{const toggle=e.target.closest?.('[data-extension-enabled]');if(toggle){const kind=toggle.dataset.extensionEnabled;if(states[kind]){states[kind].enabled=toggle.checked;pushStructured(kind);renderStructured(kind);}return;}const row=e.target.closest?.('[data-extension-row]');if(!row)return;const kind=row.dataset.extensionRow,index=Number(row.dataset.extensionIndex),entry=states[kind]?.items?.[index];if(!entry)return;const dateWrap=e.target.closest('[data-date-key]');if(dateWrap){const key=dateWrap.dataset.dateKey,month=$('[data-date-part="month"]',dateWrap)?.value||'',year=$('[data-date-part="year"]',dateWrap)?.value||'';entry[key]=composeDate(year,month);pushStructured(kind);return;}if(e.target.dataset.entryKey){entry[e.target.dataset.entryKey]=e.target.type==='checkbox'?e.target.checked:e.target.value;if(e.target.dataset.entryKey==='current'&&entry.current){entry.endDate='';renderStructured(kind);}pushStructured(kind);if(kind==='services'&&e.target.dataset.entryKey==='priceType'){renderStructured(kind);$('[data-extension-row="services"][data-extension-index="'+index+'"] [data-entry-key="priceType"]')?.focus();}}});
  document.addEventListener('input',e=>{const row=e.target.closest?.('[data-extension-row]');if(!row||!e.target.dataset.entryKey)return;const kind=row.dataset.extensionRow,index=Number(row.dataset.extensionIndex),entry=states[kind]?.items?.[index];if(!entry)return;entry[e.target.dataset.entryKey]=e.target.value;pushStructured(kind);});
  document.addEventListener('click',e=>{
    const move=e.target.closest?.('[data-service-move]');if(move){const i=Number(move.closest('[data-extension-row]').dataset.extensionIndex),j=i+Number(move.dataset.serviceMove),rows=states.services.items;if(j>=0&&j<rows.length){[rows[i],rows[j]]=[rows[j],rows[i]];pushStructured('services');renderStructured('services');}return;}
    const add=e.target.closest?.('[data-extension-add]');if(add){const kind=add.dataset.extensionAdd,cfg=configs[kind];if(states[kind].items.length<cfg.limit){states[kind].items.push(cfg.newItem());pushStructured(kind);renderStructured(kind);}return;}
    const remove=e.target.closest?.('[data-extension-remove]');if(remove){const kind=remove.dataset.extensionRemove,index=Number(remove.dataset.extensionIndex);states[kind].items.splice(index,1);pushStructured(kind);renderStructured(kind);return;}
    const pub=e.target.closest?.('[data-extension-public]');
    if(pub){
      const kind=pub.dataset.extensionPublic,index=Number(pub.dataset.extensionIndex);
      bridge.toggleEntryVisibility(pub,states[kind].items[index],()=>pushStructured(kind));
    }
  });
})();
