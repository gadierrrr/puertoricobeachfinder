// BFD1 from detail.py. The survey determines locations and object heights.
// Four instanced templates supply illustrative shapes, colors and materials.
const vertexShader=`
attribute vec4 base, sizeAngle;
attribute float part;
varying vec3 site, face;
varying vec4 info;
varying vec2 anchor;
void main(){
 mat2 rot=mat2(sizeAngle.z,sizeAngle.w,-sizeAngle.w,sizeAngle.z);
 vec3 p=position;
 // Size variation is derived from the peak coordinates, not a random seed.
 float seed=fract(dot(base.xz,vec2(.4181,.1273)));
 if(part==1.){
  p.xz*=.95+.17*seed+.15*sin(dot(p,vec3(3.,11.,6.))+seed*14.);
  p.y-=.087*sin(dot(p,vec3(9.,7.,4.))+seed*7.)*length(p.xz);
 }
 if(part==2.) p.xz*=.91+.18*seed;
 site=base.xyz+vec3(0.,p.y*base.w,0.);
 site.xz+=rot*(p.xz*sizeAngle.xy);
 face=normal;
 face.xz=rot*normal.xz;
 info=vec4(uv,part,seed);
 if(part==4.)info.xy*=vec2(abs(normal.x)>.5?sizeAngle.y:sizeAngle.x,base.w);
 anchor=base.xz;
 gl_Position=projectionMatrix*viewMatrix*vec4(site,1.);
}`;
const fragmentShader=`
uniform vec3 sunDir, sunlight, tint, horizon;
uniform vec4 mood;
uniform sampler2D aerial, ripples, relief;
varying vec3 site, face;
varying vec4 info;
varying vec2 anchor;
void main(){
 float part=info.z,seed=info.w;
 vec3 n=normalize(face);
 vec2 tex=site.xz/vec2(768.,576.)+.5;
 float incidence=max(0.,dot(n,sunDir));
 vec3 c;
 if(part<.5){
  c=mix(vec3(.26,.181,.108),vec3(.52,.43,.29),info.y)*(.7+.5*incidence);
 }else if(part<2.5){
  vec3 photo=texture2D(aerial,(anchor*.28+site.xz*.72)/vec2(768.,576.)+.5).rgb;
  float fine=texture2D(ripples,(site.xz+site.y*.59)*.37).b;
  float luma=clamp(dot(photo,vec3(.3,.57,.13)),.103,.51);
  vec3 shade=mix(vec3(.38,.61,.34),vec3(.80,.87,.46),seed);
  c=mix(shade*(luma+.076),min(photo,vec3(.36,.45,.29)),.49);
  if(part>1.5){
   // Leaflets cut into the outer blades on both sides of the midrib.
   float ray=abs(info.x);
   float vein=fract(18.*info.y-ray*.63);
   if(vein<.36*ray*ray)discard;
   c=mix(c,vec3(.185,.295,.094),.48)*(.93-.27*ray+.16*vein);
  }
  c*=(.59+.6*incidence+.14*n.y)*(.68+.66*fine);
 }else if(part<3.5){
  c=texture2D(aerial,tex).rgb;
 }else{
  // Recessed window bands are illustrative. Roof color is orthophotography.
  vec2 cell=fract(info.xy/vec2(2.85,3.16));
  float windowMask=step(.13,cell.x)*step(cell.x,.83)*step(.31,cell.y)*step(cell.y,.87);
  c=mix(vec3(.79,.765,.699)+.10*seed,vec3(.237,.341,.381),.75*windowMask);
  c*=(.66+.40*incidence)*(.88+.12*step(.056,cell.y));
 }
 float shadow=dot(texture2D(relief,tex).ba,mood.zw);
 c=(c*tint+sunlight*incidence*mood.x*.062)*(1.-.36*shadow);
 float d=distance(cameraPosition,site);
 vec2 limits=abs(site.xz)/vec2(384.,288.);
 c=mix(c,horizon,smoothstep(220.,720.,d)*.32);
 c=mix(c,horizon,smoothstep(.74,.998,max(limits.x,limits.y)));
 gl_FragColor=vec4(c,1.);
}`;

