<?php
declare(strict_types=1);

// Run in CI with php scripts/test-beach-3d.php. Fixtures are isolated from
// the real database, configured release and public asset directories.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../inc/env.php';
require_once __DIR__ . '/../inc/helpers.php';

function renderLink(array $beach, string $lang = 'en', bool $redesignLayout = false): string {
    ob_start();
    include __DIR__ . '/../components/beach/apex-link.php';
    return trim((string) ob_get_clean());
}

// Shared with the staged release tests. A visible entry must work as an
// ordinary localized link before the bridge enhances it into a dialog.
function checkApexLink(array $beach, string $release, array $scenes): void {
    sort($scenes, SORT_STRING);
    foreach (['en' => 'Explore in 3D', 'es' => 'Explorar en 3D'] as $lang => $label) {
        $close = $lang === 'es' ? 'Volver a la guía' : 'Back to guide';
        $href = '/3d/' . $release . '/index.html?beach=' . $beach['slug'] . '&amp;lang=' . $lang;
        foreach (['classic' => false, 'redesign' => true] as $layout => $redesign) {
            $html = renderLink($beach, $lang, $redesign);
            $case = "$layout/$lang/{$beach['slug']}";
            if (!$scenes) {
                if ($html !== '') {
                    throw new RuntimeException("Unexpected 3D entry for $case");
                }
                continue;
            }
            if (substr_count($html, 'data-apex-launch') !== 1
                || !preg_match('~<a\b([^>]*)>(.*?)</a>~s', $html, $link)
                || !str_contains($link[1], 'data-apex-launch')
                || !str_contains($link[1], 'href="' . $href . '"')
                || trim(strip_tags($link[2])) !== $label
                || str_contains($html, '<iframe')) {
                throw new RuntimeException("Missing or incorrect 3D fallback for $case");
            }
            if (substr_count($html, '<dialog') !== 1
                || !preg_match('~<dialog\b([^>]*)>~', $html, $dialog)
                || !str_contains($dialog[1], 'id="apex-explorer"')
                || !str_contains($dialog[1], 'aria-label="' . h($label . ' · ' . $beach['name']) . '"')
                || !str_contains($dialog[1], 'hidden')
                || !str_contains($html, 'class="apex-return"')
                || !str_contains($html, $close)
                || !preg_match('/data-scenes="([^"]+)"/', $dialog[1], $match)) {
                throw new RuntimeException("Missing localized 3D dialog for $case");
            }
            $actual = explode(' ', $match[1]);
            sort($actual, SORT_STRING);
            if ($actual !== $scenes) {
                throw new RuntimeException("Scene switching list differs from the manifest for $case");
            }
        }
    }
}

// The release fixture supplies its own isolated APP_ROOT and real assets.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
define('APP_ROOT', sys_get_temp_dir() . '/beach-3d-' . bin2hex(random_bytes(10)));
define('PUBLIC_ROOT', APP_ROOT . '/public');
$release = 'pr-20261221-0123456789ab';
$root = PUBLIC_ROOT . '/3d/' . $release;
$scene = $root . '/scenes/demo/scene.json';
$manifest = APP_ROOT . '/config/3d/' . $release . '.json';
$pin = ['slug' => 'demo', 'name' => 'Demo & "Bay"', 'municipality' => 'Rincon',
        'publish_status' => 'published', 'lat' => '18.4720012', 'lng' => '-66.0111111'];
$approval = '{"demo":{"lat":18.472001,"lng":-66.011111}}';
$metadata = ['slug' => 'demo', 'name' => $pin['name'], 'municipality' => 'Rincon',
             'lat' => 18.472001, 'lon' => -66.011111, 'mode' => '3d', 'status' => 'approved',
             'packet' => 'abcdef0123456789.bin', 'bytes' => 4];
$card = $metadata + ['poster' => false];
$catalog = $root . '/catalog.json';
$packet = dirname($scene) . '/' . $metadata['packet'];
$files = [
    $manifest => $approval,
    $scene => json_encode($metadata, JSON_THROW_ON_ERROR),
    $catalog => json_encode([$card], JSON_THROW_ON_ERROR),
    $packet => 'data',
    PUBLIC_ROOT . '/assets/css/partials/_apex.css' => 'css',
    PUBLIC_ROOT . '/assets/js/apex-explorer.js' => 'js',
];
foreach (['index.html','app.js','style.css','detail.js','engine.js','ocean.js','sea.js','guides.js',
          'vendor/three.module.min.js','vendor/three.core.min.js','scenes/demo/thumb.webp'] as $path) {
    $files[$root . '/' . $path] = 'fixture';
}
$checks = 0;

