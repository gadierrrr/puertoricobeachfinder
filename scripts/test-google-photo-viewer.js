const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const page = fs.readFileSync(require('node:path').join(__dirname, '../components/beach/modals.php'), 'utf8');
const source = page
  .match(/\/\/ Google Places photo viewer\.[\s\S]*?\n\}\)\(\);/)[0]
  .replace(/HIDDEN_FOR = <\?=[\s\S]*?\?>/, 'HIDDEN_FOR = ""')
  .replace(/<\?=[\s\S]*?\?>/g, '"unavailable"');

// `serves(src)` decides whether an image request succeeds.
function boot(serves, count = 3) {
  const requests = [], toasts = [], nodes = {};
  const node = () => ({ hidden: true, style: {}, removeAttribute() {}, handlers: {}, addEventListener(n, f) { this.handlers[n] = f; } });
  for (const id of ['gp-viewer', 'gp-img', 'gp-count', 'gp-author']) nodes[id] = node();
  const queue = [];
  const request = (src, img) => { requests.push(src); queue.push(() => img?.handlers[serves(src) ? 'load' : 'error']?.()); };
  Object.defineProperty(nodes['gp-img'], 'src', { set(src) { request(src, this); } });
  const events = [];
  const window = { bfTrack: (name, props) => events.push([name, props]) };
  const context = { window, requests,
    Image: function () { Object.defineProperty(this, 'src', { set: src => request(src, null) }); },
    document: { getElementById: id => nodes[id], addEventListener() {}, body: { style: {} }, documentElement: { lang: 'en' } },
    showToast: message => toasts.push(message), encodeURIComponent,
    fetch: async () => ({ ok: true, json: async () => ({ photos: Array.from({ length: count }, (_, i) => ({ src: 'photo-' + i })) }) }) };
  Object.defineProperty(context, 'closeGooglePhotos', { get: () => window.closeGooglePhotos });
  vm.runInNewContext(source, context);
  const settle = () => { while (queue.length) queue.shift()(); };
  return { window, events, requests, toasts, viewer: nodes['gp-viewer'], open: async () => { await window.openGooglePhotos('beach'); settle(); }, next: () => { window.gpNext(); settle(); } };
}

test('opening requests only the photo on screen', async () => {
  const v = boot(() => true);
  await v.open();
  assert.deepEqual(v.requests, ['photo-0']);
  assert.equal(v.viewer.hidden, false);
});

test('an unavailable service stops after two requests and closes', async () => {
  const v = boot(() => false, 10);
  await v.open();
  assert.equal(v.requests.length, 2);
  assert.equal(v.viewer.hidden, true);
  assert.equal(v.toasts.length, 1);
  assert.equal(v.events.at(-1)[0], 'google_photos_unavailable');
  assert.equal(v.events.at(-1)[1].reason, 'image_error');
});

test('a single bad photo is skipped without closing', async () => {
  const v = boot(src => src !== 'photo-1');
  await v.open();
  v.next();
  assert.deepEqual(v.requests, ['photo-0', 'photo-1', 'photo-2']);
  assert.equal(v.viewer.hidden, false);
  assert.equal(v.toasts.length, 0);
});

test('separate bad photos do not add up to a failure', async () => {
  const v = boot(src => !['photo-1', 'photo-3'].includes(src), 6);
  await v.open();
  v.next();
  v.next();
  assert.equal(v.requests.at(-1), 'photo-4');
  assert.equal(v.viewer.hidden, false);
});
