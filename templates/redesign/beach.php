<?php
/**
 * Redesign v2 — beach profile template.
 * Rendered inside <main> (header.php already output <head> + body + rd nav).
 * Expects from beach.php scope: $beach (with tags/amenities/tips/gallery/
 * features), $arrival, $getting, $faqs, $lang, $extendedSections, $reviews, $userReviewCount,
 * $avgUserRating, $beachReferralHero, $beachReferralMid, $beachReferralBottom.
 *
 * Content parity with the classic beach page is a launch requirement — every
 * classic block (extended CMS sections, gallery, visitor photos, reviews,
 * amenities, related guides/similar beaches/tag links, referral slots) must
 * render here too. Interactive dialogs are the shared components/beach/
 * modals.php, wired via the same data-action hooks as classic.
 */
require_once APP_ROOT . '/inc/island_chart.php';
require_once APP_ROOT . '/inc/weather.php';
require_once APP_ROOT . '/inc/tours.php';
require_once APP_ROOT . '/inc/listings.php';
require_once APP_ROOT . '/inc/google_photos.php';

$isEs = ($lang ?? 'en') === 'es';
$tags = $beach['tags'] ?? [];
$amenities = $beach['amenities'] ?? [];
$lat = (float) ($beach['lat'] ?? 0);
$lng = (float) ($beach['lng'] ?? 0);
$region = islandRegionForMunicipality($beach['municipality'] ?? '');
// Pure region names — the hero and location card render "municipality ·
// regionLabel", so a label that embeds a municipality would duplicate it
// (e.g. "Fajardo · East · Fajardo").
$regionLabel = [
    'metro' => 'Metro', 'north' => $isEs ? 'Costa Norte' : 'North Coast', 'west' => 'Porta del Sol',
    'south' => $isEs ? 'Costa Sur' : 'South Coast', 'east' => $isEs ? 'Costa Este' : 'East Coast', 'cays' => $isEs ? 'Los Cayos' : 'The Cays',
][$region] ?? '';
$access = strtolower((string) ($beach['access_label'] ?? ''));
$accessProfile = beachAccessProfile($beach);
$isBoat = $accessProfile['boat_only'];
$accessBookingUnconfirmed = $accessProfile['unconfirmed'];
// Beaches that need more than a directions link get the ordered steps section.
$hasGettingSteps = $getting['steps'] !== [];
$byBoatPhrase = str_contains($access, 'kayak')
    ? ($isEs ? 'en bote o kayak' : 'by boat or kayak')
    : ($isEs ? 'en bote' : 'by boat');
// "Cayo Icacos (La Cordillera)" → main name + secondary line, so the
// parenthetical doesn't wrap mid-"(...)" in the hero title
$nameMain = trim((string) $beach['name']);
$nameAlt = '';
if (preg_match('/^(.*\S)\s*\((.+)\)$/', $nameMain, $nmParts)) {
    $nameMain = $nmParts[1];
    $nameAlt = $nmParts[2];
}
// Localized display values. $access above stays English — it drives logic
// checks (boat/hike/walk), while these feed rendered text. Translated _es
// columns fall back to English when the translation hasn't been backfilled.
$accessLabel = $isEs ? getAccessLabelTranslated(trim((string) ($beach['access_label'] ?? ''))) : trim((string) ($beach['access_label'] ?? ''));
$bestTime = ($isEs && !empty($beach['best_time_es'])) ? $beach['best_time_es'] : (string) ($beach['best_time'] ?? '');
$safetyInfo = ($isEs && !empty($beach['safety_info_es'])) ? $beach['safety_info_es'] : (string) ($beach['safety_info'] ?? '');
$parkingDetails = trim(($isEs && !empty($beach['parking_details_es'])) ? $beach['parking_details_es'] : (string) ($beach['parking_details'] ?? ''));
$surf = strtolower((string) ($beach['surf'] ?? ''));
// The only rating shown is a real one: user average, else Google.
$rating = (float) ($beach['avg_user_rating'] ?? 0);
if ($rating <= 0) {
    $rating = (float) ($beach['google_rating'] ?? 0);
}
$reviewCountGoogle = (int) ($beach['google_review_count'] ?? 0);
// $lat/$lng are display pins: the arrival link never uses them.
$arrivalUrl = $arrival['external'] ? $arrival['url'] : '#getting-there';
$renderArrivalButton = function () use ($arrival, $arrivalUrl): void {
    ?><a class="btn coral" href="<?= h($arrivalUrl) ?>"<?php if ($arrival['external']): ?> target="_blank" rel="noopener"<?php endif; ?><?php if ($arrival['note'] !== ''): ?> title="<?= h($arrival['note']) ?>"<?php endif; ?> data-bf-track="<?= $arrival['external'] ? 'directions' : 'getting-there' ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 2 3 21l9-4 9 4z"/></svg><?= h($arrival['label']) ?></a><?php
};

// hero image (real <img> with srcset for LCP + image search, like classic)
$heroSrcset = getBeachImageSrcset($beach);
if (!$heroSrcset) {
    $heroAttrs = getResponsiveImageAttrs(getBeachImageUrl($beach, 'large'), '100vw');
    $heroSrcset = $heroAttrs['srcset'] ?? '';
}

// hero chips from real tags (top 3) + boat-only badge
$chipTags = array_slice($tags, 0, 3);

// weather (cached; degrade gracefully)
$weather = null;
try { if ($lat && $lng) { $weather = getWeatherForLocation($lat, $lng); } } catch (\Throwable $e) { $weather = null; }
$cur = $weather['current'] ?? [];
$fmtTime = function ($iso) {
    if (!$iso) return '—';
    $ts = strtotime($iso);
    return $ts ? date('g:i a', $ts) : '—';
};
$uvLabel = function ($uv) use ($isEs) {
    $uv = (float) $uv;
    if ($uv < 3) return [$isEs ? 'Bajo' : 'Low', 'g'];
    if ($uv < 6) return [$isEs ? 'Moderado' : 'Moderate', 'a'];
    if ($uv < 8) return [$isEs ? 'Alto' : 'High', 'r'];
    return [$isEs ? 'Muy alto' : 'Very high', 'r'];
};

// at-a-glance card derived from fields (localized; data-conditional).
// One card, four zones; every fact renders exactly once: status facts →
// best-for/amenity chips → getting-there/best-time prose rows.
$swimTile = in_array($surf, ['calm', 'small'], true)
    ? [$isEs ? 'Revisa el oleaje' : 'Check the surf', 'g']
    : ($surf === 'large'
        ? [$isEs ? 'Oleaje fuerte' : 'Strong surf', 'r']
        : [$isEs ? 'Verifica condiciones' : 'Check conditions', 'a']);
