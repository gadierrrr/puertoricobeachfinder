<?php
/**
 * Side-by-side facts for the compare page, read through inc/beach_facts.php so
 * a missing record is "not confirmed" and never "no". Stored sea conditions are
 * left out: they are not live, so they cannot settle a choice between beaches.
 */

if (defined('BEACH_COMPARE_INCLUDED')) {
    return;
}
define('BEACH_COMPARE_INCLUDED', true);

require_once __DIR__ . '/beach_plan.php';

const BEACH_COMPARE_MAX = 3;

/** Published beaches named by a ?beaches= list of ids, in that order. */
function beachCompareLoad(mixed $value): array
{
    $beaches = is_string($value) ? beachPlanLoad(explode(',', substr($value, 0, 500)), 'id', BEACH_COMPARE_MAX) : [];
    foreach ($beaches as &$beach) {
        $stats = queryOne(
            "SELECT AVG(rating) AS average, COUNT(*) AS total FROM beach_reviews WHERE beach_id = :id AND status = 'published'",
            [':id' => $beach['id']]
        );
        $beach['visitor_rating'] = !empty($stats['total']) ? round((float) $stats['average'], 1) : null;
        $beach['visitor_reviews'] = (int) ($stats['total'] ?? 0);
    }
    unset($beach);
    return $beaches;
}

/** @return array{text:string,small:string,tone:string} tone: listed | unknown | plain */
function beachCompareCell(string $text, string $small = '', string $tone = 'plain'): array
{
    return ['text' => $text, 'small' => $small, 'tone' => $tone];
}

function beachCompareAmenityCell(array $beach, string $amenity): array
{
    $status = beachAmenityStatus($beach, $amenity);
    if ($status === BEACH_FACT_LISTED) {
        return beachCompareCell(__($amenity === 'lifeguard' ? 'planner.cmp_lifeguard_listed' : 'planner.cmp_listed'), '', 'listed');
    }
    // Records that disagree settle nothing, so they read the same as no record.
    return beachCompareCell(__('planner.unconfirmed'), '', 'unknown');
}

function beachCompareRatingCell(mixed $rating, int $count): array
{
    return $rating
        ? beachCompareCell(number_format((float) $rating, 1) . ' ★', __('planner.cmp_reviews', ['count' => number_format($count)]))
        : beachCompareCell(__('planner.cmp_no_rating'), '', 'unknown');
}

/**
 * Rows in the order a visitor decides: getting there first, then what is on
 * site, then opinion.
 *
 * @return array<array{key:string,label:string,cells:array,differs:bool}>
 */
function beachCompareRows(array $beaches, string $baseKey, string $lang): array
{
    $rows = [];
    $add = static function (string $key, string $label, callable $cell) use (&$rows, $beaches): void {
        $cells = array_map($cell, $beaches);
        $seen = array_unique(array_map(static fn(array $c): string => $c['text'] . '|' . $c['small'], $cells));
        $rows[] = ['key' => $key, 'label' => $label, 'cells' => $cells, 'differs' => count($seen) > 1];
    };

    $add('crossing', __('planner.cmp_crossing'), static function (array $beach): array {
        $access = beachAccessProfile($beach);
        return beachCompareCell(__('planner.cmp_crossing_' . ($access['boat_only'] ? 'boat' : ($access['crossing'] ? 'island' : 'none'))));
    });
    $add('travel', __('planner.cmp_travel'), static function (array $beach) use ($baseKey): array {
        $estimate = travelEstimate($baseKey ?: null, $beach);
        return match ($estimate['kind']) {
            'drive' => beachCompareCell(
                __('planner.cmp_drive', ['min' => $estimate['min'], 'max' => $estimate['max']]),
                __('planner.cmp_miles', ['miles' => $estimate['miles']])
            ),
            'crossing' => beachCompareCell(__('planner.cmp_travel_cross')),
            default => beachCompareCell(__($baseKey === '' ? 'planner.cmp_travel_pick' : 'planner.unconfirmed'), '', 'unknown'),
        };
    });
    $add('access', __('planner.cmp_access'), static function (array $beach): array {
        $label = getAccessLabelTranslated((string) ($beach['access_label'] ?? ''));
        if (!empty(beachAccessProfile($beach)['unconfirmed'])) {
            return beachCompareCell(__('planner.unconfirmed'), $label, 'unknown');
        }
        return $label !== '' ? beachCompareCell($label) : beachCompareCell(__('planner.unconfirmed'), '', 'unknown');
    });
    $add('parking', __('planner.parking'), static function (array $beach) use ($lang): array {
        $cell = beachCompareAmenityCell($beach, 'parking');
        $cell['small'] = beachPlanParkingText($beach, $lang);
        return $cell;
    });
    $add('lifeguard', __('planner.cmp_lifeguard'), static fn(array $beach): array => beachCompareAmenityCell($beach, 'lifeguard'));

    // The basics always; the rest only when at least one of these beaches lists it.
    $basics = ['restrooms', 'showers', 'shade-structures', 'food', 'accessibility'];
    foreach (array_merge($basics, ['picnic-areas', 'equipment-rental', 'water-sports']) as $amenity) {
        $listed = array_filter($beaches, static fn(array $beach): bool => beachAmenityStatus($beach, $amenity) === BEACH_FACT_LISTED);
        if ($listed || in_array($amenity, $basics, true)) {
            $add($amenity, getAmenityLabel($amenity), static fn(array $beach): array => beachCompareAmenityCell($beach, $amenity));
        }
    }

    $add('rating', __('planner.cmp_rating'), static fn(array $beach): array =>
        beachCompareRatingCell($beach['google_rating'] ?? null, (int) ($beach['google_review_count'] ?? 0)));
    if (array_filter($beaches, static fn(array $beach): bool => ($beach['visitor_reviews'] ?? 0) > 0)) {
        $add('community', __('planner.cmp_community'), static fn(array $beach): array =>
            beachCompareRatingCell($beach['visitor_rating'], (int) $beach['visitor_reviews']));
    }
    $add('activities', __('planner.cmp_activities'), static function (array $beach): array {
        $tags = $beach['tags'] ?? [];
        sort($tags);
        return $tags
            ? beachCompareCell(implode(', ', array_map('getTagLabel', $tags)))
            : beachCompareCell(__('planner.unconfirmed'), '', 'unknown');
    });
    return $rows;
}
