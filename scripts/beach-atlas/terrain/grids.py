from pathlib import Path
import json, math, os, concurrent.futures, subprocess, sys, time
from pyproj import Transformer
here=Path(__file__).resolve().parent
cache=here/'cache'
out=Path(os.environ.get('DEM_DIR',here.parent/'build'/'dem'))
cache.mkdir(exist_ok=True)
out.mkdir(parents=True,exist_ok=True)
map_path=Path(os.environ.get('DEM_MAP',here.parent/'inputs'/'map.json'))
catalog=json.loads(map_path.read_text())
if isinstance(catalog,dict):catalog=catalog['beaches']
for b in catalog:
    if 'lng' not in b:b['lng']=b['lon']
    if not b['slug'] or any(c not in 'abcdefghijklmnopqrstuvwxyz0123456789_-' for c in b['slug']):
        raise ValueError('Invalid slug')
    if not (17<b['lat']<19 and -69<b['lng']<-64):raise ValueError('Pin outside Puerto Rico')
if len({b['slug'] for b in catalog})!=len(catalog):raise ValueError('Duplicate slugs')
def current(b):
    file=out/(b['slug']+'.npz')
    if not file.exists():return False
    import numpy as np
    try:
        with np.load(file,allow_pickle=False) as data:
            m=json.loads(str(data['meta']))
            return m['lat']==b['lat'] and m['lng']==b['lng'] and m['slug']==b['slug'] and m['epsg']==6566
    except (KeyError,OSError,ValueError):return False
tiles={(d['x'],d['y']):d for d in json.loads((here/'index.json').read_text())}
t=Transformer.from_crs(4326,6566,always_xy=True)
def coords(b):
    return t.transform(b['lng'],b['lat'])
def need(b):
    x,y=coords(b)
    return [(i*1000,j*1000) for i in range(math.floor((x-480)/1000),math.floor((x+480)/1000)+1) for j in range(math.floor((y-360)/1000),math.floor((y+360)/1000)+1)]
def path(p):return cache/f'{p[0]}_{p[1]}.tif'
def fetch(p):
    link=tiles[p];tmp=path(p).with_suffix('.part')
    if path(p).exists() and path(p).stat().st_size==link['size']:return
    for i in range(3):
        r=subprocess.run(['curl','--connect-timeout','15','--max-time','72','--retry','1','-fsSL','-o',str(tmp),link['url']])
        if r.returncode==0 and tmp.stat().st_size==link['size']:
            tmp.replace(path(p));return
        time.sleep(1)
    print('failed',link['url'],flush=True)
    return link['url']
if __name__=='__main__':
    targets=sorted(catalog,key=lambda b:0 if 'mar-chiquita' in b['slug'] or 'flamenco' in b['slug'] else 1)
    work=list(dict.fromkeys(p for b in targets if not current(b) for p in need(b) if p in tiles))
    print('required',len(work), 'missing',[(b['slug'],coords(b),b['lat'],b['lng']) for b in targets if not any(p in tiles for p in need(b))],flush=True)
    with concurrent.futures.ThreadPoolExecutor(max_workers=min(6,int(os.getenv('DEM_WORKERS',6)))) as pool:
        start=time.time();failures=[]
        for i,x in enumerate(pool.map(fetch,work)):
            if x:failures.append(x)
            if i%10==0:print('got',i+1,'of',len(work),'in',round(time.time()-start),'s',flush=True)
    if failures:raise SystemExit(f'{len(failures)} tiles failed, rerun to retry missing tiles')
    print('finished',len(work),'tiles')
