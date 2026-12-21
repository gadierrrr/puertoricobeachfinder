// Offline browser checks against fixture.py output. Use the same Chromium as the release smoke tests.
import assert from 'node:assert/strict';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { join, resolve, sep } from 'node:path';

const { chromium } = createRequire(new URL('../atlas-pilot/bench/package.json', import.meta.url))('playwright-core');
const [, , source, output] = process.argv;
if (!source || !output) throw Error('Usage: node scripts/atlas-seo/check_pages.mjs build/seo reports/seo');
const site = resolve(source), out = resolve(output);
assert(site !== out && !out.startsWith(site + sep), 'Write the report outside the fixture');
await mkdir(out, { recursive: true });
const cases = JSON.parse(await readFile(new URL('../../config/3d/seo-pilot.json', import.meta.url), 'utf8'));
const main = 'mar-chiquita', urlBase = 'http://127.0.0.1';
const launch = '[data-apex-launch]', modal = 'dialog#apex-explorer';
const lifecycle = ['apex_open', 'apex_ready', 'apex_full', 'apex_close'];
const report = { browser: '', passed: [], failures: [], samples: [], screenshots: [], noScript: 0, controls: 0 };
const pagePath = (slug, lang) => (lang === 'es' ? '/es/playa/' : '/beach/') + slug + '/';
const isViewer = path => /^\/3d(?:\/|$)/.test(path);
const shot = async (page, name) => {
  await page.screenshot({ path: join(out, name + '.png'), scale: 'css', timeout: 20000 });
  report.screenshots.push(name + '.png');
};
async function save() {
  const lines = [
    '# Beach guide browser checks', '',
    'Chromium ' + report.browser + ' with software WebGL. Static PHP fixtures use synthetic guide content and real viewer assets. The phone view emulates touch and screen size. External and API calls are blocked.',
    '', 'Guides checked without JavaScript · ' + report.noScript,
    '', 'Control pages checked with JavaScript · ' + report.controls,
    '', '| Layout and device | Entry | Close | Early 3D requests | Viewer events |',
    '|---|---|---|---:|---|'
  ];
  for (const r of report.samples) lines.push('| ' + [r.check, r.entry, r.exit, r.early ?? '—', r.events.join(' → ')].join(' | ') + ' |');
  lines.push('', 'Completed · ' + (report.passed.join(', ') || 'none'), '');
  for (const f of report.failures) lines.push('- ' + f.check + ' — ' + f.message.replace(/\s+/g, ' ').slice(0, 400));
  for (const name of report.screenshots) lines.push('', '![' + name.slice(0, -4) + '](' + name + ')');
  await writeFile(join(out, 'measurements.json'), JSON.stringify(report, null, 2) + '\n');
  await writeFile(join(out, 'index.md'), lines.join('\n') + '\n');
}

// Intercept every request, including frames. Nothing is forwarded to a live site or API.
async function fixture(context, folder, state) {
  await context.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    const path = decodeURIComponent(url.pathname);
    if (isViewer(path)) state.requests.push(path);
    if (url.origin !== urlBase || /^\/api(?:\/|$)/.test(path) || request.method() !== 'GET') {
      return route.abort('blockedbyclient');
    }
    const file = resolve(folder, '.' + path, ...(path.endsWith('/') ? ['index.html'] : []));
    if (!file.startsWith(folder + sep)) return route.abort('blockedbyclient');
    try {
      return await route.fulfill({ path: file });
    } catch (error) {
      if (error.code !== 'ENOENT') throw error;
      return route.fulfill({ status: 404, body: 'Missing fixture file' });
    }
  });
}

