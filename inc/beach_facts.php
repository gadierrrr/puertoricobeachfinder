<?php
/**
 * One reading of a beach's practical facts for every public surface.
 *
 * Pages used to interpret the same columns independently, so one beach could
 * be "listed", "seasonal" and "none" for lifeguards on a single page. Read
 * amenities, access and arrival through these functions instead of testing
 * columns, tags or prose in a template.
 *
 * Rule: a fact is only ever as strong as its record. A missing amenity means
 * "not confirmed", never "absent", and nothing here states that swimming is
 * safe or that a lifeguard is on duty now.
 */

if (defined('BEACH_FACTS_INCLUDED')) {
    return;
}
define('BEACH_FACTS_INCLUDED', true);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/locale_routes.php';
require_once __DIR__ . '/beach_prose.php';

const BEACH_FACT_LISTED = 'listed';           // our record lists it
const BEACH_FACT_CONFLICT = 'conflict';       // our own records disagree
const BEACH_FACT_UNCONFIRMED = 'unconfirmed'; // no record either way

// Reviewed places whose access itself (operator, or permission) is unconfirmed.
const BEACH_ACCESS_UNCONFIRMED_SLUGS = ['cayo-matias-salinas', 'muelle-de-azucar-beach'];

/** Copy from inc/lang/visitor/{lang}/trust.php for an explicit language. */
function trustText(string $key, string $lang, array $params = []): string
{
    static $copy = [];
    $lang = $lang === 'es' ? 'es' : 'en';
    $copy[$lang] ??= require __DIR__ . "/lang/visitor/{$lang}/trust.php";
    $text = $copy[$lang][$key] ?? $key;
    foreach ($params as $param => $value) {
        $text = str_replace(':' . $param, (string) $value, $text);
    }
    return $text;
}

/**
 * How well one amenity is supported: listed | conflict | unconfirmed.
 * $beach needs 'amenities' (list of keys); 'has_lifeguard' is optional.
 *
 * The lifeguard flag defaults to 0 in the schema, so 0 says nothing. A flag of
 * 1 without the amenity is a disagreement between our own records, and a
 * disagreement about lifeguards is never resolved in favor of "listed".
 */
function beachAmenityStatus(array $beach, string $amenity): string
{
    if (in_array($amenity, (array) ($beach['amenities'] ?? []), true)) {
        return BEACH_FACT_LISTED;
    }
    if ($amenity === 'lifeguard' && (int) ($beach['has_lifeguard'] ?? 0) === 1) {
        return BEACH_FACT_CONFLICT;
    }
    return BEACH_FACT_UNCONFIRMED;
}

/** One honest sentence about lifeguards at this beach. */
function beachLifeguardSentence(array $beach, string $lang): string
{
    return trustText('lifeguard_' . beachAmenityStatus($beach, 'lifeguard') . '_sentence', $lang);
}

/**
 * How a visitor reaches the beach.
 *
 * @return array{mode:string,island:?string,crossing:bool,boat_only:bool,unconfirmed:bool}
 *   mode: road | walk | boat
 *   island: culebra | vieques | null (a municipality you must cross water to)
 *   crossing: true when a visitor from the main island needs a ferry or flight
 *   boat_only: no road or trail access is recorded
 *   unconfirmed: a review could not confirm that visitors can get in today
 */
function beachAccessProfile(array $beach): array
{
    $label = mb_strtolower((string) ($beach['access_label'] ?? ''));
    // "shore/boat entry" is a dive entry you can also walk to.
    $boatOnly = (str_contains($label, 'boat') || str_contains($label, 'kayak')) && !str_contains($label, 'shore');
    $municipality = foldAccentsLower((string) ($beach['municipality'] ?? ''));
    $island = in_array($municipality, ['culebra', 'vieques'], true) ? $municipality : null;
    $mode = $boatOnly ? 'boat' : ((str_contains($label, 'hike') || str_contains($label, 'walk')) ? 'walk' : 'road');

    return [
        'mode' => $mode,
        'island' => $island,
        'crossing' => $island !== null,
        'boat_only' => $boatOnly,
        'unconfirmed' => in_array($beach['slug'] ?? '', BEACH_ACCESS_UNCONFIRMED_SLUGS, true),
    ];
}

