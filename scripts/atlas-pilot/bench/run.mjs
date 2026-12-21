import assert from 'node:assert/strict';
import { readFile, mkdir, writeFile } from 'node:fs/promises';
import { resolve, join, sep } from 'node:path';
import { chromium } from 'playwright-core';
import { profiles, metrics, markdown, select, serve } from './lib.mjs';

const [, , input, output] = process.argv;
if (!input || !output) throw Error('Usage: node bench/run.mjs path-to-dist path-to-new-report');
const root = resolve(input), out = resolve(output);
assert(out !== root && !out.startsWith(root + sep), 'Keep reports outside the site');
const repeats = Number(process.env.BENCH_REPEATS ?? 2);
assert(Number.isInteger(repeats) && repeats > 0 && repeats <= 4, 'Expected 1–4 repeats');
await mkdir(out, { recursive: true });
const report = { profiles, expected: 9 + 6 * repeats, samples: [], errors: [], diagnostics: [] };
const summary = async () => {
  await writeFile(join(out,'measurements.json'), JSON.stringify(report, null, 2) + '\n');
  await writeFile(join(out,'index.md'), markdown(report));
};
const expiry = Date.now() + 8 * 60 * 1000;
let browser, server;
const mark = { first: 'atlas-first-visual', interactive: 'atlas-interactive', full: 'atlas-full-frame', switched: 'atlas-switch-full' };

async function gpuInfo() {
  const session = await browser.newBrowserCDPSession();
  try {
    const { gpu } = await session.send('SystemInfo.getInfo');
    return {
      devices: gpu.devices.map(({vendorString, deviceString, driverVersion}) => ({vendorString, deviceString, driverVersion})),
      webgl: gpu.featureStatus?.webgl, webgl2: gpu.featureStatus?.webgl2,
      renderer: gpu.auxAttributes?.glRenderer
    };
  } finally {
    await session.detach();
  }
}

// Only the benchmark tab gets these observers. Count distinct completed GPU fences,
// not callbacks issued while the renderer is still waiting for a previous draw.
function instrument() {
  performance.setResourceTimingBufferSize(1000);
  const events = window.__atlasBench = { frames: [], choice: null, lost: false };
  document.addEventListener('click', e => {
    if (e.target.closest?.('#results button')) events.choice = e.timeStamp;
  }, true);
  document.addEventListener('webglcontextlost', () => { events.lost = true; }, true);
  const proto = window.WebGL2RenderingContext?.prototype;
  if (!proto) return;
  const original = proto.clientWaitSync;
  const observed = new WeakSet();
  proto.clientWaitSync = function (...args) {
    const state = original.apply(this, args);
    if ((state === this.ALREADY_SIGNALED || state === this.CONDITION_SATISFIED) && !observed.has(args[0])) {
      observed.add(args[0]);
      events.frames.push(performance.now());
    }
    return state;
  };
}

async function setup(page, p) {
  page.setDefaultTimeout(12000);
  await page.addInitScript(instrument);
  const cdp = await page.context().newCDPSession(page);
  const bandwidth = {
    latency: p.latency, downloadThroughput: p.down * 125000, uploadThroughput: p.up * 125000
  };
  await cdp.send('Network.enable');
  await cdp.send('Network.emulateNetworkConditionsByRule', {
    offline: false, matchedNetworkConditions: [{ urlPattern: '', ...bandwidth }]
  });
  await cdp.send('Network.overrideNetworkState', { offline: false, ...bandwidth,
    connectionType: p.key === 'phone' ? 'cellular4g' : 'wifi' });
}

