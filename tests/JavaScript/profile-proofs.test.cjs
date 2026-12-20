const test=require('node:test');
const assert=require('node:assert/strict');
const M=require('../../public/assets/model.js');
const plain=value=>JSON.parse(JSON.stringify(value));
const iso=time=>new Date(time).toISOString().replace('.000Z','Z').replace(/\.\d{3}Z$/,'Z');
const proof=()=>({id:'a'.repeat(32),kind:'github',subject:'octocat',url:'https://github.com/octocat',verifiedAt:iso(Date.now()-60000),expiresAt:iso(Date.now()+86400000)});
const payload=()=>M.project(M.normalize({...M.empty(),handle:'proof-person'}),{id:'per_proof'});

test('draft JSON cannot create a proof and live evidence does not make Publish perpetually active',()=>{
  const draft=M.normalize({...M.empty(),handle:'proof-person',proofs:[proof()]});
  assert.equal(Object.hasOwn(draft,'proofs'),false);
  const projected=M.project(draft),published=M.withProofs(projected,[proof()]);
  assert.equal(Object.hasOwn(projected,'proofs'),false);
  assert.equal(M.publicProofs(published).length,1);
  assert.equal(M.samePublication(projected,published),true);
  assert.equal(M.publicationState({savedDraft:draft,published,savedAt:'2026-01-01T00:00:00Z'}).reason,'unchanged');
});

test('only current scoped evidence survives all open formats and no LinkedIn URL is inferred',()=>{
  const p={...payload(),proofs:[{...proof(),access_token:'SECRET_TOKEN',details:{email:'SECRET_MAIL'}},{...proof(),kind:'linkedin',subject:'SECRET_SUB',url:'https://linkedin.com/in/SECRET_LINK',label:'Identity verified'},{...proof(),kind:'work_email',subject:'SECRET_MAIL@example.com'},{...proof(),kind:'world_id',subject:'SECRET_WORLD'}]};
  const before=JSON.stringify(p),current=plain(M.publicProofs(p));
  assert.equal(current.length,2);
  assert.equal(current[1].subject,'LinkedIn account');
  assert.equal(Object.hasOwn(current[1],'url'),false);
  for(const [key,value]of Object.entries(M.formats(p))) {
    assert.match(value,/GitHub/,key);
    assert.doesNotMatch(value,/SECRET_|Identity verified/,key);
  }
  assert.equal(JSON.stringify(p),before);
  assert.equal(M.jsonld(p)['op:proofs'][0]['@type'],'op:VerificationEvidence');
  assert.match(M.jscontact(p).notes.proofs.note,/expires /);
});

test('revoked private expired and unknown proofs are excluded while unsafe links are dropped',()=>{
  const p=proof();
  const rows=[{...p,public:false},{...p,status:'revoked'},{...p,expiresAt:'2000-01-01T00:00:00Z'},{...p,verifiedAt:'2100-01-01T00:00:00Z'},{...p,kind:'identity'},{...p,url:'javascript:SECRET_JS'}];
  const current=plain(M.publicProofs({proofs:rows}));
  assert.equal(current.length,1);
  assert.equal(Object.hasOwn(current[0],'url'),false);
  assert.deepEqual(plain(M.publicProofs({proofs:'invalid'})),[]);
  assert.equal(Object.hasOwn(M.withProofs({...payload(),proofs:[p]},[]),'proofs'),false);
});

test('explicit downloads retain allowlisted evidence and omit all provider internals',async()=>{
  const p={...payload(),proofs:[{...proof(),details:{token:'SECRET_TOKEN'}}]};
  for(const format of ['json','jsonld','md','vcf','jscontact']) {
    const result=await M.downloadFormat(p,format);
    const text=typeof result==='string'?result:result.value??result.content??JSON.stringify(result);
    assert.match(text,/GitHub/,format);
    assert.doesNotMatch(text,/SECRET_TOKEN/,format);
  }
});


test('LinkedIn navigation is explicitly self-published and never a verified account URL',()=>{
  const row={...proof(),kind:'linkedin',profileLink:'https://www.linkedin.com/in/public-person/',profileLinkSource:'self_published'};
  const p={...payload(),proofs:[row]},current=M.publicProofs(p)[0];
  assert.equal(current.label,'LinkedIn');
  assert.equal(current.profileLink,row.profileLink);
  assert.equal(current.profileLinkSource,'self_published');
  assert.equal(Object.hasOwn(current,'url'),false);
  assert.equal(Object.hasOwn(M.proofJsonLd(p)[0],'op:url'),false);
  assert.doesNotMatch(M.proofSummary(p),/linkedin\.com/);
  for(const change of [
    {profileLinkSource:'provider'},{profileLinkSource:null},
    ...['http://www.linkedin.com/in/person','https://linkedin.com.attacker.example/in/person','https://www.linkedin.com@attacker.example/in/person','https://attacker@www.linkedin.com/in/person','https://www.linkedin.com:443/in/person','https://www.linkedin.com/in/person?private=SECRET','https://www.linkedin.com/in/person#private','https://www.linkedin.com/in/person\n','https://www.linkedin.com/in/../person','https://www.linkedin.com/in/a%2fb','https://www.linkedin.com/company/person'].map(profileLink=>({profileLink}))
  ]) {
    const result=M.publicProofs({proofs:[{...row,...change}]})[0];
    assert.equal(Object.hasOwn(result,'profileLink'),false,JSON.stringify(change));
    assert.equal(Object.hasOwn(result,'profileLinkSource'),false,JSON.stringify(change));
  }
  assert.equal(M.PROOF_LABELS.github,'GitHub');
});

