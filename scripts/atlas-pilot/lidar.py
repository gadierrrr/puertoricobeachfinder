"""Crop NOAA Digital Coast's 2018 USGS PR point clouds to the visible 1 m DEM.

Python 3.11+, laspy==2.7.0, lazrs==0.9.0, numpy, scipy, pyproj and curl.
Example (run from pilots/):
    python atlas/lidar.py --rows work/rows.json --dem ../beach-cloud/build/final/dem \
        --out work/heights --cache work/lidar-src

The matching 2018 USGS raster STAC (9101) is used ONLY for tile footprints.
The point source is NOAA 9102 COPC, classified ground and unclassified returns.
Ground reference is the supplied terrain, potentially from a different survey.
No tree/roof labels are invented. A zero count means unknown, including water.
Use --ephemeral in bounded CI workspaces to discard newly fetched COPC tiles.
"""
import argparse
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
from pathlib import Path
import re
import subprocess
from urllib.parse import urlsplit

import laspy
import numpy as np
from pyproj import Transformer
from scipy.ndimage import map_coordinates

ROOT = 'https://noaa-nos-coastal-lidar-pds.s3.amazonaws.com/'
INDEX = ROOT + 'dem/USGS_PostMaria_PuertoRico_DEM_2018_9101/stac/noaa_item_collection_m9101.json'
CLOUD = ROOT + 'laz/geoid18/9102/stac/collection.json'
H, W = 576, 768
N = H * W
TO_WGS = Transformer.from_crs(6566, 4326, always_xy=True)
TO_UTM = Transformer.from_crs(6566, 6348, always_xy=True)
TO_SCENE = Transformer.from_crs(6348, 6566, always_xy=True)


def fetch(url, path):
    if not url.startswith(ROOT) or '..' in urlsplit(url).path.split('/'):
        raise ValueError('Unexpected URL ' + url)
    if not path.is_file():
        part = path.with_suffix(path.suffix + '.part')
        subprocess.run(['curl', '-fsS', '--connect-timeout', '20', '--max-time', '480',
                        '--retry', '3', '-o', str(part), url], check=True)
        part.replace(path)
    return path


def catalog(cache):
    idx = json.loads(fetch(INDEX, cache/'9101.json').read_bytes())['features']
    footprints = [(x['id'].rsplit('_', 1)[-1], x['bbox']) for x in idx]
    collection = json.loads(fetch(CLOUD, cache/'9102.json').read_bytes())
    links = {x['href'].rsplit('_', 1)[-1].split('.')[0]: x['href']
             for x in collection['links'] if x['rel'] == 'item'}
    return footprints, links, collection['title']


def acquire(cache, key, item_url):
    if not re.fullmatch(r'[0-9]{2}[A-Z]{3}[0-9]{8}', key):
        raise ValueError('Unexpected key ' + key)
    item = json.loads(fetch(item_url, cache/(key+'.json')).read_bytes())
    prop = item['properties']
    url, = [a['href'] for a in item['assets'].values() if a['href'].endswith('.copc.laz')]
    if prop['license'] != 'CC-BY-1.0' or not url.endswith(key+'.copc.laz'):
        raise ValueError('Unexpected license or asset ' + item_url)
    path = fetch(url, cache/(key+'.copc.laz'))
    with path.open('rb') as stream:
        digest = hashlib.file_digest(stream, 'sha256').hexdigest()
    return path, dict(key=key, stac=item_url, url=url, sha256=digest, license=prop['license'],
                      start=prop['start_time'], end=prop['end_time'], points=prop['pc:count'])


class Surface:
    def __init__(self):
        self.top = np.full(N, -np.inf, np.float32)
        self.cls = np.zeros(N, np.uint8)
        self.n = np.zeros(N, np.int64)
        self.ng = np.zeros(N, np.int64)
        self.sum = np.zeros(N)
        self.sq = np.zeros(N)

    def update(self, points, bounds, dem):
        if not len(points):
            return
        x, y = TO_SCENE.transform(points.x, points.y)
        x -= bounds[0]
        y = bounds[3] - y
        cls = np.asarray(points.classification)
        keep = ((x >= 0) & (x < W) & (y >= 0) & (y < H)
                & np.isin(cls, (1, 2, 3, 4, 5, 6, 17)) & (points.withheld == 0))
        x, y, cls = x[keep], y[keep], cls[keep]
        # The DEM includes 96 m horizontal and 72 m vertical outer margins.
        # Sample at each return coordinate before aggregating the 1 m cells.
        z = map_coordinates(dem, [y+71.5, x+95.5], order=1, prefilter=False)
        dz = (np.asarray(points.z)[keep] - z).astype(np.float32)
        valid = np.isfinite(dz)
        ix = (y[valid].astype(np.int32)*W + x[valid].astype(np.int32))
        dz, cls = dz[valid], cls[valid]
        np.maximum.at(self.top, ix, dz)
        top = (self.top[ix] == dz)
        self.cls[ix[top]] = cls[top]
        self.n += np.bincount(ix, minlength=N)
        self.ng += np.bincount(ix[cls == 2], minlength=N)
        self.sum += np.bincount(ix, weights=dz, minlength=N)
        self.sq += np.bincount(ix, weights=dz*dz, minlength=N)
        return dz[cls == 2]

    def arrays(self):
        count = np.maximum(self.n, 1)
        sd = np.sqrt(np.maximum(0, self.sq/count - (self.sum/count)**2))
        arrays = dict(h=np.maximum(self.top, 0), cls=self.cls,
                      n=np.minimum(self.n, 255).astype(np.uint8),
                      ng=np.minimum(self.ng, 255).astype(np.uint8), sd=sd.astype(np.float32))
        return {k: v.reshape(H, W) for k, v in arrays.items()}


