const { test } = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(require('node:path').join(__dirname, '../public/assets/js/analytics.js'), 'utf8');

function boot(events = [], storage = new Map(), enabled = true, path = '/', options = {}) {
  const handlers = {}, bodyHandlers = {}, captured = [];
  const observers = [], beacons = [], scrollHandlers = [];
  const store = { getItem: k => storage.get(k), setItem: (k, v) => storage.set(k, v) };
  const body = { addEventListener: (n, f) => (bodyHandlers[n] ||= []).push(f), closest: () => null, getAttribute: () => '' };
  const document = { cookie: 'BF_ANON_ID=local', readyState: options.readyState || 'loading', documentElement: { lang: 'en', scrollHeight: 2000 }, body,
    addEventListener: (n, f) => (handlers[n] ||= []).push(f), querySelector: () => options.guide ? {} : null,
    querySelectorAll: () => options.nodes || [], getElementById: () => null };
  const window = { BF_OUTCOME_EVENTS: events, BF_CONFIG: { appEnv: 'dev' }, BeachFinderMeta: { authenticated: 1 },
    location: { href: 'http://localhost' + path, pathname: path.split('?')[0], search: path.includes('?') ? '?' + path.split('?')[1] : '', protocol: 'http:', origin: 'http://localhost', hostname: 'localhost' },
    BF_ANALYTICS_INTERNAL: !!options.internal, innerHeight: 1000, scrollY: 500,
    addEventListener: (n, f) => { if (n === 'scroll') scrollHandlers.push(f); }, history: { replaceState() {} }, setTimeout() {} };
  function IntersectionObserver(callback, config) {
    observers.push({callback, config}); this.observe = () => {}; this.unobserve = () => {};
  }
  if (options.observe) window.IntersectionObserver = IntersectionObserver;
  if (options.posthogThrows) window.posthog = {register() {throw Error('blocked');}};
  if (enabled) window.gtag = (...args) => captured.push(args);
  vm.runInNewContext(source, { window, document, sessionStorage: store, localStorage: store, URL, URLSearchParams,
    IntersectionObserver, Blob, setTimeout: f => {f(); return 1;}, navigator: {sendBeacon: (url, body) => {beacons.push({url,body}); return true;}}, console });
  (handlers.DOMContentLoaded || []).forEach(f => f());
  return { captured, bodyHandlers, handlers, observers, beacons, scrollHandlers };
}

test('verified outcomes fire once across reloads and reject unrecognized events', () => {
  const events = [{id:'a', name:'sign_up', props:{method:'google'}}, {id:'b', name:'generate_lead', props:{source:'advertise'}}, {id:'c', name:'page_view'}];
  const storage = new Map();
  const first = boot(events, storage);
  assert.deepEqual(first.captured.map(e => e[1]), ['sign_up', 'generate_lead']);
  assert.equal(first.captured[0][2].method, 'google');
  assert.equal(boot(events, storage).captured.length, 0);
});

test('URLs and existing authentication cannot manufacture signups or leads', () => {
  assert.equal(boot([], new Map(), true, '/?src=quiz&sent=1').captured.length, 0);
});

test('favorite results use successful server response, independent of heart glyph', () => {
  const app = boot();
  const listeners = app.bodyHandlers['htmx:afterRequest'];
  function response(successful, result) {
    listeners.forEach(f => f({detail:{successful, pathInfo:{requestPath:'/api/toggle-favorite.php?variant=redesign'},
      xhr:{response:'<button>♥</button>', getResponseHeader: () => result}}}));
  }
  response(false, 'added'); response(true, null);
  assert.equal(app.captured.length, 0);
  response(true, 'added'); response(true, 'removed');
  assert.deepEqual(app.captured.map(e => e[1]), ['favorite_add', 'favorite_remove']);
});

test('blocked analytics never breaks rendering', () => {
  assert.doesNotThrow(() => boot([{id:'a',name:'sign_up'}], new Map(), false));
});

function tourLink() {
  const attrs = {'data-bf-track':'referral-click', 'data-bf-referral-campaign':'vieques-tour',
    'data-bf-referral-product':'225672P1', 'data-bf-referral-placement':'guide_tours',
    'data-bf-referral-page-slug':'bioluminescent-bays', 'data-bf-referral-locale':'es',
    'data-bf-source':'beach_detail', href:'/go?c=vieques-tour'};
  const node = {closest: s => s === '[data-bf-track]' || s === '[data-bf-referral-campaign]' || s === '[data-bf-beach-id]' ? node : null,
    getAttribute: k => attrs[k] || '', setAttribute: (k,v) => {attrs[k]=v;}};
  return node;
}