$snorkelGood = (bool) array_filter($tags, fn($t) => str_contains(strtolower($t), 'snorkel') || str_contains(strtolower($t), 'reef'));
// Values kept to one short line so the four fact columns stay aligned.
$glanceFacts = [
    ['🏊', $isEs ? 'Nadar' : 'Swimming', $swimTile[0], $swimTile[1]],
    ['🤿', 'Snorkel', $snorkelGood ? ($isEs ? 'Bueno — arrecife' : 'Great — reef') : ($isEs ? 'Limitado' : 'Limited'), $snorkelGood ? 'g' : 'a'],
    ['👨‍👩‍👧‍👦', $isEs ? 'Familia' : 'Family', !empty($beach['safe_for_children']) ? ($isEs ? 'Apta para familias' : 'Family-friendly') : ($isEs ? 'Con precaución' : 'Use caution'), !empty($beach['safe_for_children']) ? 'g' : 'a'],
];
if ($access !== '' || $hasGettingSteps) {
    // Boat access is logistics, not danger — amber, not red. The optional 5th
    // element is a [href, label] link rendered after the value.
    $glanceFacts[] = [
        $isBoat ? '🛥️' : ($accessProfile['crossing'] ? '⛴️' : '🧭'),
        $isEs ? 'Acceso' : 'Access',
        $getting['access'] !== '' ? $getting['access'] : ucfirst($accessLabel),
        ($hasGettingSteps || $arrival['kind'] === 'map' || $accessProfile['mode'] === 'walk') ? 'a' : 'g',
        $hasGettingSteps ? ['#getting-there', $isEs ? 'Ver pasos →' : 'See steps →'] : null,
    ];
}

$heroAccess = $accessLabel;
// A boat-only cay has no parking lot: the parking prose is meaningless there
// ("parking is limited due to the remote location") — suppress it everywhere.
$heroParking = $isBoat ? '' : $parkingDetails;

// AI at-a-glance summary (same generator as classic); falls back to nothing.
// Boat-only beaches lead with the fact that changes the visitor's plan
// instead of the generic tag restatement.
$aiSummary = trim((string) generateAtAGlanceSummary($beach, $lang));
if ($isBoat && empty($beach['practical_reviewed_at'])) {
    $aiSummary = $isEs
        ? 'A ' . $nameMain . ' solo se llega ' . $byBoatPhrase . '. ' . $getting['summary']
        : 'You can only reach ' . $nameMain . ' ' . $byBoatPhrase . '. ' . $getting['summary'];
}

// about text — real content only, no fabricated fallback
$about = $isEs && !empty($beach['description_es']) ? $beach['description_es'] : ($beach['description'] ?? '');
$aboutParas = array_values(array_filter(array_map('trim', preg_split('/\n{2,}|\r\n\r\n/', $about) ?: [$about]), fn($p) => $p !== ''));

// tips — real tips only; section is skipped entirely when there are none
$tipList = [];
foreach (($beach['tips'] ?? []) as $t) {
    $txt = $isEs && !empty($t['tip_es']) ? $t['tip_es'] : ($t['tip'] ?? '');
    if ($txt) { $tipList[] = $txt; }
}
if (!$tipList && !empty($beach['local_tips']) && empty($beach['practical_reviewed_at'])) {
    $tipList = array_values(array_filter(array_map('trim', preg_split('/\n|•|\r/', (string) ($isEs ? ($beach['local_tips_es'] ?? $beach['local_tips']) : $beach['local_tips'])))));
}
// Generated tips need the same boat-beach scrub as the prose: no parking
// advice on a cay. Also collapse duplicate "bring snorkel gear" tips,
// keeping the most detailed one.
if ($isBoat) {
    $tipList = array_values(array_filter($tipList, fn($t) => !preg_match('/parking|estacionamiento/i', $t)));
}
$gearTips = array_values(array_filter($tipList, fn($t) => preg_match('/snorkel\S*\s+gear|gear\S*\s+de\s+esn[oó]rquel|equipo\s+de\s+esn[oó]rquel/iu', $t)));
if (count($gearTips) > 1) {
    usort($gearTips, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $tipList = array_values(array_diff($tipList, array_slice($gearTips, 1)));
}
$tipList = array_slice($tipList, 0, 6);

// $faqs arrive pre-filtered from beach.php (parking on boat beaches,
// best-time dupes) so the FAQ JSON-LD schema always matches this section.

// extended CMS sections — same grouping/order as classic extended-sections.php
$xPlanTypes = ['what_to_bring'];
$xAboutTypes = ['history', 'nearby'];
$xPlan = []; $xAbout = []; $xOther = [];
foreach (($extendedSections ?? []) as $s) {
    // getting_there feeds the Getting there section; best_time is the glance
    // card's row; local_tips duplicates the Local tips section. None of them
    // earn a second rendering as an accordion.
    if ($s['section_type'] === 'local_tips' && !empty($beach['practical_reviewed_at'])) { $xPlan[] = $s; continue; }
    if (in_array($s['section_type'], ['getting_there', 'best_time', 'local_tips'], true)) continue;
    if (in_array($s['section_type'], $xPlanTypes, true)) $xPlan[] = $s;
    elseif (in_array($s['section_type'], $xAboutTypes, true)) $xAbout[] = $s;
    else $xOther[] = $s;
}
$xGroups = array_filter([
    [$isEs ? 'Planifica Tu Visita' : 'Plan Your Visit', $xPlan],
    [$isEs ? 'Sobre Esta Playa' : 'About This Beach', array_merge($xAbout, $xOther)],
], fn($g) => !empty($g[1]));

// related content
$relatedGuides = getRelatedGuides($tags, 3);
// The safety + transportation guides used to live under Getting there &
// safety — they join the guide list here (deduped by URL, capped at 5).
$fixedGuides = [['url' => routeUrl('guide_safety', $lang), 'title' => $isEs ? 'Consejos de seguridad para playas de Puerto Rico' : 'Beach safety tips for Puerto Rico']];
if (!$isBoat) {
    $fixedGuides[] = ['url' => routeUrl('guide_transportation', $lang), 'title' => $isEs ? 'Cómo llegar a las playas: carro, ferry o Uber' : 'Getting to Puerto Rico beaches by car, ferry, or Uber'];
}
$seenGuideUrls = [];
$relatedGuides = array_values(array_filter(array_merge($relatedGuides, $fixedGuides), function ($g) use (&$seenGuideUrls) {
    if (in_array($g['url'], $seenGuideUrls, true)) return false;
    $seenGuideUrls[] = $g['url'];
    return true;
}));
$relatedGuides = array_slice($relatedGuides, 0, 5);
$similarBeaches = getSimilarBeaches($beach['id'], $tags, 4);
$nearby = array_slice(getNearbyBeaches((string) $beach['id'], $lat, $lng, 4) ?: [], 0, 4);
$cardImageUrl = function (array $row, string $size = 'medium'): string {
    return getBeachImageUrl($row, $size);
};

// visitor photos (published) — same source as classic photos.php
$userPhotos = query("SELECT p.id, p.filename, p.caption, p.created_at, u.name as user_name FROM beach_photos p LEFT JOIN users u ON p.user_id = u.id WHERE p.beach_id = :beach_id AND p.status = 'published' ORDER BY p.created_at DESC LIMIT 12", [':beach_id' => $beach['id']]);
$totalUserPhotos = (int) (queryOne("SELECT COUNT(*) as count FROM beach_photos WHERE beach_id = :beach_id AND status = 'published'", [':beach_id' => $beach['id']])['count'] ?? 0);
$hasGallery = !empty($beach['gallery']);
$showGooglePhotos = !empty($beach['place_id']) && googlePhotosAvailable();
$hasPhotosContent = $hasGallery || !empty($userPhotos);
$hasReviewsContent = !empty($reviews);
$beachDetailUrl = routeUrl('beach_detail', $lang, ['slug' => $beach['slug']]);
$photoLoginUrl = routeUrl('login', $lang) . '?redirect=' . urlencode($beachDetailUrl . '#photos');
$reviewLoginUrl = routeUrl('login', $lang) . '?redirect=' . urlencode($beachDetailUrl . '#reviews');
$photoActionArgs = '["' . h($beach['id']) . '","' . h(addslashes($beach['name'])) . '"]';
$reviewActionArgs = $photoActionArgs;
// best-for chips deduped against the status facts above — calm/snorkel/
// family/swimming signals already render as tone-colored tiles
$factCoveredTags = ['calm-waters', 'snorkeling', 'family-friendly', 'swimming'];
$bestForChips = array_slice(array_map(fn($t) => getTagLabel($t), array_values(array_diff($tags, $factCoveredTags))), 0, 4);
// glance getting-there row carries the access mode only — parking, lifeguard,
// and safety facts live in the Know-before-you-go card on the right
$gettingBody = $heroAccess !== '' && !$hasGettingSteps && $arrival['kind'] !== 'map'
    ? ucfirst($heroAccess) . '. ' . $getting['summary']
    : $getting['summary'];
// First sentence (or ~110 chars) for the glance card's one-line prose rows;
// full detail lives in the sections the subnav already links to.
$firstSentence = function (string $s, int $max = 110): string {
    $s = trim($s);
    if ($s === '') {
        return '';
    }
    if (preg_match('/^(.{10,' . $max . '}?[.!?])\s/u', $s . ' ', $m)) {
        return $m[1];
    }
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max), ' ,;') . '…' : $s;
};

