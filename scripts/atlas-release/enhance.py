"""Build optional Apex layers for one release shard, never rewrite base assets.

Use --rows rows.json --dem dem --scenes scenes --out extra --cache inputs.
Each shard owns its cache. COPCs are prefetched two at a time, reused until
their last spatially adjacent crop and deleted. Only public provenance and
production geometry are emitted, never point clouds or intermediate rasters.
"""
import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from functools import lru_cache
import json
from pathlib import Path
import re
import subprocess
import sys
from tempfile import TemporaryDirectory
from urllib.error import URLError
from http.client import IncompleteRead, RemoteDisconnected

import numpy as np
from affine import Affine
from PIL import Image
from scipy import ndimage as nd

PILOT = Path(__file__).resolve().parents[1]/'atlas-pilot'
sys.path.insert(0, str(PILOT))
import detail
import focus
from focus import images
import lidar
import ngs
from water import shelter_runs


def read(file):
    return json.loads(file.read_bytes())


def write(file, value):
    file.write_text(json.dumps(value, allow_nan=False, ensure_ascii=False,
                               separators=(',', ':'))+'\n')


# Only network failures and documented gaps are optional. Bad hashes, unknown
# licenses, CRS mismatches, corrupt grids and coding errors fail the build.
def network_error(exc):
    if isinstance(exc, subprocess.CalledProcessError):
        if exc.cmd[0] == 'curl' and exc.returncode in (5,6,7,16,18,22,28,35,52,55,56,92):
            return 'source_fetch_failed_curl_'+str(exc.returncode)
    if isinstance(exc, (URLError, IncompleteRead, RemoteDisconnected, TimeoutError, ConnectionError)):
        return 'source_fetch_failed_'+str(getattr(exc, 'code', type(exc).__name__))
    if isinstance(exc, OSError) and str(exc) == 'Truncated COG':
        return 'source_fetch_truncated'
    return None


@lru_cache(maxsize=1)
def geo_catalog():
    folder, number = images.SETS['geo']
    root = images.ROOT+folder+'/'
    file = images.cache.parent/'geo.json'
    if not file.exists():
        file.write_bytes(images.request(root+f'stac/noaa_item_collection_m{number}.json'))
    entries = {}
    for item in read(file)['features']:
        a = item['assets']['data']
        url = a['href']
        if not url.startswith(root):
            raise ValueError('Untrusted imagery URL')
        entries[url] = (item['bbox'], url, a['proj:epsg'], Affine(*a['proj:transform'][:6]),
                        item['properties'].get('datetime'))
    return entries


def focus_layer(meta, ground, dest):
    try:
        state = focus.frame(ground)
    except ValueError as exc:
        if str(exc) != 'Missing coastline':
            raise
        state = dict(x=0, z=0, heading=meta['heading'], window=[0,0,240,192],
                     camera_reason='no_wet_edge_in_ground_grid')
    def base_only(reason):
        state.update(window=[0,0,0,0], resolution=0, coverage=0, sources=[], reason=reason)
        write(dest/'focus.json', state)
        return reason

    urls = list(dict.fromkeys(s['url'] for s in meta['imagery']))
    if not urls:
        raise ValueError('Missing imagery provenance')
    cx, cy = images.transform(4326,6566).transform(meta['lon'], meta['lat'])
    dx, dz, w, h = state['window']
    region = [cx+dx-w/2,cy-dz-h/2,cx+dx+w/2,cy-dz+h/2]
    try:
        if all('/'+ngs.FOLDER+'/' in u for u in urls):
            try:
                ngs.fallback(images, region, state, dest)
            except ValueError as exc:
                if not str(exc).startswith('Incomplete NOAA NGS coverage'):
                    raise
                return base_only('ngs_focus_gap')
            return 'ngs2019'
        if not all('/'+images.SETS['geo'][0]+'/' in u for u in urls):
            if all('/'+images.SETS['naip'][0]+'/' in u for u in urls):
                return base_only('naip_no_finer_source')
            return base_only('mixed_base_no_matching_focus')
        # Use only the exact source tiles already present in the orthomosaic.
        result = np.zeros((h*8,w*8,3), np.uint8)
        sources = []
        left,bottom,right,top = images.transform(6566,4326).transform_bounds(*region,densify_pts=4)
        for url in urls:
            src = geo_catalog()[url]
            west,south,east,north = src[0]
            if west>right or east<left or north<bottom or south>top:
                continue
            part = images.crop(src, region, 'geo', result, .125, level=1)
            if part and part['pixels']:
                sources.append(part)
            if (result.max(axis=2)>2).all():
                break
        ok = result.max(axis=2)>2
        if ok.mean() < .999:
            return base_only('fema_focus_gap')
        if not ok.all():
            result = result[tuple(nd.distance_transform_edt(~ok, return_distances=False, return_indices=True))]
        file = dest/'focus.webp'
        Image.fromarray(result).save(file, quality=79, method=5)
        state.update(bounds=region, sources=sources, coverage=float(ok.mean()), resolution=.125,
                     nearest_filled_pixels=int((~ok).sum()), sha256=ngs.digest(file))
        write(dest/'focus.json', state)
        return 'fema2018'
    except Exception as exc:
        reason = network_error(exc)
        if not reason:
            raise
        return base_only(reason)


