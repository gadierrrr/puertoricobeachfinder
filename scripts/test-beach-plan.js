/* Beach-day plan and shortlist rules that run in the browser.
   Run with: node --test scripts/test-beach-plan.js */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const P = require('../public/assets/js/beach-plan-core.js');
const shelf = require('../public/assets/js/beach-shelf.js');

const DRIVE = { kind: 'drive', min: 40, max: 65 };
const CROSSING = { kind: 'crossing', min: null, max: null };

function browser({ blocked = false, seed = {} } = {}) {
  const data = { ...seed }, listeners = {}, events = [];
  const refuse = () => { throw new Error('SecurityError'); };
  return {
    data, events, listeners,
    get localStorage() {
      if (blocked) refuse();
      return { getItem: (k) => (k in data ? data[k] : null), setItem: (k, v) => { data[k] = String(v); }, removeItem: (k) => { delete data[k]; } };
    },
    document: {
      addEventListener: (t, f) => { (listeners[t] ||= []).push(f); },
      dispatchEvent: (e) => { events.push(e.detail.key); (listeners[e.type] || []).forEach((f) => f(e)); }
    },
    addEventListener: (t, f) => { (listeners[t] ||= []).push(f); },
    CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } }
  };
}

test('a drive fills the day from the long end of the range; the visitor can overrule any time', () => {
  assert.deepEqual(P.times({}, DRIVE, ''), { leave: '08:55', cross: '', arrive: '10:00', pack: '14:00', back: '', home: '15:05' });
  assert.equal(P.times({ arrive: '12:00' }, DRIVE, '').leave, '10:55');
  assert.equal(P.times({ leave: '07:00' }, DRIVE, '').arrive, '08:05');
  assert.equal(P.times({ arrive: '15:00' }, DRIVE, '17:58').pack, '17:28', 'packing up stays before sunset');
  assert.equal(P.times({ pack: '20:00' }, DRIVE, '17:58').pack, '20:00', 'unless the visitor says otherwise');
  assert.equal(P.times({ arrive: '19:00' }, DRIVE, '17:58').pack, '23:00');
});

test('no time is invented for a crossing or without a starting town', () => {
  assert.deepEqual(P.times({}, CROSSING, '17:58'), { leave: '', cross: '', arrive: '', pack: '', back: '', home: '' });
  assert.deepEqual(P.times({ cross: '09:00', arrive: '11:00' }, CROSSING, ''), { leave: '', cross: '09:00', arrive: '11:00', pack: '15:00', back: '', home: '' });
  const unknown = P.times({}, null, '');
  assert.equal(unknown.leave + unknown.home, '');
  assert.equal(unknown.arrive, '10:00');
});

test('times that run backwards are noticed', () => {
  assert.ok(P.inOrder(P.times({}, DRIVE, ''), false));
  assert.ok(!P.inOrder(P.times({ pack: '09:00' }, DRIVE, ''), false));
  assert.ok(!P.inOrder({ cross: '12:00', arrive: '11:00' }, true));
  assert.ok(P.inOrder({ cross: '12:00', arrive: '11:00' }, false), 'a hidden crossing step does not count');
});

test('amounts are added in cents and nonsense is not counted', () => {
  assert.equal(P.cents('12.50'), 1250);
  assert.equal(P.cents('$1,200'), 120000);
  assert.equal(P.cents('12,50'), 1250);
  ['', 'free', '-4', '1.234', '1e9', '12.5.0'].forEach((v) => assert.equal(P.cents(v), null, v));
  assert.equal(P.money(P.total([{ amount: '0.10' }, { amount: '0.20' }, { amount: 'x' }])), '$0.30');
});

test('search ignores accents, matches towns and other names, and puts name matches first', () => {
  const index = [
    { id: '1', name: 'Playa Escondida', town: 'Rincón', aka: '' },
    { id: '2', name: 'Domes', town: 'Rincón', aka: 'Playa María' },
    { id: '3', name: 'Rincon Beach', town: 'Añasco', aka: '' }
  ];
  const ids = (q) => P.search(index, q).items.map((b) => b.id);
  assert.deepEqual(ids('rincon'), ['3', '1', '2']);
  assert.deepEqual(ids('RINCÓN escond'), ['1']);
  assert.deepEqual(ids('maria'), ['2']);
  assert.deepEqual(ids('anasco'), ['3']);
  assert.deepEqual(ids('zzz'), []);
  assert.equal(P.search(index, '', 2).total, 3);
  assert.equal(P.search(index, '', 2).items.length, 2);
});