// All templates are in local coordinates, Y in [0,1]. Per-instance attributes
// hold the surveyed base, height, dimensions and orientation.
function template(T,kind,instances){
 const geo=new T.InstancedBufferGeometry();
 const p=[],n=[],uv=[],part=[],indices=[];
 const vert=(x,y,z,nx,ny,nz,u,v,k)=>{
  p.push(x,y,z);n.push(nx,ny,nz);uv.push(u,v);part.push(k);
 };
 const quad=(a,b,c,d)=>indices.push(a,b,c,a,c,d);
 const six=2*Math.PI;
 function tube(rings,count,k){
  for(let j=0;j<rings.length;j++){
   const [r,y,slope,lean=0]=rings[j];
   const start=part.length;
   for(let i=0;i<count;i++){
    const t=i*six/count+j*.15;
    const x=Math.cos(t),z=Math.sin(t);
    const radius=r*(k===1?1+.094*Math.sin(13*t+j*1.6):1);
    vert(x*radius+lean,y,z*radius,x,slope,z,i/count,y,k);
    if(j){
     const a=start+i,b=start+(i+1)%count;
     quad(a-count,a,b,b-count);
    }
   }
  }
 }
 if(kind===0||kind===1){
  // Near crowns have a more irregular perimeter. Distant ones use two rings.
  tube([[.059,-.17,0],[.03,.64,0,.034]],kind?3:5,0);
  tube(kind?[[.12,.28,-2],[.95,.61,-.3],[.78,.86,.65],[.001,1,9]]:
   [[.08,.25,-2],[.76,.44,-.66],[1,.65,.08],[.87,.83,.48],[.46,.953,1.68],[.001,1,10]],kind?5:9,1);
 }else if(kind===2){
  tube([[.069,-.14,0],[.042,.33,0,.062],[.034,.66,0,.04],[.041,.867,0]],6,0);
  for(let i=0;i<15;i++){
   const a=i*2.39996,x=Math.cos(a),z=Math.sin(a);
   const spread=1.03-.66*i/14;
   const start=part.length;
   for(let j=0;j<=5;j++){
    const t=j*.2,r=spread*t,w=.006+.117*Math.sin(Math.PI*Math.pow(t,.83));
    const y=.833+t*(.225+i*.006)-t*t*(.361-i*.012);
    for(const sign of [-1,1]){
     vert(r*x-sign*w*z,y,r*z+sign*w*x,x*(t-.37),.62,z*(t-.37),sign,t,2);
    }
    if(j){const b=start+j*2;quad(b-2,b-1,b+1,b)}
   }
  }
 }else{
  const corners=[[-.5,-.5],[.5,-.5],[.5,.5],[-.5,.5]];
  for(const [x,z] of corners)vert(x,1,z,0,1,0,x+.5,z+.5,3);
  quad(0,1,2,3);
  for(let i=0;i<4;i++){
   const [x,z]=corners[i],[a,b]=corners[(i+1)%4],j=part.length;
   for(const v of [0,1]){
    vert(x,v,z,b-z,0,x-a,0,v,4);
    vert(a,v,b,b-z,0,x-a,1,v,4);
   }
   quad(j,j+1,j+3,j+2);
  }
 }
 geo.setIndex(indices);
 for(const [key,values,count] of [['position',p,3],['normal',n,3],['uv',uv,2],['part',part,1]]){
  geo.setAttribute(key,new T.Float32BufferAttribute(values,count));
 }
 const records=new T.InstancedInterleavedBuffer(new Float32Array(instances),8);
 geo.setAttribute('base',new T.InterleavedBufferAttribute(records,4,0));
 geo.setAttribute('sizeAngle',new T.InterleavedBufferAttribute(records,4,4));
 geo.instanceCount=instances.length/8;
 return geo;
}