async function openGuide(page, slug, lang, hash = '') {
  const response = await page.goto(urlBase + pagePath(slug, lang) + hash, { waitUntil: 'load' });
  assert.equal(response?.status(), 200, slug + ' fixture missing');
  assert(await page.locator('h1').first().isVisible(), slug + ' guide heading missing');
}
async function anchor(page, slug, lang) {
  const link = page.locator(launch);
  assert.equal(await link.count(), 1, slug + ' must have one 3D entry');
  assert(await link.isVisible(), slug + ' link is hidden');
  const rect = await link.boundingBox();
  assert(rect.width >= 44 && rect.height >= 44, slug + ' 3D link must have a 44px touch target');
  if (page.viewportSize().width <= 560) {
    const menu = page.locator('#mobile-menu-button');
    assert(await menu.isVisible() && await menu.evaluate(button => {
      const box = button.getBoundingClientRect();
      return box.left >= 0 && box.right <= innerWidth && box.top >= 0 && box.bottom <= innerHeight &&
        button.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
    }), slug + ' mobile menu is hidden, clipped or covered');
  }
  const href = await link.evaluate(a => a.matches('a[href]') ? a.href : '');
  const target = new URL(href);
  assert.equal(target.origin, urlBase);
  assert.match(target.pathname, /^\/3d\/[A-Za-z0-9_-]+\/(?:index\.html)?$/);
  assert.deepEqual(target.searchParams.getAll('beach'), [slug]);
  assert.deepEqual(target.searchParams.getAll('lang'), [lang]);
  return href;
}
async function untargeted(page, slug) {
  const selectors = [launch, 'a[href*="/3d/"]', modal, 'script[src*="apex-explorer.js"]'];
  assert.equal(await page.locator(selectors.join(', ')).count(), 0, 'Control targeted: ' + slug);
}
async function noScript(page, state, lang) {
  for (const slug of [...cases.pilot, ...cases.control]) {
    await openGuide(page, slug, lang);
    if (cases.pilot.includes(slug)) await anchor(page, slug, lang);
    else await untargeted(page, slug);
    assert.deepEqual(state.requests, [], slug + ' fetched 3D without JavaScript');
    report.noScript++;
  }
}
async function controls(page, state, lang) {
  for (const slug of cases.control) {
    await openGuide(page, slug, lang, '#3d');
    await untargeted(page, slug);
    assert.deepEqual(state.requests, [], slug + ' control requested a viewer');
    assert.deepEqual(await events(page), [], slug + ' recorded a viewer metric');
    report.controls++;
  }
}
async function legacyLink(page, state, lang) {
  await page.addInitScript(() => {
    delete HTMLDialogElement.prototype.showModal;
    delete HTMLDialogElement.prototype.close;
  });
  await openGuide(page, main, lang);
  const href = await anchor(page, main, lang);
  assert.deepEqual(state.requests, []);
  await page.locator(launch).click();
  await page.waitForURL(href);
  await page.locator('#guide').waitFor();
  assert.equal(await page.locator('#guide').getAttribute('href'), pagePath(main, lang).slice(0, -1));
  assert.equal(await page.locator('#browse:visible, #status:visible, #info:visible, dialog:visible').count(), 0);
  await page.waitForFunction(() => performance.getEntriesByName('atlas-full-frame').length > 0,
    null, { timeout: 40000 });
  assert(await page.locator('#frame canvas').isVisible());
}
const events = page => page.evaluate(() => window.__guideQA.events);
const tracked = page => page.evaluate(() => window.__guideQA.tracked);
const guideSnapshot = page => page.evaluate(() => {
  const description = document.querySelector('meta[name=description]')?.content;
  return {
    id: window.__guideQA.id, title: document.title, text: document.querySelector('h1').textContent,
    canonical: document.querySelector('link[rel="canonical"]')?.href,
    copy: description && document.body.textContent.includes(description) ? description : null
  };
});

async function assertMessageBoundary(page) {
  // Both a foreign origin and a different sender on the right origin must be ignored.
  const before = await events(page);
  await page.evaluate(slug => {
    const child = document.querySelector('#apex-explorer iframe').contentWindow;
    const data = { type: 'apex:close', slug };
    for (const [origin, source] of [['https://example.invalid', child], [location.origin, window]]) {
      window.dispatchEvent(new MessageEvent('message', { data, source, origin }));
    }
  }, main);
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  assert.deepEqual(await events(page), before, 'Untrusted close produced a metric');
  assert(await page.locator(modal).isVisible(), 'Untrusted message closed the viewer');
  assert.equal(new URL(page.url()).hash, '#3d');
}

