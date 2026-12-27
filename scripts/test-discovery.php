<?php
/**
 * Homepage and map discovery: PHP (inc/discovery.php) and the browser
 * (public/assets/js/discovery-core.js) must filter, count, sort, suggest and
 * draw the same thing for the whole directory, in both languages.
 * Uses the development database inside a transaction that is rolled back.
 */
declare(strict_types=1);

if (!isset($argv[1])) {
    foreach (['en', 'es'] as $lang) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $lang, $code);
        if ($code !== 0) {
            exit($code);
        }
    }
    exit(0);
}

require_once dirname(__DIR__) . '/bootstrap.php';
$lang = $argv[1] === 'es' ? 'es' : 'en';
$_COOKIE['lang'] = $lang;
require_once APP_ROOT . '/inc/db.php';
require_once APP_ROOT . '/inc/discovery.php';
if (appEnv() !== 'dev') {
    throw new RuntimeException('Use a disposable development database.');
}

$checks = 0;
$same = static function ($expected, $actual, string $what) use (&$checks): void {
    $checks++;
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$what}\n  expected " . json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n  actual   " . json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        exit(1);
    }
};

$db = getDb();
$db->exec('BEGIN');
try {
    // id, name, town, lat, lng, access, rating, reviews, surf, lifeguard, tags, amenities
    $fixtures = [
        ['zz-metro-a', 'Peñón Zárragüa', 'San Juan', 18.4660, -66.1000, 'Street parking', 4.6, 1200, 'calm', 1, ['family-friendly', 'swimming'], ['lifeguard', 'parking', 'restrooms', 'showers', 'food', 'shade-structures']],
        ['zz-conflict', 'Playa Contradicha', 'Dorado', 18.4700, -66.2700, 'Street parking', 4.4, 90, 'calm', 1, ['family-friendly'], ['parking']],
        ['zz-metro-b', 'Playa "L\'Ola" & <Sol>', 'San Juan', 18.4661, -66.1001, 'Short walk', 4.1, 12, '', null, ['family-friendly'], ['parking']],
        ['zz-boat', 'Cayo Zeta', 'Fajardo', 18.3900, -65.5700, 'Boat only', 4.9, 700, 'calm', null, ['family-friendly', 'snorkeling'], []],
        ['zz-island', 'Bahía Zeta', 'Culebra', 18.3300, -65.3200, '15 min hike', 0, 0, 'small', null, ['secluded', 'snorkeling'], ['restrooms']],
        ['zz-nopin', 'Playa Sin Punto', 'Lajas', 0, 0, '', 3.2, 40, 'medium', null, ['surfing'], []],
    ];
    foreach ($fixtures as [$id, $name, $town, $lat, $lng, $access, $rating, $reviews, $surf, $guard, $tags, $amenities]) {
        execute('INSERT INTO beaches(id,slug,name,municipality,lat,lng,cover_image,access_label,google_rating,google_review_count,surf,has_lifeguard,publish_status)
            VALUES(:id,:id,:name,:town,:lat,:lng,"/images/beaches/placeholder-beach.webp",:access,:rating,:reviews,:surf,:guard,"published")', [
            ':id' => $id, ':name' => $name, ':town' => $town, ':lat' => $lat, ':lng' => $lng, ':access' => $access,
            ':rating' => $rating ?: null, ':reviews' => $reviews, ':surf' => $surf ?: null, ':guard' => $guard,
        ]) || throw new RuntimeException('Fixture insert failed');
        foreach ($tags as $tag) {
            execute('INSERT INTO beach_tags(beach_id,tag) VALUES(:id,:tag)', [':id' => $id, ':tag' => $tag]);
        }
        foreach ($amenities as $amenity) {
            execute('INSERT INTO beach_amenities(beach_id,amenity) VALUES(:id,:amenity)', [':id' => $id, ':amenity' => $amenity]);
        }
    }
    execute('INSERT INTO beach_aliases(beach_id,alias) VALUES("zz-metro-a","La Poza Ficticia")');

    $rows = discoveryRows();
    $byId = array_column($rows, null, 'id');
    $ctx = discoveryContext($lang, ['zz-metro-b']);
    $ids = static fn(string $query): array => array_column(discoveryResults($rows, discoveryState(discoveryParams($query))), 'id');

    // ---- behaviour, on beaches this test owns
    foreach (['penon zarragua', 'PEÑÓN zárragüa', 'zarragua san juan', 'poza ficticia'] as $q) {
        $same(['zz-metro-a'], $ids('q=' . rawurlencode($q)), "accent-insensitive search for '{$q}'");
    }
    $same('Peñón Zárragüa', $byId['zz-metro-a']['n'], 'names keep their accents');
    $metro = $ids('region=metro&tags=family-friendly');
    $same(true, in_array('zz-metro-a', $metro, true) && in_array('zz-metro-b', $metro, true) && !in_array('zz-boat', $metro, true), 'Metro + Family');
    $same($metro, $ids('region=metro&tags%5B%5D=family-friendly&view=map'), 'Metro + Family is the same set on the map');
    foreach (discoveryToday(discoveryResults($rows, discoveryState(discoveryParams('region=metro'))), discoveryState(discoveryParams('region=metro'))) as [, $pick]) {
        $same('metro', $pick['rg'], 'best picks stay inside the chosen region');
    }
    $same(true, in_array('zz-metro-a', $ids('need=lifeguard,shade'), true), 'must-haves match listed records');
    $same(false, in_array('zz-metro-b', $ids('need=lifeguard'), true), 'an unlisted facility never matches');
    // A lifeguard flag without the amenity is whatever beachAmenityStatus() says; only 'listed' counts.
    $conflict = beachAmenityStatus(['has_lifeguard' => 1, 'amenities' => ['parking']], 'lifeguard');
    $same($conflict === BEACH_FACT_LISTED, in_array('zz-conflict', $ids('has_lifeguard=1'), true), 'only listed lifeguards match');
    $same(false, in_array('zz-boat', $ids('base=san-juan&max=120'), true), 'a boat-only beach has no drive time');
    $same(false, in_array('zz-island', $ids('base=san-juan&max=120'), true), 'a crossing has no drive time');
    $same(false, isset($byId['zz-nopin']['ac']), 'missing access is left out, not guessed');
    $same('', discoveryAccessText($byId['zz-nopin'], discoveryDefaults(), $ctx), 'nothing is said about unknown access');
    $same(false, str_contains(discoveryTile($byId['zz-metro-b'], 1, discoveryDefaults(), $ctx), '🌊'), 'unknown water is not called calm');
    $same(true, str_contains(discoveryTile($byId['zz-boat'], 1, discoveryDefaults(), $ctx), h($ctx['i18n']['boat_only'])), 'boat access is on the card');

    // ---- older links keep working and settle on one clean form
    $legacy = [
        'tags%5B%5D=surfing&tags%5B%5D=scenic' => 'tags=surfing,scenic',
        'tags=surfing' => 'tags=surfing',
        'activity=surfing&municipality=rincon' => 'tags=surfing&municipality=Rincon',
        'has_lifeguard=1&amenities%5B%5D=parking' => 'need=parking,lifeguard',
        'near=san-juan' => 'base=san-juan&max=60&sort=closest',
        'collection=best-surfing-beaches&view=map' => 'tags=surfing&view=map',
        'tags=nonsense&region=moon&base=mars&max=60&sort=closest&n=-4&view=x' => '',
        'q=%20Escambr%C3%B3n%20&n=33' => 'q=Escambr%C3%B3n&n=33',
    ];
    foreach ($legacy as $from => $to) {
        $same($to, discoveryQuery(discoveryState(discoveryParams($from))), "?{$from}");
    }

    // ---- PHP and JS agree on everything the page shows
    $cases = [
        '', 'region=metro&tags=family-friendly', 'region=metro&tags=family-friendly&view=map', 'region=cays', 'region=west&sort=rating',
        'tags=surfing,scenic&sort=calm', 'municipality=Culebra', 'q=escambron', 'q=' . rawurlencode("l'ola & <sol>"), 'q=no-such-beach&tags=surfing',
        'sort=crowd', 'sort=rating&n=21', 'base=san-juan', 'base=san-juan&sort=closest', 'base=san-juan&max=30&sort=closest', 'base=rincon&max=60&need=parking',
        'base=culebra&sort=closest', 'base=vieques&max=30', 'base=ponce&need=restrooms,lifeguard,shade', 'need=restrooms,parking,lifeguard,showers,food,shade',
        'base=san-juan&max=30&region=cays', 'base=san-juan&need=restrooms,parking&tags=family-friendly', 'region=metro&base=ponce&max=30&need=food',
        'q=poza&base=san-juan', 'tags=family-friendly&municipality=Lajas&need=lifeguard',
    ];
    $expected = [];
    foreach ($cases as $i => $query) {
        $st = discoveryState(discoveryParams($query));
        $list = discoveryResults($rows, $st);
        $cards = $i === 0 ? $list : array_slice($list, 0, 15);
        $rank = range(1, max(1, count($cards)));
        $expected[] = [
            'query' => discoveryQuery($st),
            'ids' => array_column($list, 'id'),
            'chips' => discoveryChips($st, $ctx),
            'empty' => discoveryEmpty($rows, $st, $ctx),
            'picks' => discoveryPicksHtml($list, $st, $ctx),
            'today' => discoveryTodayHtml($list, $st, $ctx),
            'tiles' => array_map(static fn($b, $n) => discoveryTile($b, $n, $st, $ctx), $cards, array_slice($rank, 0, count($cards))),
            'rows' => array_map(static fn($b, $n) => discoveryMapRow($b, $n, $st, $ctx), $cards, array_slice($rank, 0, count($cards))),
        ];
    }

    $script = <<<'JS'
