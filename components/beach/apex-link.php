<?php
// Shared by both beach heroes. The flag controls discovery of static, public
// scenes. Never expose a link for a draft, moved pin or incomplete release.
if (env('BEACH_3D_ENABLED', '0') !== '1' || ($beach['publish_status'] ?? '') !== 'published') {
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
    ?>
    <a class="<?= $redesign ? 'btn' : 'btn-primary mt-3' ?>" href="<?= h($href) ?>"><?= $es ? 'Explorar en 3D' : 'Explore in 3D' ?></a>
    <?php
})($beach, $lang, !empty($redesignLayout));
