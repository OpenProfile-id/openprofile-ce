'use strict';
const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const {resolve}=require('node:path');
const vm=require('node:vm');
const M=require('../../public/assets/model.js');
const script=readFileSync(resolve(__dirname,'../../public/assets/proofs.js'),'utf8');

// Small browser contract harness: run the production controller, including
// native summary toggles, bubbling focus/pointer events and a manual top layer.
function page({ssr=false,model=true,hover=true,popover=true,width=1024,height=768}={}) {
  const clock={now:Date.now()},timers=new Map();let sequence=0,document,window;
  const schedule=(fn,delay=0)=>{timers.set(++sequence,{fn,at:clock.now+delay});return sequence;};
  function advance(ms=0){clock.now+=ms;let count=0;for(;;){const next=[...timers].find(([,t])=>t.at<=clock.now);if(!next)break;if(++count>100)throw Error('Runaway timers');timers.delete(next[0]);next[1].fn();}}
  class Element {
    constructor(tag){this.tagName=tag.toUpperCase();this.children=[];this.attributes={};this.dataset={};this.listeners={};this.className='';this.hidden=false;this._text='';this._popoverOpen=false;this._rect=null;this.style={setProperty(name,value){this[name]=value;},removeProperty(name){delete this[name];}};this.classList={add:(...names)=>{this.className=[...new Set([...this.className.split(' '),...names])].filter(Boolean).join(' ');},remove:(...names)=>{this.className=this.className.split(' ').filter(x=>!names.includes(x)).join(' ');},contains:name=>this.className.split(' ').includes(name),toggle:(name,on)=>{if(on===undefined)on=!this.classList.contains(name);if(on)this.classList.add(name);else this.classList.remove(name);return on;}};}
    get ownerDocument(){return document;}
    get parentNode(){return this.parentElement;}
    get isConnected(){return this===document||!!this.parentElement?.isConnected;}
    get id(){return this.getAttribute('id')||'';}set id(value){this.setAttribute('id',value);}
    get textContent(){return this._text+this.children.map(x=>x.textContent).join('');}set textContent(value){this.replaceChildren();this._text=String(value);}
    setAttribute(name,value){if(name==='open'){this.open=true;return;}this.attributes[name]=String(value);if(name==='class')this.className=String(value);if(name.startsWith('data-'))this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())]=String(value);}
    getAttribute(name){if(name==='class')return this.className;if(name.startsWith('data-'))return this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())]??null;return this.attributes[name]??null;}
    hasAttribute(name){return this.getAttribute(name)!==null;}
    removeAttribute(name){if(name==='open'){this.open=false;return;}delete this.attributes[name];if(name.startsWith('data-'))delete this.dataset[name.slice(5).replace(/-([a-z])/g,(_,x)=>x.toUpperCase())];}
    get open(){return 'open' in this.attributes;}set open(value){const old=this.open;if(value)this.attributes.open='';else delete this.attributes.open;if(old!==!!value){if(this._toggleTask)timers.delete(this._toggleTask);this._toggleTask=schedule(()=>{this._toggleTask=null;this.dispatchEvent({type:'toggle',oldState:old?'open':'closed',newState:this.open?'open':'closed',bubbles:false});});}}
    set href(value){this.setAttribute('href',value);}get href(){return this.getAttribute('href');}
    append(...nodes){for(const node of nodes){node.remove();node.parentElement=this;this.children.push(node);}}
    replaceChildren(...nodes){for(const child of this.children)child.parentElement=null;this.children=[];this._text='';this.append(...nodes);}
    remove(){if(this.parentElement)this.parentElement.children=this.parentElement.children.filter(x=>x!==this);this.parentElement=null;}
    before(node){const index=this.parentElement.children.indexOf(this);node.remove();node.parentElement=this.parentElement;this.parentElement.children.splice(index,0,node);}
    after(node){const index=this.parentElement.children.indexOf(this);node.remove();node.parentElement=this.parentElement;this.parentElement.children.splice(index+1,0,node);}
    contains(node){return node===this||this.children.some(x=>x.contains(node));}
    matches(selector){return selector.split(',').some(raw=>{let s=raw.trim();if(s===':popover-open')return this._popoverOpen;if(s===':hover')return !!this._hover;if(s.startsWith(':scope > '))s=s.slice(9);const tag=/^[a-z][a-z0-9-]*/i.exec(s)?.[0];if(tag&&this.tagName!==tag.toUpperCase())return false;for(const m of s.matchAll(/\.([\w-]+)/g))if(!this.classList.contains(m[1]))return false;for(const m of s.matchAll(/\[([^=\]]+)(?:="([^"]*)"|'([^']*)'|=([^\]]+))?\]/g)){const v=this.getAttribute(m[1]),expected=m[2]??m[3]??m[4];if(expected===undefined?v===null:v!==expected)return false;}if(s[0]==='#')return this.id===s.slice(1);return !!tag||s.startsWith('.')||s.startsWith('[');});}
    closest(selector){for(let el=this;el;el=el.parentElement)if(el.matches(selector))return el;return null;}
    querySelectorAll(selector){const direct=selector.startsWith(':scope > ');return this.children.flatMap(x=>[...(x.matches(selector)?[x]:[]),...(direct?[]:x.querySelectorAll(selector))]);}
    querySelector(selector){return this.querySelectorAll(selector)[0]||null;}
    addEventListener(type,fn,options){(this.listeners[type]??=[]).push({fn,capture:options===true||!!options?.capture,once:!!options?.once});}
    removeEventListener(type,fn){this.listeners[type]=(this.listeners[type]||[]).filter(x=>x.fn!==fn);}
    dispatchEvent(input){const event={bubbles:!['pointerenter','pointerleave','mouseenter','mouseleave','toggle'].includes(input.type),defaultPrevented:false,preventDefault(){this.defaultPrevented=true;},stopPropagation(){this.stopped=true;},...input};event.target??=this;const path=[];for(let el=this;el;el=el.parentElement)path.push(el);event.composedPath=()=>path;const run=(el,capture)=>{event.currentTarget=el;for(const listener of [...el.listeners[event.type]||[]])if(listener.capture===capture){listener.fn(event);if(listener.once)el.removeEventListener(event.type,listener.fn);}};for(const el of [...path].reverse()){run(el,true);if(event.stopped)break;}if(!event.stopped)for(const el of path){run(el,false);if(event.stopped||!event.bubbles)break;}if(event.type==='click'&&!event.defaultPrevented&&this.tagName==='SUMMARY')this.parentElement.open=!this.parentElement.open;return !event.defaultPrevented;}
    focus(){const previous=document.activeElement;if(previous===this)return;document.activeElement=this;previous?.dispatchEvent({type:'focusout',relatedTarget:this});this.dispatchEvent({type:'focusin',relatedTarget:previous});}
    getBoundingClientRect(){const base=this._rect||{left:100,top:100,width:100,height:34};let rect={...base};if(this.classList.contains('card-proof-content')){rect.width=Math.min(320,width-24);rect.height=180;if(this.style.width)rect.width=parseFloat(this.style.width)||rect.width;if(this.style.maxHeight)rect.height=Math.min(rect.height,parseFloat(this.style.maxHeight)||rect.height);if(this.style.left)rect.left=parseFloat(this.style.left)||0;if(this.style.top)rect.top=parseFloat(this.style.top)||0;}return {...rect,right:rect.left+rect.width,bottom:rect.top+rect.height,x:rect.left,y:rect.top};}
    get offsetWidth(){return this.getBoundingClientRect().width;}get offsetHeight(){return this.getBoundingClientRect().height;}
    get clientWidth(){return this===document?.documentElement?width:this.offsetWidth;}get clientHeight(){return this===document?.documentElement?height:this.offsetHeight;}
    showPopover(){this._popoverOpen=true;this.dispatchEvent({type:'toggle',newState:'open',bubbles:false});}
    hidePopover(){this._popoverOpen=false;this.dispatchEvent({type:'toggle',newState:'closed',bubbles:false});}
  }
  if(!popover){delete Element.prototype.showPopover;delete Element.prototype.hidePopover;}
  document=new Element('document');document.documentElement=new Element('html');document.body=new Element('body');document.append(document.documentElement);document.documentElement.append(document.body);document.activeElement=document.body;document.createElement=tag=>new Element(tag);document.getElementById=id=>document.querySelector('#'+id);document.hidden=false;
  window=new Element('window');window.innerWidth=width;window.innerHeight=height;window.matchMedia=()=>({matches:hover,addEventListener(){}});window.requestAnimationFrame=fn=>schedule(fn);window.cancelAnimationFrame=id=>timers.delete(id);
  const article=new Element('article');article.className='profile-card';article._rect={left:20,top:20,width:width-40,height:height+400};const header=new Element('div');header.className='card-header';article.append(header);document.body.append(article);
  const date=time=>new Date(time).toISOString().replace(/\.\d{3}Z$/,'Z');
  const proofs=[{id:'a'.repeat(32),kind:'github',subject:'octocat',url:'https://github.com/octocat',verifiedAt:date(clock.now-60000),expiresAt:date(clock.now+3600000)},{id:'b'.repeat(32),kind:'orcid',subject:'0000-0002-1694-233X',url:'https://orcid.org/0000-0002-1694-233X',verifiedAt:date(clock.now-60000),expiresAt:date(clock.now+3600000)}];
  const payload={...M.project(M.normalize({...M.empty(),handle:'hover-person'})),proofs};
  if(ssr){const container=new Element('div');container.className='card-proofs';container.setAttribute('data-card-proofs','');header.append(container);for(const proof of proofs){const detail=new Element('details');detail.className='card-proof';detail.dataset.proofKind=proof.kind;detail.dataset.proofExpires=proof.expiresAt;const summary=new Element('summary');summary.className='card-proof-label';summary.textContent=proof.kind;const panel=new Element('div');panel.className='card-proof-content';const link=new Element('a');link.className='card-proof-subject';link.href=proof.url;link.textContent=proof.subject;panel.append(link);detail.append(summary,panel);container.append(detail);}}
  if(model)window.OpenProfileModel=M;
  vm.runInNewContext(script,{window,document,HTMLElement:Element,Element,Date:class extends Date{static now(){return clock.now;}},setTimeout:schedule,clearTimeout:id=>timers.delete(id),requestAnimationFrame:window.requestAnimationFrame,cancelAnimationFrame:window.cancelAnimationFrame,console});
  if(!ssr)window.OpenProfileProofs.mount(article,payload);
  advance();
  const badges=()=>article.querySelectorAll('.card-proof');
  const parts=badge=>({badge,summary:badge.querySelector('summary'),panel:badge.querySelector('.card-proof-content'),link:badge.querySelector('a')});
  const fire=(el,type,options={})=>{if(type==='pointerenter'||type==='mouseenter')el._hover=true;if(type==='pointerleave'||type==='mouseleave')el._hover=false;el.dispatchEvent({type,pointerType:'mouse',...options});advance();};
  return {window,document,article,header,clock,timers,advance,badges,parts,fire,payload};
}

test('server-rendered proofs open a single hover layer and keep it reachable across the pointer gap',()=>{
  const view=page({ssr:true,model:false}),first=view.parts(view.badges()[0]),second=view.parts(view.badges()[1]);
  const originalParent=first.panel.parentElement;
  view.fire(first.badge,'pointerenter');
  assert.equal(first.badge.open,true);assert.equal(first.panel._popoverOpen,true);
  assert.equal(first.summary.getAttribute('aria-controls'),first.panel.id);
  assert.equal(first.summary.getAttribute('aria-expanded'),'true');
  assert.equal(first.panel.parentElement,originalParent,'The account link remains in its proof in DOM order.');
  view.fire(first.badge,'pointerleave');view.advance(80);
  assert.equal(first.panel._popoverOpen,true,'The pointer can cross the gap without losing the layer.');
  view.fire(first.panel,'pointerenter');view.advance(250);
  assert.equal(first.panel._popoverOpen,true);
  view.fire(first.panel,'pointerleave',{relatedTarget:first.summary});view.advance(250);
  assert.equal(first.panel._popoverOpen,true,'Returning from the panel to its badge stays within the same hover interaction.');
  view.fire(second.badge,'pointerenter');
  assert.equal(first.badge.open,false);assert.equal(first.panel._popoverOpen,false);
  assert.equal(second.badge.open,true);assert.equal(second.panel._popoverOpen,true);
  view.fire(second.badge,'pointerleave');view.advance(300);
  assert.equal(second.panel._popoverOpen,false);
  assert.equal(second.summary.getAttribute('aria-expanded'),'false');
});

test('touch uses an explicit tap and outside pointer presses dismiss without activating the account link',()=>{
  const view=page({hover:false}),{badge,summary,panel,link}=view.parts(view.badges()[0]);
  view.fire(badge,'pointerenter',{pointerType:'touch'});assert.equal(badge.open,false);
  view.fire(summary,'pointerdown',{pointerType:'touch'});summary.focus();view.advance();
  assert.equal(badge.open,false,'Pointer-induced focus must not consume the first tap by opening before the click.');
  view.fire(summary,'click',{pointerType:'touch'});assert.equal(badge.open,true);assert.equal(panel._popoverOpen,true);
  view.fire(link,'pointerdown',{pointerType:'touch'});assert.equal(panel._popoverOpen,true,'Interacting with the account link must not close its own layer.');
  view.fire(view.document.body,'pointerdown',{pointerType:'touch'});
  assert.equal(badge.open,false);assert.equal(panel._popoverOpen,false);
  view.fire(summary,'click',{pointerType:'touch'});assert.equal(badge.open,true);
  view.fire(summary,'click',{pointerType:'touch'});assert.equal(badge.open,false);
  view.fire(summary,'click',{pointerType:'touch'});assert.equal(badge.open,true);
  view.fire(view.window,'blur');
  assert.equal(badge.open,false);assert.equal(panel._popoverOpen,false,'Leaving the browser window dismisses the layer.');
});

test('keyboard focus reaches the account link, Escape dismisses, and focus can leave normally',()=>{
  const view=page(),{badge,summary,panel,link}=view.parts(view.badges()[0]);
  summary.focus();view.advance();assert.equal(badge.open,true);
  link.focus();view.advance();assert.equal(panel._popoverOpen,true);
  view.fire(link,'keydown',{key:'Escape'});assert.equal(badge.open,false);assert.equal(panel._popoverOpen,false);
  assert.equal(view.document.activeElement,summary);
  view.advance(300);assert.equal(badge.open,false,'Returning focus after Escape must not immediately reopen the layer.');
  view.document.body.focus();view.advance();summary.focus();view.advance();assert.equal(badge.open,true);
  view.document.body.focus();view.advance(300);assert.equal(badge.open,false);
});

test('a layer near the viewport edge stays inside the usable screen and can open above its trigger',()=>{
  const view=page({width:320,height:480}),{badge,summary,panel}=view.parts(view.badges()[0]);
  summary._rect={left:245,top:430,width:65,height:34};badge._rect=summary._rect;
  view.fire(badge,'pointerenter');
  const rect=panel.getBoundingClientRect();
  assert.ok(rect.left>=0&&rect.right<=320,JSON.stringify(rect));
  assert.ok(rect.top>=0&&rect.bottom<=480,JSON.stringify(rect));
  assert.ok(rect.bottom<=summary.getBoundingClientRect().top,'With no room below, the layer opens above the badge.');
  let measurements=0;const anchorBounds=summary.getBoundingClientRect.bind(summary);
  summary.getBoundingClientRect=()=>{measurements++;return anchorBounds();};
  view.fire(panel,'scroll');
  assert.equal(measurements,0,'Scrolling the panel must not recompute its maximum height and disturb the reading position.');
  assert.equal(panel._popoverOpen,true);
  view.fire(view.window,'resize');
  assert.ok(measurements>0,'Viewport changes still reposition the layer.');
  measurements=0;
  summary._rect={...summary._rect,top:-90};
  view.fire(view.document,'scroll');
  assert.ok(measurements>0,'Scrolling the page still checks the anchor position.');
  assert.equal(badge.open,false,'Scrolling the anchor off screen also dismisses the floating layer.');
});

test('browsers without the Popover API retain hover, tap and keyboard disclosure',()=>{
  const view=page({ssr:true,model:false,popover:false}),{badge,summary,panel}=view.parts(view.badges()[0]);
  assert.equal(panel.hasAttribute('popover'),false);
  view.fire(badge,'pointerenter');assert.equal(badge.open,true);
  view.fire(badge,'pointerleave');view.advance(300);assert.equal(badge.open,false);
  view.fire(summary,'click',{pointerType:'touch'});assert.equal(badge.open,true);
  view.fire(view.document.body,'pointerdown');assert.equal(badge.open,false);
  summary.focus();view.advance();assert.equal(badge.open,true);
  view.fire(summary,'keydown',{key:'Escape'});assert.equal(badge.open,false);
});

test('expiry and remount remove an open layer along with its evidence while preserving authored content',()=>{
  for(const operation of ['expiry','remount']){
    const view=page(),{badge,panel}=view.parts(view.badges()[0]);
    view.fire(badge,'pointerenter');assert.equal(panel._popoverOpen,true);
    if(operation==='expiry')view.advance(3600100);
    else view.window.OpenProfileProofs.mount(view.article,{...view.payload,proofs:[]});
    view.advance();
    assert.equal(panel._popoverOpen,false,operation);assert.equal(badge.isConnected,false,operation);
    assert.equal(view.article.querySelector('[data-card-proofs]').hidden,true,operation);
    assert.equal(view.header.isConnected,true);
  }
});
