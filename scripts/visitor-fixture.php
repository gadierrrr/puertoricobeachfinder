<?php
/**
 * Synthetic beach data for local and CI checks of the visitor experience.
 *
 * Fills a disposable database whose file name ends in "-fixture.db" and
 * refuses anything else. Names of well-known beaches are used so routes and
 * guides resolve; ratings, notes and Place IDs are made up for the tests.
 *
 *   DB_PATH=/tmp/prbf-fixture.db php scripts/init-db.php
 *   DB_PATH=/tmp/prbf-fixture.db php scripts/migrate.php
 *   DB_PATH=/tmp/prbf-fixture.db php scripts/visitor-fixture.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/inc/db.php';
require_once APP_ROOT . '/inc/helpers.php';

$path = (string) env('DB_PATH');
if (!str_ends_with($path, '-fixture.db')) {
    fwrite(STDERR, "Refusing to write: DB_PATH must end in -fixture.db (got {$path}).\n");
    exit(1);
}

$db = getDB();
foreach (['beach_tags', 'beach_amenities', 'beach_tips', 'beach_features', 'beach_content_sections', 'beaches'] as $table) {
    $db->exec("DELETE FROM {$table}");
}

$full = ['lifeguard', 'parking', 'restrooms', 'showers', 'shade-structures'];
// slug, name, municipality, lat, lng, access, rating, reviews, place id, lifeguard flag, tags, amenities
$named = [
    ['flamenco-beach', 'Flamenco Beach', 'Culebra', 18.3280, -65.3153, 'Road & parking', 4.8, 1233, 'ChIJ_fixture_flamenco', null, ['family-friendly', 'scenic', 'snorkeling'], ['parking', 'restrooms']],
    ['tamarindo-beach-culebra', 'Tamarindo Beach (Culebra)', 'Culebra', 18.3187, -65.3180, 'Road & parking', 4.8, 210, 'ChIJ_fixture_tamarindo', null, ['family-friendly', 'scenic', 'snorkeling'], ['parking']],
    ['carlos-rosario-beach', 'Carlos Rosario Beach', 'Culebra', 18.3245, -65.3298, '15 min hike', 4.8, 160, 'ChIJ_fixture_rosario', null, ['secluded', 'snorkeling'], []],
    ['caracas-beach-vieques', 'Caracas Beach', 'Vieques', 18.1070, -65.4130, 'Road & parking', 4.8, 540, 'ChIJ_fixture_caracas', null, ['family-friendly', 'scenic', 'swimming'], ['parking', 'restrooms', 'shade-structures']],
    ['balneario-el-escambron', 'Balneario El Escambrón', 'San Juan', 18.4669, -66.0899, 'Paid parking lot', 4.7, 5400, 'ChIJ_fixture_escambron', 1, ['accessible', 'calm-waters', 'family-friendly', 'popular', 'scenic', 'snorkeling', 'swimming'], $full],
    ['la-ocho-escambron-east-reef', 'La Ocho (Escambrón east reef)', 'San Juan', 18.4666, -66.0849, 'Short walk', 4.8, 90, null, null, ['diving', 'snorkeling', 'surfing'], ['parking']],
    ['playita-de-la-laguna-del-condado', 'Playita de la Laguna del Condado', 'San Juan', 18.4583, -66.0857, 'Street parking', 4.9, 800, 'ChIJ_fixture_laguna', 1, ['accessible', 'calm-waters', 'family-friendly', 'popular', 'swimming'], ['equipment-rental', 'food', 'lifeguard', 'parking', 'water-sports']],
    ['playita-del-condado', 'Playita del Condado', 'San Juan', 18.4611, -66.0823, 'Street parking', 4.7, 1500, 'ChIJ_fixture_playita', null, ['family-friendly', 'snorkeling'], ['parking']],
    ['condado-beach', 'Condado Beach', 'San Juan', 18.4599, -66.0779, 'Street parking', 4.5, 3000, 'ChIJ_fixture_condado', null, ['popular', 'scenic', 'surfing', 'swimming'], ['equipment-rental', 'food', 'parking', 'showers']],
    ['isla-verde-beach', 'Isla Verde Beach', 'Carolina', 18.4449, -66.0141, 'Street parking', 4.7, 4100, 'ChIJ_fixture_islaverde', null, ['popular', 'surfing', 'swimming'], ['equipment-rental', 'food', 'parking', 'restrooms', 'showers', 'water-sports']],
    ['balneario-de-carolina', 'Balneario de Carolina', 'Carolina', 18.4461, -66.0038, 'Paid parking lot', 4.6, 3900, 'ChIJ_fixture_carolina', 1, ['calm-waters', 'family-friendly', 'popular', 'swimming'], $full],
    ['balneario-de-arroyo', 'Balneario De Arroyo', 'Arroyo', 17.9622, -66.0391, 'Road & parking', 3.9, 320, 'ChIJ_fixture_arroyo', 1, ['accessible', 'calm-waters', 'camping', 'family-friendly', 'swimming'], ['lifeguard', 'parking', 'picnic-areas', 'restrooms', 'shade-structures', 'showers']],
    ['balneario-la-monserrate-luquillo', 'Balneario La Monserrate (Luquillo)', 'Luquillo', 18.3828, -65.7298, 'Paid parking lot', 4.5, 6000, 'ChIJ_fixture_monserrate', 1, ['accessible', 'calm-waters', 'family-friendly', 'popular', 'scenic', 'swimming'], ['food', 'lifeguard', 'parking', 'restrooms', 'showers']],
    ['cayo-icacos-la-cordillera', 'Cayo Icacos (La Cordillera)', 'Fajardo', 18.3836, -65.5913, 'Boat only', 4.9, 700, 'ChIJ_fixture_icacos', null, ['calm-waters', 'diving', 'scenic', 'secluded', 'snorkeling', 'swimming'], ['water-sports']],
    ['seven-seas-beach', 'Seven Seas Beach', 'Fajardo', 18.3695, -65.6359, 'Paid parking lot', 4.5, 2100, 'ChIJ_fixture_sevenseas', null, ['camping', 'scenic'], ['parking', 'restrooms', 'showers']],
    ['crash-boat-beach', 'Crash Boat Beach', 'Aguadilla', 18.4587, -67.1640, 'Road & parking', 4.7, 8000, 'ChIJ_fixture_crashboat', null, ['scenic', 'snorkeling', 'swimming'], ['food', 'parking', 'restrooms']],
    ['playa-sucia-la-playuela', 'Playa Sucia (La Playuela)', 'Cabo Rojo', 17.9371, -67.1919, 'Road & parking', 4.8, 2500, 'ChIJ_fixture_sucia', null, ['scenic', 'swimming'], ['parking']],
    ['boqueron-beach', 'Balneario de Boquerón', 'Cabo Rojo', 18.0220, -67.1720, 'Paid parking lot', 4.6, 4200, 'ChIJ_fixture_boqueron', 1, ['calm-waters', 'family-friendly', 'swimming'], $full],
];
// Enough unremarkable neighbours to exercise clustering, paging and near misses.
$filler = [
    ['San Juan', 18.4560, -66.0700, 14], ['Carolina', 18.4440, -66.0200, 9], ['Loiza', 18.4420, -65.9200, 6], ['Dorado', 18.4760, -66.2700, 8],
    ['Arecibo', 18.4890, -66.6900, 10], ['Isabela', 18.5120, -67.0600, 10], ['Rincon', 18.3500, -67.2600, 10], ['Ponce', 17.9700, -66.6200, 8],
    ['Fajardo', 18.3600, -65.6300, 6], ['Vieques', 18.1000, -65.4500, 8], ['Culebra', 18.3100, -65.2900, 5], ['Lajas', 17.9600, -67.0400, 5],
];
foreach ($filler as $g => [$municipality, $lat, $lng, $count]) {
    for ($i = 1; $i <= $count; $i++) {
        $tags = ['scenic'];
        if ($i % 2 === 0) { $tags[] = 'swimming'; }
        if ($i % 3 === 0) { $tags[] = 'family-friendly'; }
        if ($i % 4 === 0) { $tags[] = 'secluded'; }
        $named[] = [
            'fixture-' . slugify($municipality) . '-' . $i, "Playa Sintética {$municipality} {$i}", $municipality,
            $lat + 0.0021 * intdiv($i, 3), $lng + 0.0048 * $i, 'Road & parking', $i % 5 === 0 ? null : 3.8 + ($i % 10) / 10, $i % 5 === 0 ? 0 : 12 * $i,
            $i % 3 === 0 ? null : "ChIJ_fixture_{$g}_{$i}", null, $tags, $i % 2 === 0 ? ['parking'] : [],
        ];
    }
}

foreach ($named as $n => [$slug, $name, $municipality, $lat, $lng, $access, $rating, $reviews, $placeId, $lifeguard, $tags, $amenities]) {
    $id = 'fixture-' . ($n + 1);
    execute(
        "INSERT INTO beaches (id, slug, name, municipality, lat, lng, surf, cover_image, access_label, description, description_es,
            parking_details, safety_info, best_time, place_id, google_rating, google_review_count, has_lifeguard, safe_for_children,
            publish_status, location_type, created_at, updated_at)
         VALUES (:id, :slug, :name, :m, :lat, :lng, :surf, '/images/beaches/placeholder-beach.webp', :access, :d, :des,
            :parking, :safety, 'Weekday mornings', :pid, :rating, :reviews, :lg, :kids, 'published', 'beach', datetime('now'), datetime('now'))",
        [
            ':id' => $id, ':slug' => $slug, ':name' => $name, ':m' => $municipality, ':lat' => $lat, ':lng' => $lng,
            ':surf' => in_array('surfing', $tags, true) ? 'medium' : 'calm', ':access' => $access,
            ':d' => "Synthetic description of {$name} for tests.", ':des' => "Descripción sintética de {$name} para pruebas.",
            ':parking' => in_array('parking', $amenities, true) ? 'Parking is listed for this beach.' : '',
            ':safety' => 'Check posted notices and surf before entering the water.', ':pid' => $placeId,
            ':rating' => $rating, ':reviews' => $reviews, ':lg' => $lifeguard, ':kids' => in_array('family-friendly', $tags, true) ? 1 : 0,
        ]
    );
    foreach ($tags as $tag) {
        execute('INSERT INTO beach_tags (beach_id, tag) VALUES (:id, :t)', [':id' => $id, ':t' => $tag]);
    }
    foreach ($amenities as $amenity) {
        execute('INSERT INTO beach_amenities (beach_id, amenity) VALUES (:id, :a)', [':id' => $id, ':a' => $amenity]);
    }
}

// Flamenco's stored prose contradicts itself about lifeguards, as it did live.
$flamenco = 'fixture-1';
execute("UPDATE beaches SET description = 'A crescent beach on Culebra with seasonal lifeguards and a nearby camping area.' WHERE id = :id", [':id' => $flamenco]);
execute(
    "INSERT INTO beach_content_sections (id, beach_id, section_type, heading, content, status, display_order)
     VALUES ('fixture-section-1', :id, 'what_to_bring', 'What to Bring', '<ul><li><strong>No lifeguards are present</strong> — Swim at your own risk</li><li><strong>Reusable water bottle</strong> — Stay hydrated</li></ul>', 'published', 1)",
    [':id' => $flamenco]
);

echo 'Visitor fixture ready: ' . count($named) . " synthetic beaches.\n";