def verify(row, scenes):
    slug = row['slug']
    if not re.fullmatch('[a-z0-9-]+', slug):
        raise ValueError('Invalid slug')
    path = scenes/slug
    meta = read(path/'scene.json')
    if any(meta[k] != row[k] for k in ('lat','lon','slug')):
        raise ValueError('Coordinates changed for '+slug)
    if meta['mode'] == 'aerial':
        return None
    x,y = images.transform(4326,6566).transform(row['lon'],row['lat'])
    if (meta['mode'] != '3d' or meta['crs'] != 6566 or meta['extent_m'] != [768,576]
            or not np.allclose(meta['bounds'],[x-384,y-288,x+384,y+288],rtol=0,atol=.01)):
        raise ValueError('Invalid base crop '+slug)
    for name in ['ground.png','aerial.webp']:
        if ngs.digest(path/name) != meta['hashes'][name]:
            raise ValueError('Stale '+name+' for '+slug)
    return meta


def empty_layer(meta, ground, dest, reason):
    runs = shelter_runs(ground)
    blob = detail.encode([], [], runs)
    (dest/'detail.bin').write_bytes(blob)
    stats = dict(slug=meta['slug'], crowns=0, palm_forms=0, roof_sections=0,
                 height_source='none', estimated=[], max_tree_m=0, tallest_section_m=0,
                 dry_lidar_fraction=0, lagoon_runs=len(runs)//2, detail_bytes=len(blob),
                 reason=reason)
    west,south,east,north = meta['bounds']
    provenance = dict(slug=meta['slug'], bounds=meta['bounds'], center_x=(west+east)/2,
                      center_y=(north+south)/2, epsg=6566, vertical_epsg=6641,
                      sources=[], returns=0, catalog=lidar.CLOUD, tile_index=lidar.INDEX,
                      available=False, reason=reason)
    return stats, provenance


