#!/usr/bin/env node
// Exercise the rendered pages alongside test-robots.js, without adding parameters
// to exact URLs or following a redirect past the hop under test.
const assert = require('node:assert/strict');
const origin = new URL(process.argv[2]).origin;

async function check() {
  for (const [path, target] of [['/index.php', '/'], ['/login.php', '/login']]) {
    const response = await fetch(origin + path, { redirect: 'manual' });
    assert.equal(response.status, 301, path);
    assert.equal(new URL(response.headers.get('location'), origin).href, origin + target, path);
  }

  for (const [path, directive] of [
    ['/', 'index'], ['/es', 'index'], ['/login', 'noindex'],
    ['/es?page=2', 'index'], ['/es?utm_source=test', 'index'],
    ['/es?municipality=San+Juan&tags%5B%5D=snorkeling', 'noindex'],
    ['/es?municipality=San%20Juan&tags[]=snorkeling', 'noindex'],
    ['/best-surfing-beaches', 'index'], ['/best-surfing-beaches?view=map', 'noindex'],
    ['/es/mejores-playas-para-surf', 'index'],
  ]) {
    const response = await fetch(origin + path, { redirect: 'manual' });
    assert.equal(response.status, 200, path);
    const html = await response.text();
    const meta = [...html.matchAll(/<meta name="robots" content="([^"]+)"/gi)];
    assert.equal(meta.length, 1, path);
    assert.equal(meta[0][1].split(',')[0].trim(), directive, path);
    const canonical = [...html.matchAll(/<link rel="canonical" href="([^"]+)"/gi)];
    assert.equal(canonical.length, 1, path);
    const url = new URL(canonical[0][1]);
    assert.equal(url.pathname + url.search + url.hash, path.split('?')[0], path);
  }
  console.log('PASS: legacy redirects, clean and filtered robots directives and canonical paths.');
}

check().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