// Honest, data-conditional advisories — this replaces the invented Beach
// Score. Only real caution-worthy facts render; no advisories, no card.
// Item shape: [icon, title, body, href|null, linkLabel|null, isDanger].
// Amber = logistics/planning; red (isDanger) = genuine hazards.
$adviseItems = [];
if ($hasGettingSteps) {
    $adviseItems[] = [$isBoat ? '🛥️' : ($accessProfile['crossing'] ? '⛴️' : '🧭'), $getting['access'], $getting['summary'],
        '#getting-there', $isEs ? 'Ver pasos →' : 'See steps →', false];
} elseif (str_contains($access, 'hike') || str_contains($access, 'walk')) {
    $adviseItems[] = ['🥾', $isEs ? 'Se llega a pie' : 'Reached on foot', ucfirst($accessLabel) . '.', null, null, false];
}
// Surf hazard from the structured surf column — dangerous beaches get a real
// warning even where the generated safety prose is pure boilerplate.
$surfWarn = ($surf === 'large');
if ($surfWarn) {
    $adviseItems[] = ['🌊', $isEs ? 'Oleaje fuerte' : 'Powerful surf',
        $isEs ? 'Olas y corrientes fuertes — evalúa las condiciones antes de entrar al agua.' : 'Strong waves and currents — judge conditions before entering the water.', null, null, true];
}
// Beach-specific safety lead: whatever the safety prose says BEFORE the
// generated boilerplate block ("No lifeguards are present…" onward).
$safetyLead = trim((string) preg_replace('/\s*(No lifeguards?|No hay salvavidas|Lifeguard coverage is not|Lifeguard service is listed|No se ha confirmado servicio de salvavidas|Se indica servicio de salvavidas)\b.*$/su', '', $safetyInfo));
if ($safetyLead !== '' && !($surfWarn && preg_match('/surf|oleaje/i', $safetyLead))) {
    if (mb_strlen($safetyLead) > 200) {
        $safetyLead = $firstSentence($safetyLead, 180);
    }
    $adviseItems[] = ['⚠️', $isEs ? 'Atención' : 'Heads up', $safetyLead, null, null, true];
}
// Lifeguards: no record is not the same as no lifeguard (inc/beach_facts.php).
$lifeguardStatus = beachAmenityStatus($beach, 'lifeguard');
if ($lifeguardStatus !== BEACH_FACT_LISTED && empty($beach['practical_reviewed_at'])) {
    $adviseItems[] = ['🛟', trustText('lifeguard_unconfirmed', $lang),
        ($lifeguardStatus === BEACH_FACT_CONFLICT ? beachLifeguardSentence($beach, $lang) . ' ' : '') . trustText('lifeguard_advice', $lang), null, null, false];
}
if (!$isBoat && $heroParking !== '') {
    $adviseItems[] = ['🅿️', $isEs ? 'Estacionamiento' : 'Parking', $heroParking, null, null, false];
}
if (count($amenities) < 2) {
    $adviseItems[] = ['🚻', $isEs ? 'Pocos servicios confirmados' : 'Few facilities confirmed',
        $isEs ? 'Lleva agua, sombra y comida para el día.' : 'Bring water, shade, and food for the day.', null, null, false];
}
$similarReason = function (array $row) use ($tags, $isEs): string {
    $shared = array_values(array_intersect($tags, $row['tags'] ?? []));
    if (!empty($shared)) {
        $labels = array_map(fn($t) => getTagLabel($t), array_slice($shared, 0, 2));
        return ($isEs ? 'Similares: ' : 'Similar: ') . implode(' · ', $labels);
    }
    return $isEs ? 'Ambiente parecido' : 'Similar beach feel';
};
// Each right-rail section shares the left column's grammar: an .eyebrow label
// on the page background, then a plain card. Labels on both columns sit on
// the same baseline at the top of the grid.
$renderConditionsCard = function (string $extraClass = '') use ($cur, $uvLabel, $weather, $fmtTime, $isEs, $beach): void {
    ?>
    <section class="side-sec <?= h($extraClass) ?>">
    <div class="side-head"><span class="eyebrow"><?= h($isEs ? 'Condiciones hoy' : 'Conditions today') ?></span></div>
    <div class="card conditions-card">
      <?php if ($cur): $uv = $uvLabel($cur['uv_index'] ?? 0);
            // US territory: wind in mph (API reports km/h). Humidity dropped —
            // feels-like already carries it.
            $windMph = (int) round(((float) ($cur['wind_speed'] ?? 0)) * 0.621371); ?>
      <div class="cond-now"><span class="t"><?= round((float) ($cur['temperature'] ?? 0)) ?>°</span><span class="d"><?= h($cur['description'] ?? '') ?> · <?= h($isEs ? 'se siente' : 'feels like') ?> <?= round((float) ($cur['feels_like'] ?? ($cur['temperature'] ?? 0))) ?>°</span></div>
      <div class="cond-row">
        <span style="color:<?= $uv[1] === 'r' ? 'var(--coral)' : ($uv[1] === 'a' ? '#8A6508' : 'var(--green)') ?>">☀ UV <?= h($uv[0]) ?></span>
        <span>💨 <?= h($isEs ? 'Viento' : 'Wind') ?> <?= $windMph ?> mph</span>
      </div>
      <?php // Editorial sargassum status (232 beaches have it) — "reported"
            // carries the honest hedge that it's not a live measurement.
            $sarg = strtolower(trim((string) ($beach['sargassum'] ?? '')));
            if ($sarg !== ''): ?>
      <div class="cond-row" style="margin-top:8px">
        <span style="color:<?= $sarg === 'none' ? 'var(--green)' : '#8A6508' ?>">🌿 <?= h($isEs
            ? 'Sargazo: ' . ($sarg === 'none' ? 'ninguno reportado' : ($sarg === 'light' ? 'ligero reportado' : $sarg . ' reportado'))
            : 'Sargassum: ' . ($sarg === 'none' ? 'none reported' : $sarg . ' reported')) ?></span>
      </div>
      <?php endif; ?>
      <div class="suntimes"><span>☀ <?= h($isEs ? 'Amanecer' : 'Sunrise') ?> <b><?= $fmtTime($weather['sunrise'] ?? null) ?></b></span><span>🌙 <?= h($isEs ? 'Atardecer' : 'Sunset') ?> <b><?= $fmtTime($weather['sunset'] ?? null) ?></b></span></div>
      <?php else: ?>
      <p style="font-size:.85rem;color:var(--ink-60)"><?= h($isEs ? 'Clima no disponible ahora.' : 'Live conditions unavailable right now.') ?></p>
      <?php endif; ?>
      <button class="checkin-link" type="button" data-action="openCheckinModal" data-action-args='<?= h(json_encode([$beach['id'], $beach['name']])) ?>'>✔ <?= h($isEs ? '¿Estás aquí hoy? Haz check in' : 'Been here today? Check in') ?></button>
    </div>
    </section>
    <?php
};
$renderLocationCard = function (string $extraClass = '') use ($isEs, $lat, $lng, $beach, $regionLabel): void {
    ?>
    <section class="side-sec loc-sec <?= h($extraClass) ?>">
    <div class="side-head">
      <span class="eyebrow"><?= h($isEs ? 'Dónde queda' : 'Where it is') ?></span>
      <div class="locseg"><button class="on" data-loc="chart" type="button"><?= h($isEs ? 'Mapa' : 'Chart') ?></button><button data-loc="sat" type="button"><?= h($isEs ? 'Satélite' : 'Satellite') ?></button></div>
    </div>
    <div class="card loc-card">
      <div class="loc-chart"><?= renderIslandLocator($lat, $lng) ?></div>
      <div class="loc-sat" style="display:none"></div>
      <div class="loc-note"><span><?= h($beach['municipality']) ?><?= $regionLabel ? ' · ' . h($regionLabel) : '' ?></span><b><?= number_format($lat, 2) ?>°N <?= number_format(abs($lng), 2) ?>°W</b></div>
    </div>
    </section>
    <?php
};
$renderAdvisoryCard = function (string $extraClass = '') use ($isEs, $adviseItems): void {
    if ($adviseItems === []) {
        return;
    }
    ?>
    <section class="side-sec <?= h($extraClass) ?>">
    <div class="side-head"><span class="eyebrow"><?= h($isEs ? 'Antes de ir' : 'Know before you go') ?></span></div>
    <div class="card advise-card">
      <?php foreach ($adviseItems as [$aIcon, $aTitle, $aBody, $aHref, $aLabel, $aDanger]): ?>
      <div class="advise<?= $aDanger ? ' warn' : '' ?>"><span class="ic" aria-hidden="true"><?= $aIcon ?></span><div>
        <b><?= h($aTitle) ?></b>
        <p><?= h($aBody) ?><?php if ($aHref !== null): ?> <a href="<?= h($aHref) ?>"><?= h($aLabel) ?></a><?php endif; ?></p>
      </div></div>
      <?php endforeach; ?>
    </div>
    </section>
    <?php
};

