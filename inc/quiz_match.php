<?php
/**
 * Beach quiz matching, kept free of HTTP and SQL so it can be tested.
 *
 * The region, the required facilities and the activity are constraints: a beach
 * that misses one is a "near" match with the reason spelled out, and it always
 * ranks after every exact match. The rest (group, crowd) only orders results.
 *
 * Reasons are stored as [copy key, params] pairs so a saved result reads in the
 * language of whoever opens it.
 */
require_once __DIR__ . '/beach_facts.php';

/**
 * Quiz regions, as the quiz describes them to visitors. Names are compared
 * without accents ("Loiza" in the database, "Loíza" here). Cabo Rojo and Río
 * Grande sit on two coasts and the quiz offers them under both.
 */
const QUIZ_REGION_MUNICIPALITIES = [
    'san_juan' => ['San Juan', 'Carolina', 'Loíza', 'Río Grande', 'Cataño', 'Toa Baja', 'Dorado'],
    'west' => ['Rincón', 'Aguadilla', 'Isabela', 'Aguada', 'Mayagüez', 'Añasco', 'Cabo Rojo', 'Arecibo', 'Hatillo', 'Quebradillas', 'Camuy', 'Manatí', 'Barceloneta'],
    'east' => ['Fajardo', 'Luquillo', 'Río Grande', 'Ceiba', 'Naguabo', 'Humacao', 'Yabucoa', 'Maunabo', 'Patillas'],
    'south' => ['Ponce', 'Guánica', 'Lajas', 'Peñuelas', 'Juana Díaz', 'Santa Isabel', 'Salinas', 'Guayama', 'Arroyo', 'Guayanilla', 'Yauco', 'Cabo Rojo'],
    'islands' => ['Vieques', 'Culebra'],
];

/** Quiz facility => amenity key. */
const QUIZ_FACILITY_AMENITIES = [
    'restrooms' => 'restrooms',
    'parking' => 'parking',
    'food' => 'food',
    'lifeguard' => 'lifeguard',
    'shade' => 'shade-structures',
];

/** Activity => tags that support it. "relaxing" suits any beach. */
const QUIZ_ACTIVITY_TAGS = [
    'swimming' => ['swimming', 'calm-waters'],
    'surfing' => ['surfing'],
    'snorkeling' => ['snorkeling'],
];

/** A near miss never scores higher than this. */
const QUIZ_NEAR_SCORE_CAP = 89;
const QUIZ_MAX_RESULTS = 8;
/** Show near misses only to bring a short list up to this many. */
const QUIZ_MIN_RESULTS = 5;

/** Keep only answers the quiz offers; anything else is "no preference". */
function quizNormalizeAnswers(array $input): array
{
    $pick = static fn(string $key, array $allowed): string
        => in_array($input[$key] ?? null, $allowed, true) ? $input[$key] : '';
    $facilities = array_values(array_unique(array_filter(
        (array) ($input['facilities'] ?? []),
        static fn($facility): bool => is_string($facility) && isset(QUIZ_FACILITY_AMENITIES[$facility])
    )));

    return [
        'activity' => $pick('activity', ['swimming', 'surfing', 'snorkeling', 'relaxing']),
        'group' => $pick('group', ['solo', 'couple', 'family', 'friends']),
        'facilities' => $facilities,
        'crowd' => $pick('crowd', ['popular', 'moderate', 'secluded']),
        'location' => $pick('location', [...array_keys(QUIZ_REGION_MUNICIPALITIES), 'anywhere']),
    ];
}

/** Whether a municipality belongs to a quiz region, ignoring accents. */
function quizInRegion(string $municipality, string $region): bool
{
    $names = QUIZ_REGION_MUNICIPALITIES[$region] ?? null;
    return $names === null
        || in_array(foldAccentsLower(trim($municipality)), array_map('foldAccentsLower', $names), true);
}

/**
 * Score one beach against normalized answers.
 *
 * @return array{type:string,score:int,reasons:list<array>,misses:list<array>,region_ok:bool}
 */