def run(args, scratch):
    pilots = set(read(PILOT/'pilots.json'))
    rows = read(args.rows)
    if len(set(r['slug'] for r in rows)) != len(rows):
        raise ValueError('Duplicate slug in shard')
    scenes = []
    for row in rows:
        if row['slug'] not in pilots:
            meta = verify(row, args.scenes)
            if meta:
                scenes.append((row,meta))
    if not scenes:
        return
    scenes.sort(key=lambda pair: (pair[0]['lon'], pair[0]['lat'], pair[0]['slug']))
    cache = args.cache/'lidar'
    cache.mkdir(exist_ok=True, parents=True)
    images.cache = args.cache/'ranges'
    images.cache.mkdir(exist_ok=True, parents=True)
    images.keep = False
    unavailable = None
    try:
        footprints, links, title = lidar.catalog(cache)
    except Exception as exc:
        unavailable = network_error(exc)
        if not unavailable:
            raise
        footprints, links, title = [], {}, ''
    plans = []
    uses = Counter()
    for row,meta in scenes:
        x0,y0,x1,y1 = lidar.TO_WGS.transform_bounds(*meta['bounds'])
        tiles = {k:b for k,b in footprints if x0<b[2] and x1>b[0] and y0<b[3] and y1>b[1]}
        uses.update(tiles.keys() & links.keys())
        plans.append((row,meta,tiles))
    pending = {}
    retained = {k for k in uses if (cache/(k+'.copc.laz')).exists()}
    def acquire(key):
        try:
            lidar.acquire(cache, key, links[key])
            return None
        except Exception as exc:
            reason = network_error(exc)
            if not reason:
                raise
            return reason
    lidar_args = argparse.Namespace(out=scratch, cache=cache, dem=args.dem, jobs=1, ephemeral=False)
    try:
        with ThreadPoolExecutor(2) as downloads, ThreadPoolExecutor(1) as photos:
            for i,(row,meta,tiles) in enumerate(plans):
                slug = row['slug']
                ground = args.scenes/slug/'ground.png'
                dest = scratch/slug
                dest.mkdir()
                chip = photos.submit(focus_layer, meta, ground, dest)
                for _,_,nearby in plans[i:i+2]:
                    for k in sorted(nearby.keys() & links.keys()):
                        if k not in pending:
                            pending[k] = downloads.submit(acquire, k)
                gaps, usable = {}, []
                for k in sorted(tiles):
                    failure = pending[k].result() if k in links else 'no_catalog_item'
                    if failure:
                        gaps[k] = failure
                    else:
                        usable.append((k,tiles[k]))
                reason = unavailable or ('no_matching_copc' if not usable else None)
                if not reason:
                    try:
                        lidar.scene(row, lidar_args, usable, links, title)
                    except ValueError as exc:
                        if str(exc) != 'No usable returns for '+slug:
                            raise
                        reason = 'no_usable_lidar_returns'
                if reason:
                    stats, provenance = empty_layer(meta, ground, dest, reason)
                else:
                    raster = scratch/(slug+'.npz')
                    with np.load(raster, allow_pickle=False) as data:
                        provenance = json.loads(str(data['meta']))
                    stats = detail.build(row, scratch, args.scenes, scratch)
                    raster.unlink()
                    provenance['available'] = True
                provenance['missing_tiles'] = gaps
                stats['lidar_status'] = 'none' if reason else ('partial' if gaps else 'available')
                stats['focus_status'] = chip.result()
                stats['detail_sha256'] = ngs.digest(dest/'detail.bin')
                write(dest/'detail.json', stats)
                write(dest/'lidar.json', provenance)
                target = args.out/slug
                target.mkdir(exist_ok=True)
                if not (dest/'focus.webp').exists():
                    (target/'focus.webp').unlink(missing_ok=True)
                for file in sorted(dest.iterdir()):
                    file.replace(target/file.name)
                print(json.dumps(stats), flush=True)
                for k in tiles.keys() & links.keys():
                    uses[k] -= 1
                    if not uses[k]:
                        del pending[k]
                        if k not in retained:
                            (cache/(k+'.copc.laz')).unlink(missing_ok=True)
    finally:
        for k in uses.keys() - retained:
            for suffix in ('.copc.laz','.copc.laz.part'):
                (cache/(k+suffix)).unlink(missing_ok=True)


if __name__ == '__main__':
    cli = argparse.ArgumentParser(description=__doc__)
    for key in ['rows','dem','scenes','out','cache']:
        cli.add_argument('--'+key, type=Path, required=True)
    args = cli.parse_args()
    args.out.mkdir(exist_ok=True, parents=True)
    with TemporaryDirectory(dir=args.out) as temp:
        run(args, Path(temp))
