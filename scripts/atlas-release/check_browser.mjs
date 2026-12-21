// Run against a built static release. Dependencies come from atlas-pilot/bench/package-lock.json.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { join, resolve, sep } from 'node:path';
import { serve } from '../atlas-pilot/bench/lib.mjs';

const { chromium } = createRequire(new URL('../atlas-pilot/bench/package.json',import.meta.url))('playwright-core');
const [, , source, output] = process.argv;
if (!source || !output) throw Error('Usage: node check_browser.mjs <static-site> <report-folder>');
const site = resolve(source), out = resolve(output);
assert(site !== out && !out.startsWith(site + sep), 'Write the report outside the published site');
await mkdir(out, { recursive: true });
const report = { samples: [], passed: [], failures: [] };
const save = async () => {
  const lines = [
    '# Release smoke checks','',
    'Chromium ' + (report.browser || 'unavailable') + ' · SwiftShader · loopback HTTP · reduced motion · no network throttling.',
    'These are individual cloud samples. The mobile viewport emulates touch and DPR on the same CPU. A switch measures the keyboard selection click to GPU completion.',
    '', '| Check | Beach | Preview ms | Controls ms | Full ms | Packet bytes |',
    '|---|---|---:|---:|---:|---:|'
  ];
  for (const r of report.samples) {
    lines.push('| ' + [r.check, r.slug, r.previewMs ?? '—', r.controlsMs ?? '—', r.fullMs, r.packetBytes].join(' | ') + ' |');
  }
  lines.push('', 'Passed checks · ' + (report.passed.join(', ') || 'none'), '');
  for (const e of report.failures) lines.push('- ' + e.check + ' — ' + e.message.replaceAll(/\s+/g,' ').slice(0,320));
  await writeFile(join(out,'index.md'), lines.join('\n') + '\n');
  await writeFile(join(out,'measurements.json'), JSON.stringify(report,null,2) + '\n');
};

const executable = process.env.BENCH_CHROMIUM;
const launch = !executable ? {channel:'chrome'} : executable === 'playwright' ? {} : {executablePath:executable};
let server;
async function check(name, body) {
  const phone = name === 'phone', fallback = name === 'fallback';
  let browser, page;
  const requests = [], errors = [];
  try {
    browser = await chromium.launch({ ...launch, headless:true, args:[
      '--use-gl=angle', '--use-angle=swiftshader', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
      ...(fallback ? ['--disable-webgl'] : [])
    ]});
    report.browser = browser.version();
    page = await browser.newPage({
      viewport:phone ? {width:390,height:844} : {width:1365,height:768},
      hasTouch:phone, isMobile:phone, deviceScaleFactor:phone ? 2 : 1,
      reducedMotion:'reduce', serviceWorkers:'block', locale:phone ? 'es-PR' : 'en-US'
    });
    page.setDefaultTimeout(15000);
    page.on('pageerror', e => errors.push(e.message));
    page.on('request', r => {
      const url = new URL(r.url());
      if (!/^https?:$/.test(url.protocol)) return;
      if (url.origin !== server.origin) errors.push('External resource requested');
      requests.push(url.pathname);
    });
    page.on('response', r => {
      if (r.status() >= 400) errors.push(r.status() + ' ' + new URL(r.url()).pathname);
    });
    await body(page, requests);
    assert.equal(errors.length, 0, errors.join(' | '));
    report.passed.push(name);
    console.log('PASS',name);
  } catch (e) {
    report.failures.push({check:name, message:e.message, errors});
    if (page) await shot(page,'failed-' + name).catch(()=>{});
  } finally {
    await browser?.close();
    await save();
  }
}

