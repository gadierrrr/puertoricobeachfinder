/* Runs public/sw.js against fake caches: what may be kept on a device, and what
   a visitor sees with no connection. Run with: node --test scripts/test-service-worker.js */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

const ORIGIN = 'https://example.test';
const source = fs.readFileSync(path.join(__dirname, '../public/sw.js'), 'utf8');
const PUBLIC = 'public, max-age=0, s-maxage=300, must-revalidate';
const SIGNED_IN = 'private, no-cache, max-age=0, must-revalidate';

function boot(seed = {}) {
  const stores = new Map(Object.entries(seed).map(([name, urls]) => [name, new Map(urls.map((u) => [ORIGIN + u, new Response('old')]))]));
  const key = (request) => new URL(typeof request === 'string' ? request : request.url, ORIGIN).href;
  const cacheFor = (name) => {
    if (!stores.has(name)) stores.set(name, new Map());
    const store = stores.get(name);
    return {
      put: async (request, response) => { store.set(key(request), response); },
      delete: async (request) => store.delete(key(request)),
      keys: async () => [...store.keys()].map((url) => ({ url })),
      addAll: async (requests) => {
        for (const request of requests) { installed.push(request); store.set(key(request), await reply(request)); }
      }
    };
  };
  const installed = [];
  let reply = async () => new Response('ok');
  const handlers = {};
  const context = {
    self: {
      location: { origin: ORIGIN }, registration: {}, clients: { claim: async () => {} },
      skipWaiting() {}, addEventListener: (type, fn) => { handlers[type] = fn; }
    },
    caches: {
      open: async (name) => cacheFor(name),
      keys: async () => [...stores.keys()],
      delete: async (name) => stores.delete(name),
      match: async (request) => {
        for (const store of stores.values()) if (store.has(key(request))) return store.get(key(request)).clone();
        return undefined;
      }
    },
    Request: class { constructor(url, options) { this.url = ORIGIN + url; Object.assign(this, options); } },
    fetch: (request) => reply(request), Response, URL, Promise, console
  };
  vm.runInNewContext(source, context);

  async function lifecycle(type) {
    const work = [];
    handlers[type]({ waitUntil: (p) => work.push(p) });
    await Promise.all(work);
  }
  /** Returns what the page receives, or null when the worker leaves the request alone. */
  async function request(url, { headers = {}, mode = 'navigate', destination = '', method = 'GET', offline = false, status = 200 } = {}) {
    reply = async () => {
      if (offline) throw new TypeError('no connection');
      return new Response('fresh ' + url, { status, headers: { 'Content-Type': 'text/html', 'Cache-Control': PUBLIC, ...headers } });
    };
    let answer = null;
    const work = [];
    handlers.fetch({
      request: { url: new URL(url, ORIGIN).href, method, mode, destination },
      preloadResponse: undefined,
      respondWith: (p) => { answer = p; },
      waitUntil: (p) => work.push(p)
    });
    const response = answer === null ? null : await answer;
    for (let i = 0; i < work.length; i++) await work[i];
    return response === null || response === undefined ? response : response.text();
  }
  const kept = () => [...stores.values()].flatMap((store) => [...store.keys()]).map((url) => url.replace(ORIGIN, ''));
  return { lifecycle, request, kept, stores, installed, handlers };
}

test('personal pages never enter the offline cache and fall back to the offline page', async () => {
  const app = boot();
  await app.lifecycle('install');
  const before = app.kept();
  const personal = [
    '/beach-day', '/beach-day?beach=x&date=2027-01-02&from=ponce', '/es/dia-de-playa?beach=x', '/beach-day.php',
    '/compare?beaches=1,2', '/es/comparar-playas?beaches=1,2', '/profile', '/es/perfil', '/favorites', '/es/favoritos',
    '/lists', '/list/abc', '/admin/beaches', '/quiz-results?token=t', '/es/resultados-quiz-playa', '/verify?token=t',
    '/es/verificar', '/unsubscribe', '/onboarding', '/es/bienvenida', '/es/iniciar-sesion', '/profile/'
  ];
  for (const url of personal) {
    assert.match(await app.request(url), /^fresh/, url);
    assert.deepEqual(app.kept(), before, `${url} must not be kept`);
    assert.equal(await app.request(url, { offline: true }), 'ok', `${url} offline shows /offline`);
  }
});

