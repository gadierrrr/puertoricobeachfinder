"""Crop public RGB orthophotos from NOAA Digital Coast; no Google map tiles."""
import argparse, json, concurrent.futures as cf, functools, sys, time, re, threading, urllib.request, io
from pathlib import Path
import numpy as np
import tifffile
from pyproj import Transformer
from rasterio.transform import from_origin
from rasterio.warp import reproject, Resampling
from affine import Affine
from PIL import Image
from hashlib import sha256

ROOT='https://coastalimagery.blob.core.windows.net/digitalcoast/'
SETS={'geo':('PuertoRico_2018_8633',8633),'naip':('PR_NAIP_2021_9825',9825)}
locks=[threading.Lock() for _ in range(127)]
limit=threading.Semaphore(14)
start=time.time()
def request(url,byte_range=None):
    if not url.startswith(ROOT):raise ValueError('Untrusted imagery host')
    h={'User-Agent':'PuertoRicoBeachFinder-3D/1.0 (+https://www.puertoricobeachfinder.com/)'}
    if byte_range:h['Range']='bytes=%s-%s'%byte_range
    for attempt in range(4):
        try:
            with limit,urllib.request.urlopen(urllib.request.Request(url,headers=h),timeout=45) as f:
                if byte_range and (f.status!=206 or not f.headers.get('Content-Range','').startswith('bytes %s-%s/'%byte_range)):
                    raise ValueError('Unusable byte range')
                data=f.read()
                if byte_range and len(data)!=byte_range[1]-byte_range[0]+1:raise IOError('Truncated COG')
                return data
        except Exception:
            if attempt==3:raise
            time.sleep(2**attempt)
def sources(key):
    folder,number=SETS[key]
    file=Path('inputs')/(key+'.json')
    if not file.exists():file.write_bytes(request(f'{ROOT}{folder}/stac/noaa_item_collection_m{number}.json'))
    for f in json.loads(file.read_bytes())['features']:
        a=f['assets']['data']
        if not a['href'].startswith(ROOT+folder+'/'):raise ValueError('STAC mismatch')
        yield (f['bbox'],a['href'],a['proj:epsg'],Affine(*a['proj:transform'][:6]),f['properties'].get('datetime'))
@functools.lru_cache(None)
def transform(src,dst):return Transformer.from_crs(src,dst,always_xy=True)
def read(url,a,b):
    k=sha256(url.encode()).hexdigest()[:24]+f'-{a}-{b}'
    path=cache/k
    with locks[hash(k)%len(locks)]:
        if path.is_file() and path.stat().st_size==b-a+1:return path.read_bytes()
        data=request(url,(int(a),int(b)))
        if a==0 or keep:
            part=path.with_suffix('.partial')
            part.write_bytes(data);part.replace(path)
        return data