def scene(row, args, footprints, links, title):
    slug = row['slug']
    if not re.fullmatch('[a-z0-9-]+', slug):
        raise ValueError('Invalid beach slug')
    with np.load(args.dem/(slug+'.npz'), allow_pickle=False) as data:
        z, m = data['z'], json.loads(str(data['meta']))
    if (z.shape != (720, 960) or m['epsg'] != 6566 or m['vertical_epsg'] != 6641
            or m['resolution_m'] != 1 or not m['north_up'] or m['slug'] != slug
            or max(abs(m['lat']-row['lat']), abs(m['lng']-row['lon'])) > 1e-7):
        raise ValueError('Pin or terrain mismatch ' + slug)
    cx, cy = m['center_x'], m['center_y']
    bounds = [cx-W/2, cy-H/2, cx+W/2, cy+H/2]
    left, bottom, right, top = TO_WGS.transform_bounds(*bounds)
    keys = sorted({key for key, (w,s,e,n) in footprints
                   if left < e and right > w and bottom < n and top > s})
    if not keys or set(keys) - links.keys():
        raise ValueError('Incomplete lidar catalog coverage: ' + slug)
    existing = {key for key in keys if (args.cache/(key+'.copc.laz')).exists()}
    box = np.array(TO_UTM.transform_bounds(*bounds))
    query = laspy.copc.Bounds(box[:2]-1, box[2:]+1)
    surface = Surface()
    sources = []
    sel = laspy.DecompressionSelection.base().decompress_z().decompress_classification().decompress_flags()
    with ThreadPoolExecutor(max_workers=args.jobs) as executor:
        for path, info in executor.map(lambda k: acquire(args.cache, k, links[k]), keys):
            with laspy.CopcReader.open(path, decompression_selection=sel) as reader:
                crs = reader.header.parse_crs()
                if ([c.to_epsg() for c in crs.sub_crs_list] != [6348, 6641]
                        or reader.header.point_count != info['points']):
                    raise ValueError('Unexpected source CRS or point count ' + str(path))
                points = reader.query(bounds=query)
                residuals = []
                for i in range(0, len(points), 500000):
                    residuals.append(surface.update(points[i:i+500000], bounds, z))
                info['queried'] = len(points)
                del points
                if residuals:
                    residuals = np.concatenate(residuals)
                    if len(residuals):
                        info['ground_offsets_m_p10_p50_p90'] = np.percentile(residuals, [10,50,90]).round(4).tolist()
                sources.append(info)
                print(slug, info['key'], info['queried'], info.get('ground_offsets_m_p10_p50_p90'), flush=True)
    result = surface.arrays()
    if not result['n'].any():
        raise ValueError('No usable returns for ' + slug)
    if not all(np.isfinite(a).all() and a.shape == (H, W) for a in result.values()):
        raise ValueError('Invalid height raster for ' + slug)
    meta = dict(slug=slug, center_x=cx, center_y=cy, bounds=bounds, epsg=6566,
                vertical_epsg=6641, resolution_m=1, north_up=True, units='metre',
                source=title, attribution='USGS via NOAA Digital Coast, derived height grid',
                license='CC-BY-1.0', license_url='https://creativecommons.org/licenses/by/1.0/',
                source_crs='EPSG:6348 + EPSG:6641', catalog=CLOUD, tile_index=INDEX,
                sources=sources, dem=m, returns=int(surface.n.sum()),
                method='Non-withheld ASPRS 1-6 and 17 minus bilinear terrain. No smoothing or datum correction.',
                bands=dict(h='maximum relative height, floored at zero', cls='ASPRS class at maximum',
                           sd='population standard deviation of relative heights',
                           n='all usable returns, capped at 255, 0 = unknown',
                           ng='ground class 2 returns, capped at 255'))
    temp = args.out/(slug+'.part.npz')
    np.savez_compressed(temp, **result, bounds=bounds, meta=json.dumps(meta))
    temp.replace(args.out/(slug+'.npz'))
    if args.ephemeral:
        for key in set(keys) - existing:
            (args.cache/(key+'.copc.laz')).unlink()
    print(slug, meta['returns'], 'returns;', np.sum(result['h'] > 2), 'cells above 2m', flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('rows', 'dem', 'out', 'cache'):
        parser.add_argument('--'+name, type=Path, required=True)
    parser.add_argument('--jobs', type=int, default=3)
    parser.add_argument('--ephemeral', action='store_true',
                        help='Remove newly downloaded COPC files after each scene')
    parser.add_argument('--slug', action='append', help='Optional repeated site filter')
    args = parser.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)
    args.cache.mkdir(parents=True, exist_ok=True)
    rows = json.loads(args.rows.read_text())
    if args.slug:
        rows = [r for r in rows if r['slug'] in args.slug]
        if {r['slug'] for r in rows} != set(args.slug):
            parser.error('Unknown slug requested')
    idx = catalog(args.cache)
    for row in rows:
        scene(row, args, *idx)


if __name__ == '__main__':
    main()