// favorite state for the hero Save button (session is active here)
$isFavorite = false;
if (isAuthenticated() && !empty($_SESSION['user_id'])) {
    $isFavorite = (bool) queryOne(
        'SELECT 1 AS f FROM user_favorites WHERE user_id = :u AND beach_id = :b',
        [':u' => $_SESSION['user_id'], ':b' => $beach['id']]
    );
}

$subnav = array_values(array_filter([
    ['overview', $isEs ? 'Vistazo' : 'Overview', true],
    ['getting-there', trustText('getting_there', $lang), $hasGettingSteps],
    ['tours', 'Tours', !$accessBookingUnconfirmed],
    ['about', $isEs ? 'Sobre' : 'About', !empty($aboutParas)],
    ['tips', $isEs ? 'Consejos' : 'Tips', !empty($tipList)],
    ['photos', $isEs ? 'Fotos' : 'Photos', true],
    ['reviews', $isEs ? 'Reseñas' : 'Reviews', true],
    ['nearby', $isEs ? 'Cercanas' : 'Nearby', !empty($nearby)],
    ['faq', $isEs ? 'Preguntas' : 'FAQ', !empty($faqs)],
], fn($i) => $i[2]));
?>
<div class="rd rd-beach" data-bf-beach-id="<?= h($beach['id']) ?>"
     data-bf-beach-slug="<?= h($beach['slug']) ?>"
     data-bf-municipality="<?= h($beach['municipality']) ?>" data-bf-source="beach_detail">

