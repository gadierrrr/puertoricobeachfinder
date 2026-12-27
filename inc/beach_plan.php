<?php
/**
 * What the beach-day planner may say about a beach.
 *
 * Everything here is read from our own records, the cached forecast or plain
 * arithmetic, and says "not confirmed" where there is no record. Nothing about
 * the visitor is stored or logged: the plan itself lives in their browser
 * (public/assets/js/beach-plan.js).
 */

if (defined('BEACH_PLAN_INCLUDED')) {
    return;
}
define('BEACH_PLAN_INCLUDED', true);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/beach_facts.php';
require_once __DIR__ . '/travel.php';

const BEACH_PLAN_TIMES = ['leave', 'cross', 'arrive', 'pack', 'back', 'home'];
const BEACH_PLAN_MAX_SHELF = 50;
const BEACH_PLAN_BACKUP_MILES = 25.0;
const BEACH_PLAN_NWS_URL = 'https://www.weather.gov/sju/beach';

/** Today in Puerto Rico; the server itself runs on UTC. */
function beachPlanToday(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('America/Puerto_Rico')))->format('Y-m-d');
}

/**
 * The only parameters a plan link may carry, each checked. Anything unknown,
 * malformed or in the past is dropped rather than echoed back.
 *
 * @return array{beach:string,from:string,date:string,backup:string,times:array<string,string>}
 */
function beachPlanParams(array $query, ?string $today = null): array
{
    $today ??= beachPlanToday();
    $text = static fn(string $key): string => is_string($query[$key] ?? null) ? trim($query[$key]) : '';
    $slug = static fn(string $value): string => preg_match('/^[a-z0-9][a-z0-9-]{0,150}$/', $value) ? $value : '';

    $date = $text('date');
    $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
    $latest = (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d');
    if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < $today || $date > $latest) {
        $date = '';
    }

    $times = [];
    foreach (BEACH_PLAN_TIMES as $key) {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $text($key))) {
            $times[$key] = $text($key);
        }
    }

    $beach = $slug($text('beach'));
    $backup = $slug($text('backup'));
    return [
        'beach' => $beach,
        'from' => isset(travelBases()[$text('from')]) ? $text('from') : '',
        'date' => $date,
        'backup' => $backup !== $beach ? $backup : '',
        'times' => $times,
    ];
}

/** Published beaches for the given ids or slugs, in the order asked for, with tags and amenities. */
function beachPlanLoad(array $values, string $column = 'id', int $limit = BEACH_PLAN_MAX_SHELF): array
{
    $column = $column === 'slug' ? 'slug' : 'id';
    $values = array_values(array_unique(array_filter(
        array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $values),
        static fn(string $v): bool => (bool) preg_match('/^[A-Za-z0-9_-]{1,160}$/D', $v)
    )));
    $values = array_slice($values, 0, $limit);
    if (!$values) {
        return [];
    }
    $rows = query(
        "SELECT * FROM beaches WHERE publish_status = 'published' AND {$column} IN ("
            . implode(',', array_fill(0, count($values), '?')) . ')',
        $values
    ) ?: [];
    attachBeachMetadata($rows);
    // The same corrected copy the beach page shows.
    $rows = array_map('beachReconcileCopy', $rows);
    $order = array_flip($values);
    usort($rows, static fn(array $a, array $b): int => $order[(string) $a[$column]] <=> $order[(string) $b[$column]]);
    return $rows;
}

function beachPlanBySlug(string $slug): ?array
{
    return $slug === '' ? null : (beachPlanLoad([$slug], 'slug', 1)[0] ?? null);
}

/** Every published beach, reduced to what a name search needs. */
function beachPlanIndex(): array
{
    $rows = query(
        "SELECT b.id, b.slug, b.name, b.municipality, b.cover_image,
                (SELECT group_concat(a.alias, ' ') FROM beach_aliases a WHERE a.beach_id = b.id) AS aka
         FROM beaches b WHERE b.publish_status = 'published'
         ORDER BY b.google_review_count DESC, b.name"
    ) ?: [];
    return array_map(static fn(array $b): array => [
        'id' => (string) $b['id'],
        'slug' => $b['slug'],
        'name' => $b['name'],
        'town' => (string) $b['municipality'],
        'image' => getBeachImageUrl($b, 'thumb'),
        'aka' => (string) ($b['aka'] ?? ''),
    ], $rows);
}

