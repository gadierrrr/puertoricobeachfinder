const $=selector=>document.querySelector(selector);
const params=new URLSearchParams(location.search);
const requested=params.get('beach')||'mar-chiquita';
const es=params.get('lang')==='es', t=(en,sp)=>es?sp:en;
document.documentElement.lang=es?'es':'en';
const icons={
 search:'M17 17l4 4M18 10.5a7.5 7.5 0 1 1-15 0 7.5 7.5 0 1 1 15 0',
 info:'M21.5 12a9.5 9.5 0 1 1-19 0 9.5 9.5 0 1 1 19 0M12 11v5M12 7.7v.2',
 close:'M6 6l12 12M6 18 18 6',next:'M9 5l7 7-7 7',
 overview:'M2 9l10-5 10 5-10 5zM2 13l10 5 10-5M2 17l10 5 10-5',
 closeup:'M3 9V4h5M16 4h5v5M3 15v5h5M16 20h5v-5M9 12h6M12 9v6',
 angle:'M3 18L13 5l8 13zM8 12l4 1 3-3',aerial:'M4 4h16v16H4zM4 12h16M12 4v16',
 sunrise:'M2 18h20M6 21h12M6 15a6 6 0 0 1 12 0M12 2v5M9 5l3-3 3 3M3 8l2 2M21 8l-2 2',
 sun:'M17 12a5 5 0 1 1-10 0 5 5 0 1 1 10 0M12 1v3M12 20v3M1 12h3M20 12h3M4 4l2 2M18 18l2 2M4 20l2-2M18 6l2-2',
 dusk:'M2 18h20M6 21h12M6 15a6 6 0 0 1 12 0M12 2v5M9 4l3 3 3-3M3 8l2 2M21 8l-2 2',
 moon:'M21 14a9.5 9.5 0 0 1-11-11A9.5 9.5 0 1 0 21 14Z',
 plus:'M5 12h14M12 5v14',minus:'M5 12h14',reset:'M3 5v6h6M3 11a9 9 0 1 1 2 7',
 play:'M7 4l12 8-12 8z',pause:'M8 5v14M16 5v14'
};
function icon(name){
 const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
 svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');
 const path=document.createElementNS(svg.namespaceURI,'path');path.setAttribute('d',icons[name]);svg.append(path);return svg;
}
function label(el,name){el.title=name;el.setAttribute('aria-label',name)}
function add(parent,tag,text){
 const el=document.createElement(tag);parent.append(el);if(text)el.textContent=text;return el;
}
function button(parent,name,id,handler,text=false){
 const el=add($(parent),'button');label(el,name);if(id)el.append(icon(id));
 if(text)el.append(name);el.onclick=handler;return el;
}
function select(parent,i){[...$(parent).children].forEach((b,j)=>b.setAttribute('aria-pressed',i===j))}
function clean(str){return str.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().trim()}
const names={checked:t('Corroborated','Corroborada'),changed:t('Updated pin','Pin actualizado'),town:t('Municipality corrected','Municipio corregido'),review:t('Check location','Revisar ubicación'),prior:t('Prior review','Revisión anterior'),approved:t('Location details','Ver ubicación')};
const short=t('Aerial','Aérea');
let rows=[],current,scene,engine,filter=0,paused=matchMedia('(prefers-reduced-motion: reduce)').matches;
const url=new URL(location.href);
function navigate(slug,lang=es?'es':'en'){
 url.searchParams.set('beach',slug);url.searchParams.set('lang',lang);
 if(url.href===location.href)$('#list').close();else location.assign(url);
}
$('#lang').textContent=t('ES','EN');label($('#lang'),t('Español','English'));
$('#lang').onclick=()=>navigate(current.slug,t('es','en'));
$('#browse').prepend(icon('search'));$('#info').append(icon('info'));
label($('#info'),t('Location and sources','Ubicación y fuentes'));
$('#info').onclick=$('#status').onclick=()=>{if(scene)details()};
for(const d of document.querySelectorAll('dialog')){
 const b=d.querySelector('.close');b.append(icon('close'));label(b,t('Close','Cerrar'));b.onclick=()=>d.close();
 d.onclick=e=>{if(e.target===d){
  const r=d.getBoundingClientRect();
  if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)d.close();
 }};
}
$('#list h2').textContent=t('Explore the coast','Explora la costa');
const search=$('#search');search.placeholder=t('Beach or municipality','Playa o municipio');label(search,search.placeholder);
search.oninput=results;
function results(){
 const box=$('#results');box.replaceChildren();
 const q=clean(search.value);
 for(const r of rows){
  if(!clean(r.name+' '+r.municipality+' '+r.slug).includes(q))continue;
  if(filter===1&&!['changed','town'].includes(r.status)||filter===2&&!['review','prior'].includes(r.status)||filter===3&&r.mode==='3d')continue;
  const b=button('#results',r.name,null,()=>navigate(r.slug));
  if(r.mode!=='missing'){
   const img=add(b,'img');img.loading='lazy';img.alt='';img.src='./scenes/'+r.slug+'/thumb.webp';
  }else add(b,'i');
  const title=add(b,'span',r.name);
  add(title,'small',[r.municipality,r.mode==='3d'?'3D':r.mode==='aerial'?short:'',r.status==='approved'?'':names[r.status]].filter(Boolean).join(' · '));
  b.append(icon('next'));
 }
 if(!box.childElementCount)add(box,'p',t('No matching beaches.','No se encontraron playas.'));
 box.scrollTop=0;
}
$('#browse').onclick=()=>{$('#list').showModal();results();search.focus()};
function details(){
 const d=$('#about'),a=$('article');a.replaceChildren();$('#about h2').textContent=current.name;
 const point=(lat,lon)=>lat.toFixed(6)+', '+lon.toFixed(6);
 const link=(url,value)=>{const l=add(a,'a',value);l.target='_blank';l.rel='noopener noreferrer';l.href=url;add(a,'br')};
 add(a,'strong',scene.municipality+' · '+point(scene.lat,scene.lon));
 if(scene.status!=='approved'){
  add(a,'p',t('Review preview. This pin may mark an access point or landmark. Do not use it for navigation.','Vista de revisión. El pin puede marcar un acceso o un punto de interés. No lo uses para navegar.'));
  if(scene.before)add(a,'small',t('Previous','Anterior')+' · '+scene.before.municipality+' · '+point(scene.before.lat,scene.before.lng));
  if(scene.reason)add(a,'p',(es?'Nota de revisión en inglés · ':'')+scene.reason);
  if(scene.shore_m!=null)add(a,'small',t('Mapped NOAA shoreline','Costa según NOAA')+' · '+Math.round(scene.shore_m)+' m');
  for(const [i,s] of (scene.sources||[]).entries())if(/^https?:\/\//.test(s))link(s,(i+1)+' · '+new URL(s).hostname);
  add(a,'hr');
 }
 if(engine)add(a,'p',t('Drag to orbit. Scroll or pinch to zoom. Water and lighting are simulated. The scene shows land elevation, not ocean depth.','Arrastra para girar. Pellizca para acercar. El agua y la luz son simuladas. Solo se representa la elevación del terreno.'));
 const years=[...new Set(scene.imagery.map(i=>i.date?.slice(0,4)).filter(Boolean))].join(', ');
 if(scene.imagery.length)add(a,'small',t('Aerial imagery','Imágenes aéreas')+' · '+years+' · 768 × 576 m');
 if(engine)add(a,'small',scene.terrain_source);
 if(scene.imagery.some(i=>i.url.includes('2018')))link('https://www.fisheries.noaa.gov/inport/item/54911','NOAA · JALBTCX / FEMA');
 if(scene.imagery.some(i=>i.url.includes('NAIP')))link('https://www.fisheries.noaa.gov/inport/item/69789','USDA · NAIP');
 if(engine)link('https://www.fisheries.noaa.gov/inport/item/'+(scene.terrain_source.includes('D24')?'80279':scene.terrain_source.includes('8654')?'55314':'60105'),'USGS · 3DEP');
 link('./scenes/'+current.slug+'/scene.json',t('Scene data and source tiles','Datos y archivos de origen'));
 d.showModal();
}
function setPause(){
 const b=$('#pause');b.replaceChildren(icon(paused?'play':'pause'));
 label(b,paused?t('Play waves','Activar olas'):t('Pause waves','Pausar olas'));
}
function controls(){
 const views=t(['Overview','Close up','Angle','Aerial'],['General','Detalle','Ángulo','Aérea']);
 views.forEach((v,i)=>button('#views',v,['overview','closeup','angle','aerial'][i],()=>{engine.go(i);select('#views',i)},true));
 t(['Morning','Day','Sunset','Night'],['Mañana','Día','Atardecer','Noche']).forEach((v,i)=>button('#lights',v,['sunrise','sun','dusk','moon'][i],()=>{engine.light(i);select('#lights',i)}));
 select('#views',0);select('#lights',1);
 button('#adjust',t('Zoom in','Acercar'),'plus',()=>engine.zoom(.8));
 button('#adjust',t('Zoom out','Alejar'),'minus',()=>engine.zoom(1.25));
 button('#adjust',t('Reset view','Restablecer vista'),'reset',()=>{engine.reset();select('#views',0)});
 if(scene.water){button('#adjust','','pause',()=>{paused=!paused;engine.pause(paused);setPause()}).id='pause';setPause()}
}
async function get(path){const r=await fetch(path);if(!r.ok)throw Error(path);return r.json()}
function fallback(){
 engine?.dispose();engine=null;
 const frame=$('#frame');frame.replaceChildren();$('#adjust').hidden=$('footer').hidden=true;
 if(scene.mode!=='missing'){
  const im=add(frame,'img');im.alt=current.name;im.src='./scenes/'+current.slug+'/aerial.webp';
  $('#format').textContent=scene.mode==='3d'?t('Aerial · 3D unavailable','Aérea · Sin 3D'):short;
  $('#loading').hidden=true;
 }else{
  $('#format').textContent=t('No coverage','Sin cobertura');
  $('#loading').textContent=t('No usable imagery at this pin. Choose another beach above.','Sin imágenes en este punto. Selecciona otra playa.');
 }
}
async function show(){
 const loading=$('#loading');loading.textContent=t('Preparing the view…','Preparando la vista…');
 rows=await get('./catalog.json');rows.sort((a,b)=>a.name.localeCompare(b.name,'es'));
 current=rows.find(x=>x.slug===requested);
 if(!current&&params.has('beach')){
  $('#directory').textContent=t('Select a beach','Elegir playa');$('#lang').hidden=$('#info').hidden=true;
  loading.textContent=t('This beach is not in this release. Choose another beach.','Esta playa no está en esta versión. Elige otra playa.');
  return;
 }
 current=current||rows[0];
 if(!current)throw Error('Empty catalog');
 $('#directory').textContent=t('Explore '+rows.length+' beaches',rows.length+' playas');
 const groups=t(['All','Corrected','To review','No 3D'],['Todas','Corregidas','Por revisar','Sin 3D']);
 if(rows.some(x=>x.status!=='approved'))groups.forEach((v,i)=>button('#filters',v,null,()=>{filter=i;select('#filters',i);results()},true));
 select('#filters',0);
 const base='./scenes/'+current.slug+'/';
 document.title=current.name+' · Puerto Rico Beach Finder';
 const h=$('h1');h.textContent=current.name;h.classList.toggle('long',current.name.length>22);
 const towns={Anasco:'Añasco',Rincon:'Rincón',Manati:'Manatí',Loiza:'Loíza',Mayaguez:'Mayagüez',Guanica:'Guánica',Catano:'Cataño',Penuelas:'Peñuelas',Canovanas:'Canóvanas','Rio Grande':'Río Grande'};
 $('#place').textContent=towns[current.municipality]||current.municipality;
 $('#format').textContent='3D';
 $('#status').textContent=names[current.status]||t('Location details','Ubicación');
 $('#status').classList.toggle('review',['prior','review'].includes(current.status));
 $('#status').append(icon('next'));
 $('#hud').hidden=false;
 const file=get(base+'scene.json');
 if(current.mode==='3d'){
  // Start downloads while the scene metadata and shader modules are in flight.
  for(const path of [base+'aerial.webp',base+'ground.png','./sea.webp']){
   const el=document.createElement('link');el.rel='preload';el.as='fetch';
   el.crossOrigin='anonymous';el.href=path;document.head.append(el);
  }
 }
 const runtime=current.mode==='3d'?import('./engine.js').catch(()=>null):null;
 scene=await file;
 if(scene.slug!==current.slug||scene.mode!==current.mode)throw Error('Catalog mismatch');
 if(!runtime)return fallback();
 try{
  const canvas=add($('#frame'),'canvas');label(canvas,current.name+' 3D');
  engine=await (await runtime).mount(canvas,scene,base);
  performance.mark('atlas-full-frame');
  loading.hidden=true;controls();
  canvas.addEventListener('sceneerror',fallback,{once:true});canvas.addEventListener('webglcontextlost',fallback,{once:true});
 }catch(e){console.warn(e);fallback()}
}
document.addEventListener('keydown',e=>{
 if(document.querySelector('dialog[open]')||e.metaKey||e.ctrlKey||e.altKey)return;
 if(e.key==='/'){e.preventDefault();$('#browse').click()}
 if(engine&&(e.key==='+'||e.key==='-'))engine.zoom(e.key==='+'?.8:1.25);
});
show().catch(e=>{console.error(e);$('#loading').textContent=t('Could not load this location. Try another beach.','No se pudo cargar. Prueba otra playa.')});
