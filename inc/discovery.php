<?php
/**
 * Homepage and map discovery: one filter state, one way to filter, sort,
 * suggest and draw a beach card.
 *
 * public/assets/js/discovery-core.js holds the same rules for the browser, so
 * the server-rendered page and every later change agree. Change both together;
 * scripts/test-discovery.php compares their output on the whole directory.
 *
 * State keys and their URL parameters (defaults are left out of the URL):
 *   q, tags, region, municipality, base, max, need, sort, n (cards shown), view
 * A visitor's precise location is never part of this state.
 */

if (defined('DISCOVERY_INCLUDED')) {
    return;
}
define('DISCOVERY_INCLUDED', true);

require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/beach_facts.php';
require_once __DIR__ . '/beach_score.php';
require_once __DIR__ . '/island_chart.php';
require_once __DIR__ . '/travel.php';

const DISCOVERY_FIRST = 9;   // cards on the first page
const DISCOVERY_STEP = 12;   // cards added by "show more"
const DISCOVERY_REGIONS = ['metro', 'north', 'west', 'south', 'east', 'cays'];
const DISCOVERY_SORTS = ['score', 'rating', 'calm', 'crowd', 'closest'];
const DISCOVERY_MAX = [30, 60, 90, 120];
/** Must-have key => [compact code in the row, amenity key in the record]. */
const DISCOVERY_NEEDS = [
    'restrooms' => ['r', 'restrooms'],
    'parking' => ['p', 'parking'],
    'lifeguard' => ['l', 'lifeguard'],
    'showers' => ['s', 'showers'],
    'food' => ['f', 'food'],
    'shade' => ['h', 'shade-structures'],
];
const DISCOVERY_FACT_ORDER = ['p', 'r', 's', 'l', 'f', 'h'];
/** Positions in a row's score list. */
const DISCOVERY_CALM = 0;
const DISCOVERY_SNORKEL = 1;
const DISCOVERY_QUIET = 2;
const DISCOVERY_FAMILY = 3;
/** Minutes a visitor is likely to accept when they set no limit of their own. */
const DISCOVERY_NEARBY_MINUTES = 90;

/* ---------------------------------------------------------------- state -- */

/** @return array{q:string,tags:array,region:string,municipality:string,base:string,max:int,need:array,sort:string,n:int,view:string} */
function discoveryDefaults(): array
{
    return [
        'q' => '', 'tags' => [], 'region' => '', 'municipality' => '', 'base' => '',
        'max' => 0, 'need' => [], 'sort' => 'score', 'n' => DISCOVERY_FIRST, 'view' => 'list',
    ];
}

/** Comma lists, tags[]= arrays and repeated values all mean the same thing. */
function discoveryList($raw): array
{
    $out = [];
    foreach ((array) $raw as $value) {
        if (!is_scalar($value)) {
            continue;
        }
        foreach (explode(',', (string) $value) as $part) {
            $part = trim($part);
            if ($part !== '' && !in_array($part, $out, true)) {
                $out[] = $part;
            }
        }
    }
    return $out;
}

