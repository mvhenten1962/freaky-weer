// Run from the repository with: node tests/p2000-ui.test.js
const fs=require('node:fs');const path=require('node:path');const vm=require('node:vm');const assert=require('node:assert/strict');
class Node {
 constructor(){this.children=[];this.dataset={};this.textContent='';this.value='';this.hidden=true;let items=new Set();this.classList={contains:x=>items.has(x),toggle:(x,force)=>{let on=force===undefined?!items.has(x):force;if(on)items.add(x);else items.delete(x);return on;}};}
 append(...nodes){this.children.push(...nodes)} replaceChildren(...nodes){this.children=nodes;} addEventListener(){}
 get options(){return this.children;}
}
const source=fs.readFileSync(path.join(__dirname,'..','p2000.php'),'utf8');
const script=new vm.Script(source.match(/<script>([\s\S]*?)<\/script>/)[1]);
function contextFor(query){
 const nodes=Object.fromEntries(['clock','date','status','tv','messages','heading','profile-note','filters','scope','radius','radius-label','radius-field','place'].map(id=>[id,new Node()]));
 nodes.scope.append(new Node(),new Node());
 const document={getElementById:id=>nodes[id],body:new Node(),createElement:()=>new Node(),createDocumentFragment:()=>new Node(),addEventListener(){},hidden:false};
 const location={search:query,href:'https://example.test/p2000.php'+query};
 const context=vm.createContext({document,location,history:{replaceState(){}},URL,URLSearchParams,Intl,Date,AbortController,setInterval(){},setTimeout(){},clearTimeout(){},fetch:()=>new Promise(()=>{})});
 script.runInContext(context);
 return {nodes,context,run:expr=>vm.runInContext(expr,context)};
}
const now=new Date().toISOString();
const item=(extra={})=>({time:now,discipline:'Brandweer',category:'Wateroverlast',priority:'Spoed',...extra});
const fixed=contextFor('?profile=wijkcentrum&scope=radius&city=Rotterdam&lat=52&lon=5&radius=25&tv=1');
assert.equal(fixed.run('filterQuery().toString()'),'profile=wijkcentrum');
assert.equal(fixed.nodes.filters.hidden,true);
assert.equal(fixed.nodes.heading.textContent,'P2000 Schiedam');
fixed.context.feed={status:'live',updatedAt:now,items:[item({city:'Rotterdam'}),item({distanceKm:1}),item({city:'Schiedam'}),item({city:'Schiedam',time:new Date(Date.now()-7200000).toISOString()})]};
fixed.run('show(feed)');
assert.equal(fixed.nodes.messages.children[0].children.length,1);
assert.equal(fixed.nodes.status.dataset.status,'live');
const circle=contextFor('?scope=radius&name=Delft&lat=52.01124&lon=4.35923&radius=5');
assert.equal(circle.run('filterQuery().toString()'),'scope=radius&lat=52.011&lon=4.359&radius=5');
assert.equal(circle.nodes.filters.hidden,false);
assert.equal(circle.nodes.heading.textContent,'P2000 · Delft');
circle.context.feed={status:'live',updatedAt:now,items:[item({distanceKm:3}),item({distanceKm:5}),item({distanceKm:5.1}),item({distanceKm:-1}),item({city:'Delft'})]};
circle.run('show(feed)');assert.equal(circle.nodes.messages.children[0].children.length,2);
assert.match(circle.nodes.messages.children[0].children[0].children[0].children[2].textContent,/3 km/);
const city=contextFor('?scope=city&city=Rotterdam');
city.context.feed={status:'live',updatedAt:now,items:[item({city:'Schiedam'}),item({city:'Rotterdam'})]};city.run('show(feed)');assert.equal(city.nodes.messages.children[0].children.length,1);
city.context.feed={status:'live',updatedAt:now,items:[]};city.run('show(feed)');assert.match(city.nodes.messages.children[0].textContent,/Geen meldingen/);
city.context.feed={status:'partial',updatedAt:now,items:[]};city.run('show(feed)');assert.equal(city.nodes.status.dataset.status,'partial');
city.context.feed={status:'stale',updatedAt:now,items:[]};city.run('show(feed)');assert.equal(city.nodes.status.dataset.status,'stale');assert.match(city.nodes.messages.children[0].textContent,/beschikbare gegevens/);
city.context.feed={status:'unavailable',updatedAt:null,items:[]};city.run('show(feed)');assert.equal(city.nodes.status.dataset.status,'unavailable');assert.match(city.nodes.messages.children[0].textContent,/niet beschikbaar/);
console.log('PASS: locked Schiedam profile, selectable city, radius filter, rounded centre, expiry, partial/stale/offline states.');
