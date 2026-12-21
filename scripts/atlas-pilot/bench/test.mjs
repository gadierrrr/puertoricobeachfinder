import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { budgets, markdown, metrics, select, serve } from './lib.mjs';

test('static server compresses text, caches only assets and ignores symlinks', async t => {
  const root = await mkdtemp(new URL('./fixture-', import.meta.url));
  t.after(() => rm(root, { recursive: true, force: true }));
  await writeFile(join(root, 'index.html'), '<p>Atlas</p>');
  await writeFile(join(root, 'catalog.json'), '[]');
  await mkdir(join(root, 'scenes'));
  await writeFile(join(root, 'scenes', 'a.webp'), Buffer.from([1,2,3]));
  await symlink(join(root, 'catalog.json'), join(root, 'link'));
  const server = await serve(root);
  t.after(() => server.close());
  const response = await fetch(server.origin + '/?beach=test', { headers: { 'accept-encoding': 'br' } });
  assert.equal(response.headers.get('cache-control'), 'no-store');
  assert.equal(response.headers.get('content-encoding'), 'br');
  assert.equal(await response.text(), '<p>Atlas</p>');
  const asset = await fetch(server.origin + '/scenes/a.webp');
  assert.match(asset.headers.get('cache-control'), /immutable/);
  assert.equal(asset.headers.get('content-type'), 'image/webp');
  assert.equal(asset.headers.get('content-encoding'), null);
  assert.deepEqual([...(await asset.bytes())], [1,2,3]);
  assert.equal((await fetch(server.origin + '/link')).status, 404);
  assert.equal((await fetch(server.origin + '/missing')).status, 404);
});

test('all ten pilots must have a unique 3D catalog entry', async () => {
  const pilots = JSON.parse(await readFile(new URL('../pilots.json', import.meta.url), 'utf8'));
  const rows = pilots.map(slug => ({slug, mode: '3d', name: slug}));
  assert.deepEqual(select([...rows].reverse(),pilots), rows);
  assert.throws(() => select(rows.slice(1), pilots), /Missing/);
  assert.throws(() => select([...rows,rows[1]], pilots), /duplicate/);
  assert.throws(() => select(rows, pilots.slice(1)), /ten unique/);
  rows[1].mode = 'aerial';
  assert.throws(() => select(rows, pilots), /3D coverage/);
});

const raw = {
  first: 90, full: 460, interactive: 461, choice: 920, switched: 1150,
  fences: [459, 620, 1149],
  resources: [
    { start: 0, end: 30, transfer: 510, encoded: 210 },
    { start: 35, end: 45, transfer: 0, encoded: 1300 },
    { start: 80, end: 450, transfer: 5500, encoded: 5200 },
    { start: 800, end: 960, transfer: 700, encoded: 400 },
    { start: 920, end: 1150, transfer: 610, encoded: 310 },
    { start: 940, end: 1151, transfer: 830, encoded: 530 }
  ]
};

test('navigation and switching use independent byte and timing intervals', () => {
  const nav = metrics(raw, false);
  assert.equal(nav.fullMs, 460);
  assert.equal(nav.interactiveMs, 461);
  assert.equal(nav.transferBytes, 6010);
  assert.equal(nav.encodedBytes, 6710);
  assert.equal(nav.cacheHits, 1);
  const afterClick = metrics(raw, true);
  assert.equal(afterClick.firstMs, null);
  assert.equal(afterClick.fullMs, 230);
  assert.equal(afterClick.transferBytes, 610);
  assert.equal(afterClick.requests.length, 1);
});

test('marks alone cannot substitute for a completed fence', () => {
  assert.throws(() => metrics({...raw, first: null}, false), /first-visual/);
  assert.throws(() => metrics({...raw, interactive: undefined}, false), /interactive/);
  assert.throws(() => metrics({...raw, full: 0}, false), /full-frame/);
  assert.throws(() => metrics({...raw, choice: null}, true), /full-frame/);
  assert.throws(() => metrics({...raw, fences: [620,1149]}, false), /fence/);
  assert.throws(() => metrics({...raw, fences: [459,620]}, true), /fence/);
});

test('budget misses and functional errors remain visible separately', () => {
  const sample = { slug: 'mar-chiquita', trial: 1, profile: 'phone', mode: 'cold', ...metrics(raw, false) };
  assert.deepEqual(budgets({...sample, fps: 60}), []);
  assert.deepEqual(budgets({...sample, firstMs: 300, interactiveMs: 700, fullMs: 1000, fps: 59.9}),
    ['first', 'interactive', 'full', 'fps']);
  assert.deepEqual(budgets({mode: 'switch', fullMs: 300}), ['switch']);
  assert.deepEqual(budgets({mode: 'switch', fullMs: 299}), []);
  const summary = markdown({ expected: 2, samples: [sample], errors: [{ stage: 'phone', message: 'No WebGL' }] });
  assert.match(summary, /mar-chiquita.*460\.0/);
  assert.match(summary, /Successful samples 1 of 2/);
  assert.match(summary, /No WebGL/);
});
