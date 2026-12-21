<?php
declare(strict_types=1);

/**
 * Independent CLI action. Retain both private release files and the original
 * vetted batch plus its release corrections for rollback. The default is a read-only check.
 * php scripts/apply-apex-pins.php pr-20261221-123456789abc [--dry-run|--apply|--rollback]
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/apply-beach-pins.php';

function apexPinConfig(string $file): array
{
    $raw = @file_get_contents($file);
    if ($raw === false) {
        throw new RuntimeException('Missing release file ' . basename($file));
    }
    $data = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !$data) {
        throw new RuntimeException('Invalid or empty ' . basename($file));
    }
    return $data;
}

// Object field order is insignificant. Preserve the evidence list's order,
// field values, types and original municipality spellings exactly.
function apexPinRow(mixed $row): array
{
    if (!is_array($row) || !is_array($row['before'] ?? null) || !is_array($row['after'] ?? null)
        || !is_string($row['slug'] ?? null)) {
        throw new RuntimeException('Invalid release pin record');
    }
    ksort($row);
    ksort($row['before']);
    ksort($row['after']);
    return $row;
}

function approvedApexPins(string $root, string $release, array $vetted): array
{
    if (!preg_match('/\Apr-[0-9]{8}-[0-9a-f]{12}\z/', $release)) {
        throw new RuntimeException('Expected a release ID such as pr-20261221-123456789abc');
    }
    $prefix = $root . '/config/3d/' . $release;
    $manifest = apexPinConfig($prefix . '.json');
    $batch = apexPinConfig($prefix . '-pins.json');
    if (array_is_list($manifest) || !array_is_list($batch)) {
        throw new RuntimeException('Expected an approval map and a list of pin changes');
    }
    foreach ($manifest as $slug => $pin) {
        if (!preg_match('/\A[a-z0-9-]+\z/', (string) $slug) || !pinFields($pin, ['lat', 'lng'])) {
            throw new RuntimeException('Malformed release approval');
        }
        foreach (['lat' => 90, 'lng' => 180] as $key => $limit) {
            $n = $pin[$key];
            if ((!is_float($n) && !is_int($n)) || !is_finite($n) || abs($n) > $limit) {
                throw new RuntimeException("Invalid release coordinates for $slug");
            }
        }
    }

    $ledger = array_column($vetted, null, 'slug');
    $file = $root . '/scripts/atlas-release/corrections.json';
    if (file_exists($file)) {
        $extra = apexPinConfig($file);
        validatePinRows($extra);
        foreach ($extra as $row) {
            $slug = $row['slug'];
            $original = $ledger[$slug] ?? null;
            if ($original !== null && ($original['id'] !== $row['id']
                || apexPinRow($original)['before'] !== apexPinRow($row)['before'])) {
                throw new RuntimeException("Correction changes the vetted identity or baseline for $slug");
            }
            $ledger[$slug] = $row;
        }
        validatePinRows(array_values($ledger));
    }
    $expected = [];
    foreach ($ledger as $row) {
        $slug = $row['slug'];
        if (!isset($manifest[$slug])) {
            continue;
        }
        foreach (['lat', 'lng'] as $key) {
            if ((float) $manifest[$slug][$key] !== (float) $row['after'][$key]) {
                throw new RuntimeException("Approval and vetted pin disagree for $slug");
            }
        }
        $expected[$slug] = apexPinRow($row);
    }
    $selected = [];
    foreach ($batch as $row) {
        $row = apexPinRow($row);
        $slug = $row['slug'];
        if (isset($selected[$slug]) || ($expected[$slug] ?? null) !== $row) {
            throw new RuntimeException("Duplicate, unapproved or altered pin for $slug");
        }
        $selected[$slug] = $ledger[$slug];
    }
    if (count($selected) !== count($expected)) {
        throw new RuntimeException('The staged release omits approved pin changes');
    }
    return array_values($selected);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $release = $argv[1] ?? '';
        $root = dirname(__DIR__);
        loadEnvFile();
        $result = runPinBatch($root, array_slice($argv, 2),
            static fn(array $vetted): array => approvedApexPins($root, $release, $vetted));
        echo json_encode(['release' => $release] + $result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
