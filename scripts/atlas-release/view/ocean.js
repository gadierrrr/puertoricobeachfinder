// Photographic colors are sampled and graded in display space. X is east and
// Z is south. One continuous mesh and a shared UV eliminate shoreline cracks.
const skyCode=`
uniform vec3 zenith, horizon, sunDir, sunlight;
uniform vec4 mood;
uniform float clock;
uniform sampler2D ripples;
float satur(float v){return clamp(v,0.,1.);}
float hash(vec2 v){
 vec3 p=fract(v.xyx*vec3(.1031,.103,.0973));
 p+=dot(p,p.yzx+33.33);return fract((p.x+p.y)*p.z);
}
vec3 skyColor(vec3 ray){
 float y=max(ray.y,0.);
 float focus=max(dot(ray,sunDir),0.);
 float night=mood.y;
 vec3 c=mix(horizon,zenith,pow(smoothstep(0.,.69,y),.5));
 vec2 p=ray.xz*.082/(.09+y);
 float cloud=texture2D(ripples,p+vec2(.00055*clock,0.)).b*.68
           +texture2D(ripples,3.5*p).b*.23+texture2D(ripples,13.*p).b*.09;
 c=mix(c,mix(vec3(1.,.964,.915),vec3(.16,.21,.35),night),
       smoothstep(.536,.74,cloud)*smoothstep(.005,.095,y)*.66);
 c+=sunlight*(.29*pow(focus,15.)+.5*pow(focus,135.)+smoothstep(.9997,.99996,focus));
 if(night>.01){
  vec2 star=ray.xy*362.+ray.z*263.;
  c+=night*smoothstep(.0,.19,y)*step(.995,hash(floor(star)))*(1.-smoothstep(.0,.42,length(fract(star)-.5)));
 }
 return c;
}
`;
export const skyVertex=`
varying vec3 direction;
void main(){
 direction=position;
 vec4 clip=projectionMatrix*vec4(mat3(viewMatrix)*position,1.);
 gl_Position=clip.xyww;
}`;
export const skyFragment=skyCode+`
varying vec3 direction;
void main(){gl_FragColor=vec4(skyColor(normalize(direction)),1.);}
`;
// Travel is from open water toward the local shoreline. Cross-swell is
// evaluated in the same frame at every camera angle and zoom.
const waveFrame=`
uniform vec2 surfDir;
#ifdef ATLAS_SHADOW
uniform sampler2D atlasShadow;
#endif
vec2 heading(){
 return dot(surfDir,surfDir)>.5?normalize(surfDir):vec2(0.,1.);
}
`;
export const groundVertex=waveFrame+`
attribute float wet;
varying vec3 site;
varying vec3 up;
varying vec2 coord;
uniform float clock;
void main(){
 vec3 p=position;
 coord=p.xz/vec2(768.,576.)+.5;
 #ifdef WATER
 if(wet>0.){
  vec2 dir=heading();
  float along=dot(dir,p.xz),across=dot(vec2(-dir.y,dir.x),p.xz);
  float mainWave=sin(along*.452-clock*1.96+sin(across*.084+along*.026));
  float crossWave=sin(along*.24-across*.125-clock*1.44);
  float lift=wet;
  #ifdef ATLAS_SHADOW
  lift*=1.-.91*smoothstep(.87,.99,texture2D(atlasShadow,coord).a);
  #endif
  p.y+=lift*(.128*mainWave+.065*crossWave);
 }
 #endif
 site=p;
 up=normal;
 gl_Position=projectionMatrix*viewMatrix*vec4(p,1.);
}`;
export const surfaceFragment=skyCode+waveFrame+`
uniform sampler2D aerial, relief, focusPhoto;
uniform vec4 focusWindow;
uniform vec3 tint;
varying vec3 site;
varying vec3 up;
varying vec2 coord;
float luma(vec3 rgb){return dot(rgb,vec3(.24,.63,.13));}
// Both orthophotos cover pixel edges in local metres. Feather the outer
// seven percent of the detailed crop, including under refracted water.
vec3 orthophoto(vec2 p){
 vec2 delta=(p-focusWindow.xy)/max(focusWindow.zw,vec2(1.));
 float edge=max(abs(delta.x),abs(delta.y));
 if(edge>=.5||focusWindow.z<=0.)return texture2D(aerial,p/vec2(768.,576.)+.5).rgb;
 vec3 detail=texture2D(focusPhoto,delta+.5).rgb;
 if(edge<=.43)return detail;
 return mix(detail,texture2D(aerial,p/vec2(768.,576.)+.5).rgb,smoothstep(.43,.5,edge));
}
vec3 stone(vec3 photo,vec4 data,vec3 norm,float grain){
 float y=luma(photo);
 vec3 base=(photo-y)*1.145+y;
 base=clamp((base-.39)*1.078+.391,.009,1.);
 // A low, warm sun catches the faces of ridges and palm-lined bluffs.
 float incidence=clamp(dot(norm,sunDir),0.,1.);
 float form=clamp(1.+.68*(incidence-sunDir.y),.50,1.38);
 float occlusion=dot(data.ba,mood.zw);
 vec3 c=base*(1.-.42*occlusion)*form*tint;
 c+=sunlight*incidence*mood.x*.077*(1.-occlusion);
 float green=smoothstep(.015,.127,photo.g-.5*(photo.r+photo.b));
 c*=mix(vec3(1.),vec3(.93,1.042,.915),green);
 c+=(grain-.5)*(.038+.044*green)*tint;
 return c;
}
#ifdef WATER
// The ripple field supplies slopes (RG) and a correlated scalar field (B).
// All motion follows ground coordinates. No additional imagery or depth
// survey is assumed. The color ramp retains reef and sandbar detail.
vec3 sea(float shore,vec3 view,float d,float lagoon,out vec3 photo){
 float t=clock,gold=mood.x,night=mood.y;
 float exposed=1.-lagoon;
 vec2 along=heading(),across=vec2(-along.y,along.x);
 vec2 p=vec2(dot(site.xz,across),dot(site.xz,along));
 float surf=1.-smoothstep(1.4,24.,shore);
 vec2 adv=vec2(.19,1.)*t*(.33+.67*exposed);
 vec3 swell=texture2D(ripples,(p-adv*1.72)*.009).rgb-.5;
 vec3 chop=texture2D(ripples,(p-adv*.88)*vec2(.034,.061)+swell.rg*.052).rgb-.5;
 vec3 wind=texture2D(ripples,mat2(.83,-.56,.56,.83)*(p-adv*.47)*.097).rgb-.5;
 vec3 detail=texture2D(ripples,p*.248+chop.rg*.104-adv*.084).rgb-.5;
 float phase=.452*p.y-1.96*t+sin(.084*p.x+.026*p.y)+swell.b*3.9;
 float roll=cos(phase);
 vec2 slopes=swell.rg*.28+chop.rg*.36+wind.rg*.235+detail.rg*.176;
 slopes.y-=roll*.062;
 vec2 wave=(slopes.x*across+slopes.y*along)*(.32+.68*exposed);
 vec3 n=normalize(vec3(wave.x,1.,wave.y));
 vec3 ray=reflect(-view,n);
 // Refraction fades out just before land. The same image sample can
 // therefore shade both sides of the transition.
 vec2 drift=wave*(.82+1.05*surf)*smoothstep(1.6,5.,shore);
 photo=orthophoto(site.xz+drift);
 float y=luma(photo);
 float chroma=max(photo.g,photo.b)-photo.r;
 float light=satur((y-.175)*1.38+.52*chroma+.104*surf);
 vec3 seaColor=mix(vec3(.019,.161,.286),vec3(.024,.493,.57),smoothstep(.01,.61,light));
 seaColor=mix(seaColor,vec3(.463,.865,.774),smoothstep(.49,1.,light));
 vec3 natural=clamp((photo-y)*1.22+(y-.4)*1.09+.4,.0,1.);
 vec3 c=mix(natural,seaColor,.564-.179*smoothstep(.043,.254,chroma));
 c=mix(c,natural*vec3(.75,.94,.97)+vec3(.003,.048,.069),lagoon);
 // Caustic filaments brighten naturally pale sand channels. The diffuse
 // sun and sky reflection also pick up the low-frequency swell.
 float filament=abs(chop.b+wind.b*.74+detail.b*.18);
 float glimmer=(1.-smoothstep(.005,.076,filament))*smoothstep(.26,.85,light);
 c+=exposed*vec3(.046,.086,.068)*glimmer*(1.-smoothstep(55.,240.,d));
 c+=(.069*swell.b+.058*chop.b+.035*wind.b)*(.42+.58*exposed);
 c+=dot(wave,sunDir.xz)*vec3(.09,.25,.26);
 c=mix(c,c*vec3(.61,.67,.80)+vec3(.065,.016,.035),gold);
 c=mix(c,c*vec3(.094,.18,.268)+vec3(.006,.018,.046),night);
 float fres=.037+.77*pow(1.-satur(dot(view,n)),4.);
 vec3 sky=mix(horizon,zenith,pow(satur(ray.y),.69));
 c=mix(c,sky,fres+.118*gold+.038*lagoon);
 // Two scales of frontal motion. Broad swell runs along the incoming
 // direction, then breaks along this site's shoreline mask.
 float noise=swell.b*.82+chop.b*.59+wind.b*.5+detail.b*.27;
 float crest=sin(.76*shore+1.81*t+noise*3.58+.42*sin(phase));
 float crestMask=smoothstep(.62,.982,crest);
 float eddies=smoothstep(-.059,.279,noise+.134*roll);
 float streak=1.-smoothstep(.1,1.54,abs(shore-.84-.49*crest-noise));
 float wash=(1.-smoothstep(.8,6.1,shore))*smoothstep(-.23,.245,noise+.165*crest);
 float breaker=surf*crestMask*(.098+.902*eddies);
 // Restrict distant breakers to bright, nearly neutral whitecaps.
 float offshore=smoothstep(.615,.88,y-.35*chroma)*smoothstep(.74,.99,roll)*eddies;
 float foam=satur(max(wash,.84*streak)+.92*breaker+.51*offshore);
 vec3 white=mix(vec3(.936,.99,1.),vec3(1.,.787,.64),gold);
 white=mix(white,vec3(.21,.34,.51),night);
 c=mix(c,white,foam*(.766+.42*detail.g)*exposed);
 float glint=satur(dot(ray,sunDir));
 float flicker=smoothstep(.17,.325,chop.r*.47+wind.r*.38+detail.g*.49);
 float spec=.155*pow(glint,31.)+.6*pow(glint,254.)+1.12*pow(glint,976.);
 c+=sunlight*(spec+flicker*(.058+.51*smoothstep(.41,.978,glint)))*(.48+.52*exposed);
 return c;
}
#endif
void main(){
 vec4 data=texture2D(relief,coord);
 vec3 eye=cameraPosition-site;
 float d=length(eye);
 vec3 view=eye/max(.0001,d);
 float shade=1.,lagoon=0.;
 #ifdef ATLAS_SHADOW
 vec4 occ=texture2D(atlasShadow,coord);
 float castShade=dot(occ.rgb,vec3(mood.z,1.-mood.z-mood.w,mood.w));
 lagoon=smoothstep(.87,.99,occ.a);
 // Filtering a shelter flag into dry sand yields intermediate alpha.
 // Apply contact shade only where the tree or roof cast a shadow.
 float contact=occ.a*(1.-lagoon)*smoothstep(0.,.28,occ.r+occ.g+occ.b);
 shade-=.27*castShade+.10*contact;
 #endif
 vec3 photo;
 vec3 waterColor=vec3(0.);
 float weight=0.;
 #ifdef WATER
 weight=smoothstep(.13,.88,data.r);
 if(weight>.0001)waterColor=sea(data.g*63.75,view,d,lagoon,photo);
 else photo=orthophoto(site.xz);
 #else
 photo=orthophoto(site.xz);
 #endif
 vec3 c=waterColor;
 if(weight<1.){
  float grain=texture2D(ripples,site.xz*.57).b;
  vec3 land=stone(photo,data,normalize(up),grain)*shade;
  c=mix(land,waterColor,weight);
 }
 // Exact geographic crop. At shallow angles the outer boundary dissolves
 // into the same atmospheric color as the sky instead of extending the map.
 vec2 limits=abs(site.xz)/vec2(384.,288.);
 float edge=smoothstep(.74,.998,max(limits.x,limits.y));
 c=mix(c,horizon,smoothstep(220.,720.,d)*.32);
 if(edge>.0001)c=mix(c,skyColor(-view),edge);
 gl_FragColor=vec4(c,1.);
}`;
