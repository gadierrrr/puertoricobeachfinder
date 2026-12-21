"""Use 2019 NOAA NGS DSS orthophotos where earlier imagery has gaps or glare.

Run after focus.py and before detail.py. The full orthomosaic is rendered to
the atlas's 40 cm grid. Its detail crop uses native 25 cm pixels. Only the
three RGB channels are used. No inpainting or color adjustment is applied.
"""
import argparse
from functools import lru_cache
from hashlib import sha256
import json
from pathlib import Path
from tempfile import TemporaryDirectory

import numpy as np
from affine import Affine
from PIL import Image

FOLDER = 'PuertoRico_RGBN_2019_10138'
SOURCE = 'https://www.fisheries.noaa.gov/inport/item/72657'
SITES = ('seven-seas-beach', 'sun-bay')


@lru_cache(maxsize=1)
def catalog(images):
    file = images.cache.parent/'ngs2019.json'
    root = images.ROOT+FOLDER+'/'
    if not file.is_file():
        blob = images.request(root+'stac/noaa_item_collection_m10138.json')
        file.write_bytes(blob)
    items = []
    for f in json.loads(file.read_bytes())['features']:
        a = f['assets']['data']
        if not a['href'].startswith(root):
            raise ValueError('Unexpected NGS source')
        items.append((f['bbox'], a['href'], a['proj:epsg'], Affine(*a['proj:transform'][:6]),
                      f['properties'].get('datetime')))
    return tuple(items)


def crop(images, region, resolution):
    left, bottom, right, top = images.transform(6566, 4326).transform_bounds(*region, densify_pts=4)
    w = round((region[2]-region[0])/resolution)
    h = round((region[3]-region[1])/resolution)
    result = np.zeros((h, w, 3), 'uint8')
    sources = []
    for src in catalog(images):
        west, south, east, north = src[0]
        if west > right or south > top or east < left or north < bottom:
            continue
        part = images.crop(src, region, 'ngs2019', result, resolution, level=0)
        if part and part['pixels']:
            if part['sample_m'] != .25:
                raise ValueError('Unexpected source pixel size for '+part['url'])
            sources.append(part)
        if (result.max(axis=2)>2).all():
            break
    if sum(s['pixels'] for s in sources) != w*h or not (result.max(axis=2)>2).all():
        raise ValueError('Incomplete NOAA NGS coverage for '+str(region))
    return Image.fromarray(result), sources


def fallback(images, region, state, dest):
    photo, sources = crop(images, region, .25)
    state.update(bounds=region, sources=sources, coverage=1.0, resolution=.25, metadata_url=SOURCE)
    photo.save(dest/'focus.webp', quality=79, method=5)
    state['sha256'] = digest(dest/'focus.webp')
    (dest/'focus.json').write_text(json.dumps(state, indent=2))


def digest(file):
    return sha256(file.read_bytes()).hexdigest()


def prepare(images, slug, folder, focus, staged):
    meta = json.loads((folder/'scene.json').read_bytes())
    if (meta['slug'] != slug or meta['crs'] != 6566 or meta['extent_m'] != [768,576]
            or meta['mode'] != '3d'):
        raise ValueError('Unexpected scene '+slug)
    hashes = {name:digest(folder/name) for name in ('aerial.webp','thumb.webp','ground.png')}
    if hashes != meta['hashes']:
        raise ValueError('Source hash mismatch '+slug)
    state = json.loads((focus/'focus.json').read_bytes())
    if 'sha256' in state and digest(focus/'focus.webp') != state['sha256']:
        raise ValueError('Source focus hash mismatch '+slug)
    cx, cy = images.transform(4326,6566).transform(meta['lon'],meta['lat'])
    x, z, w, h = state['window']
    region = [cx+x-w/2, cy-z-h/2, cx+x+w/2, cy-z+h/2]
    if ([w,h] != [240,192] or not np.allclose(region,state['bounds'],rtol=0,atol=.01)
            or not np.allclose([cx-384,cy-288,cx+384,cy+288],meta['bounds'],rtol=0,atol=.01)):
        raise ValueError('Misaligned scene '+slug)
    staged.mkdir()
    photo, sources = crop(images, meta['bounds'], .4)
    photo.save(staged/'aerial.webp', quality=79, method=5)
    photo.resize((384,288),Image.Resampling.LANCZOS).save(staged/'thumb.webp', quality=78)
    for name in ('aerial.webp','thumb.webp'):
        hashes[name] = digest(staged/name)
    meta.update(imagery=sources, photo_coverage=1.0, imagery_metadata_url=SOURCE,
                bytes=(staged/'aerial.webp').stat().st_size+(folder/'ground.png').stat().st_size,
                hashes=hashes)
    (staged/'scene.json').write_text(json.dumps(meta,ensure_ascii=False,separators=(',',':'))+'\n')
    fallback(images, region, state, staged)


if __name__ == '__main__':
    from focus import images
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ('scenes','focus','cache'):
        parser.add_argument('--'+key, type=Path, required=True)
    args = parser.parse_args()
    images.cache = args.cache/'ranges'
    images.cache.mkdir(exist_ok=True,parents=True)
    images.keep = True
    # Stage both before replacing any files. Never replace the existing terrain.
    with TemporaryDirectory(dir=args.scenes.parent) as temp:
        for slug in SITES:
            prepare(images, slug, args.scenes/slug, args.focus/slug, Path(temp)/slug)
        for slug in SITES:
            for path in sorted((Path(temp)/slug).iterdir()):
                parent = args.focus if path.stem == 'focus' else args.scenes
                dest = parent/slug/path.name
                expected = digest(path)
                path.replace(dest)
                if digest(dest) != expected:
                    raise ValueError('Write verification failed '+str(dest))
                print(slug, path.name, dest.stat().st_size, expected)
