'use strict';

const assert=require('node:assert/strict');
const {test}=require('node:test');
const V=require('../../public/assets/profile-verification.js');
const base='https://profiles.example';
const proof={id:'a'.repeat(32),kind:'github',label:'GitHub connected',subject:'example',url:'https://github.com/example',status:'verified',public:false,verifiedAt:'2026-12-01T10:00:00Z',expiresAt:'2027-03-01T10:00:00Z'};
const now=Date.parse('2026-12-09T10:00:00Z');

test('verification requests stay on the current origin and missing endpoints stay unavailable',()=>{
  assert.equal(V.localURL('/api/profiles/per_abc/verification',base),base+'/api/profiles/per_abc/verification');
  for(const value of [undefined,null,'','https://outside.example/api','//outside.example/api','javascript:alert(1)','https://name:password@profiles.example/api','/api#secret','/api\n'])assert.equal(V.localURL(value,base),'',String(value));
});

test('provider navigation accepts only the expected HTTPS authorization endpoint',()=>{
  assert.equal(V.authorizationURL('github','https://github.com/login/oauth/authorize?client_id=abc&state=state'),'https://github.com/login/oauth/authorize?client_id=abc&state=state');
  assert.equal(V.authorizationURL('linkedin','https://www.linkedin.com/oauth/v2/authorization?scope=openid'),'https://www.linkedin.com/oauth/v2/authorization?scope=openid');
  assert.equal(V.authorizationURL('orcid','https://orcid.org/oauth/authorize?scope=%2Fauthenticate'),'https://orcid.org/oauth/authorize?scope=%2Fauthenticate');
  for(const value of ['https://sandbox.orcid.org/oauth/authorize','https://orcid.org.evil.example/oauth/authorize','https://orcid.org/oauth/authorize/','https://orcid.org/signin/oauth/authorize','http://orcid.org/oauth/authorize'])assert.equal(V.authorizationURL('orcid',value),'');
  for(const value of ['https://github.com.evil.example/login/oauth/authorize','http://github.com/login/oauth/authorize','https://github.com:444/login/oauth/authorize','https://github.com/login/oauth/authorize#token','https://github.com/login/oauth/authorize/','https://attacker@github.com/login/oauth/authorize','javascript:alert(1)'])assert.equal(V.authorizationURL('github',value),'',value);
  assert.equal(V.authorizationURL('linkedin','https://github.com/login/oauth/authorize'),'');
  assert.equal(V.authorizationURL('unknown','https://github.com/login/oauth/authorize'),'');
});

test('ORCID record navigation requires the authenticated canonical identifier',()=>{
  const orcid={...proof,kind:'orcid',subject:'0000-0002-1825-0097',url:'https://orcid.org/0000-0002-1825-0097'};
  assert.equal(V.normalizeProof(orcid,now).url,orcid.url);
  for(const value of ['https://sandbox.orcid.org/0000-0002-1825-0097','https://orcid.org/0000-0002-9079-593X','https://orcid.org/0000-0002-1825-0097?secret=x','https://orcid.org.evil.example/0000-0002-1825-0097'])assert.equal(V.normalizeProof({...orcid,url:value},now).url,'');
  assert.match(V.callbackMessage('connected','orcid',[V.normalizeProof(orcid,now)]),/^ORCID connected/);
});

test('saved link controls use bounded IDs and never accept raw URLs as a selection',()=>{
  const saved={id:'link-home',label:'Home',url:'https://example.org/about',public:false,checkable:true,evidenceIds:[proof.id,'../bad']};
  assert.deepEqual(V.normalizeSavedLink(saved),{...saved,reason:'',evidenceIds:[proof.id]});
  for(const change of [{id:''},{id:'../bad'},{id:'https://example.org'},{id:'x'.repeat(101)},{checkable:false},{checkable:'true'},{url:'http://example.org'},{url:'javascript:alert(1)'}])assert.equal(V.normalizeSavedLink({...saved,...change}).checkable,false);
  assert.equal(V.normalizeSavedLink({url:'https://example.org'}).checkable,false);
  assert.equal(V.normalizeSavedLink(null),null);
});

