"""Render the real public beach entry point offline. Never load a site .env or DB."""
import argparse
import hashlib
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
from tempfile import TemporaryDirectory

ROOT = Path(__file__).resolve().parents[2]
HOST = "www.puertoricobeachfinder.com"
ROUTES = {"en": "/beach/", "es": "/es/playa/"}
COPY = {"en": "Synthetic preview of the beach guide.", "es": "Vista de prueba de la guía de playa."}
# Only the columns exercised by an anonymous request, no production content.
SCHEMA = """
CREATE TABLE beaches (id, slug, name, municipality, lat, lng, description, description_es,
 cover_image, publish_status, updated_at, rating, review_count, avg_user_rating, user_review_count,
 parking_details, access_label, local_tips, safety_info, best_time, has_lifeguard, safe_for_children,
 google_rating, google_review_count, place_id, sargassum, surf, swim_difficulty, location_type DEFAULT 'beach');
CREATE TABLE beach_tags (beach_id, tag);
CREATE TABLE beach_amenities (beach_id, amenity);
CREATE TABLE beach_gallery (beach_id, image_url, credit, credit_url, alt_text, position);
CREATE TABLE beach_features (beach_id, title, title_es, description, description_es, position);
CREATE TABLE beach_tips (beach_id, category, tip, tip_es, position);
CREATE TABLE beach_content_sections (beach_id, status, section_type, heading, heading_es,
 content, content_es, display_order);
CREATE TABLE beach_reviews (id, beach_id, status, rating, title, review_text, visit_date,
 visit_type, helpful_count, created_at, would_recommend, user_id);
CREATE TABLE users (id, name, avatar_url);
CREATE TABLE beach_photos (id, beach_id, filename, caption, created_at, user_id, status);
CREATE TABLE referral_blocks (id, slug, block_type, label_en, label_es, style_variant, metadata_json);
CREATE TABLE referral_providers (id, slug, name, status, default_disclosure_en, default_disclosure_es);
CREATE TABLE referral_campaigns (id, provider_id, priority, link_type, status, destination_scope);
CREATE TABLE beach_referral_placements (id, beach_id, anchor_key, locale, display_order,
 enabled, campaign_id, block_id);
CREATE TABLE local_listing_beaches (beach_id, listing_id, display_order);
CREATE TABLE local_listings (id, status, tier, created_at);
CREATE TABLE weather_cache (location_key, weather_data, expires_at);
"""
REQUEST = """
$_ENV = getenv();
$_GET['slug'] = $argv[1];
$_SERVER['REQUEST_URI'] = $argv[2];
$_SERVER['HTTP_HOST'] = $argv[3];
$_SERVER['HTTP_USER_AGENT'] = 'SEO fixture bot';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTPS'] = 'on';
$_SERVER['DOCUMENT_ROOT'] = getcwd() . '/public';
$_SERVER['SCRIPT_NAME'] = '/beach.php';
$_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/beach.php';
http_response_code(200);
require $_SERVER['SCRIPT_FILENAME'];
if (http_response_code() !== 200) exit(1);
"""


def setup(tmp, args, rows):
    for item in ('inc', 'components', 'templates'):
        shutil.copytree(ROOT / item, tmp / item, symlinks=True)
    (tmp / 'public').mkdir()
    (tmp / 'config/3d').mkdir(parents=True)
    shutil.copy(ROOT / 'bootstrap.php', tmp)
    shutil.copy(ROOT / 'public/beach.php', tmp / 'public')
    shutil.copy(ROOT / 'config/3d/seo-pilot.json', tmp / 'config/3d')
    shutil.copy(args.package / f'config/3d/{args.release}.json', tmp / 'config/3d')
    (tmp / 'public/3d').mkdir()
    # Negative tests below mutate only this disposable copy.
    shutil.copytree(args.package.resolve() / 'public/3d' / args.release, tmp / 'public/3d' / args.release)
    assets = tmp / 'public/assets'
    shutil.copytree(ROOT / 'public/assets', assets, ignore=lambda path, files:
                    [f for f in files if (Path(path) / f).is_symlink() or f.endswith('.php')])
    (assets / 'fixture.svg').write_text('<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="720">'
        '<rect width="1280" height="720" fill="#16667b"/></svg>')
    db = sqlite3.connect(tmp / 'fixture.db')
    db.executescript(SCHEMA)
    for i, row in enumerate(rows):
        db.execute("""INSERT INTO beaches (id, slug, name, municipality, lat, lng, description,
                   description_es, cover_image, publish_status, updated_at)
                   VALUES (?,?,?,?,?,?,?,?, '/assets/fixture.svg','published','2024-01-01')""",
                   (f"fixture-{i}", row['slug'], row['name'], row['municipality'],
                    row['lat'], row['lon'], COPY['en'], COPY['es']))
    db.commit()
    db.close()


