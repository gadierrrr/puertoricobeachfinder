#!/usr/bin/env php
<?php
/** Google photo budget checks: availability, per-open limit, read-only reads. */
require_once __DIR__ . '/../bootstrap.php';
require_once APP_ROOT . '/inc/google_photos.php';
if (appEnv() !== 'dev') throw new RuntimeException('Use a disposable development database.');

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function setCounter(string $kind, int $count): void
{
    execute('INSERT INTO api_usage_counters(period, kind, count) VALUES(:p, :k, :c)
        ON CONFLICT(period, kind) DO UPDATE SET count = excluded.count',
        [':p' => gmdate('Y-m'), ':k' => $kind, ':c' => $count]);
}

$_ENV['GOOGLE_MAPS_API_KEY'] = 'test-key';
$_ENV['GOOGLE_PHOTOS_MEDIA_MONTHLY_CAP'] = '5';
$_ENV['GOOGLE_PHOTOS_DETAILS_MONTHLY_CAP'] = '5';
$db = getDb();
$db->exec('BEGIN');
try {
    execute('DELETE FROM api_usage_counters WHERE period = :p', [':p' => gmdate('Y-m')]);
    check(googlePhotosAvailable(), 'A new month should be available');

    setCounter('media', 4);
    check(googlePhotosAvailable(), 'One image left should be available');
    $row = queryOne('SELECT count FROM api_usage_counters WHERE period = :p AND kind = "media"', [':p' => gmdate('Y-m')]);
    check((int) $row['count'] === 4, 'Checking availability must not consume budget');

    setCounter('media', 5);
    check(!googlePhotosAvailable(), 'A spent image budget should hide the viewer');
    setCounter('media', 0);
    setCounter('details', 5);
    check(!googlePhotosAvailable(), 'A spent details budget should hide the viewer');
    setCounter('details', 0);

    $_ENV['GOOGLE_MAPS_API_KEY'] = '';
    putenv('GOOGLE_MAPS_API_KEY');
    check(!googlePhotosAvailable(), 'No API key should hide the viewer');

    unset($_ENV['GOOGLE_PHOTOS_PER_OPEN']);
    check(googlePhotosPerOpen() === 3, 'Default per-open limit should be 3');
    foreach (['6' => 6, '0' => 1, '99' => 10] as $value => $expected) {
        $_ENV['GOOGLE_PHOTOS_PER_OPEN'] = (string) $value;
        check(googlePhotosPerOpen() === $expected, "Per-open limit $value should become $expected");
    }
    echo "Google photo budget checks pass.\n";
} finally {
    $db->exec('ROLLBACK');
}