const shot = (page,name) => page.screenshot({path:join(out,name + '.png'),scale:'css',timeout:20000});
const packets = requests => requests.filter(p=>p.endsWith('.bin'));
const url = (row, lang) => server.origin + '/?beach=' + encodeURIComponent(row.slug) + '&lang=' + lang;
async function guide(view, row, lang, embedded=false) {
  const link = view.locator('a#guide');
  assert(await link.isVisible(), 'Missing beach guide');
  assert.equal(await link.getAttribute('href'), (lang==='es'?'/es/playa/':'/beach/')+row.slug);
  assert.equal(await link.textContent(), lang==='es'?'Guía de playa':'Beach guide');
  assert.equal(await link.getAttribute('target'), embedded?'_top':null);
  assert.equal(await view.locator('#closeViewer').isVisible(), embedded);
}
// A same-origin guide stand-in keeps the check independent of the PHP server.
async function embed(page, row, lang) {
  const host = server.origin + (lang==='es'?'/es/playa/':'/beach/')+row.slug;
  await page.route(host, route=>route.fulfill({contentType:'text/html',body:`
    <!doctype html><script>
    window.events=[];
    window.addEventListener('message',e=>{
      if(e.origin===location.origin && e.source===document.querySelector('iframe').contentWindow)
        window.events.push(e.data);
    });
    </script><iframe width="390" height="740" src="${url(row,lang).replace('&','&amp;')}"></iframe>`}));
  await page.goto(host+'#3d',{waitUntil:'domcontentloaded'});
  return page.frameLocator('iframe');
}
async function message(page,type,row) {
  await page.waitForFunction(()=>window.events.length,null,{timeout:35000});
  assert.deepEqual(await page.evaluate(()=>window.events.shift()), {type:'apex:'+type,slug:row.slug});
}
async function measure(page, row, check) {
  const switching = check === 'switch';
  const target = switching ? 'atlas-switch-full' : 'atlas-full-frame';
  await page.waitForFunction(name => performance.getEntriesByName(name,'mark').length ||
    /unavailable|sin 3d/i.test(document.querySelector('#format')?.textContent), target, {timeout:35000,polling:100});
  assert.equal(await page.locator('#format').textContent(),'3D','Unexpected aerial fallback');
  assert.equal(await page.locator('h1').textContent(),row.name);
  assert.equal(new URL(page.url()).searchParams.get('beach'),row.slug);
  for (const sel of ['#frame canvas','#tourStart','#views button','#lights button','#info']) {
    assert(await page.locator(sel).first().isVisible(),'Missing '+sel);
  }
  const sample = await page.evaluate(({target,packet, switching}) => {
    const get = name => performance.getEntriesByName(name,'mark').at(-1)?.startTime;
    const full = get(target), origin = switching ? window.selectionStart : 0;
    const resource = performance.getEntriesByType('resource').find(r => new URL(r.name).pathname === packet);
    const gl = document.querySelector('canvas').getContext('webgl2');
    if (!gl || gl.isContextLost()) throw Error('No active WebGL 2 renderer');
    const info = gl.getExtension('WEBGL_debug_renderer_info');
    return {
      pageOrigin:performance.timeOrigin, renderer:gl.getParameter(info?.UNMASKED_RENDERER_WEBGL ?? gl.RENDERER),
      previewMs:switching ? null : Math.round(get('atlas-first-visual')),
      controlsMs:switching ? null : Math.round(get('atlas-interactive')),
      fullMs:Math.round(full - origin), packetBytes:resource?.decodedBodySize, packetComplete:resource?.responseEnd <= full
    };
  }, {target,switching,packet:'/scenes/'+encodeURIComponent(row.slug)+'/'+row.packet});
  assert(Number.isFinite(sample.fullMs) && sample.fullMs > 0,'Invalid full-frame timing');
  if (!switching) assert([sample.previewMs,sample.controlsMs].every(Number.isFinite),'Missing preview or controls mark');
  assert(sample.packetComplete && sample.packetBytes === row.bytes,'Missing or incomplete scene packet');
  assert(!/\d+\.\d+ s/.test(await page.locator('#status').textContent()),'Debug badge visible');
  report.samples.push({check,slug:row.slug,...sample});
  return sample.pageOrigin;
}