<header class="hero">
  <?php if (!empty($beach['cover_image'])): ?>
  <img class="hero-photo" src="<?= h(getBeachImageUrl($beach, 'large')) ?>"
       data-fallback-src="/images/beaches/placeholder-beach.webp"
       <?php if ($heroSrcset): ?>srcset="<?= h($heroSrcset) ?>" sizes="100vw"<?php endif; ?>
       alt="<?= h(getBeachImageAlt($beach, 'scenic beach view')) ?>"
       fetchpriority="high">
  <?php else: ?>
  <div class="hero-photo hero-photo-fallback"></div>
  <?php endif; ?>
  <div class="hero-scrim"></div>
  <?php if ($isBoat && !$accessBookingUnconfirmed): ?><div class="h-sticker">solo en bote<small>boat access only</small></div><?php endif; ?>
  <?php if ($showGooglePhotos): ?>
  <button type="button" class="hero-photos-pill" data-action="openGooglePhotos" data-action-args='["<?= h($beach['slug']) ?>"]'>📷 <?= h($isEs ? 'Ver fotos' : 'View photos') ?></button>
  <?php endif; ?>

  <div class="wrap" style="width:100%">
    <div class="crumb">
      <a href="<?= h(routeUrl('home', $lang)) ?>"><?= h($isEs ? 'Inicio' : 'Home') ?></a> /
      <a href="<?= h(routeUrl('municipality', $lang, ['municipality' => strtolower(str_replace(' ', '-', stripAccents($beach['municipality'])))])) ?>"><?= h($beach['municipality']) ?></a> /
      <?= h($beach['name']) ?>
    </div>
  </div>

  <div class="wrap hero-body" style="width:100%">
    <div class="h-tags">
      <?= $apexEntry ?? '' ?>
      <?php foreach ($chipTags as $t): ?><span class="h-tag"><?= h(getTagLabel($t)) ?></span><?php endforeach; ?>
    </div>
    <h1 class="h-title"><?= h($nameMain) ?><?php if ($nameAlt !== ''): ?> <span class="h-title-alt"><?= h($nameAlt) ?></span><?php endif; ?></h1>
    <div class="h-sub"><?= h($beach['municipality']) ?><?= $regionLabel ? ' · ' . h($regionLabel) : '' ?></div>
    <?php if ($accessProfile['crossing'] || $accessBookingUnconfirmed || $arrival['kind'] === 'map'): ?>
    <p class="h-arrive"><?= h($getting['summary']) ?></p>
    <?php endif; ?>
    <?php if ($rating > 0): ?>
    <a class="h-rating" href="#reviews">
      <span class="stars" aria-hidden="true"><?= str_repeat('★', (int) round($rating)) . str_repeat('☆', 5 - (int) round($rating)) ?></span>
      <span><?= $reviewCountGoogle ? 'Google ' : '' ?><?= number_format($rating, 1) ?><?= $reviewCountGoogle ? ' · ' . number_format($reviewCountGoogle) . ' ' . ($isEs ? 'reseñas' : 'reviews') : '' ?></span>
    </a>
    <?php endif; ?>
    <div class="h-command">
      <div class="h-actions">
        <?php $renderArrivalButton(); ?>
        <?php if ($isBoat && !$accessBookingUnconfirmed): ?>
        <a class="btn" href="#tours" data-bf-track="hero-tours">⛵ <?= h($isEs ? 'Ver tours' : 'See tours') ?></a>
        <?php endif; ?>
        <button class="btn" type="button" id="sticky-favorite-btn"
                data-action="toggleStickyFavorite"
                aria-pressed="<?= $isFavorite ? 'true' : 'false' ?>">
          <span id="sticky-favorite-icon" aria-hidden="true"><?= $isFavorite ? '❤️' : '🤍' ?></span> <?= h($isEs ? 'Guardar' : 'Save') ?>
        </button>
        <button class="btn" type="button" data-action="shareBeach" data-action-args='["<?= h($beach['slug']) ?>","<?= h(addslashes($beach['name'])) ?>"]'>↗ <?= h($isEs ? 'Compartir' : 'Share') ?></button>
      </div>
    </div>
  </div>
</header>

<nav class="subnav"><div class="wrap">
  <?php foreach ($subnav as $i => $s): ?>
  <a href="#<?= h($s[0]) ?>"<?= $i === 0 ? ' class="on"' : '' ?>><?= h($s[1]) ?></a>
  <?php endforeach; ?>
</div></nav>

<?php if (($beachReferralHero ?? '') !== ''): ?>
<div class="wrap" style="margin-top:18px"><?= $beachReferralHero ?></div>
<?php endif; ?>