/** One plain sentence for a travel estimate. */
function beachPlanTravelText(array $estimate, array $beach): string
{
    $access = beachAccessProfile($beach);
    if ($estimate['kind'] === 'drive') {
        return __('planner.travel_drive', ['min' => $estimate['min'], 'max' => $estimate['max'], 'miles' => $estimate['miles']]);
    }
    if ($estimate['kind'] === 'crossing') {
        return $access['boat_only'] ? __('planner.travel_boat') : __('planner.travel_crossing');
    }
    return __('planner.travel_unknown');
}

/** The estimate from every base, so a page can change base without asking again. */
function beachPlanTravel(array $beach): array
{
    $out = [];
    foreach (travelBases() as $key => $base) {
        $estimate = travelEstimate($key, $beach);
        $out[$key] = ['base' => $base['name'], 'text' => beachPlanTravelText($estimate, $beach)] + $estimate;
    }
    return $out;
}

function beachPlanParkingText(array $beach, string $lang): string
{
    $es = trim((string) ($beach['parking_details_es'] ?? ''));
    return $lang === 'es' && $es !== '' ? $es : trim((string) ($beach['parking_details'] ?? ''));
}

/**
 * Sentences in our parking record that speak about cost, word for word.
 * A price is never inferred: with no such sentence the cost is not confirmed.
 */
function beachPlanFees(array $beach, string $lang): array
{
    $sentences = preg_split('/(?<=[.!?;])\s+/u', beachPlanParkingText($beach, $lang)) ?: [];
    $about = '/\$\s?\d|\b(?:fees?|free|paid|cost|charge|tarifas?|gratis|gratuit[oa]|pago|paga|costo|cobr\w+)\b/iu';
    $found = array_values(array_filter($sentences, static fn(string $s): bool => (bool) preg_match($about, $s)));
    return $found;
}

/** What to say when no recorded sentence gives a price. */
function beachPlanFeeUnknown(array $beach): string
{
    $paid = preg_match('/\bpaid\b/i', (string) ($beach['access_label'] ?? ''));
    return __($paid ? 'planner.fee_paid_unknown' : 'planner.fee_unknown');
}

/**
 * Nearby beaches a visitor could switch to without another crossing, nearest
 * first. Boat-only beaches are never offered as a backup.
 */
function beachPlanBackups(array $beach, int $limit = 3): array
{
    $lat = (float) ($beach['lat'] ?? 0);
    $lng = (float) ($beach['lng'] ?? 0);
    if (!$lat || !$lng) {
        return [];
    }
    $island = beachAccessProfile($beach)['island'];
    $near = getNearbyBeaches((string) $beach['id'], $lat, $lng, 24);
    $rows = beachPlanLoad(array_column($near, 'id'), 'id', 24);
    foreach ($rows as &$row) {
        $row['plan_miles'] = calculateDistance($lat, $lng, (float) $row['lat'], (float) $row['lng']) / 1609.344;
    }
    unset($row);
    $rows = array_filter($rows, static function (array $row) use ($island): bool {
        $access = beachAccessProfile($row);
        return $access['island'] === $island && !$access['boat_only'] && empty($access['unconfirmed']) && $row['plan_miles'] <= BEACH_PLAN_BACKUP_MILES;
    });
    usort($rows, static fn(array $a, array $b): int => $a['plan_miles'] <=> $b['plan_miles']);
    return array_map(static fn(array $row): array => [
        'slug' => $row['slug'],
        'name' => $row['name'],
        'town' => (string) $row['municipality'],
        'reason' => beachPlanBackupReason($row, $beach),
    ], array_slice($rows, 0, $limit));
}

function beachPlanBackupReason(array $row, array $beach): string
{
    $parts = [__('planner.backup_distance', ['miles' => max(0.1, round($row['plan_miles'], 1)), 'name' => $beach['name']])];
    $access = beachAccessProfile($beach);
    if ($access['boat_only']) {
        $parts[] = __('planner.backup_no_boat');
    } elseif ($access['crossing']) {
        $parts[] = __('planner.backup_same_island');
    }
    $listed = array_filter(
        ['lifeguard', 'restrooms', 'parking', 'shade-structures', 'food'],
        static fn(string $a): bool => beachAmenityStatus($row, $a) === BEACH_FACT_LISTED
    );
    if ($listed) {
        $parts[] = __('planner.backup_lists', ['items' => mb_strtolower(implode(', ', array_map('getAmenityLabel', array_slice($listed, 0, 3))))]);
    }
    return implode(' ', $parts);
}

