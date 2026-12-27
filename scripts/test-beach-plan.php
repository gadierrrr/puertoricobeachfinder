<?php
/**
 * What the planner and compare pages may claim about a beach. Uses its own small
 * database, so no fixture or production record is needed.
 */
declare(strict_types=1);

$testDb = tempnam(sys_get_temp_dir(), 'beach-plan-');
register_shutdown_function(static function () use ($testDb): void {
    foreach (['', '-wal', '-shm'] as $suffix) { @unlink($testDb . $suffix); }
});
putenv("DB_PATH={$testDb}");
$_ENV['DB_PATH'] = $_SERVER['DB_PATH'] = $testDb;
require_once dirname(__DIR__) . '/bootstrap.php';
$_ENV['DB_PATH'] = $_SERVER['DB_PATH'] = $testDb;
putenv("DB_PATH={$testDb}");
require_once APP_ROOT . '/inc/beach_compare.php';

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
};
$opened = queryOne('PRAGMA database_list')['file'] ?? '';
$check(realpath($opened) === realpath($testDb), "refusing to write to {$opened}");

$db = getDb();
$db->exec("CREATE TABLE beaches (id TEXT PRIMARY KEY, slug TEXT, name TEXT, municipality TEXT, lat REAL, lng REAL, cover_image TEXT,
    access_label TEXT, parking_details TEXT, parking_details_es TEXT, place_id TEXT, google_rating REAL, google_review_count INTEGER,
    has_lifeguard INTEGER, publish_status TEXT DEFAULT 'published')");
