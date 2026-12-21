// Capture the production opening pose at two aspect ratios, before any input.
// Usage from atlas/: npm ci --prefix bench && node bench/posters.mjs dist
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readFile, realpath, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { chromium } from 'playwright-core';
import { select, serve } from './lib.mjs';

const input = process.argv[2];
if (!input || process.argv.length !== 3) throw Error('Usage: node bench/posters.mjs path-to-dist');
const root = await realpath(input);
const load = async path => JSON.parse(await readFile(path, 'utf8'));
const rows = select(await load(join(root, 'catalog.json')), await load(new URL('../pilots.json', import.meta.url)));
const views = [
  { name: 'wide', width: 1280, height: 720 },
  { name: 'tall', width: 414, height: 896 }
];

function encode(png, width, height) {
  const python = `
from io import BytesIO
from PIL import Image, ImageStat
import sys
im = Image.open(BytesIO(sys.stdin.buffer.read())).convert('RGB')
size = tuple(map(int,sys.argv[1:]))
if im.size != size or ImageStat.Stat(im.convert('L')).stddev[0] < 6:
    raise ValueError('Blank or incorrectly sized WebGL frame')
out = BytesIO()
im.save(out, format='WEBP', quality=75, method=4)
out.seek(0)
with Image.open(out) as check:
    check.load()
    if check.size != size: raise ValueError('Incorrect WebP dimensions')
sys.stdout.buffer.write(out.getvalue())
`;
  const result = spawnSync('python3', ['-c', python, String(width), String(height)], {
    input: png, maxBuffer: 4 * 1024 * 1024
  });
  if (result.error) throw result.error;
  assert.equal(result.status, 0, result.stderr.toString());
  return result.stdout;
}

// Observe the real driver response. Do not redraw, enable drawing-buffer
// preservation or move the camera to take the still.
function observe() {
  const state = window.__posterFrame = { completed: false, lost: false };
  for (const event of ['webglcontextlost', 'sceneerror']) {
    document.addEventListener(event, () => { state.lost = true; }, true);
  }
  const proto = window.WebGL2RenderingContext?.prototype;
  if (!proto) return;
  const wait = proto.clientWaitSync;
  proto.clientWaitSync = function (...args) {
    const code = wait.apply(this, args);
    if (this.canvas.matches?.('#frame canvas') &&
        (code === this.ALREADY_SIGNALED || code === this.CONDITION_SATISFIED)) state.completed = true;
    return code;
  };
}

async function capture(browser, origin, row, { name, width, height }) {
  const page = await browser.newPage({
    viewport: { width, height }, deviceScaleFactor: 1,
    isMobile: name === 'tall', hasTouch: name === 'tall',
    reducedMotion: 'reduce', serviceWorkers: 'block'
  });
  try {
    await page.addInitScript(observe);
    await page.route('**/*', route => {
      const url = new URL(route.request().url());
      if (url.origin !== origin) return route.abort();
      // This works on the first build and on a rebuild over existing stills.
      if (/\/start-(wide|tall)\.webp$/.test(url.pathname)) {
        return route.fulfill({ contentType: 'image/svg+xml',
          body: '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>' });
      }
      return route.continue();
    });
    await page.goto(origin + '/?beach=' + row.slug + '&lang=en', { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() =>
      performance.getEntriesByName('atlas-full-frame', 'mark').length ||
      window.__posterFrame.lost || /unavailable|no coverage/i.test(document.querySelector('#format')?.textContent),
      null, { timeout: 30000 });
    const state = await page.evaluate(async () => {
      await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
      const canvas = document.querySelector('#frame canvas');
      const gl = canvas?.getContext('webgl2');
      const rect = canvas?.getBoundingClientRect();
      return {
        ...window.__posterFrame,
        active: !!gl && !gl.isContextLost(),
        full: !!performance.getEntriesByName('atlas-full-frame', 'mark').length,
        visible: !!canvas?.checkVisibility() && document.querySelector('#poster')?.hidden,
        format: document.querySelector('#format')?.textContent,
        beach: document.querySelector('h1')?.textContent,
        packets: performance.getEntriesByType('resource').map(r => new URL(r.name).pathname)
          .filter(path => path.endsWith('.bin')),
        rect: [rect?.x, rect?.y, rect?.width, rect?.height, gl?.drawingBufferWidth, gl?.drawingBufferHeight]
      };
    });
    assert(state.active && state.full && state.completed && !state.lost && state.visible && state.format === '3D',
      'Fallback or incomplete WebGL render: ' + JSON.stringify(state));
    assert.equal(state.beach, row.name);
    assert(state.packets.includes('/scenes/' + row.slug + '/' + row.packet), 'Wrong beach packet');
    assert.deepEqual(state.rect, [0, 0, width, height, width, height]);
    // Read the composited canvas. A WebGL context may discard its raw color
    // buffer after presentation, making canvas.toDataURL() unreliable.
    const png = await page.screenshot({
      type: 'png', scale: 'css',
      style: 'body * { visibility:hidden !important } #frame canvas { visibility:visible !important }'
    });
    assert(await page.evaluate(() => !window.__posterFrame.lost && document.querySelector('#poster')?.hidden));
    return encode(png, width, height);
  } finally {
    await page.close();
  }
}

const server = await serve(root);
let browser;
try {
  const chrome = process.env.BENCH_CHROMIUM;
  browser = await chromium.launch({
    ...(chrome ? { executablePath: chrome } : { channel: 'chrome' }),
    headless: true,
    args: ['--use-gl=angle', '--use-angle=swiftshader', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1']
  });
  const output = new Map();
  for (const row of rows) for (const view of views) {
    const path = join(root, 'scenes', row.slug, 'start-' + view.name + '.webp');
    try {
      const webp = await capture(browser, server.origin, row, view);
      assert(![...output.values()].some(previous => previous.equals(webp)), 'Duplicate scene capture');
      output.set(path, webp);
      console.log(row.slug, view.name, webp.length, 'bytes');
    } catch (error) {
      throw new Error('Capture failed for ' + row.slug + ' (' + view.name + ')', { cause: error });
    }
  }
  // Leave previous stills intact if even one of the full renders failed.
  for (const [path, webp] of output) await writeFile(path, webp);
} finally {
  await browser?.close().catch(() => {});
  server.close();
}
