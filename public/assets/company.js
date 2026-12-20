/* OpenProfile company suggestions for personal profiles and Career experience. */
(() => {
  'use strict';
  const M=window.OpenProfileModel,bridge=window.OpenProfileEditorBridge;
  if(!M||!bridge||bridge.profileType!=='person')return;
  const $=(selector,root=document)=>root.querySelector(selector);
  const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const states=new Map();
  const queryFor=value=>Array.from(String(value||'').trim().replace(/\s+/g,' ')).slice(0,80).join('');
  const endpoint=(()=>{
    try{
      const value=window.__OPENPROFILE_BOOTSTRAP__?.api?.organizationSearch;
      if(!value)return '';
      const url=new URL(value,location.href);
      return url.origin===location.origin&&/^https?:$/.test(url.protocol)?url.href:'';
    }catch(_){return '';}
  })();
  let writing=false,suppressFocus=false;

  function keyFor(picker){return picker.dataset.companyPicker==='profile'?'profile':'experience:'+picker.dataset.companyEntry;}
  function stateFor(node){const picker=node?.closest?.('[data-company-picker]');return picker?states.get(keyFor(picker)):null;}
  function read(state){
    const entry=state.key==='profile'?bridge.getDraft():bridge.getCareer().experience.find(entry=>entry.id===state.entryId);
    return entry?{name:entry.organization,profile:M.normalizeOrganizationProfile(entry.organizationProfile)}:null;
  }
  function linked(value){return !!(value&&M.single(value.name)&&M.organizationProfileURL(value.profile));}
  function cancel(state){++state.sequence;clearTimeout(state.timer);state.timer=null;state.controller?.abort();state.controller=null;}
  function status(state,message){const node=$('[data-company-status]',state.picker);if(node)node.textContent=message;}
  function renderLink(state){
    const value=read(state),node=$('[data-company-linked]',state.picker);
    if(!node)return;
    node.hidden=!linked(value);
    node.innerHTML=linked(value)?'<span>Linked to <a href="'+esc(M.organizationProfileURL(value.profile))+'" target="_blank" rel="noopener noreferrer">/'+esc(value.profile.handle)+'</a></span><button class="text-button" data-company-unlink type="button">Unlink company</button>':'';
  }
  function renderOptions(state){
    const options=$('[data-company-options]',state.picker),open=state.open&&state.results.length>0;
    if(!options)return;
    options.innerHTML=open?state.results.map((result,index)=>'<div aria-selected="'+String(index===state.active)+'" class="company-suggestion" data-company-option="'+index+'" id="'+esc(options.id)+'-'+index+'" role="option"><span>'+esc(result.name)+'</span><small>/'+esc(result.handle)+'</small></div>').join(''):'';
    options.hidden=!open;
    state.input.setAttribute('aria-expanded',String(open));
    state.input.removeAttribute('aria-activedescendant');
    if(open&&state.active>=0){
      const id=options.id+'-'+state.active;
      state.input.setAttribute('aria-activedescendant',id);
      document.getElementById(id)?.scrollIntoView?.({block:'nearest'});
    }
  }
  function close(state){cancel(state);state.open=false;state.active=-1;renderOptions(state);status(state,'');}
  function closeOthers(state){for(const other of states.values())if(other!==state)close(other);}
  function sync(){
    const seen=new Set();
    for(const picker of document.querySelectorAll('[data-company-picker]')){
      const input=$('[data-company-input]',picker);if(!input)continue;
      const key=keyFor(picker);seen.add(key);
      let state=states.get(key);
      if(!state){state={key,entryId:picker.dataset.companyEntry||'',picker,input,sequence:0,timer:null,controller:null,query:'',results:[],active:-1,open:false};states.set(key,state);}
      else if(state.picker!==picker){cancel(state);Object.assign(state,{picker,input,query:'',results:[],active:-1,open:false});renderOptions(state);}
      const value=read(state);
      if(!value||linked(value)||(state.query&&state.query!==queryFor(value.name))){if(state.open||state.timer||state.controller)close(state);}
      renderLink(state);
    }
    for(const [key,state] of states){if(!seen.has(key)){cancel(state);states.delete(key);}}
  }
  function current(state,sequence,query){
    const value=read(state);
    return states.get(state.key)===state&&state.input.isConnected&&state.sequence===sequence&&value&&!linked(value)&&queryFor(value.name)===query;
  }
  function resultList(body){
    const seen=new Set(),results=[];
    for(const result of Array.isArray(body?.results)?body.results:[]){
      if(!result||typeof result!=='object'||Array.isArray(result)||typeof result.name!=='string')continue;
      const profile=M.normalizeOrganizationProfile(result),name=Array.from(M.single(result.name)).slice(0,200).join('');
      if(!profile||!name||seen.has(profile.profileId))continue;
      seen.add(profile.profileId);results.push({...profile,name});if(results.length===8)break;
    }
    return results;
  }
  function search(state,immediate=false){
    const value=read(state);if(!value)return;
    closeOthers(state);cancel(state);
    const query=queryFor(value.name),sequence=state.sequence;
    Object.assign(state,{query,results:[],active:-1,open:false});renderOptions(state);
    if(linked(value)){status(state,'');return;}
    if(Array.from(query).length<2){status(state,query?'Type at least 2 characters to search.':'');return;}
    if(!endpoint){status(state,'Company search is unavailable. You can still enter a name manually.');return;}
    status(state,'Searching public companies…');
    state.timer=setTimeout(async()=>{
      state.timer=null;if(!current(state,sequence,query))return;
      const controller=typeof AbortController==='function'?new AbortController():null;state.controller=controller;
      try{
        const url=new URL(endpoint);url.searchParams.set('q',query);
        const response=await fetch(url.href,{credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store',...(controller?{signal:controller.signal}:{})});
        if(!response.ok)throw Object.assign(new Error('Search failed'),{status:response.status});
        const body=await response.json();if(!current(state,sequence,query))return;
        state.results=resultList(body);state.open=state.results.length>0;renderOptions(state);
        status(state,state.results.length?state.results.length+' matching compan'+(state.results.length===1?'y':'ies')+'. Use the arrow keys to choose.':'No matching public company. You can keep this name.');
      }catch(error){
        if(!current(state,sequence,query)||error?.name==='AbortError')return;
        state.results=[];state.open=false;renderOptions(state);
        status(state,error?.status===429?'Company search is busy. You can still enter a name manually.':'Company search is unavailable. You can still enter a name manually.');
      }finally{if(state.controller===controller)state.controller=null;}
    },immediate?0:280);
  }
  function write(state,name,profile){
    writing=true;
    try{
      if(state.key==='profile')return bridge.setOrganization(name,profile)!==false;
      const career=bridge.getCareer(),entry=career.experience.find(entry=>entry.id===state.entryId);if(!entry)return false;
      entry.organization=name;entry.organizationProfile=profile;
      return bridge.setCareer(career)!==false;
    }finally{writing=false;sync();}
  }
  function focus(state){suppressFocus=true;try{state.input.focus({preventScroll:true});}finally{suppressFocus=false;}}
  function choose(state,index){
    const result=state.results[index];if(!result)return;
    const profile=M.normalizeOrganizationProfile(result);if(!profile)return;
    close(state);state.results=[];
    if(!write(state,result.name,profile))return;
    const next=states.get(state.key);if(!next)return;
    focus(next);renderLink(next);status(next,'Linked to /'+profile.handle+'.');
  }

  document.addEventListener('input',event=>{
    if(!event.target.matches?.('[data-company-input]'))return;
    const state=stateFor(event.target);if(!state)return;
    renderLink(state);
    if(event.isComposing){close(state);return;}
    search(state);
  });
  document.addEventListener('compositionend',event=>{if(event.target.matches?.('[data-company-input]')){const state=stateFor(event.target);if(state)search(state);}});
  // Keep the text field focused until click selects; scrolling/cancelled touch
  // gestures never select a company on pointer down.
  document.addEventListener('pointerdown',event=>{if(event.target.closest?.('[data-company-option]'))event.preventDefault();});
  document.addEventListener('mousedown',event=>{if(event.target.closest?.('[data-company-option]'))event.preventDefault();});
  document.addEventListener('click',event=>{
    const option=event.target.closest?.('[data-company-option]');
    if(option){const state=stateFor(option);if(state)choose(state,Number(option.dataset.companyOption));return;}
    const unlink=event.target.closest?.('[data-company-unlink]');
    if(unlink){
      const state=stateFor(unlink),value=state&&read(state);if(!value)return;
      close(state);state.results=[];
      if(!write(state,value.name,null))return;
      const next=states.get(state.key);if(next){focus(next);renderLink(next);status(next,'Company unlinked. Name kept.');}return;
    }
    for(const state of states.values())if(!state.picker.contains(event.target))close(state);
  });
  document.addEventListener('keydown',event=>{
    if(!event.target.matches?.('[data-company-input]')||event.isComposing)return;
    const state=stateFor(event.target);if(!state)return;
    if(event.key==='Escape'){
      if(state.open||state.timer||state.controller){event.preventDefault();event.stopPropagation();close(state);}return;
    }
    if(event.key==='Enter'&&state.open){event.preventDefault();if(state.active>=0)choose(state,state.active);return;}
    if(!['ArrowDown','ArrowUp'].includes(event.key)&&!(state.open&&['Home','End'].includes(event.key)))return;
    event.preventDefault();
    if(!state.results.length){search(state,true);return;}
    state.open=true;state.active=event.key==='Home'?0:event.key==='End'?state.results.length-1:event.key==='ArrowDown'?(state.active+1)%state.results.length:state.active<0?state.results.length-1:(state.active+state.results.length-1)%state.results.length;
    renderOptions(state);
  });
  document.addEventListener('focusin',event=>{
    if(suppressFocus||writing||!event.target.matches?.('[data-company-input]'))return;
    const state=stateFor(event.target),value=state&&read(state);if(!value||linked(value))return;
    if(state.results.length&&state.query===queryFor(value.name)){closeOthers(state);state.open=true;renderOptions(state);}
    else if(Array.from(queryFor(value.name)).length>=2&&!state.timer&&!state.controller)search(state);
  });
  document.addEventListener('focusout',event=>{
    if(!event.target.matches?.('[data-company-input]'))return;
    const state=stateFor(event.target);if(!state)return;
    const input=state.input;
    setTimeout(()=>{
      if(states.get(state.key)!==state||state.input!==input||!input.isConnected)return;
      const options=$('[data-company-options]',state.picker);
      if(document.activeElement!==input&&!options?.contains(document.activeElement))close(state);
    },0);
  });
  document.addEventListener('openprofile:company-fields-change',sync);
  document.addEventListener('openprofile:company-draft-change',sync);
  window.addEventListener('pagehide',()=>{for(const state of states.values())cancel(state);});
  sync();
})();