/** Things to bring, each with the record (or gap in the record) that suggests it. */
function beachPlanPacking(array $beach): array
{
    $access = beachAccessProfile($beach);
    $listed = static fn(string $a): bool => beachAmenityStatus($beach, $a) === BEACH_FACT_LISTED;
    $keys = ['water', 'sun'];
    if (!$listed('shade-structures')) { $keys[] = 'shade'; }
    if (!$listed('food')) { $keys[] = 'food'; }
    if (!$listed('restrooms')) { $keys[] = 'tissue'; }
    if (!$listed('showers')) { $keys[] = 'rinse'; }
    if (!$listed('lifeguard')) { $keys[] = 'float'; }
    if (in_array('snorkeling', $beach['tags'] ?? [], true)) { $keys[] = 'snorkel'; }
    if ($access['mode'] === 'walk') { $keys[] = 'shoes'; }
    if ($access['boat_only'] || $access['crossing']) { $keys[] = 'tickets'; $keys[] = 'dry'; }
    $keys[] = 'trash';
    return array_map(static fn(string $key): array => [
        'key' => $key,
        'label' => __('planner.pack_' . $key),
        'crossing' => in_array($key, ['tickets', 'dry'], true),
        'why' => ($why = __('planner.pack_' . $key . '_why')) !== 'planner.pack_' . $key . '_why' ? $why : '',
    ], $keys);
}

/**
 * The cached three-day forecast for one day, with the time it was fetched.
 * Asked for only when the date can be covered, so a far date costs no request.
 *
 * @return array{status:string,lines:array<string>,updated:string}
 *   status: ready | no_date | later | unavailable
 */
