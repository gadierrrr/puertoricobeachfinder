import csv
import json
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from public_catalog import reconcile, snapshot


def response(page):
    if page == 0:
        rows = response(1)['data'] + response(2)['data']
        return {'beaches': rows + [dict(rows[0], id='other', slug='other')], 'total': 52, 'meta': {'source': 'filters'}}
    return {
        'success': True,
        'meta': {'total': 51, 'limit': 50, 'pages': 2, 'page': page},
        'data': [{'id': f'id-{i}', 'slug': f'playa-{i}', 'name': 'Playa', 'lat': '18.35', 'lng': '-66.49',
                  'municipality': 'Manatí', 'ignored': 1} for i in range((page-1)*50, min(page*50, 51))]
    }


class TestCatalog(unittest.TestCase):
    def test_columns(self):
        catalog = snapshot(response)
        self.assertEqual(52, len(catalog))
        self.assertFalse(catalog[0]['is_beach'])
        self.assertEqual({'id': 'id-0', 'is_beach': True, 'slug': 'playa-0', 'name': 'Playa', 'lat': 18.35, 'lon': -66.49, 'municipality': 'Manatí'}, catalog[1])

    def test_incomplete_or_invalid(self):
        for mutation in (
                lambda r: r['data'].clear(),
                lambda r: r['meta'].update(total=52),
                lambda r: r['data'][0].update(slug='playa-0'),
                lambda r: r['data'][0].update(lat='nan'),
                lambda r: r['data'][0].update(slug='../not-allowed')):
            def get(page):
                r = response(page)
                if page == 2:
                    mutation(r)
                return r
            with self.assertRaises(ValueError):
                snapshot(get)

    def test_conflicting_map(self):
        for mutation in (
                lambda r: r['beaches'][0].update(id='other'),
                lambda r: r['beaches'][0].update(lat=18.333),
                lambda r: r.update(total=500)):
            def get(page):
                r = response(page)
                if page == 0:
                    mutation(r)
                return r
            with self.assertRaises(ValueError):
                snapshot(get)

    def test_audit_does_not_replace_or_publish(self):
        rows = snapshot(response)
        b = rows[1]
        decision = dict(slug=b['slug'], name=b['name'], municipality=b['municipality'],
                        current_lat=b['lat'], current_lng=b['lon'], verdict='WRONG',
                        confidence='high', suggested_lat=18.37, suggested_lng=-66.51)
        with TemporaryDirectory() as d:
            p = Path(d)
            for name in ['Puerto-Rico-Beach-Audit.csv', 'Puerto-Rico-Wrong-Beaches.csv']:
                with (p / name).open('w', encoding='utf-8', newline='') as stream:
                    writer = csv.DictWriter(stream, fieldnames=list(decision))
                    writer.writeheader()
                    writer.writerow(decision)
            window = dict(b, lng=b['lon'], group='coastal_candidate')
            (p/'PRBF-421-Location-Audit.json').write_text(json.dumps({'records': [window]}))
            audit = reconcile(rows, p)
            self.assertEqual('WRONG', audit[1]['verdict'])
            self.assertEqual('coastal_candidate', audit[1]['group'])
            self.assertEqual('UNVERIFIED', audit[2]['verdict'])
            self.assertNotIn('suggested', json.dumps(audit))
            self.assertEqual(b['lat'], audit[1]['lat'])
            self.assertEqual(snapshot(response), rows)
            b['lat'] += .00001
            newer = reconcile(rows, p)
            self.assertEqual('UNVERIFIED', newer[1]['verdict'])
            self.assertIsNone(newer[1]['group'])


if __name__ == '__main__':
    unittest.main()