/** Read state from query parameters, including the ones older links use. */
function discoveryState(array $input): array
{
    $st = discoveryDefaults();
    $text = static fn(string $key): string => is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';

    $st['q'] = trim(mb_substr($text('q'), 0, 80));
    $tags = array_merge(discoveryList($input['tags'] ?? []), discoveryList($input['activity'] ?? []));

    $region = $text('region');
    if (in_array($region, DISCOVERY_REGIONS, true)) {
        $st['region'] = $region;
    }
    $municipality = $text('municipality');
    foreach ($municipality === '' ? [] : MUNICIPALITIES as $known) {
        if (foldAccentsLower($known) === foldAccentsLower($municipality)) {
            $st['municipality'] = $known;
        }
    }
    if (isset(travelBases()[$text('base')])) {
        $st['base'] = $text('base');
    }
    if ($st['base'] !== '' && in_array((int) $text('max'), DISCOVERY_MAX, true)) {
        $st['max'] = (int) $text('max');
    }

    $need = array_merge(discoveryList($input['need'] ?? []), discoveryList($input['amenities'] ?? []));
    if (in_array($text('has_lifeguard'), ['1', 'true'], true)) {
        $need[] = 'lifeguard';
    }
    $need = array_map(
        static fn(string $n): string => ['lifeguards' => 'lifeguard', 'shade-structures' => 'shade'][$n] ?? $n,
        $need
    );

    // Collection links that reach the homepage carry a tag, a town or a place.
    $collection = $text('collection');
    if ($collection === '' && $text('near') === 'san-juan') {
        $collection = 'beaches-near-san-juan';
    }
    if ($collection !== '') {
        require_once __DIR__ . '/collection_query.php';
        $context = isValidCollectionKey($collection) ? getCollectionContext($collection) : [];
        if (!empty($context['context_tag'])) {
            $tags[] = $context['context_tag'];
        }
        if (count($context['municipalities'] ?? []) === 1 && $st['municipality'] === '') {
            $st['municipality'] = $context['municipalities'][0];
        }
        if (($context['key'] ?? '') === 'beaches-near-san-juan' && $st['base'] === '') {
            $st['base'] = 'san-juan';
            $st['max'] = 60;
            $st['sort'] = 'closest';
        }
    }

    $st['tags'] = array_values(array_unique(array_filter($tags, 'isValidTag')));
    $st['need'] = array_values(array_intersect(array_keys(DISCOVERY_NEEDS), $need));

    $sort = $text('sort');
    if (in_array($sort, DISCOVERY_SORTS, true)) {
        $st['sort'] = $sort;
    }
    if ($st['sort'] === 'closest' && $st['base'] === '') {
        $st['sort'] = 'score';
    }
    $st['n'] = max(DISCOVERY_FIRST, min(999, (int) $text('n')));
    if ($text('view') === 'map') {
        $st['view'] = 'map';
    }
    return $st;
}

/** The canonical query string for a state, without "?". Empty for the plain page. */
function discoveryQuery(array $st): string
{
    $list = static fn(array $values): string => implode(',', array_map('rawurlencode', $values));
    $pairs = [
        'q' => rawurlencode($st['q']),
        'tags' => $list($st['tags']),
        'region' => $st['region'],
        'municipality' => rawurlencode($st['municipality']),
        'base' => $st['base'],
        'max' => $st['base'] !== '' && $st['max'] ? (string) $st['max'] : '',
        'need' => $list($st['need']),
        'sort' => $st['sort'] === 'score' ? '' : $st['sort'],
        'n' => $st['n'] > DISCOVERY_FIRST ? (string) $st['n'] : '',
        'view' => $st['view'] === 'map' ? 'map' : '',
    ];
    $out = [];
    foreach ($pairs as $key => $value) {
        if ($value !== '') {
            $out[] = $key . '=' . $value;
        }
    }
    return implode('&', $out);
}

/** Homepage URL for a state; keeps the ?design= preview switch when present. */
function discoveryUrl(array $st, string $lang, array $change = []): string
{
    $query = discoveryQuery(array_merge($st, $change));
    $design = $_GET['design'] ?? '';
    if (in_array($design, ['classic', 'redesign'], true)) {
        $query .= ($query === '' ? '' : '&') . 'design=' . $design;
    }
    return routeUrl('home', $lang) . ($query === '' ? '' : '?' . $query);
}

/** Filters in force, in the order they are shown: [[key, value], ...]. */
function discoveryActive(array $st): array
{
    $out = [];
    foreach (['region', 'municipality', 'base', 'max'] as $key) {
        if ($st[$key]) {
            $out[] = [$key, $st[$key]];
        }
    }
    foreach (['tags', 'need'] as $key) {
        foreach ($st[$key] as $value) {
            $out[] = [$key, $value];
        }
    }
    if ($st['q'] !== '') {
        $out[] = ['q', $st['q']];
    }
    return $out;
}

/** The state after removing one filter. Removing the base also drops what needs it. */
function discoveryWithout(array $st, string $key, $value): array
{
    if ($key === 'tags' || $key === 'need') {
        $st[$key] = array_values(array_diff($st[$key], [$value]));
    } else {
        $st[$key] = discoveryDefaults()[$key];
    }
    if ($st['base'] === '') {
        $st['max'] = 0;
        if ($st['sort'] === 'closest') {
            $st['sort'] = 'score';
        }
    }
    $st['n'] = DISCOVERY_FIRST;
    return $st;
}

