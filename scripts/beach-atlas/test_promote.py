"""Offline fixture suite. No live catalog, network, credentials or database."""
import copy
import json
import shutil
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import promote
import release
import runtime


class Promotion(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = root = Path(tmp.name).resolve()
        source = root / 'app/scripts/beach-atlas'
        self.dist = dist = root / 'dist'
        self.catalog = root / 'published.json'
        self.approvals = root / 'approvals.json'
        self.out = root / 'out'
        self.enterContext(patch.object(release, 'ROOT', source))
        self.enterContext(patch.object(promote.review_gate, 'PATH', root / 'decisions.json'))
        release.write(root / 'decisions.json', [])
        self.enterContext(patch.object(promote.review_gate, 'review', promote.review_gate.check))
        self.enterContext(patch.object(release, 'BATCH', root / 'batch.json'))
        self.enterContext(patch.object(promote, 'SEA_SHA256', promote.digest(b'sea')))
        self.enterContext(patch.object(runtime, 'THREE_FILES', {'three.js': ('', promote.digest(b'three'))}))
        self.enterContext(patch('urllib.request.urlopen', side_effect=AssertionError('Network request')))
        (dist / 'vendor').mkdir(parents=True)
        (dist / 'vendor/three.js').write_bytes(b'three')
        (dist / 'sea.webp').write_bytes(b'sea')
        (source / 'view').mkdir(parents=True)
        for name in promote.VIEW:
            for path in (source / 'view', dist):
                (path / name).write_text(name)
        catalog, reviews, batch = [], {}, []
        for slug in ['checked', 'changed', 'town', 'prior', 'review', 'aerial', 'missing']:
            status = 'checked' if slug in ('aerial', 'missing') else slug
            uid = slug + '-uuid'
            catalog.append(dict(slug=slug, id=uid, name='Playa ' + slug, municipality='Manati',
                                lat=18.4, lon=-66.5, is_beach=True))
            reviews[slug] = [uid, 18.4, -66.5, 'Manati', status, 16]
            if status in ('changed', 'town'):
                old = dict(lat=18.4, lng=-66.5, municipality='Manati')
                new = dict(old, lat=18.42) if status == 'changed' else dict(old, municipality='Barceloneta')
                batch.append(dict(slug=slug, id=uid, before=old, after=new,
                                  sources=['https://review.example/'], reason='Internal reason'))
        release.write(self.catalog, catalog)
        release.write(source / 'review.json', reviews)
        release.write(release.BATCH, batch)
        cards = []
        for b in release.prepare(self.catalog):
            slug = b['slug']
            mode = slug if slug in ('aerial', 'missing') else '3d'
            folder = dist / 'scenes' / slug
            folder.mkdir(parents=True)
            files = ['thumb.webp', 'aerial.webp', 'ground.png'][:{'3d': 3, 'aerial': 2, 'missing': 0}[mode]]
            for filename in files:
                (folder / filename).write_bytes(b'test')
            tile = dict(url='https://coastalimagery.blob.core.windows.net/digitalcoast/2018.tif',
                        date='2018', pixels=10, sample_m=.4, notes='internal')
            record = dict(b, mode=mode, heading=.25, bytes=4*max(len(files)-1, 0), water=True,
                          hashes={f: promote.digest(b'test') for f in files},
                          links=['https://review.example/'], terrain_source='USGS 3DEP PR_PuertoRicoUSVI_D24',
                          terrain_files=['https://prd-tnm.s3.amazonaws.com/a.tif'], imagery=[tile],
                          extent_m=[768, 576], crs=6566, bounds=[1, 2, 3, 4], vertical_epsg=6641)
            release.write(folder / 'scene.json', record)
            cards.append(release.index(record))
        release.write(dist / 'catalog.json', cards)
        self.assertEqual(promote.template(self.catalog, dist, self.approvals), 3)
        self.rows = release.read(self.approvals)
        self.changed = next(row for row in self.rows if row['slug'] == 'changed')
        self.changed['approved'] = True
        self.asset = dist / 'scenes/changed/ground.png'

    def export(self, name='pr-001'):
        return promote.export(self.catalog, self.dist, self.approvals, name, self.out)

    def rejected(self):
        with self.assertRaises((ValueError, OSError)):
            self.export()
        self.assertFalse(self.out.exists())

    def test_template_and_filtered_package(self):
        blank = release.read(self.approvals)
        self.assertEqual({r['slug'] for r in blank}, {'changed', 'town', 'checked'})
        self.assertTrue(all(r['approved'] is False for r in blank))
        self.assertEqual(self.changed['lat'], 18.42)
        release.write(self.approvals, self.rows)
        (self.dist / '.env').write_bytes(b'private')
        with (self.dist / 'app.js').open('a') as app:
            app.write('\n// Private review shortcuts kept outside the distributable application.\n')
            app.write('link.href="./review/";')
        self.assertEqual(self.export(), 1)
        site = self.out / 'public/3d/pr-001'
        manifest = self.out / 'config/3d/pr-001.json'
        self.assertEqual(release.read(manifest), {'changed': {'lat': 18.42, 'lng': -66.5}})
        self.assertEqual(list((site / 'scenes').iterdir()), [site / 'scenes/changed'])
        scene = release.verify(site / 'scenes/changed', {'slug': 'changed', 'status': 'approved'})
        self.assertEqual(release.read(site / 'catalog.json'), [release.index(scene)])
        self.assertFalse(set(scene) & {'id', 'sources', 'reason', 'before', 'shore_m', 'links'})
        self.assertNotIn('notes', scene['imagery'][0])
        self.assertEqual((site / 'scenes/changed/ground.png').read_bytes(), self.asset.read_bytes())
        self.assertFalse((site / '.env').exists())
        self.assertFalse((site / 'approvals.json').exists())
        self.assertEqual((site / 'app.js').read_text(), 'app.js')
        self.assertEqual((site / 'vendor/three.js').read_bytes(), b'three')
        self.assertEqual(release.read(self.asset.parent / 'scene.json')['status'], 'changed')

    def test_zero_and_ineligible(self):
        self.rejected()  # All template decisions are false.
        for rows in ([], {}, [dict(self.changed, approved=1)], [self.changed] * 2):
            release.write(self.approvals, rows)
            self.rejected()
        for s in ('review', 'prior', 'missing', 'aerial', 'new', '../changed'):
            with self.subTest(s=s):
                release.write(self.approvals, [dict(self.changed, slug=s)])
                self.rejected()
        self.approvals.write_text('[{"approved":false,"approved":true}]')
        with self.assertRaisesRegex(ValueError, 'Duplicate JSON field'):
            self.export()

    def test_stale_decisions(self):
        for field in ('id', 'lat', 'lon', 'municipality', 'slug', 'scene_sha256', 'runtime_sha256', 'status'):
            with self.subTest(field=field):
                release.write(self.approvals, [dict(self.changed, **{field: 'stale'})])
                self.rejected()
        altered = copy.deepcopy(self.changed)
        altered['hashes']['thumb.webp'] = '0' * 64
        release.write(self.approvals, [altered])
        self.rejected()
        release.write(self.approvals, [self.changed])
        published = release.read(self.catalog)
        published[0]['lat'] += .01
        release.write(self.catalog, published)
        self.rejected()

    def test_changed_assets_and_runtime(self):
        release.write(self.approvals, [self.changed])
        for item in (self.asset, self.dist / 'app.js', self.dist / 'vendor/three.js', self.dist / 'sea.webp'):
            with self.subTest(item=item):
                initial = item.read_bytes()
                item.write_bytes(b'altered')
                self.rejected()
                item.write_bytes(initial)
        scene = self.asset.parent / 'scene.json'
        release.write(scene, dict(release.read(scene), heading=.32))
        self.rejected()

    def test_incomplete_or_extra(self):
        release.write(self.approvals, [self.changed])
        extra = self.asset.parent / 'other'
        extra.touch()
        self.rejected()
        extra.unlink()
        self.asset.unlink()
        self.rejected()
        self.asset.write_bytes(b'test')
        cards = self.dist / 'catalog.json'
        initial = cards.read_bytes()
        release.write(cards, release.read(cards)[1:])
        self.rejected()
        cards.write_bytes(initial)
        shutil.rmtree(self.dist / 'scenes/prior')
        self.rejected()

    def test_symlinks(self):
        release.write(self.approvals, [self.changed])
        for path in (self.approvals, self.catalog, self.dist, self.asset, self.dist / 'scenes/checked'):
            with self.subTest(path=path):
                original = self.root / 'real'
                path.rename(original)
                path.symlink_to(original)
                self.rejected()
                path.unlink()
                original.rename(path)
        self.out.symlink_to(self.root / 'missing')
        self.rejected()

    def test_staging_safety(self):
        release.write(self.approvals, [self.changed])
        for name in ('', '_bad', '../test', 'a' * 65):
            with self.assertRaises(ValueError):
                self.export(name)
        with self.assertRaises(ValueError):
            promote.template(self.catalog, self.dist, self.approvals)
        (self.root / 'app/public/3d/pr-001').mkdir(parents=True)
        self.rejected()
        self.out.mkdir()
        with self.assertRaises(ValueError):
            self.export('pr-002')
        self.assertEqual(list(self.out.iterdir()), [])

    def test_partial_write_is_not_published(self):
        release.write(self.approvals, [self.changed])
        with patch.object(release, 'write', side_effect=OSError('disk full')):
            self.rejected()


if __name__ == '__main__':
    unittest.main()
