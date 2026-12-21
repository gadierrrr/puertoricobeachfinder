"""Derive compact geometry from co-registered first-surface and ground data.

Coordinates in the output use the upper-left of the 768 m x 576 m image.
Heights and roof elevations come from survey cells. Crown spacing, palm-like
forms, roof footprints and all material properties are estimates. This is
visualization data, neither an inventory of species nor a building survey.
"""
import argparse
import json
import math
import re
import struct
from pathlib import Path

import numpy as np
from PIL import Image
from scipy import ndimage as nd


W,H = 768,576
HEADER = struct.Struct('<4sIII')
TREE = struct.Struct('<HHhBB')
BLOCK = struct.Struct('<HHhhHHh')
SHAPE = (H,W)


def detect_roofs(z,h,good,green,sd,cls):
    """Separate coherent, locally smooth raised surfaces from porous foliage."""
    top=z+h
    mean=lambda v:nd.uniform_filter(v.astype(np.float32),size=3)
    n=mean(good)
    avg=mean(top*good)/np.maximum(.01,n)
    variance=mean((top**2)*good)/np.maximum(.01,n)-avg*avg
    flat=(variance<.22)&(mean(sd>.75)<.38)&(n>.54)
    seed=good&(h>2.6)&((flat&((mean(green)<.48)|(h>16)))|(cls==6))
    seed=nd.binary_opening(nd.binary_closing(seed,iterations=1),structure=np.ones((2,2)))
    idx,num=nd.label(seed)
    sizes=np.bincount(idx.ravel())
    blocks=[]
    no_trees=np.zeros_like(good)
    # Quantile bounds reduce the influence of stray returns at parapets.
    angles=np.arange(0,90,2)*math.pi/180
    co=np.cos(angles);si=np.sin(angles)
    for i,roi in enumerate(nd.find_objects(idx),1):
        if sizes[i]<15:
            continue
        y,x=np.where((idx[roi]==i)&good[roi])
        if len(x)<15:continue
        y+=roi[0].start;x+=roi[1].start
        if (green[y,x].mean()>.41 and np.median(h[y,x])<16
                and (cls[y,x]==6).mean()<.6) or (sd[y,x]>.86).mean()>.32:
            continue
        # Orient using minimum projected rectangle area. For irregular plan
        # shapes, divide along obstructed axes rather than enclosing empty bays.
        vx=x+.5;vy=y+.5
        width=np.ptp(vx[:,None]*co+vy[:,None]*si,axis=0)
        depth=np.ptp(vy[:,None]*co-vx[:,None]*si,axis=0)
        k=np.argmin((width+1)*(depth+1))
        a,b=co[k],si[k]
        u=vx*a+vy*b;v=vy*a-vx*b
        def split(ids,d):
            if len(ids)<14:return
            ux,vy_=u[ids],v[ids]
            l,r=ux.min(),ux.max()
            t,bottom=vy_.min(),vy_.max()
            w=r-l+1;depth=bottom-t+1
            if min(w,depth)<2.65:return
            y0,x0=y[ids],x[ids]
            heights=top[y0,x0]
            fill=len(ids)/(w*depth)
            # Split connected roof terraces when they span multiple floors.
            variation=np.ptp(np.percentile(heights,[10,90]))
            if (fill<.68 or variation>3.4) and d<4 and max(w,depth)>8:
                axis=ux if w>=depth else vy_
                centre=(axis.min()+axis.max())*.5
                cut=axis<centre
                split(ids[cut],d+1);split(ids[~cut],d+1)
                return
            if fill<.54 or variation>5 or w*depth<20:return
            mid_u,mid_v=(l+r)*.5,(t+bottom)*.5
            X,Y=mid_u*a-mid_v*b,mid_v*a+mid_u*b
            # Ground anchoring and roof level are measured in the DEM datum.
            low=float(z[y0,x0].min())-1
            high=float(np.median(heights))
            if high-low<3.2 or high-low>190:return
            blocks.append((X,Y,low,high,w+1.25,depth+1.25,angles[k]))
            no_trees[y0,x0]=True
        split(np.arange(len(y)),0)
    return blocks,nd.binary_dilation(no_trees,iterations=2)


