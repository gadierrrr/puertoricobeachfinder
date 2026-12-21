"""Offline regression check for Beach Finder's public bilingual sitemap and robots.txt."""
import argparse
import json
import re
import xml.etree.ElementTree as ET
from collections import defaultdict
from pathlib import Path
from urllib.parse import unquote, urlsplit

ORIGIN = 'https://www.puertoricobeachfinder.com'
SM = '{http://www.sitemaps.org/schemas/sitemap/0.9}'
LINK = '{http://www.w3.org/1999/xhtml}link'
IMAGE = '{http://www.google.com/schemas/sitemap-image/1.1}'
DETAIL = re.compile(r'/(beach|es/playa)/([a-z0-9-]+)$')
PAGE_PATH = re.compile(r'(?:/[a-z0-9]+(?:-[a-z0-9]+)*)+')
DIRECTORIES = {'/', '/guides/', '/es/guias/'}
VIEWER = '/3d/pr-20261221-123456789abc/index.html'


def require(condition, message):
    if not condition:
        raise ValueError(message)


def spanish(path):
    return path == '/es' or path.startswith('/es/')


def same_site_path(url):
    require(url.startswith(ORIGIN + '/') and '#' not in url and not re.search(r'\s', url),
            f'Expected a canonical public URL, got {url!r}')
    path = unquote(urlsplit(url).path)
    require(not re.search(r'(?i)(?:^|/)(?:3d|\.{1,2})(?:/|$)|//|\\', path),
            f'Invalid sitemap route or 3D viewer: {url}')
    return url[len(ORIGIN):]


def route(url):
    # Page and alternate URLs are clean routes. Images may have extensions
    # and cache-busting queries, so they use only the shared URL checks.
    path = same_site_path(url)
    if path in DIRECTORIES:
        return path
    require(PAGE_PATH.fullmatch(path) and path + '/' not in DIRECTORIES,
            f'Noncanonical page route: {url}')
    require(not re.match(r'^/(?:es/)?(?:go|ad-out|local-out|auth|admin|api|inc|data|components)(?:/|$)', path),
            f'Private or outbound route in sitemap: {url}')
    if re.match(r'^/(?:es/)?(?:beach|playa)(?:/|$)', path):
        require(DETAIL.fullmatch(path), f'Invalid beach route: {url}')
    return path


def baseline():
    # Snapshot order on 2026-12-21 was EN followed by its ES partner.
    urls = Path(__file__).with_name('urls.txt').read_text(encoding='utf-8').splitlines()
    paths = [route(u) for u in urls]
    require(len(paths) == len(set(paths)) == 1082, 'Damaged URL baseline')
    require(sum(bool(DETAIL.fullmatch(p)) for p in paths) == 858, 'Damaged beach baseline')
    pairs = {a: b for a, b in zip(paths, paths[1:]) if spanish(b)}
    require(len(pairs) == 540 and set(paths) - pairs.keys() - set(pairs.values()) ==
            {'/advertise', '/guides/kid-friendly-beaches'}, 'Damaged baseline pairs')
    return set(paths), pairs


def robots_groups(text):
    """Parse this site's grouped Allow/Disallow rules, including * and terminal $."""
    groups = defaultdict(list)
    agents = []
    in_rules = False
    for line in text.splitlines():
        name, _, value = line.partition('#')[0].partition(':')
        name, value = name.strip().lower(), value.strip()
        if name == 'user-agent' and value:
            if in_rules:
                agents = []
                in_rules = False
            agents.append(value.lower())
            groups[value.lower()]  # A named group may have no restrictions.
        elif agents and name in ('allow', 'disallow'):
            in_rules = True
            if not value:
                continue
            pattern = '.*'.join(map(re.escape, value.removesuffix('$').split('*')))
            rule = re.compile(pattern + ('$' if value.endswith('$') else ''))
            for agent in agents:
                groups[agent].append((len(value), name == 'allow', rule))
    require(groups, 'robots.txt has no user-agent group')
    return groups


