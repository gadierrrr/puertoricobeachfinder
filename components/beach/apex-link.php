<?php
// Shared by both beach heroes. The flag controls discovery of static, public
// scenes. Never expose a link for a draft, moved pin or incomplete release.
if (env('BEACH_3D_ENABLED', '0') !== '1' || ($beach['publish_status'] ?? '') !== 'published'
    || ($beach['location_type'] ?? 'beach') !== 'beach') {
    return;
}

(static function (array $beach, string $lang, bool $redesign): void {
    $release = env('BEACH_3D_RELEASE', '');
    $slug = (string) ($beach['slug'] ?? '');
    if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', $release)
        || !preg_match('/\A[a-z0-9-]+\z/', $slug)) {
        return;
    }

    $root = '/3d/' . $release;
    $manifest = APP_ROOT . '/config/3d/' . $release . '.json';
    if (!is_file($manifest) || !is_file(PUBLIC_ROOT . $root . '/index.html')
        || !is_file(PUBLIC_ROOT . $root . '/scenes/' . $slug . '/scene.json')) {
        return;
    }

    // A missing, unreadable or malformed approval list must leave the regular
    // beach page usable, including during a deployment or rollback.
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

    $es = $lang === 'es';
    $href = $root . '/index.html?beach=' . $slug . '&lang=' . ($es ? 'es' : 'en');
    $scope = env('BEACH_3D_ROLLOUT', 'pilot');
    if ($scope === 'pilot') {
        // A broader release manifest must never expand a ten-beach experiment.
        $cohort = json_decode((string) @file_get_contents(APP_ROOT . '/config/3d/seo-pilot.json'), true, 8);
        $pilot = $cohort['pilot'] ?? [];
        $controls = $cohort['control'] ?? [];
        if (!is_array($pilot) || !is_array($controls) || count($pilot) !== 10 || count($controls) !== 10
            || count(array_filter(array_merge($pilot, $controls), 'is_string')) !== 20
            || count(array_unique(array_merge($pilot, $controls))) !== 20
            || count($approved) !== 10 || array_diff($pilot, array_keys($approved))
            || !in_array($slug, $pilot, true)
            || !is_readable(PUBLIC_ROOT . '/assets/css/partials/_apex.css')
            || !is_readable(PUBLIC_ROOT . '/assets/js/apex-explorer.js')) {
            return;
        }
        // The installer checks the release digest. Check availability here too
        // so an interrupted install can't turn a good guide into a broken modal.
        $site = PUBLIC_ROOT . $root . '/';
        $folder = 'scenes/' . $slug . '/';
        $scene = json_decode((string) @file_get_contents($site . $folder . 'scene.json'), true, 12);
        $packet = $scene['packet'] ?? '';
        if (($scene['slug'] ?? '') !== $slug || ($scene['mode'] ?? '') !== '3d'
            || ($scene['status'] ?? '') !== 'approved' || !is_string($packet)
            || !preg_match('/\A[a-f0-9]{16}\.bin\z/', $packet)
            || !is_int($scene['bytes'] ?? null) || $scene['bytes'] <= 0
            || @filesize($site . $folder . $packet) !== $scene['bytes']) {
            return;
        }
        foreach (['index.html', 'app.js', 'style.css', 'detail.js', 'engine.js', 'ocean.js',
            'sea.js', 'guides.js', 'vendor/three.module.min.js', 'vendor/three.core.min.js',
            $folder . $packet, $folder . 'thumb.webp', $folder . 'start-wide.webp',
            $folder . 'start-tall.webp'] as $file) {
            if (!is_file($site . $file) || !is_readable($site . $file) || !@filesize($site . $file)) {
                return;
            }
        }
        include __DIR__ . '/apex-experience.php';
        return;
    }
    if ($scope !== 'all') {
        return;
    }
    ?>
    <a class="<?= $redesign ? 'btn' : 'btn-primary mt-3' ?>" href="<?= h($href) ?>"><?= $es ? 'Explorar en 3D' : 'Explore in 3D' ?></a>
    <?php
})($beach, $lang, !empty($redesignLayout));
