"""Build a coordinate-locked review atlas. Never changes the live DB or serves a release."""
import argparse
import hashlib
import json
from collections import Counter
from pathlib import Path
from runtime import setup

ROOT = Path(__file__).resolve().parent
BATCH = ROOT.parents[1] / 'config/beach-pins/2026-12.json'
def read(path):
    return json.loads(path.read_text(encoding='utf-8'))

def write(path, obj):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(obj, ensure_ascii=False, allow_nan=False, separators=(',', ':')) + '\n')

def prepare(catalog):
    reviews = read(ROOT / 'review.json')
    changes = {p['slug']: p for p in read(BATCH)}
    if set(changes) != {s for s,v in reviews.items() if v[4] in ('changed','town')}:
        raise ValueError('Pin batch disagrees with review')
    result = []
    for b in read(catalog):
        if not b['is_beach']:
            continue
        s = b['slug']
        uid, lat, lon, town, status, shore = reviews.pop(s)
        if uid != b['id']:
            raise ValueError('Identity changed for '+s)
        original = dict(lat=lat, lng=lon, municipality=town)
        current = dict(lat=b['lat'], lng=b['lon'], municipality=b['municipality'])
        change = changes.get(s)
        if change:
            if change['id'] != uid or change['before'] != original:
                raise ValueError('Incorrect baseline for '+s)
            updated = change['after']
            if current not in (original, updated):
                raise ValueError('Stale proposal for '+s)
            b.update(before=original,lat=updated['lat'],lon=updated['lng'],municipality=updated['municipality'],
                     reason=change['reason'],sources=change['sources'])
        elif current != original:
            raise ValueError('Pin changed since review for '+s)
        b.update(status=status, shore_m=shore)
        result.append(b)
    if reviews:
        raise ValueError('Missing directory entries')
    return sorted(result, key=lambda b:(round(b['lon'],2), b['lat'], b['slug']))

def verify(folder, b):
    s = b['slug']
    record = read(folder / 'scene.json')
    if any(record.get(k)!=v for k,v in b.items()):
        raise ValueError('Stale scene '+s)
    photos = {'aerial.webp','thumb.webp'}
    names = {'3d': photos | {'ground.png'},'aerial':photos,'missing':set()}[record['mode']]
    if {x.name for x in folder.iterdir()} != names | {'scene.json'}:
        raise ValueError('Unexpected files in '+s)
    if {name:hashlib.sha256((folder/name).read_bytes()).hexdigest() for name in names} != record['hashes']:
        raise ValueError('Asset hash mismatch '+s)
    return record

def index(record):
    return {k:record[k] for k in ('slug','name','municipality','lat','lon','mode','status','water','bytes')}

def stage(rows, dest):
    if set((dest/'scenes').iterdir()) != {dest/'scenes'/b['slug'] for b in rows}:
        raise ValueError('Wrong scene set')
    cards = [index(verify(dest/'scenes'/b['slug'], b)) for b in rows]
    setup(dest)
    write(dest/'catalog.json', cards)
    print('Modes', Counter(c['mode'] for c in cards), 'Review', Counter(c['status'] for c in cards))

if __name__=='__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('command',choices=('prepare','stage'))
    parser.add_argument('catalog',type=Path)
    parser.add_argument('output',type=Path)
    parser.add_argument('--parts',type=int,default=1)
    parser.add_argument('--part',type=int,default=0)
    args=parser.parse_args()
    rows=prepare(args.catalog)
    if args.command=='prepare':
        i,n=args.part,args.parts
        if not 0<=i<n<=len(rows):parser.error('Invalid shard')
        write(args.output,rows[len(rows)*i//n:len(rows)*(i+1)//n])
    else:stage(rows,args.output)
