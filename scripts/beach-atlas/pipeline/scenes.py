"""Create a georeferenced and auditable static 3D scene for each directory row."""
import argparse, json, math, shutil, re, hashlib, time
from pathlib import Path
import numpy as np
from scipy import ndimage as nd
from PIL import Image
from concurrent.futures import ThreadPoolExecutor

def write_json(path,data):
    temp=path.with_suffix('.tmp')
    temp.write_text(json.dumps(data,ensure_ascii=False,allow_nan=False,separators=(',',':'))+'\n')
    temp.replace(path)

def components(a,n=100):
    idx,_=nd.label(a)
    ok=np.bincount(idx.ravel())>=n
    ok[0]=False
    return ok[idx]
def water_and_height(z,src):
    # Hydroflattened sea elevations vary between work units and may be positive.
    # A modal water surface is supported by a large area of repeated values.
    valid=np.isfinite(z)
    rgb=np.array(src.resize((768,576),Image.Resampling.BOX),dtype='float32')
    red,green,blue=rgb.transpose(2,0,1)
    ocean=(blue>red+7)&(green>red+4)&(blue>green*.70)
    missing=~valid
    mm=np.rint(np.nan_to_num(z,nan=-999)*1000).astype('int32')
    values,counts=np.unique(mm[valid&((z> -2.0)&(z<1.6))],return_counts=True)
    modes=values[counts>=950]
    wet=components(np.isin(mm,modes),220)
    # Require physical support next to voids before filling a water surface.
    # Retain measured flats in the near-shore zone. Never assign a depth.
    sea=float(np.median(z[wet])) if wet.any() else 0.
    missing_ids,n=nd.label(missing)
    if n:
        sizes=np.bincount(missing_ids.ravel())
        blue_counts=np.bincount(missing_ids.ravel(),weights=ocean.ravel())
        borders=nd.binary_dilation(wet,iterations=5)
        contact=np.bincount(missing_ids.ravel(),weights=borders.ravel())
        # Near estuaries the RGB water test alone misses sediment-rich water.
        # Require direct contact with a measured flat on 80% of the inner rim,
        # plus a connection to the edge of this window. No new land elevations.
        rim=missing&nd.binary_dilation(valid)
        rn=np.bincount(missing_ids.ravel(),weights=rim.ravel())
        same=np.bincount(missing_ids.ravel(),weights=(rim&nd.binary_dilation(wet,iterations=2)).ravel())
        edge=np.zeros(n+1,dtype=bool)
        edge[np.concatenate([missing_ids[0],missing_ids[-1],missing_ids[:,0],missing_ids[:,-1]])]=True
        open_rim=edge&(rn>90)&(same>=rn*.8)
        take=(sizes>=200)&((blue_counts>sizes*.48)|((contact>300)&(blue_counts>sizes*.1))|open_rim)
        take[0]=False
        open_water=take[missing_ids]
    else:open_water=missing
    wet|=open_water
    wet|=nd.binary_dilation(wet,iterations=3)&ocean&valid&(z<sea+.45)
    wet=nd.binary_closing(wet,iterations=2,border_value=1)&nd.binary_dilation(wet,iterations=2)
    wet=components(wet,240)
    land=valid&~wet
    fraction=float(wet.mean())
    water=bool(.003<fraction<.999 and land.sum()>250)
    if not water and fraction<.003:wet[:]=False
    h=z.copy()
    h[open_water]=sea
    holes=~np.isfinite(h)
    if holes.any():
        indices=nd.distance_transform_edt(holes,return_distances=False,return_indices=True)
        h[holes]=h[tuple(indices[:,holes])]
    if not np.isfinite(h).all():raise ValueError('Missing height grid')
    pack=np.clip(np.rint(h*10)+1000,0,65535).astype('uint16')
    alpha=np.rint(nd.gaussian_filter(wet.astype('float32'),.8)*255)
    data=np.stack((pack>>8,pack&255,alpha),axis=2).astype('uint8')
    # Camera lies on the landward side of the center. The distance weighting
    # helps with islands and beaches that have water on two sides.
    y,x=np.mgrid[-287.5:288:1.,-383.5:384:1.]
    w=wet*np.exp(-(x*x+y*y)/(2*135**2))
    dx=float((w*x).sum());dy=float((w*y).sum())
    heading=math.atan2(-dx,-dy) if water else .12
    boundary=wet&nd.binary_dilation(land)
    shore=round(float(np.sqrt((x[boundary]**2+y[boundary]**2).min())),1) if boundary.any() else None
    return data,dict(heading=round(heading,5),water=water,water_fraction=round(fraction,4),
       distance_to_mask_m=shore,void_fill_fraction=round(float(holes.mean()),4),water_fill_fraction=round(float(open_water.mean()),4),
       dry_cells=int(land.sum()),valid_fraction=round(float(valid.mean()),4))
