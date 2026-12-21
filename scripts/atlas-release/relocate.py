"""Rebuild corrected beach windows from the public catalog and survey sources.

Run from the checkout root with the Apex surveys job's Python and GDAL packages.
Only the named corrections are rebuilt. No database or deployment access.
"""
import argparse
import json
import math
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
from tempfile import TemporaryDirectory

HERE = Path(__file__).resolve().parent
ATLAS = HERE.parent/'beach-atlas'


def read(file):
    return json.loads(file.read_bytes())


def write(file, value):
    file.write_text(json.dumps(value, ensure_ascii=False, allow_nan=False, indent=1)+'\n')


def valid_point(point):
    if not isinstance(point,dict) or set(point) != {'lat','lng','municipality'}:
        return False
    lat, lon, town = (point[k] for k in ('lat','lng','municipality'))
    return (all(type(v) in (float,int) and math.isfinite(v) for v in (lat,lon))
            and 17 < lat < 19 and -69 < lon < -64 and isinstance(town,str) and bool(town.strip()))


def prepare(catalog, changes):
    by_slug = {r['slug']: r for r in catalog}
    if len(by_slug) != len(catalog) or len({r['id'] for r in catalog}) != len(catalog):
        raise ValueError('Duplicate public catalog identity')
    pilots = set(read(HERE.parent/'atlas-pilot/pilots.json'))
    result = {}
    for change in changes:
        slug = change['slug']
        if not re.fullmatch('[a-z0-9-]+',slug) or slug in result or slug in pilots:
            raise ValueError('Invalid, duplicate or pilot correction '+slug)
        base = by_slug.get(slug)
        if not base or base['id'] != change['id'] or base['is_beach'] is not True:
            raise ValueError('Catalog identity mismatch '+slug)
        before, after = change['before'], change['after']
        if not valid_point(before) or not valid_point(after) or before == after:
            raise ValueError('Invalid correction coordinates '+slug)
        actual = dict(lat=base['lat'],lng=base['lon'],municipality=base['municipality'])
        if before != actual:
            raise ValueError('Stale before position '+slug)
        sources = change.get('sources')
        if not (isinstance(change.get('reason'),str) and change['reason'].strip()
                and isinstance(sources,list) and sources and all(isinstance(s,str) and s.strip() for s in sources)):
            raise ValueError('Missing correction evidence '+slug)
        result[slug] = dict(id=base['id'], slug=slug, name=base['name'], is_beach=True,
                            lat=after['lat'], lon=after['lng'], municipality=after['municipality'],
                            before=before, reason=change['reason'], sources=sources, status='changed')
    return list(result.values())


def build(rows, work, out):
    work.mkdir(parents=True,exist_ok=True)
    out.mkdir(parents=True,exist_ok=True)
    for row in rows:
        if (out/row['slug']).exists():
            raise FileExistsError('Refusing to merge an old layer for '+row['slug'])
    write(work/'rows.json',rows)
    if not rows:
        print('No corrected windows requested.')
        return
    # Keep raw tiles, GDAL logs and reusable georeferenced caches outside the checkout's scripts.
    terrain = work/'terrain'
    terrain.mkdir(exist_ok=True)
    for file in (ATLAS/'terrain').iterdir():
        if file.suffix in ('.py','.sh'):
            shutil.copy2(file,terrain/file.name)
    gdal = dict(os.environ, PYTHON='/usr/bin/python3', DEM_MAP=str(work/'rows.json'),
                DEM_DIR=str(work/'dem'), DEM_WORKERS='3')
    gdal.pop('PYTHONPATH',None)
    subprocess.run(['bash','terrain/run.sh'],cwd=work,env=gdal,check=True)

    def run(script,*args):
        subprocess.run([sys.executable,script,*args], cwd=work,check=True)

    run(ATLAS/'pipeline/images.py','rows.json','--out','photos','--workers','3')
    with TemporaryDirectory(dir=work) as scratch, TemporaryDirectory(dir=out) as stage:
        stage, scratch = Path(stage), Path(scratch)
        scenes = scratch/'scenes'
        run(ATLAS/'pipeline/scenes.py','rows.json','--base','.','--out',scratch)
        replacements = scratch/'replacements'
        # These reframed sites reveal visible seams inside the 2018 mosaic.
        fixes = set(read(HERE/'imagery.json')) | {
            'balneario-punta-guilarte', 'playa-del-pueblo',
            'playa-pozuelo-guayama', 'punta-bandera-luquillo-pr',
        }
        corrections = []
        for row in rows:
            slug = row['slug']
            meta = read(scenes/slug/'scene.json')
            if meta['mode'] != '3d' or not meta['water']:
                raise ValueError('No verified terrain window for '+slug)
            years = {s['date'][:4] for s in meta['imagery']}
            if slug in fixes or len(years)>1:
                provider = 'naip' if slug=='balneario-tres-hermanos' else 'ngs'
                corrections.append(dict(row,replacement=provider))
        if corrections:
            write(scratch/'repairs.json',corrections)
            run(HERE/'rephoto.py','--rows',scratch/'repairs.json','--scenes',scenes,
                '--out',replacements,'--discover-replacements','--workers','2')
            for row in corrections:
                name = row['slug']
                if not (replacements/name/'scene.json').is_file():
                    raise ValueError('No seamless replacement for '+name)
                shutil.copytree(replacements/name,scenes/name,dirs_exist_ok=True)
        run(HERE/'enhance.py','--rows','rows.json','--scenes',scenes,'--dem','dem',
            '--cache','inputs','--out',stage)
        for row in rows:
            slug = row['slug']
            dest = stage/slug
            shutil.copytree(scenes/slug,dest/'base')
            meta = read(dest/'base/scene.json')
            if any(meta[k]!=row[k] for k in ('slug','id','lat','lon','municipality')):
                raise ValueError('Wrong relocated scene '+slug)
            if meta['photo_coverage'] < .9999 or len({s['date'][:4] for s in meta['imagery']}) != 1:
                raise ValueError('Incomplete or mixed-vintage imagery '+slug)
            focus = read(dest/'focus.json')
            lidar = read(dest/'lidar.json')
            detail = read(dest/'detail.json')
            if (bool(focus['resolution'])!=(dest/'focus.webp').is_file()
                    or detail['slug']!=slug or lidar['slug']!=slug
                    or detail['detail_bytes']!=(dest/'detail.bin').stat().st_size
                    or not (dest/'base/thumb.webp').is_file()):
                raise ValueError('Incomplete layer '+slug)
        for row in rows:
            name = row['slug']
            (stage/name).rename(out/name)
            print('Rebuilt',name,row['lat'],row['lon'],flush=True)


if __name__=='__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--catalog',type=Path,default=Path('build/catalog.json'))
    parser.add_argument('--corrections',type=Path,default=HERE/'corrections.json')
    parser.add_argument('--work',type=Path,default=Path('build/relocate'))
    parser.add_argument('--out',type=Path,default=Path('layers'))
    args = parser.parse_args()
    build(prepare(read(args.catalog),read(args.corrections)),args.work.resolve(),args.out.resolve())
