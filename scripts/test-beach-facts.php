<?php
declare(strict_types=1);

/**
 * Arrival links, access steps and lifeguard wording (inc/beach_facts.php,
 * inc/beach_prose.php). In-memory records only: no database, no network.
 *
 * Usage: php scripts/test-beach-facts.php
 */

require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/beach_facts.php';
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../components/seo-schemas.php';

$checks = 0;
$failures = [];
$check = function (bool $ok, string $what) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) {
        $failures[] = $what;
    }
};
$noCoordinates = static fn(string $url): bool => !preg_match('/-?\d{2}\.\d+/', rawurldecode($url));

$beach = static fn(array $overrides): array => $overrides + [
    'id' => 'x', 'slug' => 'test-beach', 'name' => 'Test Beach', 'municipality' => 'Rincon', 'place_id' => 'ChIJtest',
    'lat' => 18.3281, 'lng' => -65.3181, 'access_label' => 'Road & parking', 'amenities' => [], 'tags' => [], 'has_lifeguard' => 0,
];
$flamenco = $beach(['slug' => 'flamenco-beach', 'name' => 'Flamenco Beach', 'municipality' => 'Culebra', 'place_id' => 'ChIJ_flamenco',
    'amenities' => ['parking', 'restrooms'], 'tags' => ['scenic', 'family-friendly'], 'has_lifeguard' => 1]);
$escambron = $beach(['slug' => 'balneario-el-escambron', 'name' => 'Balneario El Escambrón', 'municipality' => 'San Juan',
    'place_id' => 'ChIJ/esc+ambron=', 'amenities' => ['lifeguard', 'parking', 'restrooms'], 'has_lifeguard' => 1, 'tags' => ['calm-waters']]);
$icacos = $beach(['slug' => 'cayo-icacos-la-cordillera', 'name' => 'Cayo Icacos (La Cordillera)', 'municipality' => 'Fajardo', 'access_label' => 'Boat only']);
$unlisted = $beach(['slug' => 'la-ocho', 'name' => 'La Ocho', 'municipality' => 'San Juan', 'place_id' => null]);

// --- Directions never use the display pin -----------------------------------
foreach (['en', 'es'] as $lang) {
    $arrival = beachArrival($flamenco, $lang);
    $check($arrival['kind'] === 'directions' && $arrival['external'], "Flamenco has directions ($lang)");
    $check(str_contains($arrival['url'], 'destination=Flamenco+Beach') && str_contains($arrival['url'], 'destination_place_id=ChIJ_flamenco'), "Flamenco goes by name and Place ID ($lang)");
    $check($noCoordinates($arrival['url']), "Flamenco link has no coordinates ($lang)");
    $check($arrival['note'] !== '', "Flamenco link says it starts after the crossing ($lang)");

    $arrival = beachArrival($escambron, $lang);
    $check($arrival['kind'] === 'directions' && $noCoordinates($arrival['url']), "Escambrón goes by name, not coordinates ($lang)");
    $check(str_ends_with($arrival['url'], 'destination_place_id=ChIJ%2Fesc%2Bambron%3D'), "Place ID is URL-encoded ($lang)");

    $arrival = beachArrival($icacos, $lang);
    $check($arrival['kind'] === 'instructions' && !$arrival['external'], "Icacos gets instructions, not a road route ($lang)");
    $check($arrival['url'] === ($lang === 'es' ? '/es/playa/' : '/beach/') . 'cayo-icacos-la-cordillera#getting-there', "Icacos links to its own steps ($lang)");

    $arrival = beachArrival($unlisted, $lang);
    $check($arrival['kind'] === 'map' && $arrival['external'], "No Place ID means a map search, not directions ($lang)");
    $check(str_contains(rawurldecode($arrival['url']), 'La Ocho, San Juan, Puerto Rico') && $noCoordinates($arrival['url']), "Map search names the place ($lang)");
    $check($arrival['label'] !== beachArrival($flamenco, $lang)['label'], "Map search is not labeled as directions ($lang)");
}
$check(beachArrival($beach(['access_label' => 'Confirm access']), 'en')['kind'] === 'map', 'An unconfirmed entrance is not offered as directions');
$check(beachArrival($beach(['slug' => 'muelle-de-azucar-beach']), 'en')['kind'] === 'instructions', 'A place whose access is unconfirmed gets instructions');
$check(!str_contains(getDirectionsUrl($unlisted), '/maps/dir/'), 'getDirectionsUrl never routes without a Place ID');

// --- Verified arrival points ------------------------------------------------
$point = ['type' => 'dock', 'lat' => 18.1, 'lng' => -65.1, 'label' => ['en' => 'Public dock', 'es' => 'Muelle público'], 'source' => 'https://example.org', 'checked_on' => '2026-01-01'];
$arrival = beachArrival($icacos, 'es', ['cayo-icacos-la-cordillera' => $point]);
$check($arrival['kind'] === 'directions' && str_contains(rawurldecode($arrival['url']), '18.1,-65.1') && $arrival['note'] === 'Muelle público', 'A verified dock takes precedence');
foreach (['source', 'checked_on', 'type', 'lat'] as $missing) {
    $check(beachArrivalPoint($icacos, ['cayo-icacos-la-cordillera' => array_diff_key($point, [$missing => 1])]) === null, "A point without $missing is ignored");
}
foreach (require __DIR__ . '/../config/beach-arrivals.php' as $slug => $entry) {
    $check(beachArrivalPoint(['slug' => $slug]) !== null, "Registry entry $slug is complete and sourced");
}

