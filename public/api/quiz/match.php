<?php
/**
 * API: Beach Match Quiz
 * POST /api/quiz/match.php
 *
 * Receives quiz answers and returns matched beaches with scores
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/../bootstrap.php';

require_once APP_ROOT . '/inc/session.php';
if (isset($_COOKIE['BEACH_FINDER_SESSION']) && session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
    session_start();
}

require_once APP_ROOT . '/inc/db.php';
require_once APP_ROOT . '/inc/helpers.php';
require_once APP_ROOT . '/inc/i18n.php';
require_once APP_ROOT . '/inc/quiz_match.php';

header('Content-Type: application/json');

// Only POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'error' => 'Method not allowed'], 405);
}

// Get input
$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input) || $input === []) {
    jsonResponse(['success' => false, 'error' => 'Invalid input'], 400);
}

$answers = quizNormalizeAnswers($input);
// The API path carries no locale, so the page says which one it is showing.
$lang = in_array($input['lang'] ?? null, SUPPORTED_LANGUAGES, true) ? $input['lang'] : getCurrentLanguage();

$beaches = query("SELECT * FROM beaches WHERE publish_status = 'published'") ?: [];
attachBeachMetadata($beaches);
$result = quizMatch($beaches, $answers);

$matches = array_map(static function (array $item) use ($lang): array {
    ['beach' => $beach, 'match' => $match] = $item;
    return [
        'id' => $beach['id'],
        'slug' => $beach['slug'],
        'name' => $beach['name'],
        'municipality' => $beach['municipality'],
        'cover_image' => getBeachImageUrl($beach, 'medium'),
        'google_rating' => $beach['google_rating'],
        'score' => $match['score'],
        'match_type' => $match['type'],
        'match_reasons' => quizReasonTexts($match['reasons'], $lang),
        'miss_reasons' => quizReasonTexts($match['misses'], $lang),
        'reason_codes' => $match['reasons'],
        'miss_codes' => $match['misses'],
        'tags' => $beach['tags'],
        // "Ferry or flight first" / "Boat only": worth knowing before you click.
        'access_note' => beachGettingThere($beach, $lang)['access'],
        'url' => routeUrl('beach_detail', $lang, ['slug' => $beach['slug']]),
        'plan_url' => routeUrl('planner', $lang) . '?beach=' . rawurlencode($beach['slug']),
    ];
}, $result['matches']);

// Persist a shareable quiz result token
$token = bin2hex(random_bytes(16));
$anonId = (string)($_COOKIE['BF_ANON_ID'] ?? '');
if ($anonId === '') {
    $anonId = uuid();
    $secure = getRequestScheme() === 'https';
    setcookie('BF_ANON_ID', $anonId, [
        'expires' => time() + 180 * 24 * 60 * 60,
        'path' => '/',
        'secure' => $secure,
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
}

$quizId = uuid();
$userId = isAuthenticated() ? (string)($_SESSION['user_id'] ?? '') : null;
if ($userId === '') {
    $userId = null;
}

// Best-effort insert (migration adds quiz_results.token; if missing, it will fail silently and the UI can still function)
@execute("
    INSERT INTO quiz_results (id, user_id, session_id, token, answers, matched_beaches, created_at)
    VALUES (:id, :user_id, :session_id, :token, :answers, :matched_beaches, datetime('now'))
", [
    ':id' => $quizId,
    ':user_id' => $userId,
    ':session_id' => $anonId,
    ':token' => $token,
    ':answers' => json_encode($answers + ['lang' => $lang]),
    ':matched_beaches' => json_encode($matches),
]);

jsonResponse([
    'success' => true,
    'matches' => $matches,
    'exact_count' => $result['exact_count'],
    'message' => quizFoundText($result['exact_count'], $lang),
    'results_token' => $token,
    'results_url' => routeUrl('quiz_results', $lang) . '?token=' . $token,
    'total_scored' => count($beaches)
]);
