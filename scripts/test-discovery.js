'use strict';
/** Browser-side discovery rules: URL state, search, picks and map grouping.
    scripts/test-discovery.php checks that PHP produces the same output. */
const test = require('node:test');
const assert = require('node:assert/strict');
const D = require('../public/assets/js/discovery-core.js');

const cfg = {
  i18n: { tag: { surfing: 'Surfing', scenic: 'Scenic', 'family-friendly': 'Family' } },
  travel: { bases: { 'san-juan': { name: 'San Juan', lat: 18.4655, lng: -66.1057 }, culebra: { name: 'Culebra', lat: 18.3030, lng: -65.3010, island: 'culebra' } } }
};
const beach = (id, over) => Object.assign({
  id, n: id, slug: id, m: 'San Juan', rg: 'metro', sc: 70, rt: 4.5, rc: 500, s: [70, 70, 70, 70, 70], t: [], f: 'pr', ac: 'road', lat: 18.46, lng: -66.1
}, over);

test('state survives a round trip through the URL', () => {
  const state = {
    q: "Peñón & l'ola", tags: ['surfing', 'scenic'], region: 'metro', municipality: 'San Juan', base: 'san-juan',
    max: 60, need: ['parking', 'lifeguard'], sort: 'closest', n: 33, view: 'map'
  };
  assert.deepEqual(D.parse('?' + D.query(state), cfg), state);
  assert.equal(D.query(D.defaults()), '');
  assert.deepEqual(D.parse('', cfg), D.defaults());
});

test('unknown values are ignored and dependent filters need a base', () => {
  assert.deepEqual(D.parse('?tags=nope&region=moon&base=mars&max=60&sort=closest&n=2&view=x&need=pool', cfg), D.defaults());
  const removed = D.without(D.parse('?base=san-juan&max=60&sort=closest&tags=surfing', cfg), 'base', 'san-juan');
  assert.equal(D.query(removed), 'tags=surfing');
});

test('other parameters are kept, a "near" parameter never is', () => {
  const st = D.copy(D.defaults(), { region: 'west' });
  assert.equal(D.search(st, '?utm_source=mail&near=18.4,-66.1&tags[]=surfing&has_lifeguard=1&design=classic'), '?region=west&utm_source=mail&design=classic');
});

test('search ignores accents and matches other names', () => {
  const rows = [beach('a', { n: 'Balneario El Escambrón' }), beach('b', { n: 'Condado', al: 'poza ficticia' })];
  const find = (q) => D.results(rows, D.copy(D.defaults(), { q }), cfg).map((b) => b.id);
  assert.deepEqual(find('escambron'), ['a']);
  assert.deepEqual(find('ESCAMBRÓN san juan'), ['a']);
  assert.deepEqual(find('Poza Ficticia'), ['b']);
  assert.equal(rows[0].n, 'Balneario El Escambrón');
});

test('picks are distinct, reachable and omitted when unsupported', () => {
  const rows = [
    beach('fit', { sc: 90, m: 'Luquillo', rg: 'east', lat: 18.383, lng: -65.73 }),
    beach('close', { sc: 80 }),
    beach('other', { sc: 75, m: 'Dorado', lat: 18.47, lng: -66.27 }),
    beach('ferry', { sc: 99, m: 'Culebra', rg: 'cays', is: 'culebra', lat: 18.33, lng: -65.32 })
  ];
  const st = D.copy(D.defaults(), { base: 'san-juan' });
  const picks = D.picks(rows, st, cfg);
  assert.deepEqual(picks.map((p) => p.slot), ['best', 'closest', 'backup']);
  assert.deepEqual(picks.map((p) => p.id), ['fit', 'close', 'other']);
  assert.deepEqual(D.picks(rows, D.defaults(), cfg), []);
  assert.deepEqual(D.picks([], st, cfg), []);
  const only = D.picks([rows[1]], st, cfg);
  assert.deepEqual(only.map((p) => p.slot), ['both']);
});

test('map groups never overlap and never lose a beach', () => {
  const points = [];
  for (let i = 0; i < 430; i++) points.push({ id: String(i), x: (i * 97) % 340, y: 200 + (i * 31) % 60 });
  const groups = D.cluster(points, 46);
  assert.equal(groups.flatMap((g) => g.ids).sort().join(), points.map((p) => p.id).sort().join());
  groups.forEach((a, i) => groups.slice(i + 1).forEach((b) => {
    assert.ok(Math.abs(a.x - b.x) >= 46 || Math.abs(a.y - b.y) >= 46, 'two targets overlap');
  }));
  assert.equal(D.cluster([{ id: 'a', x: 0, y: 0 }, { id: 'b', x: 200, y: 0 }], 46).length, 2);
});

test('a fitted view holds every point at the canvas shape', () => {
  const box = D.fit([{ x: 100, y: 50 }, { x: 140, y: 58 }], 0.9, 20);
  assert.ok(box.x < 100 && box.x + box.w > 140 && box.y < 50 && box.y + box.h > 58);
  assert.ok(Math.abs(box.w / box.h - 0.9) < 1e-9);
  assert.equal(D.fit([{ x: 5, y: 5 }], 1, 20).w, 20);
});
