<?php
declare(strict_types=1);

/**
 * Independent data operation. Never called by migrations or the release script.
 * php scripts/apply-beach-pins.php --dry-run  (default, read only)
 * php scripts/apply-beach-pins.php --apply
 * php scripts/apply-beach-pins.php --rollback
 *
 * Retain the same version of config/beach-pins/2026-12.json for rollback.
 * Each changed batch gets a verified SQLite backup under backups/beach-pins.
 * Rollback reverses only the listed pin changes. It never replaces the DB.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../inc/env.php';
require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/constants.php';

function pinFields(mixed $value, array $fields): bool
{
    return is_array($value) && count($fields) === count($value) && !array_diff($fields, array_keys($value));
}

function pinSnapshot(mixed $pin, string $slug): array
{
    static $names;
    $names ??= array_change_key_case(array_combine(MUNICIPALITIES, MUNICIPALITIES));
    if (!pinFields($pin, ['lat', 'lng', 'municipality']) || !is_string($pin['municipality'])) {
        throw new RuntimeException("Missing pin fields for $slug");
    }
    $town = $names[strtolower(stripAccents(trim($pin['municipality'])))] ?? null;
    // Include the outlying islands, including Mona. These limits constrain the
    // import only. The place identity comes from the vetted source record.
    foreach (['lat' => [17.7, 18.7], 'lng' => [-68.1, -65.1]] as $key => [$min, $max]) {
        $v = $pin[$key];
        if ((!is_float($v) && !is_int($v)) || !is_finite($v) || $v < $min || $v > $max || $town === null) {
            throw new RuntimeException("Invalid coordinates or municipality for $slug");
        }
    }
    return ['lat' => (float) $pin['lat'], 'lng' => (float) $pin['lng'], 'municipality' => $town];
}

function pinBatch(string $file, ?callable $select = null): array
{
    $raw = @file_get_contents($file);
    if ($raw === false) {
        throw new RuntimeException('Missing or unreadable config/beach-pins/2026-12.json');
    }
    $rows = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    $validated = validatePinRows($rows);
    // The optional release selector checks the unmodified source records.
    // Validate its result with the same rules as the original import.
    return $select === null ? $validated : validatePinRows($select($rows));
}

function validatePinRows(mixed $rows): array
{
    if (!is_array($rows) || !array_is_list($rows) || !$rows) {
        throw new RuntimeException('Expected a nonempty list of reviewed pin changes');
    }
    $ids = $slugs = [];
    foreach ($rows as $i => $row) {
        if (!pinFields($row, ['id', 'slug', 'before', 'after', 'reason', 'sources'])
            || !is_string($row['id']) || !preg_match('/\A[\da-f]{8}(-[\da-f]{4}){3}-[\da-f]{12}\z/', $row['id'])
            || !is_string($row['slug']) || !preg_match('/\A[a-z0-9-]+\z/', $row['slug'])
            || !is_string($row['reason']) || trim($row['reason']) === ''
            || !is_array($row['sources']) || !array_is_list($row['sources']) || !$row['sources']) {
            throw new RuntimeException("Invalid identity, reason or sources at batch index $i");
        }
        $slug = $row['slug'];
        if (isset($ids[$row['id']]) || isset($slugs[$slug])) {
            throw new RuntimeException("Duplicate ID or slug at $slug");
        }
        $ids[$row['id']] = $slugs[$slug] = true;
        foreach ($row['sources'] as $url) {
            // Evidence only. No network access or redirects during a DB update.
            $parts = is_string($url) ? parse_url($url) : false;
            $host = $parts['host'] ?? '';
            if (!in_array($parts['scheme'] ?? '', ['https', 'http'], true) || isset($parts['user'])
                || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || !preg_match('/\.[a-z]{2,}\z/i', $host) || preg_match('/\.(localhost|local|internal|test|invalid)\z/i', $host)
                || preg_match('/[\x00-\x20]/', $url)) {
                throw new RuntimeException("Invalid source URL for $slug");
            }
        }
        foreach (['before', 'after'] as $side) {
            $rows[$i][$side] = pinSnapshot($row[$side], $slug);
        }
        if ($rows[$i]['before'] === $rows[$i]['after']) {
            throw new RuntimeException("No change for $slug");
        }
    }
    return $rows;
}

function pinBackup(string $path, string $root): string
{
    $dir = $root . '/backups/beach-pins';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create pin backup folder');
    }
    if (realpath($dir) !== $dir) {
        throw new RuntimeException('Pin backups must stay in the private backup folder');
    }
    $backup = $dir . '/' . gmdate('Ymd_His') . '-' . bin2hex(random_bytes(8)) . '.sqlite';
    // A second read-only connection sees the committed state while the caller
    // holds BEGIN IMMEDIATE, preventing any intervening writer.
    $source = new SQLite3($path, SQLITE3_OPEN_READONLY);
    $source->enableExceptions(true);
    $dest = new SQLite3($backup);
    $dest->enableExceptions(true);
    if (!$source->backup($dest) || $dest->querySingle('PRAGMA integrity_check') !== 'ok') {
        throw new RuntimeException('Cannot verify snapshot. No pins changed.');
    }
    $dest->close();
    $source->close();
    return $backup;
}

function runPinBatch(string $root, array $args, ?callable $select = null): array
{
    $mode = $args[0] ?? '--dry-run';
    if ($mode === 'dry-run') {
        $mode = '--dry-run';
    }
    if (count($args) > 1 || !in_array($mode, ['--dry-run', '--apply', '--rollback'], true)) {
        throw new RuntimeException('Choose --dry-run, --apply or --rollback');
    }
    $file = $root . '/config/beach-pins/2026-12.json';
    $rows = pinBatch($file, $select);
    $dbPath = envRequire('DB_PATH');
    $path = realpath(str_starts_with($dbPath, '/') ? $dbPath : $root . '/' . $dbPath);
    if (!$path || !is_file($path) || filesize($path) === 0) {
        throw new RuntimeException('DB_PATH must point to an existing database');
    }
    $dry = $mode === '--dry-run';
    [$from, $to] = $mode === '--rollback' ? ['after', 'before'] : ['before', 'after'];
    $db = new SQLite3($path, $dry ? SQLITE3_OPEN_READONLY : SQLITE3_OPEN_READWRITE);
    $db->enableExceptions(true);
    $db->busyTimeout(5000);
    $db->exec('PRAGMA foreign_keys=ON');
    $db->exec($dry ? 'BEGIN' : 'BEGIN IMMEDIATE');
    try {
        $scope = "id=:id AND slug=:slug AND publish_status='published'
                  AND (location_type='beach' OR location_type IS NULL)";
        $lookup = $db->prepare("SELECT lat, lng, municipality FROM beaches WHERE $scope");
        $reviewed = count($rows);
        $withheld = [];
        $pending = 0;
        foreach ($rows as $i => $row) {
            $lookup->bindValue(':id', $row['id'], SQLITE3_TEXT);
            $lookup->bindValue(':slug', $row['slug'], SQLITE3_TEXT);
            $result = $lookup->execute();
            $current = $result->fetchArray(SQLITE3_ASSOC);
            $result->finalize();
            // The scene marks a surf break. Guides use the same DB coordinates
            // for driving directions, so neither importer may write this move.
            // Still validate the original record and allow older batch rollback.
            if ($row['slug'] === 'dogmans-beach' || $row['id'] === '034e28ac-b62f-493c-beb4-dd6574ec4949') {
                if ($current === $row['before']) {
                    $withheld[] = $row['slug'];
                    unset($rows[$i]);
                    continue;
                }
                if ($current === $row['after'] && $mode !== '--rollback') {
                    throw new RuntimeException("Surf-only pin already applied for {$row['slug']}. Review rollback first.");
                }
            }
            if ($current === $row[$from]) {
                ++$pending;
            } elseif ($current !== $row[$to]) {
                throw new RuntimeException("Stale or out-of-scope beach: {$row['slug']}");
            }
        }
        if ($pending && $pending !== count($rows)) {
            throw new RuntimeException('Mixed before/after states. Reconcile the batch first.');
        }
        $backup = null;
        if (!$dry && $pending) {
            $mask = umask(0077);
            try {
                $backup = pinBackup($path, $root);
            } finally {
                umask($mask);
            }
            $update = $db->prepare("UPDATE beaches SET lat=:lat, lng=:lng, municipality=:town,
                updated_at=CURRENT_TIMESTAMP WHERE $scope
                AND lat=:oldLat AND lng=:oldLng AND municipality=:oldTown");
            foreach ($rows as $row) {
                $update->bindValue(':id', $row['id'], SQLITE3_TEXT);
                $update->bindValue(':slug', $row['slug'], SQLITE3_TEXT);
                $update->bindValue(':oldLat', $row[$from]['lat'], SQLITE3_FLOAT);
                $update->bindValue(':oldLng', $row[$from]['lng'], SQLITE3_FLOAT);
                $update->bindValue(':oldTown', $row[$from]['municipality'], SQLITE3_TEXT);
                $update->bindValue(':lat', $row[$to]['lat'], SQLITE3_FLOAT);
                $update->bindValue(':lng', $row[$to]['lng'], SQLITE3_FLOAT);
                $update->bindValue(':town', $row[$to]['municipality'], SQLITE3_TEXT);
                $update->execute()->finalize();
                if ($db->changes() !== 1) {
                    throw new RuntimeException("Unexpected update count for {$row['slug']}");
                }
            }
        }
        $db->exec('COMMIT');
        return ['mode' => $mode, 'reviewed' => $reviewed, 'withheld' => $withheld, 'pending_before_run' => $pending,
                'changed' => $dry ? 0 : $pending, 'backup' => $backup];
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    } finally {
        $db->close();
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        loadEnvFile();
        echo json_encode(runPinBatch(dirname(__DIR__), array_slice($argv, 1)), JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