const PLAN = Object.assign(P.blank('flamenco-beach'), {
  name: 'Flamenco Beach', date: '2027-01-02', from: 'fajardo', backup: 'tamarindo', times: { cross: '09:00', arrive: '11:00' },
  costs: [{ label: 'Ferry', amount: '9' }], notes: 'Meet Ana at 12 Calle Luna', packed: ['water'], extras: ['Speaker']
});
const FACTS = {
  name: 'Flamenco Beach', town: 'Culebra', dateText: 'Saturday, January 2, 2027', sunset: '17:58', crossing: 'island',
  travel: { fajardo: { base: 'Fajardo', text: 'Cross the water.', ...CROSSING }, culebra: { base: 'Culebra', text: 'Short drive.', ...DRIVE } },
  arrival: ['Access: <b>Road</b>'], backups: [{ slug: 'tamarindo', name: 'Tamarindo', town: 'Culebra', reason: 'Close by.' }],
  packing: [{ key: 'water', label: 'Water', crossing: false }, { key: 'dry', label: 'Dry bag', crossing: true }],
  fees: [], feeUnknown: 'Fees: not confirmed.', conditions: ['No forecast yet.']
};
const S = {
  date: 'Date', from: 'From', arrival: 'Getting there', timeline: 'Your day', approximate: 'Approximate.', backup: 'Backup', packing: 'Bring',
  conditions: 'Weather', costs: 'Costs', cost: 'Cost', notes: 'Notes', total: 'Total', unconfirmed: 'Not confirmed',
  time_leave: 'Leave', time_cross: 'Crossing', time_arrive: 'Arrive', time_pack: 'Pack up', time_back: 'Return crossing', time_home: 'Home'
};

test('a shared link carries only the beach, town, date, backup and times', () => {
  const query = new URLSearchParams(P.shareQuery(PLAN));
  assert.deepEqual([...query.keys()].sort(), ['arrive', 'backup', 'beach', 'cross', 'date', 'from']);
  assert.ok(!/Ana|Luna|Ferry|Speaker|9$/.test(P.shareQuery(PLAN)));
  assert.equal(P.shareQuery(Object.assign({}, PLAN, { backup: 'none' })).includes('backup'), false);
});

test('opening a link never counts as the same plan when it would change something', () => {
  const link = (over) => Object.assign(P.blank('flamenco-beach'), over);
  assert.equal(P.conflicts(null, link({})), false);
  assert.equal(P.conflicts(PLAN, link({})), false);
  assert.equal(P.conflicts(PLAN, link({ date: '2027-01-02', from: 'fajardo' })), false);
  assert.equal(P.conflicts(PLAN, link({ date: '2027-01-03' })), true);
  assert.equal(P.conflicts(PLAN, link({ times: { arrive: '12:00' } })), true);
  assert.equal(P.conflicts(PLAN, P.blank('other-beach')), true);
});

test('take-away copies hold private parts only when asked, and escape everything', () => {
  const mine = P.plainText(P.sections(PLAN, FACTS, S, true), 'End');
  assert.match(mine, /9:00 AM {2}Crossing/);
  assert.match(mine, /Ferry: \$9\.00/);
  assert.match(mine, /Calle Luna/);
  assert.match(mine, /Fees: not confirmed\./);
  const open = P.plainText(P.sections(PLAN, FACTS, S, false), 'End');
  assert.ok(!/Ferry|Luna|Total/.test(open));
  const html = P.documentHtml(P.sections(PLAN, FACTS, S, true), 'A "day" <x>', 'en', '');
  assert.ok(html.includes('&lt;b&gt;Road&lt;/b&gt;') && !html.includes('<b>Road') && !html.includes('<x>'));
  assert.ok(!/<script|src=|href=/.test(html), 'the file needs no connection');
});

test('copied text never holds costs or notes', () => {
  const text = P.shareText(PLAN, FACTS, S, 'A day at Flamenco Beach', 'End');
  assert.ok(text.startsWith('A day at Flamenco Beach\n\n') && text.endsWith('\n\nEnd'));
  assert.match(text, /9:00 AM {2}Crossing/);
  assert.ok(!/Ferry|\$|Total|COSTS|NOTES|Ana|Luna/.test(text), text);
});

// answers: what the server replies to each switch, in order.
function remover(...answers) {
  const calls = [];
  const remove = P.saveRemover((id) => {
    calls.push(id);
    const { ok = true, status = 200, body, lost } = answers.shift();
    return lost ? Promise.reject(new Error('offline')) : Promise.resolve({ ok, status, json: async () => { if (body === undefined) throw new SyntaxError('not JSON'); return body; } });
  });
  return { calls, remove };
}
const REMOVED = { body: { success: true, is_favorite: false } }, SAVED = { body: { success: true, is_favorite: true } };