function quizScoreBeach(array $beach, array $answers): array
{
    $tags = (array) ($beach['tags'] ?? []);
    $has = static fn(string ...$any): bool => array_intersect($any, $tags) !== [];
    $surf = strtolower((string) ($beach['surf'] ?? ''));
    $reasons = [];
    $misses = [];

    // Activity (30)
    $points = 0;
    switch ($answers['activity']) {
        case 'swimming':
            $points = ($has('calm-waters') ? 20 : 0) + ($has('swimming') ? 10 : 0) + ($has('family-friendly') ? 5 : 0)
                - (str_contains($surf, 'high') || str_contains($surf, 'rough') ? 15 : 0);
            break;
        case 'surfing':
            $points = ($has('surfing') ? 25 : 0) - ($has('calm-waters') ? 10 : 0)
                + (str_contains($surf, 'moderate') || str_contains($surf, 'medium') || str_contains($surf, 'high') ? 10 : 0);
            break;
        case 'snorkeling':
            $points = ($has('snorkeling') ? 25 : 0) + ($has('diving') ? 5 : 0) + ($has('calm-waters') ? 5 : 0);
            break;
        case 'relaxing':
            $points = ($has('scenic') ? 15 : 0) + ($has('calm-waters') ? 10 : 0)
                + (beachAmenityStatus($beach, 'shade-structures') === BEACH_FACT_LISTED ? 5 : 0);
            break;
        default:
            $points = 30;
    }
    $score = max(0, min(30, $points));
    $needed = QUIZ_ACTIVITY_TAGS[$answers['activity']] ?? null;
    if ($needed !== null && !$has(...$needed)) {
        $misses[] = ['miss_activity', []];
    } elseif ($answers['activity'] === 'swimming' && $has('swimming')) {
        $reasons[] = ['reason_activity_swimming', []];
    } elseif (in_array($answers['activity'], ['surfing', 'snorkeling'], true)
        || ($answers['activity'] === 'relaxing' && $has('scenic'))) {
        $reasons[] = ['reason_activity_' . $answers['activity'], []];
    }
    if (in_array($answers['activity'], ['swimming', 'relaxing'], true) && $has('calm-waters')) {
        $reasons[] = ['reason_calm', []];
    }

    // Group (20)
    $points = match ($answers['group']) {
        'solo' => 10 + ($has('scenic') ? 5 : 0) + ($has('secluded') ? 5 : 0),
        'couple' => ($has('scenic') ? 10 : 0) + ($has('secluded') ? 10 : 0),
        'family' => ($has('family-friendly') ? 15 : 0) + (!empty($beach['safe_for_children']) ? 5 : 0),
        'friends' => ($has('popular') ? 10 : 0) + ($has('camping') ? 5 : 0)
            + (beachAmenityStatus($beach, 'food') === BEACH_FACT_LISTED ? 5 : 0),
        default => 20,
    };
    $score += min(20, $points);
    if ($answers['group'] === 'family' && $has('family-friendly')) {
        $reasons[] = ['reason_group_family', []];
    } elseif ($answers['group'] === 'couple' && $has('scenic') && $answers['activity'] !== 'relaxing') {
        $reasons[] = ['reason_activity_relaxing', []];
    }

    // Region (10): a constraint, not a preference
    $regionOk = quizInRegion((string) ($beach['municipality'] ?? ''), $answers['location']);
    if ($regionOk) {
        $score += 10;
        if (isset(QUIZ_REGION_MUNICIPALITIES[$answers['location']])) {
            $reasons[] = ['reason_region', []];
        }
    } else {
        $misses[] = ['miss_region', [
            'region' => 'region_' . $answers['location'],
            'municipality' => (string) ($beach['municipality'] ?? ''),
        ]];
    }

    // Facilities (25): each one asked for must be listed. Missing and unknown
    // look the same in our records, so both are "not confirmed".
    $listed = 0;
    foreach ($answers['facilities'] as $facility) {
        if (beachAmenityStatus($beach, QUIZ_FACILITY_AMENITIES[$facility]) === BEACH_FACT_LISTED) {
            $listed++;
            $reasons[] = $facility === 'lifeguard'
                ? ['reason_facility_lifeguard', []]
                : ['reason_facility', ['facility' => 'facility_' . $facility]];
        } else {
            $misses[] = ['miss_facility', ['facility' => 'facility_' . $facility]];
        }
    }
    $score += $answers['facilities'] === [] ? 25 : (int) round($listed / count($answers['facilities']) * 25);

    // Crowd (15)
    $score += match ($answers['crowd']) {
        'popular' => $has('popular') ? 15 : 0,
        'moderate' => $has('popular', 'secluded') ? 8 : 15,
        'secluded' => $has('secluded') ? 15 : 0,
        default => 15,
    };
    if (in_array($answers['crowd'], ['popular', 'secluded'], true) && $has($answers['crowd'])) {
        $reasons[] = ['reason_crowd_' . $answers['crowd'], []];
    }

    return [
        'type' => $misses === [] ? 'exact' : 'near',
        'score' => $misses === [] ? $score : min($score, QUIZ_NEAR_SCORE_CAP),
        'reasons' => $reasons,
        'misses' => $misses,
        'region_ok' => $regionOk,
    ];
}

/**
 * Rank published beaches for normalized answers.
 *
 * @param list<array> $beaches rows with 'tags' and 'amenities'
 * @return array{matches:list<array{beach:array,match:array}>,exact_count:int}
 */
