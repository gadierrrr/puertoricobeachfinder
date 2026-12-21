<?php
declare(strict_types=1);

// Standalone CLI fixtures. Never load .env, the site catalog or a configured DB.
require_once __DIR__ . '/apply-beach-pins.php';

$root = sys_get_temp_dir() . '/pin-test-' . bin2hex(random_bytes(10));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Cannot create fixture directory');
}
$root = realpath($root);
$file = $root . '/config/beach-pins/2026-12.json';
$path = $root . '/fixture.sqlite';
$_ENV['DB_PATH'] = 'fixture.sqlite';
$checks = 0;
function pinCheck(bool $ok, string $case): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException("Failed pin test: $case");
    }
    ++$checks;
}
function fixtureState(SQLite3 $db): array
{
    $query = $db->query('SELECT * FROM beaches ORDER BY slug');
    $all = [];
    while ($row = $query->fetchArray(SQLITE3_ASSOC)) {
        $all[] = $row;
    }
    return $all;
}

try {
    mkdir(dirname($file), 0700, true);
    $rows = [];
    foreach ([['a', 'Manati', 'Añasco', 18.0010001, -67.92], ['b', 'Ponce', 'Yauco', 18.333, -65.22]] as $i => [$slug, $town, $newTown, $lat, $lng]) {
        $rows[] = [
            'id' => '11111111-1111-4111-8111-11111111111' . $i, 'slug' => $slug,
            'before' => ['lat' => $lat, 'lng' => -66.55, 'municipality' => $town],
            'after' => ['lat' => 18.14, 'lng' => $lng, 'municipality' => $newTown],
            'reason' => 'Synthetic fixture', 'sources' => ['https://example.org/test'],
        ];
    }
    $write = static fn(array $batch) => file_put_contents($file, json_encode($batch, JSON_THROW_ON_ERROR));
    $write($rows);
    $db = new SQLite3($path);
    $db->enableExceptions(true);
    $db->exec("PRAGMA journal_mode=WAL;
        CREATE TABLE beaches(id TEXT PRIMARY KEY, slug TEXT UNIQUE, lat REAL NOT NULL, lng REAL NOT NULL,
            municipality TEXT NOT NULL, publish_status TEXT, location_type TEXT, updated_at TEXT, notes TEXT);
        INSERT INTO beaches VALUES
            ('11111111-1111-4111-8111-111111111110','a',18.0010001,-66.55,'Manati','published','beach',NULL,'keep'),
            ('11111111-1111-4111-8111-111111111111','b',18.333,-66.55,'Ponce','published',NULL,NULL,'keep'),
            ('unrelated','c',18,-66,'Ciales','published','beach',NULL,'other');");
    $run = static fn(...$args) => runPinBatch($root, $args);
    $fails = static function (string $case, ...$args) use ($db, $run): void {
        $before = fixtureState($db);
        try {
            $run(...$args);
        } catch (Throwable $e) {
            pinCheck(fixtureState($db) === $before, $case);
            return;
        }
        throw new RuntimeException("Unexpected acceptance: $case");
    };
    $start = fixtureState($db);
    pinCheck(count(array_unique(MUNICIPALITIES)) === 78, 'municipalities');
    foreach (MUNICIPALITIES as $town) {
        $pin = pinSnapshot(['lat' => 18, 'lng' => -66, 'municipality' => $town], 'test');
        pinCheck($pin['municipality'] === $town, $town);
    }
    pinCheck($run()['pending_before_run'] === 2 && $run('--dry-run')['changed'] === 0, 'dry-run counts');
    pinCheck($run('--rollback')['changed'] === 0 && fixtureState($db) === $start, 'initial rollback no-op');
    $fails('unknown command', '--force');
    $fails('conflicting commands', '--apply', '--rollback');
    $_ENV['DB_PATH'] = 'missing.sqlite';
    $fails('missing DB', '--apply');
    pinCheck(!file_exists($root . '/missing.sqlite'), 'no DB creation');
    $_ENV['DB_PATH'] = $path;
    foreach ([
        'duplicate id' => ['id' => $rows[0]['id']], 'duplicate slug' => ['slug' => 'a'],
        'wrong identity' => ['slug' => 'c'], 'no sources' => ['sources' => []],
        'bad source' => ['sources' => ['file:///etc/hosts']], 'no reason' => ['reason' => ' '],
        'unknown field' => ['new_slug' => 'new'], 'unchanged' => ['after' => $rows[1]['before']],
        'unknown town' => ['after' => ['municipality' => 'Unknown'] + $rows[1]['after']],
        'numeric string' => ['after' => ['lat' => '18.5'] + $rows[1]['after']],
        'out of scope' => ['after' => ['lng' => -68.2] + $rows[1]['after']],
        'stale municipality' => ['before' => ['municipality' => 'Loíza'] + $rows[1]['before']],
        'stale pin' => ['before' => ['lat' => 18.3330001] + $rows[1]['before']],
    ] as $case => $change) {
        $write([$rows[0], $change + $rows[1]]);
        $fails($case, '--apply');
    }
    file_put_contents($file, '{');
    $fails('invalid JSON', '--apply');
    $write([]);
    $fails('empty batch', '--apply');
    $write($rows);
    foreach (["publish_status='draft'", "location_type='park'", "lat=18.14,lng=-65.22,municipality='Yauco'"] as $change) {
        $db->exec("UPDATE beaches SET $change WHERE slug='b'");
        $fails('ineligible or mixed: ' . $change, '--apply');
        $db->exec("UPDATE beaches SET publish_status='published', location_type=NULL, lat=18.333, lng=-66.55, municipality='Ponce' WHERE slug='b'");
    }
    pinCheck(!is_dir($root . '/backups'), 'no backup on dry-run, no-op or invalid input');
    mkdir($root . '/backups', 0700);
    file_put_contents($root . '/backups/beach-pins', 'block backup');
    $fails('backup blocked', '--apply');
    unlink($root . '/backups/beach-pins');
    $db->exec("CREATE TRIGGER stop_second BEFORE UPDATE ON beaches WHEN OLD.slug='b'
        BEGIN SELECT RAISE(ABORT,'fixture failure'); END;");
    $fails('atomic rollback on second update', '--apply');
    $db->exec('DROP TRIGGER stop_second');
    $result = $run('--apply');
    $after = fixtureState($db);
    pinCheck($result['changed'] === 2 && $after[0]['municipality'] === 'Anasco'
        && $after[1]['municipality'] === 'Yauco' && $after[0]['lng'] === -67.92, 'corrected values');
    pinCheck($after[0]['notes'] === 'keep' && $after[1]['slug'] === 'b' && $after[2] === $start[2], 'scope');
    pinCheck($run('--apply')['backup'] === null && fixtureState($db) === $after, 'repeat apply');
    $db->exec("UPDATE beaches SET lng=-66 WHERE slug='b'");
    $fails('rollback refuses later edits', '--rollback');
    $db->exec("UPDATE beaches SET lng=-65.22 WHERE slug='b'");
    $reverse = $run('--rollback');
    $restored = fixtureState($db);
    foreach ([$result['backup'] => $start, $reverse['backup'] => $after] as $backup => $expected) {
        $copy = new SQLite3($backup, SQLITE3_OPEN_READONLY);
        pinCheck(fixtureState($copy) === $expected && (fileperms($backup) & 0077) === 0, 'verified private pre-write snapshot');
        $copy->close();
    }
    foreach ([0, 1] as $i) {
        pinCheck($restored[$i]['updated_at'] !== null, 'audit timestamp');
        $restored[$i]['updated_at'] = null;
    }
    pinCheck($restored === $start && $run('--rollback')['changed'] === 0, 'reversal and repeat');
    echo "Beach pin tests passed ($checks)\n";
} finally {
    if (isset($db)) {
        $db->close();
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