test('an account save counts as removed only when the server says it is not saved', async () => {
  for (const [answers, calls] of [[[REMOVED], 1], [[SAVED, REMOVED], 2]]) {
    const run = remover(...answers);
    await run.remove('7');
    assert.equal(run.calls.length, calls);
  }
  const failed = { ok: false, status: 500, body: REMOVED.body };
  const unconfirmed = [
    [failed], [{ lost: true }], [{}], [{ body: { success: false } }], [{ body: { success: true } }], [{ body: null }],
    [SAVED, failed], [SAVED, { lost: true }], [SAVED, {}], [SAVED, { body: { success: false } }], [SAVED, SAVED]
  ];
  for (const answers of unconfirmed) {
    const run = remover(...answers), sent = answers.length;
    await assert.rejects(run.remove('7'), JSON.stringify(answers));
    assert.equal(run.calls.length, sent);
  }
});

test('a double click sends one removal, and a failed one can be tried again', async () => {
  const run = remover({ lost: true }, REMOVED, REMOVED);
  const first = run.remove('7');
  assert.equal(run.remove('7'), null);
  const other = run.remove('8');
  await assert.rejects(first);
  await other;
  assert.deepEqual(run.calls, ['7', '8']);
  await run.remove('7');
  assert.deepEqual(run.calls, ['7', '8', '7']);
});

test('starting on the same island removes the crossing', () => {
  const local = Object.assign({}, PLAN, { from: 'culebra', times: {} });
  const text = P.plainText(P.sections(local, FACTS, S, true));
  assert.equal(P.crosses(local, FACTS), false);
  assert.ok(!/Crossing|Dry bag/.test(text));
  assert.match(text, /Leave/);
});

test('a stored plan is reduced to known fields', () => {
  const plan = P.clean({ beach: 'x-beach', date: 'soon', from: '<b>', times: { arrive: '25:00', pack: '14:00' }, costs: [{ label: 'a'.repeat(200), amount: 5 }, null], packed: 'no', notes: 7, extra: 1 });
  assert.deepEqual(plan, { beach: 'x-beach', name: '', date: '', from: '', backup: '', times: { pack: '14:00' }, costs: [{ label: 'a'.repeat(60), amount: '5' }], packed: [], extras: [], notes: '7' });
  [null, {}, { beach: '../x' }, { beach: 'A B' }, 'x'].forEach((raw) => assert.equal(P.clean(raw), null));
});

test('the shelf keeps its keys, shapes, limit and event', () => {
  const page = browser({ seed: { bf_anon_favs: '["7"]' } }), s = shelf.create(page);
  const heard = [];
  s.on((d) => heard.push(d.key));
  assert.deepEqual(s.saves.list(), ['7']);
  assert.equal(s.saves.toggle(8), true);
  assert.equal(s.saves.toggle('7'), false);
  assert.equal(page.data.bf_anon_favs, '["8"]');
  assert.deepEqual(['a', 'b', 'c', 'd', 'a'].map((id) => s.compare.toggle({ id, name: id })), ['added', 'added', 'added', 'full', 'removed']);
  assert.deepEqual(JSON.parse(page.data['beach-compare'])[0], { id: 'b', name: 'b', image: '' });
  const before = heard.length;
  s.compare.replace([{ id: 'b' }, { id: 'c' }]);
  assert.equal(heard.length, before, 'an unchanged selection is silent');
  s.compare.replace([{ id: 1 }, { id: 2 }, { id: 3 }, { id: 4 }]);
  assert.deepEqual(s.compare.list().map((b) => b.id), ['1', '2', '3']);
  s.compare.clear();
  assert.equal(page.data['beach-compare'], '[]');
  assert.deepEqual([...new Set(heard)], ['saves', 'compare']);
});

test('with storage blocked the shelf still works for the open page', () => {
  const s = shelf.create(browser({ blocked: true }));
  assert.equal(s.saves.toggle('1'), true);
  assert.equal(s.compare.toggle({ id: '1', name: 'One' }), 'added');
  assert.deepEqual(s.saves.list(), ['1']);
  assert.ok(s.compare.has('1'));
  s.saves.remove('1');
  assert.deepEqual(s.saves.list(), []);
});

test('damaged storage reads as empty', () => {
  const s = shelf.create(browser({ seed: { bf_anon_favs: '{oops', 'beach-compare': '{"a":1}' } }));
  assert.deepEqual([s.saves.list(), s.compare.list()], [[], []]);
});
