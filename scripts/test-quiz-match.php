<?php
declare(strict_types=1);

/**
 * Quiz matching: region, required facilities and activity are constraints, and
 * anything short of them is a labeled near miss. In-memory records only.
 *
 * Usage: php scripts/test-quiz-match.php
 */

require_once __DIR__ . '/../inc/quiz_match.php';

$checks = 0;
$failures = [];
$check = function (bool $ok, string $what) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures[] = $what;
    }
};

$beach = static fn(string $slug, string $town, array $amenities, array $tags, array $more = []): array => $more + [
    'id' => $slug, 'slug' => $slug, 'name' => $slug, 'municipality' => $town, 'amenities' => $amenities, 'tags' => $tags,
    'has_lifeguard' => (int) in_array('lifeguard', $amenities, true), 'safe_for_children' => 1, 'surf' => 'calm', 'google_rating' => 4.6, 'google_review_count' => 100,
];
$family = ['calm-waters', 'family-friendly', 'swimming'];
$beaches = [
    $beach('balneario-el-escambron', 'San Juan', ['lifeguard', 'parking', 'restrooms'], [...$family, 'popular']),
    $beach('balneario-de-carolina', 'Carolina', ['lifeguard', 'parking', 'restrooms'], [...$family, 'popular']),
    $beach('playita-de-la-laguna-del-condado', 'San Juan', ['food', 'lifeguard', 'parking'], [...$family, 'popular']),
    $beach('balneario-de-arroyo', 'Arroyo', ['lifeguard', 'parking', 'restrooms', 'shade-structures'], $family),
    $beach('boqueron-beach', 'Cabo Rojo', ['lifeguard', 'parking', 'restrooms'], $family),
    $beach('flag-only', 'San Juan', ['parking', 'restrooms'], $family, ['has_lifeguard' => 1]),
    $beach('surf-spot', 'Rincon', ['parking'], ['surfing'], ['surf' => 'high']),
    $beach('loiza-beach', 'Loiza', ['parking', 'restrooms'], $family),
];
$run = static function (array $answers) use ($beaches): array {
    $result = quizMatch($beaches, quizNormalizeAnswers($answers));
    $result['by_slug'] = array_column(array_map(static fn(array $m): array => ['slug' => $m['beach']['slug']] + $m['match'], $result['matches']), null, 'slug');
    return $result;
};

// The reported case: family, swimming, balanced, San Juan Area, three must-haves.
$answers = ['activity' => 'swimming', 'group' => 'family', 'facilities' => ['restrooms', 'parking', 'lifeguard'], 'crowd' => 'moderate', 'location' => 'san_juan'];
$result = $run($answers);
$types = array_column($result['by_slug'], 'type', 'slug');
$order = array_keys($result['by_slug']);
$check($result['exact_count'] === 2, 'Only Escambrón and Carolina meet every must-have');
$check(array_slice($order, 0, 2) === ['balneario-el-escambron', 'balneario-de-carolina'] || array_slice($order, 0, 2) === ['balneario-de-carolina', 'balneario-el-escambron'], 'Exact matches come first');
$check(($types['balneario-de-arroyo'] ?? 'near') === 'near', 'Arroyo is outside San Juan, so it is never a full match');
$check(($types['playita-de-la-laguna-del-condado'] ?? '') === 'near', 'Laguna del Condado has no listed restrooms, so it is a near miss');
$check(($types['flag-only'] ?? 'near') === 'near', 'A lifeguard flag our amenity list contradicts is not a listed lifeguard');
foreach ($result['by_slug'] as $slug => $match) {
    if ($match['type'] === 'near') {
        $check($match['score'] < 100, "$slug is a near miss and never 100%");
        $check($match['misses'] !== [], "$slug says why it is a near miss");
    }
}
$laguna = quizReasonTexts($result['by_slug']['playita-de-la-laguna-del-condado']['misses'], 'en');
$check($laguna === ['Restrooms not confirmed'], 'The missing facility is named');
$check(quizReasonTexts($result['by_slug']['playita-de-la-laguna-del-condado']['misses'], 'es') === ['Baños: sin confirmar'], 'The missing facility is named in Spanish');
$arroyo = quizScoreBeach($beaches[3], quizNormalizeAnswers($answers));
$check($arroyo['type'] === 'near' && $arroyo['score'] <= QUIZ_NEAR_SCORE_CAP, 'Arroyo scores as a near miss');
$check(str_contains(quizReasonTexts($arroyo['misses'], 'en')[0], 'Arroyo'), 'The out-of-region reason names the municipality');
$check(quizFoundText(2, 'en') !== '' && quizFoundText(0, 'es') !== '' && quizFoundText(8, 'en') === '', 'Short lists are announced');

