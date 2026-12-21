"""Test empty visible windows against the USGS 2018 and 2015–17 bare-earth acquisitions.
The prior result remains unchanged when the second survey has no land. Never
replace a sea-only window with a fabricated flat plane or move its center.
"""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import urlsplit
import hashlib, json, os, subprocess
import numpy as np
from osgeo import gdal
from pyproj import Transformer
from grids import catalog, coords, out, here
from crop import write, W, H
gdal.UseExceptions()
root='https://noaa-nos-coastal-lidar-pds.s3.amazonaws.com/dem/'
surveys=[
    (9101,'USGS_PostMaria_PuertoRico_DEM_2018_9101','USGS 2018 via NOAA 9101',.5,60105),
    (8654,'PR_USGS_DEM_2015_8654','USGS 2015–2017 via NOAA 8654',1,55314)
]
archive=here/'historic'
archive.mkdir(exist_ok=True)
def fetch(url):
    parts=urlsplit(url)
    if parts.scheme!='https' or parts.hostname not in ['noaa-nos-coastal-lidar-pds.s3.amazonaws.com','noaa-nos-coastal-lidar-pds.s3.us-east-1.amazonaws.com']:raise ValueError('Unknown source '+url)
    f=archive/((hashlib.sha256(url.encode()).hexdigest()[:12]+'-' if parts.path.endswith('.tif') else '')+parts.path.split('/')[-1])
    if not f.exists():
        tmp=f.with_suffix('.part')
        subprocess.run(['curl','-fsSL','--max-time','80','--retry','3','--connect-timeout','16','-o',str(tmp),url],check=True)
        tmp.replace(f)
    return f
to_latlon=Transformer.from_crs(6566,4326,always_xy=True)
def intersect(features,m):
    left,bottom,right,top=to_latlon.transform_bounds(*m['bounds'])
    for d in features:
        w,s,e,n=d['bbox']
        if left<e and right>w and bottom<n and top>s:
            yield d['assets']['data']['href']
def load_meta(slug):
    with np.load(out/(slug+'.npz'),allow_pickle=False) as d:
        return json.loads(str(d['meta']))
def visible_land(z):
    # Only the central 768 by 576 metres have aerial imagery. Land in the
    # padding can belong to the mainland, even when the target island is absent.
    assert z.shape==(H,W)
    y,x=(H-576)//2,(W-768)//2
    return int(np.count_nonzero(z[y:y+576,x:x+768]>.25))
def missing_visible_land():
    for b in catalog:
        with np.load(out/(b['slug']+'.npz'),allow_pickle=False) as d:
            m=json.loads(str(d['meta']))
            if m['slug']!=b['slug'] or m['lat']!=b['lat'] or m['lng']!=b['lng']:
                raise ValueError('Stale DEM for '+b['slug'])
            count=visible_land(d['z']) if m['valid_pixels'] else 0
        if count<100:
            yield m
def compute(m,files,method):
    src=[gdal.Open(str(f)) for f in files]
    grid=gdal.Warp('',src,format='MEM',dstSRS='EPSG:6566',outputBounds=m['bounds'],width=W,height=H,
                   outputType=gdal.GDT_Float32,dstNodata=float('nan'),resampleAlg=method)
    assert grid.GetSpatialRef().GetAuthorityCode('PROJCS')=='6566'
    np.testing.assert_allclose(grid.GetGeoTransform(),[m['bounds'][0],1.,0.,m['bounds'][3],0.,-1.],rtol=0,atol=1e-5)
    z=grid.GetRasterBand(1).ReadAsArray()
    z[(z< -200)|(z>4000)]=np.nan
    return z
def survey(number,key,label,resolution,record,candidates=None):
    stac=f'{root}{key}/stac/noaa_item_collection_m{number}.json'
    method='average' if resolution==.5 else 'bilinear'
    if candidates is None:
        candidates=list(missing_visible_land())
    if not candidates:
        print('No empty visible DEM windows.');return []
    features=json.loads(fetch(stac).read_bytes())['features']
    uses={m['slug']:list(intersect(features,m)) for m in candidates}
    todo=list(dict.fromkeys(url for a in uses.values() for url in a))
    print('Alternate USGS survey',len(features),'tiles;',len(candidates),'missing windows;',len(todo),'intersecting alternate tiles.',flush=True)
    with ThreadPoolExecutor(max_workers=4) as pool:files=dict(zip(todo,pool.map(fetch,todo)))
    statuses={}
    for m in candidates:
        slug=m['slug'];urls=uses[slug]
        row=statuses[slug]=dict(urls=urls,status='no-overlap')
        if urls:
            z=compute(m,[files[u] for u in urls],method)
            land=visible_land(z); ok=np.isfinite(z)
            row.update(visible_land_pixels=land,valid_pixels=int(ok.sum()),status='insufficient-visible-land')
            if land>=100:
                row['status']='alternate'
                m.update(source=label,sources=urls,
                         metadata_url=f'https://www.fisheries.noaa.gov/inport/item/{record}',
                         source_details=[{'sha256':hashlib.sha256(files[u].read_bytes()).hexdigest()} for u in urls],
                         source_resolution_m=resolution,license='USGS via NOAA, no access restrictions. See InPort for use constraints.',valid_pixels=int(ok.sum()),
                         valid_fraction=float(ok.mean()),min_m=float(np.nanmin(z)),max_m=float(np.nanmax(z)),
                         resampling=method,fallback_reason='Fewer than 100 dry cells in the visible 768 x 576 m crop')
                write(z,m)
        print(slug,row['status'],row.get('visible_land_pixels',0),flush=True)
    (here/f'alternate-{number}.json').write_text(json.dumps(statuses,ensure_ascii=False,indent=2))
    return [m for m in candidates if statuses[m['slug']]['status']!='alternate']
if __name__=='__main__':
    candidates=list(missing_visible_land())
    for selection in surveys:
        candidates=survey(*selection,candidates=candidates)