<div class="wrap"><?php if (is_file(APP_ROOT . "/components/visit-planner.php")) include APP_ROOT . "/components/visit-planner.php"; ?></div>
<div class="wrap"><div class="body">
  <main>
    <section id="overview" class="block">
      <span class="eyebrow"><?= h($isEs ? 'Vistazo' : 'At a glance') ?></span>
      <?php if ($aiSummary !== ''): ?><p class="lead" style="margin:8px 0 18px"><?= h($aiSummary) ?></p>
      <?php elseif (!empty($aboutParas)): ?><p class="lead" style="margin:8px 0 18px"><?= h(mb_strlen($aboutParas[0]) > 220 ? mb_substr($aboutParas[0], 0, 220) . '…' : $aboutParas[0]) ?></p><?php endif; ?>
      <div class="glance-card" aria-label="<?= h($isEs ? 'Resumen rápido' : 'Quick snapshot') ?>">
        <?php // Every row shares one anatomy: caps label line (small inline
              // icon + text) over a content line, all on the card's left grid. ?>
        <div class="glance-facts">
          <?php foreach ($glanceFacts as $g): ?>
          <div class="gfact"><div class="k"><span class="ic" aria-hidden="true"><?= $g[0] ?></span><?= h($g[1]) ?></div><div class="v <?= $g[3] ?>"><?= h($g[2]) ?><?php if (!empty($g[4])): ?> · <a class="vlink" href="<?= h($g[4][0]) ?>"><?= h($g[4][1]) ?></a><?php endif; ?></div></div>
          <?php endforeach; ?>
        </div>
        <?php // One merged chip row: activity tags + checked amenities. The
              // "limited amenities" case now lives in the advisory card. ?>
        <?php if (!empty($bestForChips) || !empty($amenities)): ?>
        <div class="glance-chips">
          <div class="chiprow">
            <div class="k"><?= h($isEs ? 'Ideal para' : 'Best for') ?></div>
            <ul>
              <?php foreach ($bestForChips as $chip): ?><li><?= h($chip) ?></li><?php endforeach; ?>
              <?php foreach ($amenities as $amenity): ?><li>✓ <?= h($amenity === 'lifeguard' ? trustText('lifeguard_listed', $lang) : getAmenityLabel($amenity)) ?></li><?php endforeach; ?>
            </ul>
          </div>
        </div>
        <?php endif; ?>
        <div class="glance-plan">
          <?php // #getting-there is the target of every "how to get there" link. ?>
          <div class="gplan"<?= $hasGettingSteps ? '' : ' id="getting-there"' ?>><div class="k"><span class="ic" aria-hidden="true"><?= $isBoat ? '🛥️' : '🧭' ?></span><?= h($isEs ? 'Cómo llegar' : 'Getting there') ?></div><p><?= h($gettingBody) ?><?php if ($hasGettingSteps): ?> <a class="more" href="#getting-there"><?= h($isEs ? 'Ver pasos →' : 'See steps →') ?></a><?php endif; ?></p></div>
          <?php if ($bestTime !== ''): ?>
          <div class="gplan"><div class="k"><span class="ic" aria-hidden="true">📅</span><?= h($isEs ? 'Mejor época' : 'Best time') ?></div><p><?= h($firstSentence($bestTime)) ?></p></div>
          <?php endif; ?>
        </div>
      </div>
      <?php $planBeach = $beach; include APP_ROOT . '/components/beach/plan-actions.php'; ?>
    </section>

    <?php if ($hasGettingSteps) { include APP_ROOT . '/components/beach/getting-there.php'; } ?>

    <section class="mobile-planning block" aria-label="<?= h($isEs ? 'Planificación rápida' : 'Quick planning') ?>">
      <?php $renderAdvisoryCard('mobile-card'); ?>
      <?php $renderConditionsCard('mobile-card'); ?>
      <?php $renderLocationCard('mobile-card'); ?>
    </section>

    <?= renderToursSection($beach, $lang, 'redesign') ?>

    <?php if (!empty($aboutParas)): ?>
    <section id="about" class="block prose">
      <h2 class="h2"><?= h(($isEs ? 'Sobre ' : 'About ') . $nameMain) ?></h2>
      <?php // Feature chips dropped: a third chip vocabulary that restated the
            // hero tags and the prose above. ?>
      <?php foreach ($aboutParas as $p): ?><p><?= h($p) ?></p><?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if (!empty($tipList)): ?>
    <section id="tips" class="block">
      <h2 class="h2"><?= h($isEs ? 'Consejos' : 'Local tips') ?></h2>
      <div class="tips">
        <?php foreach ($tipList as $t): ?><div class="tip"><span class="ck">✔</span><span><?= h($t) ?></span></div><?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php // Mid-content referral anchor (beach_referral_placements
          // anchor_key='mid_content'), between the visitor content and the
          // extended sections so offers sit beside planning intent. ?>
    <?php if (($beachReferralMid ?? '') !== ''): ?>
    <section class="block" aria-label="<?= h($isEs ? 'Opciones de reserva' : 'Booking options') ?>">
      <div class="card refslot"><?= $beachReferralMid ?></div>
    </section>
    <?php endif; ?>

    <?php if (!empty($xGroups)): ?>
    <section class="block xsecs">
      <?php foreach ($xGroups as [$groupLabel, $groupSections]): ?>
      <div class="grouplab"><span><?= h($groupLabel) ?></span><i></i></div>
      <?php foreach ($groupSections as $section):
          $xHeading = ($isEs && !empty($section['heading_es'])) ? $section['heading_es'] : $section['heading'];
          $xContent = ($isEs && !empty($section['content_es'])) ? $section['content_es'] : $section['content'];
          $xIdMap = ['local_tips' => 'extended-tips'];
          $xId = 'section-' . str_replace('_', '-', $xIdMap[$section['section_type']] ?? $section['section_type']);
      ?>
      <details id="<?= h($xId) ?>" class="xsec"<?= $accessBookingUnconfirmed ? ' open' : '' ?>>
        <summary><span><?= h($xHeading) ?></span><b>+</b></summary>
        <div class="xbody prose"><?= sanitizeContentHtml($xContent) ?></div>
      </details>
      <?php endforeach; ?>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php // Boat beaches: the access story lives in the tours section (the
          // glance card links there), so this section is pure safety. The
          // best-time guide link was the 4th best-time instance — gone; the
          // remaining links stay on this section's actual topics. ?>
    <section id="photos" class="block">
      <div class="secrow">
        <h2 class="h2"><?= h($isEs ? 'Fotos' : 'Photos') ?><?php if ($totalUserPhotos > 0): ?> <small>(<?= $totalUserPhotos ?>)</small><?php endif; ?></h2>
        <?php // Contribution CTAs live in the contrib band above — this row
              // keeps only the Google photos viewer. ?>
        <?php if ($showGooglePhotos): ?>
        <button class="btn" type="button" data-action="openGooglePhotos" data-action-args='["<?= h($beach['slug']) ?>"]'>📷 <?= h($isEs ? 'Fotos de Google Maps' : 'Photos from Google Maps') ?></button>
        <?php endif; ?>
      </div>
      <?php if ($hasGallery): ?>
      <div class="gal">
        <?php foreach (($beach['gallery_meta'] ?? []) as $idx => $g): ?>
        <figure class="gal-item">
          <img src="<?= h($g['image_url']) ?>" alt="<?= h(($g['alt_text'] ?? '') !== '' ? $g['alt_text'] : $beach['name'] . ' — ' . ($isEs ? 'foto' : 'photo') . ' ' . ($idx + 1)) ?>" loading="lazy" data-gallery-index="<?= $idx ?>" data-action="openLightbox" data-action-args='[<?= $idx ?>]'>
          <?php if (($g['credit'] ?? '') !== ''): ?><figcaption><?= h($g['credit']) ?></figcaption><?php endif; ?>
        </figure>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if (!empty($userPhotos)): ?>
      <div class="vphotos">
        <?php foreach ($userPhotos as $photo): ?>
        <button type="button" data-action="openPhotoModal" data-action-args='["/uploads/photos/<?= h($photo['filename']) ?>","<?= h(addslashes($photo['caption'] ?? '')) ?>"]'>
          <img src="/uploads/photos/thumbs/<?= h($photo['filename']) ?>" alt="<?= h($photo['caption'] ?: ($isEs ? 'Foto de visitante' : 'Visitor photo')) ?>" loading="lazy">
        </button>
        <?php endforeach; ?>
      </div>
      <?php elseif (!$hasGallery): ?>
      <div class="empty-contrib">
        <span class="empty-icon">📷</span>
        <div>
          <h3><?= h($isEs ? 'Sé la primera persona en subir una foto' : 'Be the first to add a photo') ?></h3>
          <p><?= h($isEs ? 'Las fotos recientes ayudan a otros a reconocer el acceso, el agua y el espacio para estacionar.' : 'Recent photos help others recognize the access point, water, and parking setup.') ?></p>
        </div>
        <?php if (isAuthenticated()): ?>
        <button class="btn" type="button" data-action="openPhotoUploadModal" data-action-args='<?= $photoActionArgs ?>'>+ <?= h($isEs ? 'Añadir foto' : 'Add photo') ?></button>
        <?php else: ?>
        <a class="btn" href="<?= h($photoLoginUrl) ?>"><?= h($isEs ? 'Inicia sesión para añadir fotos' : 'Sign in to add photos') ?></a>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </section>

    <section id="reviews" class="block">
      <div class="secrow">
        <h2 class="h2"><?= h($isEs ? 'Reseñas' : 'Reviews') ?><?php if ($avgUserRating): ?> <small>★ <?= number_format($avgUserRating, 1) ?> (<?= $userReviewCount ?>)</small><?php endif; ?></h2>
      </div>
      <?php // The hero's rating links here — honor it: lead with the real
            // Google signal before the native-review invite. ?>
      <?php if ($rating > 0 && $reviewCountGoogle > 0): ?>
      <a class="grev" <?php if (!empty($beach['place_id'])): ?>href="https://www.google.com/maps/place/?q=place_id:<?= rawurlencode($beach['place_id']) ?>" target="_blank" rel="noopener nofollow"<?php endif; ?>>
        <span class="st" aria-hidden="true">★</span>
        <span><b><?= number_format($rating, 1) ?></b> <?= h($isEs ? 'en Google' : 'on Google') ?> · <?= number_format($reviewCountGoogle) ?> <?= h($isEs ? 'reseñas' : 'reviews') ?></span>
        <?php if (!empty($beach['place_id'])): ?><span class="go"><?= h($isEs ? 'Leer en Google →' : 'Read on Google →') ?></span><?php endif; ?>
      </a>
      <?php endif; ?>
      <div class="revlist">
        <?php if (!empty($reviews)): ?>
        <?php foreach ($reviews as $review): ?>
        <?php include APP_ROOT . '/components/review-card.php'; ?>
        <?php endforeach; ?>
        <?php else: ?>
        <div class="empty-contrib">
          <span class="empty-icon">✍️</span>
          <div>
            <h3><?= h($isEs ? 'Todavía no hay reseñas de Puerto Rico Beach Finder' : 'No Puerto Rico Beach Finder reviews yet') ?></h3>
            <p><?= h($isEs ? 'Comparte si el acceso fue fácil, cómo estaba el agua y qué debería saber la próxima persona.' : 'Share whether access was easy, how the water felt, and what the next person should know.') ?></p>
          </div>
          <?php if (isAuthenticated()): ?>
          <button class="btn" type="button" data-action="openReviewForm" data-action-args='<?= $reviewActionArgs ?>'><?= h($isEs ? 'Escribir reseña' : 'Write review') ?></button>
          <?php else: ?>
          <a class="btn" href="<?= h($reviewLoginUrl) ?>"><?= h($isEs ? 'Inicia sesión para reseñar' : 'Sign in to review') ?></a>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
    </section>

    <?php if (!empty($relatedGuides)): ?>
    <section class="block">
      <h2 class="h2"><?= h($isEs ? 'Planifica tu visita' : 'Planning your visit') ?></h2>
      <div class="relguides">
        <?php foreach ($relatedGuides as $guide): ?>
        <a href="<?= h($guide['url']) ?>" class="relguide"><span class="gt"><?= h($guide['title']) ?></span><span class="ar">→</span></a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <?= renderLocalListingsSection($beach, $lang, 'redesign') ?>

    <section class="block">
      <h2 class="h2"><?= h($isEs ? 'Explorar por actividad' : 'Explore by activity') ?></h2>
      <div class="tagrow">
        <?php foreach ($tags as $tag): ?>
        <a href="<?= h(getLocalizedTagPageUrl($tag, $lang)) ?>"><?= h(__('tags.' . $tag)) ?> →</a>
        <?php endforeach; ?>
        <a href="<?= h(routeUrl('best_beaches', $lang)) ?>"><?= h($isEs ? 'Las 15 mejores playas de Puerto Rico' : '15 best beaches in Puerto Rico') ?> →</a>
      </div>
    </section>

  </main>

  <aside class="side">
    <?php $renderAdvisoryCard(); ?>
    <?php $renderConditionsCard(); ?>
    <?php $renderLocationCard(); ?>

    <?php if (($beachReferralBottom ?? '') !== ''): ?>
    <div class="card refslot"><?= $beachReferralBottom ?></div>
    <?php endif; ?>
  </aside>

  <div class="post-amenities-recs">
    <?php if ($nearby): ?>
    <section id="nearby" class="block nearby-block">
      <div class="secrow">
        <h2 class="h2"><?= h($isEs ? 'Playas cercanas' : 'Nearby beaches') ?></h2>
      </div>
      <div class="ngrid nearby-grid">
        <?php foreach ($nearby as $nb):
          $nbImg = $cardImageUrl($nb, 'medium');
          $nbUrl = routeUrl('beach_detail', $lang, ['slug' => $nb['slug']]); ?>
        <a class="btile" href="<?= h($nbUrl) ?>"><div class="ph"><img src="<?= h($nbImg) ?>" alt="<?= h($nb['name'] . ', ' . $nb['municipality']) ?>" loading="lazy" decoding="async"></div><div class="gr"></div><span class="di"><?= h($nb['distance_formatted'] ?? '') ?></span><div class="info"><div class="nm"><?= h($nb['name']) ?></div><div class="mu"><?= h($nb['municipality']) ?></div></div></a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if (!empty($faqs)): ?>
    <section id="faq" class="block faq">
      <h2 class="h2"><?= h($isEs ? 'Preguntas' : 'Questions') ?></h2>
      <?php foreach (array_slice($faqs, 0, 6) as $i => $f): ?>
      <details<?= $i === 0 ? ' open' : '' ?>><summary><?= h($f['question']) ?></summary><p><?= h($f['answer']) ?></p></details>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if (!empty($similarBeaches)): ?>
    <section id="similar" class="block similar-block">
      <h2 class="h2"><?= h($isEs ? 'Playas similares' : 'Similar beaches') ?></h2>
      <div class="ngrid similar-grid">
        <?php foreach ($similarBeaches as $sb):
          $sbImg = $cardImageUrl($sb, 'thumb'); ?>
        <a class="btile" href="<?= h(routeUrl('beach_detail', $lang, ['slug' => $sb['slug']])) ?>"><div class="ph"><img src="<?= h($sbImg) ?>" alt="<?= h($sb['name'] . ', ' . $sb['municipality']) ?>" loading="lazy" decoding="async"></div><div class="gr"></div><?php if (!empty($sb['google_rating'])): ?><span class="di">★ <?= number_format($sb['google_rating'], 1) ?></span><?php endif; ?><div class="info"><div class="nm"><?= h($sb['name']) ?></div><div class="mu"><?= h($sb['municipality']) ?></div><div class="why"><?= h($similarReason($sb)) ?></div></div></a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

    <section class="block cta">
      <h2 class="h2"><?= h($isEs ? 'Descubre más playas' : 'Discover more beaches') ?></h2>
      <p><?= h($isEs ? 'Explora más de 400 playas en toda la isla con filtros, mapas y guías detalladas.' : 'Explore 400+ beaches across the island with filters, maps, and detailed guides.') ?></p>
      <a class="btn coral" href="<?= h(routeUrl('home', $lang)) ?>#beaches"><?= h($isEs ? 'Explorar todas las playas' : 'Explore all beaches') ?></a>
    </section>
  </div>
