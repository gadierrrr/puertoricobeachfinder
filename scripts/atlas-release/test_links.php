<?php
declare(strict_types=1);

// Invoked only inside the isolated checkout made by test_php.py. Never load
// the website's environment or resolve a database path from configuration.
if (PHP_SAPI !== 'cli' || !is_file(__DIR__ . '/../../.apex-sqlite-fixture')) {
    exit(1);
}
define('APP_ROOT', dirname(__DIR__, 2));
define('PUBLIC_ROOT', APP_ROOT . '/public');
require_once APP_ROOT . '/scripts/test-beach-3d.php';

$release = $argv[1];
$_ENV['BEACH_3D_ENABLED'] = '1';
$_ENV['BEACH_3D_ROLLOUT'] = 'all';
$_ENV['BEACH_3D_RELEASE'] = $release;
$db = new SQLite3(APP_ROOT . '/fixture.sqlite', SQLITE3_OPEN_READONLY);
$baseline = ($argv[2] ?? '') === '--baseline';
// A deliberately broken install can include a missing manifest. Only the
// negative probe runs in that case, without reading the broken file here.
if (isset($argv[2]) && !$baseline) {
    $probe = $db->prepare('SELECT * FROM beaches WHERE slug=:slug AND approved=1');
    $probe->bindValue(':slug', $argv[2], SQLITE3_TEXT);
    $row = $probe->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$row) {
        throw new RuntimeException('Missing eligible fixture for the negative check');
    }
    checkApexLink($row, $release, []);
    exit(0);
}
$manifest = json_decode(file_get_contents(APP_ROOT . '/config/3d/' . $release . '.json'), true, 8, JSON_THROW_ON_ERROR);
$scenes = array_keys($manifest);
$beaches = $db->query('SELECT * FROM beaches ORDER BY slug');
$approved = 0;
$excluded = 0;
while ($r = $beaches->fetchArray(SQLITE3_ASSOC)) {
    $show = (bool) $r[$baseline ? 'eligible_before' : 'approved'];
    if ($show) {
        $first ??= $r;
        ++$approved;
    } else {
        ++$excluded;
    }
    checkApexLink($r, $release, $show ? $scenes : []);
    checkApexLink(['lng' => $r['lng'] + .00001] + $r, $release, []);
    if ($show) {
        checkApexLink(['municipality' => 'Wrong town'] + $r, $release, []);
    }
    // Even an older database carrying the surf-only coordinates cannot
    // advertise this scene as a guide entry. It remains browsable in 3D.
    if ($r['slug'] === 'dogmans-beach' && isset($manifest[$r['slug']])) {
        checkApexLink($manifest[$r['slug']] + $r, $release, []);
    }
}
$db->close();
if (!$approved || !$excluded) {
    throw new RuntimeException('Need both approved and excluded beach rows');
}
foreach (['0', '', 'yes'] as $disabled) {
    $_ENV['BEACH_3D_ENABLED'] = $disabled;
    checkApexLink($first, $release, []);
}
$_ENV['BEACH_3D_ENABLED'] = '1';
foreach (['', '../'.$release, 'missing-version'] as $missing) {
    $_ENV['BEACH_3D_RELEASE'] = $missing;
    checkApexLink($first, $release, []);
}
$_ENV['BEACH_3D_RELEASE'] = $release;
checkApexLink(['publish_status'=>'draft'] + $first, $release, []);
checkApexLink(['location_type'=>'park'] + $first, $release, []);
checkApexLink(['lat'=>null] + $first, $release, []);
// An alias and a held record remain hidden even at an approved coordinate
// with a complete, but unlisted, scene present in the fixture.
foreach (['fixture-alias', 'fixture-held'] as $slug) {
    checkApexLink(['slug'=>$slug] + $first, $release, []);
}
echo json_encode(compact('approved', 'excluded') + ['switchable' => count($scenes)], JSON_THROW_ON_ERROR) . PHP_EOL;
