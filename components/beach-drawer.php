<?php
/**
 * Beach Details Drawer Content
 * Loaded via HTMX into the drawer overlay
 *
 * @param array $beach - Full beach data
 * @param array|null $weather - Weather data (optional)
 * @param array $reviews - User reviews
 * @param array $safety - Safety information
 * @param string $lang - Current language code (set by beach-detail.php)
 */

require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/constants.php';
require_once __DIR__ . '/../inc/geo.php';
require_once __DIR__ . '/../inc/weather.php';
require_once __DIR__ . '/../inc/locale_routes.php';
require_once __DIR__ . '/../inc/i18n.php';
require_once __DIR__ . '/../inc/beach_facts.php';

// $beach should be set before including this file
$beach = beachReconcileCopy($beach ?? []);
$reviews = $reviews ?? [];
$safety = $safety ?? [];
$lang = $lang ?? getCurrentLanguage();

$name = $beach['name'] ?? __('beach.unknown');
$municipality = $beach['municipality'] ?? '';
$description = $beach['description'] ?? '';
// Use Spanish description when available and language is Spanish
if ($lang === 'es' && !empty($beach['description_es'])) {
    $description = $beach['description_es'];
}
$coverImage = getBeachImageUrl($beach, 'medium');
$accessLabel = getAccessLabelTranslated($beach['access_label'] ?? '');
$notes = ($lang === 'es' && !empty($beach['notes_es'])) ? $beach['notes_es'] : ($beach['notes'] ?? '');
$sargassum = $beach['sargassum'] ?? null;
$surf = $beach['surf'] ?? null;
$wind = $beach['wind'] ?? null;
$googleRating = $beach['google_rating'] ?? null;
$googleReviewCount = $beach['google_review_count'] ?? 0;
$lat = $beach['lat'] ?? 0;
$lng = $beach['lng'] ?? 0;
$parkingDetails = ($lang === 'es' && !empty($beach['parking_details_es'])) ? $beach['parking_details_es'] : ($beach['parking_details'] ?? '');
$safetyInfo = ($lang === 'es' && !empty($beach['safety_info_es'])) ? $beach['safety_info_es'] : ($beach['safety_info'] ?? '');
$bestTime = ($lang === 'es' && !empty($beach['best_time_es'])) ? $beach['best_time_es'] : ($beach['best_time'] ?? '');

// User ratings
$avgUserRating = $beach['avg_user_rating'] ?? null;
$userReviewCount = $beach['user_review_count'] ?? 0;

// Safety data
$swimDifficulty = $beach['swim_difficulty'] ?? $safety['swim_difficulty'] ?? 3;
$lifeguardListed = beachAmenityStatus($beach, 'lifeguard') === BEACH_FACT_LISTED;
$arrival = beachArrival($beach, $lang);
$getting = beachGettingThere($beach, $lang);
$safeForChildren = $beach['safe_for_children'] ?? $safety['safe_for_children'] ?? 1;

// Related data
$tags = $beach['tags'] ?? [];
$amenities = $beach['amenities'] ?? [];
$gallery = $beach['gallery'] ?? [];
$features = $beach['features'] ?? [];
$tips = $beach['tips'] ?? [];

// Get WebP version of cover image
$webpImage = getWebPImage($coverImage);

// Fetch weather for this beach
$weather = null;
if ($lat && $lng) {
    $weather = getWeatherForLocation((float)$lat, (float)$lng);
}

// Build locale-aware beach URL
$beachUrl = routeUrl('beach_detail', $lang, ['slug' => $beach['slug'] ?? '']);
?>

<div data-bf-beach-id="<?= h($beach['id'] ?? '') ?>"
     data-bf-beach-slug="<?= h($beach['slug'] ?? '') ?>"
     data-bf-municipality="<?= h($municipality) ?>"
     data-bf-source="drawer">

<!-- Drawer Handle (mobile) -->
<div class="drawer-handle md:hidden" aria-hidden="true"></div>

