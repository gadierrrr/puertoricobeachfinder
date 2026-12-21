import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { once } from 'node:events';
import { readFile, readdir } from 'node:fs/promises';
import { extname, resolve } from 'node:path';
import { brotliCompressSync, constants } from 'node:zlib';

export const profiles = [
  { key: 'desktop', width: 1365, height: 768, dpr: 1, down: 50, up: 10, latency: 20 },
  { key: 'phone', width: 390, height: 844, dpr: 2, down: 10, up: 4, latency: 80 }
];
const mime = {
  '.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.mjs': 'text/javascript',
  '.json': 'application/json', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.avif': 'image/avif',
  '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.png': 'image/png', '.ico': 'image/x-icon',
  '.woff2': 'font/woff2', '.wasm': 'application/wasm'
};

// Versioned static release model. Compress at setup time and use the browser's real cache.
export async function serve(root) {
  const files = new Map();
  async function collect(base) {
    for (const entry of await readdir(resolve(root, base), { withFileTypes: true })) {
      const name = base + entry.name;
      if (entry.name.startsWith('.') || entry.isSymbolicLink()) continue;
      if (entry.isDirectory()) { await collect(name + '/'); continue; }
      if (!entry.isFile()) continue;
      const ext = extname(name);
      const data = await readFile(resolve(root, name));
      const text = ['.html', '.css', '.js', '.mjs', '.json', '.svg'].includes(ext);
      const br = text ? brotliCompressSync(data, { params: { [constants.BROTLI_PARAM_QUALITY]: 5 } }) : null;
      files.set('/' + name, { data, br, type: mime[ext] || 'application/octet-stream' });
    }
  }
  await collect('');
  assert(files.has('/index.html') && files.has('/catalog.json'), 'Expected a built static release');
  const server = createServer((req, res) => {
    const url = req.url.split('?')[0];
    const file = files.get(url === '/' ? '/index.html' : url);
    if (!file || !['GET','HEAD'].includes(req.method)) {
      res.writeHead(404).end();
      return;
    }
    const compress = file.br && /\bbr\b/.test(req.headers['accept-encoding'] || '');
    const data = compress ? file.br : file.data;
    res.writeHead(200, {
      'Content-Type': file.type, 'Content-Length': data.length,
      'Cache-Control': file.type === 'text/html' ? 'no-store' : 'public,max-age=31536000,immutable',
      ...(file.br ? { Vary: 'Accept-Encoding' } : {}), ...(compress ? { 'Content-Encoding': 'br' } : {})
    });
    res.end(req.method === 'GET' ? data : undefined);
  });
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  return { origin: 'http://127.0.0.1:' + server.address().port, close() {
    server.close();
    server.closeAllConnections();
  } };
}

export function select(rows, pilots) {
  assert.equal(new Set(pilots).size, 10, 'Need ten unique pilot slugs');
  assert.equal(pilots.length, 10);
  return pilots.map(slug => {
    assert.match(slug, /^[a-z0-9-]+$/);
    const matches = rows.filter(row => row.slug === slug);
    assert.equal(matches.length, 1, 'Missing or duplicate pilot ' + slug);
    const row = matches[0];
    assert(row.name && row.mode === '3d', 'Pilot does not have 3D coverage: ' + slug);
    return row;
  });
}

// The mark timestamps and request timestamps are relative to the current performance.timeOrigin.
export function metrics(raw, switching) {
  const { first, interactive, full, choice, switched, resources, fences } = raw;
  const start = switching ? choice : 0;
  const end = switching ? switched : full;
  assert(Number.isFinite(start) && Number.isFinite(end) && start < end, 'Missing or reversed full-frame mark');
  if (!switching) {
    assert(Number.isFinite(first) && first >= 0, 'Missing atlas-first-visual mark');
    assert(Number.isFinite(interactive) && interactive >= 0, 'Missing atlas-interactive mark');
  }
  assert(fences.some(t => t >= start && t <= end), 'Full detail reported without a completed WebGL fence');
  const requests = resources.filter(r => r.start >= start && r.end <= end);
  return {
    firstMs: switching ? null : first, interactiveMs: switching ? null : interactive,
    fullMs: end - start, requests,
    transferBytes: requests.reduce((v, r) => v + r.transfer, 0),
    encodedBytes: requests.reduce((v, r) => v + r.encoded, 0),
    cacheHits: requests.filter(r => !r.transfer && r.encoded).length
  };
}

export function budgets(r) {
  const targets = r.mode === 'switch' ? [['switch', r.fullMs, 300]] :
    [['first', r.firstMs, 300], ['interactive', r.interactiveMs, 700], ['full', r.fullMs, 1000]];
  const failed = targets.filter(([, value, limit]) => !(Number.isFinite(value) && value < limit)).map(([name]) => name);
  if (r.fps != null && r.fps < 60) failed.push('fps');
  return failed;
}

export function markdown(report) {
  const fmt = n => n == null ? '—' : n.toFixed(1);
  const lines = [
    '# Beach atlas browser measurements', '',
    'Chromium engine ' + (report.browser || 'unavailable') + ' on Linux, software WebGL. Cold runs start in isolated browser contexts. Warm runs open a second tab in the same context.',
    'The browser reports the renderer as ' + (report.gpu?.renderer || report.samples[0]?.renderer || 'unavailable') + '.',
    'The phone profile emulates viewport, touch, DPR and network in desktop Chrome. This is a cloud lab result. It cannot establish performance on physical phones or a production CDN.', '',
    ...profiles.map(p => '- ' + p.key + ' · ' + p.width + '×' + p.height + ' @' + p.dpr + ', ' + p.down + '/' + p.up + ' Mbps down/up, ' + p.latency + ' ms latency'),
    '', 'Targets are first visual <300 ms, interactive <700 ms, full <1000 ms, beach switch <300 ms and 60 completed frames/s.',
    'Full is measured from navigation start or the result click to the viewer’s GPU completion mark. Transfer is the browser-reported kB for requests started and completed in that interval. Cached and prefetched work is itemized in measurements.json. FPS counts observed WebGL fence completions during the Mar Chiquita motion probe.', '',
    '| Trial | Beach | Profile | Load | First ms | Interactive ms | Full ms | Transfer kB | FPS | Misses |',
    '|---:|---|---|---|---:|---:|---:|---:|---:|---|'
  ];
  for (const r of report.samples) {
    lines.push('| ' + [r.trial, r.slug, r.profile, r.mode, fmt(r.firstMs), fmt(r.interactiveMs), fmt(r.fullMs), fmt(r.transferBytes/1000), fmt(r.fps), budgets(r).join(', ') || 'None measured'].join(' | ') + ' |');
  }
  if (report.errors.length) {
    lines.push('', '## Functional failures', '');
    for (const e of report.errors) lines.push('- ' + e.stage + ' — ' + e.message.replaceAll(/\s+/g,' ').slice(0,380));
  }
  lines.push('', 'Successful samples ' + report.samples.length + ' of ' + report.expected + '. Functional failures ' + report.errors.length + '.');
  return lines.join('\n') + '\n';
}
