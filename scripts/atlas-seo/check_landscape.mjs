// Check geometry in the real server-rendered guide, including with no JavaScript.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { resolve, sep } from 'node:path';

const { chromium } = createRequire(new URL('../atlas-pilot/bench/package.json', import.meta.url))('playwright-core');
if (!process.argv[2]) throw Error('Usage: node scripts/atlas-seo/check_landscape.mjs build/seo');
const root = resolve(process.argv[2], 'classic');
const host = 'http://127.0.0.1';
const executable = process.env.BENCH_CHROMIUM;
const options = !executable ? {channel: 'chrome'} : executable === 'playwright' ? {} : {executablePath: executable};
const browser = await chromium.launch({...options, headless: true});
let count = 0;
try {
  const page = await browser.newPage({
    javaScriptEnabled: false, isMobile: true, hasTouch: true, serviceWorkers: 'block'
  });
  await page.route('**/*', async route => {
    const url = new URL(route.request().url());
    const path = decodeURIComponent(url.pathname);
    const file = resolve(root, '.' + path + (path.endsWith('/') ? 'index.html' : ''));
    if (url.origin !== host || !file.startsWith(root + sep)) return route.abort();
    return route.fulfill({path: file}).catch(() => route.abort());
  });

  for (const path of ['/beach/mar-chiquita/', '/es/playa/la-playuela-playa-sucia/']) {
    await page.goto(host + path);
    for (const [width, height, size] of [[844, 390, 100], [568, 320, 100], [320, 568, 100],
                                        [844, 390, 200], [390, 844, 200], [1365, 768, 100]]) {
      await page.setViewportSize({width, height});
      const checks = await page.evaluate(percent => {
        document.documentElement.style.fontSize = percent + '%';
        window.scrollTo({top: 0, behavior: 'instant'});
        const get = selector => document.querySelector(selector);
        const header = get('#main-nav').getBoundingClientRect();
        const crumbs = get('nav[aria-label="Breadcrumb"]').getBoundingClientRect();
        const title = get('h1').getBoundingClientRect();
        const cover = get('img[fetchpriority="high"]').getBoundingClientRect();
        const link = get('[data-apex-launch]');
        const rect = link.getBoundingClientRect();
        function reachable() {
          const b = link.getBoundingClientRect();
          return link.contains(document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2));
        }
        const visible = reachable();
        if (!visible) link.scrollIntoView({block: 'center', behavior: 'instant'});
        return {
          belowNav: header.bottom <= crumbs.top && crumbs.bottom <= title.top && title.bottom <= rect.top,
          withinCover: cover.top <= crumbs.top && cover.bottom >= rect.bottom && cover.width >= innerWidth,
          fits: title.left >= 0 && title.right <= innerWidth && rect.right <= innerWidth,
          touchTarget: rect.height >= 44 && rect.width >= 44,
          accessible: visible || (percent > 100 && reachable())
        };
      }, size);
      for (const [name, ok] of Object.entries(checks)) {
        assert(ok, path + ' ' + width + 'x' + height + ' ' + size + '% text · ' + name);
      }
      count++;
    }
  }
  console.log('Classic hero geometry and touch targets passed (' + count + ' cases)');
} finally {
  await browser.close();
}
