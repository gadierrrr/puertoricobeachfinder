"""Exercise the real offline pin commands and hero link against a staged package.

Run at the repository root:
python3 scripts/atlas-release/test_php.py --package package \
  --release pr-20261221-123456789abc --catalog build/catalog.json
"""
import argparse
from contextlib import closing
from copy import deepcopy
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
from tempfile import TemporaryDirectory

REPO = Path(__file__).resolve().parents[2]
BATCH = 'config/beach-pins/2026-12.json'
EXTRA = 'scripts/atlas-release/corrections.json'
CLI = 'scripts/apply-apex-pins.php'
LEGACY = 'scripts/apply-beach-pins.php'
LINKS = 'scripts/atlas-release/test_links.php'
GATE = 'components/beach/apex-link.php'
BRIDGE = ['public/assets/js/apex-explorer.js', 'public/assets/css/partials/_apex.css']
LAYOUTS = ['components/beach/hero.php', 'templates/redesign/beach.php']


def unique(pairs):
    result = {}
    for k, v in pairs:
        if k in result:
            raise ValueError('Duplicate key '+k)
        result[k] = v
    return result


def read(file):
    return json.loads(file.read_bytes(), object_pairs_hook=unique)


def require(condition, case):
    if not condition:
        raise RuntimeError('Apex fixture failed: '+case)


def cli(root, *args, reject=False):
    # Only a new database and a minimal environment are visible to the copied
    # application. Neither a repository .env nor a configured DB is inherited.
    command = [os.environ.get('PHP_BINARY', 'php'), *args]
    res = subprocess.run(command, cwd=root, capture_output=True, text=True, timeout=90,
                         env={'PATH':os.environ['PATH'], 'DB_PATH':'fixture.sqlite'})
    if reject:
        require(res.returncode != 0 and not res.stdout, 'unexpected success '+str(args))
    elif res.returncode:
        raise RuntimeError(str(command)+' '+res.stderr)
    return res.stdout


def stage(root, package, release):
    files = [BATCH, CLI, LEGACY, LINKS, GATE, 'components/beach/apex-experience.php', *BRIDGE,
             *LAYOUTS, 'inc/env.php','inc/helpers.php','inc/constants.php',
             'public/beach.php','scripts/test-beach-pins.php','scripts/test-beach-3d.php']
    if (REPO/EXTRA).is_file():
        files.append(EXTRA)
    for file in files:
        (root/file).parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(REPO/file, root/file)
    (root/'.apex-sqlite-fixture').touch()
    for path in ['config/3d', 'public/3d']:
        shutil.copytree(package/path, root/path)
    base = root/'public/3d'/release
    manifest = read(root/'config/3d'/(release+'.json'))
    require((base/'index.html').is_file(), 'missing viewer')
    require({p.name for p in (base/'scenes').iterdir() if p.is_dir()} == set(manifest),
            'published scene folders do not match approved slugs')
    for slug in ['fixture-alias','fixture-held']:
        dest = base/'scenes'/slug
        dest.mkdir()
        (dest/'scene.json').write_text('{}')
    for check in ['scripts/test-beach-pins.php','scripts/test-beach-3d.php']:
        print(cli(root,check).strip())
    return manifest


def inspect(db):
    return db.execute('SELECT id,slug,lat,lng,municipality,publish_status,location_type,approved '
                      'FROM beaches ORDER BY slug').fetchall()


def check_incomplete_install(root, release, slug):
    """Break only the disposable checkout. A mixed release must not advertise a launch."""
    site = root/'public/3d'/release
    scene = site/'scenes'/slug
    packet = scene/read(scene/'scene.json')['packet']
    missing = [root/'config/3d'/(release+'.json'), site/'index.html', site/'app.js',
               site/'vendor/three.core.min.js', site/'catalog.json', scene/'scene.json',
               scene/'thumb.webp', packet, *(root/f for f in BRIDGE)]
    for path in missing:
        saved = path.read_bytes()
        path.unlink()
        cli(root, LINKS, release, slug)
        path.write_bytes(saved)
    # Most full scenes have only a thumbnail. The opening renders are
    # mandatory for a scene marked with poster=true, including Mar Chiquita.
    for name in ('start-wide.webp', 'start-tall.webp'):
        path = site/'scenes/mar-chiquita'/name
        saved = path.read_bytes()
        path.unlink()
        cli(root, LINKS, release, 'mar-chiquita')
        path.write_bytes(saved)
    for path, bad in [(packet, packet.read_bytes()[:-1]), (scene/'scene.json', b'{'),
                      (site/'catalog.json', b'[]'), (site/'engine.js', b'')]:
        saved = path.read_bytes()
        path.write_bytes(bad)
        cli(root, LINKS, release, slug)
        path.write_bytes(saved)