/** Lowercase and strip Spanish accents, for comparisons only (never display). */
function foldAccentsLower(string $text): string
{
    return mb_strtolower(foldAccents($text));
}

/**
 * The verified public arrival point for a beach, or null. Entries without a
 * source, a check date and a known type are ignored rather than trusted.
 */
function beachArrivalPoint(array $beach, ?array $registry = null): ?array
{
    static $config = null;
    $config ??= require __DIR__ . '/../config/beach-arrivals.php';
    $point = ($registry ?? $config)[$beach['slug'] ?? ''] ?? null;
    if (!is_array($point)
        || !in_array($point['type'] ?? '', ['entrance', 'parking', 'dock'], true)
        || !is_numeric($point['lat'] ?? null) || !is_numeric($point['lng'] ?? null)
        || empty($point['source']) || empty($point['checked_on'])) {
        return null;
    }
    return $point;
}

/** A named Google Maps search: shows the place without claiming a route. */
function beachMapSearchUrl(array $beach): string
{
    $where = array_filter([trim((string) ($beach['name'] ?? '')), trim((string) ($beach['municipality'] ?? '')), 'Puerto Rico']);
    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(implode(', ', $where))
        . (!empty($beach['place_id']) ? '&query_place_id=' . rawurlencode((string) $beach['place_id']) : '');
}

/**
 * The one arrival action to offer for a beach.
 *
 * Order: verified public point, on-page instructions when there is no road or
 * access is unconfirmed, the named Google place, then a named map search. The
 * beach's own lat/lng is a display pin and is never a destination.
 *
 * @return array{kind:string,url:string,label:string,note:string,external:bool}
 *   kind: directions   - a verified point, or Google resolves the named Place ID
 *         map          - we cannot vouch for a destination; opens a named search
 *         instructions - no confirmed road arrival; links to on-page instructions
 */
function beachArrival(array $beach, string $lang = 'en', ?array $registry = null): array
{
    $access = beachAccessProfile($beach);
    $crossingNote = $access['crossing'] ? trustText('note_crossing', $lang) : '';
    $action = static fn(string $kind, string $url, string $label, string $note): array => [
        'kind' => $kind,
        'url' => $url,
        'label' => trustText($label, $lang),
        'note' => $note,
        'external' => $kind !== 'instructions',
    ];

    $point = beachArrivalPoint($beach, $registry);
    if ($point !== null) {
        return $action('directions', 'https://www.google.com/maps/dir/?api=1&destination='
            . rawurlencode($point['lat'] . ',' . $point['lng']), 'directions_to_' . $point['type'],
            (string) ($point['label'][$lang] ?? $point['label']['en'] ?? $crossingNote));
    }

    if ($access['boat_only'] || $access['unconfirmed']) {
        return $action('instructions',
            routeUrl('beach_detail', $lang, ['slug' => (string) ($beach['slug'] ?? '')]) . '#getting-there',
            $access['unconfirmed'] ? 'plan_visit' : 'how_to_get_there',
            trustText($access['boat_only'] ? 'note_boat' : 'note_access', $lang));
    }

    // "Confirm access" is a reviewer saying the public entrance is unverified.
    if (empty($beach['place_id']) || foldAccentsLower((string) ($beach['access_label'] ?? '')) === 'confirm access') {
        return $action('map', beachMapSearchUrl($beach), 'view_on_map', trustText('note_entrance', $lang));
    }

    return $action('directions', getDirectionsUrl($beach), 'directions', $crossingNote);
}

/**
 * What a visitor has to do to get there, in order. No schedules, fares or
 * operators: the site has no current source for them.
 *
 * @return array{access:string,summary:string,steps:list<array{title:string,body:string,href:?string,link:?string}>}
 *   access: a short label for a glance tile; '' when the recorded access label
 *           already says it. steps is empty when one directions link is enough.
 */
