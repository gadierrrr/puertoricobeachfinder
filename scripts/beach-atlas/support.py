"""Rasterize NOAA CUSP marine boundaries for Puerto Rico, using Census Area
Water to identify the ocean side. Never supplies bathymetry or a tide forecast.

python support.py --rows build/rows.json --base build/final --cache cache
Dependencies: numpy, pyproj, pyshp, shapely>=2.1, rasterio.
"""
from __future__ import annotations
import argparse
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
from pathlib import Path
import re
import urllib.request
import zipfile

import numpy as np
from pyproj import Transformer
from rasterio.features import rasterize
from rasterio.transform import from_origin
import shapefile
import shapely
from shapely.geometry import LineString, shape, box

NOAA = "https://nsde.ngs.noaa.gov/downloads/N15W070.zip"
CENSUS = "https://www2.census.gov/geo/tiger/TIGER2025/AREAWATER/"
W, H = 768, 576
IMG = (H, W)
GRID = 6566
NOAA_PR = "PR"
# Islands, seawalls, riprap, mangroves and wharves count as shoreline.
# River edges help close the shoreline around tidal river mouths.
EXCLUDE = ("Natural.Great Lake", "Groin.", "Jetty.", "Breakwater.")
PT = Transformer.from_crs(4326, GRID, always_xy=True)
VEC = Transformer.from_crs(4269, GRID, always_xy=True)

def acquire(cache):
    cache.mkdir(exist_ok=True, parents=True)
    (cache / "water").mkdir(exist_ok=True)
    pairs = [(NOAA, cache / "N15W070.zip")]
    # 78 Puerto Rico municipios, including Florida 054.
    for code in sorted([*range(1,154,2),54]):
        name = f"tl_2025_72{code:03d}_areawater.zip"
        pairs.append((CENSUS + name, cache / "water" / name))
    def get(pair):
        url, path = pair
        if not path.exists():
            pending = path.with_suffix(".part")
            with urllib.request.urlopen(url,timeout=100) as h:
                pending.write_bytes(h.read())
            if not zipfile.is_zipfile(pending):
                raise ValueError("Bad source archive " + url)
            pending.replace(path)
        return dict(url=url, sha256=hashlib.sha256(path.read_bytes()).hexdigest())
    with ThreadPoolExecutor(5) as pool:
        return list(pool.map(get,pairs))

def projected(g):
    return shapely.transform(g,VEC.transform,interleaved=False)

class Coast:
    def __init__(self,cache):
        sea = []
        for path in sorted((cache/"water").glob("tl_2025_72???_areawater.zip")):
            with shapefile.Reader(str(path)) as sf:
                for item in sf.iterShapeRecords():
                    if item.record.MTFCC not in ("H2051","H2053"):
                        continue
                    geom = projected(shape(item.shape.__geo_interface__))
                    if not geom.is_valid:
                        geom = shapely.make_valid(geom)
                    sea.extend(shapely.get_parts(geom))
        if not sea:
            raise ValueError("Missing marine TIGER features")
        self.census = shapely.STRtree(sea)
        pieces, self.dates = [], []
        with shapefile.Reader(str(cache/"N15W070.zip")) as sf:
            for rec in sf.iterShapeRecords():
                if rec.record.FIPS_ALPHA != NOAA_PR or rec.record.ATTRIBUTE.startswith(EXCLUDE):
                    continue
                for geom in shapely.get_parts(projected(shape(rec.shape.__geo_interface__))):
                    coords = geom.coords
                    for j in range(0,len(coords)-1,512):
                        pieces.append(LineString(coords[j:j+513]))
                        self.dates.append(rec.record.SRC_DATE)
        if not pieces:
            raise ValueError("Missing NOAA coastline features")
        self.shore = shapely.STRtree(pieces)

    def mask(self,row,frame):
        x0,y0,x1,y1 = frame
        extent = box(*frame)
        trans = from_origin(x0,y1,1,1)
        # Clipping polygons before rasterization avoids expensive ocean-wide
        # geometries and retains small municipal boundary fragments.
        sea = [shapely.clip_by_rect(self.census.geometries[i],*frame)
               for i in self.census.query(extent)]
        sea = [v for v in sea if not v.is_empty]
        prior = rasterize(sea, out_shape=IMG, transform=trans, dtype="uint8") if sea else np.zeros(IMG,"uint8")
        sel = sorted(self.shore.query(extent,predicate="intersects"))
        dates = sorted({self.dates[i] for i in sel})
        stats = dict(cusp_dates=dates, census_water=round(float(prior.mean()),5))
        if not sel:
            return prior,dict(stats,method="census",reason="no NOAA line in window")
        # Local noding creates closed polygons for each side of every shoreline.
        # Detached or truncated segments cannot independently establish water.
        parts = shapely.intersection(self.shore.geometries[sel],extent)
        noded = shapely.union_all([extent.boundary,*parts])
        polys,cuts,loose,invalid = shapely.polygonize_full(shapely.get_parts(noded))
        faces = [p for p in polys.geoms if p.area > .2]
        stats.update(faces=len(faces),open_edges_m=round(loose.length+cuts.length+invalid.length,1))
        if len(faces)<2:
            return prior,dict(stats,method="census",reason="incomplete NOAA topology")
        # Derive a two-color labeling from shared edges. The baseline only
        # selects the wet color, retaining NOAA islands missing from Census.
        graph = shapely.STRtree(faces)
        links=[]
        for i,face in enumerate(faces):
            for j in graph.query(face):
                if i>=j:continue
                length=face.intersection(faces[j]).length
                if length>.01:links.append((length,i,int(j)))
        sides=np.arange(len(faces),dtype=np.int32)
        colors=np.zeros(len(faces),dtype=np.uint8)
        for _,i,j in sorted(links,reverse=True):
            if sides[i]==sides[j]:continue
            active=sides==sides[j]
            colors[active]^=1^int(colors[i])^int(colors[j])
            sides[active]=sides[i]
        labels = rasterize([(p,k) for k,p in enumerate(faces)],out_shape=IMG,
                           transform=trans,fill=0,dtype="int32")
        votes=np.bincount(labels.ravel(),weights=prior.ravel(),minlength=len(faces))
        areas=np.bincount(labels.ravel(),minlength=len(faces))
        for group in np.unique(sides):
            active=sides==group
            if np.sum((2*votes[active]-areas[active])*(1.-2.*colors[active]))>0:
                colors[active]^=1
        mask=colors[labels]
        # If an opening in the linework leaves a face spanning both sides,
        # use the Census polygon only within that conflicted face.
        conflict = np.minimum(votes,areas-votes)
        bad = (conflict > np.maximum(.25*areas, 6000)) & (stats["open_edges_m"]>100)
        if bad.any():
            fallback=bad[labels]
            mask[fallback]=prior[fallback]
            stats["fallback_fraction"]=round(float(fallback.mean()),5)
        stats["disagreement"]=round(float((prior!=mask).mean()),5)
        stats["method"]="mixed" if bad.any() else "noaa"
        return mask,stats