async function viewer(page, state, check, lang, phone, direct, exit) {
  const entry = direct ? 'direct #3d' : 'guide link';
  await openGuide(page, main, lang, direct ? '#3d' : '');
  const heading = page.locator('h1').first();
  assert.match(await heading.textContent(), /mar\s+chiquita/i);
  const guide = await guideSnapshot(page);
  assert(guide.copy && guide.canonical, 'Missing guide copy or canonical');
  let early = null;
  if (!direct) {
    const href = await anchor(page, main, lang);
    await page.locator(launch).scrollIntoViewIfNeeded();
    await page.evaluate(() => document.fonts.ready);
    await shot(page, check + '-guide');
    assert.deepEqual(await events(page), [], 'Viewer metric before launch');
    assert.deepEqual(state.requests, [], '3D requested before activation');
    early = state.requests.length;
    const open = page.locator(launch);
    if (phone) await open.tap(); else await open.click();
    await page.locator(modal + ' iframe').waitFor();
    assert.equal(await page.locator(modal + ' iframe').evaluate(f => f.src), href);
  }
  await page.locator(modal + '[open]').waitFor();
  assert.equal(page.url(), urlBase + pagePath(main, lang) + '#3d');
  assert.equal(await page.locator(modal + ' iframe').count(), 1);
  const frame = page.frameLocator(modal + ' iframe');
  await page.waitForFunction(() => window.__guideQA.events.includes('apex_full') ||
    window.__guideQA.events.includes('apex_fallback'), null, { timeout: 40000 });
  assert.deepEqual(await events(page), lifecycle.slice(0, 3), 'Expected one full 3D launch');
  assert.equal(await frame.locator('#format').textContent(), '3D');
  assert.equal(await frame.locator('html').getAttribute('lang'), lang);
  assert.match(await frame.locator('h1').textContent(), /mar\s+chiquita/i);
  assert(await frame.locator('#frame canvas').isVisible());
  assert(await frame.locator('#closeViewer').isVisible());
  assert(await frame.locator('body').evaluate(() => performance.getEntriesByName('atlas-full-frame', 'mark').length > 0));
  assert(state.requests.some(p => p.endsWith('.bin')), 'Missing 3D scene request');
  assert.deepEqual(await guideSnapshot(page), guide, 'Opening the viewer replaced the guide');
  await assertMessageBoundary(page);
  if (!direct) await shot(page, check + '-modal');
  if (exit === 'Back') await page.goBack({ waitUntil: 'commit' });
  else if (exit === 'Escape') {
    await frame.locator('#closeViewer').focus();
    await page.keyboard.press('Escape');
  } else await frame.locator('#closeViewer').click();
  await page.locator(modal).waitFor({ state: 'hidden' });
  await page.waitForURL(urlBase + pagePath(main, lang));
  await page.waitForFunction(() => window.__guideQA.events.includes('apex_close'));
  assert.equal(await page.locator(modal + ' iframe[src*="/3d/"]').count(), 0, 'Active frame after close');
  assert(await heading.isVisible(), 'Guide no longer visible after close');
  assert.deepEqual(await guideSnapshot(page), guide, 'Returning from 3D changed or reloaded the guide');
  assert(await page.locator(launch).evaluate(link => link === document.activeElement), 'Guide link lost focus');
  const observed = await events(page);
  assert.deepEqual(observed, lifecycle, 'Unexpected or duplicate viewer metrics');
  assert.deepEqual(await tracked(page), observed, 'Analytics did not receive the complete lifecycle');
  report.samples.push({ check, entry, exit, early, events: observed, viewerRequests: state.requests });
}

async function languageReload(page, state, lang) {
  await openGuide(page, main, lang, '#3d');
  const frame = page.frameLocator(modal + ' iframe');
  const back = page.locator(modal + ' .apex-return');
  const full = count => page.waitForFunction(n =>
    window.__guideQA.events.filter(e => e === 'apex_full').length === n, count, { timeout: 40000 });
  await full(1);
  await frame.locator('#browse').tap();
  await frame.locator('#search').fill('flamenco');
  await frame.locator('#results button').first().tap();
  await full(2);
  await frame.locator('#lang').tap();
  await full(3);
  assert.equal(await frame.locator('#guide').getAttribute('href'), '/beach/flamenco-beach');
  assert.deepEqual(await page.evaluate(() => window.__guideQA.full), [
    [main, 'es'], ['flamenco-beach', 'es'], ['flamenco-beach', 'en']
  ]);
  assert(await back.isHidden(), 'Parent exit obscures a working viewer');

  // Break only the second language request. A shared #3d link has no prior
  // browser history to return to when the new frame lacks a close button.
  const failed = new URL(await frame.locator('body').evaluate(() => location.href));
  failed.searchParams.set('lang', lang);
  state.expected404 = failed.href;
  await page.route(failed.href, route => route.fulfill({ status: 404, body: 'Missing viewer' }));
  await page.clock.install();
  await frame.locator('#lang').tap();
  await back.waitFor({ state: 'visible' });
  await frame.getByText('Missing viewer').waitFor();
  assert(await back.evaluate(button => button === document.activeElement));
  await page.clock.fastForward(20001);
  assert((await events(page)).includes('apex_timeout'), 'Language timeout did not rearm');
  await back.tap();
  await page.locator(modal).waitFor({ state: 'hidden' });
  assert.equal(page.url(), urlBase + pagePath(main, lang));
  assert(await page.locator(launch).evaluate(link => link === document.activeElement));
  assert.deepEqual(await tracked(page), await events(page));
}