test('referrals track normal and middle clicks once, never right-click, with unambiguous attribution', () => {
  const app = boot([], new Map(), true, '/', {readyState:'complete', posthogThrows:true});
  const link = tourLink();
  for (const [type, button] of [['click',0],['auxclick',1],['auxclick',2]]) {
    app.handlers[type].forEach(f => f({type,button,target:link}));
  }
  assert.deepEqual(app.captured.map(e=>e[1]), ['R2_referral_click','R2_referral_click']);
  const props=app.captured[0][2];
  assert.equal(props.referral_campaign,'vieques-tour');
  assert.equal(props.ui_source,'beach_detail');
  assert.equal(props.product_code,'225672P1');
  assert.equal(props.locale,'es');
  assert.equal(props.source,undefined);
  assert.equal(props.campaign,undefined);
});

test('referral impressions require 25 percent visibility and deduplicate HTMX rediscovery', () => {
  const link = tourLink();
  const app=boot([], new Map(), true, '/', {observe:true,nodes:[link]});
  const observer=app.observers[0];
  observer.callback([{target:link,isIntersecting:true,intersectionRatio:0.01}]);
  assert.equal(app.captured.length,0);
  observer.callback([{target:link,isIntersecting:true,intersectionRatio:0.25}]);
  app.bodyHandlers['htmx:afterSwap'].forEach(f=>f({detail:{}}));
  observer.callback([{target:link,isIntersecting:true,intersectionRatio:1}]);
  assert.equal(app.captured.length,1);
  assert.equal(app.beacons.filter(b=>b.url.includes('/referrals/')).length,1);
});

test('internal probes do not write referral impressions or count redirect visits', () => {
  const link = tourLink();
  const app=boot([], new Map(), true, '/', {internal:true,observe:true,nodes:[link]});
  app.observers[0].callback([{target:link,isIntersecting:true,intersectionRatio:1}]);
  app.handlers.click.forEach(f=>f({type:'click',button:0,target:link}));
  assert.equal(app.beacons.length,0);
  assert.match(link.getAttribute('href'), /bf_analytics_probe=1/);
});

test('guide scroll events initialize on the served guide article', () => {
  const app=boot([], new Map(), true, '/guides/bioluminescent-bays', {guide:true});
  app.scrollHandlers.forEach(f=>f());
  assert.deepEqual(app.captured.map(e=>e[2].depth), [25,50]);
});

// Minimal DOM: `chain` is the clicked element followed by its ancestors.
function element(chain) {
  const nodes = chain.map(attrs => ({ attrs, getAttribute: k => attrs[k] ?? null, setAttribute: (k, v) => { attrs[k] = v; } }));
  const matches = (n, s) => s === 'a[href]' ? 'href' in n.attrs : s === '.bday' ? n.attrs.class === 'bday' : s.slice(1, -1) in n.attrs;
  nodes.forEach((n, i) => { n.closest = s => nodes.slice(i).find(x => matches(x, s)) || null; });
  return nodes[0];
}
function clicks(path, chain, event = { type: 'click', button: 0 }) {
  const app = boot([], new Map(), true, path);
  app.handlers[event.type].forEach(f => f({ ...event, target: element(chain) }));
  // External links also send the separate outbound_click event.
  return app.captured.filter(e => e[1] !== 'outbound_click').map(e => [e[1], e[2].beach_slug, e[2].ui_source]);
}

test('every link to a beach page counts once, labelled or not', () => {
  const A1 = 'A1_list_to_detail_click';
  assert.deepEqual(clicks('/best-beaches', [{ href: '/beach/jobos-beach' }]), [[A1, 'jobos-beach', 'page']]);
  assert.deepEqual(clicks('/es/', [{ href: 'http://localhost/es/playa/jobos-beach' }]), [[A1, 'jobos-beach', 'page']]);
  assert.deepEqual(clicks('/', [{ href: '/beach/jobos-beach', 'data-bf-track': A1, 'data-bf-source': 'card' }]), [[A1, 'jobos-beach', 'card']]);
  assert.deepEqual(clicks('/beach/a', [{ href: '/beach/b' }, { 'data-bf-beach-id': '1', 'data-bf-beach-slug': 'a', 'data-bf-source': 'beach_detail' }]), [[A1, 'b', 'beach_detail']]);
  assert.equal(clicks('/', [{ href: '/beach/b' }], { type: 'auxclick', button: 1 }).length, 1);
});

