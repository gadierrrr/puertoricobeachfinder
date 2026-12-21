"""Package the ten SEO pilot scenes offline without changing any directory pins.

The workflow authenticates the source archive by digest before extraction.
This script checks the extracted assets, the unchanged directory coordinates
and every output byte. It never reads or emits a pin update batch.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import sys
from tempfile import TemporaryDirectory

SCRIPTS = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(SCRIPTS/'beach-atlas'))
sys.path.insert(0, str(SCRIPTS/'atlas-release'))
from runtime import THREE_FILES
from test_delivery import assets

RELEASE = re.compile(r'pr-[0-9]{8}-[0-9a-f]{12}')
COMPONENTS = ['aerial.webp', 'ground.png', 'focus.webp', 'detail.bin']
POSTERS = ('start-wide.webp', 'start-tall.webp')
PILOT_VIEW = ('detail.js', 'engine.js', 'guides.js', 'mark.svg', 'sea.js', 'style.css')


def require(ok, message):
    if not ok:
        raise ValueError(message)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def encode(obj):
    return (json.dumps(obj, ensure_ascii=False, allow_nan=False, separators=(',', ':'))+'\n').encode()


def indexed(rows):
    result = {r['slug']: r for r in rows}
    require(len(rows)==len(result), 'Duplicate catalog slug')
    return result


def groups():
    config = json.loads((SCRIPTS.parent/'config/3d/seo-pilot.json').read_bytes())
    pilot, control = config['pilot'], config['control']
    for group in (pilot, control):
        require(isinstance(group, list) and len(group)==len(set(group))==10 and
                all(re.fullmatch('[a-z0-9-]+', s) for s in group), 'Invalid pilot or control group')
    require(set(pilot).isdisjoint(control), 'Pilot overlaps control')
    require(set(pilot)==set(json.loads((SCRIPTS/'atlas-pilot/pilots.json').read_bytes())),
            'The authorized pilot must match the tested scenes')
    return pilot


def source(base, name):
    folders = list((base/'public/3d').iterdir())
    require(len(folders)==1 and RELEASE.fullmatch(folders[0].name), 'Expected one source release')
    old = folders[0].name
    require(old!=name, 'The pilot needs a new immutable release key')
    checks = {}
    for line in (base/'SHA256SUMS').read_text().splitlines():
        key, sep, path = line.partition('  ')
        require(sep and re.fullmatch('[0-9a-f]{64}',key) and path not in checks,
                'Invalid source checksum list')
        checks[path] = key

    def read(rel):
        path = base/rel
        require(path.resolve(strict=True)==path and path.is_file(), 'Unsafe asset '+rel)
        data = path.read_bytes()
        require(data and checks.get(rel)==digest(data), 'Source checksum mismatch '+rel)
        return data

    approved = json.loads(read('config/3d/'+old+'.json'))
    return approved, lambda key: read('public/3d/'+old+'/'+key)


def scene(card, original, approved, read):
    slug, packet = card['slug'], card['packet']
    require(re.fullmatch(r'[a-f0-9]{16}\.bin',packet) and card['poster'] is True
            and card['mode']=='3d', 'Invalid pilot scene '+slug)
    require(original['is_beach'] is True and
            all(card[k]==original[k] for k in ('slug','lat','lon','municipality')) and
            approved==dict(lat=original['lat'],lng=original['lon']), 'Directory mismatch '+slug)
    folder = 'scenes/'+slug+'/'
    result = {folder+k:read(folder+k) for k in (packet,'scene.json','thumb.webp',*POSTERS)}
    meta = json.loads(result[folder+'scene.json'])
    require(not {'before','reason','id','pilot','sources','evidence'} & meta.keys()
            and all(meta[k]==card[k] for k in card if k not in ('aliases','poster','focus'))
            and card['focus']=={k:meta['focus'][k] for k in ('x','z','heading','window')}
            and meta['order']==COMPONENTS, 'Scene metadata mismatch '+slug)
    require(digest(result[folder+'thumb.webp'])==meta['hashes']['thumb.webp'], 'Thumbnail mismatch '+slug)
    raw = result[folder+packet]
    require(len(raw)==card['bytes']==sum(card['lengths']) and
            digest(raw)==meta['packet_sha256'] and packet==meta['packet_sha256'][:16]+'.bin',
            'Packet mismatch '+slug)
    offset = 0
    for part, n in zip(COMPONENTS,card['lengths'],strict=True):
        require(type(n) is int and n>0 and digest(raw[offset:offset+n])==meta['hashes'][part],
                'Component mismatch '+slug+'/'+part)
        offset += n
    return result


def expected(base, catalog, name):
    require(RELEASE.fullmatch(name), 'Invalid release key')
    approved, read = source(base.resolve(strict=True),name)
    directory = indexed(json.loads(catalog.read_bytes()))
    cards = indexed(json.loads(read('catalog.json')))
    site, manifest, selected = {}, {}, []
    for slug in groups():
        require(slug in cards and slug in directory and slug in approved, 'Missing pilot '+slug)
        site.update(scene(cards[slug],directory[slug],approved[slug],read))
        manifest[slug] = approved[slug]
        selected.append(cards[slug])
    for filename in PILOT_VIEW:
        data = read(filename)
        require(data==(SCRIPTS/'atlas-pilot/view'/filename).read_bytes(), 'Pilot viewer drift '+filename)
        site[filename] = data
    for filename, (_,sha) in THREE_FILES.items():
        key = 'vendor/'+filename
        site[key] = read(key)
        require(digest(site[key])==sha, 'Unexpected Three.js runtime '+filename)
    for filename in ('app.js','ocean.js','index.html'):
        site[filename] = (SCRIPTS/'atlas-release/view'/filename).read_bytes()
    marker = b'/*CATALOG*/[]'
    require(site['index.html'].count(marker)==1, 'Missing or duplicate catalog marker')
    site['catalog.json'] = encode(selected)
    inline = site['catalog.json'].strip().replace(b'<',br'\u003c')
    site['index.html'] = site['index.html'].replace(marker,inline)
    files = {'public/3d/'+name+'/'+key:data for key,data in site.items()}
    files['config/3d/'+name+'.json'] = encode(manifest)
    files['SHA256SUMS'] = ''.join(digest(data)+'  '+key+'\n' for key,data in sorted(files.items())).encode()
    return files


def verify(root, name, files):
    require(root.is_dir() and not root.is_symlink(), 'Expected a regular package directory')
    wanted = {Path(key) for key in files}
    wanted |= {parent for key in wanted for parent in key.parents if parent!=Path('.')}
    found = set()
    for path in root.rglob('*'):
        rel = path.relative_to(root)
        require(not path.is_symlink() and rel in wanted, 'Unexpected path '+str(rel))
        if rel.as_posix() in files:
            require(path.is_file() and path.read_bytes()==files[rel.as_posix()], 'Changed file '+str(rel))
        else:
            require(path.is_dir(), 'Expected a directory '+str(rel))
        found.add(rel)
    require(found==wanted, 'Incomplete package')
    return len(assets(root/'public/3d'/name))


def build(base, catalog, name, output, verify_only=False):
    require(not output.resolve().is_relative_to(base.resolve()), 'Output inside source archive')
    files = expected(base,catalog,name)
    if verify_only:
        count = verify(output,name,files)
    else:
        require(not output.exists() and not output.is_symlink(), 'Output must be a new path')
        output.parent.mkdir(parents=True,exist_ok=True)
        with TemporaryDirectory(dir=output.parent) as temp:
            root = Path(temp)/'package'
            for key,data in files.items():
                path = root/key
                path.parent.mkdir(parents=True,exist_ok=True)
                path.write_bytes(data)
            count = verify(root,name,files)
            root.rename(output)
    print(json.dumps(dict(release=name,scenes=len(groups()),public_files=count,
                          pins_changed=0,files=len(files),sha256sums=digest(files['SHA256SUMS']))))


if __name__=='__main__':
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--base',type=Path,required=True)
    cli.add_argument('--catalog',type=Path,default=Path('build/catalog.json'))
    cli.add_argument('--release',required=True)
    cli.add_argument('--output',type=Path,required=True)
    cli.add_argument('--verify-only',action='store_true',help='Check an existing package without writes')
    args = cli.parse_args()
    build(args.base,args.catalog,args.release,args.output,args.verify_only)
