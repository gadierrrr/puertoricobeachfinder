import {guide} from './guides.js';
const runtime=import('./engine.js');
runtime.catch(()=>{});
let firstVisual=0,interactive=0,complete=0,origin=0,busy=false,next;
const $=selector=>document.querySelector(selector);
const params=new URLSearchParams(location.search),debug=params.get('debug')==='1';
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
const towns={Anasco:'Añasco',Rincon:'Rincón',Manati:'Manatí',Loiza:'Loíza',Mayaguez:'Mayagüez',Guanica:'Guánica',Catano:'Cataño',Penuelas:'Peñuelas',Canovanas:'Canóvanas','Rio Grande':'Río Grande'};
const town=row=>towns[row.municipality]||row.municipality;
const rows=[...atlasRows].sort((a,b)=>a.name.localeCompare(b.name,'es')||town(a).localeCompare(town(b),'es'));
const queries=rows.map(row=>clean([row.name,town(row),row.slug,row.aliases].flat().join(' ')));
let current=firstBeach,engine,paused=matchMedia('(prefers-reduced-motion: reduce)').matches;
// frameElement is null for a foreign parent. Its src keeps the original guide
// even when changing language reloads the frame on a different beach.
const embedded=!!window.frameElement && location.origin!=='null' && parent.location.origin===location.origin;
const initial=embedded && atlasBySlug.get(new URL(window.frameElement.src||location.href).searchParams.get('beach')) || firstBeach;
const events=new Set(['apex:ready','apex:loaded','apex:fallback','apex:change','apex:close','apex:reload']);
let leaving=false;
function notify(type,row=current){
 // A late ready/full event from the outgoing document must not hide the parent exit.
 if(leaving && type!=='apex:close')return;
 if(!embedded || !row || !events.has(type))return;
 const message={type,slug:row.slug};
 if(type==='apex:reload')message.lang=t('es','en');
 parent.postMessage(message,location.origin);
}
const back=$('#closeViewer'),link=$('#guide');
$('#brand').hidden=embedded;
back.hidden=!embedded;
if(embedded){
 back.prepend(icon('close'));
 back.onclick=()=>notify('apex:close',current||initial);
 link.target='_top';
}
link.append(t('Beach guide','Guía de playa'),icon('next'));
function navigation(row){
 const original=row===initial;
 if(embedded){
  const text=original?t('Back to guide','Volver a la guía'):t('Close 3D','Cerrar 3D');
  label(back,text);back.querySelector('span').textContent=text;
 }
 link.hidden=!row || (embedded && original);
 if(!row){link.removeAttribute('href');return}
 link.href=t('/beach/','/es/playa/')+encodeURIComponent(row.slug);
 label(link,t('Beach guide','Guía de playa')+' · '+row.name);
}
function navigate(row){
 if(dialogs)$('#list').close();
 if(row===current&&!busy)return;
 const url=new URL(location.href);
 url.searchParams.set('beach',row.slug);
 // A scene selection must not add a step to the parent modal's Back history.
 if(embedded)history.replaceState(null,'',url);
 else history.pushState(null,'',url);
 show(row);
}
addEventListener('popstate',()=>show(requestedBeach()));
$('#lang').textContent=t('ES','EN');label($('#lang'),t('Español','English'));
$('#lang').onclick=()=>{
 if(embedded){
  notify('apex:reload',requestedBeach()||current||initial);
  leaving=true;
  return;
 }
 const url=new URL(location.href);
 url.searchParams.set('lang',t('es','en'));
 location.assign(url);
};
$('#directory').textContent=t('Explore '+rows.length+' beaches',rows.length+' playas');
// The guide's ordinary href also serves browsers without native dialogs.
// Keep the standalone scene and localized guide link usable in those browsers.
const dialogs=typeof $('#list').showModal==='function' && typeof $('#list').close==='function';
if(!dialogs)$('#browse').hidden=$('#status').hidden=true;
$('#browse').prepend(icon('search'));$('#info').append(icon('info'));
label($('#info'),t('Location and sources','Ubicación y fuentes'));
if(dialogs)$('#info').onclick=$('#status').onclick=()=>{if(current)details(current)};
for(const d of document.querySelectorAll('dialog')){
 if(!dialogs){d.hidden=true;continue}
 const b=d.querySelector('.close');b.append(icon('close'));label(b,t('Close','Cerrar'));b.onclick=()=>d.close();
 d.onclick=e=>{if(e.target===d){
  const r=d.getBoundingClientRect();
  if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)d.close();
 }};
}
$('#list h2').textContent=t('Explore the coast','Explora la costa');
const search=$('#search'),box=$('#results');
search.placeholder=t('Beach or municipality','Playa o municipio');label(search,search.placeholder);
// A directory may contain hundreds of beaches. Only load thumbnails near its scroll window.
const thumbs='IntersectionObserver' in window?new IntersectionObserver(entries=>{
 for(const {target,isIntersecting} of entries)if(isIntersecting&&target.isConnected){
  thumbs.unobserve(target);target.src=target.dataset.src;
 }
},{root:box,rootMargin:'90px'}):null;
function results(){
 thumbs?.disconnect();box.replaceChildren();
 const q=clean(search.value);
 rows.forEach((row,i)=>{
  if(!queries[i].includes(q))return;
  const b=button('#results',row.name,null,()=>navigate(row));
  const img=add(b,'img');img.alt='';img.decoding='async';
  img.dataset.src=scenePath(row)+'thumb.webp';
  if(thumbs)thumbs.observe(img);else{img.loading='lazy';img.src=img.dataset.src}
  const title=add(b,'span',row.name);
  add(title,'small',town(row));b.append(icon('next'));
 });
 if(!box.childElementCount)add(box,'p',t('No matching beaches.','No se encontraron playas.'));
 box.scrollTop=0;
}
search.oninput=results;
$('#list').onclose=()=>thumbs?.disconnect();
if(dialogs)$('#browse').onclick=()=>{search.value='';$('#list').showModal();results();search.focus()};