function beachPlanForecast(array $beach, string $date, ?string $today = null): array
{
    $none = static fn(string $status): array => ['status' => $status, 'lines' => [], 'updated' => ''];
    $today ??= beachPlanToday();
    if ($date === '') {
        return $none('no_date');
    }
    if ($date > (new DateTimeImmutable($today))->modify('+2 days')->format('Y-m-d')) {
        return $none('later');
    }
    $lat = (float) ($beach['lat'] ?? 0);
    $lng = (float) ($beach['lng'] ?? 0);
    if (!$lat || !$lng) {
        return $none('unavailable');
    }
    require_once __DIR__ . '/weather.php';
    try {
        $weather = getWeatherForLocation($lat, $lng);
        $fetched = queryOne('SELECT fetched_at FROM weather_cache WHERE location_key = :key', [
            ':key' => round($lat, 2) . '_' . round($lng, 2),
        ])['fetched_at'] ?? null;
    } catch (\Throwable $e) {
        return $none('unavailable');
    }
    foreach ($weather['daily'] ?? [] as $day) {
        // Without the time it was fetched a forecast cannot be shown honestly.
        if (($day['date'] ?? '') !== $date || !$fetched || $day['temp_max'] === null) {
            continue;
        }
        $lines = [
            getWeatherDescription((int) $day['weather_code']),
            __('planner.weather_temp', ['max' => round((float) $day['temp_max']), 'min' => round((float) $day['temp_min'])]),
            __('planner.weather_rain', ['percent' => (int) $day['precipitation_probability']]),
            __('planner.weather_uv', ['uv' => round((float) $day['uv_index_max'])]),
        ];
        $at = (new DateTimeImmutable((string) $fetched, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Puerto_Rico'));
        return ['status' => 'ready', 'lines' => $lines, 'updated' => __('planner.weather_updated', [
            'date' => beachPlanDateText($at->format('Y-m-d'), false),
            'time' => $at->format('g:i A'),
        ])];
    }
    return $none('unavailable');
}

/** "Saturday, January 2, 2027" or "sábado, 2 de enero de 2027". */
function beachPlanDateText(string $date, bool $weekday = true): string
{
    if ($date === '') {
        return '';
    }
    $at = new DateTimeImmutable($date);
    return trim(__($weekday ? 'planner.date_long' : 'planner.date_short', [
        'weekday' => explode('|', __('planner.weekdays'))[(int) $at->format('w')] ?? '',
        'month' => explode('|', __('planner.months'))[(int) $at->format('n') - 1] ?? '',
        'day' => $at->format('j'),
        'year' => $at->format('Y'),
    ]));
}

/** Sunset as "17:58" in Puerto Rico, or '' without a date or position. */
function beachPlanSunset(array $beach, string $date): string
{
    $lat = (float) ($beach['lat'] ?? 0);
    $lng = (float) ($beach['lng'] ?? 0);
    $sun = $date !== '' && $lat && $lng ? getSunTimes($lat, $lng, $date) : null;
    return $sun ? (new DateTimeImmutable('@' . $sun['sunset_timestamp']))->setTimezone(new DateTimeZone('America/Puerto_Rico'))->format('H:i') : '';
}

/** Everything the planner page and its script show for one beach and date. */
function beachPlanFacts(array $beach, string $date, string $lang, string $backup = ''): array
{
    $access = beachAccessProfile($beach);
    $arrival = beachArrival($beach, $lang);
    $forecast = beachPlanForecast($beach, $date);
    $sunset = beachPlanSunset($beach, $date);
    $accessLabel = getAccessLabelTranslated((string) ($beach['access_label'] ?? ''));
    $parking = beachPlanParkingText($beach, $lang);
    $crossing = $access['boat_only'] ? 'boat' : ($access['crossing'] ? 'island' : '');

    $backups = beachPlanBackups($beach);
    // A shared link may name a backup outside the nearest three; keep it when it still qualifies.
    if ($backup !== '' && !in_array($backup, array_column($backups, 'slug'), true)) {
        $more = array_filter(beachPlanBackups($beach, 24), static fn(array $b): bool => $b['slug'] === $backup);
        $backups = array_merge($backups, array_values($more));
    }

    return [
        'id' => (string) $beach['id'],
        'slug' => $beach['slug'],
        'name' => $beach['name'],
        'town' => (string) $beach['municipality'],
        'url' => routeUrl('beach_detail', $lang, ['slug' => (string) $beach['slug']]),
        'image' => getBeachImageUrl($beach, 'medium'),
        'crossing' => $crossing,
        'accessUnconfirmed' => !empty($access['unconfirmed']),
        'accessLabel' => $accessLabel,
        'date' => $date,
        'dateText' => beachPlanDateText($date),
        'sunset' => $sunset,
        'travel' => beachPlanTravel($beach),
        'arrivalAction' => $arrival,
        // Plain lines for the take-away copy.
        'arrival' => array_values(array_filter([
            $accessLabel !== '' ? __('planner.access') . ': ' . $accessLabel : '',
            !empty($access['unconfirmed']) ? __('planner.access_unconfirmed') : '',
            $crossing !== '' ? __('planner.crossing_' . $crossing) : '',
            $arrival['note'],
            $parking !== '' ? __('planner.parking') . ': ' . $parking : __('planner.parking_unknown'),
            $arrival['kind'] !== 'instructions' ? $arrival['label'] . ': ' . $arrival['url'] : '',
        ])),
        'parking' => $parking,
        'fees' => beachPlanFees($beach, $lang),
        'feeUnknown' => beachPlanFeeUnknown($beach),
        'backups' => $backups,
        'packing' => beachPlanPacking($beach),
        'forecast' => $forecast,
        'conditions' => array_values(array_filter(array_merge(
            $forecast['lines'],
            [
                $forecast['updated'],
                $forecast['status'] === 'ready' ? '' : __('planner.weather_' . $forecast['status']),
                $sunset !== '' ? __('planner.sunset', ['time' => date('g:i A', strtotime($sunset))]) : '',
                __('planner.check_official') . ': ' . BEACH_PLAN_NWS_URL,
            ]
        ))),
    ];
}

/** The signed-in visitor's favourites, newest first. */
function beachPlanAccountSaves(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE || !isAuthenticated()) {
        return [];
    }
    $ids = query(
        "SELECT b.id FROM beaches b INNER JOIN user_favorites uf ON b.id = uf.beach_id
         WHERE uf.user_id = :user AND b.publish_status = 'published'
         ORDER BY uf.created_at DESC LIMIT " . BEACH_PLAN_MAX_SHELF,
        [':user' => $_SESSION['user_id']]
    ) ?: [];
    return beachPlanLoad(array_column($ids, 'id'));
}

/** Shelf rows as HTML; the planner page and /api/beach-plan.php share it. */
function beachPlanShelfHtml(array $beaches, string $lang, string $source): string
{
    ob_start();
    foreach ($beaches as $shelfBeach) {
        include APP_ROOT . '/components/planner/shelf-item.php';
    }
    return (string) ob_get_clean();
}

function beachPlanDetailHtml(array $facts, string $lang, array $params): string
{
    ob_start();
    include APP_ROOT . '/components/planner/plan.php';
    return (string) ob_get_clean();
}
