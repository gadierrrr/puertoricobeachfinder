"""Generate test input from public routes only. No HTTP or production catalog needed."""
import json
import tempfile
import unittest
import xml.etree.ElementTree as ET
from pathlib import Path

import sitemap as audit


def add_page(root, path, en=None, es=None):
    page = ET.SubElement(root, audit.SM + 'url')
    ET.SubElement(page, audit.SM + 'loc').text = audit.ORIGIN + path
    if en:
        for language, url in (('en', en), ('es', es), ('es-PR', es), ('x-default', en)):
            ET.SubElement(page, audit.LINK, rel='alternate', hreflang=language,
                          href=audit.ORIGIN + url)
    if audit.DETAIL.fullmatch(path):
        image = ET.SubElement(page, audit.IMAGE + 'image')
        ET.SubElement(image, audit.IMAGE + 'loc').text = audit.ORIGIN + '/photos/coast.webp'
    return page


class SitemapTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        paths, pairs = audit.baseline()
        root = ET.Element(audit.SM + 'urlset')
        for en, es in pairs.items():
            add_page(root, en, en, es)
            add_page(root, es, en, es)
        for single in paths - pairs.keys() - set(pairs.values()):
            add_page(root, single)
        cls.xml = ET.tostring(root)
        cls.slugs = sorted(p[7:] for p in paths if p.startswith('/beach/'))

    def setUp(self):
        self.root = ET.fromstring(self.xml)
        self.pages = {e.findtext(audit.SM + 'loc')[len(audit.ORIGIN):]: e for e in self.root}

    def run_check(self, robots='User-agent: *\nDisallow: /admin/\n', slugs=None):
        with tempfile.TemporaryDirectory() as tmp:
            xml, txt, data = [Path(tmp) / n for n in ('sitemap.xml', 'robots.txt', 'catalog.json')]
            ET.ElementTree(self.root).write(xml)
            txt.write_text(robots)
            data.write_text(json.dumps([{'slug': s} for s in
                                        (self.slugs if slugs is None else slugs)]))
            return audit.check(xml, txt, data)

    def test_baseline_and_valid_additions(self):
        self.assertIn('1082 URLs, 858 beach detail URLs, 429 catalog slugs', self.run_check())
        en, es = '/beach/new-coast', '/es/playa/new-coast'
        add_page(self.root, es, en, es)
        add_page(self.root, en, en, es)
        self.assertIn('1084 URLs, 860 beach detail URLs', self.run_check(slugs=self.slugs + ['new-coast']))

    def test_missing_route_even_when_count_is_unchanged(self):
        self.root.remove(self.pages['/advertise'])
        add_page(self.root, '/replacement')
        with self.assertRaisesRegex(ValueError, 'Missing 1 baseline'):
            self.run_check()

    def test_duplicate_page(self):
        add_page(self.root, '/quiz')
        with self.assertRaisesRegex(ValueError, 'Duplicate URL'):
            self.run_check()

    def test_variants_cannot_bypass_catalog_or_page_checks(self):
        for path in ('/go?c=123', '/go/tour', '/local-out', '/ad-out', '/auth/google',
                     '/?municipality=Culebra', '/es?municipality=Vieques', '/abc.php',
                     '/beach/mar-chiquita?ref=test', '/beach/foo_bar', '/beach/UPPER',
                     '/es/playa/flamenco-beach/', '/beach/foo/extra', '/beach', '/es/beach/foo',
                     '/beach/%66oo', '/guides', '/es/guias', '/quiz/'):
            with self.subTest(path=path), self.assertRaisesRegex(ValueError, 'route'):
                audit.route(audit.ORIGIN + path)
        add_page(self.root, '/go/affiliate')
        with self.assertRaisesRegex(ValueError, 'outbound route'):
            self.run_check()

    def test_queried_alternate_is_rejected_but_image_queries_are_valid(self):
        page = self.pages['/beach/mar-chiquita']
        photo = page.find(audit.IMAGE + 'image/' + audit.IMAGE + 'loc')
        photo.text = audit.ORIGIN + '/images/Mar_Chiquita.webp?v=2'
        self.assertIn('robots OK', self.run_check())
        with self.assertRaisesRegex(ValueError, 'robots.txt blocks'):
            self.run_check('User-agent: *\nDisallow: /images/Mar_Chiquita.webp?v=2$')
        link = page.find(audit.LINK)
        link.set('href', link.get('href') + '?ref=duplicate')
        with self.assertRaisesRegex(ValueError, 'Noncanonical page route'):
            self.run_check()

    def test_missing_spanish_image(self):
        page = self.pages['/es/playa/mar-chiquita']
        page.remove(page.find(audit.IMAGE + 'image'))
        with self.assertRaisesRegex(ValueError, 'Missing beach image'):
            self.run_check()

    def test_blank_image(self):
        self.pages['/beach/mar-chiquita'].find(audit.IMAGE + 'image/' + audit.IMAGE + 'loc').text = ''
        with self.assertRaisesRegex(ValueError, 'Invalid image'):
            self.run_check()

    def test_wrong_pair(self):
        for link in self.pages['/quiz'].findall(audit.LINK):
            if link.get('hreflang') == 'es':
                link.set('href', audit.ORIGIN + '/es')
        with self.assertRaisesRegex(ValueError, 'Changed translation pair'):
            self.run_check()

    def test_broken_regional_alternate(self):
        page = self.pages['/es/playa/mar-chiquita']
        page.remove(next(link for link in page if link.get('hreflang') == 'es-PR'))
        with self.assertRaisesRegex(ValueError, 'nonreciprocal'):
            self.run_check()

    def test_both_pages_drop_default_alternate(self):
        for path in ('/', '/es'):
            page = self.pages[path]
            page.remove(next(link for link in page if link.get('hreflang') == 'x-default'))
        with self.assertRaisesRegex(ValueError, 'nonreciprocal'):
            self.run_check()

    def test_new_page_with_missing_partner(self):
        add_page(self.root, '/new-guide', '/new-guide', '/es/guia-nueva')
        with self.assertRaisesRegex(ValueError, 'nonreciprocal'):
            self.run_check()

    def test_replacement_catalog_slug(self):
        with self.assertRaisesRegex(ValueError, 'slug mismatch'):
            self.run_check(slugs=self.slugs[1:] + ['wrong-slug'])

    def test_viewer_excluded_from_sitemap(self):
        add_page(self.root, audit.VIEWER)
        with self.assertRaisesRegex(ValueError, '3D viewer'):
            self.run_check()

    def test_robots_disallow(self):
        for rule in ('/3d/', '/3d/*/index.html$', '/*?beach=*', '/es/playa/',
                     '/beach/mar-chiquita$', '/guides/', '/photos/'):
            with self.subTest(rule=rule), self.assertRaisesRegex(ValueError, 'robots.txt blocks'):
                self.run_check('User-agent: *\nAllow: /\nDisallow: ' + rule)

    def test_named_bots_and_precedence(self):
        rules = 'User-agent: *\nDisallow: /es/\nAllow: /es/\nDisallow: /3d/*/private/\n'
        self.assertIn('robots OK', self.run_check(rules))
        with self.assertRaisesRegex(ValueError, 'blocks googlebot'):
            self.run_check(rules + 'User-agent: Googlebot\nDisallow: /beach/\n')


if __name__ == '__main__':
    unittest.main()
