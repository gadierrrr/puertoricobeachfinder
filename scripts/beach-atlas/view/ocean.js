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
export const groundVertex=`
attribute float wet;
varying vec3 site;
varying vec3 up;
varying vec2 coord;
uniform float clock;
void main(){
 vec3 p=position;
 float w=sin(dot(p.xz,vec2(.13,.66))-clock*1.9+sin(p.x*.23));
 float s=sin(dot(p.xz,vec2(-.12,.32))-clock*1.29);
 p.y+=wet*(.121*w+.071*s);
 site=p;
 up=normal;
 coord=p.xz/vec2(768.,576.)+.5;
 gl_Position=projectionMatrix*viewMatrix*vec4(p,1.);
}`;
export const surfaceFragment=skyCode+`
uniform sampler2D aerial, relief;
uniform vec3 tint;
varying vec3 site;
varying vec3 up;
varying vec2 coord;
float luma(vec3 rgb){return dot(rgb,vec3(.24,.63,.13));}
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
// The distance field is derived from this scene's own water mask. Wave fronts
// follow bays and offshore rocks without needing a hardcoded coastal heading.
vec3 sea(vec3 photo,float shore,vec3 view,float d){
 float t=clock,night=mood.y,gold=mood.x;
 vec2 p=site.xz;
 vec4 a=texture2D(ripples,p*.044+vec2(.011,-.034)*t);
 vec4 b=texture2D(ripples,mat2(.86,-.51,.51,.86)*p*.094-vec2(.043,.054)*t);
 vec4 w=texture2D(ripples,p*.012+vec2(-.005,-.010)*t);
 vec4 m=texture2D(ripples,p*.256+(a.rg-.5)*.18-vec2(.04,.112)*t);
 float swell=sin(p.y*.88+p.x*.22-t*1.52+(w.b-.5)*5.6+(a.x+a.y)*1.6);
 vec2 wave=((a.rg-.5)*.34+(b.rg-.5)*.23+(w.rg-.5)*.38+(m.rg-.5)*.19+vec2(.014,.041)*swell);
 vec3 n=normalize(vec3(wave.x,1.,wave.y));
 vec3 ray=reflect(-view,n);
 float surf=1.-smoothstep(1.,23.,shore);
 vec2 drift=wave*(.75+1.8*(1.-surf));
 vec3 refracted=texture2D(aerial,coord+drift/vec2(768.,576.)).rgb;
 photo=mix(photo,refracted,.35*smoothstep(0.,2.5,shore));
 float y=luma(photo);
 float turquoise=satur(.26*surf+1.18*(y-.13)+.72*(photo.g-photo.r));
 vec3 depth=mix(vec3(.027,.228,.353),vec3(.018,.567,.662),smoothstep(.00,.61,turquoise));
 depth=mix(depth,vec3(.327,.817,.761),smoothstep(.48,1.,turquoise));
 float fresh=smoothstep(.035,.26,max(photo.b,photo.g)-photo.r);
 vec3 water=clamp((photo-y)*1.13+y,.002,1.);
 vec3 c=mix(water,depth,.49-.235*fresh);
 c+=(w.b-.5)*.091+(b.b-.5)*.062+(m.r-.5)*.032;
 c+=dot(wave,vec2(.32,.79))*vec3(.12,.25,.28);
 c=mix(c,c*vec3(.62,.68,.82)+vec3(.072,.018,.043),gold);
 c=mix(c,c*vec3(.095,.185,.276)+vec3(.006,.018,.046),night);
 float fres=.042+.66*pow(1.-satur(dot(view,n)),3.);
 vec3 air=mix(horizon,zenith,pow(satur(ray.y),.69));
 c=mix(c,air,fres+.115*gold);
 // Broken wave fronts, shore wash and bubbles. No liquid or foam is
 // drawn outside the soft shoreline weight in the caller.
 float spray=dot(vec4(w.b,b.b,m.b,a.r),vec4(.28,.36,.25,.11));
 float crest=1.29*shore+t*1.87+(w.b-.5)*4.+(b.g-.5)*2.;
 float lace=(1.-smoothstep(.14,1.34,abs(shore-.55-.43*sin(.63*crest))))*.65;
 float wash=(1.-smoothstep(.6,5.4,shore))*smoothstep(.39,.75,spray+.1*sin(crest));
 float rolling=surf*smoothstep(.74,.99,sin(crest))*smoothstep(.46,.68,spray);
 float foam=satur(max(lace,wash)+rolling*.78+smoothstep(.64,.88,spray)*surf*.52);
 vec3 white=mix(vec3(.94,1.,1.),vec3(1.,.78,.64),gold);
 white=mix(white,vec3(.21,.34,.51),night);
 c=mix(c,white,foam*(.62+.30*m.r));
 float glint=satur(dot(ray,sunDir));
 float flicker=smoothstep(.72,.93,b.r*.42+a.x*.43+.16+m.g*.22);
 float spec=.18*pow(glint,27.)+.67*pow(glint,250.)+1.56*pow(glint,1100.);
 c+=sunlight*(spec+flicker*smoothstep(.41,.98,glint)*.62);
 return c;
}
void main(){
 vec4 data=texture2D(relief,coord);
 vec3 photo=texture2D(aerial,coord).rgb;
 vec3 view=normalize(cameraPosition-site);
 float d=distance(cameraPosition,site);
 float grain=texture2D(ripples,site.xz*.57).b;
 vec3 c=stone(photo,data,normalize(up),grain);
 #ifdef WATER
 float weight=smoothstep(.13,.88,data.r);
 if(weight>.0001)c=mix(c,sea(photo,data.g*63.75,view,d),weight);
 #endif
 // Exact geographic crop. At shallow angles the outer boundary dissolves
 // into the same atmospheric color as the sky instead of extending the map.
 vec2 limits=abs(site.xz)/vec2(384.,288.);
 float edge=smoothstep(.74,.998,max(limits.x,limits.y));
 c=mix(c,horizon,smoothstep(220.,720.,d)*.32);
 if(edge>.0001)c=mix(c,skyColor(-view),edge);
 gl_FragColor=vec4(c,1.);
}`;
