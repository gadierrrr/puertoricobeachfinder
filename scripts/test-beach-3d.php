<?php
declare(strict_types=1);

// Run in CI with php scripts/test-beach-3d.php. Fixtures are isolated from
// the real database, configured release and public asset directories.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../inc/env.php';
require_once __DIR__ . '/../inc/helpers.php';

define('APP_ROOT', sys_get_temp_dir() . '/beach-3d-' . bin2hex(random_bytes(10)));
define('PUBLIC_ROOT', APP_ROOT . '/public');
$root = PUBLIC_ROOT . '/3d/test-1';
$scene = $root . '/scenes/demo/scene.json';
$manifest = APP_ROOT . '/config/3d/test-1.json';
$pin = ['slug' => 'demo', 'publish_status' => 'published', 'lat' => '18.4720012', 'lng' => '-66.0111111'];
$approval = '{"demo":{"lat":18.472001,"lng":-66.011111}}';
$checks = 0;

function renderLink(array $beach, string $lang = 'en', bool $redesignLayout = false): string {
    ob_start();
    include __DIR__ . '/../components/beach/apex-link.php';
    return trim((string) ob_get_clean());
}
function checkLink(bool $condition, string $case): void {
    global $checks;
    if (!$condition) {
        throw new RuntimeException('3D link check failed for ' . $case);
    }
    ++$checks;
}

try {
    mkdir(dirname($manifest), 0700, true);
    mkdir(dirname($scene), 0700, true);
    file_put_contents($manifest, $approval);
    file_put_contents($root . '/index.html', '<title>3D</title>');
    file_put_contents($scene, '{}');
    $_ENV['BEACH_3D_RELEASE'] = 'test-1';
    $_ENV['BEACH_3D_ENABLED'] = '';
    checkLink(renderLink($pin) === '', 'default off');
    $_ENV['BEACH_3D_ENABLED'] = '1';
    checkLink(renderLink($pin) === '', 'pilot requires a cohort and a ten-beach manifest');
    $_ENV['BEACH_3D_ROLLOUT'] = 'typo';
    checkLink(renderLink($pin) === '', 'unknown scope');
    $_ENV['BEACH_3D_ROLLOUT'] = 'all';
    foreach (['en' => 'Explore in 3D', 'es' => 'Explorar en 3D'] as $lang => $text) {
        foreach (['btn-primary mt-3', 'btn'] as $i => $class) {
            $link = renderLink($pin, $lang, (bool) $i);
            $url = '/3d/test-1/index.html?beach=demo&amp;lang=' . $lang;
            checkLink($link === '<a class="' . $class . '" href="' . $url . '">' . $text . '</a>', $lang . ' ' . $class);
        }
    }
    foreach (['../test-1', 'test-1/../test-1', ''] as $bad) {
        $_ENV['BEACH_3D_RELEASE'] = $bad;
        checkLink(renderLink($pin) === '', 'invalid release');
    }
    $_ENV['BEACH_3D_RELEASE'] = 'test-1';
    foreach ([['slug' => '../demo'], ['publish_status' => 'draft'], ['lat' => 18.472002],
              ['lng' => -66.011112], ['lat' => null], ['lng' => 'bad']] as $change) {
        checkLink(renderLink($change + $pin) === '', 'ineligible ' . key($change));
    }
    foreach (['{', '{}', '{"other":{"lat":18.472001,"lng":-66.011111}}', '{"demo":{"lat":18.472001}}'] as $bad) {
        file_put_contents($manifest, $bad);
        checkLink(renderLink($pin) === '', 'invalid or absent approval');
    }
    file_put_contents($manifest, $approval);
    foreach ([$manifest, $scene, $root . '/index.html'] as $file) {
        $bytes = file_get_contents($file);
        unlink($file);
        checkLink(renderLink($pin) === '', 'missing ' . basename($file));
        file_put_contents($file, $bytes);
    }
    $page = file_get_contents(__DIR__ . '/../public/beach.php');
    checkLink(substr_count($page, '/components/beach/apex-link.php') === 1, 'shared entry');
    foreach (['components/beach/hero.php', 'templates/redesign/beach.php'] as $hero) {
        $source = file_get_contents(__DIR__ . '/../' . $hero);
        checkLink(substr_count($source, '$apexEntry') === 1, $hero);
    }
    echo "3D link checks passed ($checks)\n";
} finally {
    foreach ([$manifest, $scene, $root . '/index.html'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach ([dirname($scene), dirname($scene, 2), $root, dirname($root), PUBLIC_ROOT,
              dirname($manifest), dirname($manifest, 2), APP_ROOT] as $dir) {
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }
}
