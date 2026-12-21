"""Replace seam-prone mosaics with complete, single-year NOAA crops in a new directory."""
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
import argparse,json,sys
sys.path[:0]=[str(Path(__file__).resolve().parents[1]/k) for k in ('beach-atlas','atlas-pilot')]
from pipeline import images
from PIL import Image
import numpy as np
import ngs

def naip(region):
    left,bottom,right,top=images.transform(6566,4326).transform_bounds(*region,densify_pts=4)
    pixels=np.zeros((1440,1920,3),dtype='uint8')
    parts=[]
    for src in naip_tiles:
        w,s,e,n=src[0]
        if w>right or e<left or s>top or n<bottom:continue
        v=images.crop(src,region,'naip',pixels,.4)
        if v and v['pixels']:parts.append(v)
        if (pixels.max(axis=2)>2).all():break
    if len({x['date'][:4] for x in parts})!=1 or not (pixels.max(axis=2)>2).all():
        raise ValueError('Incomplete NAIP vintage')
    return Image.fromarray(pixels),parts

def process(r):
    slug=r['slug'];src=args.scenes/slug
    if not slug.replace('-','').isalnum():raise ValueError('Invalid input')
    info=json.loads((src/'scene.json').read_bytes())
    if (r['lat'],r['lon'],slug)!=(info['lat'],info['lon'],info['slug']):raise ValueError('Misaligned imagery input')
    dest=args.out/slug
    if (dest/'scene.json').is_file():return
    provider=r.get('replacement','ngs')
    try:
        if provider=='naip': photo,parts=naip(info['bounds'])
        else:photo,parts=ngs.crop(images,info['bounds'],.4)
    except Exception as exc:
        if not (args.discover or args.discover_replacements):raise
        print('NGS GAP',slug,str(exc)[:135],flush=True)
        try:photo,parts=naip(info['bounds']);provider='naip'
        except Exception as e:
            print('NO REPLACEMENT',slug,str(e)[:140],flush=True);return
    if photo.size!=(1920,1440) or len({x['date'][:4] for x in parts})!=1:raise ValueError('Unexpected crop')
    dest.mkdir(exist_ok=True,parents=True)
    photo.save(dest/'aerial.webp',quality=87,method=4)
    photo.resize((384,288),Image.Resampling.LANCZOS).save(dest/'thumb.webp',quality=78)
    raw=(src/'ground.png').read_bytes()
    if sha256(raw).hexdigest()!=info['hashes']['ground.png']:raise ValueError('Invalid elevation checksum')
    (dest/'ground.png').write_bytes(raw)
    for key in ('thumb.webp','aerial.webp'):info['hashes'][key]=sha256((dest/key).read_bytes()).hexdigest()
    info.update(imagery=parts,photo_coverage=1.,bytes=len(raw)+(dest/'aerial.webp').stat().st_size,
                replacement=provider,imagery_metadata_url=ngs.SOURCE if provider=='ngs' else 'https://www.fisheries.noaa.gov/inport/item/69789')
    (dest/'scene.json').write_text(json.dumps(info,ensure_ascii=False,separators=(',',':')))
    print('OK',slug,provider,info['bytes'],flush=True)

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    for k in ('rows','scenes','out'):parser.add_argument('--'+k,type=Path,required=True)
    parser.add_argument('--discover',action='store_true')
    parser.add_argument('--discover-replacements',action='store_true')
    parser.add_argument('--workers',type=int,default=3)
    args=parser.parse_args()
    images.cache=Path('inputs/ranges');images.cache.mkdir(exist_ok=True,parents=True)
    images.keep=False
    rows=[r for r in json.loads(args.rows.read_bytes()) if args.discover or r.get('replacement')]
    if rows:
        if args.discover or any(r.get('replacement')=='ngs' for r in rows):ngs.catalog(images)
        naip_tiles=list(images.sources('naip')) if args.discover or args.discover_replacements or any(r.get('replacement')=='naip' for r in rows) else []
        with ThreadPoolExecutor(args.workers) as pool:list(pool.map(process,rows))