test('responses marked private or no-store are never kept, whatever the page', async () => {
  const app = boot();
  for (const control of [SIGNED_IN, 'no-store', 'no-store, no-cache, must-revalidate, max-age=0', 'max-age=0,private']) {
    await app.request('/beach/flamenco-beach', { headers: { 'Cache-Control': control } });
    await app.request('/images/x.webp', { mode: 'no-cors', destination: 'image', headers: { 'Cache-Control': control } });
    await app.request('/api/beaches.php', { mode: 'cors', headers: { 'Cache-Control': control, 'Content-Type': 'application/json' } });
  }
  assert.deepEqual(app.kept(), []);
});

test('public pages keep working without a connection', async () => {
  const app = boot();
  await app.lifecycle('install');
  for (const url of ['/beach/flamenco-beach', '/es/playa/flamenco-beach', '/', '/es', '/guides/beach-safety-tips', '/compare', '/beaches-in-culebra']) {
    await app.request(url);
    assert.equal(await app.request(url, { offline: true }), 'fresh ' + url);
  }
  assert.equal(await app.request('/beach/never-visited', { offline: true }), 'ok');
  assert.equal(await app.request('/beach/missing', { status: 404 }), 'fresh /beach/missing');
  assert.ok(!app.kept().includes('/beach/missing'));
});

test('signed-in fragments stay out; public beach data is still kept', async () => {
  const app = boot();
  const json = { 'Content-Type': 'application/json' };
  await app.request('/api/beaches.php?page=2', { mode: 'cors' });
  await app.request('/some-fragment', { mode: 'cors' });
  await app.request('/api/beach-plan.php?index=1', { mode: 'cors', headers: json });
  await app.request('/api/lists.php', { mode: 'cors', headers: json });
  assert.deepEqual(app.kept(), []);
  await app.request('/api/beaches.php?format=json', { mode: 'cors', headers: json });
  await app.request('/api/beach-detail.php?id=1', { mode: 'cors' });
  await app.request('/assets/css/styles.css?v=5', { mode: 'no-cors', destination: 'style', headers: { 'Content-Type': 'text/css' } });
  assert.equal(app.kept().length, 3);
  assert.equal(await app.request('/api/beach-plan.php', { mode: 'cors', method: 'POST' }), null);
  assert.equal(await app.request('/auth/google/callback.php?code=x'), null);
});

test('a new version removes every older cache and installs without cookies', async () => {
  const app = boot({ 'beach-finder-v2.2.0': ['/profile', '/quiz-results?token=t'], 'beach-finder-data-v2.2.0': ['/api/beaches.php'], other: ['/keep'] });
  await app.lifecycle('install');
  await app.lifecycle('activate');
  assert.ok(app.installed.every((request) => request.credentials === 'omit' && request.cache === 'reload'));
  assert.ok(!app.kept().some((url) => ['/profile', '/quiz-results?token=t', '/api/beaches.php'].includes(url)));
  assert.ok(app.kept().includes('/keep'));
});

test('filling the image cache never evicts the offline page', async () => {
  const app = boot();
  await app.lifecycle('install');
  const precached = app.kept();
  for (let i = 0; i < 230; i++) {
    await app.request(`/images/${i}.webp`, { mode: 'no-cors', destination: 'image', headers: { 'Content-Type': 'image/webp' } });
  }
  const kept = app.kept();
  precached.forEach((url) => assert.ok(kept.includes(url), url));
  assert.equal(kept.length, precached.length + 200);
  assert.ok(!kept.includes('/images/0.webp') && kept.includes('/images/229.webp'));
});

test('every precached file exists, because one miss fails the whole install', () => {
  const list = source.match(/PRECACHE_ASSETS = \[([\s\S]*?)\]/)[1].match(/'([^']+)'/g).map((s) => s.slice(1, -1));
  const root = path.join(__dirname, '../public');
  for (const url of list) {
    const file = url === '/' ? '/index.php' : (path.extname(url) ? url : url + '.php');
    assert.ok(fs.existsSync(root + file), url);
  }
});
