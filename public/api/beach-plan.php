<?php
/**
 * API: public beach facts for the planner and compare pages.
 *
 * GET  ?index=1                    every published beach, for searching in the browser
 * POST view=plan beach date backup lang   one plan as {html, facts}
 * POST view=shelf ids lang         saved beaches as {html, ids}
 *
 * Read only. A visitor's own choices arrive by POST so they do not reach access
 * logs or caches, are used for this one answer and are never stored. No
 * location is accepted.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/../bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$text = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
// No session is opened here, so the page's language decides the copy.
$lang = $text('lang') === 'es' ? 'es' : 'en';
$_COOKIE['lang'] = $lang;

require_once APP_ROOT . '/inc/beach_plan.php';

if ($method === 'GET' && isset($_GET['index'])) {
    header('Cache-Control: public, max-age=300');
    jsonResponse(['success' => true, 'beaches' => beachPlanIndex()]);
}

header('Cache-Control: no-store');
if ($method !== 'POST') {
    header('Allow: GET, POST');
    jsonResponse(['success' => false, 'error' => 'Method not allowed'], 405);
}

if ($text('view') === 'shelf') {
    $beaches = beachPlanLoad(array_slice(explode(',', substr($text('ids'), 0, 8000)), 0, BEACH_PLAN_MAX_SHELF));
    jsonResponse([
        'success' => true,
        'ids' => array_map('strval', array_column($beaches, 'id')),
        'html' => beachPlanShelfHtml($beaches, $lang, 'device'),
    ]);
}

if ($text('view') === 'plan') {
    $params = beachPlanParams($_POST);
    $beach = beachPlanBySlug($params['beach']);
    if (!$beach) {
        jsonResponse(['success' => false, 'error' => 'Beach not found'], 404);
    }
    $facts = beachPlanFacts($beach, $params['date'], $lang, $params['backup']);
    jsonResponse(['success' => true, 'facts' => $facts, 'html' => beachPlanDetailHtml($facts, $lang, $params)]);
}

jsonResponse(['success' => false, 'error' => 'Unknown view'], 400);