// A 2 m field stores three sun directions and contact darkening. Compact
// shelter runs reuse alpha=255 in water. Tree alpha never exceeds 215.
const W=384,H=288;
function shadows(){
 const data=new Uint8Array(W*H*4);
 function dab(x,z,rx,rz,channel,amount){
  x=(x+W-1)*.5;z=(z+H-1)*.5;rx=rx*.5+.6;rz=rz*.5+.6;
  const x0=Math.max(0,Math.floor(x-rx)),x1=Math.min(W-1,x+rx);
  for(let j=Math.max(0,Math.floor(z-rz));j<=Math.min(H-1,z+rz);j++){
   const row=1-((j-z)/rz)**2;
   for(let i=x0;i<=x1;i++){
    const k=(j*W+i)*4+channel;
    const v=amount*Math.min(1,1.32*(row-((i-x)/rx)**2));
    if(v>data[k])data[k]=v;
   }
  }
 }
 function stamp(x,z,height,rx,rz,roof){
  const h=height*(roof?1:.74);
  dab(x,z,rx*1.18,rz*1.18,3,215);
  dab(x-.36*h,z-.4*h,rx+.7,rz+.7,1,240);
  const samples=roof?Math.min(36,Math.max(2,Math.ceil(2*h/rx))):2;
  for(let i=1;i<=samples;i++){
   const k=i/samples,opacity=roof?240:195*k;
   dab(x-3.36*k*h,z,rx*1.33,rz,0,opacity);
   dab(x+4.88*k*h,z,rx*1.5,rz,2,opacity);
  }
 }
 return {data,stamp};
}

export function addDetail(T,world,buffer,u){
 const v=new DataView(buffer),u32=p=>v.getUint32(p,true);
 if(v.byteLength<16||v.getUint32(0)!==0x42464431)throw Error('Invalid detail header');
 const trees=u32(4),roofs=u32(8),runs=u32(12);
 if(16+trees*8+roofs*14+runs*4!==v.byteLength||runs%2)throw Error('Invalid detail length');
 const bins=[[],[],[],[]],{data,stamp}=shadows();
 let p=16;
 const word=()=>{p+=2;return v.getUint16(p-2,true)};
 const signed=()=>{p+=2;return v.getInt16(p-2,true)};
 for(let i=0;i<trees+roofs;i++){
  const x=word()/4-W,z=word()/4-H,y=signed()/10;
  const roof=i>=trees;
  let kind,h,width,depth,angle;
  if(roof){
   kind=3;h=signed()/10-y;width=word()/16;depth=word()/16;angle=signed()/10000;
  }else{
   h=v.getUint8(p++)*.2;
   const size=v.getUint8(p++);
   width=depth=(size&127)/16;
   kind=size&128?2:x*x+z*z<170*170?0:1;
   angle=x*1.735+z*.537;
  }
  if(Math.abs(x)>W||Math.abs(z)>H||!(h>0&&h<200&&width>0&&depth>0))throw Error('Invalid detail position');
  const a=Math.cos(angle),b=Math.sin(angle);
  bins[kind].push(x,y,z,h,width,depth,a,b);
  stamp(x,z,h,roof?Math.hypot(width*a,depth*b)*.63:width,roof?Math.hypot(width*b,depth*a)*.63:depth,roof);
 }
 const wet=u.relief.value.image.data;
 for(let i=0;i<W*H;i++){
  if(wet[(Math.floor(i/W)*W*4+i%W*2)*4]>127)data[4*i+3]=0;
 }
 let last=0;
 for(let i=0;i<runs;i+=2){
  const start=u32(p),end=u32(p+4);p+=8;
  if(start<last||end>W*H||end<=start)throw Error('Invalid shelter span');
  for(let j=start;j<end;j++)data[4*j+3]=255;
  last=end;
 }
 const texture=new T.DataTexture(data,W,H,T.RGBAFormat);
 texture.magFilter=texture.minFilter=T.LinearFilter;
 texture.needsUpdate=true;
 u.atlasShadow={value:texture};
 const mat=new T.ShaderMaterial({vertexShader,fragmentShader,uniforms:u,side:T.DoubleSide});
 const meshes=[];
 bins.forEach((items,kind)=>{
  if(!items.length)return;
  const mesh=new T.Mesh(template(T,kind,items),mat);
  mesh.frustumCulled=false;
  world.add(mesh);meshes.push(mesh);
 });
 return ()=>{
  for(const mesh of meshes){world.remove(mesh);mesh.geometry.dispose()}
  mat.dispose();texture.dispose();
  if(u.atlasShadow?.value===texture)delete u.atlasShadow;
 };
}