<!-- Header with Image -->
<div class="relative h-48 md:h-64 overflow-hidden">
    <?php if ($coverImage): ?>
    <picture>
        <?php if ($webpImage['webp']): ?>
        <source srcset="<?= h($webpImage['webp']) ?>" type="image/webp">
        <?php endif; ?>
        <img src="<?= h($coverImage) ?>" data-fallback-src="/images/beaches/placeholder-beach.webp" alt="<?= h($name) ?>" class="w-full h-full object-cover">
    </picture>
    <?php else: ?>
    <div class="w-full h-full bg-gradient-to-br from-ocean-800 to-ocean-900 flex items-center justify-center">
        <i data-lucide="umbrella" class="w-16 h-16 text-sunset-400/80" aria-hidden="true"></i>
    </div>
    <?php endif; ?>

    <!-- Gradient overlay -->
    <div class="absolute inset-0 bg-gradient-to-t from-ocean-900 via-ocean-900/60 to-transparent"></div>

    <!-- Close button -->
    <button data-action="closeBeachDrawer"
            class="absolute top-4 right-4 w-10 h-10 flex items-center justify-center rounded-full bg-black/50 backdrop-blur-sm text-white hover:bg-black/70 transition-colors border border-white/10"
            aria-label="<?= h(__('common.close')) ?>">
        <i data-lucide="x" class="w-5 h-5" aria-hidden="true"></i>
    </button>

    <!-- Title overlay -->
    <div class="absolute bottom-0 left-0 right-0 p-4 text-white">
        <span class="text-xs text-sunset-400 uppercase tracking-wider font-medium"><?= h($municipality) ?></span>
        <h2 class="text-2xl font-bold mt-0.5"><?= h($name) ?></h2>
    </div>

    <!-- Weather Badge (compact) -->
    <?php if ($weather && isset($weather['current'])): ?>
    <div class="absolute top-4 left-4 bg-black/50 backdrop-blur-sm rounded-lg px-3 py-2 border border-white/10">
        <div class="flex items-center gap-2">
            <span class="text-xl"><?= $weather['current']['icon'] ?></span>
            <div>
                <div class="font-semibold text-sunset-400"><?= round($weather['current']['temperature']) ?>°F</div>
                <div class="text-xs text-gray-300"><?= h($weather['current']['description']) ?></div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Content -->