const D = require(process.argv[1]), input = JSON.parse(require('fs').readFileSync(0, 'utf8')), cfg = input.cfg;
cfg.url = st => cfg.home + D.search(st, '');
process.stdout.write(JSON.stringify(input.cases.map((search, i) => {
  const st = D.parse(search, cfg), list = D.results(input.rows, st, cfg), cards = i ? list.slice(0, 15) : list;
  return {
    query: D.query(st), ids: list.map(b => b.id), chips: D.chips(st, cfg), empty: D.empty(input.rows, st, cfg),
    picks: D.picksHtml(list, st, cfg), today: D.todayHtml(list, st, cfg),
    tiles: cards.map((b, n) => D.tile(b, n + 1, st, cfg)), rows: cards.map((b, n) => D.mapRow(b, n + 1, st, cfg))
  };
})));
JS;
    $files = [['pipe', 'r'], tmpfile(), STDERR];
    $process = proc_open(['node', '-e', $script, PUBLIC_ROOT . '/assets/js/discovery-core.js'], $files, $pipes);
    fwrite($pipes[0], json_encode([
        'rows' => $rows, 'cases' => $cases,
        'cfg' => ['i18n' => $ctx['i18n'], 'travel' => travelClientConfig(), 'prefix' => $ctx['prefix'], 'planner' => $ctx['planner'], 'favs' => $ctx['favs'], 'home' => routeUrl('home', $lang)],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $same(0, proc_close($process), 'node ran');
    rewind($files[1]);
    $actual = json_decode((string) stream_get_contents($files[1]), true);
    foreach ($expected as $i => $case) {
        foreach ($case as $part => $value) {
            $same($value, $actual[$i][$part] ?? null, "{$lang}: {$part} for ?{$cases[$i]}");
        }
    }
    echo "Discovery ({$lang}): {$checks} checks pass; PHP and JS agree for " . count($cases) . ' filter sets over ' . count($rows) . " beaches.\n";
} finally {
    $db->exec('ROLLBACK');
}

/** $_GET for a query string. */
function discoveryParams(string $query): array
{
    parse_str($query, $params);
    return $params;
}
