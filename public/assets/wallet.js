/* OpenProfile Wallet.
 * Public receiving details only. No accounts, keys, balances or transactions.
 * Local syntax/checksum checks do NOT establish ownership or provider availability.
 * All production writes must be independently validated by the backend.
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.OpenProfileWallet = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';
  const MAX_WALLETS = 8;
  const PROVIDERS = Object.freeze({
    paypal: Object.freeze({name:'PayPal', mark:'P', field:'PayPal.Me link', placeholder:'https://www.paypal.com/paypalme/username', hint:'Paste your PayPal.Me profile link. paypal.me links work too.'}),
    revolut: Object.freeze({name:'Revolut', mark:'R', field:'Revolut.me link', placeholder:'https://revolut.me/username', hint:'Paste the Revolut.me link from your Revolut profile.'}),
    bitcoin: Object.freeze({name:'Bitcoin', mark:'BTC', field:'Bitcoin receiving address', placeholder:'Your public BTC address (1…, 3… or bc1…)', hint:'Bitcoin mainnet only. Never enter a seed phrase or private key.'})
  });
  // Small synchronous SHA-256 used ONLY for Base58Check address validation.
  // This is not key generation, signing or custody. Kept local and dependency-free.
  const K = new Uint32Array([
    0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,
    0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,
    0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,
    0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,
    0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,
    0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,
    0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,
    0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2
  ]);
  const rotr = (n, bits) => (n >>> bits) | (n << (32 - bits));
  function sha256(bytes) {
    const length = bytes.length, padded = new Uint8Array(Math.ceil((length + 9) / 64) * 64);
    padded.set(bytes); padded[length] = 128;
    const dv = new DataView(padded.buffer);
    dv.setUint32(padded.length - 8, Math.floor(length / 0x20000000));
    dv.setUint32(padded.length - 4, (length * 8) >>> 0);
    const hash = new Uint32Array([0x6a09e667,0xbb67ae85,0x3c6ef372,0xa54ff53a,0x510e527f,0x9b05688c,0x1f83d9ab,0x5be0cd19]);
    const words = new Uint32Array(64);
    for (let offset=0; offset<padded.length; offset+=64) {
      for (let i=0;i<16;i++) words[i]=dv.getUint32(offset + i*4);
      for (let i=16;i<64;i++) {
        const x=words[i-15], y=words[i-2];
        words[i]=(words[i-16]+(rotr(x,7)^rotr(x,18)^(x>>>3))+words[i-7]+(rotr(y,17)^rotr(y,19)^(y>>>10)))>>>0;
      }
      let [a,b,c,d,e,f,g,h]=hash;
      for (let i=0;i<64;i++) {
        const t1=(h+(rotr(e,6)^rotr(e,11)^rotr(e,25))+((e&f)^(~e&g))+K[i]+words[i])>>>0;
        const t2=((rotr(a,2)^rotr(a,13)^rotr(a,22))+((a&b)^(a&c)^(b&c)))>>>0;
        h=g;g=f;f=e;e=(d+t1)>>>0;d=c;c=b;b=a;a=(t1+t2)>>>0;
      }
      [a,b,c,d,e,f,g,h].forEach((n,i)=>{hash[i]=(hash[i]+n)>>>0;});
    }
    const out = new Uint8Array(32), view = new DataView(out.buffer);
    hash.forEach((n,i)=>view.setUint32(i*4,n)); return out;
  }
  function base58Address(value) {
    if (!/^[13][1-9A-HJ-NP-Za-km-z]{25,34}$/.test(value)) return false;
    const alphabet='123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    let n=0n;
    for(const ch of value)n=n*58n+BigInt(alphabet.indexOf(ch));
    const bytes=[];
    while(n>0n){bytes.unshift(Number(n&255n));n>>=8n;}
    for(const ch of value){if(ch!=='1')break;bytes.unshift(0);}
    if(bytes.length!==25 || ![0,5].includes(bytes[0]))return false;
    const checksum=sha256(sha256(new Uint8Array(bytes.slice(0,21))));
    return bytes.slice(21).every((byte,i)=>byte===checksum[i]);
  }
  function segwitAddress(value) {
    if(value.length>90 || (value!==value.toLowerCase() && value!==value.toUpperCase()))return false;
    const s=value.toLowerCase();
    if(!s.startsWith('bc1'))return false;
    const alphabet='qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    const data=Array.from(s.slice(3),ch=>alphabet.indexOf(ch));
    if(data.length<7 || data.some(n=>n<0))return false;
    // BIP 173/350 polymod over the expanded "bc" HRP and data including checksum.
    const gen=[0x3b6a57b2,0x26508e6d,0x1ea119fa,0x3d4233dd,0x2a1462b3];
    let chk=1;
    for(const v of [3,3,0,2,3,...data]){
      const top=chk>>>25;chk=((chk&0x1ffffff)<<5)^v;
      for(let i=0;i<5;i++)if((top>>>i)&1)chk^=gen[i];
    }
    const payload=data.slice(0,-6), version=payload[0];
    if(version>16 || (chk>>>0)!==(version===0?1:0x2bc830a3))return false;
    let acc=0,bits=0;const program=[];
    for(const v of payload.slice(1)){
      acc=((acc<<5)|v)&0xfff;bits+=5;
      while(bits>=8){bits-=8;program.push((acc>>>bits)&255);}
    }
    if(bits>=5 || ((acc<<(8-bits))&255)!==0)return false;
    return program.length>=2 && program.length<=40 && (version!==0 || [20,32].includes(program.length));
  }
  function bitcoinAddress(value) {
    if(typeof value!=='string')return '';
    const s=value.trim();
    if(base58Address(s))return s; // Base58 is case-sensitive; never rewrite it.
    return segwitAddress(s)?s.toLowerCase():'';
  }
  function parse(provider, value) {
    if(!Object.hasOwn(PROVIDERS,provider) || typeof value!=='string' || value.length>512)return null;
    const raw=value.trim();
    if(provider==='bitcoin'){
      const address=bitcoinAddress(raw);
      return address?{provider,label:'Bitcoin (BTC)',address,currency:'BTC',network:'bitcoin-mainnet'}:null;
    }
    if(!raw || /[\s\\%\u0000-\u001f\u007f-\uffff]/u.test(raw))return null;
    let url;
    try {url=new URL(/^https:\/\//i.test(raw)?raw:'https://'+raw);}catch(_){return null;}
    if(url.protocol!=='https:' || url.username || url.password || url.port || url.search || url.hash)return null;
    let match;
    if(provider==='paypal'){
      if(['paypal.me','www.paypal.me'].includes(url.hostname))match=url.pathname.match(/^\/([A-Za-z0-9]{1,20})\/?$/);
      else if(['paypal.com','www.paypal.com'].includes(url.hostname))match=url.pathname.match(/^\/paypalme\/([A-Za-z0-9]{1,20})\/?$/);
      return match?{provider,label:'PayPal',url:'https://www.paypal.com/paypalme/'+match[1]}:null;
    }
    if(provider==='revolut' && url.hostname==='revolut.me'){
      match=url.pathname.match(/^\/([A-Za-z0-9][A-Za-z0-9_.-]{0,49})\/?$/);
      return match?{provider,label:'Revolut',url:'https://revolut.me/'+match[1]}:null;
    }
    return null;
  }
  function validate(provider, value) {
    if(!Object.hasOwn(PROVIDERS,provider))return 'Choose PayPal, Revolut or Bitcoin.';
    if(typeof value!=='string' || !value.trim())return 'Add a receiving link or address, or remove this entry.';
    if(parse(provider,value))return '';
    return provider==='bitcoin'
      ? 'Enter a valid Bitcoin mainnet receiving address. Check the address and checksum; testnet, seed phrases and private keys are not supported.'
      : provider==='paypal'
      ? 'Use your PayPal.Me profile link, without an amount, query or fragment. For example: https://www.paypal.com/paypalme/username'
      : 'Use your Revolut.me profile link, without an amount, query or fragment. For example: https://revolut.me/username';
  }
  return Object.freeze({MAX_WALLETS,PROVIDERS,parse,validate,bitcoinAddress});
});