async function ready(page, row, mode) {
  const switching = mode === 'switch';
  const target = switching ? mark.switched : mark.full;
  // Fail promptly on a fallback instead of treating the aerial image as 3D.
  await page.waitForFunction(name => {
    const format = document.querySelector('#format')?.textContent || '';
    return performance.getEntriesByName(name, 'mark').length > 0 ||
      window.__atlasBench.lost || /unavailable|no coverage/i.test(format);
  }, target, { timeout: 28000, polling: 100 });
  const status = await page.evaluate(() => ({
    format: document.querySelector('#format')?.textContent, lost: window.__atlasBench.lost
  }));
  assert(!status.lost && status.format === '3D', '3D unavailable: ' + JSON.stringify(status));
  const controls = ['#frame canvas', '#browse', '#views button', '#lights button', '#info', '#adjust button'];
  if (row.water) controls.push('#pause');
  for (const selector of controls) {
    await page.locator(selector).first().waitFor({ state: 'visible', timeout: 3500 });
  }
  const raw = await page.evaluate(names => {
    const canvas = document.querySelector('#frame canvas');
    const gl = canvas?.getContext('webgl2');
    if (!gl || gl.isContextLost()) throw Error('No active WebGL 2 renderer');
    const debug = gl.getExtension('WEBGL_debug_renderer_info');
    const stamps = Object.fromEntries(Object.entries(names).map(([key, name]) =>
      [key, performance.getEntriesByName(name, 'mark').at(-1)?.startTime]));
    return {
      ...stamps, choice: window.__atlasBench.choice, fences: window.__atlasBench.frames,
      pageOrigin: performance.timeOrigin, title: document.querySelector('h1')?.textContent.trim(),
      renderer: gl.getParameter(debug?.UNMASKED_RENDERER_WEBGL ?? gl.RENDERER),
      buffer: [gl.drawingBufferWidth, gl.drawingBufferHeight],
      resources: [...performance.getEntriesByType('navigation'), ...performance.getEntriesByType('resource')]
        .filter(e => e.name.startsWith(location.origin + '/')).map(e => ({
          path: new URL(e.name).pathname, start: e.startTime, end: e.responseEnd,
          transfer: e.transferSize, encoded: e.encodedBodySize, decoded: e.decodedBodySize
        }))
    };
  }, mark);
  assert.equal(raw.title, row.name.trim(), 'Wrong beach loaded');
  assert(raw.buffer.every(x => x > 0), 'WebGL buffer has no pixels');
  const sample = metrics(raw, switching);
  const extras = switching ? raw.resources.filter(r =>
    r.start < raw.choice && r.path.startsWith('/scenes/' + row.slug + '/')) : [];
  if (row.packet) {
    const path = '/scenes/' + row.slug + '/' + row.packet;
    const packet = [...sample.requests, ...extras].find(r => r.path === path && r.decoded === row.bytes);
    assert(packet && packet.end <= (switching ? raw.switched : raw.full),
      'Full frame lacks the complete scene packet ' + path);
    sample.packetCached = packet.transfer === 0;
    sample.packetBytes = packet.decoded;
  }
  return {
    ...sample, pageOrigin: raw.pageOrigin, renderer: raw.renderer, buffer: raw.buffer,
    preClickTargetRequests: extras,
    finishedAfterFull: raw.resources.filter(r => r.end > (switching ? raw.switched : raw.full))
  };
}

async function shot(page, name) {
  await page.screenshot({ path: join(out, name + '.png'), type: 'png', scale: 'css', timeout: 15000 });
}

async function motion(page) {
  // Trigger a camera move through the viewer UI. The 1.5 s sample also includes ocean motion.
  const second = page.locator('#views button').nth(1);
  await page.evaluate(() => {
    document.querySelector('#views').addEventListener('click', () => {
      window.__atlasBench.probe = performance.now();
    }, { once: true, capture: true });
  });
  await second.click();
  assert.equal(await second.getAttribute('aria-pressed'), 'true', 'Camera control inactive');
  const probe = await page.evaluate(async () => {
    const events = window.__atlasBench;
    const start = events.probe;
    await new Promise(resolve => setTimeout(resolve, Math.max(0, start + 1500 - performance.now())));
    const count = events.frames.filter(t => t > start && t <= start + 1500).length;
    return { completed: count, fps: count / 1.5, lost: events.lost };
  });
  assert(!probe.lost, 'WebGL context lost during motion');
  return probe;
}

