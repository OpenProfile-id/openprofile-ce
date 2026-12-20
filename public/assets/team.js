/* OpenProfile organization Team editor. Public profile suggestions never grant account access. */
(() => {
  'use strict';
  const M=window.OpenProfileModel, bridge=window.OpenProfileEditorBridge;
  const builder=document.querySelector('#team-builder');
  if(!M||!bridge||!builder||bridge.profileType!=='organization')return;
  const $=(selector,root=builder)=>root.querySelector(selector);
  const list=$('[data-team-list]');
  if(!list)return;
  const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const icon=name=>'<svg aria-hidden="true" class="icon" viewBox="0 0 24 24">'+(window.OpenProfileIcons?.[name]||'')+'</svg>';
  const searches=new Map();
  let team=M.normalizeTeam(bridge.getExtension('team')||M.emptyTeam()),pushing=false;
  const queryFor=value=>Array.from(String(value||'').trim().replace(/\s+/g,' ')).slice(0,80).join('');
  const endpoint=(()=>{
    try{
      const value=window.__OPENPROFILE_BOOTSTRAP__?.api?.teamSearch;
      if(!value)return '';
      const url=new URL(value,location.href);
      return url.origin===location.origin&&/^https?:$/.test(url.protocol)?url.href:'';
    }catch(_){return '';}
  })();

  function rowFor(index){return $('[data-team-index="'+index+'"][data-team-row]');}
  function stateFor(id){
    if(!searches.has(id))searches.set(id,{sequence:0,timer:null,controller:null,query:'',results:[],active:-1,open:false});
    return searches.get(id);
  }
  function cancel(id){
    const state=searches.get(id);
    if(!state)return;
    ++state.sequence;
    clearTimeout(state.timer);state.timer=null;
    state.controller?.abort();state.controller=null;
  }
  function cancelAll(){for(const id of searches.keys())cancel(id);searches.clear();}
  function linked(entry){return !!(entry.profileId&&entry.profileHandle&&M.teamProfileURL(entry.profileUrl));}
  function linkageHTML(entry,index){
    if(!linked(entry))return '';
    return '<span>Linked to <a href="'+esc(M.teamProfileURL(entry.profileUrl))+'" target="_blank" rel="noopener noreferrer">/'+esc(entry.profileHandle)+'</a></span><button class="text-button" data-team-unlink="'+index+'" type="button">Unlink profile</button>';
  }
  function rowHTML(entry,index){
    const description='team-help team-status-'+index;
    return '<article class="career-entry team-entry" data-team-row data-team-id="'+esc(entry.id)+'" data-team-index="'+index+'">'
      +'<div class="career-entry-head"><strong>Team member '+(index+1)+'</strong><div>'
      +'<button aria-label="Move team member '+(index+1)+' up" class="icon-button" data-team-move="up" '+(index===0?'disabled ':'')+'title="Move up" type="button"><svg aria-hidden="true" class="icon" viewBox="0 0 24 24"><path d="M12 20V4m-6 6 6-6 6 6"/></svg></button>'
      +'<button aria-label="Move team member '+(index+1)+' down" class="icon-button" data-team-move="down" '+(index===team.items.length-1?'disabled ':'')+'title="Move down" type="button"><svg aria-hidden="true" class="icon" viewBox="0 0 24 24"><path d="M12 4v16m-6-6 6 6 6-6"/></svg></button>'
      +'<button aria-label="Make team member '+(index+1)+' '+(entry.public?'private':'public')+'" aria-pressed="'+String(entry.public)+'" class="visibility-control" data-team-public="'+index+'" type="button">'+icon(entry.public?'eye':'eye-off')+'<span class="visibility-word">'+(entry.public?'public':'private')+'</span></button>'
      +'<button aria-label="Remove team member '+(index+1)+'" class="icon-button" data-team-remove="'+index+'" type="button">'+icon('trash')+'</button></div></div>'
      +'<div class="career-grid team-fields"><div class="career-field team-name-field"><label for="team-name-'+index+'">Name</label>'
      +'<input aria-autocomplete="list" aria-controls="team-options-'+index+'" aria-describedby="'+description+'" aria-expanded="false" autocomplete="off" data-team-description="'+description+'" data-team-key="name" id="team-name-'+index+'" maxlength="160" placeholder="Name or OpenProfile username" role="combobox" type="text" value="'+esc(entry.name)+'"/>'
      +'<div aria-label="Matching public OpenProfile profiles" class="team-suggestions" data-team-options hidden id="team-options-'+index+'" role="listbox"></div>'
      +'<p aria-atomic="true" aria-live="polite" class="team-search-status" data-team-status id="team-status-'+index+'" role="status"></p></div>'
      +'<label class="career-field"><span>Position</span><input data-team-key="position" maxlength="160" placeholder="e.g. Product designer" type="text" value="'+esc(entry.position)+'"/></label></div>'
      +'<div class="team-linked-profile" data-team-linked '+(linked(entry)?'':'hidden')+'>'+linkageHTML(entry,index)+'</div>'
      +'<p class="field-error" data-error="team'+index+'" hidden id="error-team'+index+'"></p></article>';
  }
  function render(focusOverride=null){
    const active=document.activeElement,activeRow=active?.closest?.('[data-team-row]');
    const focused=focusOverride||(activeRow&&list.contains(active)?{id:activeRow.dataset.teamId,key:active.dataset.teamKey,move:active.dataset.teamMove,start:active.selectionStart,end:active.selectionEnd}:null);
    cancelAll();
    list.innerHTML=team.items.map(rowHTML).join('');
    $('[data-team-enabled]').checked=team.enabled;
    $('[data-team-count]').textContent=team.items.length+' of '+M.MAX_TEAM;
    $('[data-team-add]').disabled=team.items.length>=M.MAX_TEAM;
    $('[data-team-empty]').hidden=team.items.length>0;
    const focusedRow=focused&&rowFor(team.items.findIndex(entry=>entry.id===focused.id));
    if(focusedRow&&focused?.key){
      const next=$('[data-team-key="'+focused.key+'"]',focusedRow);
      if(next){next.focus({preventScroll:true});if(typeof focused.start==='number')next.setSelectionRange?.(focused.start,focused.end);}
    }else if(focusedRow&&focused?.move){
      let next=$('[data-team-move="'+focused.move+'"]',focusedRow);
      if(!next||next.disabled)next=$('[data-team-move]:not([disabled])',focusedRow)||$('[data-team-key="name"]',focusedRow);
      next?.focus({preventScroll:true});
    }
  }
  function push(){
    pushing=true;
    try{
      if(bridge.setExtension('team',team)===false){
        team=M.normalizeTeam(bridge.getExtension('team')||M.emptyTeam());render();return false;
      }
      return true;
    }finally{pushing=false;}
  }
  function status(index,message){
    const node=$('[data-team-status]',rowFor(index)||list);
    if(node)node.textContent=message;
  }
  function renderLink(index){
    const entry=team.items[index],node=$('[data-team-linked]',rowFor(index)||list);
    if(!entry||!node)return;
    node.innerHTML=linkageHTML(entry,index);node.hidden=!linked(entry);
  }
  function renderOptions(index){
    const entry=team.items[index],row=rowFor(index);
    if(!entry||!row)return;
    const state=stateFor(entry.id),input=$('[data-team-key="name"]',row),options=$('[data-team-options]',row);
    const open=state.open&&state.results.length>0;
    options.innerHTML=open?state.results.map((result,i)=>'<div aria-selected="'+String(i===state.active)+'" class="team-suggestion" data-team-option="'+i+'" id="team-option-'+index+'-'+i+'" role="option"><span>'+esc(result.name)+'</span><small>/'+esc(result.handle)+'</small></div>').join(''):'';
    options.hidden=!open;
    input.setAttribute('aria-expanded',String(open));
    input.removeAttribute('aria-activedescendant');
    if(open&&state.active>=0){
      const id='team-option-'+index+'-'+state.active;
      input.setAttribute('aria-activedescendant',id);
      document.getElementById(id)?.scrollIntoView?.({block:'nearest'});
    }
  }
  function close(index){
    const entry=team.items[index];if(!entry)return;
    cancel(entry.id);
    const state=stateFor(entry.id);state.open=false;state.active=-1;
    renderOptions(index);status(index,'');
  }
  function closeOthers(index){team.items.forEach((_,i)=>{if(i!==index)close(i);});}
  function current(id,state,sequence,query){
    const index=team.items.findIndex(entry=>entry.id===id);
    return index>=0&&searches.get(id)===state&&state.sequence===sequence&&queryFor(team.items[index].name)===query&&!linked(team.items[index])?index:-1;
  }
  function resultList(body){
    const seen=new Set(),results=[];
    for(const result of Array.isArray(body?.results)?body.results:[]){
      if(!result||typeof result!=='object'||Array.isArray(result))continue;
      const entry=M.normalizeTeam({items:[{id:'suggestion',name:result.name,position:'',profileId:result.profileId,profileHandle:result.handle,profileUrl:result.url}]}).items[0];
      if(!entry||!linked(entry)||!M.single(entry.name)||seen.has(entry.profileId))continue;
      seen.add(entry.profileId);results.push({profileId:entry.profileId,name:entry.name,handle:entry.profileHandle,url:entry.profileUrl});
      if(results.length===8)break;
    }
    return results;
  }
  function search(index,immediate=false){
    const entry=team.items[index];if(!entry)return;
    closeOthers(index);cancel(entry.id);
    const state=stateFor(entry.id),query=queryFor(entry.name),sequence=state.sequence;
    state.query=query;state.results=[];state.active=-1;state.open=false;
    renderOptions(index);
    if(linked(entry)){status(index,'');return;}
    if(Array.from(query).length<2){status(index,query?'Type at least 2 characters to search.':'');return;}
    if(!endpoint){status(index,'Profile search is unavailable. You can still enter a name manually.');return;}
    status(index,'Searching public profiles…');
    const id=entry.id;
    state.timer=setTimeout(async()=>{
      state.timer=null;
      if(current(id,state,sequence,query)<0)return;
      const controller=typeof AbortController==='function'?new AbortController():null;
      state.controller=controller;
      try{
        const url=new URL(endpoint);url.searchParams.set('q',query);
        const response=await fetch(url.href,{credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store',...(controller?{signal:controller.signal}:{})});
        if(!response.ok)throw Object.assign(new Error('Search failed'),{status:response.status});
        const body=await response.json(),next=current(id,state,sequence,query);
        if(next<0)return;
        state.results=resultList(body);state.open=state.results.length>0;
        renderOptions(next);
        status(next,state.results.length?state.results.length+' matching profile'+(state.results.length===1?'':'s')+'. Use the arrow keys to choose.':'No matching public profile. You can keep this name.');
      }catch(error){
        const next=current(id,state,sequence,query);
        if(next<0||error?.name==='AbortError')return;
        state.results=[];state.open=false;renderOptions(next);
        status(next,error?.status===429?'Profile search is busy. You can still enter a name manually.':'Profile search is unavailable. You can still enter a name manually.');
      }finally{if(state.controller===controller)state.controller=null;}
    },immediate?0:280);
  }
  function choose(index,option){
    const entry=team.items[index],result=entry&&stateFor(entry.id).results[option];
    if(!entry||!result)return;
    cancel(entry.id);
    Object.assign(entry,{name:result.name,profileId:result.profileId,profileHandle:result.handle,profileUrl:result.url});
    const state=stateFor(entry.id);state.results=[];state.open=false;state.active=-1;
    const row=rowFor(index);$('[data-team-key="name"]',row).value=entry.name;
    if(!push())return;
    renderOptions(index);renderLink(index);status(index,'Linked to /'+entry.profileHandle+'.');
    $('[data-team-key="position"]',rowFor(index))?.focus();
  }

  builder.addEventListener('input',event=>{
    const input=event.target,row=input.closest?.('[data-team-row]'),key=input.dataset.teamKey;
    if(!row||!['name','position'].includes(key))return;
    const index=Number(row.dataset.teamIndex),entry=team.items[index];if(!entry)return;
    if(entry[key]===input.value)return;
    entry[key]=input.value;
    if(key==='name')Object.assign(entry,{profileId:'',profileHandle:'',profileUrl:''});
    if(!push())return;
    if(key==='name'){
      renderLink(index);
      if(event.isComposing){close(index);status(index,'');}
      else search(index);
    }
  });
  builder.addEventListener('compositionend',event=>{
    if(event.target.dataset.teamKey==='name')search(Number(event.target.closest('[data-team-row]').dataset.teamIndex));
  });
  builder.addEventListener('change',event=>{
    if(event.target.matches('[data-team-enabled]')){team.enabled=event.target.checked;push();}
  });
  // Keep the combobox focused until click selects an option. Pointer down
  // also covers touch/pen; a scroll/cancel gesture must never select a person.
  builder.addEventListener('pointerdown',event=>{if(event.target.closest?.('[data-team-option]'))event.preventDefault();});
  builder.addEventListener('mousedown',event=>{if(event.target.closest?.('[data-team-option]'))event.preventDefault();});
  builder.addEventListener('click',event=>{
    const option=event.target.closest?.('[data-team-option]');
    if(option){choose(Number(option.closest('[data-team-row]').dataset.teamIndex),Number(option.dataset.teamOption));return;}
    const move=event.target.closest?.('[data-team-move]');
    if(move){
      const index=Number(move.closest('[data-team-row]')?.dataset.teamIndex),direction=move.dataset.teamMove;
      const target=index+(direction==='up'?-1:direction==='down'?1:0),entry=team.items[index];
      if(move.disabled||!entry||target===index||target<0||target>=team.items.length)return;
      event.stopPropagation();
      // Invalidate all searches before their indexes change. Focus and data
      // follow the entry's stable ID, never its former position in the list.
      cancelAll();
      team.items.splice(index,1);team.items.splice(target,0,entry);
      if(!push())return;
      render({id:entry.id,move:direction});
      status(target,'Moved to position '+(target+1)+' of '+team.items.length+'.');
      return;
    }
    const add=event.target.closest?.('[data-team-add]');
    if(add){
      if(team.items.length>=M.MAX_TEAM)return;
      team.items.push({id:M.newId('team'),name:'',position:'',public:false,profileId:'',profileHandle:'',profileUrl:''});
      if(!push())return;render();
      requestAnimationFrame(()=>$('#team-name-'+(team.items.length-1))?.focus());return;
    }
    const remove=event.target.closest?.('[data-team-remove]');
    if(remove){
      const index=Number(remove.dataset.teamRemove);if(!team.items[index])return;
      team.items.splice(index,1);if(!push())return;render();
      ($('#team-name-'+Math.min(index,team.items.length-1))||$('[data-team-add]'))?.focus();return;
    }
    const visibility=event.target.closest?.('[data-team-public]');
    if(visibility){
      const index=Number(visibility.dataset.teamPublic);if(!team.items[index])return;
      bridge.toggleEntryVisibility(visibility,team.items[index],push,'team member '+(index+1));
      return;
    }
    const unlink=event.target.closest?.('[data-team-unlink]');
    if(unlink){
      const index=Number(unlink.dataset.teamUnlink),entry=team.items[index];if(!entry)return;
      close(index);Object.assign(entry,{profileId:'',profileHandle:'',profileUrl:''});
      if(!push())return;renderLink(index);status(index,'Profile unlinked. Name and position kept.');
      $('[data-team-key="position"]',rowFor(index))?.focus();
    }
  });
  builder.addEventListener('keydown',event=>{
    const input=event.target;if(input.dataset.teamKey!=='name'||event.isComposing)return;
    const index=Number(input.closest('[data-team-row]').dataset.teamIndex),entry=team.items[index];if(!entry)return;
    const state=stateFor(entry.id);
    if(event.key==='Escape'){
      if(state.open||state.timer||state.controller){event.preventDefault();event.stopPropagation();close(index);status(index,'');}
      return;
    }
    if(event.key==='Enter'&&state.open){event.preventDefault();if(state.active>=0)choose(index,state.active);return;}
    if(!['ArrowDown','ArrowUp'].includes(event.key)&&!(state.open&&['Home','End'].includes(event.key)))return;
    event.preventDefault();
    if(!state.results.length){search(index,true);return;}
    state.open=true;
    state.active=event.key==='Home'?0:event.key==='End'?state.results.length-1:event.key==='ArrowDown'?(state.active+1)%state.results.length:state.active<0?state.results.length-1:(state.active+state.results.length-1)%state.results.length;
    renderOptions(index);
  });
  builder.addEventListener('focusin',event=>{
    if(event.target.dataset.teamKey!=='name')return;
    const index=Number(event.target.closest('[data-team-row]').dataset.teamIndex),entry=team.items[index];
    if(!entry||linked(entry))return;
    const state=stateFor(entry.id);
    if(state.results.length&&state.query===queryFor(entry.name)){closeOthers(index);state.open=true;renderOptions(index);}
    else if(Array.from(queryFor(entry.name)).length>=2&&!state.timer&&!state.controller)search(index);
  });
  builder.addEventListener('focusout',event=>{
    if(event.target.dataset.teamKey!=='name')return;
    const row=event.target.closest('[data-team-row]'),index=Number(row.dataset.teamIndex),id=team.items[index]?.id;
    setTimeout(()=>{
      if(team.items[index]?.id!==id||!row.isConnected)return;
      const options=$('[data-team-options]',row);
      if(document.activeElement!==event.target&&!options.contains(document.activeElement))close(index);
    },0);
  });
  document.addEventListener('click',event=>{if(!builder.contains(event.target))team.items.forEach((_,index)=>close(index));});
  document.addEventListener('openprofile:extensions-draft-change',event=>{
    if(pushing)return;
    const next=M.normalizeTeam(event.detail?.extensions?.team||M.emptyTeam());
    if(JSON.stringify(next)===JSON.stringify(team))return;
    team=next;render();
  });
  window.addEventListener('pagehide',cancelAll);
  render();
})();
