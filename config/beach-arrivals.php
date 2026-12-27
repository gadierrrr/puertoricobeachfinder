<?php
/**
 * Verified public arrival points, keyed by beach slug.
 *
 * Only add a point that a named public source gives as the entrance, public
 * parking lot or dock. The coordinates on the beaches table and in
 * config/beach-pins are display pins: they can sit on water, a private
 * business or a surf peak, so never copy them here. A beach without an entry
 * falls back to its Google Place ID, then to a named map search.
 *
 * 'beach-slug' => [
 *     'type' => 'entrance' | 'parking' | 'dock',
 *     'lat' => 18.0, 'lng' => -66.0,
 *     'label' => ['en' => 'Main gate', 'es' => 'Entrada principal'],
 *     'source' => 'https://…',        // required
 *     'checked_on' => 'YYYY-MM-DD',   // required
 * ],
 */
return [];
