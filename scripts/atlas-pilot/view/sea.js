// Periodic multi-octave value noise. RG store wave slopes, B the cloud field.
// Generate once for the shared WebGL context instead of shipping a noise image.
export function waves(T){
 const n=256,mask=n-1,count=n*n,w=new Float32Array(count),f=new Float32Array(count);
 let seed=4793;
 function field(target,cols,rows,amp){
  const grid=new Float32Array(cols*rows);
  for(let k=0;k<grid.length;k++){seed=(Math.imul(1664525,seed)+1013904223)>>>0;grid[k]=seed/2147483648-1}
  for(let y=0;y<n;y++){
   const v=y*rows/n,b=Math.floor(v),p=b*cols,q=(b+1)%rows*cols;
   let z=v-b;z*=z*(3-2*z);
   for(let x=0;x<n;x++){
    const u=x*cols/n,a=Math.floor(u),c=(a+1)%cols;
    let t=u-a;t*=t*(3-2*t);
    target[y*n+x]+=amp*((1-z)*(grid[p+a]*(1-t)+grid[p+c]*t)+z*(grid[q+a]*(1-t)+grid[q+c]*t));
   }
  }
 }
 for(let d=4;d<=128;d*=2)field(f,d,d,d**-.42);
 for(let d=6;d<=48;d*=2)field(w,d,3*d,d**-.62);
 const rgba=new Uint8ClampedArray(4*count);
 function channel(c,sample){
  let sum=0,sq=0;
  for(let i=0;i<count;i++){const v=sample(i);sum+=v;sq+=v*v}
  const mean=sum/count,scale=39/Math.sqrt(sq/count-mean*mean);
  for(let i=0;i<count;i++)rgba[i*4+c]=127+scale*(sample(i)-mean);
 }
 channel(0,i=>w[(i&~mask)|((i+1)&mask)]-w[(i&~mask)|((i-1)&mask)]);
 channel(1,i=>w[(i+n)%count]-w[(i+count-n)%count]);channel(2,i=>f[i]);
 const t=new T.DataTexture(new Uint8Array(rgba.buffer),n,n,T.RGBAFormat);
 t.magFilter=T.LinearFilter;t.minFilter=T.LinearMipmapLinearFilter;t.generateMipmaps=true;
 t.wrapS=t.wrapT=T.RepeatWrapping;t.needsUpdate=true;return t;
}