function quizMatch(array $beaches, array $answers): array
{
    $exact = [];
    $near = [];
    foreach ($beaches as $beach) {
        $item = ['beach' => $beach, 'match' => quizScoreBeach($beach, $answers)];
        if ($item['match']['type'] === 'exact') {
            $exact[] = $item;
        } else {
            $near[] = $item;
        }
    }

    $byScore = static fn(array $a, array $b): int => [
        $b['match']['score'], (float) ($b['beach']['google_rating'] ?? 0), (int) ($b['beach']['google_review_count'] ?? 0), $a['beach']['slug'],
    ] <=> [
        $a['match']['score'], (float) ($a['beach']['google_rating'] ?? 0), (int) ($a['beach']['google_review_count'] ?? 0), $b['beach']['slug'],
    ];
    usort($exact, $byScore);
    // In the chosen region first, then the fewest gaps.
    usort($near, static fn(array $a, array $b): int => [
        !$a['match']['region_ok'], count($a['match']['misses']),
    ] <=> [
        !$b['match']['region_ok'], count($b['match']['misses']),
    ] ?: $byScore($a, $b));

    $matches = quizSpread($exact, QUIZ_MAX_RESULTS);
    if (count($matches) < QUIZ_MIN_RESULTS) {
        $matches = [...$matches, ...quizSpread($near, QUIZ_MIN_RESULTS - count($matches))];
    }

    return ['matches' => $matches, 'exact_count' => count($exact)];
}

/** Take up to $limit items in order, preferring at most three per municipality. */
function quizSpread(array $items, int $limit): array
{
    $picked = [];
    $perTown = [];
    foreach ($items as $i => $item) {
        $town = foldAccentsLower((string) ($item['beach']['municipality'] ?? ''));
        if (count($picked) < $limit && ($perTown[$town] ?? 0) < 3) {
            $picked[$i] = $item;
            $perTown[$town] = ($perTown[$town] ?? 0) + 1;
        }
    }
    foreach ($items as $i => $item) {
        if (count($picked) >= $limit) {
            break;
        }
        $picked[$i] ??= $item;
    }
    ksort($picked);
    return array_values($picked);
}

/** Readable text for stored [key, params] pairs. Params that are copy keys are translated too. */
function quizReasonTexts(array $codes, string $lang): array
{
    $texts = [];
    foreach ($codes as $code) {
        if (!is_array($code) || !is_string($code[0] ?? null)) {
            continue;
        }
        $params = array_map(static fn($value): string => trustText((string) $value, $lang), (array) ($code[1] ?? []));
        $texts[] = trustText($code[0], $lang, $params);
    }
    return $texts;
}

/** The honest one-line summary above the results. */
function quizFoundText(int $exactCount, string $lang): string
{
    return match (true) {
        $exactCount === 0 => trustText('found_none', $lang),
        $exactCount === 1 => trustText('found_one', $lang),
        $exactCount < QUIZ_MIN_RESULTS => trustText('found_few', $lang, ['count' => $exactCount]),
        default => '',
    };
}

/**
 * One saved match as a results page or email shows it.
 *
 * Results saved before must-haves were checked have no match_type. When the
 * beach and the answers are still known they are checked now; otherwise they
 * keep their saved wording, minus claims our records cannot support, and are
 * labeled as older ("saved"), never as exact.
 *
 * @param ?array $beach the current record with tags and amenities, if any
 * @return array{type:string,score:int,reasons:list<string>,misses:list<string>}
 */
function quizSavedMatchView(array $match, string $lang, ?array $beach = null, array $answers = []): array
{
    $type = in_array($match['match_type'] ?? null, ['exact', 'near'], true) ? $match['match_type'] : 'saved';
    $reasonCodes = (array) ($match['reason_codes'] ?? []);
    $missCodes = (array) ($match['miss_codes'] ?? []);
    $score = max(0, min(100, (int) ($match['score'] ?? 0)));

    if ($type === 'saved' && $beach !== null && ($answers['location'] ?? '') !== '') {
        $scored = quizScoreBeach($beach, quizNormalizeAnswers($answers));
        [$type, $score, $reasonCodes, $missCodes] = [$scored['type'], $scored['score'], $scored['reasons'], $scored['misses']];
    }
    if ($type === 'saved') {
        $saved = array_filter((array) ($match['match_reasons'] ?? []), 'is_string');
        return ['type' => $type, 'score' => $score, 'reasons' => array_values(array_diff($saved, ['Lifeguard on duty', 'Easy parking'])), 'misses' => []];
    }

    return ['type' => $type, 'score' => $score, 'reasons' => quizReasonTexts($reasonCodes, $lang), 'misses' => quizReasonTexts($missCodes, $lang)];
}