test('retired work email and affiliation proofs never reach public formats or counterparty links',()=>{
  const rows=[{...proof(),kind:'work_email',subject:'retired-company.example'},{...proof(),kind:'affiliation',subject:'RETIRED_AFFILIATION'},{...proof(),kind:'domain',subject:'RETIRED_DOMAIN.example'}];
  const p={...payload(),proofs:rows};
  assert.deepEqual(plain(M.publicProofs(p)),[]);
  assert.deepEqual(plain(M.proofJsonLd(p)),[]);
  assert.equal(M.proofSummary(p),'');
  for(const [format,value] of Object.entries(M.formats(p))) assert.doesNotMatch(value,/retired-company\.example|RETIRED_AFFILIATION|RETIRED_DOMAIN/,format);
  assert.equal(Object.hasOwn(M.withProofs(payload(),rows),'proofs'),false);
  const reference={profileId:'org_retired',handle:'retired',name:'RETIRED_COUNTERPARTY',url:'https://profiles.example/retired'};
  const result=M.publicProofs({proofs:[{...proof(),organization:reference,person:reference}]})[0];
  assert.equal(Object.hasOwn(result,'organization'),false);
  assert.equal(Object.hasOwn(result,'person'),false);
});

test('ORCID evidence exports only a checksum-valid iD and its exact canonical record link',()=>{
  for(const subject of ['0000-0002-1825-0097','0000-0002-1694-233X']) {
    const row={...proof(),kind:'orcid',subject,url:'https://orcid.org/'+subject,access_token:'SECRET_TOKEN',details:{name:'SECRET_NAME'}};
    const p={...payload(),proofs:[row]},current=M.publicProofs(p)[0];
    assert.equal(current.label,'ORCID');assert.equal(current.subject,subject);assert.equal(current.url,row.url);
    assert.deepEqual(plain(M.proofJsonLd(p)[0]['op:url']),{'@id':row.url});
    for(const [format,text] of Object.entries(M.formats(p))) {
      assert.match(text,/ORCID/,format);assert.ok(text.replace(/\\-/g,'-').replace(/\r\n /g,'').includes(subject),format);assert.doesNotMatch(text,/SECRET_/,format);
    }
    for(const change of [
      {subject:'0000-0002-1825-0098'},{subject:subject+'\n'},{subject:'https://orcid.org/'+subject},
      {subject:'0000-0002-1694-233x'},{url:'https://orcid.org/0000-0001-5109-3700'},
      {url:'https://orcid.org.attacker.example/'+subject},{url:row.url+'?tracking=1'},
      {url:'http://orcid.org/'+subject},{url:null},{public:false},{status:'revoked'},
      {expiresAt:'2000-01-01T00:00:00Z'}
    ])assert.deepEqual(plain(M.publicProofs({proofs:[{...row,...change}]})),[],JSON.stringify(change));
    assert.equal(M.websiteLinkProof({links:[{url:row.url}],proofs:[row]},row.url),null,'Account evidence does not grant a website backlink check.');
    const draft=M.normalize({...M.empty(),proofs:[row]});
    assert.equal(Object.hasOwn(M.project(draft),'proofs'),false);
  }
});


test('website checks match only the exact displayed HTTPS page with conservative origin normalization',()=>{
  const url='https://website.example.org/',row={...proof(),kind:'website',subject:url,url};
  for(const link of ['https://website.example.org',url,'HTTPS://WEBSITE.EXAMPLE.ORG:443/']) {
    const p={...payload(),links:[{url:link}],proofs:[row]};
    assert.equal(M.websiteLinkProof(p,link)?.id,row.id,link);
  }
  for(const link of ['http://website.example.org/','https://www.website.example.org/','https://website.example.org/about','https://website.example.org/?other=1','https://website.example.org/#section','https://website.example.org:8443/','https://name@website.example.org/','https://website.example.org.attacker.com/','https://website.example.org/../','https://website.example.org/\n']) {
    assert.equal(M.websiteLinkProof({links:[{url:link}],proofs:[row]},link),null,link);
  }
  const query='https://website.example.org/about?first=1&second=2',page={...row,subject:query,url:query};
  assert.ok(M.websiteLinkProof({links:[{url:query}],proofs:[page]},query));
  for(const link of ['https://website.example.org/about/','https://website.example.org/About?first=1&second=2','https://website.example.org/about?second=2&first=1'])assert.equal(M.websiteLinkProof({links:[{url:link}],proofs:[page]},link),null,link);
});

test('website markers require live public website evidence and never editable verification flags',()=>{
  const url='https://website.example.org/',row={...proof(),kind:'website',subject:url,url},p={links:[{url,verified:true,verification:row}],verified:true};
  assert.equal(M.websiteLinkProof(p,url),null);
  for(const change of [{kind:'domain'},{kind:'github'},{kind:'linkedin'},{subject:'https://another.example.org/'},{url:'https://another.example.org/'},{expiresAt:'2000-01-01T00:00:00Z'},{status:'revoked'},{status:null},{public:false},{public:null},{public:1},{public:'true'}])assert.equal(M.websiteLinkProof({...p,proofs:[{...row,...change}]},url),null,JSON.stringify(change));
  for(const visibility of [false,null,0,'true'])assert.equal(M.websiteLinkProof({links:[{url,public:visibility}],proofs:[row]},url),null);
  const snapshot={...p,proofs:[row]},before=JSON.stringify(snapshot);
  assert.ok(M.websiteLinkProof(snapshot,url));assert.equal(JSON.stringify(snapshot),before);
  const draft=M.normalize({...M.empty(),handle:'website-person',links:[{url,label:'Website',public:true,verified:true}],proofs:[row]});
  const projected=M.project(draft);assert.equal(M.websiteLinkProof(projected,url),null);assert.equal(Object.hasOwn(projected.links[0],'verified'),false);
});
