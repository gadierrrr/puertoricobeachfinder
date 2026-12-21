"""Align the animation mask with two photographed pools in Isabela.

Run after enhance.py on the staging copy, e.g. python3 pools.py layers.
Coordinates are hand estimates in the registered 2018 FEMA RGB crop,
0.4 m per pixel from the upper left, x east and y south. This is a
visual interpretation of one image date, not a surveyed water level,
a depth chart, an access point or an assertion about present conditions.
"""
import argparse
from hashlib import sha256
import json
import math
from pathlib import Path
import sys
from tempfile import TemporaryDirectory

import numpy as np
from PIL import Image, ImageDraw
from scipy import ndimage as nd

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'atlas-pilot'))
from detail import HEADER, TREE, BLOCK

TEODORO = 'pozo-teodoro'
PRINCESA = 'pocita-de-la-princes-beach'
# Fixed EPSG:6566 top-left corner and registered source tile suffixes.
CROPS = {
    TEODORO: (135919.46288,275585.19579,{'0647','0648','0747','0748'}),
    PRINCESA: (138217.77732,275192.56905,{'0947'}),
}
# Trace the clear, rippled areas landward of the rock shelves. Leave the
# exposed limestone, umbrellas and the ambiguous edge of the wash dry.
POOLS = {
    TEODORO: [
        (880,645),(893,624),(922,610),(952,614),(975,625),(1000,626),
        (1037,639),(1069,648),(1102,650),(1151,650),(1184,649),(1214,661),
        (1191,681),(1177,699),(1160,708),(1144,713),(1115,712),(1083,709),
        (1062,713),(1036,730),(1006,753),(977,772),(949,765),(927,749),
        (905,723),(892,698),(884,674)],
    PRINCESA: [
        (888,710),(933,707),(970,716),(999,719),(1033,697),(1077,679),
        (1107,690),(1120,719),(1127,752),(1143,782),(1154,815),(1173,834),
        (1201,847),(1247,861),(1271,857),(1304,843),(1337,859),(1328,884),
        (1336,920),(1351,945),(1379,948),(1393,954),(1386,966),(1357,968),
        (1323,963),(1271,953),(1230,949),(1185,937),(1143,919),(1107,904),
        (1064,886),(1025,869),(994,850),(974,835),(951,807),(930,777),
        (903,740),(885,730)],
}
# Teodoro's original hydro-flattened area crosses the broad dry sand east
# of the pool. Follow the seaward edge of the reef and the visible swash.
OUTER = [
    (920,514),(926,542),(948,556),(963,558),(972,574),(986,566),
    (994,582),(1007,596),(1020,581),(1038,598),(1049,598),(1056,579),
    (1072,572),(1094,576),(1117,596),(1144,601),(1160,623),(1184,624),
    (1203,615),(1220,602),(1247,600),(1267,608),(1275,636),(1264,674),
    (1267,711),(1280,755),(1311,787),(1357,818),(1406,838),(1467,877),
    (1522,907),(1580,943),(1639,985),(1704,1013),(1762,1048),
    (1823,1083),(1877,1120),(1920,1146)]


def polygon(points):
    im = Image.new('L', (1920,1440))
    ImageDraw.Draw(im).polygon(points, fill=255)
    return np.asarray(im.resize((768,576), Image.Resampling.BOX)) > 127


def patch(terrain, slug):
    wet = terrain[...,2] > 127
    original = wet.copy()
    y,x = np.indices(wet.shape)
    if slug == TEODORO:
        # Keep the western headland and unrelated terrain unchanged.
        use = (x >= 368) & (y >= 190)
        ocean = polygon([(920,0),(1920,0)] + OUTER[::-1])
        wet[use] = ocean[use]
        wet[(x >= 345) & (x < 368) & (y >= 224) & (y < 320)] = False
    pool = polygon(POOLS[slug])
    # Some of the 2018 pool margin is above the later measured water level.
    # Keep animated water off high banks and preserve every terrain height.
    decimetres = terrain[...,0].astype(np.int32)*256 + terrain[...,1] - 1000
    pool &= decimetres <= 9
    pool = nd.binary_fill_holes(nd.binary_opening(pool))
    wet |= pool
    blend = nd.binary_dilation(wet != original, iterations=5)
    filtered = np.rint(nd.gaussian_filter(wet.astype('float32'), .8) * 255)
    terrain[...,2][blend] = filtered[blend].astype(np.uint8)
    wet = terrain[...,2] > 127
    labels, _ = nd.label(wet)
    ocean = labels == labels[0,384]
    # On these two scenes, the closest large component to the original
    # pin is the POOL. Classifying by proximity would shelter the ocean.
    pool_id = int(np.bincount(labels[pool]).argmax())
    sheltered = labels == pool_id
    if (not wet[0,384] or not pool_id or np.any(sheltered & ocean)
            or not 2000 < sheltered.sum() < 19000):
        raise ValueError('Recheck separation of pool and ocean at '+slug)
    half = sheltered.reshape(288,2,384,2).sum(axis=(1,3)) >= 2
    half = nd.maximum_filter(half, size=5) & ~ocean.reshape(288,2,384,2).any(axis=(1,3))
    runs = np.flatnonzero(np.diff(np.r_[False,half.ravel(),False])).astype('<u4')
    return wet,ocean,sheltered,runs