</div></div>

<?php // Mobile-only sticky action bar — appears once the hero actions scroll away ?>
<div class="mob-actionbar" id="mob-actionbar" data-bf-beach-id="<?= h($beach['id']) ?>"
     data-bf-beach-slug="<?= h($beach['slug']) ?>" data-bf-source="beach_mobile_actions">
  <?php $renderArrivalButton(); ?>
  <button class="btn save" type="button" id="mob-fav-btn"
          aria-pressed="<?= $isFavorite ? 'true' : 'false' ?>"
          aria-label="<?= h($isEs ? 'Guardar' : 'Save') ?>">
    <span id="mob-fav-icon" aria-hidden="true"><?= $isFavorite ? '❤️' : '🤍' ?></span>
    <?= h($isEs ? 'Guardar' : 'Save') ?>
  </button>
  <?php if ($nearby): ?>
  <a class="btn" href="#nearby" data-bf-track="nearby"><?= h($isEs ? 'Cercanas' : 'Nearby') ?></a>
  <?php endif; ?>
</div>

</div>

<?php
// Shared beach dialogs + their JS (share, lightbox, report, check-in, review,
// photo upload/lightbox, favorite toggle) — same component classic uses.
include APP_ROOT . '/components/beach/modals.php';
include APP_ROOT . '/components/beach/scripts.php';
?>