// --- Crossing first, then the island ----------------------------------------
foreach (['en', 'es'] as $lang) {
    $steps = beachGettingThere($flamenco, $lang)['steps'];
    $check(count($steps) === 2, "Flamenco has two steps ($lang)");
    $check($steps[0]['href'] === routeUrl('guide_transportation', $lang), "Step one is the crossing ($lang)");
    $check(str_contains((string) $steps[1]['href'], 'destination_place_id='), "Step two is the on-island route ($lang)");
    $check(!preg_match('/\$\s?\d|\d{1,2}:\d{2}|\d+\s*min/', json_encode($steps)), "No invented fares or times ($lang)");
    $boat = beachGettingThere($icacos, $lang);
    $check(count($boat['steps']) === 2 && $boat['steps'][0]['href'] === null, "Boat-only steps never link a road route ($lang)");
}
$check(beachGettingThere($escambron, 'en')['steps'] === [], 'A mainland beach with directions needs no steps');
$check(beachAccessProfile($beach(['access_label' => 'Shore/boat entry']))['boat_only'] === false, 'A shore entry is not boat only');

// --- Amenity status ---------------------------------------------------------
$check(beachAmenityStatus($escambron, 'lifeguard') === 'listed', 'Listed amenity is listed');
$check(beachAmenityStatus($flamenco, 'lifeguard') === 'conflict', 'A flag without the amenity is a conflict');
$check(beachAmenityStatus($icacos, 'lifeguard') === 'unconfirmed', 'No record is unconfirmed, not "no"');

// --- Stored prose says what the record supports -----------------------------
$claims = [
    'It has seasonal lifeguards, restrooms and food kiosks.',
    'Lifeguards are on duty daily from 8:30 AM to 5 PM.',
    'No lifeguards are present, so swim with care.',
    '<li>Lifeguards on duty</li><li>Bring water</li>',
    'Hay salvavidas de turno, baños y duchas.',
    'No hay salvavidas en esta playa.',
];
foreach ($claims as $claim) {
    $clean = beachReconcileProse($claim, 'unconfirmed');
    $rest = str_replace(['Lifeguard coverage is not confirmed', 'No se ha confirmado servicio de salvavidas'], '', $clean);
    $check(!preg_match('/lifeguard|salvavidas/i', $rest), "Unsupported claim removed: $claim => $clean");
    $check(beachReconcileProse($clean, 'unconfirmed') === $clean, "Cleaning is stable: $claim");
}
$check(str_contains(beachReconcileProse($claims[0], 'unconfirmed'), 'restrooms and food kiosks'), 'Other facilities in the sentence stay');
$check(str_contains(beachReconcileProse('Usa un chaleco salvavidas en el bote.', 'unconfirmed'), 'chaleco salvavidas'), 'Life vests are not lifeguards');
$check(!preg_match('/on duty/i', beachReconcileProse($claims[1], 'listed')), 'A listing is never a live "on duty" claim');
$check(str_contains(beachReconcileProse('Calm bay with shade. Bring water.', 'unconfirmed'), 'Calm bay with shade. Bring water.'), 'Unrelated copy is untouched');

$row = beachReconcileCopy($flamenco + ['description' => 'A crescent beach with seasonal lifeguards.', 'description_es' => 'Playa con salvavidas de temporada.',
    'safety_info' => 'No lifeguards are present.', 'tips' => [], 'features' => []]);
$check(!preg_match('/seasonal lifeguard|No lifeguards/i', json_encode($row)), 'Flamenco overview, safety and Spanish copy agree');

// --- FAQ and JSON-LD --------------------------------------------------------
foreach ([$flamenco, $escambron, $icacos, $unlisted] as $record) {
    foreach (['en', 'es'] as $lang) {
        $_SERVER['REQUEST_URI'] = routeUrl('beach_detail', $lang, ['slug' => $record['slug']]);
        $faqText = json_encode(generateBeachFAQs($record + ['description' => '']), JSON_UNESCAPED_UNICODE);
        $check(!preg_match('/on duty|de turno|open for swimming|abierta para nadar|18\.3281|65\.3181/i', $faqText), "{$record['slug']} FAQ makes no live, safety or coordinate claim ($lang)");
        $check(str_contains($faqText, beachLifeguardSentence($record, $lang)), "{$record['slug']} FAQ states the lifeguard record ($lang)");
    }
}

// --- Public copy ------------------------------------------------------------
foreach (['en' => '/Guards on duty|Reliably lifeguarded|full-time lifeguards|Lifeguard-Protected|"Safe for kids"/i', 'es' => '/salvavidas confiables|salvavidas a tiempo completo|Seguro para niños|Salvavidas en servicio/iu'] as $lang => $banned) {
    $copy = json_encode(require __DIR__ . "/../inc/lang/{$lang}.php", JSON_UNESCAPED_UNICODE);
    $check(!preg_match($banned, $copy), "Interface copy makes no lifeguard or safety guarantee ($lang)");
}
$trust = ['en' => require __DIR__ . '/../inc/lang/visitor/en/trust.php', 'es' => require __DIR__ . '/../inc/lang/visitor/es/trust.php'];
$check(array_keys($trust['en']) === array_keys($trust['es']), 'EN and ES trust copy have the same keys');
foreach (['public/api/beaches-map.php', 'public/assets/js/map.js', 'public/assets/js/context-map-view.js', 'templates/redesign/beach.php', 'components/beach-drawer.php'] as $file) {
    $check(!preg_match('/maps\/dir\/\?api=1/', (string) file_get_contents(__DIR__ . '/../' . $file)), "$file builds no directions URL of its own");
}

if ($failures !== []) {
    fwrite(STDERR, 'Beach fact checks failed (' . count($failures) . " / $checks):\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
echo "Beach fact checks passed ($checks assertions).\n";
