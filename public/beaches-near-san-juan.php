<?php
/**
 * Beaches Near San Juan - SEO Landing Page
 * Target keywords: beaches near san juan, san juan beaches, beaches puerto rico capital
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/../bootstrap.php';

require_once APP_ROOT . '/inc/db.php';
require_once APP_ROOT . '/inc/helpers.php';
require_once APP_ROOT . '/inc/constants.php';
require_once APP_ROOT . '/inc/collection_query.php';
require_once APP_ROOT . '/inc/locale_routes.php';
require_once APP_ROOT . '/inc/i18n.php';
require_once APP_ROOT . '/components/seo-schemas.php';

$lang = getCurrentLanguage();

// Page metadata
// The header applies the same title/description from inc/search_landings.php;
// using them here keeps the structured data consistent with the snippet.
require_once APP_ROOT . '/inc/search_landings.php';
$searchCopy = searchLandingCopy('/beaches-near-san-juan', $lang);
$pageTitle = $searchCopy['title'] ?? __('pages.beaches_near_san_juan.title');
$pageDescription = $searchCopy['description'] ?? __('pages.beaches_near_san_juan.description');
$canonicalUrl = absoluteUrl('/beaches-near-san-juan');

$collectionKey = 'beaches-near-san-juan';
$collectionAnchorId = 'beaches';
$collectionData = fetchCollectionBeaches($collectionKey, collectionFiltersFromRequest($collectionKey, $_GET));
$collectionContext = $collectionData['collection'];
$collectionState = $collectionData['effective_filters'];
$sanJuanBeaches = $collectionData['beaches'];

$userFavorites = [];
if (isAuthenticated()) {
    $favorites = query('SELECT beach_id FROM user_favorites WHERE user_id = :user_id', [':user_id' => $_SESSION['user_id']]) ?: [];
    $userFavorites = array_column($favorites, 'beach_id');
}

// Generate structured data
$extraHead = articleSchema(
    $pageTitle,
    $pageDescription,
    '/beaches-near-san-juan',
    $sanJuanBeaches[0]['cover_image'] ?? null,
    '2026-01-01',
    '2026-11-30'
);
$extraHead .= collectionPageSchema($pageTitle, $pageDescription, $sanJuanBeaches);
$extraHead .= websiteSchema();

// FAQ data
$pageFaqs = [
    [
        'question' => __('pages.beaches_near_san_juan.faq_1_q'),
        'answer' => __('pages.beaches_near_san_juan.faq_1_a')
    ],
    [
        'question' => __('pages.beaches_near_san_juan.faq_2_q'),
        'answer' => __('pages.beaches_near_san_juan.faq_2_a')
    ],
    [
        'question' => __('pages.beaches_near_san_juan.faq_3_q'),
        'answer' => __('pages.beaches_near_san_juan.faq_3_a')
    ],
    [
        'question' => __('pages.beaches_near_san_juan.faq_4_q'),
        'answer' => __('pages.beaches_near_san_juan.faq_4_a')
    ],
    [
        'question' => __('pages.beaches_near_san_juan.faq_5_q'),
        'answer' => __('pages.beaches_near_san_juan.faq_5_a')
    ]
];
$extraHead .= faqSchema($pageFaqs);

$bodyVariant = 'collection-dark';
$redesignLayout = useRedesign();
include APP_ROOT . '/components/header.php';
?>
<?php include APP_ROOT . '/components/collection/explorer.php'; ?>


<!-- Quick Navigation -->
<section class="collection-content-nav bg-white border border-warm-200">
    <div class="max-w-7xl mx-auto px-4 py-4">
        <div class="flex flex-wrap gap-2 justify-center text-sm">
            <span class="text-warm-500"><?= h(__('pages.beaches_near_san_juan.jump_to')) ?></span>
            <a href="#beaches" class="text-ocean-500 hover:underline"><?= h(__('pages.beaches_near_san_juan.jump_beach_list')) ?></a>
            <span class="text-warm-300">|</span>
            <a href="#neighborhoods" class="text-ocean-500 hover:underline"><?= h(__('pages.beaches_near_san_juan.jump_neighborhoods')) ?></a>
            <span class="text-warm-300">|</span>
            <a href="#swimming" class="text-ocean-500 hover:underline"><?= h(__('pages.beaches_near_san_juan.jump_swimming')) ?></a>
            <span class="text-warm-300">|</span>
            <a href="#getting-there" class="text-ocean-500 hover:underline"><?= h(__('pages.beaches_near_san_juan.jump_getting_there')) ?></a>
            <span class="text-warm-300">|</span>
            <a href="#faq" class="text-ocean-500 hover:underline"><?= h(__('pages.beaches_near_san_juan.jump_faq')) ?></a>
        </div>
    </div>
</section>

<!-- Introduction -->
<section class="py-12">
    <div class="max-w-4xl mx-auto px-4">
        <div class="prose prose-lg max-w-none prose-brand">
            <p><?= __('pages.beaches_near_san_juan.intro_p1') ?></p>

            <p><?= __('pages.beaches_near_san_juan.intro_p2') ?></p>

            <p><?= __('pages.beaches_near_san_juan.intro_p3') ?></p>
        </div>
    </div>
</section>

<!-- By Neighborhood -->
<?php
require_once APP_ROOT . '/inc/beach_links.php';
// Candidate slugs cover production and seed data; only published records link.
$sanJuanAreas = [
    'puerta_de_tierra' => [
        'escambron' => ['balneario-el-escambron', 'balneario-escambron', 'escambron-beach', 'balneario-del-escambr-n'],
    ],
    'condado' => [
        'condado' => ['condado-beach', 'condado-beach-oceanfront-san-juan-18455-6608'],
        'playita_condado' => ['playita-del-condado', 'playita-del-condado-san-juan-18458-66088'],
    ],
    'ocean_park' => [
        'ocean_park' => ['ocean-park-beach', 'ocean-park-beach-san-juan-18452-6606'],
        'ultimo_trolley' => ['ultimo-trolley', 'ultimo-trolley-beach', 'playa-ultimo-trolley'],
    ],
    'isla_verde' => [
        'isla_verde' => ['isla-verde-beach'],
        'carolina' => ['balneario-de-carolina', 'balneario-isla-verde', 'balneario-de-carolina-carolina-18442-65997'],
        'pine_grove' => ['pine-grove-beach', 'isla-verde-pine-grove-carolina-18441-66017'],
    ],
];
$sanJuanAreaCandidates = [];
foreach ($sanJuanAreas as $area => $beaches) {
    foreach ($beaches as $key => $slugs) {
        $sanJuanAreaCandidates[$area . ':' . $key] = $slugs;
    }
}
$sanJuanAreaLinks = resolvePublishedBeachLinks($sanJuanAreaCandidates, $lang);
?>
<section id="neighborhoods" class="py-12">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <h2 class="text-2xl md:text-3xl font-bold text-warm-900 mb-4 text-center">
            <?= h(__('pages.beaches_near_san_juan.neighborhoods_title')) ?>
        </h2>
        <p class="text-warm-700 text-center max-w-3xl mx-auto mb-8"><?= h(__('pages.beaches_near_san_juan.neighborhoods_intro')) ?></p>

        <div class="grid md:grid-cols-2 lg:grid-cols-4 gap-6">
            <?php foreach (array_keys($sanJuanAreas) as $area):
                $areaLinks = [];
                foreach (array_keys($sanJuanAreas[$area]) as $key) {
                    if (isset($sanJuanAreaLinks[$area . ':' . $key])) {
                        $areaLinks[] = $sanJuanAreaLinks[$area . ':' . $key];
                    }
                }
            ?>
            <div class="bg-white border border-warm-200 rounded-xl p-6 shadow-card">
                <h3 class="text-lg font-bold text-warm-900 mb-3"><?= h(__("pages.beaches_near_san_juan.neighborhood_{$area}_title")) ?></h3>
                <p class="text-warm-700 text-sm mb-3"><?= h(__("pages.beaches_near_san_juan.neighborhood_{$area}_desc")) ?></p>
                <p class="text-warm-500 text-sm mb-3"><?= h(__("pages.beaches_near_san_juan.neighborhood_{$area}_best_for")) ?></p>
                <?php if ($areaLinks): ?>
                <p class="text-xs font-semibold uppercase tracking-wide text-warm-500 mb-1"><?= h(__('pages.beaches_near_san_juan.neighborhood_links_label')) ?></p>
                <ul class="text-sm space-y-1">
                    <?php foreach ($areaLinks as $areaBeach): ?>
                    <li><a href="<?= h($areaBeach['url']) ?>" class="text-ocean-500 hover:underline" data-bf-track="details"><?= h($areaBeach['name']) ?></a></li>
                    <?php endforeach; ?>
                </ul>
                <?php else: ?>
                <p class="text-sm text-warm-500"><?= h(__('pages.beaches_near_san_juan.neighborhood_no_links')) ?></p>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Beachgoing vs swimming -->
<section id="swimming" class="py-12">
    <div class="max-w-4xl mx-auto px-4">
        <h2 class="text-2xl md:text-3xl font-bold text-warm-900 mb-6 text-center"><?= h(__('pages.beaches_near_san_juan.swim_title')) ?></h2>
        <div class="prose prose-lg max-w-none prose-brand">
            <p><?= h(__('pages.beaches_near_san_juan.swim_p1')) ?></p>
            <p><?= __('pages.beaches_near_san_juan.swim_p2') ?></p>
            <p><a href="https://www.weather.gov/sju/" rel="noopener" target="_blank"><?= h(__('pages.beaches_near_san_juan.swim_nws_link')) ?></a></p>
        </div>
    </div>
</section>

<!-- Getting There -->
<section id="getting-there" class="py-12">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <h2 class="text-2xl md:text-3xl font-bold text-warm-900 mb-8 text-center">
            <?= h(__('pages.beaches_near_san_juan.getting_there_title')) ?>
        </h2>

        <div class="grid md:grid-cols-3 gap-6">
            <div class="bg-white border border-warm-200 rounded-xl p-6 shadow-card">
                <div class="text-3xl mb-4">🚕</div>
                <h3 class="text-lg font-bold text-warm-900 mb-2"><?= h(__('pages.beaches_near_san_juan.getting_there_taxi_title')) ?></h3>
                <p class="text-warm-500 text-sm"><?= h(__('pages.beaches_near_san_juan.getting_there_taxi_desc')) ?></p>
            </div>

            <div class="bg-white border border-warm-200 rounded-xl p-6 shadow-card">
                <div class="text-3xl mb-4">🚌</div>
                <h3 class="text-lg font-bold text-warm-900 mb-2"><?= h(__('pages.beaches_near_san_juan.getting_there_bus_title')) ?></h3>
                <p class="text-warm-500 text-sm"><?= h(__('pages.beaches_near_san_juan.getting_there_bus_desc')) ?></p>
            </div>

            <div class="bg-white border border-warm-200 rounded-xl p-6 shadow-card">
                <div class="text-3xl mb-4">🚶</div>
                <h3 class="text-lg font-bold text-warm-900 mb-2"><?= h(__('pages.beaches_near_san_juan.getting_there_walking_title')) ?></h3>
                <p class="text-warm-500 text-sm"><?= h(__('pages.beaches_near_san_juan.getting_there_walking_desc')) ?></p>
            </div>
        </div>
    </div>
</section>

<?php
// Tours & experiences (Viator) — the three San Juan products with proven bookings.
require_once APP_ROOT . '/inc/tours.php';
$sanJuanToursHtml = renderGuideToursSection('beaches-near-san-juan', $lang, [
    'sub' => $lang === 'es'
        ? 'Experiencias en el agua mejor valoradas en San Juan. Reservas en Viator.'
        : 'Top-rated San Juan water experiences. Booking happens on Viator.',
    'section_class' => '',
]);
if ($sanJuanToursHtml !== ''): ?>
<section class="py-12">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
        <?= $sanJuanToursHtml ?>
    </div>
</section>
<?php endif; ?>

<?php $currentCollectionKey = $collectionKey; include APP_ROOT . '/components/collection/related-collections.php'; ?>

<!-- FAQ Section -->
<section id="faq" class="py-12">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
        <h2 class="text-2xl md:text-3xl font-bold text-warm-900 mb-8 text-center">
            <?= h(__('pages.beaches_near_san_juan.faq_title')) ?>
        </h2>

        <div class="space-y-4">
            <?php foreach ($pageFaqs as $faq): ?>
            <details class="bg-white border border-warm-200 rounded-lg shadow-card group">
                <summary class="flex items-center justify-between p-6 cursor-pointer font-semibold text-warm-900">
                    <?= h($faq['question']) ?>
                    <span class="text-ocean-500 group-open:rotate-180 transition-transform">▼</span>
                </summary>
                <div class="px-6 pb-6 text-warm-700">
                    <?= h($faq['answer']) ?>
                </div>
            </details>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Map Section -->
<section class="py-12">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <h2 class="text-2xl md:text-3xl font-bold text-warm-900 mb-8 text-center">
            <?= h(__('pages.beaches_near_san_juan.map_title')) ?>
        </h2>
        <div class="text-center">
            <a href="?view=map&collection=beaches-near-san-juan#top-beaches" class="inline-flex items-center gap-2 bg-sunset-400 hover:bg-sunset-300 text-ocean-900 px-6 py-3 rounded-lg font-medium transition-colors">
                <span>🗺️</span>
                <span><?= h(__('pages.beaches_near_san_juan.map_button')) ?></span>
            </a>
            <p class="text-warm-500 mt-4"><?= h(__('pages.beaches_near_san_juan.map_desc')) ?></p>
        </div>
    </div>
</section>

<!-- CTA Section -->
<section class="py-12 bg-ocean-50 border border-ocean-200 text-ocean-500">
    <div class="max-w-4xl mx-auto px-4 text-center">
        <h2 class="text-2xl md:text-3xl font-bold mb-4"><?= h(__('pages.beaches_near_san_juan.cta_title')) ?></h2>
        <p class="text-lg opacity-90 mb-6"><?= h(__('pages.beaches_near_san_juan.cta_desc')) ?></p>
        <a href="<?= h(routeUrl('quiz', $lang)) ?>" class="inline-block bg-sunset-400 text-ocean-900 hover:bg-sunset-300 px-8 py-3 rounded-lg font-semibold transition-colors">
            <?= h(__('pages.common.take_quiz')) ?>
        </a>
    </div>
</section>


<?php
$skipAppScripts = true;
$extraScripts = '<script defer src="/assets/js/collection-explorer.min.js?v=2.0" ' . cspNonceAttr() . '></script>';
?>
<?php include APP_ROOT . '/components/footer.php'; ?>