def exercise(root, db, catalog, release, manifest):
    rows = [r for r in read(catalog) if r['is_beach']]
    decisions = [r for region in ['east','west']
                 for r in read(REPO/'scripts/atlas-release'/(region+'.json'))]
    reviewed = {r['slug']:r for r in decisions}
    require(len(reviewed)==len(decisions)==len(rows), 'incomplete directory decisions')
    require(set(manifest) <= {s for s,d in reviewed.items() if d['disposition']=='include'},
            'held, alias or unreviewed beach included')
    original = {r['slug']:r for r in read(root/BATCH)}
    changes = original.copy()
    if (root/EXTRA).is_file():
        for r in read(root/EXTRA):
            slug = r['slug']
            require(slug not in original or all(original[slug][k]==r[k] for k in ['before','id']),
                    'correction changed original identity '+slug)
            changes[slug] = r
    approved = root/'config/3d'/(release+'.json')
    staged = root/'config/3d'/(release+'-pins.json')
    batch = read(staged)
    require(len(batch) >= 2 and len(batch) < len(changes), 'need changed and excluded vetted rows')
    require(len(batch) == len(set(manifest) & set(changes)), 'incomplete selection')
    require(all(r == changes.get(r['slug']) and r['slug'] in manifest for r in batch), 'wrong subset')
    surf = 'dogmans-beach'
    held = [surf] if surf in manifest else []
    eligible = set(manifest) - set(held)
    # Reject every unresolved move, including a change to the town alone.
    eligible_before = eligible - changes.keys()
    writable = len(batch) - len(held)
    expected = {}
    db.execute('CREATE TABLE beaches (id TEXT PRIMARY KEY, slug TEXT UNIQUE NOT NULL, '
               'lat REAL NOT NULL, lng REAL NOT NULL, municipality TEXT NOT NULL, '
               'publish_status TEXT, location_type TEXT, approved INTEGER, updated_at TEXT, '
               'name TEXT NOT NULL, eligible_before INTEGER NOT NULL)')
    for r in rows:
        slug = r['slug']
        require(reviewed[slug]['id']==r['id'], 'directory identity '+slug)
        old = dict(lat=r['lat'],lng=r['lon'],municipality=r['municipality'])
        if slug in changes:
            change = changes[slug]
            require(r['id']==change['id'] and old in (change['before'],change['after']), 'stale baseline '+slug)
            old = change['before']
        expected[slug] = changes[slug]['after'] if slug in changes and slug in manifest else old
        db.execute("INSERT INTO beaches VALUES(?,?,?,?,?,'published','beach',?,NULL,?,?)",
                   (r['id'],slug,old['lat'],old['lng'],old['municipality'],int(slug in eligible),
                    r['name'],int(slug in eligible_before)))
    db.commit()
    before = inspect(db)
    require(set(manifest) <= set(expected), 'unknown slug in manifest')
    for slug,pin in manifest.items():
        want = {k:expected[slug][k] for k in ['lat','lng']}
        require(pin == want, 'unapproved coordinates '+slug)
        require(pin == dict(lat=reviewed[slug]['lat'],lng=reviewed[slug]['lon']),
                'moved since approval '+slug)
    # The scene center remains in the authenticated manifest. The driving
    # destination and embedded guide link must stay at their original state.
    if held:
        expected[surf] = original[surf]['before']

    def check_links(baseline=False):
        wanted = eligible_before if baseline else eligible
        flags = ['--baseline'] if baseline else []
        result = json.loads(cli(root, LINKS, release, *flags))
        require(result == dict(approved=len(wanted), excluded=len(rows)-len(wanted), switchable=len(manifest)),
                'bilingual links or scene switching coverage')
        return result

    check_links(baseline=True)

    def run(*modes):
        out = json.loads(cli(root, CLI, release, *modes))
        require(out['release']==release and out['reviewed']==len(batch), 'release scope')
        return out

    def refuse(*args):
        original = db.execute('SELECT * FROM beaches ORDER BY slug').fetchall()
        backups = set(root.glob('backups/beach-pins/*.sqlite'))
        cli(root, CLI, *args, reject=True)
        require(db.execute('SELECT * FROM beaches ORDER BY slug').fetchall()==original, 'write on failure')
        require(set(root.glob('backups/beach-pins/*.sqlite'))==backups, 'backup on failure')

    legacy = json.loads(cli(root,LEGACY))
    require(legacy['reviewed']==len(original) and legacy['withheld']==[surf]
            and legacy['pending_before_run']==len(original)-1, 'legacy command scope')
    for flags in [(),('--dry-run',)]:
        out = run(*flags)
        require(out['mode']=='--dry-run' and out['pending_before_run']==writable and out['withheld']==held
                and not out['changed'] and not out['backup'] and inspect(db)==before, 'read-only preview')
    refuse('../'+release, '--apply')
    refuse(release, '--apply', '--rollback')
    refuse(release, '--unrecognized')
    refuse(release, '--apply', '--force')
    refuse()
    extra = next(row for slug,row in changes.items() if slug not in manifest)
    modified = deepcopy(batch)
    modified[0]['reason'] += ' tampered'
    for invalid in [modified, batch[:-1], batch+[extra], batch+[batch[0]]]:
        staged.write_text(json.dumps(invalid))
        refuse(release, '--apply')
    staged.write_text(json.dumps(batch, sort_keys=True))
    # An altered baseline must be rejected even if the release file agrees.
    orig_extra = (root/EXTRA).read_bytes() if (root/EXTRA).is_file() else None
    candidate = next(r for r in batch if r['slug'] in original)
    kept = [r for r in (read(root/EXTRA) if orig_extra else []) if r['slug']!=candidate['slug']]
    for field in ['id','before']:
        altered = deepcopy(candidate)
        if field == 'id':
            altered['id'] = '00000000-0000-4000-8000-000000000000'
        else:
            altered['before']['lat'] += .0001
        (root/EXTRA).write_text(json.dumps(kept+[altered]))
        staged.write_text(json.dumps([altered if r == candidate else r for r in batch]))
        refuse(release, '--apply')
    staged.write_text(json.dumps(batch, sort_keys=True))
    if orig_extra is None:
        (root/EXTRA).unlink()
    else:
        (root/EXTRA).write_bytes(orig_extra)
    sample = next(row for row in reversed(batch) if row['slug'] != surf)
    stale = deepcopy(manifest)
    stale[sample['slug']]['lng'] += .0000001
    approved.write_text(json.dumps(stale))
    refuse(release, '--apply')
    approved.write_text(json.dumps(manifest))
    for path in [staged, approved]:
        raw = path.read_bytes()
        path.unlink()
        refuse(release, '--apply')
        path.write_bytes(raw)

    def edit(pin):
        db.execute('UPDATE beaches SET lat=:lat,lng=:lng,municipality=:municipality WHERE slug=:slug',
                   dict(pin,slug=sample['slug']))
        db.commit()
    edit(dict(sample['before'],lat=sample['before']['lat']+.01))
    refuse(release,'--apply')
    edit(sample['after'])
    refuse(release,'--apply')
    edit(sample['before'])
    first = run('--apply')
    after = inspect(db)
    for row in after:
        require(row[2:5] == tuple(expected[row[1]][k] for k in ['lat','lng','municipality']),
                'unexpected database coordinates '+row[1])
    require(db.execute('SELECT count(*) FROM beaches WHERE updated_at IS NOT NULL').fetchone()[0]
            ==writable, 'unexpected updates outside release')
    require(run('--apply')['changed']==0 and inspect(db)==after, 'repeat application')
    gate = check_links()
    check_incomplete_install(root, release, sample['slug'])
    edit(dict(sample['after'],lat=sample['after']['lat']+.01))
    refuse(release,'--rollback')
    edit(sample['after'])
    reverse = run('--rollback')
    require(inspect(db)==before and run('--rollback')['changed']==0 and inspect(db)==before, 'rollback')
    check_links(baseline=True)
    for run_info, state in [(first,before),(reverse,after)]:
        backup = Path(run_info['backup'])
        require(run_info['changed']==writable and run_info['withheld']==held and backup.parent == root/'backups/beach-pins'
                and not backup.stat().st_mode & 0o077, 'private backup')
        with closing(sqlite3.connect(backup.as_uri()+'?mode=ro',uri=True)) as snapshot:
            require(inspect(snapshot)==state, 'incorrect backup content')
    require(len(list(root.glob('backups/beach-pins/*.sqlite')))==2, 'unexpected backup count')
    # Simulate a pre-guard database and prove the original full rollback
    # still restores every pin. Never expose the old surf destination again.
    for command, size in [((LEGACY,),len(original)), ((CLI,release),len(batch))]:
        if command[0]==CLI and not held:
            continue
        result = json.loads(cli(root,*command,'--apply'))
        require(result['changed']==size-1 and result['withheld']==[surf], 'surf move not withheld')
        require(db.execute('SELECT updated_at FROM beaches WHERE slug=?',(surf,)).fetchone()==(None,),
                'surf record touched')
        db.execute('UPDATE beaches SET lat=:lat,lng=:lng,municipality=:municipality WHERE slug=:slug',
                   dict(original[surf]['after'],slug=surf))
        db.commit()
        cli(root,*command,'--apply', reject=True)
        rollback = json.loads(cli(root,*command,'--rollback'))
        require(rollback['changed']==size and inspect(db)==before, 'pre-guard rollback')
        db.execute('UPDATE beaches SET updated_at=NULL')
        db.commit()
    print(json.dumps(dict(release=release,reviewed=len(batch),withheld=held,writable=writable,catalog=len(rows),
                          approved_before=len(eligible_before),
                          locales=['en','es'],layouts=['classic','redesign'],**gate)))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--catalog',type=Path,required=True)
    parser.add_argument('--package',type=Path,required=True)
    parser.add_argument('--release',required=True)
    params = parser.parse_args()
    if not re.fullmatch(r'pr-[0-9]{8}-[0-9a-f]{12}',params.release):
        parser.error('Invalid release ID')
    with TemporaryDirectory(prefix='apex-sqlite-') as folder:
        root = Path(folder).resolve()
        manifest = stage(root, params.package, params.release)
        with closing(sqlite3.connect(root/'fixture.sqlite')) as db:
            exercise(root,db,params.catalog,params.release,manifest)
