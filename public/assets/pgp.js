/* OpenProfile PGP public-key import.
 * Bounded structural inspection ONLY. No signature, expiry, revocation, identity
 * or ownership verification. Fingerprints use the browser's Web Crypto API
 * (RFC 9580 §5.5.4); no crypto library, keyserver or CDN is contacted.
 * Reject secret packets even when disguised inside PUBLIC KEY armor.
 * Production must repeat validation with a maintained OpenPGP implementation.
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.OpenProfilePGP = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';
  const MAX_BYTES = 128 * 1024;
  const BEGIN = '-----BEGIN PGP PUBLIC KEY BLOCK-----', END = '-----END PGP PUBLIC KEY BLOCK-----';
  const MIME = 'application/pgp-keys';
  const ALG = {1:'RSA',2:'RSA (encryption)',3:'RSA (signing)',16:'ElGamal',17:'DSA',18:'ECDH',19:'ECDSA',22:'Ed25519 (legacy)',25:'X25519',26:'X448',27:'Ed25519',28:'Ed448'};
  const ALLOWED = new Set([2,6,10,12,13,14,17]);
  const safeString = value => String(value ?? '').replace(/[\u0000-\u001f\u007f]/g,' ').trim();
  const hex = bytes => Array.from(bytes, b => b.toString(16).padStart(2,'0')).join('').toUpperCase();
  const fail = message => { throw new Error(message); };
  function base64(bytes) {
    let raw=''; for (const b of bytes) raw += String.fromCharCode(b);
    return btoa(raw);
  }
  function decode64(text) {
    if(!text || text.length % 4 || !/^[A-Za-z0-9+/]+={0,2}$/.test(text))fail('The key contains invalid Base64 data. Export the public key again.');
    const raw=atob(text), bytes=Uint8Array.from(raw,c=>c.charCodeAt(0));
    if(base64(bytes)!==text)fail('The key contains invalid Base64 padding.');
    return bytes;
  }
  function crc24(bytes) {
    let crc=0xb704ce;
    for(const b of bytes){crc^=b<<16;for(let n=0;n<8;n++){crc<<=1;if(crc&0x1000000)crc^=0x1864cfb;}}
    return Uint8Array.of((crc>>>16)&255,(crc>>>8)&255,crc&255);
  }
  const uint = (b,p,n) => {
    if(p+n>b.length)fail('The public key is incomplete.');
    let v=0; for(let i=0;i<n;i++)v=v*256+b[p+i]; return v;
  };
  function keyInfo(body, primary=false) {
    if(body.length<7)fail('The public-key packet is incomplete.');
    const version=body[0], algorithm=body[5];
    if(![4,6].includes(version))fail('Use a version 4 or version 6 OpenPGP public key.');
    if(!Object.hasOwn(ALG,algorithm))fail('This public-key algorithm is not supported by this importer.');
    if(primary && [2,16,18,25,26].includes(algorithm))fail('Import the complete public key, including its signing primary key.');
    if(version===6 && [2,3,16,17,22].includes(algorithm))fail('This algorithm is not supported in a version 6 key.');
    let pos=version===6?10:6;
    if(version===6 && uint(body,6,4)!==body.length-10)fail('Unexpected data after the public-key material. Private keys cannot be imported.');
    function mpi(){const bits=uint(body,pos,2);pos+=2;const n=Math.ceil(bits/8);if(!bits||pos+n>body.length)fail('Invalid public-key parameters.');pos+=n;return bits;}
    let bits=null;
    if([1,2,3].includes(algorithm)){bits=mpi();mpi();}
    else if(algorithm===16){bits=mpi();mpi();mpi();}
    else if(algorithm===17){bits=mpi();mpi();mpi();mpi();}
    else if([18,19,22].includes(algorithm)){
      const n=body[pos++];if(!n||n===255||pos+n>body.length)fail('Invalid elliptic-curve parameters.');pos+=n;mpi();
      if(algorithm===18){const k=body[pos++];if(!k||pos+k>body.length)fail('Invalid key-derivation parameters.');pos+=k;}
    } else {pos += ({25:32,26:56,27:32,28:57})[algorithm];}
    if(pos!==body.length)fail('Unexpected data in the public-key packet. Export only the public key.');
    const createdAt=new Date(uint(body,1,4)*1000).toISOString();
    return {version,algorithm:ALG[algorithm]+(bits?' '+bits:''),createdAt};
  }
  function packets(bytes) {
    let pos=0, count=0; const list=[];
    while(pos<bytes.length){
      if(++count>256)fail('This key contains too many packets. Export a smaller public key.');
      const header=bytes[pos++];if(!(header&128))fail('Invalid OpenPGP packet header.');
      let tag,length;
      if(header&64){
        tag=header&63;const first=uint(bytes,pos++,1);
        if(first<192)length=first;
        else if(first<224){length=((first-192)<<8)+uint(bytes,pos++,1)+192;}
        else if(first===255){length=uint(bytes,pos,4);pos+=4;}
        else fail('Partial packet lengths are not supported. Export a standard armored public key.');
      }else{
        tag=(header>>2)&15;const kind=header&3;
        if(kind===3)fail('Indeterminate packet lengths are not supported. Export the public key again.');
        const n=[1,2,4][kind];length=uint(bytes,pos,n);pos+=n;
      }
      if([5,7].includes(tag))fail('Private key material detected. Only public keys are accepted.');
      if(!ALLOWED.has(tag))fail('This file is not a standalone OpenPGP public key.');
      if(!length||length>MAX_BYTES||pos+length>bytes.length)fail('The public key is truncated or has an invalid packet length.');
      list.push({tag,body:bytes.slice(pos,pos+length)});pos+=length;
    }
    if(list[0]?.tag!==6 || list.filter(p=>p.tag===6).length!==1)fail('Import exactly one public key, including its primary key.');
    return list;
  }
  function parse(input) {
    if(typeof input!=='string'||!input.trim())fail('Paste an armored public key or choose an .asc file.');
    if(input.length>MAX_BYTES)fail('Use a public key file of 128 KB or less.');
    if(/-----BEGIN [^-\r\n]*(?:PRIVATE|SECRET)[^-\r\n]*-----/i.test(input))fail('Private keys are never accepted. Export and paste only your PUBLIC key.');
    const s=input.replace(/^\uFEFF/,'').replace(/\r\n?/g,'\n').trim();
    if(!/^[\x09\x0a\x20-\x7e]+$/.test(s))fail('Use an ASCII-armored public key (.asc), not a binary key file.');
    if(!s.startsWith(BEGIN+'\n')||!s.endsWith('\n'+END) || s.split(BEGIN).length!==2 || s.split(END).length!==2)fail('Paste one complete block from BEGIN PGP PUBLIC KEY BLOCK to END PGP PUBLIC KEY BLOCK.');
    const lines=s.slice(BEGIN.length+1,-END.length-1).split('\n');
    while(lines.length && lines[0].trim()){
      if(!/^(Version|Comment|Charset|Hash):[\x20-\x7e]*$/.test(lines[0]))fail('Invalid public-key armor header.');
      lines.shift();
    }
    if(!lines.length)fail('The public key is missing its encoded data.');
    while(lines.length&&!lines[0].trim())lines.shift();
    while(lines.length&&!lines.at(-1).trim())lines.pop();
    let checksum='';if(/^=[A-Za-z0-9+/]{4}$/.test(lines.at(-1)||''))checksum=lines.pop().slice(1);
    if(lines.some(l=>!l.trim()||!/^[A-Za-z0-9+/]+={0,2}$/.test(l.trim())))fail('Invalid encoded key data.');
    const bytes=decode64(lines.map(l=>l.trim()).join(''));
    if(checksum && base64(crc24(bytes))!==checksum)fail('The public-key checksum does not match. Export the public key again.');
    const list=packets(bytes),info=keyInfo(list[0].body,true);
    for(const p of list.filter(p=>p.tag===14))keyInfo(p.body);
    // We check envelope/packet structure, NOT self-signatures or key validity.
    const userIds=list.filter(p=>p.tag===13).map(p=>safeString(new TextDecoder('utf-8',{fatal:true}).decode(p.body)));
    if(userIds.length>32 || userIds.some(x=>x.length>2048))fail('This key has too many or excessively long embedded identities.');
    if(!list.some(p=>p.tag===2))fail('Import a complete public-key certificate, including its signatures.');
    const body64=base64(bytes),canonical=BEGIN+'\n\n'+body64.match(/.{1,64}/g).join('\n')+(info.version===4&&checksum?'\n='+checksum:'')+'\n'+END+'\n';
    return {armored:canonical,...info,userIds,primaryBody:list[0].body};
  }
  async function inspect(input) {
    const key=parse(input),body=key.primaryBody;
    const subtle=globalThis.crypto?.subtle;
    if(!subtle)fail('Fingerprint calculation needs HTTPS or localhost.');
    const prefix=key.version===4?Uint8Array.of(0x99,body.length>>>8,body.length&255):Uint8Array.of(0x9b,(body.length>>>24)&255,(body.length>>>16)&255,(body.length>>>8)&255,body.length&255);
    if(key.version===4&&body.length>65535)fail('The primary public-key packet is too large.');
    const data=new Uint8Array(prefix.length+body.length);data.set(prefix);data.set(body,prefix.length);
    const fingerprint=hex(new Uint8Array(await subtle.digest(key.version===4?'SHA-1':'SHA-256',data)));
    delete key.primaryBody;
    return {...key,fingerprint,public:false};
  }
  function normalize(record) {
    if(!record || typeof record!=='object')return null;
    try{
      const parsed=parse(record.armored);
      const fingerprint=typeof record.fingerprint==='string'?record.fingerprint.toUpperCase():'';
      if(!(parsed.version===4?/^[A-F0-9]{40}$/:/^[A-F0-9]{64}$/).test(fingerprint))return null;
      delete parsed.primaryBody;
      return {...parsed,fingerprint,public:record.public===true};
    }catch(_){return null;}
  }
  function publicRecord(record) {const k=normalize(record);if(!k||!k.public)return null;delete k.public;return k;}
  function fromPayload(payload) {return publicRecord({...payload?.pgp,public:true});}
  function dataURI(key){return 'data:'+MIME+';base64,'+base64(new TextEncoder().encode(key.armored));}
  function fingerprintText(value){return (String(value).match(/.{1,4}/g)||[]).join(' ');}
  return {MAX_BYTES,MIME,parse,inspect,normalize,publicRecord,fromPayload,dataURI,fingerprintText};
});