test('same beach, other pages and right-clicks are not beach visits', () => {
  for (const [path, href] of [['/beach/a', '/es/playa/a'], ['/beach/a', '#tours'], ['/', '/best-beaches'], ['/', 'https://example.com/beach/a']]) {
    assert.deepEqual(clicks(path, [{ href }]), []);
  }
  assert.deepEqual(clicks('/', [{ href: '/beach/b' }], { type: 'auxclick', button: 2 }), []);
});

test('directions count once with or without a label', () => {
  const href = 'https://www.google.com/maps/dir/?api=1&destination=x';
  const card = { 'data-bf-beach-id': '1', 'data-bf-beach-slug': 'a', 'data-bf-source': 'collection_card' };
  assert.deepEqual(clicks('/best-beaches', [{ href }, card]), [['A3_directions_click', 'a', 'collection_card']]);
  assert.deepEqual(clicks('/best-beaches', [{ href, 'data-bf-track': 'directions' }, card]), [['A3_directions_click', 'a', 'collection_card']]);
});

test('tour buttons report which one was used', () => {
  const page = { 'data-bf-beach-id': '1', 'data-bf-beach-slug': 'a', 'data-bf-source': 'beach_detail' };
  for (const kind of ['hero-tours', 'sticky-tours']) {
    assert.deepEqual(clicks('/beach/a', [{ href: '#tours', 'data-bf-track': kind }, page]), [['tours_cta_click', 'a', kind]]);
  }
});

function navSearch(results) {
  const nav = fs.readFileSync(require('node:path').join(__dirname, '../components/redesign/nav.php'), 'utf8');
  const script = nav.match(/\/\/ Nav beach-search typeahead[\s\S]*?\n\}\)\(\);/)[0];
  const on = {}, timers = new Map(), sent = [];
  let id = 0, opened = 0;
  const input = { value: '', blur() {}, addEventListener: (n, f) => { on[n] = f; } };
  const box = { querySelector: () => results.length ? { click: () => { opened++; } } : null };
  vm.runInNewContext(script, { encodeURIComponent,
    window: { bfTrack: (name, props) => sent.push([name, props.search_term, props.results_count]) },
    document: { documentElement: { lang: 'en' }, getElementById: i => i === 'nav-search-input' ? input : box, addEventListener() {},
      createElement: () => ({ set textContent(v) { this.innerHTML = v; } }) },
    setTimeout: f => { timers.set(++id, f); return id; }, clearTimeout: t => timers.delete(t),
    fetch: async () => ({ json: async () => ({ results }) }) });
  const run = async () => { for (const [k, f] of [...timers]) { timers.delete(k); f(); } await new Promise(r => setImmediate(r)); };
  return { on, sent, run, opened: () => opened, type: async q => { input.value = q; on.input(); await run(); } };
}

test('menu search reports the finished term once, including no results', async () => {
  const s = navSearch([]);
  await s.type('la'); await s.type('La Poza'); await s.run(); s.on.blur();
  assert.deepEqual(s.sent, [['nav_search', 'la poza', 0]]);
});

test('menu search reports before opening a result and skips personal data', async () => {
  const s = navSearch([{ u: '/beach/a', n: 'A', m: 'M' }]);
  await s.type('jobos'); s.on.keydown({ key: 'Enter', preventDefault() {} });
  assert.deepEqual(s.sent, [['nav_search', 'jobos', 1]]);
  assert.equal(s.opened(), 1);
  await s.type('me@example.com'); s.on.blur(); await s.type('7875551234'); s.on.blur();
  assert.equal(s.sent.length, 1);
});

test('an outside link on the planner or compare page counts its site, and stops before other listeners', () => {
  const visit = (href, chain) => {
    const app = boot([], new Map(), true, '/compare'), target = element([{ href }, ...chain]);
    let stopped = false;
    const event = { type: 'click', button: 0, target, stopImmediatePropagation() { stopped = true; } };
    for (const handler of app.handlers.click) if (!stopped) handler(event);
    return { stopped, sent: app.captured.map(e => [e[1], e[2].domain, e[2].url]) };
  };
  const place = 'https://www.google.com/maps/place/Flamenco+Beach', mine = [{ class: 'bday' }];
  assert.deepEqual(visit(place, mine), { stopped: true, sent: [['outbound_click', 'www.google.com', undefined]] });
  assert.deepEqual(visit('https://www.google.com/maps/dir/?api=1&destination=Flamenco', mine), { stopped: true, sent: [] });
  assert.deepEqual(visit('/beach/flamenco-beach', mine), { stopped: false, sent: [] });
  assert.deepEqual(visit(place, []), { stopped: false, sent: [['outbound_click', 'www.google.com', 'www.google.com/maps/place/Flamenco+Beach']] });
});