def detect(z,h,wet,rgb,cls,sd,n):
    """Detect measured height peaks. Species are not encoded by the survey."""
    for arr in [h,z,wet,cls,sd,n]:
        if arr.shape!=SHAPE:raise ValueError('Incorrect raster alignment')
    # Treat narrow piers and isolated outcrops conservatively. Lidar returns
    # on a deck above the water can look like a series of short shrubs.
    shore=nd.uniform_filter(wet.astype(np.float32),size=21)
    good=np.isfinite(h)&(n>0)&~wet&(shore<.48)&~np.isin(cls,[7,9,17,18,20])
    h=np.where(good,np.clip(h,0,190),0)
    sd=np.nan_to_num(sd,nan=0.,posinf=0.)
    red,g,b=rgb.transpose(2,0,1)
    green=(g>red+1.5)&(g>b+5)&(g<172)
    roofs,mask=detect_roofs(z,h,good,green,sd,cls)
    # Reject isolated poles and abrupt outliers. Smooth only for picking
    # candidate locations. Keep the supported local lidar maximum as height.
    support=good&~mask&(h>2.25)&(h<28)
    mass=nd.uniform_filter(support.astype(np.float32),size=5)
    pigment=nd.gaussian_filter(green.astype(np.float32),1.4)
    porous=nd.uniform_filter((sd>.58).astype(np.float32),size=5)
    # Palm fronds on bright sand often fail a simple green threshold.
    # High return dispersion and vertical gaps also support a crown.
    foliage=support&((pigment>.34)|((porous>.34)&(pigment>.12))
                     |((porous>.62)&(h>4.8))|np.isin(cls,[3,4,5]))
    raw=h*support
    # Remove single-cell spikes before considering the local top.
    robust=np.minimum(raw,nd.rank_filter(raw,-2,size=3)+1.2)
    smooth=nd.gaussian_filter(robust,1.05)
    peaks=nd.maximum_filter(np.where(foliage,smooth,0),size=5)
    chosen=foliage&(smooth>=peaks)&(mass>.32)&(robust>2.45)&(smooth>1.7)
    # Cliffs and high-rise walls can also yield vertical clusters of returns.
    # Require continuous local support and keep clear of raised parapets.
    slope=nd.maximum_filter(z,size=5)-nd.minimum_filter(z,size=5)
    near_roof=nd.maximum_filter(mask,size=9)
    chosen&=(slope<3.4)&(~near_roof|((smooth<13)&(porous>.55)))
    spread=nd.distance_transform_edt(nd.binary_closing(support,iterations=1))
    tops=nd.maximum_filter(robust,size=3)
    Y,X=np.nonzero(chosen)
    order=np.argsort(-smooth[Y,X],kind='stable')
    # A sparse perimeter at the edge of an open grove distinguishes
    # isolated, narrow crowns from the more continuous broadleaf canopy.
    outer=nd.uniform_filter(support.astype(np.float32),size=13)
    used=np.zeros_like(good)
    trees=[]
    for j in order:
        y=int(Y[j]);x=int(X[j])
        if used[y,x]:continue
        high=float(tops[y,x])
        if high>13 and (porous[y,x]<.58 or smooth[y,x]<high*.70):continue
        if high>22 and (porous[y,x]<.83 or mass[y,x]<.82):continue
        dist=math.hypot(x+.5-W/2,y+.5-H/2)
        radius=min(6.0,high*.39+1.17,spread[y,x]*.76+1.4)
        palm=(high>=5.5 and (outer[y,x]<.63 or
             (outer[y,x]<.91 and porous[y,x]>.72 and high>11))
             and high>spread[y,x]*1.85 and porous[y,x]>.42)
        if palm:radius=min(4.25,high*.17+1.45)
        space=max(3 if dist<165 else 4 if dist<250 else 6,round(radius*.97))
        zone=np.s_[max(y-space,0):y+space+1,max(x-space,0):x+space+1]
        used[zone]=True
        trees.append((x+.5,y+.5,float(z[y,x]),high,radius,palm))
    return trees,roofs


