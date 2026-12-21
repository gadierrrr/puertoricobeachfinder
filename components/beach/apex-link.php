<?php
// Shared by both beach heroes. Ineligible or incomplete releases leave the
// server-rendered guide and its existing directions entirely unchanged.
if (env('BEACH_3D_ENABLED', '0') !== '1' || ($beach['publish_status'] ?? '') !== 'published'
    || ($beach['location_type'] ?? 'beach') !== 'beach') {
    return;
}

(static function (array $beach, string $lang): void {
    $release = env('BEACH_3D_RELEASE', '');
    $scope = env('BEACH_3D_ROLLOUT', 'pilot');
    $slug = $beach['slug'] ?? '';
    if (!in_array($scope, ['pilot', 'all'], true)
        || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', $release)
        || !is_string($slug) || !preg_match('/\A[a-z0-9-]+\z/', $slug)
        // The withheld Dogman's pin must never acquire a guide CTA.
        || $slug === 'dogmans-beach') {
        return;
    }

    $root = '/3d/' . $release;
    $site = PUBLIC_ROOT . $root . '/';
    $folder = 'scenes/' . $slug . '/';
    $manifest = APP_ROOT . '/config/3d/' . $release . '.json';
    if (!is_file($manifest) || !is_file($site . $folder . 'scene.json')) {
        return;
    }
    $approved = json_decode((string) @file_get_contents($manifest), true, 8);
    if (!is_array($approved) || !is_array($approved[$slug] ?? null)) {
        return;
    }
    foreach (['lat' => 90, 'lng' => 180] as $key => $limit) {
        $pin = $beach[$key] ?? null;
        $expected = $approved[$slug][$key] ?? null;
        if (!is_numeric($pin) || !(is_int($expected) || is_float($expected))
            || abs((float) $pin) > $limit || abs($expected) > $limit
            || round((float) $pin, 6) !== round((float) $expected, 6)) {
            return;
        }
    }

    if ($scope === 'pilot') {
        // A broader release manifest must never expand a ten-beach experiment.
        $cohort = json_decode((string) @file_get_contents(APP_ROOT . '/config/3d/seo-pilot.json'), true, 8);
        $pilot = $cohort['pilot'] ?? [];
        $controls = $cohort['control'] ?? [];
        if (!is_array($pilot) || !is_array($controls) || count($pilot) !== 10 || count($controls) !== 10
            || count(array_filter(array_merge($pilot, $controls), 'is_string')) !== 20
            || count(array_unique(array_merge($pilot, $controls))) !== 20
            || count($approved) !== 10 || array_diff($pilot, array_keys($approved))
            || !in_array($slug, $pilot, true)) {
            return;
        }
    }

    // Only release slugs reach the guide, never the full directory or its aliases.
    $catalog = json_decode((string) @file_get_contents($site . 'catalog.json'), true, 12);
    if (!is_array($catalog) || !array_is_list($catalog) || count($catalog) !== count($approved)) {
        return;
    }
    $slugs = [];
    foreach ($catalog as $row) {
        $key = $row['slug'] ?? null;
        if (!is_string($key) || !preg_match('/\A[a-z0-9-]+\z/', $key)
            || !isset($approved[$key]) || isset($slugs[$key])
            || ($row['mode'] ?? '') !== '3d' || ($row['status'] ?? '') !== 'approved') {
            return;
        }
        $slugs[$key] = true;
        if ($key === $slug) {
            $card = $row;
        }
    }
    if (!isset($card) || !is_bool($card['poster'] ?? null) || ($scope === 'pilot' && !$card['poster'])) {
        return;
    }

    $scene = json_decode((string) @file_get_contents($site . $folder . 'scene.json'), true, 12);
    $packet = $scene['packet'] ?? '';
    if (($scene['slug'] ?? '') !== $slug || ($scene['mode'] ?? '') !== '3d'
        || ($scene['status'] ?? '') !== 'approved' || !is_string($packet)
        || !preg_match('/\A[a-f0-9]{16}\.bin\z/', $packet) || ($card['packet'] ?? null) !== $packet
        || !is_int($scene['bytes'] ?? null) || $scene['bytes'] <= 0
        || ($card['bytes'] ?? null) !== $scene['bytes']
        || @filesize($site . $folder . $packet) !== $scene['bytes']) {
        return;
    }
    foreach (['lat' => 'lat', 'lon' => 'lng'] as $field => $key) {
        $value = $scene[$field] ?? null;
        if ((!is_int($value) && !is_float($value)) || ($card[$field] ?? null) !== $value
            || (float) $value !== (float) $approved[$slug][$key]) {
            return;
        }
    }
    if ($scope === 'all' && (empty($beach['municipality'])
        || ($card['municipality'] ?? null) !== $beach['municipality']
        || ($scene['municipality'] ?? null) !== $beach['municipality'])) {
        return;
    }

    // The installer verifies digests. A guide request checks availability and
    // packet size without loading the scene payload or hashing it on every hit.
    $files = ['index.html', 'app.js', 'style.css', 'detail.js', 'engine.js', 'ocean.js',
        'sea.js', 'guides.js', 'vendor/three.module.min.js', 'vendor/three.core.min.js',
        $folder . $packet, $folder . 'thumb.webp'];
    if ($card['poster']) {
        $files[] = $folder . 'start-wide.webp';
        $files[] = $folder . 'start-tall.webp';
    }
    $paths = [PUBLIC_ROOT . '/assets/css/partials/_apex.css', PUBLIC_ROOT . '/assets/js/apex-explorer.js'];
    foreach ($files as $file) {
        $paths[] = $site . $file;
    }
    foreach ($paths as $path) {
        if (!is_file($path) || !is_readable($path) || !@filesize($path)) {
            return;
        }
    }

    $es = $lang === 'es';
    $href = $root . '/index.html?beach=' . $slug . '&lang=' . ($es ? 'es' : 'en');
    include __DIR__ . '/apex-experience.php';
})($beach, $lang);