<script <?= cspNonceAttr() ?>>
(function(){
  var lat=<?= json_encode($lat) ?>, lng=<?= json_encode($lng) ?>;
  // subnav scroll-spy
  var secs=[].slice.call(document.querySelectorAll('.rd-beach section[id]'));
  var links=[].slice.call(document.querySelectorAll('.rd-beach .subnav a'));
  if('IntersectionObserver' in window){
    var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){var id=e.target.id;links.forEach(function(l){l.classList.toggle('on',l.getAttribute('href')==='#'+id);});}});},{rootMargin:'-45% 0px -50% 0px'});
    secs.forEach(function(s){io.observe(s);});
  }
  // Chart / Satellite (Google Maps embed, lazy)
  [].slice.call(document.querySelectorAll('.loc-sec')).forEach(function(card){
    var chart=card.querySelector('.loc-chart'), sat=card.querySelector('.loc-sat'), loaded=false;
    [].slice.call(card.querySelectorAll('.locseg [data-loc]')).forEach(function(b){
      b.addEventListener('click',function(){
        [].slice.call(card.querySelectorAll('.locseg [data-loc]')).forEach(function(x){x.classList.remove('on');});
        b.classList.add('on');
        var isSat=b.dataset.loc==='sat';
        if(isSat&&!loaded){sat.innerHTML='<iframe title="Map" loading="lazy" referrerpolicy="no-referrer-when-downgrade" src="https://maps.google.com/maps?q='+lat+','+lng+'&t=k&z=14&output=embed"></iframe>';loaded=true;}
        chart.style.display=isSat?'none':''; sat.style.display=isSat?'':'none';
      });
    });
  });
  // mobile sticky action bar — show once the hero actions scroll off-screen.
  // Window scroll events don't fire on this page (root scroll container), so
  // observe the hero like the subnav scroll-spy does.
  var bar=document.getElementById('mob-actionbar');
  var heroEl=document.querySelector('.rd-beach .hero');
  if(bar&&heroEl&&'IntersectionObserver' in window){
    new IntersectionObserver(function(es){
      es.forEach(function(e){bar.classList.toggle('show',!e.isIntersecting&&e.boundingClientRect.bottom<0);});
    }).observe(heroEl);
    var favBtn=document.getElementById('mob-fav-btn'),favIcon=document.getElementById('mob-fav-icon');
    var heroBtn=document.getElementById('sticky-favorite-btn'),heroIcon=document.getElementById('sticky-favorite-icon');
    if(favBtn&&heroBtn){favBtn.addEventListener('click',function(){
      Promise.resolve(typeof toggleStickyFavorite==='function'?toggleStickyFavorite():null).then(function(){
        if(heroIcon&&favIcon){favIcon.textContent=heroIcon.textContent;}
        favBtn.setAttribute('aria-pressed',heroBtn.getAttribute('aria-pressed')||'false');
      });
    });}
  }
})();
</script>
