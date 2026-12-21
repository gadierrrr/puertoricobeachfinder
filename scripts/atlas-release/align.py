"""Refresh survey imagery in one downloaded shard after the TIFF edge fix.

Run from the repository root:
    python3 scripts/atlas-release/align.py layers TARGET.json
Only target slugs present in this shard are updated. Survey geometry, terrain,
water masks, coordinates and source dates are preserved. Required NGS scenes
use the reviewed 2019 replacement even if an older survey job fell back.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import math
from pathlib import Path
import re
from tempfile import TemporaryDirectory

import numpy as np
from PIL import Image
from scipy.ndimage import distance_transform_edt

import enhance
from enhance import images, ngs, read, write

REQUIRED = Path(__file__).with_name('imagery.json')
SIZE = (1920, 1440)
PIXELS = math.prod(SIZE)
# Same threshold as the 2018 mosaic builder before it adds a different year.
MIN_FEMA = .99995
NAIP = {'dogmans-beach', 'playa-pelicano-caja-de-muertos'}


def provider(parts):
    keys = {'fema': images.SETS['geo'][0], 'ngs': ngs.FOLDER,
            'naip': images.SETS['naip'][0]}
    for name, folder in keys.items():
        if parts and all(s['url'].startswith(images.ROOT+folder+'/') for s in parts):
            return name
    return None


def check_image(file, size, digest):
    if not file.is_file() or ngs.digest(file) != digest:
        raise ValueError('Image checksum mismatch '+str(file))
    with Image.open(file) as im:
        if im.size != size or im.getexif().get(274, 1) != 1:
            raise ValueError('Unexpected dimensions or orientation '+str(file))
        im.load()


def verify(path):
    base = path/'base'
    info = read(base/'scene.json')
    stats = read(path/'detail.json')
    x, y = images.transform(4326, 6566).transform(info['lon'], info['lat'])
    if (info['slug'] != path.name or stats['slug'] != path.name or info['mode'] != '3d'
            or info['crs'] != 6566 or info['extent_m'] != [768,576]
            or not np.allclose(info['bounds'], [x-384,y-288,x+384,y+288], atol=.01, rtol=0)):
        raise ValueError('Unregistered input '+path.name)
    for name,size in [('aerial.webp', SIZE), ('thumb.webp',(384,288)), ('ground.png',(768,576))]:
        check_image(base/name, size, info['hashes'][name])
    if ngs.digest(path/'detail.bin') != stats['detail_sha256']:
        raise ValueError('Stale geometry '+path.name)
    return info, stats


def fema_crop(info):
    """Use original sheets in their original order, then adjacent FEMA sheets
    only if clipping the decoder padding exposes a real coverage gap.
    """
    tiles = enhance.geo_catalog()
    urls = list(dict.fromkeys(s['url'] for s in info['imagery']))
    a = np.zeros((SIZE[1],SIZE[0],3), dtype=np.uint8)
    parts = []
    def add(src):
        if not src[4].startswith('2018-'):
            raise ValueError('Unexpected FEMA vintage '+src[1])
        part = images.crop(src, info['bounds'], 'geo', a, .4, level=3)
        if part and part['pixels']:
            parts.append(part)
    for url in urls:
        add(tiles[url])
    if sum(p['pixels'] for p in parts) < PIXELS:
        l,b,r,t = images.transform(6566,4326).transform_bounds(*info['bounds'],densify_pts=4)
        for url, src in tiles.items():
            w,s,e,n = src[0]
            if url in urls or w>r or s>t or e<l or n<b:
                continue
            add(src)
            if sum(p['pixels'] for p in parts) == PIXELS:
                break
    coverage = sum(p['pixels'] for p in parts)/PIXELS
    if coverage < MIN_FEMA:
        raise ValueError(f"FEMA coverage {coverage:.7f} at {info['slug']}")
    return Image.fromarray(a), parts


def refresh_base(info, base, staged, kind):
    if kind == 'ngs':
        photo, parts = ngs.crop(images, info['bounds'], .4)
        info.update(replacement='ngs', imagery_metadata_url=ngs.SOURCE)
        quality, method, year = 87, 4, '2019'
    else:
        photo, parts = fema_crop(info)
        quality, method, year = 88, 3, '2018'
    if photo.size != SIZE or provider(parts) != kind or {s['date'][:4] for s in parts} != {year}:
        raise ValueError('Wrong crop or vintage '+info['slug'])
    coverage = sum(p['pixels'] for p in parts)/PIXELS
    if not (1 if kind == 'ngs' else MIN_FEMA) <= coverage <= 1:
        raise ValueError('Poor imagery coverage '+info['slug'])
    photo.save(staged/'aerial.webp', quality=quality, method=method)
    photo.resize((384,288),Image.Resampling.LANCZOS).save(staged/'thumb.webp', quality=78)
    for name in ('aerial.webp','thumb.webp'):
        info['hashes'][name] = ngs.digest(staged/name)
    info.update(imagery=parts, photo_coverage=round(coverage,5),
                bytes=(base/'ground.png').stat().st_size+(staged/'aerial.webp').stat().st_size)


def matching_focus(path, info, state, kind):
    sources = state.get('sources', [])
    if (kind not in ('ngs','fema') or provider(sources) != kind or state.get('coverage',0)<.999
            or not {s['url'] for s in sources} <= {s['url'] for s in info['imagery']}
            or state.get('resolution') != (.25 if kind=='ngs' else .125)):
        return False
    x,z,w,h = state['window']
    cx,cy = images.transform(4326,6566).transform(info['lon'],info['lat'])
    expected = [cx+x-w/2,cy-z-h/2,cx+x+w/2,cy-z+h/2]
    if (w,h)!=(240,192) or not np.allclose(state['bounds'],expected,atol=.01,rtol=0):
        return False
    file = path/'focus.webp'
    if not file.is_file() or ngs.digest(file)!=state.get('sha256'):
        return False
    check_image(file,(960,768) if kind=='ngs' else (1920,1536),state['sha256'])
    return True


def recover_ngs_chip(info, ground, staged):
    """A dark sample in a native chip can fail the strict NGS crop even
    with complete coverage at 40 cm. Accept only tiny, isolated holes.
    """
    state = enhance.focus.frame(ground)
    x,z,w,h = state['window']
    cx,cy = images.transform(4326,6566).transform(info['lon'],info['lat'])
    region = [cx+x-w/2,cy-z-h/2,cx+x+w/2,cy-z+h/2]
    tiles = {s[1]:s for s in ngs.catalog(images)}
    a = np.zeros((h*4,w*4,3), np.uint8)
    sources = []
    for part in info['imagery']:
        src = tiles[part['url']]
        used = images.crop(src,region,'ngs2019',a,.25,level=0)
        if used and used['pixels']:
            sources.append(used)
    missing = a.max(axis=2)<=2
    if missing.mean()>.001:
        return False
    if missing.any():
        distance, index = distance_transform_edt(missing,return_indices=True)
        if distance.max()>1:
            return False
        a[missing] = a[tuple(index[:,missing])]
    file = staged/'focus.webp'
    Image.fromarray(a).save(file,quality=79,method=5)
    state.update(bounds=region,sources=sources,coverage=float((~missing).mean()),
                 resolution=.25,nearest_filled_pixels=int(missing.sum()),
                 metadata_url=ngs.SOURCE,sha256=ngs.digest(file))
    write(staged/'focus.json',state)
    return True


def align(path, required):
    base = path/'base'
    info,stats = verify(path)
    kind = 'ngs' if required else provider(info['imagery'])
    if not kind or (kind == 'naip' and path.name not in NAIP):
        raise ValueError('No approved single-year provider for '+path.name)
    refresh = kind == 'ngs' or (kind == 'fema' and len(info['imagery'])>1)
    with TemporaryDirectory(dir=path) as folder:
        staged = Path(folder)
        if refresh:
            refresh_base(info,base,staged,kind)
        elif (info['photo_coverage']<MIN_FEMA or len({s['date'][:4] for s in info['imagery']})!=1
              or (kind=='fema' and not info['imagery'][0]['date'].startswith('2018-'))):
            raise ValueError('Poor original coverage or mixed dates '+path.name)
        old = read(path/'focus.json') if (path/'focus.json').exists() else {}
        valid = matching_focus(path,info,old,kind)
        status = {'ngs':'ngs2019','fema':'fema2018','naip':'naip_no_finer_source'}[kind]
        if not valid or kind=='ngs' or len(old.get('sources',[]))>1:
            result = enhance.focus_layer(info,base/'ground.png',staged)
            if result=='ngs_focus_gap' and recover_ngs_chip(info,base/'ground.png',staged):
                result = 'ngs2019'
            if result in ('ngs2019','fema2018'):
                if result!=status or not matching_focus(staged,info,read(staged/'focus.json'),kind):
                    raise ValueError('Misaligned refreshed focus '+path.name)
            elif valid:
                # A transient focus fetch must not discard an intact matching chip.
                (staged/'focus.json').unlink()
                (staged/'focus.webp').unlink(missing_ok=True)
                print('Kept same-source focus',path.name,result,flush=True)
            elif required:
                raise ValueError('Required NGS focus unavailable '+path.name+' '+result)
            else:
                status = result
        stats['focus_status'] = status
        info['aligned'] = True
        write(staged/'detail.json',stats)
        write(staged/'scene.json',info)
        # Do not touch the existing files until both layers have passed checks.
        if (staged/'focus.json').exists() and not (staged/'focus.webp').exists():
            (path/'focus.webp').unlink(missing_ok=True)
        for file in staged.iterdir():
            where = base if file.name in ('aerial.webp','thumb.webp','scene.json') else path
            file.replace(where/file.name)
    print(path.name,kind,'refreshed' if refresh else 'kept',info['photo_coverage'],status,flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('layers',type=Path)
    parser.add_argument('target',type=Path)
    parser.add_argument('--cache',type=Path,default=Path('inputs'))
    parser.add_argument('--workers',type=int,default=3)
    args = parser.parse_args()
    targets = read(args.target)
    if not isinstance(targets,list) or not all(isinstance(s,str) and re.fullmatch('[a-z0-9-]+',s) for s in targets):
        parser.error('TARGET must be an array of beach slugs')
    local = {p.name:p for p in args.layers.iterdir() if p.is_dir()}
    paths = [local[s] for s in sorted(set(targets)&local.keys())]
    required = set(read(REQUIRED))
    images.cache = args.cache/'ranges'
    images.cache.mkdir(exist_ok=True,parents=True)
    # A retry or a tiny-hole inspection reuses the exact downloaded COG blocks.
    images.keep = True
    # Load each shared catalog once before parallel crops.
    kinds = {'ngs' if p.name in required else provider(read(p/'base'/'scene.json')['imagery']) for p in paths}
    if 'ngs' in kinds:
        ngs.catalog(images)
    if 'fema' in kinds:
        enhance.geo_catalog()
    with ThreadPoolExecutor(args.workers) as pool:
        list(pool.map(lambda p:align(p,p.name in required),paths))
    print('Aligned',len(paths),'target scenes in this shard')


if __name__=='__main__':
    main()