def render(tmp, release, layout, slug, path, enabled):
    # Bootstrap validates this format. No real credentials are loaded or needed.
    dummy = "AI" + "za" + "0" * 35
    env = dict(PATH=os.environ['PATH'], APP_URL='https://' + HOST, APP_NAME='Puerto Rico Beach Finder',
               APP_ENV='staging', APP_DEBUG='0', DB_PATH='fixture.db', GOOGLE_MAPS_API_KEY=dummy,
               HOMEPAGE_DESIGN=layout, BEACH_3D_RELEASE=release, BEACH_3D_ROLLOUT='pilot',
               BEACH_3D_ENABLED=str(int(enabled)))
    cmd = [os.environ.get('PHP_BINARY', 'php'), '-d', 'allow_url_fopen=0', '-d',
           'disable_functions=curl_init,curl_exec,fsockopen,stream_socket_client',
           '-d', f'session.save_path={tmp}', '-r', REQUEST, '--', slug, path, HOST]
    run = subprocess.run(cmd, cwd=tmp, env=env, capture_output=True, text=True, timeout=12)
    if run.returncode or '</html>' not in run.stdout.lower():
        log = tmp / 'data/logs/app.log'
        raise RuntimeError(f'{layout} {path}: {run.stderr} ' + (log.read_text()[-1100:] if log.exists() else ''))
    return run.stdout.replace(dummy, '')


class Page(HTMLParser):
    """Compare indexable server HTML, excluding only the added 3D controls."""
    def __init__(self, html):
        super().__init__()
        self.data = {k: [] for k in ('canonical', 'alternates', 'title', 'h1', 'schema',
                                     'links', 'body', 'lang', 'robots', 'description', 'hero')}
        self.launches, self.dialogs, self.active = [], 0, set()
        self.scripts, self.nonce, self.styles = [], None, 0
        self.layout, self.headings, self.titles = None, 0, 0
        self.omit, self.depth, self.schema = None, 0, False
        self.feed(html)
        self.close()

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        launch = 'data-apex-launch' in a
        dialog = tag == 'dialog' and a.get('id') == 'apex-explorer'
        if launch:
            self.launches.append(a.get('href'))
        if dialog:
            self.dialogs += 1
        if self.omit:
            self.depth += int(self.omit == tag)
            return
        if dialog or 'apex-entry' in a.get('class', '').split():
            self.omit, self.depth = tag, 1
            return
        self.active.add(tag)
        if tag == 'body':
            self.layout = 'redesign' if 'rd-beach-page' in a.get('class', '').split() else 'classic'
        self.headings += int(tag == 'h1')
        self.titles += int(tag == 'title' and 'head' in self.active)
        if tag == 'html':
            self.data['lang'].append(a['lang'])
        if tag == 'img' and a.get('fetchpriority') == 'high':
            self.data['hero'].append(tuple(a.get(k) for k in ('src', 'srcset', 'sizes', 'alt', 'loading')))
        if tag == 'link' and a.get('rel') == 'stylesheet' and a.get('href', '').split('?')[0] == '/assets/css/partials/_apex.css':
            self.styles += 1
        if tag == 'link' and a.get('rel') == 'canonical':
            self.data['canonical'].append(a['href'])
        if tag == 'link' and a.get('rel') == 'alternate' and 'hreflang' in a:
            self.data['alternates'].append((a['hreflang'], a['href']))
        if tag == 'meta' and a.get('name') in ('robots', 'description'):
            self.data[a['name']].append(a['content'])
        if tag == 'script':
            self.schema = a.get('type') == 'application/ld+json'
            src = a.get('src', '').split('?')[0]
            if src == '/assets/js/csp-bindings.js':
                self.nonce = a.get('nonce')
            if src == '/assets/js/apex-explorer.js':
                self.scripts.append(a.get('nonce'))
        if tag == 'a' and 'href' in a:
            self.data['links'].append(a['href'])

    def handle_endtag(self, tag):
        if self.omit:
            self.depth -= int(self.omit == tag)
            if self.depth == 0:
                self.omit = None
            return
        self.active.discard(tag)
        if tag == 'script':
            self.schema = False

    def handle_data(self, value):
        if self.omit or not value.strip():
            return
        if self.schema:
            self.data['schema'].append(json.loads(value))
        if not self.active.intersection(('script', 'style', 'template', 'svg')):
            for key in self.active.intersection(('title', 'h1', 'body')):
                self.data[key].append(' '.join(value.split()))


