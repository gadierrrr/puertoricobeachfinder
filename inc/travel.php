<?php
/**
 * Approximate travel from a named base, for ranking and planning.
 *
 * This is not routing. It turns straight-line distance into a wide drive-time
 * range and says nothing about traffic, closures or parking. Where a visitor
 * must cross water it returns no drive time at all. The same arithmetic runs
 * in public/assets/js/beach-travel.js; scripts/test-travel.php keeps them equal.
 */

if (defined('TRAVEL_INCLUDED')) {
    return;
}
define('TRAVEL_INCLUDED', true);

require_once __DIR__ . '/geo.php';
require_once __DIR__ . '/beach_facts.php';

const TRAVEL_ROAD_FACTOR = 1.35;   // road miles per straight-line mile
const TRAVEL_LOCAL_MILES = 8.0;    // first road miles at town speed
const TRAVEL_LOCAL_MPH = 22.0;
const TRAVEL_OPEN_MPH = 45.0;

/** Town-level bases only: no addresses and no visitor coordinates. */
function travelBases(): array
{
    return [
        'san-juan' => ['name' => 'San Juan', 'lat' => 18.4655, 'lng' => -66.1057, 'island' => null],
        'fajardo' => ['name' => 'Fajardo', 'lat' => 18.3258, 'lng' => -65.6524, 'island' => null],
        'rincon' => ['name' => 'Rincón', 'lat' => 18.3402, 'lng' => -67.2499, 'island' => null],
        'aguadilla' => ['name' => 'Aguadilla', 'lat' => 18.4275, 'lng' => -67.1541, 'island' => null],
        'ponce' => ['name' => 'Ponce', 'lat' => 18.0111, 'lng' => -66.6141, 'island' => null],
        'cabo-rojo' => ['name' => 'Cabo Rojo', 'lat' => 18.0866, 'lng' => -67.1457, 'island' => null],
        'culebra' => ['name' => 'Culebra', 'lat' => 18.3030, 'lng' => -65.3010, 'island' => 'culebra'],
        'vieques' => ['name' => 'Vieques', 'lat' => 18.1480, 'lng' => -65.4430, 'island' => 'vieques'],
    ];
}

/**
 * @return array{kind:string,miles:?float,min:?int,max:?int}
 *   kind: drive    - min/max minutes, rounded to 5
 *         crossing - ferry, flight or boat needed; no time is estimated
 *         unknown  - no base or no coordinates
 */
function travelEstimate(?string $baseKey, array $beach): array
{
    $none = ['kind' => 'unknown', 'miles' => null, 'min' => null, 'max' => null];
    $base = travelBases()[$baseKey ?? ''] ?? null;
    $lat = (float) ($beach['lat'] ?? 0);
    $lng = (float) ($beach['lng'] ?? 0);
    if ($base === null || !$lat || !$lng) {
        return $none;
    }

    $miles = calculateDistance($base['lat'], $base['lng'], $lat, $lng) / 1609.344;
    $access = beachAccessProfile($beach);
    if ($access['boat_only'] || $access['island'] !== $base['island']) {
        return ['kind' => 'crossing', 'miles' => round($miles, 1), 'min' => null, 'max' => null];
    }

    $road = $miles * TRAVEL_ROAD_FACTOR;
    $minutes = min($road, TRAVEL_LOCAL_MILES) / TRAVEL_LOCAL_MPH * 60
        + max(0.0, $road - TRAVEL_LOCAL_MILES) / TRAVEL_OPEN_MPH * 60;
    $low = max(5, (int) (round($minutes * 0.8 / 5) * 5));
    $high = max($low + 5, (int) (ceil($minutes * 1.25 / 5) * 5));

    return ['kind' => 'drive', 'miles' => round($miles, 1), 'min' => $low, 'max' => $high];
}

/** Bases and constants for the browser copy of this estimate. */
function travelClientConfig(): array
{
    return [
        'bases' => travelBases(),
        'roadFactor' => TRAVEL_ROAD_FACTOR,
        'localMiles' => TRAVEL_LOCAL_MILES,
        'localMph' => TRAVEL_LOCAL_MPH,
        'openMph' => TRAVEL_OPEN_MPH,
    ];
}