def check_robots(text, paths, images, slugs, viewer):
    require(viewer.startswith('/3d/') and viewer.endswith('/index.html'), 'Invalid viewer path')
    groups = robots_groups(text)
    paths = set(paths) | {'/sitemap.xml', '/3d/', viewer}
    paths.update(f'{viewer}?beach={s}&lang={lang}' for s in slugs for lang in ('en', 'es'))
    for agent in ('*', 'googlebot', 'bingbot', 'googlebot-image'):
        if agent not in groups:
            continue  # The wildcard group's checks already cover these crawlers.
        rules = sorted(groups[agent], key=lambda r: (r[0], r[1]), reverse=True)
        for path in sorted(images if agent == 'googlebot-image' else paths | images):
            for _, allow, rule in rules:
                if rule.match(path):
                    require(allow, f'robots.txt blocks {agent} on {path}')
                    break  # Longest match wins, Allow wins ties.


def check(sitemap, robots, catalog, viewer=VIEWER):
    known, pairs = baseline()
    root = ET.parse(sitemap).getroot()
    require(root.tag == SM + 'urlset', 'Expected sitemap urlset')
    pages, images, details = {}, set(), set()
    for entry in root:
        require(entry.tag == SM + 'url' and len(entry.findall(SM + 'loc')) == 1,
                'Expected one loc per url')
        path = route(entry.findtext(SM + 'loc', ''))
        require(path not in pages, f'Duplicate URL: {path}')
        links = {}
        for link in entry.findall(LINK):
            if link.get('rel') == 'alternate':
                lang = link.get('hreflang')
                require(lang and lang not in links, f'Missing or duplicate hreflang: {path}')
                links[lang] = route(link.get('href', ''))
        pages[path] = links
        photos = entry.findall(IMAGE + 'image')
        for photo in photos:
            src = photo.findtext(IMAGE + 'loc', '')
            require(src.startswith('https://') and urlsplit(src).netloc and
                    urlsplit(src).path not in ('', '/') and not re.search(r'\s', src),
                    f'Invalid image URL: {path}')
            if src.startswith(ORIGIN + '/'):
                images.add(same_site_path(src))
        match = DETAIL.fullmatch(path)
        if match:
            require(photos, f'Missing beach image: {path}')
            slug = match[2]
            en, es = '/beach/' + slug, '/es/playa/' + slug
            require(links.get('en') == en and links.get('es') == es,
                    f'Incorrect beach alternates: {path}')
            details.add(slug)

    missing = sorted(known - pages.keys())
    require(not missing, f'Missing {len(missing)} baseline URLs: {missing[:5]}')
    for en, es in pairs.items():
        require(pages[en].get('es') == es and pages[es].get('en') == en,
                f'Changed translation pair: {en} and {es}')
    for path, links in pages.items():
        if not links:
            continue
        en, es = links.get('en'), links.get('es')
        require(en and es and not spanish(en) and spanish(es) and path in (en, es)
                and links.get('es-PR', es) == es and links.get('x-default', en) == en
                and (en not in pairs or {'es-PR', 'x-default'} <= links.keys())
                and all(pages.get(target) == links for target in links.values()),
                f'Invalid or nonreciprocal alternates: {path}')

    rows = json.loads(Path(catalog).read_bytes())
    require(isinstance(rows, list) and all(isinstance(r, dict) and isinstance(r.get('slug'), str)
                                           for r in rows), 'Invalid public catalog')
    slugs = {r['slug'] for r in rows}
    require(len(slugs) == len(rows), 'Duplicate catalog slug')
    require(slugs == details, f'Catalog/sitemap slug mismatch: {sorted(slugs ^ details)[:5]}')
    check_robots(Path(robots).read_text(encoding='utf-8-sig'), pages, images, slugs, viewer)
    return f'{len(pages)} URLs, {len(details) * 2} beach detail URLs, {len(slugs)} catalog slugs, robots OK'


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ('sitemap', 'robots', 'catalog'):
        parser.add_argument('--' + name, type=Path, required=True)
    parser.add_argument('--viewer', default=VIEWER, help='Release-specific /3d/.../index.html path')
    try:
        print(check(**vars(parser.parse_args())))
    except (ValueError, ET.ParseError, OSError) as exc:
        parser.exit(1, f'Sitemap regression: {exc}\n')
