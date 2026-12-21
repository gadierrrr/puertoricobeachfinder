"""Fit a camera and a source-resolution detail crop to the marine shoreline."""
import argparse, json, sys
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
import numpy as np
from PIL import Image
from scipy import ndimage as nd
from water import coast
sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'beach-atlas'))
from pipeline import images

def frame(file):
    main=coast(file)
    yy,xx=np.indices(main.shape)
    xx=xx-383.5; yy=yy-287.5
    edge=main & ~nd.binary_erosion(main,border_value=1)
    if not edge.any():raise ValueError('Missing coastline')
    r,c=np.unravel_index(np.argmin(np.where(edge,xx**2+yy**2,np.inf)),main.shape)
    x,z=float(xx[r,c]),float(yy[r,c])
    # Aim from the sea. A local weighted mean avoids turning to face inland ponds.
    dx,dz=xx-x,yy-z
    weights=main*np.exp(-(dx**2+dz**2)/(2*55**2))
    angle=float(np.arctan2(np.sum(dx*weights),np.sum(dz*weights)))
    # Include a little more of the dry side in the full-resolution detail.
    return dict(x=x,z=z,heading=round(angle,5),window=[round(x-10*np.sin(angle)),round(z-10*np.cos(angle)),240,192])

def process(row):
    slug=row['slug']
    scene=args.scenes/slug
    state=frame(scene/'ground.png')
    dest=args.out/slug;dest.mkdir(parents=True,exist_ok=True)
    x,y=images.transform(4326,6566).transform(row['lon'],row['lat'])
    dx,dz,w,h=state['window']
    region=(x+dx-w/2,y-dz-h/2,x+dx+w/2,y-dz+h/2)
    b=images.transform(6566,4326).transform_bounds(*region,densify_pts=4)
    result=np.zeros((h*8,w*8,3),'uint8')
    sources=[]
    for src in catalog:
        d=src[0]
        if d[0]>b[2] or d[1]>b[3] or d[2]<b[0] or d[3]<b[1]:continue
        part=images.crop(src,region,'geo',result,.125,level=1)
        if part and part['pixels']:sources.append(part)
        if np.mean(result.max(axis=2)>2)>.99999:break
    ok=result.max(axis=2)>2
    if ok.mean()<.999 and slug=='seven-seas-beach':
        # 20QKF2133 contains no imagery here, even at native level 0.
        from ngs import fallback
        return fallback(images,region,state,dest)
    if ok.mean()<.999:raise ValueError(f'Insufficient 2018 coverage at {slug} ({ok.mean()})')
    if not ok.all():result=result[tuple(nd.distance_transform_edt(~ok,return_distances=False,return_indices=True))]
    out=dest/'focus.webp'
    Image.fromarray(result).save(out,quality=79,method=5)
    print(slug,state,out.stat().st_size,flush=True)
    state.update(bounds=region,sources=sources,coverage=ok.mean(),resolution=.125)
    (dest/'focus.json').write_text(json.dumps(state,indent=2))
if __name__=='__main__':
    parser=argparse.ArgumentParser()
    for k in ('rows','scenes','out'):parser.add_argument('--'+k,required=True,type=Path)
    args=parser.parse_args()
    images.cache=Path('inputs/ranges')
    images.cache.mkdir(exist_ok=True,parents=True)
    images.keep=False
    catalog=list(images.sources('geo'))
    with ThreadPoolExecutor(4) as pool:list(pool.map(process,json.loads(args.rows.read_bytes())))