/** Every filter off; sort order and view stay as the visitor left them. */
function discoveryCleared(array $st): array
{
    return array_merge(discoveryDefaults(), [
        'sort' => $st['sort'] === 'closest' ? 'score' : $st['sort'],
        'view' => $st['view'],
    ]);
}

/* ----------------------------------------------------------------- data -- */

/**
 * Every published beach as a compact row, best Beach Score first:
 *   id, n name, slug, m municipality, rg region, img, sc score, rt rating,
 *   rc review count, water, crowd, s [calm, snorkel, quiet, family, facilities],
 *   t tags, f listed facility codes, ac boat|walk|road, is island to cross to,
 *   al other names (folded), lat, lng. Empty values are left out of ac, is, al.
 */
function discoveryRows(): array
{
    $rows = query(
        "SELECT id, slug, name, municipality, cover_image, surf, sargassum, access_label,
                google_rating, avg_user_rating, google_review_count, user_review_count,
                safe_for_children, has_lifeguard, lat, lng
         FROM beaches
         WHERE publish_status = 'published' AND (location_type = 'beach' OR location_type IS NULL)"
    ) ?: [];
    attachBeachMetadata($rows);

    $aliases = [];
    foreach (query('SELECT beach_id, alias FROM beach_aliases') ?: [] as $row) {
        $aliases[$row['beach_id']][] = discoveryFold($row['alias']);
    }

    $out = [];
    foreach ($rows as $b) {
        // has_lifeguard was never part of the ranking here; leave the order alone.
        $score = computeBeachScore(array_diff_key($b, ['has_lifeguard' => 1]), $b['tags'] ?? [], $b['amenities'] ?? []);
        $bars = array_column($score['bars'], 1);
        $surf = strtolower((string) ($b['surf'] ?? ''));
        $access = beachAccessProfile($b);
        $google = (float) ($b['google_rating'] ?? 0);
        $codes = '';
        foreach (DISCOVERY_NEEDS as [$code, $amenity]) {
            if (beachAmenityStatus($b, $amenity) === BEACH_FACT_LISTED) {
                $codes .= $code;
            }
        }
        $row = [
            'id' => (string) $b['id'], 'n' => $b['name'], 'slug' => $b['slug'], 'm' => $b['municipality'],
            'rg' => islandRegionForMunicipality($b['municipality'] ?? ''),
            'img' => getBeachImageUrl($b, 'medium'),
            'sc' => $score['overall'],
            // Rating and count come from the same source, so they belong together.
            'rt' => round($google > 0 ? $google : (float) ($b['avg_user_rating'] ?? 0), 1),
            'rc' => $google > 0 ? (int) ($b['google_review_count'] ?? 0) : 0,
            'water' => $surf, // '' when not recorded; never assume calm
            'crowd' => $bars[DISCOVERY_QUIET] >= 74 ? 'low' : ($bars[DISCOVERY_QUIET] >= 45 ? 'med' : 'high'),
            's' => $bars, 't' => array_values($b['tags'] ?? []), 'f' => $codes,
            'lat' => (float) ($b['lat'] ?? 0), 'lng' => (float) ($b['lng'] ?? 0),
        ];
        if ($access['mode'] !== 'road' || trim((string) ($b['access_label'] ?? '')) !== '') {
            $row['ac'] = $access['mode'];
        }
        if ($access['island'] !== null) {
            $row['is'] = $access['island'];
        }
        if (!empty($aliases[$b['id']])) {
            $row['al'] = implode(' | ', $aliases[$b['id']]);
        }
        $out[] = $row;
    }
    usort($out, static fn($a, $b) => $b['sc'] <=> $a['sc']);
    return $out;
}

/** Lowercase without accents, for matching only. */
function discoveryFold(string $text): string
{
    return foldAccentsLower((string) preg_replace('/\p{Mn}+/u', '', $text));
}