def crop(src,region,key,result,res,level=3):
    box,url,epsg,aff,dt=src
    trans=transform(6566,epsg)
    left,bot,right,top=trans.transform_bounds(*region,densify_pts=4)
    with tifffile.TiffFile(io.BytesIO(read(url,0,65535))) as f:
        p=f.pages[level if key=='geo' else 0]
        if p.samplesperpixel<3 or p.planarconfig!=1:raise ValueError('Unexpected photometry '+url)
        aff=aff*Affine.scale(f.pages[0].imagewidth/p.imagewidth,f.pages[0].imagelength/p.imagelength)
        tw,th=p.tilewidth,p.tilelength
        x,y=(~aff)*(left,top);x1,y1=(~aff)*(right,bot)
        cols=(p.imagewidth+tw-1)//tw
        i,j=max(0,int((x-2)//tw)),max(0,int((y-2)//th))
        m,n=min(cols,int((x1+2)//tw)+1),min((p.imagelength+th-1)//th,int((y1+2)//th)+1)
        if i>=m or j>=n:return
        srcarray=np.zeros(((n-j)*th,(m-i)*tw,3),'uint8')
        wanted=[(row*cols+col,row-j,col-i) for row in range(j,n) for col in range(i,m)]
        blocks=[]
        for t,r,c in wanted:
            offset=p.dataoffsets[t];count=p.databytecounts[t]
            if not count:continue
            if blocks and 0<=offset-blocks[-1][1]<600000 and offset+count-blocks[-1][0]<9000000:
                blocks[-1][1]=offset+count;blocks[-1][2].append((t,offset,count,r,c))
            else:blocks.append([offset,offset+count,[(t,offset,count,r,c)]])
        for s,e,tiles in blocks:
            buf=read(url,s,e-1)
            for t,off,count,r,c in tiles:
                tile=p.decode(buf[off-s:off-s+count],t)[0]
                if tile is not None:srcarray[r*th:(r+1)*th,c*tw:(c+1)*tw]=tile[0,:,:,:3]
        # A TIFF decoder returns full tiles, including padding outside the
        # raster's south and east edges. Clip in source space before bilinear
        # resampling so that padding cannot darken or occlude the next sheet.
        srcarray=srcarray[:p.imagelength-j*th,:p.imagewidth-i*tw]
    arr=np.zeros_like(result)
    reproject(srcarray.transpose(2,0,1),arr.transpose(2,0,1),src_crs=epsg,src_transform=aff*Affine.translation(i*tw,j*th),dst_crs=6566,dst_transform=from_origin(region[0],region[3],res,res),resampling=Resampling.bilinear)
    ok=(arr.max(axis=2)>2)&(result.max(axis=2)<=2)
    np.copyto(result,arr,where=ok[:,:,None])
    return {'url':url,'date':dt,'pixels':int(ok.sum()),'sample_m':round(aff.a,4)}
def process(item):
    slug=item['slug']
    if not re.fullmatch('[a-z0-9-]+',slug):raise ValueError(slug)
    dest=output/slug;dest.mkdir(exist_ok=True)
    x,y=transform(4326,6566).transform(item['lon'],item['lat'])
    region=(x-384,y-288,x+384,y+288)
    if (dest/'photo.json').exists() and (dest/'aerial.webp').exists():
        old=json.loads((dest/'photo.json').read_text())
        if old['bounds']==list(region) and old['coverage']>.993:
            if slug!='dogmans-beach' or 'NAIP' in old['sources'][0]['url']:return 'skip'
    b=transform(6566,4326).transform_bounds(*region,densify_pts=4)
    image=np.zeros((1440,1920,3),'uint8');parts=[];err=[]
    for key in (('naip','geo') if slug=='dogmans-beach' else ('geo','naip')):
        for src in catalog[key]:
            d=src[0]
            if d[0]>b[2] or d[1]>b[3] or d[2]<b[0] or d[3]<b[1]:continue
            try:part=crop(src,region,key,image,.4)
            except Exception as e:
                msg=src[1]+' '+str(e)[:165];err.append(msg);print('WARN',slug,msg,flush=True);continue
            if part and part['pixels']:parts.append(part)
            if part and part['pixels'] and image.max(axis=2).min()>2:break
        if np.mean(image.max(axis=2)>2)>.99995:break
    cov=float((image.max(axis=2)>2).mean())
    meta=dict(bounds=region,crs=6566,coverage=cov,sources=parts,errors=err)
    if cov>0:
        im=Image.fromarray(image)
        im.save(dest/'temp.webp',quality=88,method=3)
        (dest/'temp.webp').replace(dest/'aerial.webp')
        im.resize((384,288),Image.Resampling.LANCZOS).save(dest/'thumb.webp',quality=78)
    (dest/'photo.json').write_text(json.dumps(meta,indent=1))
    return str(round(cov,4))+' '+str(len(parts))+' tiles'
if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('catalog')
    parser.add_argument('--out',default='build/img')
    parser.add_argument('--retain-ranges',action='store_true')
    parser.add_argument('--workers',type=int,default=8)
    args=parser.parse_args()
    keep=args.retain_ranges
    cache=Path('inputs')/'ranges';cache.mkdir(parents=True,exist_ok=True)
    output=Path(args.out);output.mkdir(parents=True,exist_ok=True)
    catalog={k:list(sources(k)) for k in SETS}
    rows=json.loads(Path(args.catalog).read_text())
    rows.sort(key=lambda r:(r['slug'] not in ['mar-chiquita','flamenco-beach','crash-boat-beach','playa-sucia'],round(r['lon'],2),r['lat']))
    failed=[]
    with cf.ThreadPoolExecutor(max_workers=args.workers) as pool:
        jobs={pool.submit(process,x):x['slug'] for x in rows}
        for i,j in enumerate(cf.as_completed(jobs),1):
            try:print(i,round(time.time()-start,1),jobs[j],j.result(),flush=True)
            except Exception as e:print('FAIL',jobs[j],repr(e),flush=True);failed.append(jobs[j])
    if failed:sys.exit('Failed '+str(failed))