const executable = process.env.BENCH_CHROMIUM;
const options = !executable ? { channel: 'chrome' } : executable === 'playwright' ? {} : { executablePath: executable };
let browser;
async function check(layout, phone, kind, test) {
  const lang = phone ? 'es' : 'en', name = [layout, phone ? 'phone-es' : 'desktop-en', kind].join('-');
  const state = { requests: [], errors: [] };
  const context = await browser.newContext({
    javaScriptEnabled: kind !== 'noscript', reducedMotion: 'reduce', serviceWorkers: 'block',
    viewport: phone ? { width: 390, height: 844 } : { width: 1440, height: 900 },
    isMobile: phone, hasTouch: phone, deviceScaleFactor: phone ? 2 : 1, locale: phone ? 'es-PR' : 'en-US'
  });
  const page = await context.newPage();
  try {
    page.setDefaultTimeout(12000);
    await fixture(context, join(site, layout), state);
    await page.addInitScript(() => {
      if (window !== top) return;
      window.__guideQA = { events: [], tracked: [], full: [], id: crypto.randomUUID() };
      // Keep the real deferred analytics.js and intercept its local GA sink.
      window.gtag = (kind, name, props) => {
        if (kind !== 'event' || !name.startsWith('apex_')) return;
        window.__guideQA.tracked.push(name);
        if (name === 'apex_full') window.__guideQA.full.push([props.scene_slug, props.language]);
      };
      window.addEventListener('apex:metric', event => window.__guideQA.events.push(event.detail.event));
    });
    page.on('pageerror', err => state.errors.push(err.message));
    page.on('response', response => {
      if (response.url() === state.expected404 && response.status() === 404) return;
      const path = new URL(response.url()).pathname;
      if ((isViewer(path) || path.includes('apex-explorer.js') || path.includes('_apex.css')) && response.status() >= 400)
        state.errors.push(response.status() + ' ' + path);
    });
    await test(page, state, lang, name);
    assert.deepEqual(state.errors, [], 'Browser errors: ' + state.errors.join(', '));
    report.passed.push(name);
    console.log('PASS', name);
  } catch (e) {
    report.failures.push({ check: name, message: e.message, errors: state.errors, requests: state.requests });
    console.error('FAIL', name, e.message.slice(0, 500), state.errors.slice(0, 2));
    await shot(page, 'failed-' + name).catch(() => {});
  } finally {
    await context.close();
    await save();
  }
}
try {
  assert.equal(cases.pilot.length, 10);
  assert.equal(cases.control.length, 10);
  assert(cases.pilot.includes(main));
  assert.equal(new Set([...cases.pilot, ...cases.control]).size, 20);
  browser = await chromium.launch({ ...options, headless: true, args: [
    '--use-gl=angle', '--use-angle=swiftshader', '--enable-unsafe-swiftshader',
    '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1'
  ]});
  report.browser = browser.version();
  await check('redesign', true, 'language-reload', languageReload);
  await check('classic', false, 'legacy-link', legacyLink);
  for (const layout of ['classic', 'redesign']) {
    for (const phone of [false, true]) {
      await check(layout, phone, 'launch', (page, state, lang, name) =>
        viewer(page, state, name, lang, phone, false, phone ? 'Close' : 'Back'));
      await check(layout, phone, 'direct', (page, state, lang, name) =>
        viewer(page, state, name, lang, phone, true, 'Escape'));
      await check(layout, phone, 'noscript', noScript);
      await check(layout, phone, 'control', controls);
    }
  }
} catch (e) {
  report.failures.push({ check: 'setup', message: e.message });
  console.error(e.message);
} finally {
  await browser?.close();
  await save();
  if (report.failures.length) process.exitCode = 1;
}