<div class="p-4 md:p-6 space-y-6 bg-white">

    <!-- Ratings Row -->
    <div class="drawer-badges flex flex-wrap gap-2 sm:gap-3">
        <!-- Google Rating -->
        <?php if ($googleRating): ?>
        <div class="flex items-center gap-1.5 bg-warm-100 border border-warm-200 px-3 py-1.5 rounded-full" aria-label="Google rating: <?= number_format($googleRating, 1) ?> out of 5">
            <svg class="w-4 h-4" viewBox="0 0 24 24" aria-hidden="true">
                <path fill="#FACC15" d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/>
            </svg>
            <span class="font-semibold text-sunset-600"><?= number_format($googleRating, 1) ?></span>
            <span class="text-warm-500 text-xs font-medium">Google</span>
            <span class="text-warm-500 text-xs">(<?= number_format($googleReviewCount) ?>)</span>
        </div>
        <?php endif; ?>

        <!-- Community Rating -->
        <?php if ($avgUserRating): ?>
        <div class="flex items-center gap-1.5 bg-warm-100 border border-warm-200 px-3 py-1.5 rounded-full" aria-label="<?= h(__('beach.community')) ?> rating: <?= number_format($avgUserRating, 1) ?> out of 5">
            <i data-lucide="star" class="w-4 h-4 text-sunset-400 fill-sunset-400" aria-hidden="true"></i>
            <span class="font-semibold text-sunset-600"><?= number_format($avgUserRating, 1) ?></span>
            <span class="text-warm-500 text-xs font-medium"><?= h(__('beach.community')) ?></span>
            <span class="text-warm-500 text-xs">(<?= $userReviewCount ?>)</span>
        </div>
        <?php endif; ?>

        <!-- Safety Badges -->
        <?php if ($lifeguardListed): ?>
        <div class="flex items-center gap-1 bg-green-500/20 text-green-400 px-3 py-1.5 rounded-full text-sm border border-green-500/30">
            <i data-lucide="life-buoy" class="w-4 h-4" aria-hidden="true"></i>
            <span><?= h(trustText('lifeguard_listed', $lang)) ?></span>
        </div>
        <?php endif; ?>

        <?php if ($safeForChildren): ?>
        <div class="flex items-center gap-1 bg-purple-500/20 text-purple-400 px-3 py-1.5 rounded-full text-sm border border-purple-500/30">
            <i data-lucide="users" class="w-4 h-4" aria-hidden="true"></i>
            <span><?= h(__('beach.family_friendly')) ?></span>
        </div>
        <?php endif; ?>

        <!-- Swim Difficulty -->
        <div class="flex items-center gap-1 px-3 py-1.5 rounded-full text-sm <?= getSwimDifficultyClassDark($swimDifficulty) ?>">
            <i data-lucide="waves" class="w-4 h-4" aria-hidden="true"></i>
            <span><?= getSwimDifficultyLabel($swimDifficulty) ?></span>
        </div>
    </div>

    <!-- Tags -->
    <?php if (!empty($tags)): ?>
    <div class="flex flex-wrap gap-2">
        <?php foreach ($tags as $tag): ?>
        <span class="inline-block bg-sunset-400/10 text-sunset-400 text-sm px-3 py-1 rounded-full border border-sunset-400/20">
            <?= h(getTagLabel($tag)) ?>
        </span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Weather Section (Full) -->
    <?php if ($weather): ?>
    <div>
        <h3 class="font-semibold text-warm-900 mb-3 flex items-center gap-2">
            <i data-lucide="cloud-sun" class="w-5 h-5 text-sunset-400" aria-hidden="true"></i>
            <span><?= h(__('beach.todays_weather')) ?></span>
        </h3>
        <?php
        $size = 'full';
        include __DIR__ . '/weather-widget.php';
        ?>
    </div>
    <?php endif; ?>

    <!-- Safety Information -->
    <div class="beach-detail-card p-4">
        <h3 class="font-semibold text-warm-900 mb-3 flex items-center gap-2">
            <i data-lucide="alert-triangle" class="w-5 h-5 text-sunset-400" aria-hidden="true"></i>
            <span><?= h(__('beach.safety_info')) ?></span>
        </h3>

        <div class="drawer-safety-grid grid grid-cols-1 xs:grid-cols-2 gap-3 text-sm">
            <!-- Swim Difficulty -->
            <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
                <div class="text-warm-500 text-xs mb-1"><?= h(__('beach.swimming_difficulty')) ?></div>
                <div class="font-medium text-warm-900"><?= getSwimDifficultyLabel($swimDifficulty) ?></div>
                <div class="flex gap-0.5 mt-1">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                    <div class="w-4 h-1.5 rounded <?= $i <= $swimDifficulty ? 'bg-sunset-400' : 'bg-warm-200' ?>"></div>
                    <?php endfor; ?>
                </div>
            </div>

            <!-- Lifeguard -->
            <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
                <div class="text-warm-500 text-xs mb-1"><?= h(__('beach.lifeguard')) ?></div>
                <div class="font-medium flex items-center gap-1">
                    <?php if ($lifeguardListed): ?>
                    <i data-lucide="check" class="w-4 h-4 text-green-400" aria-hidden="true"></i>
                    <span class="text-green-400"><?= h(__('beach.lifeguard_available')) ?></span>
                    <?php else: ?>
                    <i data-lucide="help-circle" class="w-4 h-4 text-warm-500" aria-hidden="true"></i>
                    <span class="text-warm-600"><?= h(__('beach.lifeguard_not_available')) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Child Safe -->
            <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
                <div class="text-warm-500 text-xs mb-1"><?= h(__('beach.child_friendly')) ?></div>
                <div class="font-medium flex items-center gap-1">
                    <?php if ($safeForChildren): ?>
                    <i data-lucide="check" class="w-4 h-4 text-green-400" aria-hidden="true"></i>
                    <span class="text-green-400"><?= h(__('beach.kid_friendly')) ?></span>
                    <?php else: ?>
                    <i data-lucide="alert-triangle" class="w-4 h-4 text-sunset-400" aria-hidden="true"></i>
                    <span class="text-sunset-400"><?= h(__('beach.caution_advised')) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Emergency -->
            <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
                <div class="text-warm-500 text-xs mb-1"><?= h(__('beach.emergency')) ?></div>
                <div class="font-medium text-red-400"><?= h(__('beach.call_911')) ?></div>
            </div>
        </div>

        <?php if ($safetyInfo): ?>
        <div class="mt-3 text-sm text-warm-600">
            <?= h($safetyInfo) ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Conditions -->
    <?php if ($sargassum || $surf || $wind): ?>
    <div>
        <h3 class="font-semibold text-warm-900 mb-2"><?= h(__('beach.beach_conditions')) ?></h3>
        <div class="flex flex-wrap gap-2">
            <?php if ($sargassum): ?>
            <span class="inline-flex items-center gap-1.5 <?= getConditionClassDark($sargassum, 'sargassum') ?> px-3 py-1.5 rounded-lg text-sm border">
                <i data-lucide="leaf" class="w-4 h-4" aria-hidden="true"></i>
                <?= h(getConditionLabel('sargassum', $sargassum)) ?>
            </span>
            <?php endif; ?>
            <?php if ($surf): ?>
            <span class="inline-flex items-center gap-1.5 <?= getConditionClassDark($surf, 'surf') ?> px-3 py-1.5 rounded-lg text-sm border">
                <i data-lucide="waves" class="w-4 h-4" aria-hidden="true"></i>
                <?= h(getConditionLabel('surf', $surf)) ?>
            </span>
            <?php endif; ?>
            <?php if ($wind): ?>
            <span class="inline-flex items-center gap-1.5 <?= getConditionClassDark($wind, 'wind') ?> px-3 py-1.5 rounded-lg text-sm border">
                <i data-lucide="wind" class="w-4 h-4" aria-hidden="true"></i>
                <?= h(getConditionLabel('wind', $wind)) ?>
            </span>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Amenities -->
    <?php if (!empty($amenities)): ?>
    <div>
        <h3 class="font-semibold text-warm-900 mb-2"><?= h(__('beach.amenities_title')) ?></h3>
        <div class="grid grid-cols-2 gap-2">
            <?php foreach ($amenities as $amenity): ?>
            <div class="flex items-center gap-2 text-sm text-warm-700">
                <i data-lucide="check" class="w-4 h-4 text-green-400" aria-hidden="true"></i>
                <?= h($amenity === 'lifeguard' ? trustText('lifeguard_listed', $lang) : getAmenityLabel($amenity)) ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Description -->
    <?php if ($description): ?>
    <div>
        <h3 class="font-semibold text-warm-900 mb-2"><?= h(__('beach.about_this_beach')) ?></h3>
        <p class="text-warm-600 text-sm leading-relaxed"><?= nl2br(h($description)) ?></p>
    </div>
    <?php endif; ?>

    <!-- Features -->
    <?php if (!empty($features)): ?>
    <div>
        <h3 class="font-semibold text-warm-900 mb-2"><?= h(__('beach.highlights')) ?></h3>
        <div class="space-y-3">
            <?php foreach (array_slice($features, 0, 3) as $feature): ?>
            <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
                <h4 class="font-medium text-warm-900 text-sm"><?= h(($lang === 'es' && !empty($feature['title_es'])) ? $feature['title_es'] : $feature['title']) ?></h4>
                <p class="text-warm-500 text-sm mt-1"><?= h(($lang === 'es' && !empty($feature['description_es'])) ? $feature['description_es'] : $feature['description']) ?></p>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Tips -->
    <?php if (!empty($tips)): ?>
    <div>
        <h3 class="font-semibold text-warm-900 mb-2"><?= h(__('beach.visitor_tips')) ?></h3>
        <ul class="space-y-2">
            <?php foreach (array_slice($tips, 0, 4) as $tip): ?>
            <li class="flex items-start gap-3 text-sm">
                <span class="yellow-bullet mt-1.5"></span>
                <span class="text-warm-600"><?= h(($lang === 'es' && !empty($tip['tip_es'])) ? $tip['tip_es'] : $tip['tip']) ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <!-- Additional Info -->
    <div class="drawer-info-grid grid grid-cols-1 sm:grid-cols-2 gap-3">
        <?php if ($parkingDetails): ?>
        <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
            <h4 class="font-medium text-warm-900 text-sm mb-1 flex items-center gap-1.5">
                <i data-lucide="car" class="w-4 h-4 text-sunset-400" aria-hidden="true"></i>
                <?= h(__('beach.parking')) ?>
            </h4>
            <p class="text-warm-500 text-sm"><?= h($parkingDetails) ?></p>
        </div>
        <?php endif; ?>

        <?php if ($bestTime): ?>
        <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
            <h4 class="font-medium text-warm-900 text-sm mb-1 flex items-center gap-1.5">
                <i data-lucide="clock" class="w-4 h-4 text-sunset-400" aria-hidden="true"></i>
                <?= h(__('beach.best_time')) ?>
            </h4>
            <p class="text-warm-500 text-sm"><?= h($bestTime) ?></p>
        </div>
        <?php endif; ?>

        <?php if ($accessLabel): ?>
        <div class="bg-warm-50 p-3 rounded-lg border border-warm-200">
            <h4 class="font-medium text-warm-900 text-sm mb-1 flex items-center gap-1.5">
                <i data-lucide="route" class="w-4 h-4 text-sunset-400" aria-hidden="true"></i>
                <?= h(__('beach.access')) ?>
            </h4>
            <p class="text-warm-500 text-sm"><?= h($getting['access'] !== '' ? $getting['access'] : $accessLabel) ?></p>
        </div>
        <?php endif; ?>
    </div>

    <!-- Notes/Warnings -->
    <?php if ($notes): ?>
    <div class="bg-sunset-400/10 border border-sunset-400/30 p-3 rounded-lg">
        <div class="flex gap-2">
            <i data-lucide="info" class="w-5 h-5 text-sunset-400 shrink-0" aria-hidden="true"></i>
            <p class="text-warm-600 text-sm"><?= h($notes) ?></p>
        </div>
    </div>
    <?php endif; ?>

    <!-- User Reviews Section -->
    <div class="border-t border-warm-200 pt-6">
        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold text-warm-900 flex items-center gap-2">
                <i data-lucide="message-circle" class="w-5 h-5 text-sunset-400" aria-hidden="true"></i>
                <span><?= h(__('beach.reviews_title')) ?></span>
                <?php if ($userReviewCount > 0): ?>
                <span class="text-sm font-normal text-warm-500">(<?= $userReviewCount ?>)</span>
                <?php endif; ?>
            </h3>
            <?php if (isAuthenticated()): ?>
            <button data-action="openReviewForm" data-action-args='["<?= h($beach['id']) ?>","<?= h(addslashes($name)) ?>"]'
                    class="text-sm text-sunset-400 hover:text-sunset-300 font-medium">
                <?= h(__('beach.write_review')) ?>
            </button>
            <?php else: ?>
            <button data-action="showSignupPrompt" data-action-args='["reviews","<?= h($beachUrl) ?>"]'
                    class="text-sm text-sunset-400 hover:text-sunset-300 font-medium">
                <?= h(__('beach.write_review')) ?>
            </button>
            <?php endif; ?>
        </div>

        <?php if (!empty($reviews)): ?>
        <div class="space-y-4" id="reviews-list">
            <?php foreach (array_slice($reviews, 0, 3) as $review): ?>
            <?php include __DIR__ . '/review-card.php'; ?>
            <?php endforeach; ?>
        </div>
        <?php if (count($reviews) > 3): ?>
        <div class="mt-4 text-center">
            <a href="<?= h($beachUrl) ?>#reviews"
               class="text-sunset-400 hover:text-sunset-300 text-sm font-medium">
                <?= h(__('beach.view_all_reviews', ['count' => count($reviews)])) ?> →
            </a>
        </div>
        <?php endif; ?>

        <?php if (!isAuthenticated()): ?>
        <div class="mt-4 p-3 bg-sunset-400/5 rounded-lg border border-sunset-400/20 text-center">
            <p class="text-sm text-warm-600 mb-2">
                <?php
                $reviewedKey = $userReviewCount === 1 ? 'beach.community_reviewed_one' : 'beach.community_reviewed_many';
                echo h(__($reviewedKey, ['count' => $userReviewCount]));
                ?>
            </p>
            <button data-action="showSignupPrompt" data-action-args='["reviews","<?= h($beachUrl) ?>"]'
                    class="text-sm text-sunset-400 hover:text-sunset-300 font-medium">
                <?= h(__('beach.join_community')) ?> →
            </button>
        </div>
        <?php endif; ?>
        <?php else: ?>
        <div class="text-center py-6 bg-warm-50 rounded-lg border border-warm-200">
            <i data-lucide="pen-line" class="w-8 h-8 mx-auto text-warm-400 mb-2" aria-hidden="true"></i>
            <p class="text-warm-500 text-sm mb-3"><?= h(__('beach.no_reviews_yet')) ?></p>
            <?php if (!isAuthenticated()): ?>
            <button data-action="showSignupPrompt" data-action-args='["reviews","<?= h($beachUrl) ?>"]'
                    class="inline-flex items-center gap-2 bg-sunset-400/10 hover:bg-sunset-400/20 text-sunset-400 px-4 py-2 rounded-lg text-sm font-medium transition-colors border border-sunset-400/20">
                <i data-lucide="log-in" class="w-4 h-4" aria-hidden="true"></i>
                <?= h(__('beach.sign_in_first_reviewer')) ?>
            </button>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Gallery -->
    <?php if (!empty($gallery)): ?>
    <div>
        <h3 class="font-semibold text-warm-900 mb-2"><?= h(__('beach.photos')) ?></h3>
        <div class="gallery-grid">
            <?php foreach (array_slice($gallery, 0, 6) as $image): ?>
            <img src="<?= h($image) ?>"
                 alt="<?= h($name) ?>"
                 class="rounded-lg"
                 loading="lazy">
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Actions -->
    <?php if ($getting['steps'] !== [] || $arrival['kind'] === 'map'): ?>
    <p class="text-warm-600 text-sm pt-4 border-t border-warm-200"><?= h($getting['summary']) ?></p>
    <?php endif; ?>
    <div class="flex gap-3 pt-4 <?= $getting['steps'] !== [] || $arrival['kind'] === 'map' ? '' : 'border-t border-warm-200' ?>">
        <a href="<?= h($arrival['url']) ?>"
           <?php if ($arrival['external']): ?>target="_blank" rel="noopener noreferrer"<?php endif; ?>
           data-bf-track="<?= $arrival['external'] ? 'directions' : 'getting-there' ?>"
           class="flex-1 flex items-center justify-center gap-2 bg-sunset-400 hover:bg-sunset-300 text-ocean-900 py-3 rounded-lg font-semibold transition-colors"
           aria-label="<?= h($arrival['label']) ?> - <?= h($name) ?>">
            <i data-lucide="navigation" class="w-5 h-5" aria-hidden="true"></i>
            <?= h($arrival['label']) ?>
        </a>
        <button data-action="shareBeach" data-action-args='["<?= h($beach['slug']) ?>","<?= h(addslashes($name)) ?>"]'
                class="flex items-center justify-center gap-2 bg-warm-100 hover:bg-warm-200 text-warm-700 px-4 py-3 rounded-lg font-medium transition-colors border border-warm-200"
                aria-label="<?= h(__('beach.share')) ?> <?= h($name) ?>">
            <i data-lucide="share-2" class="w-5 h-5" aria-hidden="true"></i>
            <?= h(__('beach.share')) ?>
        </button>
    </div>

    <!-- View Full Page Link -->
    <div class="text-center">
        <a href="<?= h($beachUrl) ?>"
           class="text-sunset-400 hover:text-sunset-300 text-sm font-medium">
            <?= h(__('beach.view_full_page')) ?> →
        </a>
    </div>
</div>

</div>
