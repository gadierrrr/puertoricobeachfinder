import {addDetail} from './detail.js';
import {waves} from './sea.js';
let shared,ripples;
import * as T from './vendor/three.module.min.js';
import {groundVertex,surfaceFragment,skyVertex,skyFragment} from './ocean.js';

const W=768,H=576,N=W*H;
const clamp=T.MathUtils.clamp;
const tau=Math.PI*2;
const lerp=(x,y,a)=>x+(y-x)*a;
const vector=arr=>new T.Vector3(...arr);
const presets=[
 // sun, zenith, horizon, direct light, land tint, warm/night/east shadow/west shadow
 [[1,.297,0],[.235,.504,.765],[1,.799,.628],[1,.779,.528],[1.09,.935,.828],[.64,0,1,0]],
 [[.32,.878,.354],[.063,.42,.759],[.784,.911,.966],[1,.98,.871],[1.035,1.034,1.007],[0,0,0,0]],
 [[-1,.205,0],[.265,.213,.459],[1,.626,.354],[1,.604,.282],[1.009,.744,.655],[1,0,0,1]],
 [[.16,.61,-.861],[.022,.042,.107],[.157,.265,.421],[.48,.656,.939],[.241,.327,.483],[0,1,0,0]]
].map(([s,z,h,l,t,m])=>[vector(s).normalize(),vector(z),vector(h),vector(l),vector(t),new T.Vector4(...m)]);
const lightKeys=['sunDir','zenith','horizon','sunlight','tint','mood'];

async function bitmap(blob){
 if(typeof createImageBitmap==='function'){
  try{return await createImageBitmap(blob,{premultiplyAlpha:'none',colorSpaceConversion:'none'})}catch{}
 }
 const src=URL.createObjectURL(blob),img=new Image();
 try{img.src=src;await img.decode();return img}finally{URL.revokeObjectURL(src)}
}

function derive(image,hasWater){
 if(image.width!==W||image.height!==H)throw Error('Unexpected terrain dimensions');
 const scratch=document.createElement('canvas');scratch.width=W;scratch.height=H;
 const ctx=scratch.getContext('2d',{willReadFrequently:true});
 ctx.drawImage(image,0,0);
 const data=ctx.getImageData(0,0,W,H).data;
 scratch.width=scratch.height=1;
 const heights=new Float32Array(N),field=new Uint8Array(4*N);
 for(let i=0;i<N;i++){
  const j=i*4;
  heights[i]=(data[j]*256+data[j+1]-1000)*.1;
  field[j]=hasWater?data[j+2]:0;
  field[j+1]=field[j]>127?255:0;
 }
 // Scan elevations along the two low sun directions. The upper envelope
 // gives terrain occlusion without rendering a second mesh or shadow map.
 for(let y=0;y<H;y++){
  const start=y*W;
  let east=-1e4,west=-1e4;
  for(let x=0;x<W;x++){
   const i=start+x,j=start+W-1-x;
   west=Math.max(heights[i],west-.205);east=Math.max(heights[j],east-.297);
   field[i*4+3]=Math.min(255,(west-heights[i])*175);
   field[j*4+2]=Math.min(255,(east-heights[j])*175);
  }
 }
 // Two passes of a chamfer transform give distance to the nearest shore
 // in quarter-metres. Water is always bounded by the original mask.
 if(hasWater){
  const row=W*4;
  for(const dir of [1,-1]){
   for(let j=0;j<H;j++){
    const y=dir===1?j:H-j-1;
    for(let k=0;k<W;k++){
     const i=(y*W+(dir===1?k:W-1-k))*4+1;
     if(!field[i])continue;
     let d=k?Math.min(field[i],field[i-4*dir]+4):field[i];
     if(j){
      const prev=i-dir*row;
      d=Math.min(d,field[prev]+4);
      if(k)d=Math.min(d,field[prev-dir*4]+6);
      if(k<W-1)d=Math.min(d,field[prev+dir*4]+6);
     }
     field[i]=d;
    }
   }
  }
 }
 const relief=new T.DataTexture(field,W,H,T.RGBAFormat);
 relief.magFilter=T.LinearFilter;relief.minFilter=T.LinearMipmapLinearFilter;
 relief.generateMipmaps=true;relief.needsUpdate=true;
 // Samples represent cell centers; the aerial texture covers the cell edges.
 function elevation(x,z){
  const u=clamp(x+W*.5-.5,0,W-1),v=clamp(z+H*.5-.5,0,H-1);
  const a=Math.min(u|0,W-2),b=Math.min(v|0,H-2),i=b*W+a;
  return lerp(lerp(heights[i],heights[i+1],u-a),lerp(heights[i+W],heights[i+W+1],u-a),v-b);
 }
 function axis(half){
  const a=[0];
  for(let d=0;d<half;){d=Math.min(half,d+(d<68?1:d<164?2:d<260?4:8));a.push(d)}
  return a.slice(1).reverse().map(v=>-v).concat(a);
 }
 const xx=axis(W/2),zz=axis(H/2),cols=xx.length,rows=zz.length;
 const vertices=new Float32Array(cols*rows*3),normals=new Float32Array(vertices.length);
 const wet=new Uint8Array(cols*rows),indices=new Uint32Array(6*(cols-1)*(rows-1));
 let at=0;
 for(let j=0;j<rows;j++)for(let k=0;k<cols;k++){
  const i=j*cols+k,x=xx[k],z=zz[j];
  vertices[3*i]=x;vertices[3*i+1]=elevation(x,z);vertices[3*i+2]=z;
  const dx=(elevation(x-1,z)-elevation(x+1,z))*.5,dz=(elevation(x,z-1)-elevation(x,z+1))*.5;
  const scale=1/Math.sqrt(dx*dx+1+dz*dz);
  normals[3*i]=dx*scale;normals[3*i+1]=scale;normals[3*i+2]=dz*scale;
  const f=(Math.min(H-1,z+H/2)*W+Math.min(W-1,x+W/2))*4;
  wet[i]=field[f]*clamp((field[f+1]-4)/25,0,1);
  if(!k||!j)continue;
  const a=i-cols-1,b=i-1,c=i-cols;
  indices[at++]=a;indices[at++]=b;indices[at++]=c;
  indices[at++]=b;indices[at++]=i;indices[at++]=c;
 }
 const geo=new T.BufferGeometry();
 geo.setAttribute('position',new T.BufferAttribute(vertices,3));
 geo.setAttribute('normal',new T.BufferAttribute(normals,3));
 geo.setAttribute('wet',new T.BufferAttribute(wet,1,true));
 geo.setIndex(new T.BufferAttribute(indices,1));
 return {geo,relief,elevation};
}