function beachGettingThere(array $beach, string $lang = 'en'): array
{
    $access = beachAccessProfile($beach);
    $arrival = beachArrival($beach, $lang);
    $island = $access['island'] !== null ? trustText('island_' . $access['island'], $lang) : '';
    $t = static fn(string $key, array $params = []): string => trustText($key, $lang, $params);
    $step = static fn(string $title, string $body, ?string $href = null, ?string $link = null): array
        => ['title' => $title, 'body' => $body, 'href' => $href, 'link' => $link];

    $steps = [];
    if ($access['crossing']) {
        $steps[] = $step($t('step_cross_title', ['island' => $island]), $t('step_cross_body', ['island' => $island]),
            routeUrl('guide_transportation', $lang), $t('step_cross_link'));
    }

    if ($access['unconfirmed']) {
        $steps[] = $step($t('step_check_title'), $t('step_check_body'));
    }
    if ($access['boat_only']) {
        $steps[] = $step($t('step_boat_title'), $t('step_boat_body', [
            'municipality' => (string) ($beach['municipality'] ?? ''), 'name' => (string) ($beach['name'] ?? ''),
        ]) . ' ' . $t('step_tours_note'));
        $steps[] = $step($t('step_return_title'), $t('step_return_body'));
    } elseif ($access['crossing'] && !$access['unconfirmed']) {
        $known = $arrival['kind'] === 'directions';
        $steps[] = $step($t('step_island_title', ['island' => $island]),
            $t($known ? 'step_island_body' : 'step_entrance_body', ['island' => $island]), $arrival['url'], $arrival['label']);
    }

    [$label, $summary] = match (true) {
        $access['unconfirmed'] => ['access_check', 'summary_unconfirmed'],
        $access['crossing'] && $access['boat_only'] => ['access_crossing_boat', 'summary_crossing_boat'],
        $access['crossing'] => ['access_crossing', 'summary_crossing'],
        $access['boat_only'] => ['access_boat', 'summary_boat'],
        $arrival['kind'] === 'map' => ['', 'summary_entrance'],
        default => ['', 'summary_road'],
    };

    return [
        'access' => $label === '' ? '' : $t($label),
        'summary' => $t($summary, ['island' => $island]),
        'steps' => $steps,
    ];
}

/**
 * The stored copy of one beach with claims our records do not support removed.
 * Call it once, right after loading a beach and its tags, amenities, tips and
 * features, so the page, its metadata and its JSON-LD all say the same thing.
 */
function beachReconcileCopy(array $beach): array
{
    $status = beachAmenityStatus($beach, 'lifeguard');
    foreach (['description', 'safety_info', 'local_tips', 'notes', 'parking_details', 'best_time', 'seo_title', 'seo_description'] as $field) {
        foreach (['en' => $field, 'es' => $field . '_es'] as $lang => $column) {
            if (!empty($beach[$column]) && is_string($beach[$column])) {
                $clean = beachReconcileProse($beach[$column], $status);
                // A hand-written title that cannot be corrected gives way to the generated one.
                $isSeo = str_starts_with($field, 'seo_');
                $beach[$column] = $isSeo && $clean !== $beach[$column] && str_contains($clean, trustText('lifeguard_unconfirmed_sentence', $lang))
                    ? null : $clean;
            }
        }
    }
    foreach (['tips' => ['tip'], 'features' => ['title', 'description']] as $list => $fields) {
        foreach ((array) ($beach[$list] ?? []) as $i => $row) {
            if (is_array($row)) {
                $beach[$list][$i] = beachReconcileRow($row, $fields, $status);
            }
        }
    }
    return $beach;
}

/** beachReconcileCopy() for the published content sections. */
function beachReconcileSections(array $beach, array $sections): array
{
    $status = beachAmenityStatus($beach, 'lifeguard');
    return array_map(static fn(array $s): array => beachReconcileRow($s, ['heading', 'content'], $status), $sections);
}

function beachReconcileRow(array $row, array $fields, string $status): array
{
    foreach ($fields as $field) {
        foreach (['en' => $field, 'es' => $field . '_es'] as $lang => $column) {
            if (!empty($row[$column]) && is_string($row[$column])) {
                $row[$column] = beachReconcileProse($row[$column], $status);
            }
        }
    }
    return $row;
}