def encode(trees,roofs,runs):
    # Little-endian BFD1. U16 x,z quarter metres, signed decimetre altitudes.
    # Trees use 0.2 m heights, 0.0625 m crown radii and one palm-shape bit.
    # Roof sizes use 0.0625 m and their azimuth is in ten-thousandth radians.
    if len(runs)%2 or any(not 0<=i<=W*H//4 for i in runs):
        raise ValueError('Invalid shelter runs')
    payload=bytearray(HEADER.pack(b'BFD1',len(trees),len(roofs),len(runs)))
    for x,y,ground,h,r,palm in trees:
        payload+=TREE.pack(round(x*4),round(y*4),round(ground*10),
                           round(h*5),round(r*16)|(128 if palm else 0))
    for x,y,low,high,width,depth,angle in roofs:
        payload+=BLOCK.pack(round(x*4),round(y*4),round(low*10),round(high*10),
                            round(width*16),round(depth*16),round(angle*10000))
    payload+=np.asarray(runs,dtype='<u4').tobytes()
    return payload


def build(row,heights,scenes,out):
    from water import shelter_runs
    slug=row['slug']
    if not re.fullmatch('[a-z0-9-]+',slug):raise ValueError('Invalid slug')
    folder=scenes/slug
    ground=folder/'ground.png'
    scene=json.loads((folder/'scene.json').read_text())
    if any(scene[k]!=row[k] for k in ('lat','lon','slug')):
        raise ValueError('Stale coordinates for '+slug)
    with Image.open(ground) as src:
        terrain=np.array(src.convert('RGB'))
    z=(terrain[:,:,0].astype(np.float32)*256+terrain[:,:,1]-1000)*.1
    wet=terrain[:,:,2]>96
    with Image.open(folder/'aerial.webp') as src:
        photo=np.array(src.convert('RGB').resize((W,H),Image.Resampling.BOX),dtype=np.float32)
    with np.load(heights/(slug+'.npz'),allow_pickle=False) as src:
        h=src['h'].astype(np.float32)
        cls=src['cls'] if 'cls' in src else np.zeros(SHAPE,np.uint8)
        n=src['n'] if 'n' in src else np.isfinite(h)
        sd=src['sd'].astype(np.float32) if 'sd' in src else np.zeros(SHAPE,np.float32)
        meta=json.loads(str(src['meta'])) if 'meta' in src else {}
        bounds=meta.get('bounds',src['bounds'] if 'bounds' in src else None)
        if (bounds is None or not np.allclose(bounds,scene['bounds'],rtol=0,atol=.01)
                or meta.get('epsg',6566)!=6566 or not meta.get('north_up',True)
                or meta.get('resolution_m',1)!=1 or meta.get('slug',slug)!=slug):
            raise ValueError('Misaligned point cloud for '+slug)
    trees,roofs=detect(z,h,wet,photo,cls,sd,n)
    runs=shelter_runs(ground)
    blob=encode(trees,roofs,runs)
    (out/slug).mkdir(exist_ok=True,parents=True)
    (out/slug/'detail.bin').write_bytes(blob)
    return dict(slug=slug,crowns=len(trees),palm_forms=sum(int(t[-1]) for t in trees),
                roof_sections=len(roofs),height_source='lidar',
                estimated=['crown radii','tree form','roof footprint','facade'],
                max_tree_m=round(max((t[3] for t in trees),default=0),2),
                tallest_section_m=round(max((r[3]-r[2]-1 for r in roofs),default=0),2),
                dry_lidar_fraction=round(float((n[~wet]>0).mean()),4),
                lagoon_runs=len(runs)//2,detail_bytes=len(blob))


def test():
    z=np.zeros(SHAPE,dtype=np.float32)
    y,x=np.indices(SHAPE)
    h=np.maximum(0,11-.53*((y-40)**2+(x-60)**2)).astype(np.float32)
    h[88:100,40:62]=8
    h[260:280,150:170]=42
    h[180:200,190:210]=9
    h[505,648]=30
    wet=(x>=180)&(x<215)
    photo=np.full((*SHAPE,3),140,np.float32);photo[:60,:,:]=[65,122,50]
    sd=np.where((y<60)&(h>0),h*.32,0)
    trees,roofs=detect(z,h,wet,photo,z,sd,np.ones_like(z))
    assert len(trees)==1 and trees[0][3]==11 and trees[0][-1]
    assert len(roofs)==2 and sorted(r[3] for r in roofs)==[8,42]
    data=encode(trees,roofs,[17,22])
    assert HEADER.unpack_from(data)==(b'BFD1',1,2,2)
    assert len(data)==16+TREE.size+2*BLOCK.size+8
    assert TREE.unpack_from(data,16)[:4]==(242,162,0,55)
    print('Tree, tower, roof, pole, wet-zone and packed-record tests passed.')


if __name__=='__main__':
    cli=argparse.ArgumentParser(description=__doc__)
    for k in ('rows','heights','scenes','out'):cli.add_argument('--'+k,type=Path)
    cli.add_argument('--self-test',action='store_true')
    args=cli.parse_args()
    if args.self_test:test()
    else:
        if not (args.rows and args.heights and args.scenes):
            cli.error('--rows, --heights, --scenes are required')
        for row in json.loads(args.rows.read_text()):
            print(json.dumps(build(row,args.heights,args.scenes,args.out or args.scenes)),flush=True)