// The set-up in components/header.php, run as the page would with $privateAnalyticsTitle filled in.
function pageAnalytics(title) {
  const header = fs.readFileSync(require('node:path').join(__dirname, '../components/header.php'), 'utf8');
  const block = header.match(/window\.BF_PRIVATE_TITLE = <\?=.*?\?>;([\s\S]*?)<\/script>/);
  assert.ok(block && !block[1].includes('<?'), 'the set-up block has no other server value');
  const window = { BF_PRIVATE_TITLE: title };
  let options;
  // Same realm, so the plain-object check sees the test's objects as the page would its own.
  new Function('window', 'posthog', block[1])(window, { init: (key, value) => { options = value; } });
  const send = (event, properties, more) => options.before_send({ event, properties, ...more });
  return { window, options, send };
}

test('planner and compare never record a session and send only the page and counts', () => {
  const page = pageAnalytics('Compare Beaches'), site = 'https://www.example.test';
  assert.equal(page.options.disable_session_recording, true);
  assert.equal(page.options.advanced_disable_flags, true, 'that request does not pass before_send');
  assert.equal(page.options.mask_personal_data_properties, true);
  for (const name of ['beach', 'beaches', 'from', 'date', 'backup']) assert.ok(page.options.custom_personal_data_properties.includes(name), name);
  for (const name of ['$snapshot', '$autocapture', '$rageclick', '$dead_click']) assert.equal(page.send(name, {}), null, name);

  const event = page.send('$pageview', {
    title: 'Flamenco vs Crash Boat', $current_url: site + '/compare?beaches=11,22&from=fajardo&utm_source=mail', $pathname: '/compare',
    $referrer: site + '/beach/flamenco-beach', $session_entry_url: site + '/es/playa/flamenco-beach?date=2027-01-02',
    $session_entry_referrer: 'https://search.example/find?q=flamenco', beach_slug: 'flamenco-beach', page_type: 'compare', beach_count: 2,
    $web_vitals_LCP_event: { value: 900, attribution: { url: '/images/beaches/flamenco-beach.webp' } }
  }, { $set_once: { $initial_current_url: site + '/beach-day?beach=flamenco-beach&arrive=11:00', $initial_referrer: site + '/beach/flamenco-beach' } });
  assert.deepEqual(event.properties, {
    title: 'Compare Beaches', $current_url: site + '/compare?beaches=&from=&utm_source=mail', $pathname: '/compare',
    $referrer: site + '/', $session_entry_url: site + '/es/playa/?date=', $session_entry_referrer: 'https://search.example/',
    page_type: 'compare', beach_count: 2, $web_vitals_LCP_event: { value: 900 }
  });
  assert.deepEqual(event.$set_once, { $initial_current_url: site + '/beach-day?beach=&arrive=', $initial_referrer: site + '/' });
});

test('other pages keep their analytics, without a plan carried in an address', () => {
  const page = pageAnalytics(null), site = 'https://www.example.test';
  assert.equal(page.options.disable_session_recording, false);
  assert.equal(page.options.advanced_disable_flags, false);
  assert.equal(page.options.mask_personal_data_properties, false, 'campaign click ids stay');
  assert.equal(page.options.autocapture, true);
  assert.ok(page.send('$snapshot', {}));
  const sent = page.send('$$heatmap', {
    title: 'Flamenco Beach', beach_slug: 'flamenco-beach', $referrer: site + '/beach/flamenco-beach',
    $current_url: site + '/login?redirect=%2Fcompare%3Fbeaches%3D11%252C22%26from%3Dfajardo&step=2',
    $heatmap_data: { [site + '/?base=ponce']: [1], [site + '/?base=rincon']: [2] }
  }).properties;
  assert.deepEqual(sent, {
    title: 'Flamenco Beach', beach_slug: 'flamenco-beach', $referrer: site + '/beach/flamenco-beach',
    $current_url: site + '/login?redirect=%2Fcompare%3Fbeaches%3D%26from%3D&step=2',
    $heatmap_data: { [site + '/?base=']: [1, 2] }
  });
});