function discoveryTravel(array $b, string $base): array
{
    static $memo = [];
    return $memo[$base . '|' . $b['id']] ??= travelEstimate($base, [
        'lat' => $b['lat'], 'lng' => $b['lng'],
        'municipality' => $b['is'] ?? '',
        'access_label' => ($b['ac'] ?? '') === 'boat' ? 'Boat only' : '',
    ]);
}

/* --------------------------------------------------- filter, sort, picks -- */

function discoveryMatches(array $b, array $st): bool
{
    if ($st['region'] !== '' && ($b['rg'] ?? '') !== $st['region']) {
        return false;
    }
    if ($st['municipality'] !== '' && discoveryFold((string) $b['m']) !== discoveryFold($st['municipality'])) {
        return false;
    }
    if (array_diff($st['tags'], $b['t'])) {
        return false;
    }
    foreach ($st['need'] as $need) {
        if (!str_contains($b['f'], DISCOVERY_NEEDS[$need][0])) {
            return false;
        }
    }
    if ($st['q'] !== '') {
        $haystack = discoveryFold($b['n'] . ' ' . $b['m']) . ' ' . ($b['al'] ?? '');
        foreach (preg_split('/\s+/', discoveryFold($st['q']), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (!str_contains($haystack, $word)) {
                return false;
            }
        }
    }
    if ($st['base'] !== '' && $st['max']) {
        $travel = discoveryTravel($b, $st['base']);
        return $travel['kind'] === 'drive' && $travel['max'] <= $st['max'];
    }
    return true;
}

/** Nearest first: drives by their upper estimate, then crossings, then unknowns. */
function discoveryNearness(array $b, string $base): array
{
    $travel = discoveryTravel($b, $base);
    return [['drive' => 0, 'crossing' => 1, 'unknown' => 2][$travel['kind']], $travel['max'] ?? 0, $travel['miles'] ?? 0];
}

/** Matching rows in the chosen order. */
function discoveryResults(array $rows, array $st): array
{
    $list = array_values(array_filter($rows, static fn($b) => discoveryMatches($b, $st)));
    $sort = $st['sort'];
    usort($list, static function ($a, $b) use ($sort, $st) {
        return match ($sort) {
            'rating' => [$b['rt'], $b['rc']] <=> [$a['rt'], $a['rc']],
            'calm' => $b['s'][DISCOVERY_CALM] <=> $a['s'][DISCOVERY_CALM],
            'crowd' => $b['s'][DISCOVERY_QUIET] <=> $a['s'][DISCOVERY_QUIET],
            'closest' => discoveryNearness($a, $st['base']) <=> discoveryNearness($b, $st['base']),
            default => $b['sc'] <=> $a['sc'],
        };
    });
    return $list;
}

/** For an empty result: the single filter whose removal brings back the most beaches. */
function discoveryDrop(array $rows, array $st): ?array
{
    $best = null;
    foreach (discoveryActive($st) as [$key, $value]) {
        $without = discoveryWithout($st, $key, $value);
        $count = count(array_filter($rows, static fn($b) => discoveryMatches($b, $without)));
        if ($count > ($best['count'] ?? 0)) {
            $best = ['key' => $key, 'value' => $value, 'count' => $count];
        }
    }
    return $best;
}

/** Beaches a visitor could reasonably reach from their base; everything when none is set. */
function discoveryReachable(array $list, array $st): array
{
    if ($st['base'] === '') {
        return $list;
    }
    $drives = array_values(array_filter($list, static fn($b) => discoveryTravel($b, $st['base'])['kind'] === 'drive'));
    $limit = $st['max'] ?: DISCOVERY_NEARBY_MINUTES;
    $near = array_values(array_filter($drives, static fn($b) => discoveryTravel($b, $st['base'])['max'] <= $limit));
    return $near ?: ($drives ?: $list);
}

/** "Best picks" rows: [[score position, row], ...], only where the score is genuinely good. */
function discoveryToday(array $list, array $st): array
{
    $pool = discoveryReachable($list, $st);
    $picks = $used = [];
    foreach ([DISCOVERY_CALM, DISCOVERY_FAMILY, DISCOVERY_SNORKEL] as $metric) {
        $top = null;
        foreach ($pool as $b) {
            if (!in_array($b['id'], $used, true) && $b['s'][$metric] >= 60
                && ($top === null || [$b['s'][$metric], $b['sc']] > [$top['s'][$metric], $top['sc']])) {
                $top = $b;
            }
        }
        if ($top !== null) {
            $picks[] = [$metric, $top];
            $used[] = $top['id'];
        }
    }
    return $picks;
}

/**
 * Up to three different suggestions once a base or a must-have is set. A slot
 * the data cannot support is left out, and each reason is a code with its
 * arguments so PHP and the browser word it alike.
 *
 * @return array<array{slot:string,id:string,why:array,but:array}>
 */
function discoveryPicks(array $list, array $st): array
{
    if (!$list || ($st['base'] === '' && !$st['need'])) {
        return [];
    }
    $pool = discoveryReachable($list, $st);
    usort($pool, static fn($a, $b) => $b['sc'] <=> $a['sc']);
    $best = $pool[0];

    $within = 0;
    $closest = null;
    if ($st['base'] !== '') {
        $travel = discoveryTravel($best, $st['base']);
        $limit = $st['max'] ?: DISCOVERY_NEARBY_MINUTES;
        $within = $travel['kind'] === 'drive' && $travel['max'] <= $limit ? $limit : 0;
        $byDistance = $pool;
        usort($byDistance, static fn($a, $b) => discoveryNearness($a, $st['base']) <=> discoveryNearness($b, $st['base']));
        if (discoveryTravel($byDistance[0], $st['base'])['kind'] === 'drive') {
            $closest = $byDistance[0];
        }
    }

    $slots = [];
    if (count($pool) === 1) {
        $why = count($list) === 1 ? ['only'] : ($within ? ['onlywithin', $within] : ['onlydrive']);
    } else {
        $why = $within ? ['within', count($pool), $within] : ['rank', count($pool)];
    }
    $slots[] = [$closest && $closest['id'] === $best['id'] ? 'both' : 'best', $best, [$why]];
    if ($closest && $closest['id'] !== $best['id']) {
        $slots[] = ['closest', $closest, [['nearest', $st['base']]]];
    }
    $towns = array_map(static fn($slot) => $slot[1]['m'], $slots);
    foreach ($pool as $b) {
        if (!in_array($b['m'], $towns, true)) {
            $slots[] = ['backup', $b, [['elsewhere', $b['m'], $best['m']]]];
            break;
        }
    }

    return array_map(static fn($slot) => [
        'slot' => $slot[0],
        'id' => $slot[1]['id'],
        'why' => $slot[2],
        'but' => discoveryTradeoffs($slot[1], $best, $closest, $st),
    ], $slots);
}

/** At most two honest drawbacks of a pick, strongest first. */
function discoveryTradeoffs(array $b, array $best, ?array $closest, array $st): array
{
    $out = [];
    if ($st['base'] !== '') {
        $travel = discoveryTravel($b, $st['base']);
        if ($travel['kind'] === 'crossing') {
            $out[] = ['crossing'];
        } elseif ($closest && $travel['kind'] === 'drive'
            && $travel['max'] - discoveryTravel($closest, $st['base'])['max'] >= 15) {
            $out[] = ['farther', $closest['n']];
        }
    }
    if ($best['sc'] - $b['sc'] >= 5) {
        $out[] = ['lower', $best['n']];
    }
    if (!$b['rt']) {
        $out[] = ['norating'];
    } elseif ($b['rc'] > 0 && $b['rc'] < 25) {
        $out[] = ['fewreviews', $b['rc']];
    }
    $gaps = array_values(array_filter(['p', 'r', 'l'], static fn($code) => !str_contains($b['f'], $code)));
    if ($gaps) {
        $out[] = ['gaps', implode('', $gaps)];
    }
    return array_slice($out, 0, 2);
}

/* ---------------------------------------------------------------- words -- */

/**
 * What the renderers need besides a beach and the state. The browser gets the
 * same strings through window.RD_CFG.
 */
function discoveryContext(string $lang, array $favs = []): array
{
    $words = array_replace_recursive(loadEnglishTranslations()['discovery'] ?? [], loadTranslations()['discovery'] ?? []);
    foreach (TAGS as $tag) {
        $words['tag'][$tag] = getTagLabel($tag);
    }
    return [
        'i18n' => $words,
        'prefix' => $lang === 'es' ? '/es/playa/' : '/beach/',
        'planner' => routeUrl('planner', $lang),
        'favs' => $favs,
        'url' => static fn(array $st): string => discoveryUrl($st, $lang),
    ];
}

function discoverySay(string $template, array $values = []): string
{
    $map = [];
    foreach ($values as $key => $value) {
        $map[':' . $key] = (string) $value;
    }
    return strtr($template, $map);
}

/** What a filter is called on its chip. */
function discoveryChipLabel(string $key, $value, array $ctx): string
{
    $t = $ctx['i18n'];
    return match ($key) {
        'region' => $t['region'][$value],
        'base' => discoverySay($t['chip_base'], ['base' => travelBases()[$value]['name']]),
        'max' => discoverySay($t['chip_max'], ['min' => $value]),
        'tags' => $t['tag'][$value] ?? $value,
        'need' => $t['need'][$value],
        'q' => '“' . $value . '”',
        default => (string) $value,
    };
}

/** How a visitor gets there: an approximate drive when a base is set, else the access we have on record. */
function discoveryAccessText(array $b, array $st, array $ctx): string
{
    $t = $ctx['i18n'];
    $access = $b['ac'] ?? '';
    if ($access === 'boat') {
        return $t['boat_only'];
    }
    $parts = [];
    $travel = $st['base'] !== '' ? discoveryTravel($b, $st['base']) : ['kind' => 'none'];
    if ($travel['kind'] === 'drive') {
        $parts[] = discoverySay($t['drive_from'], ['min' => $travel['min'], 'max' => $travel['max'], 'base' => travelBases()[$st['base']]['name']]);
    } elseif (isset($b['is']) && $b['is'] !== $st['base']) {
        $parts[] = discoverySay($t['crossing_to'], ['place' => travelBases()[$b['is']]['name']]);
    } elseif ($travel['kind'] === 'crossing') {
        $parts[] = discoverySay($t['crossing_from'], ['place' => travelBases()[$st['base']]['name']]);
    }
    if ($access === 'walk') {
        $parts[] = $t['walk_in'];
    } elseif ($access === 'road' && !$parts) {
        $parts[] = $t['by_road'];
    }
    return implode(' · ', $parts);
}

/** "By boat only" / "Ferry or flight to Culebra" for a full beach row; '' when a road reaches it. */
function beachCrossingLabel(array $beach): string
{
    $access = beachAccessProfile($beach);
    if ($access['boat_only']) {
        return __('discovery.boat_only');
    }
    return $access['island'] !== null
        ? __('discovery.crossing_to', ['place' => travelBases()[$access['island']]['name']])
        : '';
}

function discoveryItems(string $codes, array $ctx): string
{
    $names = [];
    foreach (DISCOVERY_FACT_ORDER as $code) {
        if (str_contains($codes, $code)) {
            $names[] = $ctx['i18n']['fact'][$code];
        }
    }
    return implode(', ', $names);
}

function discoveryFacilitiesText(array $b, array $ctx): string
{
    return $b['f'] === ''
        ? $ctx['i18n']['not_listed']
        : discoverySay($ctx['i18n']['listed'], ['items' => discoveryItems($b['f'], $ctx)]);
}

function discoveryReason(array $reason, array $ctx): string
{
    $t = $ctx['i18n'];
    return match ($reason[0]) {
        'only' => $t['why_only'],
        'onlywithin' => discoverySay($t['why_only_within'], ['min' => $reason[1]]),
        'onlydrive' => $t['why_only_drive'],
        'rank' => discoverySay($t['why_rank'], ['count' => $reason[1]]),
        'within' => discoverySay($t['why_rank_within'], ['count' => $reason[1], 'min' => $reason[2]]),
        'nearest' => discoverySay($t['why_nearest'], ['base' => travelBases()[$reason[1]]['name']]),
        'elsewhere' => discoverySay($t['why_elsewhere'], ['place' => $reason[1], 'other' => $reason[2]]),
        'farther' => discoverySay($t['but_farther'], ['name' => $reason[1]]),
        'lower' => discoverySay($t['but_lower'], ['name' => $reason[1]]),
        'crossing' => $t['but_crossing'],
        'norating' => $t['but_norating'],
        'fewreviews' => discoverySay($t['but_fewreviews'], ['count' => $reason[1]]),
        'gaps' => discoverySay($t['but_gaps'], ['items' => discoveryItems($reason[1], $ctx)]),
    };
}

/* --------------------------------------------------------------- markup -- */
/* Each function below has a twin of the same shape in discovery-core.js. */

function discoveryTile(array $b, int $rank, array $st, array $ctx): string
{
    $t = $ctx['i18n'];
    $name = h($b['n']);
    $id = h($b['id']);
    $rating = '';
    if ($b['rt']) {
        $rating = '<span class="bt-score-mini">⭐ ' . number_format($b['rt'], 1)
            . ($b['rc'] ? ' <small>(' . number_format($b['rc']) . '<span class="sr-only"> ' . h($t['reviews']) . '</span>)</small>' : '')
            . '</span>';
    }
    $access = discoveryAccessText($b, $st, $ctx);
    $saved = in_array($b['id'], $ctx['favs'], true);
    return '<div class="btile">'
        . '<a class="btile-link" href="' . h($ctx['prefix'] . $b['slug']) . '">'
        . '<div class="btile-shot"><div class="btile-photo" style="background-image:url(\'' . h($b['img']) . '\')"></div><div class="btile-grad"></div>'
        . '<div class="btile-rest"><div class="bt-top"><span class="bt-rank">' . $rank . '</span>' . $rating . '</div>'
        . '<div class="bt-name">' . $name . '</div><div class="bt-muni">' . h($b['m']) . '</div>'
        . '<div class="bt-rest-stats">' . ($b['water'] === '' ? '' : '<span>🌊 ' . h($t['water'][$b['water']] ?? $b['water']) . '</span>') . '<span>👥 ' . h($t['crowd'][$b['crowd']] ?? $b['crowd']) . '</span></div></div></div>'
        . '<div class="bt-facts">' . ($access !== '' ? '<b>' . h($access) . '</b>' : '') . '<span>' . h(discoveryFacilitiesText($b, $ctx)) . '</span></div></a>'
        . '<button class="bt-fav' . ($saved ? ' on' : '') . '" type="button" data-id="' . $id . '" aria-pressed="' . ($saved ? 'true' : 'false')
        . '" aria-label="' . h(discoverySay($t[$saved ? 'saved' : 'save'], ['name' => $b['n']])) . '">' . ($saved ? '♥' : '♡') . '</button>'
        . '<button class="bt-cmp" type="button" data-id="' . $id . '" aria-pressed="false" aria-label="' . h(discoverySay($t['compare_add'], ['name' => $b['n']])) . '">' . h($t['compare']) . '</button></div>';
}

/** Removable chips for the filters in force, or an empty string. */
function discoveryChips(array $st, array $ctx): string
{
    $out = '';
    foreach (discoveryActive($st) as [$key, $value]) {
        $label = discoveryChipLabel($key, $value, $ctx);
        $out .= '<a class="rd-x" href="' . h($ctx['url'](discoveryWithout($st, $key, $value))) . '" data-key="' . h($key) . '" data-value="' . h((string) $value)
            . '" aria-label="' . h(discoverySay($ctx['i18n']['remove'], ['label' => $label])) . '">' . h($label) . '</a>';
    }
    return $out === '' ? '' : $out . '<a class="rd-x-all" href="' . h($ctx['url'](discoveryCleared($st))) . '" data-key="all">' . h($ctx['i18n']['clear_all']) . '</a>';
}

/** Shown in place of cards when nothing matches. */
function discoveryEmpty(array $rows, array $st, array $ctx): string
{
    $t = $ctx['i18n'];
    $out = '<div class="rd-none"><p>' . h($t['none']) . '</p>';
    $drop = discoveryDrop($rows, $st);
    if ($drop) {
        $label = discoveryChipLabel($drop['key'], $drop['value'], $ctx);
        $out .= '<a class="rd-x" href="' . h($ctx['url'](discoveryWithout($st, $drop['key'], $drop['value']))) . '" data-key="' . h($drop['key']) . '" data-value="' . h((string) $drop['value'])
            . '">' . h(discoverySay($t['drop'], ['label' => $label, 'count' => number_format($drop['count'])])) . '</a>';
    }
    return $out . '<a class="rd-x-all" href="' . h($ctx['url'](discoveryCleared($st))) . '" data-key="all">' . h($t['none_reset']) . '</a></div>';
}

/** The best fit / closest / backup row, or an empty string. */
function discoveryPicksHtml(array $list, array $st, array $ctx): string
{
    $t = $ctx['i18n'];
    $byId = array_column($list, null, 'id');
    $cards = '';
    foreach (discoveryPicks($list, $st) as $pick) {
        $b = $byId[$pick['id']];
        $say = static fn($r) => discoveryReason($r, $ctx);
        $access = discoveryAccessText($b, $st, $ctx);
        $cards .= '<li class="rd-pick"><div class="ph" style="background-image:url(\'' . h($b['img']) . '\')"></div><div class="rd-pick-copy">'
            . '<b>' . h($t['pick_' . $pick['slot']]) . '</b>'
            . '<a class="rd-pick-name" href="' . h($ctx['prefix'] . $b['slug']) . '">' . h($b['n']) . '</a>'
            . '<small>' . h($b['m']) . ($b['rt'] ? ' · ⭐ ' . number_format($b['rt'], 1) . ($b['rc'] ? ' (' . number_format($b['rc']) . ')' : '') : '') . '</small>'
            . '<p class="why">' . h(implode(' · ', array_filter(array_merge(array_map($say, $pick['why']), [$access])))) . '</p>'
            . ($pick['but'] ? '<p class="but">' . h(implode(' · ', array_map($say, $pick['but']))) . '</p>' : '')
            . '<a class="rd-pick-plan" href="' . h($ctx['planner'] . '?beach=' . rawurlencode($b['slug']) . ($st['base'] !== '' ? '&from=' . $st['base'] : '')) . '" aria-label="' . h($t['plan_here'] . ': ' . $b['n']) . '">' . h($t['plan_here']) . '</a></div></li>';
    }
    return $cards === '' ? '' : '<h3>' . h($t['picks']) . '</h3><ul>' . $cards . '</ul>';
}

/** Rows of the "best picks" card. */
function discoveryTodayHtml(array $list, array $st, array $ctx): string
{
    $t = $ctx['i18n'];
    $out = '';
    foreach (discoveryToday($list, $st) as [$metric, $b]) {
        $out .= '<a class="today-pick" href="' . h($ctx['prefix'] . $b['slug']) . '"><span class="pick-score">' . $b['s'][$metric] . '</span>'
            . '<span class="pick-copy"><b>' . h($t['today'][$metric][0]) . '</b><strong>' . h($b['n']) . '</strong><small>' . h($b['m'] . ' · ' . $t['today'][$metric][1]) . '</small></span></a>';
    }
    return $out === '' ? '<p class="today-read">' . h($t['today_none']) . '</p>' : $out;
}

/** One row of the list beside the map. */
function discoveryMapRow(array $b, int $rank, array $st, array $ctx): string
{
    $access = discoveryAccessText($b, $st, $ctx);
    return '<a class="map-result" href="' . h($ctx['prefix'] . $b['slug']) . '" data-id="' . h($b['id']) . '"><span class="map-result-rank">' . $rank . '</span>'
        . '<span class="map-result-copy"><b>' . h($b['n']) . '</b><small>' . h($b['m'])
        . ($b['rt'] ? ' · ★ ' . number_format($b['rt'], 1) . ($b['rc'] ? ' (' . number_format($b['rc']) . ')' : '') : '') . '</small>'
        . ($access !== '' ? '<small class="how">' . h($access) . '</small>' : '') . '</span></a>';
}