export async function mount(canvas,scene,packet,onInteractive,initialPaused){
 const water=!!scene.water,focus=scene.focus,heading=focus.heading+Math.PI;
 const reduced=matchMedia('(prefers-reduced-motion: reduce)').matches;
 const touch=matchMedia('(pointer: coarse)').matches;
 const events=new AbortController(),{signal}=events;
 const images=[],owned=[];
 const own=o=>{owned.push(o);return o};
 let releaseDetail,renderer,observer,frame=0,sync=null,disposed=false,shaderError;
 const oldAction=canvas.style.touchAction;
 const dispose=()=>{
  if(disposed)return;
  disposed=true;events.abort();cancelAnimationFrame(frame);observer?.disconnect();
  if(sync)renderer.getContext().deleteSync(sync);
  releaseDetail?.();
  for(const resource of owned)resource.dispose();
  for(const img of images)img.close?.();
  renderer?.renderLists.dispose();canvas.style.touchAction=oldAction;
 };
 try{
  const load=async blob=>{
   const img=await bitmap(blob);
   if(disposed){img.close?.();throw Error('Viewer closed')}
   images.push(img);return img;
  };
  const loading=packet.then(async buffer=>{
   const sizes=scene.lengths;
   if(buffer.byteLength!==sizes.reduce((a,b)=>a+b,0))throw Error('Truncated beach packet');
   let off=0;
   const take=(n,type)=>{const b=new Blob([new Uint8Array(buffer,off,n)],{type});off+=n;return load(b)};
   return Promise.all([take(sizes[0],'image/webp'),take(sizes[1],'image/png'),
    sizes[2]?take(sizes[2],'image/webp'):null,buffer.slice(off)]);
  });
  loading.catch(()=>{});
  renderer=shared??=new T.WebGLRenderer({canvas,alpha:false,antialias:true,powerPreference:'high-performance'});
  renderer.debug.onShaderError=(gl,p,v,f)=>{shaderError=Error([gl.getShaderInfoLog(v),gl.getShaderInfoLog(f),gl.getProgramInfoLog(p)].join(' '))};
  const gl=renderer.getContext(),world=new T.Scene(),cam=new T.PerspectiveCamera(42,1,.28,3600);
  const u={focusPhoto:{value:null},focusWindow:{value:new T.Vector4(...focus.window)},
   surfDir:{value:new T.Vector2(Math.sin(heading),Math.cos(heading))},atlasShadow:{value:null},clock:{value:0},aerial:{value:null},relief:{value:null},ripples:{value:null}};
  lightKeys.forEach((name,i)=>{u[name]={value:presets[1][i].clone()}});
  const material=own(new T.ShaderMaterial({uniforms:u,vertexShader:groundVertex,fragmentShader:surfaceFragment,defines:water?{WATER:1,ATLAS_SHADOW:1}:{ATLAS_SHADOW:1}}));
  const land=new T.Mesh(new T.BufferGeometry(),material);
  land.frustumCulled=false;
  const sky=new T.Mesh(own(new T.BoxGeometry(2,2,2)),own(new T.ShaderMaterial({uniforms:u,vertexShader:skyVertex,fragmentShader:skyFragment,side:T.BackSide,depthWrite:false})));
  sky.renderOrder=2;sky.frustumCulled=false;
  world.add(land,sky);
  renderer.compile(world,cam);
  ripples??=waves(T);
  const [photo,map,extra,detail]=await loading;
  const texture=(image,repeat)=>{
   const t=own(new T.Texture(image));t.flipY=false;
   if(repeat)t.wrapS=t.wrapT=T.RepeatWrapping;
   else t.anisotropy=Math.min(renderer.capabilities.getMaxAnisotropy(),6);
   t.needsUpdate=true;
   return t;
  };
  u.aerial.value=texture(photo,false);u.ripples.value=ripples;u.focusPhoto.value=extra?texture(extra,false):u.aerial.value;
  const {geo,relief,elevation}=derive(map,water);
  land.geometry.dispose();land.geometry=own(geo);u.relief.value=own(relief);
  releaseDetail=addDetail(T,world,detail,u);
  const pose={r:1,az:heading,alt:1,x:0,z:0},to={...pose};
  let preset=0,lamp=1,paused=initialPaused??reduced,last=0,redraw=true,interactive=false;
  let width=0,height=0,ratio=1,dragging=false;
  const wrap=d=>Math.atan2(Math.sin(d),Math.cos(d));
  const layout=()=>{
   const w=canvas.clientWidth||canvas.parentElement?.clientWidth||innerWidth;
   const h=canvas.clientHeight||canvas.parentElement?.clientHeight||innerHeight;
   const dpr=Math.min(devicePixelRatio||1,touch?1.85:1.7,Math.sqrt((touch?1550000:2500000)/(w*h)));
   if(width===w&&height===h&&dpr===ratio)return;
   width=w;height=h;ratio=dpr;cam.aspect=w/h;
   // Limit the horizontal field of view on very wide canvases.
   cam.fov=2*Math.atan(.38386*Math.min(1,1.85/cam.aspect))*180/Math.PI;
   cam.updateProjectionMatrix();
   renderer.setDrawingBufferSize(w,h,dpr);
   if(!interactive)setView(preset,true);
   redraw=true;
  };
  function setView(i,snap=false){
   preset=i;interactive=false;
   const wide=clamp((cam.aspect-.6)/1.25,0,1);
   const {x,z}=focus;
   const [r,az,alt,px,pz]=[
    [lerp(305,214,wide),heading,lerp(1.14,1.01,wide),x-Math.sin(heading)*14,z-Math.cos(heading)*14],
    [lerp(120,82,wide),heading+.30,.80,x,z],
    [lerp(146,110,wide),heading-1.22,.49,x,z],
    [lerp(463,325,wide),0,Math.PI/2-.0001,x*.48,z*.48]
   ][i];
   to.x=px;to.z=pz;to.r=r;to.alt=alt;to.az=pose.az+wrap(az-pose.az);
   if(snap||reduced)Object.assign(pose,to);
  }
  function draw(){
   const s=pose.r*Math.cos(pose.alt),x=pose.x+s*Math.sin(pose.az),z=pose.z+s*Math.cos(pose.az);
   const targetY=Math.max(.35,elevation(pose.x,pose.z));
   const y=Math.max(targetY+pose.r*Math.sin(pose.alt),elevation(x,z)+7);
   cam.position.set(x,y,z);cam.lookAt(pose.x,targetY,pose.z);cam.updateMatrixWorld();
   renderer.render(world,cam);
   if(shaderError)throw shaderError;
   sync=gl.fenceSync(gl.SYNC_GPU_COMMANDS_COMPLETE,0);
   if(!sync)throw Error('WebGL frame unavailable');
   gl.flush();redraw=false;
  }
  function finished(){
   if(gl.isContextLost())throw Error('WebGL context lost');
   if(!sync)return true;
   const state=gl.clientWaitSync(sync,0,0);
   if(state===gl.TIMEOUT_EXPIRED)return false;
   gl.deleteSync(sync);sync=null;
   if(state===gl.WAIT_FAILED)throw Error('WebGL frame failed');
   return true;
  }
  layout();draw();
  const first=new Promise((resolve,reject)=>{
   const poll=()=>{try{if(disposed)throw Error('Closed');if(finished())resolve();else requestAnimationFrame(poll)}catch(e){reject(e)}};
   requestAnimationFrame(poll);
  });
  let started=false;
  function request(){if(started&&!disposed&&!frame&&!document.hidden)frame=requestAnimationFrame(tick)}
  function invalidate(){redraw=true;request()}
  function tick(now){
   frame=0;if(disposed||document.hidden)return;
   try{
    if(!finished()){request();return}
    const dt=last?Math.min(.15,(now-last)*.001):.016;
    last=now;
    const amount=reduced?1:1-Math.exp(-dt*(dragging?29:9));
    let changing=false;
    for(const key of ['az','alt','r','x','z']){
     const d=to[key]-pose[key];
     if(Math.abs(d)<(key==='r'?.025:.00018))pose[key]=to[key];
     else{pose[key]+=d*amount;changing=true}
    }
    lightKeys.forEach((key,i)=>{
     const value=u[key].value,goal=presets[lamp][i];
     if(value.clone().sub(goal).lengthSq()<1e-6)value.copy(goal);
     else{value.lerp(goal,amount);changing=true}
    });
    u.sunDir.value.normalize();
    if(!paused)u.clock.value+=dt;
    draw();
    if(changing||(!paused&&water))request();
   }catch(e){console.error(e);canvas.dispatchEvent(new CustomEvent('sceneerror',{detail:e}))}
  }
  function zoom(factor){
   if(!(factor>0))return;
   interactive=true;to.r=clamp(to.r*factor,37,Math.min(508,595/Math.min(cam.aspect,1.85)));
   invalidate();
  }
  const pointers=new Map();
  function span(){
   const [[x1,y1],[x2,y2]]=pointers.values();
   return Math.hypot(x1-x2,y1-y2);
  }
  function listen(target,type,fn,opts={}){target.addEventListener(type,fn,{...opts,signal})}
  canvas.style.touchAction='none';
  listen(canvas,'pointerdown',e=>{
   if(e.button!==0||pointers.size>=2)return;
   canvas.setPointerCapture(e.pointerId);pointers.set(e.pointerId,[e.clientX,e.clientY]);dragging=true;
  });
  listen(canvas,'pointermove',e=>{
   const old=pointers.get(e.pointerId);if(!old)return;
   const d=pointers.size===2?span():0;
   pointers.set(e.pointerId,[e.clientX,e.clientY]);interactive=true;
   if(pointers.size===2){zoom(d/Math.max(1,span()));return}
   to.az-=(e.clientX-old[0])*.0051;
   to.alt=clamp(to.alt+(e.clientY-old[1])*.0046,.30,Math.PI/2-.0001);invalidate();
  });
  for(const type of ['pointerup','pointercancel','lostpointercapture']){
   listen(canvas,type,e=>{pointers.delete(e.pointerId);dragging=pointers.size>0});
  }
  listen(canvas,'wheel',e=>{e.preventDefault();zoom(Math.exp(clamp(e.deltaY*(e.deltaMode?16:1),-180,180)*.0017))},{passive:false});
  listen(canvas,'dblclick',()=>zoom(.69));
  listen(document,'visibilitychange',()=>{last=0;if(!document.hidden)invalidate()});
  const resize=()=>{layout();invalidate()};
  if(typeof ResizeObserver==='function'){observer=new ResizeObserver(resize);observer.observe(canvas)}
  else listen(window,'resize',resize);
  const api={
   go(i){if([0,1,2,3].includes(i)){setView(i);invalidate()}},
   reset(){setView(0);invalidate()},
   light(i){if(presets[i]){lamp=i;invalidate()}},
   zoom,pause(value=true){paused=!!value;last=0;invalidate()},resize,dispose
  };
  onInteractive(api);
  await first;started=true;request();return api;
 }catch(error){dispose();throw error}
}
