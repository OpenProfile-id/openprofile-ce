/* PGP is a separately published public key, never an automatic verification badge.
 * Raw textarea/file input is memory-only; only an inspected public key is saved.
 */
(() => {
  'use strict';
  const PGP=window.OpenProfilePGP, bridge=window.OpenProfileVerification;
  const form=document.getElementById('pgp-form');if(!form||!PGP||!bridge)return;
  const $=id=>document.getElementById(id),input=$('pgp-armored');
  let busy=false, revision=0, fieldDirty=false, url='', downloadArmor='';
  const escape=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  function error(message){$('pgp-error').textContent=message;$('pgp-error').hidden=!message;if(message)input.setAttribute('aria-invalid','true');else input.removeAttribute('aria-invalid');}
  function render(){
    bridge.setInputDirty(fieldDirty||busy);
    const {pgp:key,hasPublished,pending,unavailable}=bridge.getState();
    for(const id of ['pgp-save','pgp-visibility','pgp-remove'])$(id).disabled=busy||!!pending||unavailable;
    $('pgp-state').textContent=key?'Key added':'No key added';
    $('pgp-key-details').hidden=!key;$('pgp-remove').hidden=!key;
    if(!fieldDirty&&!busy)input.value=key?.armored||'';
    $('pgp-publication-note').textContent=hasPublished?'Your published profile stays unchanged until you publish again.':'Key changes are saved to your draft. Publish your profile to update the shared version.';
    if(!key){if(url)URL.revokeObjectURL(url);url='';downloadArmor='';$('pgp-download').removeAttribute('href');return;}
    $('pgp-fingerprint').textContent=PGP.fingerprintText(key.fingerprint);
    $('pgp-algorithm').textContent=key.algorithm+' · v'+key.version;
    $('pgp-created').textContent=key.createdAt.slice(0,10);
    const ids=$('pgp-userids');ids.replaceChildren();
    for(const uid of key.userIds){const li=document.createElement('li');li.textContent=uid;ids.append(li);}
    if(!key.userIds.length){const li=document.createElement('li');li.textContent='No text identities found. Other metadata may still be embedded.';ids.append(li);}
    const button=$('pgp-visibility');button.setAttribute('aria-pressed',String(key.public));
    button.setAttribute('aria-label',key.public?'Make PGP key private':'Make PGP key public');
    const icon=key.public?'eye':'eye-off';
    button.innerHTML='<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">'+(window.OpenProfileIcons[icon]||'')+'</svg><span class="visibility-word">'+(key.public?'public':'private')+'</span>';
    $('pgp-visibility-help').textContent=key.public?'Included in your public draft, card and exports. Publish to update the shared version.':'Private in your current draft. Publish again to remove it from a previously shared version.';
    if(downloadArmor!==key.armored){if(url)URL.revokeObjectURL(url);url=URL.createObjectURL(new Blob([key.armored],{type:PGP.MIME}));downloadArmor=key.armored;}
    $('pgp-download').href=url;$('pgp-download').download=(window.OpenProfileDemo?.publicDraft().handle||'public-key')+'.asc';
  }
  input.addEventListener('input',()=>{
    revision++;fieldDirty=true;error('');$('pgp-form-status').textContent='Not saved yet.';
    bridge.setInputDirty(true);
    if(/-----BEGIN [^-\r\n]*(PRIVATE|SECRET)[^-\r\n]*-----/i.test(input.value)){
      input.value='';error('Private key input was cleared and was not saved. Paste only your public key.');$('pgp-form-status').textContent='';
    }
  });
  form.addEventListener('submit',async event=>{
    event.preventDefault();if(busy||bridge.getState().pending)return;
    const current=++revision,raw=input.value;
    busy=true;error('');$('pgp-save').disabled=true;$('pgp-save').textContent='Checking key…';
    bridge.setInputDirty(true);
    try{
      const key=await PGP.inspect(raw);
      if(current!==revision){$('pgp-form-status').textContent='The input changed. Save the key again.';return;}
      const existing=bridge.getState().pgp;
      // A different certificate always requires a fresh publication decision.
      if(existing?.armored===key.armored)key.public=existing.public;
      $('pgp-form-status').textContent='Saving key… Waiting for confirmation.';
      if(!await bridge.savePgp(key)){$('pgp-form-status').textContent='No changes saved.';return;}
      if(current!==revision){$('pgp-form-status').textContent='Key saved to draft. Your new input has not been saved.';return;}
      fieldDirty=false;input.value=key.armored;input.scrollTop=0;input.setSelectionRange(0,0);
      $('pgp-form-status').textContent='Key saved to draft.';
      bridge.toast('Public key saved to draft. Your published profile has not changed.');
    }catch(e){
      if(current!==revision)return;
      const message=e instanceof Error?e.message:'This public key could not be read.';
      if(/private|secret/i.test(message)){input.value='';fieldDirty=true;}
      error(message);$('pgp-form-status').textContent='No changes saved.';
    }finally{busy=false;$('pgp-save').disabled=false;$('pgp-save').textContent='Save key to draft';render();}
  });
  $('pgp-upload').addEventListener('click',()=>$('pgp-file').click());
  $('pgp-file').addEventListener('change',async event=>{
    const file=event.target.files?.[0];event.target.value='';if(!file)return;
    const current=++revision;error('');
    bridge.setInputDirty(true);
    try{
      if(file.size>PGP.MAX_BYTES)throw new Error('Use a public key file of 128 KB or less.');
      const value=await file.text();
      // Check before putting uploaded content in the input. Never persist raw data.
      const parsed=PGP.parse(value);
      if(current!==revision)return;
      input.value=parsed.armored;fieldDirty=true;$('pgp-form-status').textContent='File loaded. Save it to your draft.';input.focus();
    }catch(e){if(current!==revision)return;error(e.message||'The file could not be read.');$('pgp-form-status').textContent='No changes saved.';}
    finally{bridge.setInputDirty(fieldDirty||busy);}
  });
  $('pgp-visibility').addEventListener('click',async()=>{
    const key=bridge.getState().pgp;if(!key)return;
    if(key.public){if(await bridge.savePgp({...key,public:false}))bridge.toast('Key set to private in your draft. Publish to update the shared version.');return;}
    bridge.confirm('Make this key public?',
      '<p>The complete key will be included on your card and in public exports, including any embedded identities and other metadata.</p><div class="pgp-disclosure"><strong>Profile privacy switches do not redact a PGP key.</strong><p>Any names and email addresses inside the key can be read, even if those profile fields are private.</p></div>'+
      (key.userIds.length?'<ul class="pgp-confirm-identities">'+key.userIds.map(x=>'<li>'+escape(x)+'</li>').join('')+'</ul>':'')+
      '<p>This does not verify your identity or prove ownership of the key. Your shared profile changes only after publishing.</p>',
      'Make key public',async()=>{
        const current=bridge.getState().pgp;
        if(current?.armored!==key.armored){bridge.toast('The key changed. Review it before making it public.');return;}
        if(await bridge.savePgp({...current,public:true}))bridge.toast('Key included in public draft. Publish when ready.');
      });
  });
  $('pgp-remove').addEventListener('click',()=>bridge.confirm('Remove your PGP key?',
    '<p>The key will be removed from your draft. Publish again to remove it from your shared profile. This does not revoke the key or erase copies already downloaded by others.</p>',
    'Remove key',async()=>{const current=++revision;if(await bridge.savePgp(null)){if(current===revision){fieldDirty=false;input.value='';error('');}$('pgp-form-status').textContent=current===revision?'Key removed from draft.':'Key removed from draft. Your new input has not been saved.';render();}}));
  $('pgp-copy-fingerprint').addEventListener('click',async()=>{
    const key=bridge.getState().pgp;if(!key)return;
    try{await navigator.clipboard.writeText(key.fingerprint);bridge.toast('PGP fingerprint copied.');}
    catch(_){bridge.confirm('Copy fingerprint','<p>Select and copy this fingerprint:</p><code class="pgp-fingerprint">'+escape(PGP.fingerprintText(key.fingerprint))+'</code>','Done',()=>{});}
  });
  document.addEventListener('openprofile:profile-deleted', () => {
    revision++; fieldDirty=false; busy=false; input.value=''; $('pgp-file').value='';
    error(''); $('pgp-form-status').textContent='';
    if(url)URL.revokeObjectURL(url);url='';downloadArmor='';
    $('pgp-fingerprint').textContent='';$('pgp-userids').replaceChildren();
    render();
  });
  document.addEventListener('openprofile:verification-change',render);
  render();
})();
