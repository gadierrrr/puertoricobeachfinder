<?php
/**
 * Editorial links to specific beach records.
 *
 * Landing pages and guides name beaches whose slugs differ between the local
 * seed data and production (coordinate-suffixed slugs, audited aliases, slug
 * redirects). Each entry lists candidate slugs in preference order; the first
 * one that resolves to a *published* beach wins. Unpublished or held records
 * (identity review, location review) are never linked, so editorial copy
 * cannot resurface a listing that was intentionally withdrawn.
 */

require_once APP_ROOT . '/inc/db.php';
require_once APP_ROOT . '/inc/locale_routes.php';

/**
 * @param array<string, string[]> $candidates key => candidate slugs (preferred first)
 * @return array<string, array{slug: string, name: string, url: string}> resolved entries, keyed like the input
 */
function resolvePublishedBeachLinks(array $candidates, string $lang = 'en'): array
{
    $allSlugs = [];
    foreach ($candidates as $slugs) {
        foreach ($slugs as $slug) {
            $allSlugs[(string) $slug] = true;
        }
    }
    if (!$allSlugs) {
        return [];
    }

    $slugList = array_keys($allSlugs);
    $placeholders = implode(',', array_fill(0, count($slugList), '?'));
    $found = [];

    try {
        $rows = query(
            "SELECT slug, name FROM beaches
             WHERE publish_status = 'published' AND slug IN ($placeholders)",
            $slugList
        ) ?: [];
        foreach ($rows as $row) {
            $found[$row['slug']] = ['slug' => $row['slug'], 'name' => $row['name']];
        }

        // Old slugs that 301 to a published record resolve to that record.
        $redirects = query(
            "SELECT r.old_slug, b.slug, b.name
             FROM beach_slug_redirects r
             JOIN beaches b ON b.id = r.beach_id
             WHERE b.publish_status = 'published' AND r.old_slug IN ($placeholders)",
            $slugList
        ) ?: [];
        foreach ($redirects as $row) {
            if (!isset($found[$row['old_slug']])) {
                $found[$row['old_slug']] = ['slug' => $row['slug'], 'name' => $row['name']];
            }
        }
    } catch (Throwable $e) {
        // Missing tables (fresh installs) or DB errors: render copy without links.
        return [];
    }

    $resolved = [];
    $usedSlugs = [];
    foreach ($candidates as $key => $slugs) {
        foreach ($slugs as $slug) {
            if (!isset($found[$slug])) {
                continue;
            }
            $beach = $found[$slug];
            if (isset($usedSlugs[$beach['slug']])) {
                break; // Two keys resolved to one record; link it only once.
            }
            $usedSlugs[$beach['slug']] = true;
            $resolved[$key] = $beach + [
                'url' => routeUrl('beach_detail', $lang, ['slug' => $beach['slug']]),
            ];
            break;
        }
    }

    return $resolved;
}