$db->exec('CREATE TABLE beach_tags (beach_id TEXT, tag TEXT)');
$db->exec('CREATE TABLE beach_amenities (beach_id TEXT, amenity TEXT)');
$db->exec('CREATE TABLE beach_aliases (id INTEGER PRIMARY KEY, beach_id TEXT, alias TEXT)');
$db->exec('CREATE TABLE beach_reviews (beach_id TEXT, rating INTEGER, status TEXT)');
$db->exec('CREATE TABLE weather_cache (location_key TEXT PRIMARY KEY, weather_data TEXT, fetched_at TEXT, expires_at TEXT)');
$rows = [
    ['a', 'playa-uno', 'Playa Uno', 'Fajardo', 18.3600, -65.6300, 'Paid parking lot', 'Parking is $5.00 per car. Arrive early.', 'El estacionamiento cuesta $5.00 por carro. Llega temprano.', 'published'],
    ['b', 'playa-dos', 'Playa Dos', 'Luquillo', 18.3700, -65.6500, 'Road & parking', 'Roadside.', '', 'published'],
    ['c', 'isla-uno', 'Isla Uno', 'Culebra', 18.3280, -65.3153, '15 min hike', '', '', 'published'],
    ['d', 'isla-dos', 'Isla Dos', 'Culebra', 18.3180, -65.3200, 'Road & parking', '', '', 'published'],
    ['e', 'cayo', 'Cayo', 'Fajardo', 18.3650, -65.6250, 'Boat only', '', '', 'published'],
    ['f', 'oculta', 'Oculta', 'Fajardo', 18.3601, -65.6301, '', '', '', 'draft'],
];
foreach ($rows as $row) {
    execute('INSERT INTO beaches (id, slug, name, municipality, lat, lng, access_label, parking_details, parking_details_es, publish_status)
             VALUES (?,?,?,?,?,?,?,?,?,?)', $row);
}
execute("INSERT INTO beach_amenities VALUES ('a','restrooms'),('a','parking'),('b','parking')");
execute("INSERT INTO beach_tags VALUES ('c','snorkeling'),('a','swimming')");
execute("INSERT INTO beach_aliases (beach_id, alias) VALUES ('a','La Primera')");

// Parameters
$today = '2027-01-01';
$clean = beachPlanParams([
    'beach' => 'playa-uno', 'from' => 'ponce', 'date' => '2027-01-02', 'backup' => 'playa-dos', 'arrive' => '10:30', 'home' => '24:00',
    'lat' => '18.4', 'notes' => 'secret', 'pack' => "09:00\n",
], $today);
$check($clean === ['beach' => 'playa-uno', 'from' => 'ponce', 'date' => '2027-01-02', 'backup' => 'playa-dos', 'times' => ['arrive' => '10:30', 'pack' => '09:00']], 'only known, valid parameters survive');
foreach (['2026-12-31', '2027-02-30', '2029-01-01', '01/02/2027', '2027-1-2', ''] as $bad) {
    $check(beachPlanParams(['date' => $bad], $today)['date'] === '', "date {$bad} is dropped");
}
$hostile = beachPlanParams(['beach' => '"><script>', 'from' => '18.4,-66.1', 'backup' => ['x'], 'date' => ['2027-01-02'], 'leave' => ['08:00']], $today);
$check($hostile === ['beach' => '', 'from' => '', 'date' => '', 'backup' => '', 'times' => []], 'hostile values are dropped');
$check(beachPlanParams(['beach' => 'x', 'backup' => 'x'], $today)['backup'] === '', 'a beach is not its own backup');

// Lookup
$check(array_column(beachPlanLoad(['b', 'f', 'zz', 'a', "a' OR 1=1", 'b', ['a']]), 'id') === ['b', 'a'], 'published beaches only, once each, in the order asked');
$check(count(beachPlanLoad(['a', 'b', 'c'], 'id', 2)) === 2, 'the list is bounded');
$check(beachPlanBySlug('oculta') === null && beachPlanBySlug('') === null, 'drafts are not found');
$index = beachPlanIndex();
$check(count($index) === 5 && !in_array('Oculta', array_column($index, 'name'), true), 'the search index has published beaches only');
$check(array_column($index, 'aka', 'id')['a'] === 'La Primera', 'other names are searchable');

// Facts
$one = beachPlanBySlug('playa-uno');
$isla = beachPlanBySlug('isla-uno');
$cayo = beachPlanBySlug('cayo');
$check(beachPlanFees($one, 'en') === ['Parking is $5.00 per car.'], 'a recorded fee is quoted, not interpreted');
$check(beachPlanFees($one, 'es') === ['El estacionamiento cuesta $5.00 por carro.'], 'in Spanish when the record has it');
$check(beachPlanFees(beachPlanBySlug('playa-dos'), 'en') === [], 'no fee is made up');
$check(beachPlanFeeUnknown(['access_label' => 'Paid parking lot']) !== beachPlanFeeUnknown(['access_label' => '']), 'paid parking without a price says so');

$slugs = static fn(array $beach): array => array_column(beachPlanBackups($beach), 'slug');
$check($slugs($one) === ['playa-dos'], 'no backup across the water, by boat or unpublished: ' . json_encode($slugs($one)));
$check($slugs($isla) === ['isla-dos'], 'an island backup is on the same island');
$check($slugs($cayo) === ['playa-uno', 'playa-dos'], 'a boat-only beach gets backups reached by road, nearest first');
$check(str_contains(beachPlanBackups($isla)[0]['reason'], 'Isla Uno'), 'the backup says why');

$pack = static fn(array $beach): array => array_column(beachPlanPacking($beach), 'key');
$check(!in_array('tissue', $pack($one), true) && in_array('shade', $pack($one), true), 'packing follows the records');
$check(array_diff(['snorkel', 'shoes', 'tickets', 'dry', 'float', 'tissue'], $pack($isla)) === [], 'island, walk, snorkel and gaps in the record all count');
$check(!in_array('tickets', $pack($one), true), 'no tickets for a drive');

// Weather
$far = beachPlanForecast($one, '2027-01-04', $today);
$check($far['status'] === 'later' && beachPlanForecast($one, '', $today)['status'] === 'no_date', 'no forecast is claimed outside its range');
$day = ['date' => '2027-01-02', 'weather_code' => 1, 'temp_max' => 83.4, 'temp_min' => 74.6, 'uv_index_max' => 7.2, 'precipitation_probability' => 20];
execute('INSERT INTO weather_cache VALUES (?,?,?,?)', ['18.36_-65.63', json_encode(['daily' => [$day]]), '2027-01-01 14:05:00', '2999-01-01 00:00:00']);
$ready = beachPlanForecast($one, '2027-01-02', $today);
$check($ready['status'] === 'ready' && str_contains(implode(' ', $ready['lines']), '83') && str_contains($ready['updated'], '10:05 AM'), 'the forecast shows when it was fetched, in Puerto Rico time: ' . json_encode($ready));
$check(beachPlanForecast($one, '2027-01-03', $today)['status'] === 'unavailable', 'a day missing from the forecast is not filled in');
$check(beachPlanSunset($one, '2027-01-02') > '17:50' && beachPlanSunset($one, '2027-01-02') < '18:10', 'sunset is Puerto Rico time');

// Compare
$beaches = beachCompareLoad('a,c,f,b,e');
$check(array_column($beaches, 'id') === ['a', 'c'], 'at most three ids are read, drafts are skipped');
$check(beachCompareLoad(['a']) === [] && beachCompareLoad(null) === [], 'a malformed list is empty');
$table = array_column(beachCompareRows($beaches, 'san-juan', 'en'), null, 'key');
$check(array_key_first($table) === 'crossing', 'getting there comes first');
$check($table['restrooms']['cells'][0]['tone'] === 'listed' && $table['restrooms']['cells'][1]['text'] === __('planner.unconfirmed'), 'a missing amenity is not confirmed, never absent');
$check($table['restrooms']['differs'] && !$table['showers']['differs'], 'differences are marked');
$check($table['lifeguard']['cells'][0]['text'] === __('planner.unconfirmed'), 'no lifeguard record is not a "no"');
$check(str_contains($table['travel']['cells'][0]['text'], 'min') && !preg_match('/\d/', $table['travel']['cells'][1]['text']), 'no drive time across the water');
$check(!isset($table['community']), 'an empty rating row is left out');
$check($table['rating']['cells'][0]['text'] === __('planner.cmp_no_rating'), 'no rating is said plainly');

// A reviewed place whose access is unconfirmed (known once beachAccessProfile() reports it)
if (array_key_exists('unconfirmed', beachAccessProfile($one))) {
    execute("INSERT INTO beaches (id, slug, name, municipality, lat, lng, access_label) VALUES ('g','cayo-matias-salinas','Cayo Matías','Fajardo',18.3605,-65.6305,'Road & parking')");
    $check(!in_array('cayo-matias-salinas', $slugs($one), true), 'unconfirmed access is never a backup');
    $facts = beachPlanFacts(beachPlanBySlug('cayo-matias-salinas'), '', 'en');
    $check($facts['accessUnconfirmed'] && in_array(__('planner.access_unconfirmed'), $facts['arrival'], true), 'the plan says access is unconfirmed');
    $row = array_column(beachCompareRows(beachCompareLoad('g,a'), '', 'en'), null, 'key')['access'];
    $check($row['cells'][0]['text'] === __('planner.unconfirmed'), 'and so does compare');
}
$flagOnly = ['has_lifeguard' => 1, 'amenities' => []];
if (beachAmenityStatus($flagOnly, 'lifeguard') !== BEACH_FACT_LISTED) {
    $check(beachCompareAmenityCell($flagOnly, 'lifeguard')['text'] === __('planner.unconfirmed'), 'records that disagree are not confirmed');
    $check(in_array('float', array_column(beachPlanPacking($flagOnly), 'key'), true), 'and do not relax the packing list');
}

// Copy
$en = require APP_ROOT . '/inc/lang/visitor/en/planner.php';
$es = require APP_ROOT . '/inc/lang/visitor/es/planner.php';
$check(array_keys($en) === array_keys($es), 'English and Spanish have the same strings');
foreach ($en as $key => $text) {
    $names = static function (string $s): array { preg_match_all('/:[a-z]+/', $s, $m); sort($m[0]); return $m[0]; };
    $check($names($text) === $names($es[$key]), "placeholders match for {$key}");
}
$used = '';
foreach (array_merge(glob(APP_ROOT . '/components/planner/*.php'), glob(APP_ROOT . '/inc/beach_*.php'), [APP_ROOT . '/public/beach-day.php', APP_ROOT . '/public/compare.php', APP_ROOT . '/components/footer.php', APP_ROOT . '/components/visit-planner.php']) as $file) {
    $used .= file_get_contents($file);
}
preg_match_all("/__\\('planner\\.([a-z_]+)'/", $used, $matches);
foreach (array_unique($matches[1]) as $key) {
    // A trailing underscore means the key is completed at run time.
    $check(isset($en[$key]) || (str_ends_with($key, '_') && array_filter(array_keys($en), static fn(string $k): bool => str_starts_with($k, $key))), "planner.{$key} exists");
}
echo "Beach plan checks passed ({$checks}).\n";