try {
  const html = await readFile(join(site,'index.html'),'utf8');
  const catalogStart = html.indexOf('const atlasRows=');
  assert(catalogStart>0, 'Missing inline catalog');
  const early = html.slice(0,catalogStart);
  assert.match(early, /<meta name="robots" content="noindex">/);
  assert.match(early, /<link rel="stylesheet" href="\.\/style\.css">/);
  report.passed.push('early noindex and stylesheet');
  const rows = JSON.parse(await readFile(join(site,'catalog.json'),'utf8'));
  const pilot = rows.find(r=>r.poster && r.slug==='mar-chiquita') || rows.find(r=>r.poster);
  const others = rows.filter(r=>!r.poster);
  const aliases = row => [row.aliases].flat().filter(a=>typeof a==='string' && a.trim());
  const keyboard = others.find(r=>aliases(r).length);
  assert(pilot && keyboard, 'Include a pilot poster row and a nonpilot row with a search alias');
  const remaining = others.filter(r=>r!==keyboard);
  const phone = remaining.find(r=>!r.lengths[2] && r.lengths[3]===16) || remaining[0] || keyboard;
  const alias = aliases(keyboard)[0].normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase();
  report.count = rows.length;
  server = await serve(site);
  await check('desktop',async(page, requests)=>{
    await page.goto(url(pilot,'en'),{waitUntil:'domcontentloaded'});
    const start = await measure(page,pilot,'desktop');
    await guide(page,pilot,'en');
    assert(requests.includes('/scenes/'+pilot.slug+'/start-wide.webp'));
    await shot(page,'desktop');
    await page.keyboard.press('/');
    await page.locator('#search:focus').waitFor();
    const names = await page.locator('#results button').evaluateAll(buttons=>buttons.map(b=>b.getAttribute('aria-label')));
    assert.equal(names.length,rows.length);
    assert.deepEqual(names,[...names].sort((a,b)=>a.localeCompare(b,'es')));
    await page.locator('#search').fill(alias);
    const choice = page.locator('#results').getByRole('button',{name:keyboard.name,exact:true});
    await choice.focus();
    assert.equal(packets(requests).length,1,'Browsing the directory fetched extra scenes');
    await page.evaluate(()=>document.querySelector('#results').addEventListener('click',
      e=>{window.selectionStart=e.timeStamp}, {once:true,capture:true}));
    await choice.press('Enter');
    assert.equal(await measure(page,keyboard,'switch'),start,'Selection reloaded the document');
    await guide(page,keyboard,'en');
    assert.equal(packets(requests).length,2);
    await shot(page,'switch');
  });
  await check('phone',async(page, requests)=>{
    await page.goto(url(phone,'es'),{waitUntil:'domcontentloaded'});
    await measure(page,phone,'phone');
    await guide(page,phone,'es');
    assert.equal(await page.locator('html').getAttribute('lang'),'es');
    assert(requests.includes('/scenes/'+phone.slug+'/thumb.webp'));
    assert.equal(packets(requests).length,1);
    await shot(page,'phone');
    await page.locator('#tourStart').tap();
    await page.locator('#step').tap();
    assert.match(await page.locator('#tour strong').textContent(),/^2 \/ 4/);
    assert.equal(await page.locator('#views button').nth(1).getAttribute('aria-pressed'),'true');
    await page.locator('#exit').tap();
    await page.locator('#info').tap();
    await page.locator('article a[href$="scene.json"]').waitFor();
    assert.equal(await page.locator('article dd').count(),0,'Debug timings visible');
  });
  await check('embedded',async(page,requests)=>{
    const frame = await embed(page,pilot,'es');
    await message(page,'ready',pilot);
    await message(page,'loaded',pilot);
    const historySize = await page.evaluate(()=>history.length);
    const close = frame.getByRole('button',{name:'Volver a la guía'});
    assert(await close.isVisible());
    assert(!await frame.locator('#guide').isVisible());
    await close.click();
    await message(page,'close',pilot);
    await frame.locator('#browse').click();
    await frame.locator('#search').press('Escape');
    await frame.locator('#list').waitFor({state:'hidden'});
    await frame.locator('#browse').click();
    await frame.locator('#search').fill(alias);
    await frame.locator('#results').getByRole('button',{name:keyboard.name,exact:true}).click();
    await message(page,'change',keyboard);
    await message(page,'ready',keyboard);
    await message(page,'loaded',keyboard);
    await guide(frame,keyboard,'es',true);
    assert.equal(await page.evaluate(()=>history.length),historySize,'Scene added modal history');
    assert.equal(packets(requests).length,2,'Expected one scene packet per selection');
    await frame.locator('#closeViewer').press('Escape');
    await message(page,'close',keyboard);
  });
  await check('fallback',async(page, requests)=>{
    for (const query of ['beach=__unknown__','beach=','beach='+pilot.slug+'&beach='+phone.slug]) {
      await page.goto(server.origin+'/?'+query,{waitUntil:'domcontentloaded'});
      await page.getByText('Beach unavailable.',{exact:false}).waitFor();
      assert(!await page.locator('#hud').isVisible());
      assert.equal(await page.locator('#guide').getAttribute('href'),null);
      assert(!requests.some(path=>path.startsWith('/scenes/')),'Invalid link fetched a beach');
    }
    await page.goto(url(phone,'en'),{waitUntil:'domcontentloaded'});
    await page.waitForFunction(()=>{
      const img=document.querySelector('#poster');
      return img&&!img.hidden&&img.src.startsWith('blob:')&&img.naturalWidth>0;
    },null,{timeout:25000});
    assert.equal(await page.locator('h1').textContent(),phone.name);
    await guide(page,phone,'en');
    assert.match(await page.locator('#format').textContent(),/3D unavailable/);
    assert(!await page.locator('footer').isVisible());
    assert(!await page.locator('#tourStart').isVisible());
    assert.equal(await page.evaluate(()=>performance.getEntriesByName('atlas-full-frame').length),0);
    await shot(page,'fallback');
    await embed(page,phone,'en');
    await message(page,'fallback',phone);
  });
} catch (e) {
  report.failures.push({check:'setup',message:e.message});
} finally {
  server?.close();
  await save();
  console.log(await readFile(join(out,'index.md'),'utf8'));
  if (report.failures.length) process.exitCode=1;
}
