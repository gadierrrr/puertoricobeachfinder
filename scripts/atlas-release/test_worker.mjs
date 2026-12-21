// Only immutable 3D paths should bypass the general purpose cache.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const callbacks={}, origin='https://www.puertoricobeachfinder.com';
const self={location:{origin}, addEventListener:(event,fn)=>callbacks[event]=fn};
vm.runInNewContext(readFileSync('public/sw.js','utf8'),{
  self, URL, console, caches:{match:()=>new Promise(()=>{})}
});
function handled(path){
 let handled=false;
 callbacks.fetch({request:{method:'GET',url:origin+path},respondWith:()=>{handled=true}});
 return handled;
}
for(const file of ['index.html?beach=mar-chiquita','scenes/default/1234567890abcdef.bin','vendor/three.core.min.js']){
 assert(!handled('/3d/pr-20261221-123456789abc/'+file));
}
assert(handled('/assets/test.js'));
assert(handled('/3d/invalid-scope/engine.js'));
console.log('Service worker delegates only versioned Apex requests to HTTP cache');