def frame_for(row,base):
    x,y=PT.transform(row["lon"],row["lat"])
    frame=[x-W/2,y-H/2,x+W/2,y+H/2]
    photo=base/"photos"/row["slug"]/"photo.json"
    if photo.exists():
        data=json.loads(photo.read_text())
        if data["crs"]!=GRID or not np.allclose(data["bounds"],frame,atol=.01,rtol=0):
            raise ValueError("Misaligned photo window: "+row["slug"])
        frame=data["bounds"]
    return frame

def run(rows,base,cache,output=None):
    output=output or base/"support"
    output.mkdir(exist_ok=True,parents=True)
    manifest=dict(epsg=GRID,shape=list(IMG),pixel_m=1,water=1,land=0,
                  sources=acquire(cache),results={})
    coast=Coast(cache)
    for row in rows:
        slug=row["slug"]
        if not re.fullmatch(r"[a-z0-9-]+",slug) or slug in manifest["results"]:
            raise ValueError("Invalid slug "+slug)
        frame=frame_for(row,base)
        mask,info=coast.mask(row,frame)
        info.update(bounds=frame,water_fraction=round(float(mask.mean()),5))
        dem=base/"dem"/(slug+".npz")
        if dem.exists():
            with np.load(dem,allow_pickle=False) as data:
                z=data["z"][72:648,96:864]
                meta=json.loads(str(data["meta"]))
                if meta["epsg"]!=GRID or not np.allclose(frame,np.asarray(meta["bounds"])+[96,72,-96,-72],atol=.01,rtol=0):
                    raise ValueError("Misaligned DEM window: "+slug)
            missing=~np.isfinite(z)
            info.update(missing=round(float(missing.mean()),5),
                        missing_outside_water=round(float((missing&(mask==0)).mean()),5),
                        high_terrain_in_water=round(float(((z>1.)&(mask==1)).mean()),5))
        if mask.dtype!=np.uint8 or mask.shape!=IMG or mask.max()>1:
            raise ValueError("Invalid mask "+slug)
        temp=output/(slug+".tmp")
        with temp.open("wb") as fp:
            np.save(fp,mask,allow_pickle=False)
        temp.replace(output/(slug+".npy"))
        manifest["results"][slug]=info
        if len(manifest["results"])%75==0:
            print(len(manifest["results"]), "masks",flush=True)
    (output/"sources.json").write_text(json.dumps(manifest,indent=1)+"\n")
    return manifest

if __name__=="__main__":
    cli=argparse.ArgumentParser(description=__doc__)
    cli.add_argument("--rows",type=Path,default=Path("build/rows.json"))
    cli.add_argument("--base",type=Path,default=Path("build/final"))
    cli.add_argument("--cache",type=Path,default=Path("cache"))
    cli.add_argument("--output",type=Path)
    args=cli.parse_args()
    run(json.loads(args.rows.read_text()),args.base,args.cache,args.output)