async function details(row){
 const d=$('#about'),a=$('article');
 const path=scenePath(row)+'scene.json';
 $('#about h2').textContent=row.name;a.replaceChildren();
 add(a,'strong',town(row)+' · '+row.lat.toFixed(6)+', '+row.lon.toFixed(6));
 const overview=add(a,'p');overview.hidden=true;
 if(debug&&complete){
  const dl=add(a,'dl');
  for(const [n,v] of [[t('Preview','Vista previa'),firstVisual],[t('Controls','Controles'),interactive],[t('Full 3D','3D completo'),complete]]){
   const c=add(dl,'div');add(c,'dt',n);add(c,'dd',v?Math.round(v)+' ms':'—');
  }
  add(a,'small',t('GPU completion · ','Finalización de GPU · ')+(row.bytes/1e6).toFixed(2)+' MB '+t('scene data','de escena'));
 }
 add(a,'p',t('The marker identifies the beach. Check local signs for public access. Historical aerial photos may differ from current conditions.','El marcador indica la playa. Consulta los letreros para encontrar el acceso público. Las fotos aéreas históricas pueden diferir de las condiciones actuales.'));
 if(engine)add(a,'p',t('Drag to orbit. Scroll or pinch to zoom. Lighting, waves, vegetation and buildings are simulated. The terrain shows land elevation only.','Arrastra para girar. Pellizca para acercar. La luz, el oleaje, la vegetación y los edificios son simulados. El terreno solo muestra la elevación terrestre.'));
 const sources=add(a,'div',t('Loading sources…','Cargando fuentes…'));
 if(!d.open)d.showModal();
 const link=(url,value)=>{
  if(!url)return;
  const l=add(sources,'a',value);l.target='_blank';l.rel='noopener noreferrer';l.href=url;add(sources,'br');
 };
 try{
  const response=await fetch(path);
  if(!response.ok)throw Error();
  const scene=await response.json();
  if(scene.slug!==row.slug)throw Error();
  const copy=scene.description?.[t('en','es')];
  if(copy){overview.textContent=copy;overview.hidden=false}
  sources.replaceChildren();
  const images=scene.imagery||[];
  const years=[...new Set(images.map(i=>i.date?.slice(0,4)).filter(Boolean))].join(', ');
  if(images.length)add(sources,'small',[t('Aerial imagery','Imágenes aéreas'),years,'768 × 576 m'].filter(Boolean).join(' · '));
  if(scene.focus?.resolution)add(sources,'small',Math.round(scene.focus.resolution*1000)/10+' cm/px · '+t('shoreline detail','detalle de costa'));
  if(scene.animation_mask&&row.slug==='crash-boat-beach')add(sources,'small',t('The surf edge and docks were visually aligned to the 2018 photograph.','Se ajustó el oleaje al muelle y la costa de la foto de 2018.'));
  if(scene.animation_mask&&row.slug!=='crash-boat-beach')add(sources,'small',t('The pool and surf outlines follow the July 2018 aerial photo. They are approximate.','Los contornos de la poza y el oleaje se estimaron a partir de la foto aérea de julio de 2018.'));
  if(scene.lidar?.missing_tiles?.length)add(sources,'small',t('The lidar survey has gaps. Some structures or trees may be missing.','Hay lagunas en la cobertura lídar. Pueden faltar edificios o árboles.'));
  if(scene.detail?.crowns||scene.detail?.roof_sections)add(sources,'small',(scene.detail.crowns||0).toLocaleString()+' '+t('estimated crowns','copas estimadas')+' · '+(scene.detail.roof_sections||0)+' '+t('roof sections','secciones de techo'));
  if(scene.terrain_source)add(sources,'small',scene.terrain_source);
  const noaa=(id,name)=>link('https://www.fisheries.noaa.gov/inport/item/'+id,name);
  if(images.some(i=>/2018_FEMA|PuertoRico_2018_8633/i.test(i.url)))noaa('54911','NOAA · JALBTCX / FEMA');
  if(scene.imagery_metadata_url?.endsWith('/69789')||images.some(i=>/NAIP/i.test(i.url)))noaa('69789','USDA · NAIP');
  if(scene.terrain_source?.includes('3DEP'))noaa(scene.terrain_source.includes('D24')?'80279':scene.terrain_source.includes('8654')?'55314':'60105','USGS · 3DEP');
  if(scene.imagery_metadata_url?.endsWith('/72657')||scene.focus?.resolution===.25)noaa('72657','NOAA · NGS 2019');
  if(scene.lidar?.catalog?.startsWith('https://'))link(scene.lidar.catalog,'USGS · NOAA Digital Coast · lidar');
  if(scene.lidar?.license_url?.startsWith('https://')){
   const license=scene.lidar.license_url.includes('/by/1.0/')?'CC BY 1.0 · ':'';
   link(scene.lidar.license_url,license+t('License for derived heights','Licencia de las alturas derivadas'));
  }
  link(path,t('Scene data and source tiles','Datos y archivos de origen'));
 }catch{sources.textContent=t('Sources are temporarily unavailable.','Las fuentes no están disponibles.')}
}
function setPause(){
 const b=$('#pause');b.replaceChildren(icon(paused?'play':'pause'));
 label(b,paused?t('Play waves','Activar olas'):t('Pause waves','Pausar olas'));
}
function controls(){
 for(const s of ['#views','#lights','#adjust'])$(s).replaceChildren();
 const views=t(['Overview','Close up','Angle','Aerial'],['General','Detalle','Ángulo','Aérea']);
 views.forEach((v,i)=>button('#views',v,['overview','closeup','angle','aerial'][i],()=>{view(i)},true));
 t(['Morning','Day','Sunset','Night'],['Mañana','Día','Atardecer','Noche']).forEach((v,i)=>button('#lights',v,['sunrise','sun','dusk','moon'][i],()=>{engine.light(i);select('#lights',i)}));
 select('#views',0);select('#lights',1);
 button('#adjust',t('Zoom in','Acercar'),'plus',()=>engine.zoom(.8));
 button('#adjust',t('Zoom out','Alejar'),'minus',()=>engine.zoom(1.25));
 button('#adjust',t('Reset view','Restablecer vista'),'reset',()=>{view(0)});
 if(current.water){button('#adjust','','pause',()=>{paused=!paused;engine.pause(paused);setPause()}).id='pause';setPause()}
}
const cameraTour=[
 ['Explore the shoreline','Explora la costa'],
 ['Look closely at the shoreline in the aerial photo.','Observa la orilla de cerca en la foto aérea.'],
 ['From the side, compare the height of the land with the water.','Desde un lado, observa la altura del terreno junto al agua.'],
 ['From above, trace the shoreline in both directions.','Desde arriba, sigue la orilla en ambas direcciones.']
];
let stop=0;
function view(i){
 stop=i;engine?.go(i);select('#views',i);
 const entries=Object.hasOwn(guide,current.slug)?guide[current.slug]:cameraTour;
 $('#tour strong').textContent=(i+1)+' / 4   ·   '+entries[0][+es];
 $('#tour p').textContent=i?entries[i][+es]:t('Orbit by dragging, then follow three more views of this coastline.','Arrastra para girar y explora tres vistas más de esta costa.');
 $('#step').replaceChildren(i===3?t('Done','Listo'):t('Next','Sigue'),icon('next'));
}
$('#step').onclick=()=>{if(stop<3)view(stop+1);else{$('#tour').hidden=true;view(0)}};
$('#tourStart').onclick=()=>{$('#tour').hidden=false;view(0)};
$('#tourStart').append(icon('play'),t('Guided tour','Recorrido'));
$('#exit').append(icon('close'));label($('#exit'),t('End tour','Cerrar recorrido'));
$('#exit').onclick=()=>$('#tour').hidden=true;
const canvas=add($('#frame'),'canvas');
function hideControls(){
 $('#tourStart').hidden=$('#tour').hidden=$('#adjust').hidden=$('footer').hidden=true;
}
function notice(text){
 $('#loading').textContent=text;
 $('#loading').hidden=!text;
}
function invalid(){
 engine?.dispose();engine=current=null;
 navigation(null);
 $('#hud').hidden=$('#info').hidden=poster.hidden=true;
 poster.removeAttribute('src');canvas.style.opacity='0';hideControls();
 document.title=t('Choose a beach','Elige una playa')+' · Puerto Rico Beach Finder';
 notice(dialogs?t('Beach unavailable. Choose a beach above.','Playa no disponible. Elige una playa arriba.'):t('Beach unavailable.','Playa no disponible.'));
}
function fallback(){
 if(!current)return;
 engine?.dispose();engine=null;hideControls();
 canvas.style.opacity='0';poster.hidden=false;
 $('#format').textContent=t('Aerial · 3D unavailable','Aérea · Sin 3D');
 notice(poster.naturalWidth?'':t('View unavailable. Choose another beach.','Vista no disponible. Elige otra playa.'));
 $('#status').textContent=t('About this photo','Sobre la foto');
 notify('apex:fallback');
}
canvas.addEventListener('sceneerror',fallback);canvas.addEventListener('webglcontextlost',fallback);
async function show(row,isFirst=false){
 if(dialogs){$('#about').close();$('#list').close()}
 if(busy){
  next={row};
  if(!row)invalid();
  return;
 }
 if(!row)return invalid();
 busy=true;
 origin=isFirst?0:performance.now();
 interactive=complete=firstVisual=0;
 const packet=isFirst?firstPacket:requestScene(row);
 firstPacket=null;packet.catch(()=>{});
 engine?.dispose();engine=null;
 const changed=row!==current;
 current=row;navigation(row);notice('');hideControls();
 if(changed)notify('apex:change');
 canvas.style.opacity='0';
 if(!isFirst){
  poster.removeAttribute('src');poster.src=startURL(row);poster.hidden=false;
  poster.decode().then(afterPaint).then(()=>{if(row===current&&!complete)firstVisual=performance.now()-origin}).catch(()=>{});
 }
 document.title=row.name+' · Puerto Rico Beach Finder';
 const h=$('h1');h.textContent=row.name;h.classList.toggle('long',row.name.length>22);
 $('#place').textContent=town(row);
 $('#format').textContent=t('Loading 3D','Cargando 3D');
 $('#status').textContent=t('Sources','Fuentes');
 $('#hud').hidden=false;$('#info').hidden=!dialogs;
 label(canvas,row.name+' 3D');
 try{
  const {mount}=await runtime;
  await mount(canvas,row,packet,api=>{
   if(row!==current)throw Error('Cancelled');
   engine=api;controls();
   $('#adjust').hidden=$('footer').hidden=$('#tourStart').hidden=false;
   interactive=performance.mark('atlas-interactive').startTime-origin;
   notify('apex:ready');
  },paused);
  if(isFirst){measuringPreview=false;firstVisual=firstPreview}
  if(row!==current||!engine)return;
  poster.hidden=true;canvas.style.opacity='1';
  $('#format').textContent='3D';
  if(isFirst&&!firstVisual){await afterPaint();firstVisual=performance.mark('atlas-first-visual').startTime}
  complete=performance.mark(isFirst?'atlas-full-frame':'atlas-switch-full').startTime-origin;
  notify('apex:loaded',row);
  if(debug)$('#status').replaceChildren('3D · '+(complete/1000).toFixed(2)+' s',icon('next'));
 }catch(e){
  if(isFirst)measuringPreview=false;
  if(row!==current)return;
  fallback();
  let obj;
  try{
   const b=(await packet).slice(0,row.lengths[0]);
   if(current!==row)return;
   obj=URL.createObjectURL(new Blob([b],{type:'image/webp'}));
   poster.src=obj;await poster.decode();
   if(current===row)notice('');
  }catch{
   if(current===row)poster.decode().then(()=>{if(current===row)notice('')}).catch(()=>{});
  }finally{if(obj)URL.revokeObjectURL(obj)}
 }finally{
  busy=false;
  if(next){const {row:target}=next;next=null;if(target!==current)show(target)}
 }
}
document.addEventListener('keydown',e=>{
 if(document.querySelector('dialog[open]')||e.metaKey||e.ctrlKey||e.altKey)return;
 if(dialogs&&e.key==='/'){e.preventDefault();$('#browse').click()}
 if(e.key==='Escape'){
  if(!$('#tour').hidden)$('#tour').hidden=true;
  else if(embedded&&!e.repeat){e.preventDefault();back.click()}
 }
 if(engine&&(e.key==='+'||e.key==='-'))engine.zoom(e.key==='+'?.8:1.25);
});
show(firstBeach,true);