async function scenario(p, row, trial, next) {
  const profile = p.key;
  const context = await browser.newContext({
    viewport: { width: p.width, height: p.height }, deviceScaleFactor: p.dpr, hasTouch: profile === 'phone',
    isMobile: profile === 'phone', reducedMotion: 'no-preference', locale: 'en-US', serviceWorkers: 'block'
  });
  const diagnostic = { profile, slug: row.slug, trial, warnings: [], failures: [] };
  report.diagnostics.push(diagnostic);
  let page, phase = 'cold';
  const startTab = async () => {
    page = await context.newPage();
    page.on('pageerror', e => diagnostic.failures.push(e.message.slice(0,350)));
    page.on('response', r => {
      if (r.status() >= 400) diagnostic.failures.push(r.status() + ' ' + new URL(r.url()).pathname);
    });
    page.on('console', msg => {
      if (['error','warning'].includes(msg.type()) && diagnostic.warnings.length < 10)
        diagnostic.warnings.push(msg.text().slice(0,350));
    });
    await setup(page,p);
    await page.goto(server.origin + '/?beach=' + row.slug + '&lang=en', { waitUntil: 'commit', timeout: 18000 });
    return { slug: row.slug, trial, profile, mode: phase, ...await ready(page, row, phase) };
  };
  try {
    const cold = await startTab();
    report.samples.push(cold);
    if (trial === 1) await shot(page, profile + '-' + row.slug);
    if (next) {
      Object.assign(cold, await motion(page));
      phase = 'warm';
      await page.close();
      const warm = await startTab();
      report.samples.push(warm);
      phase = 'switch';
      await page.locator('#browse').click();
      await page.locator('#search').fill(next.slug);
      const result = page.locator('#results').getByRole('button', { name: next.name, exact: true });
      if (profile === 'phone') await result.tap();
      else await result.click();
      const switched = await ready(page, next, phase);
      assert.equal(switched.pageOrigin, warm.pageOrigin, 'Beach switch performed a hard navigation');
      report.samples.push({ slug: next.slug, from: row.slug, trial, profile, mode: phase, ...switched });
      if (trial === 1 && profile === 'phone') await shot(page, profile + '-' + next.slug);
    }
    assert(!diagnostic.failures.length, diagnostic.failures.join(' | '));
  } catch (e) {
    const stage = [profile, row.slug, trial, phase].join('-');
    report.errors.push({ stage, message: e.message });
    diagnostic.failureState = await page?.evaluate(() => ({
      display: document.querySelector('#format')?.textContent,
      loading: document.querySelector('#loading')?.textContent,
      marks: performance.getEntriesByType('mark').map(e => e.name)
    })).catch(() => null);
    console.error(stage, e.message.slice(0, 500), JSON.stringify(diagnostic));
    if (page && !page.isClosed()) await shot(page, 'failed-' + stage).catch(() => {});
  } finally {
    await context.close();
    await summary();
  }
}

try {
  const json = async url => JSON.parse(await readFile(url,'utf8'));
  const rows = select(await json(join(root,'catalog.json')), await json(new URL('../pilots.json',import.meta.url)));
  server = await serve(root);
  const chrome = process.env.BENCH_CHROMIUM;
  browser = await chromium.launch({
    ...(chrome ? { executablePath: chrome } : { channel: 'chrome' }),
    headless: true,
    args: ['--use-gl=angle','--use-angle=swiftshader','--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1']
  });
  report.browser = browser.version();
  report.gpu = await gpuInfo().catch(e => ({ error: e.message }));
  console.log('GPU diagnostics', JSON.stringify(report.gpu));
  const mar = rows.find(r => r.slug === 'mar-chiquita');
  const flamenco = rows.find(r => r.slug === 'flamenco-beach');
  assert(mar && flamenco, 'Expected Mar Chiquita and Flamenco');
  const plan = [];
  for (let trial = 1; trial <= repeats; trial++) for (const p of profiles) plan.push([p, mar, trial, flamenco]);
  for (const r of rows) if (r !== mar) plan.push([profiles[0],r,1]);
  for (const args of plan) {
    if (Date.now() > expiry || (report.errors.length >= 2 && !report.samples.length)) {
      throw Error('Stopped after repeated renderer failure or the eight-minute time budget');
    }
    console.log('Measuring', args[0].key, args[1].slug, 'trial', args[2]);
    await scenario(...args);
  }
  assert.equal(report.samples.length, report.expected, 'Incomplete measurement set');
} catch (e) {
  report.errors.push({ stage: 'harness', message: e.message });
} finally {
  await browser?.close().catch(() => {});
  server?.close();
  await summary();
  console.log(markdown(report));
  if (report.errors.length) process.exitCode = 1;
}
