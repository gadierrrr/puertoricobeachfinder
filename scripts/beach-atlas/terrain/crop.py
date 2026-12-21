"""Reproject live WGS84 pins and area-average the D24 DEM onto an exactly centered metre grid."""
import argparse, collections, functools, hashlib, json, time
from pathlib import Path
import numpy as np
from osgeo import gdal
from grids import current, catalog, coords, here, need, out, path, tiles, cache

gdal.UseExceptions()
gdal.SetCacheMax(72*1024*1024)
W,H=960,720
@functools.lru_cache(8)
def read(p):
    file=path(p)
    if file.stat().st_size != tiles[p]['size']:raise RuntimeError('Wrong size '+str(file))
    src=gdal.Open(str(file))
    assert (src.RasterXSize,src.RasterYSize)==(2000,2000)
    assert src.GetGeoTransform()==(p[0],.5,0.,p[1]+1000,0.,-.5)
    assert src.GetSpatialRef().GetAuthorityCode('PROJCS')=='6566'
    band=src.GetRasterBand(1)
    a=band.ReadAsArray().astype('float32',copy=False)
    valid=(a!=band.GetNoDataValue())&np.isfinite(a)&(a>-200)&(a<4000)
    a[~valid]=0
    return a,valid,hashlib.sha256(file.read_bytes()).hexdigest()

def overlap(pixel,n):
    anchor=int(np.floor(pixel))
    f=pixel-anchor
    for k,weight in enumerate(((1-f)*.5,.5,f*.5)):
        offset=anchor+k
        lo=max(0,-(offset//2)); hi=min(n,1000-offset//2)
        if weight>0 and lo<hi:
            yield slice(lo,hi),slice(offset+lo*2,offset+hi*2,2),np.float32(weight)

def render(b):
    x,y=coords(b); left=x-W/2;top=y+H/2
    total=np.zeros((H,W),dtype='float32'); weights=np.zeros_like(total)
    sources=[];details=[]
    for p in need(b):
        if p not in tiles:continue
        a,valid,digest=read(p)
        sources.append(tiles[p]['url'])
        details.append({'sha256':digest,'workunit':tiles[p]['workunit'],'southwest':list(p)})
        for iy,sy,wy in overlap((p[1]+1000-top)*2,H):
            for ix,sx,wx in overlap((left-p[0])*2,W):
                w=wy*wx
                total[iy,ix]+=a[sy,sx]*w
                weights[iy,ix]+=valid[sy,sx]*w
    ok=weights>=.5
    z=np.full_like(total,np.nan)
    np.divide(total,weights,out=z,where=ok)
    meta=dict(slug=b['slug'],lat=b['lat'],lng=b['lng'],center_x=x,center_y=y,
          x=x,y=y,bounds=[left,top-H,left+W,top],epsg=6566,vertical_epsg=6641,nodata='NaN',
          source='USGS 3DEP PR_PuertoRicoUSVI_D24',sources=sources,source_details=details,
          resolution_m=1,source_resolution_m=.5,license='CC0-1.0',metadata_url='https://www.fisheries.noaa.gov/inport/item/80279',
          valid_fraction=float(ok.mean()),valid_pixels=int(ok.sum()),
          min_m=float(np.nanmin(z)) if ok.any() else None,max_m=float(np.nanmax(z)) if ok.any() else None,
          units='metre',resampling='area weighted, minimum 50% valid support',north_up=True)
    return z,meta

def write(z,meta):
    output=out/(meta['slug']+'.npz')
    tmp=output.with_suffix('.npz.tmp')
    with tmp.open('wb') as f: np.savez_compressed(f,z=z,meta=json.dumps(meta,ensure_ascii=False,allow_nan=False))
    tmp.replace(output)

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--follow',action='store_true',help='Consume tiles as grids.py fetches them')
    parser.add_argument('--prune',action='store_true',help='Remove raw tiles once their last scene is built')
    args=parser.parse_args()
    todo={b['slug']:b for b in catalog if not current(b)}
    counts=collections.Counter(p for b in todo.values() for p in need(b) if p in tiles)
    last=time.time()
    while todo:
        ready=[b for b in todo.values() if all(path(p).exists() for p in need(b) if p in tiles)]
        if not ready:
            if args.follow and time.time()-last<270:
                time.sleep(2);continue
            print('Still missing',list(todo),flush=True)
            return 1
        for b in ready:
            z,meta=render(b)
            write(z,meta)
            del todo[b['slug']]
            print(len(catalog)-len(todo),b['slug'],round(meta['valid_fraction'],4),meta['min_m'],meta['max_m'],flush=True)
            if args.prune:
                for p in need(b):
                    if p in tiles:
                        counts[p]-=1
                        if counts[p]==0:path(p).unlink(missing_ok=True)
            last=time.time()
    return 0
if __name__=='__main__':raise SystemExit(main())
