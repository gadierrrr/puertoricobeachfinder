<?php
declare(strict_types=1);

// Invoked only inside the isolated checkout made by test_php.py. Never load
// the website's environment or resolve a database path from configuration.
if (PHP_SAPI !== 'cli' || !is_file(__DIR__ . '/../../.apex-sqlite-fixture')) {
    exit(1);
}
define('APP_ROOT', dirname(__DIR__, 2));
define('PUBLIC_ROOT', APP_ROOT . '/public');
require_once APP_ROOT . '/inc/env.php';
require_once APP_ROOT . '/inc/helpers.php';

function checkApexLink(array $beach, string $release, bool $expected): void
{
    foreach (['en' => 'Explore in 3D', 'es' => 'Explorar en 3D'] as $lang => $label) {
        foreach (['btn-primary mt-3', 'btn'] as $index => $class) {
            $redesignLayout = (bool) $index;
            ob_start();
            include APP_ROOT . '/components/beach/apex-link.php';
            $html = trim((string) ob_get_clean());
            $url = '/3d/' . $release . '/index.html?beach=' . $beach['slug'] . '&amp;lang=' . $lang;
            $want = $expected ? '<a class="' . $class . '" href="' . $url . '">' . $label . '</a>' : '';
            if ($html !== $want) {
                throw new RuntimeException("Incorrect $lang link, layout $index, {$beach['slug']}: $html");
            }
        }
    }
}

$release = $argv[1];
$_ENV['BEACH_3D_ENABLED'] = '1';
$_ENV['BEACH_3D_ROLLOUT'] = 'all';
$_ENV['BEACH_3D_RELEASE'] = $release;
$db = new SQLite3(APP_ROOT . '/fixture.sqlite', SQLITE3_OPEN_READONLY);
$beaches = $db->query('SELECT * FROM beaches ORDER BY slug');
$approved = 0;
$excluded = 0;
while ($r = $beaches->fetchArray(SQLITE3_ASSOC)) {
    if (isset($argv[2])) {
        if ($r['slug'] === $argv[2] && $r['approved']) {
            checkApexLink($r, $release, false);
            $db->close();
            exit(0);
        }
        continue;
    }
    $show = (bool) $r['approved'];
    if ($show) {
        $first ??= $r;
        ++$approved;
    } else {
        ++$excluded;
    }
    checkApexLink($r, $release, $show);
    checkApexLink(['lng' => $r['lng'] + .00001] + $r, $release, false);
}
$db->close();
if (!$approved || !$excluded) {
    throw new RuntimeException('Need both approved and excluded beach rows');
}
foreach (['0', '', 'yes'] as $disabled) {
    $_ENV['BEACH_3D_ENABLED'] = $disabled;
    checkApexLink($first, $release, false);
}
$_ENV['BEACH_3D_ENABLED'] = '1';
foreach (['', '../'.$release, 'missing-version'] as $missing) {
    $_ENV['BEACH_3D_RELEASE'] = $missing;
    checkApexLink($first, $release, false);
}
$_ENV['BEACH_3D_RELEASE'] = $release;
checkApexLink(['publish_status'=>'draft'] + $first, $release, false);
checkApexLink(['lat'=>null] + $first, $release, false);
// An alias and a held record remain hidden even at an approved coordinate
// with a complete, but unlisted, scene present in the fixture.
foreach (['fixture-alias', 'fixture-held'] as $slug) {
    checkApexLink(['slug'=>$slug] + $first, $release, false);
}
echo json_encode(compact('approved', 'excluded'), JSON_THROW_ON_ERROR) . PHP_EOL;