def build(row,base,output):
    s=row['slug']
    if not re.fullmatch('[a-z0-9-]+',s):raise ValueError(s)
    target=output/'scenes'/s
    target.mkdir(parents=True,exist_ok=True)
    dem=base/'dem'/(s+'.npz'); photo=base/'photos'/s
    if not dem.is_file() or not (photo/'photo.json').is_file():return None
    with np.load(dem,allow_pickle=False) as t:
        meta=json.loads(str(t['meta']))
        z=t['z'][72:648,96:864].copy()
    p=json.loads((photo/'photo.json').read_text())
    if not np.allclose(p['bounds'],np.array(meta['bounds'])+[96,72,-96,-72],atol=.005,rtol=0):raise ValueError('Misaligned windows '+s)
    if abs(row['lon']-meta['lng'])>1e-7 or abs(row['lat']-meta['lat'])>1e-7:raise ValueError('Stale coordinates '+s)
    scene=dict(row)
    scene.update(dict(extent_m=[768,576],bounds=p['bounds'],crs=6566,terrain_source=meta['source'],
               terrain_files=meta['sources'],imagery=p['sources'],photo_coverage=round(p['coverage'],5),water=False,
               heading=0,mode='missing',vertical_epsg=meta.get('vertical_epsg',6641)))
    if p['coverage']>.01:
        for file in ('aerial.webp','thumb.webp'):shutil.copyfile(photo/file,target/file)
        scene['mode']='aerial'
        if p['coverage']>.97 and np.isfinite(z).sum()>600 and (z>.25).sum()>=100:
            with Image.open(target/'aerial.webp') as im:
                if im.size!=(1920,1440):raise ValueError('Unexpected image size '+s)
                packed,info=water_and_height(z,im)
            scene.update(info)
            if info['dry_cells']>300 and info['void_fill_fraction']<.15 and info['water_fraction']<.999:
                Image.fromarray(packed).save(target/'ground.png',compress_level=4)
                scene['mode']='3d'
    if scene['mode']!='3d':(target/'ground.png').unlink(missing_ok=True)
    if scene['mode']=='missing':
        for f in ['aerial.webp','thumb.webp']:(target/f).unlink(missing_ok=True)
    scene['bytes']=sum(f.stat().st_size for f in target.iterdir() if f.suffix in ['.png','.webp'] and f.name!='thumb.webp')
    scene['hashes']={f.name:hashlib.sha256(f.read_bytes()).hexdigest() for f in target.iterdir() if f.suffix in ['.png','.webp']}
    write_json(target/'scene.json',scene)
    return {k:scene[k] for k in ('slug','name','municipality','lat','lon','is_beach','mode','status','water','bytes') if k in scene}
def run(rows,base,out,partial=False,workers=3):
    with ThreadPoolExecutor(max_workers=workers) as pool:
        result=[r for r in pool.map(lambda x:build(x,base,out),rows) if r]
    if not partial and len(result)!=len(rows):raise RuntimeError(f'Incomplete sources {len(result)} / {len(rows)}')
    write_json(out/'catalog.json',result)
    print('Directory',len(result),'3D',sum(r['mode']=='3d' for r in result),'aerials',sum(r['mode']=='aerial' for r in result),'missing',sum(r['mode']=='missing' for r in result),flush=True)
if __name__=='__main__':
    p=argparse.ArgumentParser()
    p.add_argument('catalog',type=Path)
    p.add_argument('--base',type=Path,default=Path('build'))
    p.add_argument('--out',type=Path,default=Path('dist'))
    p.add_argument('--partial',action='store_true')
    args=p.parse_args()
    rows=[r for r in json.loads(args.catalog.read_text()) if r['is_beach']]
    run(rows,args.base,args.out,args.partial)