test('websites require HTTPS and reject credentials, fragments and custom ports before submission',()=>{
  assert.equal(V.httpsURL('https://example.com/about'),'https://example.com/about');
  for(const value of ['http://example.com','//example.com','https://user:pass@example.com','https://example.com:8443','https://example.com/#fragment','https://example.com\n','javascript:alert(1)',null,'x'.repeat(2050)])assert.equal(V.httpsURL(value),'');
});

test('a provider account ID is never sufficient to link an arbitrary LinkedIn profile',()=>{
  const linkedin=V.normalizeProof({...proof,kind:'linkedin',url:'https://www.linkedin.com/in/someone'},now);
  assert.equal(linkedin.url,'');
  assert.equal(V.normalizeProof({...proof,url:'https://github.com.attacker.example/example'},now).url,'');
  assert.equal(V.normalizeProof({...proof,url:'javascript:alert(1)'},now).url,'');
});

test('LinkedIn links stay explicitly owner-supplied and require a canonical public profile URL',()=>{
  const input={...proof,kind:'linkedin',profileLink:'https://www.linkedin.com/in/example-person/',profileLinkSource:'self_published'};
  const result=V.normalizeProof(input,now);
  assert.equal(result.url,'');
  assert.equal(result.profileLink,input.profileLink);
  assert.equal(result.profileLinkSource,'self_published');
  assert.equal(V.linkedInProfileURL('https://linkedin.com/in/example-person'),'https://linkedin.com/in/example-person');
  for(const change of [
    {profileLinkSource:undefined},{profileLinkSource:'verified'},{profileLinkSource:'draft'},
    {profileLink:'https://www.linkedin.com/company/example'},{profileLink:'https://linkedin.com/in/example?token=x'},
    {profileLink:'https://linkedin.com/in/example#fragment'},{profileLink:'https://linkedin.com:443/in/example'},
    {profileLink:'https://linkedin.com.evil.example/in/example'},{profileLink:'https://someone@linkedin.com/in/example'},
    {profileLink:'https://linkedin.com/in/example/extra'},{profileLink:'https://linkedin.com/in/%65xample'},
    {profileLink:'https://linkedin.com/in/example\n'},{profileLink:'http://linkedin.com/in/example'},
    {profileLink:'javascript:alert(1)'},{profileLink:null},
  ]) {
    const invalid=V.normalizeProof({...input,...change},now);
    assert.equal(invalid.profileLink,undefined,JSON.stringify(change));
    assert.equal(invalid.profileLinkSource,undefined,JSON.stringify(change));
    assert.equal(invalid.url,'');
  }
});

test('proof normalization keeps visibility explicit and expired proofs are never shown as current',()=>{
  assert.equal(V.normalizeProof(proof,now).public,false);
  assert.equal(V.normalizeProof({...proof,public:'true'},now).public,false);
  assert.equal(V.normalizeProof({...proof,public:true},now).public,true);
  assert.equal(V.normalizeProof(proof,Date.parse(proof.expiresAt)).status,'expired');
  assert.equal(V.normalizeProof({...proof,status:'revoked'},now).status,'revoked');
  for(const change of [{id:'../../../bad'},{id:''},{kind:'identity'},{kind:'world_id'},{kind:'work_email'},{kind:'affiliation'},{kind:'domain'},{status:'pending'},{status:'trusted'}])assert.equal(V.normalizeProof({...proof,...change},now),null);
});

test('retired DNS proofs and their TXT challenges never enter active controls',()=>{
  const input={...proof,kind:'domain',challenge:{recordName:'_openprofile.example.com',recordValue:'openprofile-verification=PRIVATE_TOKEN'},details:{token:'PRIVATE_TOKEN'}};
  for(const status of ['pending','verified','expired','revoked'])assert.equal(V.normalizeProof({...input,status},now),null,status);
  const active=V.normalizeProof({...proof,kind:'website',url:'https://example.com/',challenge:input.challenge,details:input.details},now);
  assert.equal(active.challenge,undefined);
  assert.equal(active.details,undefined);
  assert.doesNotMatch(JSON.stringify(active),/PRIVATE_|_openprofile|recordValue/);
});