def update(site):
    slug = site.name
    base = site/'base'
    scene, stats, focus = [json.loads(p.read_bytes()) for p in
                           (base/'scene.json',site/'detail.json',site/'focus.json')]
    x0,y0,tiles = CROPS[slug]
    urls = {s['url'].rsplit('/',1)[-1] for s in scene['imagery']}
    expected = {'2018_FEMA_PuertoRico_19QGA'+n+'_RGB.tif' for n in tiles}
    if (scene['slug'] != slug or stats['slug'] != slug or scene['crs'] != 6566
            or scene['extent_m'] != [768,576] or urls != expected
            or not np.allclose(scene['bounds'],[x0,y0-576,x0+768,y0],atol=.02,rtol=0)
            or not all(s['date'].startswith('2018-07-11') for s in scene['imagery'])):
        raise ValueError('Recheck source imagery and coordinates at '+slug)
    for name in ('ground.png','aerial.webp'):
        if sha256((base/name).read_bytes()).hexdigest() != scene['hashes'][name]:
            raise ValueError('Mismatched '+name+' at '+slug)
    with Image.open(base/'ground.png') as im:
        if im.size != (768,576) or im.mode != 'RGB':
            raise ValueError('Unexpected terrain at '+slug)
        terrain = np.array(im)
    heights = terrain[...,:2].copy()
    wet,ocean,pool,runs = patch(terrain,slug)

    blob = (site/'detail.bin').read_bytes()
    magic,trees,roofs,n = HEADER.unpack_from(blob)
    end = HEADER.size + trees*TREE.size + roofs*BLOCK.size
    if (magic != b'BFD1' or len(blob) != end+n*4 or n%2
            or trees != stats['crowns'] or roofs != stats['roof_sections']
            or sha256(blob).hexdigest() != stats['detail_sha256']):
        raise ValueError('Invalid detail package at '+slug)
    # The original lidar geometry is independent of this visual mask.
    blob = HEADER.pack(magic,trees,roofs,len(runs))+blob[HEADER.size:end]+runs.tobytes()
    stats.update(lagoon_runs=len(runs)//2,detail_bytes=len(blob),detail_sha256=sha256(blob).hexdigest())

    z,x = np.indices(wet.shape,dtype=float)
    x -= 383.5
    z -= 287.5
    def bearing(cx,cz,r):
        dx,dz = x-cx,z-cz
        weight = ocean*np.exp(-(dx*dx+dz*dz)/(2*r*r))
        return math.atan2(float((weight*dx).sum()),float((weight*dz).sum()))

    # Recenter the camera without moving the pin or misregistering the
    # already extracted high-resolution image, its bounds or its window.
    cx,cz = float(x[pool].mean()),float(z[pool].mean())
    focus.update(x=round(cx,2),z=round(cz,2),heading=round(bearing(cx,cz,55),5))
    edge = wet & ~nd.binary_erosion(wet,border_value=1)
    distance = float(np.hypot(x[edge],z[edge]).min())
    angle = bearing(0,0,135)
    scene.update(water_fraction=round(float(wet.mean()),4),dry_cells=int((~wet).sum()),
                 distance_to_mask_m=round(distance,1),heading=round(math.atan2(-math.sin(angle),-math.cos(angle)),5),
                 animation_mask='Approximate pool and surf outlines traced from July 2018 FEMA imagery. Elevations unchanged.')
    with TemporaryDirectory(dir=site) as temp:
        stage = Path(temp)
        Image.fromarray(terrain).save(stage/'ground.png',compress_level=4)
        with Image.open(stage/'ground.png') as check:
            if not np.array_equal(np.asarray(check)[...,:2],heights):
                raise ValueError('Elevation changed at '+slug)
        scene['hashes']['ground.png'] = sha256((stage/'ground.png').read_bytes()).hexdigest()
        scene['bytes'] = (stage/'ground.png').stat().st_size+(base/'aerial.webp').stat().st_size
        (stage/'detail.bin').write_bytes(blob)
        for name,info in [('detail',stats),('focus',focus),('scene',scene)]:
            (stage/(name+'.json')).write_text(json.dumps(info,ensure_ascii=False,allow_nan=False,separators=(',',':'))+'\n')
        for name in ('ground.png','detail.bin','detail.json','focus.json','scene.json'):
            dest = base if name in ('ground.png','scene.json') else site
            (stage/name).replace(dest/name)
    return dict(slug=slug,calm_cells=int(pool.sum()),lagoon_runs=len(runs)//2,
                ground_sha256=scene['hashes']['ground.png'],detail_sha256=stats['detail_sha256'])


if __name__ == '__main__':
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('layers',type=Path)
    folder = cli.parse_args().layers
    if not folder.is_dir():
        cli.error('Missing staging directory')
    for slug in CROPS:
        if (folder/slug).is_dir():
            print(json.dumps(update(folder/slug)))