def compare(before, after, layout, lang, slug, pilot, release):
    a, b = Page(before), Page(after)
    data = a.data
    changed = [key for key in data if data[key] != b.data[key]]
    context = f'{layout}/{lang}/{slug}'
    if changed:
        raise ValueError(f'{context}: changed server HTML: {changed}')
    urls = {code: 'https://' + HOST + route + slug for code, route in ROUTES.items()}
    expected = dict(urls, **{'x-default': urls['en'], 'es-PR': urls['es']})
    if any((page.layout, page.headings, page.titles) != (layout, 1, 1) for page in (a, b)):
        raise ValueError(f'{context}: wrong template or incorrect heading/title count')
    if (not all(data.values()) or data['canonical'] != [urls[lang]]
            or sorted(data['alternates']) != sorted(expected.items())
            or data['lang'] != [{'en': 'en-US', 'es': 'es-PR'}[lang]]
            or not data['robots'][0].startswith('index, follow')
            or COPY[lang] not in ' '.join(data['body'])):
        raise ValueError(f'{context}: missing or incorrect server content')
    href = f'/3d/{release}/index.html?beach={slug}&lang={lang}'
    if a.styles or b.styles != int(pilot):
        raise ValueError(f'{context}: pilot stylesheet scope changed')
    if a.scripts or not b.nonce or b.scripts != ([b.nonce] if pilot else []):
        raise ValueError(f'{context}: unexpected 3D script or CSP nonce mismatch')
    if (a.launches or a.dialogs or b.launches != ([href] if pilot else [])
            or b.dialogs != int(pilot) or '/3d/' in before or (not pilot and '/3d/' in after)):
        raise ValueError(f'{context}: unexpected 3D exposure')
    return dict(slug=slug, language=lang, layout=layout, pilot=pilot, canonical=urls[lang],
                title=' '.join(data['title']), h1=' '.join(data['h1']), links=len(data['links']),
                schemas=len(data['schema']), body_sha256=hashlib.sha256(' '.join(data['body']).encode()).hexdigest())


def check_fail_closed(tmp, release, slug):
    site = tmp / 'public/3d' / release
    scene = site / 'scenes' / slug
    packet = scene / json.loads((scene / 'scene.json').read_bytes())['packet']
    def hidden(reason):
        html = render(tmp, release, 'redesign', slug, ROUTES['es'] + slug, True)
        if (any(key in html for key in ('data-apex-launch', 'apex-explorer.js', '/_apex.css', '/3d/'))
                or COPY['es'] not in html):
            raise ValueError(f'Hidden pilot or readable guide expected for {reason}')
    for target in (site / 'app.js', site / 'vendor/three.core.min.js', packet,
                   scene / 'start-tall.webp', scene / 'start-wide.webp'):
        data = target.read_bytes()
        target.unlink()
        hidden(target.name)
        target.write_bytes(data)
    original = packet.read_bytes()
    packet.write_bytes(original[:64])
    hidden('truncated packet')
    packet.write_bytes(original)
    with sqlite3.connect(tmp / 'fixture.db') as db:
        db.execute("UPDATE beaches SET location_type='park' WHERE slug=?", (slug,))
    hidden('reclassified location')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ('package', 'catalog', 'out'):
        parser.add_argument('--' + key, type=Path, required=True)
    parser.add_argument('--release', required=True)
    args = parser.parse_args()
    cohorts = json.loads((ROOT / 'config/3d/seo-pilot.json').read_text())
    slugs = cohorts['pilot'] + cohorts['control']
    if (len(cohorts['pilot']) != 10 or len(slugs) != 20 or len(set(slugs)) != 20
            or not all(re.fullmatch('[a-z0-9-]+', slug) for slug in slugs)
            or not re.fullmatch('[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}', args.release)):
        raise ValueError('Invalid release or cohorts')
    catalog = {r['slug']: r for r in json.loads(args.catalog.read_text())}
    records = []
    args.out.mkdir(parents=True, exist_ok=False)
    with TemporaryDirectory() as td:
        tmp = Path(td)
        setup(tmp, args, [catalog[s] for s in slugs])
        for layout in ('classic', 'redesign'):
            root = args.out / layout
            shutil.copytree(tmp / 'public/assets', root / 'assets')
            for file in ('favicon.ico', 'manifest.json'):
                shutil.copy(ROOT / 'public' / file, root)
            (root / 'images/beaches').mkdir(parents=True)
            for file in ('flamenco-beach-culebra.webp', 'placeholder-beach.webp'):
                shutil.copy(ROOT / 'public/images/beaches/placeholder-beach.webp', root / 'images/beaches' / file)
            shutil.copytree(tmp / 'public/3d' / args.release, root / '3d' / args.release)
            for slug in slugs:
                for lang, route in ROUTES.items():
                    path = route + slug
                    off, on = [render(tmp, args.release, layout, slug, path, flag) for flag in (False, True)]
                    records.append(compare(off, on, layout, lang, slug, slug in cohorts['pilot'], args.release))
                    target = root / path[1:]
                    target.mkdir(parents=True)
                    (target / 'index.html').write_text(on)
        check_fail_closed(tmp, args.release, cohorts['pilot'][0])
    result = dict(release=args.release, synthetic=True, pairs=len(records), pages=records)
    (args.out / 'parity.json').write_text(json.dumps(result, ensure_ascii=False, indent=2) + '\n')
    print(f"Passed {len(records)} PHP parity pairs across two layouts and two languages.")


if __name__ == '__main__':
    main()
