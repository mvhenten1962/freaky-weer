// Run from the repository with: node tests/p2000-ui.test.js
const fs=require('node:fs');const path=require('node:path');const vm=require('node:vm');const assert=require('node:assert/strict');
class Node {constructor(){this.children=[];this.dataset={};this.textContent='';this.classList={toggle(){return false;}};}append(...nodes){this.children.push(...nodes)}replaceChildren(...nodes){this.children=nodes;}addEventListener(){}}
const nodes=Object.fromEntries(['clock','date','status','tv','messages'].map(id=>[id,new Node()]));
const document={getElementById:id=>nodes[id],body:new Node(),createElement:()=>new Node(),createDocumentFragment:()=>new Node(),addEventListener(){},hidden:false};
const context=vm.createContext({document,location:{search:'',href:'https://example.test/p2000.php'},URL,URLSearchParams,Intl,Date,AbortController,setInterval(){},setTimeout(){},clearTimeout(){},fetch:()=>new Promise(()=>{})});
const source=fs.readFileSync(path.join(__dirname,'..','p2000.php'),'utf8');
vm.runInContext(source.match(/<script>([\s\S]*?)<\/script>/)[1],context);
const now=new Date().toISOString();
context.feed={status:'live',updatedAt:now,items:[{city:'Rotterdam',time:now,category:'NOT ALLOWED'}, {city:'Schiedam',time:now,discipline:'Brandweer',category:'Wateroverlast',priority:'Spoed'},{city:'Schiedam',time:new Date(Date.now()-7200000).toISOString(),category:'OLD'}]};
vm.runInContext('show(feed)',context);
assert.equal(nodes.messages.children[0].children.length,1);assert.equal(nodes.messages.children[0].children[0].children[0].children[1].textContent,'Wateroverlast');assert.equal(nodes.status.dataset.status,'live');
context.feed={status:'live',updatedAt:now,items:[]};vm.runInContext('show(feed)',context);assert.match(nodes.messages.children[0].textContent,/Geen Schiedamse/);
context.feed={status:'stale',updatedAt:now,items:[]};vm.runInContext('show(feed)',context);assert.equal(nodes.status.dataset.status,'stale');assert.match(nodes.messages.children[0].textContent,/laatst opgehaalde/);
context.feed={status:'unavailable',updatedAt:null,items:[]};vm.runInContext('show(feed)',context);assert.equal(nodes.status.dataset.status,'unavailable');assert.match(nodes.messages.children[0].textContent,/niet beschikbaar/);
console.log('PASS: JS syntax, Schiedam-only rendered data, expiry, live/empty/stale/unavailable states.');