// Accents: the database stores "Loiza" and "Rincon".
foreach (['Loiza' => 'san_juan', 'Loíza' => 'san_juan', 'Rio Grande' => 'san_juan', 'Catano' => 'san_juan', 'Rincon' => 'west', 'Mayaguez' => 'west', 'Anasco' => 'west', 'Manati' => 'west', 'Guanica' => 'south', 'Penuelas' => 'south', 'Juana Diaz' => 'south'] as $town => $region) {
    $check(quizInRegion($town, $region), "$town is in $region");
}
$check(!quizInRegion('Arroyo', 'san_juan') && quizInRegion('Arroyo', 'anywhere'), 'Regions exclude, "anywhere" does not');
$check(($run(['facilities' => ['restrooms', 'parking']] + $answers)['by_slug']['loiza-beach']['type'] ?? '') === 'exact', 'An unaccented municipality can be an exact match');

// The activity counts too, and "none" asks for nothing.
$surf = $run(['activity' => 'surfing', 'group' => 'solo', 'facilities' => ['none'], 'crowd' => 'popular', 'location' => 'west']);
$check($surf['exact_count'] === 1 && array_key_first($surf['by_slug']) === 'surf-spot', 'Surfing in the west finds the surf spot');
$check($surf['by_slug']['surf-spot']['score'] <= 100, 'Scores stay within 100');
$none = $run(['activity' => 'surfing', 'facilities' => ['lifeguard'], 'location' => 'islands']);
$check($none['exact_count'] === 0 && $none['matches'] !== [], 'With no exact match there are only labeled near misses');
$check(quizNormalizeAnswers(['activity' => ['x'], 'facilities' => 'jacuzzi', 'location' => '<b>']) === ['activity' => '', 'group' => '', 'facilities' => [], 'crowd' => '', 'location' => ''], 'Unknown answers are dropped');

// Reasons never claim what the records cannot support.
foreach (['en', 'es'] as $lang) {
    foreach ($beaches as $record) {
        $text = implode(' | ', quizReasonTexts(quizScoreBeach($record, quizNormalizeAnswers($answers))['reasons'], $lang));
        $check(!preg_match('/on duty|easy parking|de turno|fácil|reason_|facility_|region_/iu', $text), "{$record['slug']} reasons are supported and translated ($lang): $text");
    }
}

// Results saved by the old quiz still open.
$old = ['id' => 'balneario-de-arroyo', 'slug' => 'balneario-de-arroyo', 'name' => 'Balneario De Arroyo', 'municipality' => 'Arroyo', 'score' => 100, 'match_reasons' => ['Calm waters', 'Lifeguard on duty', 'Easy parking']];
$view = quizSavedMatchView($old, 'en', $beaches[3], $answers);
$check($view['type'] === 'near' && $view['score'] < 100, 'An old 100% for Arroyo is re-checked and labeled');
$view = quizSavedMatchView($old, 'en');
$check($view['type'] === 'saved' && $view['reasons'] === ['Calm waters'], 'Without a record, old results keep only supportable reasons');
$new = ['match_type' => 'near', 'score' => 85, 'reason_codes' => [['reason_calm', []]], 'miss_codes' => [['miss_facility', ['facility' => 'facility_restrooms']]]];
$check(quizSavedMatchView($new, 'es')['misses'] === ['Baños: sin confirmar'], 'New results read in the language of the page');

if ($failures !== []) {
    fwrite(STDERR, 'Quiz match checks failed (' . count($failures) . " / $checks):\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
echo "Quiz match checks passed ($checks assertions).\n";
