import {guide} from './guides.js';
const runtime=import('./engine.js');
runtime.catch(()=>{});
let firstVisual=0,interactive=0,complete=0,origin=0,busy=false,next=null;
const $=selector=>document.querySelector(selector);
const params=new URLSearchParams(location.search);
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
let rows=[...atlasRows].sort((a,b)=>a.name.localeCompare(b.name,'es')),current=firstBeach,scene,engine,filter=0,paused=matchMedia('(prefers-reduced-motion: reduce)').matches;
let warm;
function preload(row){
 if(!engine||busy||row.slug===current.slug||navigator.connection?.saveData||warm?.slug===row.slug)return;
 const data=requestScene(row);
 warm={slug:row.slug,data};
 data.catch(()=>{if(warm?.data===data)warm=null});
}
function navigate(slug,lang=es?'es':'en'){
 const url=new URL(location.href);
 url.searchParams.set('beach',slug);url.searchParams.set('lang',lang);
 $('#list').close();
 if(lang!==document.documentElement.lang)return location.assign(url);
 if(slug===current.slug&&!busy)return;
 history.pushState(null,'',url);
 show(rows.find(b=>b.slug===slug));
}
addEventListener('popstate',()=>show(rows.find(b=>b.slug===new URLSearchParams(location.search).get('beach'))||atlasRows[0]));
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
  let dwell;
  b.onpointerenter=()=>{if(matchMedia('(hover:hover)').matches)dwell=setTimeout(()=>preload(r),180)};
  b.onpointerleave=()=>clearTimeout(dwell);
  b.onfocus=b.onpointerdown=()=>preload(r);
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
async function details(){
 const record=current;try{const meta=await get('./scenes/'+current.slug+'/scene.json');if(record!==current)return;scene=meta}catch{$('#loading').textContent=t('Sources are temporarily unavailable.','Las fuentes no están disponibles.');$('#loading').hidden=false;return}
 const d=$('#about'),a=$('article');a.replaceChildren();$('#about h2').textContent=current.name;
 const point=(lat,lon)=>lat.toFixed(6)+', '+lon.toFixed(6);
 const link=(url,value)=>{const l=add(a,'a',value);l.target='_blank';l.rel='noopener noreferrer';l.href=url;add(a,'br')};
 add(a,'strong',scene.municipality+' · '+point(scene.lat,scene.lon));
 if(complete){
  const dl=add(a,'dl');
  for(const [n,v] of [[t('Preview','Vista previa'),firstVisual],[t('Controls','Controles'),interactive],[t('Full 3D','3D completo'),complete]]){
   const c=add(dl,'div');add(c,'dt',n);add(c,'dd',v?Math.round(v)+' ms':'—');
  }
  add(a,'small',t('This visit · GPU completion · ','Esta visita · GPU · ')+(current.bytes/1e6).toFixed(2)+' MB '+t('scene data','de escena'));
 }
 add(a,'p',t('Historical aerial imagery and real terrain. The animated water, tree shapes and buildings are estimates. This pin shows the beach, not a verified entrance.','Imágenes aéreas históricas y terreno real. El agua, los árboles y los edificios son aproximaciones. El pin marca la playa, no una entrada verificada.'));
 add(a,'small',scene.detail.crowns.toLocaleString()+' '+t('estimated crowns','copas estimadas')+' · '+scene.detail.roof_sections+' '+t('roof sections','secciones de techo'));
 add(a,'small',Math.round(scene.focus.resolution*1000)/10+' cm/px · '+t('shoreline detail','detalle de costa'));
 if(scene.animation_mask)add(a,'small',t('The surf edge and docks were visually aligned to the 2018 photograph.','Se ajustó el oleaje al muelle y la costa de la foto de 2018.'));
 if(scene.status!=='approved'&&scene.status!=='checked'){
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
 link(scene.lidar.catalog,'USGS · NOAA Digital Coast · lidar 9102');
 link(scene.lidar.license_url,t('CC BY 1.0 · derived heights','CC BY 1.0 · alturas derivadas'));
 if(scene.focus.resolution===.25)link('https://www.fisheries.noaa.gov/inport/item/72657','NOAA · NGS 2019');
 link('./scenes/'+current.slug+'/scene.json',t('Scene data and source tiles','Datos y archivos de origen'));
 // Private review shortcuts can be added to this block outside CI.
 if(!d.open)d.showModal();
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
 if(scene.water){button('#adjust','','pause',()=>{paused=!paused;engine.pause(paused);setPause()}).id='pause';setPause()}
}
async function get(path){const r=await fetch(path);if(!r.ok)throw Error(path);return r.json()}
let stop=0;
function view(i){
 stop=i;engine?.go(i);select('#views',i);
 const entries=guide[current.slug];
 $('#tour strong').textContent=(i+1)+' / 4   ·   '+entries[0][+es];
 $('#tour p').textContent=i?entries[i][+es]:t('Orbit by dragging, then follow three more views of this coastline.','Arrastra para girar y explora tres vistas más de esta costa.');
 $('#step').replaceChildren(i===3?t('Done','Listo'):t('Next','Sigue'),icon('next'));
}
$('#step').onclick=()=>{if(stop<3)view(stop+1);else{$('#tour').hidden=true;view(0)}};
$('#tourStart').onclick=()=>{$('#tour').hidden=false;view(0)};
$('#tourStart').append(icon('play'),t('Guided tour','Recorrido'));
$('#exit').append(icon('close'));label($('#exit'),t('End tour','Cerrar recorrido'));
$('#exit').onclick=()=>$('#tour').hidden=true;
function fallback(){
 engine?.dispose();engine=null;poster.hidden=false;
 $('#tourStart').hidden=$('#tour').hidden=$('#adjust').hidden=$('footer').hidden=true;
 $('#format').textContent=t('Aerial · 3D unavailable','Aérea · Sin 3D');
 $('#loading').hidden=true;$('#status').textContent=t('About this photo','Sobre la foto');
}
const canvas=add($('#frame'),'canvas');
canvas.addEventListener('sceneerror',fallback);canvas.addEventListener('webglcontextlost',fallback);
async function show(row,isFirst=false){
 if(!row)return;
 if(busy){next=row;return}
 busy=true;
 origin=isFirst?0:performance.now();
 interactive=complete=0;
 const packet=isFirst?firstPacket:warm?.slug===row.slug?warm.data:requestScene(row);
 warm=null;firstPacket=null;packet.catch(()=>{});
 engine?.dispose();engine=null;
 current=row;scene=row;
 $('#loading').hidden=true;
 $('#adjust').hidden=$('footer').hidden=$('#tourStart').hidden=$('#tour').hidden=true;
 if(!isFirst){
  firstVisual=0;poster.src=startURL(row);poster.hidden=false;
  poster.decode().then(afterPaint).then(()=>{if(row===current&&!complete)firstVisual=performance.now()-origin}).catch(()=>{});
 }
 $('#directory').textContent=t('Explore '+rows.length+' beaches',rows.length+' playas');
 document.title=current.name+' · Puerto Rico Beach Finder';
 const h=$('h1');h.textContent=current.name;h.classList.toggle('long',current.name.length>22);
 const towns={Anasco:'Añasco',Rincon:'Rincón',Manati:'Manatí',Loiza:'Loíza',Mayaguez:'Mayagüez',Guanica:'Guánica',Catano:'Cataño',Penuelas:'Peñuelas',Canovanas:'Canóvanas','Rio Grande':'Río Grande'};
 $('#place').textContent=towns[current.municipality]||current.municipality;
 $('#format').textContent='3D';
 $('#status').textContent=t('Preview · Loading 3D','Vista previa · Cargando 3D');
 $('#hud').hidden=false;
 label(canvas,current.name+' 3D');
 try{
  const {mount}=await runtime;
  await mount(canvas,row,packet,api=>{
   engine=api;controls();
   $('#adjust').hidden=$('footer').hidden=$('#tourStart').hidden=false;
   interactive=performance.mark('atlas-interactive').startTime-origin;
  },paused);
  if(isFirst)firstVisual=await initial;
  poster.hidden=$('#loading').hidden=true;
  if(isFirst&&!firstVisual){await afterPaint();firstVisual=performance.mark('atlas-first-visual').startTime}
  complete=performance.mark(isFirst?'atlas-full-frame':'atlas-switch-full').startTime-origin;
  $('#status').replaceChildren('3D · '+(complete/1000).toFixed(2)+' s',icon('next'));
  label($('#status'),t('View timing and sources','Ver tiempos y fuentes'));
 }catch(e){
  console.warn(e);fallback();
  try{
   const b=(await packet).slice(0,row.lengths[0]),obj=URL.createObjectURL(new Blob([b],{type:'image/webp'}));
   if(current===row){poster.src=obj;await poster.decode()}URL.revokeObjectURL(obj);
  }catch{}
 }finally{
  busy=false;
  if(next){const n=next;next=null;if(n!==current)show(n)}
 }
}
document.addEventListener('keydown',e=>{
 if(document.querySelector('dialog[open]')||e.metaKey||e.ctrlKey||e.altKey)return;
 if(e.key==='/'){e.preventDefault();$('#browse').click()}
 if(e.key==='Escape')$('#tour').hidden=true;
 if(engine&&(e.key==='+'||e.key==='-'))engine.zoom(e.key==='+'?.8:1.25);
});
show(firstBeach,true);