test('callback messages are fixed text and successful connection requires current server evidence',()=>{
  const active=V.normalizeProof(proof,now);
  assert.match(V.callbackMessage('connected','github',[active]),/^GitHub connected/);
  assert.match(V.callbackMessage('connected','github',[]),/did not produce an active confirmation/);
  assert.match(V.callbackMessage('connected','github',[{...active,status:'expired'}]),/did not produce an active confirmation/);
  assert.match(V.callbackMessage('failed','github',[]),/could not be connected/);
  assert.match(V.callbackMessage('cancelled','github',[]),/cancelled/);
  assert.match(V.callbackMessage('in_use','github',[]),/already connected to another OpenProfile/);
  assert.equal(V.callbackMessage('<img src=x onerror=alert(1)>','github',[]),'');
});

test('callback diagnostics explain fixed failure codes without reflecting arbitrary input',()=>{
  assert.match(V.callbackMessage('failed','linkedin',[],'id_token.issuer_mismatch'),/token issuer/);
  assert.match(V.callbackMessage('failed','linkedin',[],'token_exchange.invalid_client'),/client ID or secret/);
  assert.match(V.callbackMessage('failed','linkedin',[],'id_token.nonce_missing'),/missing its connection check/);
  assert.match(V.callbackMessage('failed','linkedin',[],'signing_keys.request_failed'),/Reference: signing_keys\.request_failed/);
  for(const value of ['token_exchange.PRIVATE_SECRET','PRIVATE_TOKEN.invalid_client','id_token.issuer_mismatch.EXTRA','<script>alert(1)</script>','id_token.toString','id_token.__proto__',null,{}]) {
    const message=V.callbackMessage('failed','linkedin',[],value);
    assert.match(message,/could not be connected/);
    assert.doesNotMatch(message,/PRIVATE_|<script>|Reference:/);
  }
  assert.match(V.callbackMessage('connected','linkedin',[],'token_exchange.invalid_client'),/did not produce an active confirmation/);
  assert.match(V.callbackMessage('cancelled','linkedin',[],'token_exchange.invalid_client'),/cancelled/);
});

test('display strings are bounded Unicode text and cannot contain control characters',()=>{
  assert.equal(V.clean(' x\n\t y\u0000 '),'x   y');
  assert.equal(Array.from(V.clean('😀'.repeat(300))).length,200);
  assert.equal(V.clean({name:'wrong type'}),'');
});

test('hiding or removing existing evidence remains available without publishing new claims',()=>{
  const evidence='/evidence/'+proof.id,affiliation='/affiliations/'+proof.id;
  assert.equal(V.privacyRemoval(evidence,'DELETE'),true);
  assert.equal(V.privacyRemoval(evidence,'PATCH',{public:false}),true);
  assert.equal(V.privacyRemoval(affiliation,'PATCH',{action:'revoke'}),false);
  assert.equal(V.privacyRemoval(affiliation,'PATCH',{action:'decline'}),false);
  assert.equal(V.privacyRemoval(affiliation,'PATCH',{action:'visibility',public:false}),false);
  for(const [path,method,payload] of [[evidence,'PATCH',{public:true}],[evidence,'PATCH',{public:'false'}],[affiliation,'PATCH',{action:'accept'}],[affiliation,'PATCH',{action:'visibility',public:true}],['/github/start','POST',{}],['/domain/check','POST',{id:proof.id}]])assert.equal(V.privacyRemoval(path,method,payload),false);
});

test('retired domain, work email and affiliation metadata never enters active proof controls',()=>{
  for(const kind of ['domain','work_email','affiliation'])assert.equal(V.normalizeProof({...proof,kind,public:true},now),null);
  const active=V.normalizeProof({...proof,organization:{name:'PRIVATE_RETIRED_ORG'},person:{name:'PRIVATE_RETIRED_PERSON'}},now);
  assert.equal(JSON.stringify(active).includes('PRIVATE_RETIRED_'),false);
});