function checkLink(bool $condition, string $case): void {
    global $checks;
    if (!$condition) {
        throw new RuntimeException('3D link check failed for ' . $case);
    }
    ++$checks;
}

try {
    foreach ($files as $file => $bytes) {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, $bytes);
    }
    $_ENV['BEACH_3D_RELEASE'] = $release;
    $_ENV['BEACH_3D_ROLLOUT'] = '';
    $_ENV['BEACH_3D_ENABLED'] = '';
    checkLink(renderLink($pin) === '', 'default off');
    $_ENV['BEACH_3D_ENABLED'] = '1';
    checkLink(renderLink($pin) === '', 'pilot requires a cohort and a ten-beach manifest');
    $_ENV['BEACH_3D_ROLLOUT'] = 'typo';
    checkLink(renderLink($pin) === '', 'unknown scope');
    $_ENV['BEACH_3D_ROLLOUT'] = 'all';
    checkApexLink($pin, $release, ['demo']);
    foreach (['../' . $release, 'demo/../' . $release, ''] as $bad) {
        $_ENV['BEACH_3D_RELEASE'] = $bad;
        checkLink(renderLink($pin) === '', 'invalid release');
    }
    $_ENV['BEACH_3D_RELEASE'] = $release;
    foreach ([['slug' => '../demo'], ['publish_status' => 'draft'], ['lat' => 18.472002],
              ['lng' => -66.011112], ['lat' => null], ['lng' => 'bad'], ['location_type' => 'park'],
              ['municipality' => 'Manati'], ['municipality' => null]] as $change) {
        checkLink(renderLink($change + $pin) === '', 'ineligible ' . key($change));
    }
    foreach (['{', '{}', '{"other":{"lat":18.472001,"lng":-66.011111}}', '{"demo":{"lat":18.472001}}'] as $bad) {
        file_put_contents($manifest, $bad);
        checkLink(renderLink($pin) === '', 'invalid or absent approval');
    }
    file_put_contents($manifest, $approval);
    foreach ($files as $file => $bytes) {
        unlink($file);
        clearstatcache();
        checkLink(renderLink($pin) === '', 'missing ' . basename($file));
        file_put_contents($file, $bytes);
        clearstatcache();
    }
    foreach ([$packet => 'bad', $root . '/engine.js' => '', $catalog => '{', $scene => '{}'] as $file => $bad) {
        file_put_contents($file, $bad);
        clearstatcache();
        checkLink(renderLink($pin) === '', 'corrupt ' . basename($file));
        file_put_contents($file, $files[$file]);
        clearstatcache();
    }
    foreach ([['status' => 'held'], ['mode' => '2d'], ['slug' => 'other'], ['packet' => '../invalid.bin'],
              ['lat' => 18.472004], ['lon' => -66.011118], ['municipality' => 'Manati']] as $change) {
        file_put_contents($scene, json_encode($change + $metadata, JSON_THROW_ON_ERROR));
        checkLink(renderLink($pin) === '', 'wrong scene ' . key($change));
    }
    file_put_contents($scene, $files[$scene]);
    foreach ([[$card, $card], [['poster' => true] + $card], [['packet' => '0123456789abcdef.bin'] + $card],
              [['municipality' => 'Manati'] + $card]] as $bad) {
        file_put_contents($catalog, json_encode($bad, JSON_THROW_ON_ERROR));
        checkLink(renderLink($pin) === '', 'bad catalog or missing opening views');
    }
    file_put_contents($catalog, $files[$catalog]);
    checkApexLink($pin, $release, ['demo']);
    $page = file_get_contents(__DIR__ . '/../public/beach.php');
    checkLink(substr_count($page, '/components/beach/apex-link.php') === 1, 'shared entry');
    foreach (['components/beach/hero.php', 'templates/redesign/beach.php'] as $hero) {
        $source = file_get_contents(__DIR__ . '/../' . $hero);
        checkLink(substr_count($source, '$apexEntry') === 1, $hero);
    }
    echo "3D link checks passed ($checks checks plus bilingual dialogs and fallback links)\n";
} finally {
    if (is_dir(APP_ROOT)) {
        $items = new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($items, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir(APP_ROOT);
    }
}
