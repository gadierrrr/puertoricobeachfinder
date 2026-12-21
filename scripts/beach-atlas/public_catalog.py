"""Export the public beach directory from an online runner. No keys or DB access."""
from argparse import ArgumentParser
import csv
import json
import math
from pathlib import Path
import re
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

ENDPOINT = 'https://www.puertoricobeachfinder.com/api/beaches.php'
MAP = 'https://www.puertoricobeachfinder.com/api/beaches-map.php'
LIMIT = 50


def fetch(page):
    url = MAP if page == 0 else ENDPOINT + '?' + urlencode(dict(format='json', limit=LIMIT, page=page))
    req = Request(url, headers={'Accept': 'application/json', 'User-Agent': 'PuertoRicoBeachFinder/3D-Catalog'})
    for attempt in range(3):
        try:
            with urlopen(req, timeout=40) as r:
                if r.headers.get_content_type() != 'application/json':
                    raise ValueError(f'Unexpected content type on page {page}')
                return json.load(r)
        except (URLError, TimeoutError) as e:
            if (isinstance(e, HTTPError) and e.code not in {408, 429, 500, 502, 503, 504}) or attempt == 2:
                raise
            time.sleep(3 * 2**attempt)


def clean(row):
    slug = row['slug']
    if not re.fullmatch(r'[a-zA-Z0-9_-]+', slug):
        raise ValueError(f'Unexpected slug {slug!r}')
    name = row['name'].strip()
    municipality = row['municipality'].strip()
    lat, lon = float(row['lat']), float(row['lng'])
    if not name or not municipality or not 17.7 < lat < 18.7 or not -68.1 < lon < -65.1:
        raise ValueError(f'Missing or invalid published location for {slug!r}')
    return {'id': row['id'], 'slug': slug, 'name': name, 'lat': lat, 'lon': lon, 'municipality': municipality}


def directory(get=fetch):
    page = 1
    page_count = 1
    result = {}
    total = None
    while page <= page_count:
        response = get(page)
        meta = response['meta']
        if page == 1:
            total = int(meta['total'])
            page_count = math.ceil(total / LIMIT)
        if (response.get('success') is not True or not total or int(meta['total']) != total
                or int(meta['limit']) != LIMIT or int(meta['pages']) != page_count
                or int(meta['page']) != page or len(response['data']) != min(LIMIT, total - len(result))):
            raise ValueError(f'Inconsistent count or pagination on page {page}')
        for entry in response['data']:
            row = clean(entry)
            if row['slug'] in result:
                raise ValueError(f"Duplicate published slug {row['slug']} across pages")
            result[row['slug']] = row
        page += 1
    if len(result) != total:
        raise ValueError('Incomplete response')
    return [result[k] for k in sorted(result)]


def snapshot(get=fetch):
    beaches = {b['slug']: b for b in directory(get)}
    public = get(0)
    rows = public['beaches']
    if public['meta']['source'] != 'filters' or len(rows) != public['total'] or len(rows) >= 500:
        raise ValueError('Published map is filtered, truncated or reached its 500-record limit')
    result = {}
    ids = set()
    for entry in rows:
        row = clean(entry)
        slug = row['slug']
        if slug in result or not row['id'] or row['id'] in ids:
            raise ValueError(f'Duplicate slug or invalid ID for {slug}')
        if slug in beaches and beaches[slug] != row:
            raise ValueError(f'Map and directory disagree on {slug}')
        ids.add(row['id'])
        result[slug] = dict(row, is_beach=slug in beaches)
    if beaches.keys() - result.keys():
        raise ValueError('Published beach missing from map')
    return [result[k] for k in sorted(result)]


def unique_index(rows):
    by_slug = {r['slug']: r for r in rows}
    if len(by_slug) != len(rows):
        raise ValueError('Duplicate slug in audit')
    return by_slug


def reconcile(rows, audit_dir):
    # The audit is supplemental. Never import suggested pins, external URLs or notes.
    def read_csv(name):
        with (audit_dir / name).open(encoding='utf-8-sig', newline='') as f:
            return unique_index(list(csv.DictReader(f)))
    decisions = read_csv('Puerto-Rico-Beach-Audit.csv')
    warnings = read_csv('Puerto-Rico-Wrong-Beaches.csv')
    if {s: v for s, v in decisions.items() if v['verdict'] == 'WRONG'} != warnings:
        raise ValueError('The two verdict exports disagree')
    windows = unique_index(json.loads((audit_dir / 'PRBF-421-Location-Audit.json').read_text(encoding='utf-8'))['records'])
    pins = {}
    for b in rows:
        pins.setdefault((b['lat'], b['lon']), []).append(b['slug'])
    out = []
    for b in rows:
        s = b['slug']
        d = decisions.get(s)
        w = windows.get(s)
        if d and (d['name'] != b['name'] or d['municipality'] != b['municipality'] or
                  float(d['current_lat']) != b['lat'] or float(d['current_lng']) != b['lon']):
            d = None
        if w and (not b['is_beach'] or clean(w) != clean(dict(b, lng=b['lon']))):
            w = None
        record = {k: b[k] for k in ('id', 'slug', 'lat', 'lon', 'is_beach')}
        out.append(dict(record,
                        verdict=d['verdict'] if d else 'UNVERIFIED',
                        confidence=d['confidence'] if d else None,
                        group=w['group'] if w else None,
                        other_slugs_same_pin=sorted(k for k in pins[b['lat'], b['lon']] if k != s)))
    return out


def write(path, data):
    path.parent.mkdir(exist_ok=True, parents=True)
    tmp = path.with_suffix(path.suffix + '.tmp')
    tmp.write_text(json.dumps(data, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    tmp.replace(path)


if __name__ == '__main__':
    parser = ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    parser.add_argument('--audit-dir', type=Path)
    parser.add_argument('--audit-output', type=Path)
    parser.add_argument('--source-dir', type=Path, help='Replay previously captured map.json and page-N.json files')
    args = parser.parse_args()
    if bool(args.audit_dir) != bool(args.audit_output):
        parser.error('Supply both audit options or neither')
    if args.audit_output and args.audit_output.resolve() == args.output.resolve():
        parser.error('Keep audit and public catalog in separate files')
    def cached(page):
        file = 'map.json' if page == 0 else f'page-{page}.json'
        return json.loads((args.source_dir / file).read_text(encoding='utf-8'))
    catalog = snapshot(cached if args.source_dir else fetch)
    if args.audit_dir:
        write(args.audit_output, reconcile(catalog, args.audit_dir))
    write(args.output, catalog)
    print(f'{len(catalog)} published listings, {sum(r["is_beach"] for r in catalog)} on the beach endpoint')
