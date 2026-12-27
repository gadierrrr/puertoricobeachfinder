<?php
/**
 * Beach Match Quiz
 * Helps users find their perfect beach based on preferences
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/../bootstrap.php';

require_once APP_ROOT . '/inc/db.php';
require_once APP_ROOT . '/inc/helpers.php';
require_once APP_ROOT . '/inc/constants.php';
require_once APP_ROOT . '/inc/locale_routes.php';
require_once APP_ROOT . '/inc/i18n.php';
require_once APP_ROOT . '/inc/quiz_match.php';

$lang = getCurrentLanguage();

// Page metadata
$pageTitle = __('quiz.title');
$pageDescription = __('quiz.description');

require_once APP_ROOT . '/components/seo-schemas.php';
$quizPath = localizePath('/quiz', getCurrentLanguage());
$extraHead = ($extraHead ?? '')
    . webPageSchema($pageTitle, $pageDescription, $quizPath)
    . breadcrumbSchema([
        ['name' => __('nav.home'), 'url' => routeUrl('home', getCurrentLanguage())],
        ['name' => __('quiz.breadcrumb'), 'url' => $quizPath],
    ]);

$redesignLayout = useRedesign();
$bodyClasses = trim(($bodyClasses ?? '') . ' rd-tool' . ($redesignLayout ? ' rd-quiz-page' : ''));
include APP_ROOT . '/components/header.php';

// Breadcrumbs
$breadcrumbs = [
    ['name' => __('nav.home'), 'url' => '/'],
    ['name' => __('quiz.breadcrumb')]
];
?>

<?php if ($redesignLayout): ?>
<div class="rd rd-quiz">
    <section class="quiz-hero managed-page-hero"<?= pageHeroAttributes('quiz') ?>>
        <div class="wrap quiz-hero-grid">
            <div class="quiz-hero-copy">
                <div class="quiz-crumb">
                    <a href="<?= h(routeUrl('home', getCurrentLanguage())) ?>"><?= h(__('nav.home')) ?></a>
                    <span>/</span>
                    <span><?= h(__('quiz.breadcrumb')) ?></span>
                </div>
                <p class="eyebrow"><?= h(__('quiz.quick_questions')) ?></p>
                <h1><?= h(__('quiz.heading')) ?></h1>
                <p class="lede"><?= h(__('quiz.intro')) ?></p>
                <div class="quiz-signals" aria-label="Quiz matching signals">
                    <span><?= h(__('quiz.signal_vibe')) ?></span>
                    <span><?= h(__('quiz.signal_group')) ?></span>
                    <span><?= h(__('quiz.signal_amenities')) ?></span>
                    <span><?= h(__('quiz.signal_coast')) ?></span>
                </div>
            </div>
            <div class="quiz-photo-panel" aria-hidden="true">
                <div class="quiz-photo"></div>
                <div class="quiz-cardlet qcard-a">
                    <b>01</b>
                    <span>Pick your beach day</span>
                </div>
                <div class="quiz-cardlet qcard-b">
                    <b>PR</b>
                    <span>Match route</span>
                </div>
            </div>
        </div>
    </section>
<?php else: ?>
    <!-- Quiz Hero -->
    <section class="hero-gradient-dark managed-page-hero text-white py-12 md:py-16"<?= pageHeroAttributes('quiz') ?>>
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 text-center">
            <!-- Breadcrumbs -->
            <div class="mb-6">
                <?php include APP_ROOT . '/components/breadcrumbs.php'; ?>
            </div>
            <h1 class="text-3xl md:text-5xl font-bold mb-4">
                <?= h(__('quiz.heading')) ?>
            </h1>
            <p class="text-lg md:text-xl opacity-90 max-w-2xl mx-auto">
                <?= h(__('quiz.intro')) ?>
            </p>
        </div>
    </section>
<?php endif; ?>

<!-- Quiz Container -->
<section class="<?= $redesignLayout ? 'quiz-shell wrap' : 'py-8 md:py-12' ?>">
    <div class="<?= $redesignLayout ? 'quiz-layout' : 'max-w-2xl mx-auto px-4 sm:px-6 lg:px-8' ?>">

        <p id="quiz-restore" class="quiz-restore hidden">
            <?= h(trustText('results_saved', $lang)) ?>
            <button type="button" id="quiz-restore-btn"><?= h(__('quiz_results.your_matches')) ?> →</button>
        </p>

        <!-- Quiz Card -->
        <div id="quiz-container" class="<?= $redesignLayout ? 'quiz-panel' : 'bg-white border border-warm-200 rounded-2xl shadow-card overflow-hidden' ?>">

            <!-- Progress Bar -->
            <div class="<?= $redesignLayout ? 'quiz-progress-track' : 'bg-warm-200 h-2' ?>">
                <div id="progress-bar" class="<?= $redesignLayout ? 'quiz-progress-bar' : 'h-full bg-ocean-500 transition-all duration-300' ?>" style="width: 0%"></div>
            </div>

            <!-- Quiz Content -->
            <div class="<?= $redesignLayout ? 'quiz-content' : 'p-6 md:p-8' ?>">

                <!-- Question 1: Activity -->
                <div class="quiz-step" data-step="1">
                    <div class="text-center mb-8">
                        <span class="text-sm text-sunset-400 font-semibold"><?= h(__('quiz.question_of', ['current' => '1', 'total' => '5'])) ?></span>
                        <h2 class="text-2xl font-bold text-warm-900 mt-2"><?= h(__('quiz.q1_title')) ?></h2>
                        <p class="text-warm-500 mt-1"><?= h(__('quiz.q1_subtitle')) ?></p>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <button class="quiz-option" data-question="activity" data-value="swimming">
                            <span class="text-4xl mb-2">🏊</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q1_swimming')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q1_swimming_desc')) ?></span>
                        </button>
                        <button class="quiz-option" data-question="activity" data-value="surfing">
                            <span class="text-4xl mb-2">🏄</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q1_surfing')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q1_surfing_desc')) ?></span>
                        </button>
                        <button class="quiz-option" data-question="activity" data-value="snorkeling">
                            <span class="text-4xl mb-2">🤿</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q1_snorkeling')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q1_snorkeling_desc')) ?></span>
                        </button>
                        <button class="quiz-option" data-question="activity" data-value="relaxing">
                            <span class="text-4xl mb-2">🧘</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q1_relaxing')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q1_relaxing_desc')) ?></span>
                        </button>
                    </div>

                    <button class="quiz-next-btn w-full mt-6 bg-sunset-400 hover:bg-sunset-300 disabled:bg-warm-100 disabled:cursor-not-allowed text-ocean-900 py-3 rounded-lg font-medium transition-colors" data-action="nextStep" disabled>
                        <?= h(__('quiz.continue')) ?> <span class="ml-1">→</span>
                    </button>
                </div>

                <!-- Question 2: Group -->
                <div class="quiz-step hidden" data-step="2">
                    <div class="text-center mb-8">
                        <span class="text-sm text-sunset-400 font-semibold"><?= h(__('quiz.question_of', ['current' => '2', 'total' => '5'])) ?></span>
                        <h2 class="text-2xl font-bold text-warm-900 mt-2"><?= h(__('quiz.q2_title')) ?></h2>
                        <p class="text-warm-500 mt-1"><?= h(__('quiz.q2_subtitle')) ?></p>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <button class="quiz-option" data-question="group" data-value="solo">
                            <span class="text-4xl mb-2">👤</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q2_solo')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q2_solo_desc')) ?></span>
                        </button>
                        <button class="quiz-option" data-question="group" data-value="couple">
                            <span class="text-4xl mb-2">💑</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q2_couple')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q2_couple_desc')) ?></span>
                        </button>
                        <button class="quiz-option" data-question="group" data-value="family">
                            <span class="text-4xl mb-2">👨‍👩‍👧‍👦</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q2_family')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q2_family_desc')) ?></span>
                        </button>
                        <button class="quiz-option" data-question="group" data-value="friends">
                            <span class="text-4xl mb-2">👥</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q2_friends')) ?></span>
                            <span class="text-sm text-warm-500"><?= h(__('quiz.q2_friends_desc')) ?></span>
                        </button>
                    </div>

                    <button class="quiz-next-btn w-full mt-6 bg-sunset-400 hover:bg-sunset-300 disabled:bg-warm-100 disabled:cursor-not-allowed text-ocean-900 py-3 rounded-lg font-medium transition-colors" data-action="nextStep" disabled>
                        <?= h(__('quiz.continue')) ?> <span class="ml-1">→</span>
                    </button>
                </div>

                <!-- Question 3: Facilities -->
                <div class="quiz-step hidden" data-step="3">
                    <div class="text-center mb-8">
                        <span class="text-sm text-sunset-400 font-semibold"><?= h(__('quiz.question_of', ['current' => '3', 'total' => '5'])) ?></span>
                        <h2 class="text-2xl font-bold text-warm-900 mt-2"><?= h(__('quiz.q3_title')) ?></h2>
                        <p class="text-warm-500 mt-1"><?= h(__('quiz.q3_subtitle')) ?></p>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <button class="quiz-option-multi" data-question="facilities" data-value="restrooms">
                            <span class="text-3xl mb-2">🚻</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q3_restrooms')) ?></span>
                        </button>
                        <button class="quiz-option-multi" data-question="facilities" data-value="parking">
                            <span class="text-3xl mb-2">🅿️</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q3_parking')) ?></span>
                        </button>
                        <button class="quiz-option-multi" data-question="facilities" data-value="food">
                            <span class="text-3xl mb-2">🍔</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q3_food')) ?></span>
                        </button>
                        <button class="quiz-option-multi" data-question="facilities" data-value="lifeguard">
                            <span class="text-3xl mb-2">🛟</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q3_lifeguard')) ?></span>
                        </button>
                        <button class="quiz-option-multi" data-question="facilities" data-value="shade">
                            <span class="text-3xl mb-2">⛱️</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q3_shade')) ?></span>
                        </button>
                        <button class="quiz-option-multi" data-question="facilities" data-value="none">
                            <span class="text-3xl mb-2">🏝️</span>
                            <span class="font-medium text-warm-900"><?= h(__('quiz.q3_none')) ?></span>
                        </button>
                    </div>

                    <button id="facilities-next" class="w-full mt-6 bg-sunset-400 hover:bg-sunset-300 text-ocean-900 py-3 rounded-lg font-medium transition-colors">
                        <?= h(__('quiz.continue')) ?> →
                    </button>
                </div>

                <!-- Question 4: Crowd -->
                <div class="quiz-step hidden" data-step="4">
                    <div class="text-center mb-8">
                        <span class="text-sm text-sunset-400 font-semibold"><?= h(__('quiz.question_of', ['current' => '4', 'total' => '5'])) ?></span>
                        <h2 class="text-2xl font-bold text-warm-900 mt-2"><?= h(__('quiz.q4_title')) ?></h2>
                        <p class="text-warm-500 mt-1"><?= h(__('quiz.q4_subtitle')) ?></p>
                    </div>

                    <div class="space-y-3">
                        <button class="quiz-option-wide" data-question="crowd" data-value="popular">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">🎉</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q4_popular')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q4_popular_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                        <button class="quiz-option-wide" data-question="crowd" data-value="moderate">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">👥</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q4_balanced')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q4_balanced_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                        <button class="quiz-option-wide" data-question="crowd" data-value="secluded">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">🏝️</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q4_secluded')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q4_secluded_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                    </div>
                </div>

                <!-- Question 5: Location -->
                <div class="quiz-step hidden" data-step="5">
                    <div class="text-center mb-8">
                        <span class="text-sm text-sunset-400 font-semibold"><?= h(__('quiz.question_of', ['current' => '5', 'total' => '5'])) ?></span>
                        <h2 class="text-2xl font-bold text-warm-900 mt-2"><?= h(__('quiz.q5_title')) ?></h2>
                        <p class="text-warm-500 mt-1"><?= h(__('quiz.q5_subtitle')) ?></p>
                    </div>

                    <div class="space-y-3">
                        <button class="quiz-option-wide" data-question="location" data-value="san_juan">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">🏙️</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q5_san_juan')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q5_san_juan_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                        <button class="quiz-option-wide" data-question="location" data-value="west">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">🌅</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q5_west')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q5_west_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                        <button class="quiz-option-wide" data-question="location" data-value="east">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">🌴</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q5_east')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q5_east_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                        <button class="quiz-option-wide" data-question="location" data-value="south">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">☀️</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q5_south')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q5_south_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                        <button class="quiz-option-wide" data-question="location" data-value="islands">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">🏝️</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q5_islands')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q5_islands_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                        <button class="quiz-option-wide" data-question="location" data-value="anywhere">
                            <div class="flex items-center gap-4">
                                <span class="text-3xl">🗺️</span>
                                <div class="text-left">
                                    <span class="font-medium block text-warm-900"><?= h(__('quiz.q5_anywhere')) ?></span>
                                    <span class="text-sm text-warm-500"><?= h(__('quiz.q5_anywhere_desc')) ?></span>
                                </div>
                            </div>
                        </button>
                    </div>
                </div>

                <!-- Loading State -->
                <div id="quiz-loading" class="hidden text-center py-12">
                    <div class="loading-spinner loading-spinner-lg text-sunset-400 mx-auto mb-4"></div>
                    <h2 class="text-xl font-bold text-warm-900"><?= h(__('quiz.loading')) ?></h2>
                    <p class="text-warm-500 mt-2"><?= h(__('quiz.loading_sub')) ?></p>
                </div>

                <!-- Results -->
                <div id="quiz-results" class="hidden">
                    <div class="text-center mb-8">
                        <i data-lucide="trophy" class="w-12 h-12 mx-auto text-sunset-400 mb-4" aria-hidden="true"></i>
                        <h2 class="text-2xl font-bold text-warm-900"><?= h(__('quiz.results_heading')) ?></h2>
                        <p id="quiz-found" class="text-warm-500 mt-1" role="status"><?= h(__('quiz.results_sub')) ?></p>
                    </div>

                    <div id="results-list" class="space-y-4">
                        <!-- Results populated by JavaScript -->
                    </div>

                    <p class="quiz-score-note"><?= h(trustText('score_note', $lang)) ?></p>

                    <!-- Unlock Block -->
                    <div id="quiz-unlock" class="mt-8 bg-warm-50 border border-warm-200 rounded-xl p-5">
                        <h3 class="text-lg font-bold text-warm-900 mb-2"><?= h(__('quiz.unlock_title')) ?></h3>
                        <p class="text-sm text-warm-500 mb-4"><?= h(__('quiz.unlock_desc')) ?></p>

                        <div class="grid grid-cols-1 xl:grid-cols-3 gap-3 items-start">
                            <form id="quiz-send-form" class="xl:col-span-2 flex flex-col sm:flex-row gap-2 min-w-0">
                                <input type="email" id="quiz-send-email" required placeholder="you@email.com"
                                       class="w-full min-w-0 flex-1 px-3 h-11 rounded-lg bg-warm-50 border border-warm-200 text-warm-900 placeholder-gray-500 focus:ring-2 focus:ring-ocean-400/50 focus:border-ocean-400/50">
                                <button type="submit"
                                        class="h-11 px-5 sm:shrink-0 whitespace-nowrap rounded-lg bg-sunset-400 hover:bg-sunset-300 text-ocean-900 font-semibold transition-colors">
                                    <?= h(__('quiz.email_results')) ?>
                                </button>
                            </form>

	                            <a id="quiz-whatsapp-link"
	                               href="#"
	                               target="_blank"
	                               rel="noopener noreferrer"
                               class="w-full h-11 inline-flex items-center justify-center gap-2 rounded-lg bg-warm-100 hover:bg-warm-200 border border-warm-200 text-warm-900 font-semibold transition-colors">
                                <span><?= h(__('quiz.whatsapp')) ?></span>
                            </a>
                        </div>

                        <div class="mt-3 flex flex-col sm:flex-row gap-2">
                            <button type="button" id="quiz-save-btn"
                                    class="h-11 flex-1 inline-flex items-center justify-center rounded-lg bg-warm-100 hover:bg-warm-200 border border-warm-200 text-warm-900 font-semibold transition-colors">
                                <?= h(__('quiz.save_favorites')) ?>
                            </button>
                            <a id="quiz-results-link"
                               href="#"
                               class="h-11 flex-1 inline-flex items-center justify-center rounded-lg bg-warm-100 hover:bg-warm-200 border border-warm-200 text-warm-900 font-semibold transition-colors">
                                <?= h(__('quiz.open_results')) ?>
                            </a>
                        </div>

                        <div id="quiz-unlock-message" class="hidden mt-3 text-sm px-4 py-3 rounded-lg"></div>
                    </div>

                    <!-- Full list (hidden until unlocked) -->
                    <div id="quiz-full-list" class="hidden mt-8">
                        <h3 class="text-lg font-bold text-warm-900 mb-3"><?= h(__('quiz.full_list')) ?></h3>
                        <div id="results-full-list" class="space-y-3"></div>
                    </div>

                    <div class="mt-8 pt-6 border-t border-warm-200 text-center">
                        <button data-action="restartQuiz" class="text-sunset-400 hover:text-sunset-400 font-medium">
                            ← <?= h(__('quiz.retake')) ?>
                        </button>
                    </div>
                </div>

                <!-- Navigation -->
                <div id="quiz-nav" class="flex justify-between mt-8 pt-6 border-t border-warm-200">
                    <button id="prev-btn" class="text-warm-500 hover:text-warm-900 font-medium hidden" data-action="prevStep">
                        ← <?= h(__('quiz.back')) ?>
                    </button>
                    <div></div>
                </div>
            </div>
        </div>

        <!-- Info Box -->
        <div class="<?= $redesignLayout ? 'quiz-info' : 'mt-6 bg-warm-50 border border-warm-200 rounded-lg p-4' ?>">
            <div class="flex gap-3">
                <i data-lucide="lightbulb" class="w-6 h-6 text-sunset-400 shrink-0" aria-hidden="true"></i>
                <div>
                    <h3 class="font-medium text-warm-900"><?= h(__('quiz.how_it_works')) ?></h3>
                    <p class="text-warm-500 text-sm mt-1">
                        <?= h(__('quiz.how_it_works_desc')) ?>
                    </p>
                </div>
            </div>
        </div>
    </div>
</section>
<?php if ($redesignLayout): ?>
</div>
<?php endif; ?>

<style>
.quiz-option {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding: 1.5rem;
    border: 2px solid #e7e0d6;
    border-radius: 1rem;
    background: #faf8f5;
    transition: all 0.2s ease;
    cursor: pointer;
}

.quiz-option:hover {
    border-color: #0ea5e9;
    background: #f0f9ff;
}

.quiz-option.selected {
    border-color: #0284c7;
    background: #e0f2fe;
}

.quiz-option-multi {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    padding: 1rem;
    border: 2px solid #e7e0d6;
    border-radius: 0.75rem;
    background: #faf8f5;
    transition: all 0.2s ease;
    cursor: pointer;
}

.quiz-option-multi:hover {
    border-color: #0ea5e9;
}

.quiz-option-multi.selected {
    border-color: #0284c7;
    background: #e0f2fe;
}

.quiz-option-wide {
    display: block;
    width: 100%;
    padding: 1rem 1.25rem;
    border: 2px solid #e7e0d6;
    border-radius: 0.75rem;
    background: #faf8f5;
    transition: all 0.2s ease;
    cursor: pointer;
    text-align: left;
}

.quiz-option-wide:hover {
    border-color: #0ea5e9;
    background: #f0f9ff;
}

.quiz-option-wide.selected {
    border-color: #0284c7;
    background: #e0f2fe;
}

.result-card {
    display: flex;
    gap: 1rem;
    padding: 1rem;
    border: 1px solid #e7e0d6;
    border-radius: 0.75rem;
    background: #faf8f5;
    transition: all 0.2s ease;
}

.result-card:hover {
    border-color: #0ea5e9;
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
}

.match-score {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 48px;
    height: 48px;
    border-radius: 50%;
    font-weight: bold;
    font-size: 0.875rem;
}

.match-score.excellent { background: linear-gradient(135deg, #059669, #10b981); color: white; }
.match-score.great { background: linear-gradient(135deg, #06b6d4, #22d3ee); color: white; }
.match-score.good { background: linear-gradient(135deg, #fde047, #facc15); color: #132024; }
</style>

<script <?= cspNonceAttr() ?>>
window.QUIZ_STRINGS = <?= json_encode([
    'select_option' => __('quiz.select_option'),
    'error_generic' => __('quiz.error_generic'),
    'view_details' => __('quiz.view_details'),
    'whatsapp_share' => __('quiz.whatsapp_share'),
    'email_sent' => __('quiz.email_sent'),
    'email_error' => __('quiz.email_error'),
    'saved_favorites' => __('quiz.saved_favorites'),
    'save_error' => __('quiz.save_error'),
    'results_sub' => __('quiz.results_sub'),
    'plan' => trustText('plan_this_beach', $lang),
    'compare_add' => trustText('compare_add', $lang),
    'exact_heading' => trustText('exact_heading', $lang),
    'near_heading' => trustText('near_heading', $lang),
    'near_intro' => trustText('near_intro', $lang),
    'near_badge' => trustText('near_badge', $lang),
    'near_label' => trustText('near_label', $lang),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<?php include APP_ROOT . '/components/beach/plan-actions-script.php'; ?>

<script <?= cspNonceAttr() ?>>
// Quiz state
const quizState = {
    currentStep: 1,
    totalSteps: 5,
    answers: {
        activity: null,
        group: null,
        facilities: [],
        crowd: null,
        location: null
    },
    resultsToken: null,
    resultsUrl: '',
    matches: [],
    unlocked: false
};

const QUIZ_AUTHENTICATED = <?= isAuthenticated() ? 'true' : 'false' ?>;
const QUIZ_CSRF = <?= json_encode(csrfToken()) ?>;
const QUIZ_LANG = <?= json_encode($lang) ?>;

// Initialize quiz
document.addEventListener('DOMContentLoaded', () => {
    // Single select options
    document.querySelectorAll('.quiz-option').forEach(btn => {
        btn.addEventListener('click', () => {
            const question = btn.dataset.question;
            const value = btn.dataset.value;

            // Update state
            quizState.answers[question] = value;

            // Update UI
            btn.closest('.quiz-step').querySelectorAll('.quiz-option').forEach(b => {
                b.classList.remove('selected');
            });
            btn.classList.add('selected');

            // Auto-advance after short delay
            setTimeout(() => nextStep(), 300);
        });
    });

    // Multi-select options
    document.querySelectorAll('.quiz-option-multi').forEach(btn => {
        btn.addEventListener('click', () => {
            const value = btn.dataset.value;

            // Handle "none needed" option
            if (value === 'none') {
                quizState.answers.facilities = ['none'];
                btn.closest('.quiz-step').querySelectorAll('.quiz-option-multi').forEach(b => {
                    b.classList.remove('selected');
                });
                btn.classList.add('selected');
            } else {
                // Remove 'none' if other option selected
                const idx = quizState.answers.facilities.indexOf('none');
                if (idx > -1) {
                    quizState.answers.facilities.splice(idx, 1);
                    btn.closest('.quiz-step').querySelector('[data-value="none"]')?.classList.remove('selected');
                }

                // Toggle selection
                btn.classList.toggle('selected');
                const valueIdx = quizState.answers.facilities.indexOf(value);
                if (valueIdx > -1) {
                    quizState.answers.facilities.splice(valueIdx, 1);
                } else {
                    quizState.answers.facilities.push(value);
                }
            }
        });
    });

    // Wide options (single select)
    document.querySelectorAll('.quiz-option-wide').forEach(btn => {
        btn.addEventListener('click', () => {
            const question = btn.dataset.question;
            const value = btn.dataset.value;

            quizState.answers[question] = value;

            btn.closest('.quiz-step').querySelectorAll('.quiz-option-wide').forEach(b => {
                b.classList.remove('selected');
            });
            btn.classList.add('selected');

            // Auto-advance or submit
            setTimeout(() => {
                if (quizState.currentStep === quizState.totalSteps) {
                    submitQuiz();
                } else {
                    nextStep();
                }
            }, 300);
        });
    });

    // Facilities continue button
    document.getElementById('facilities-next')?.addEventListener('click', () => {
        if (quizState.answers.facilities.length > 0) {
            nextStep();
        } else {
            showToast(QUIZ_STRINGS.select_option, 'warning');
        }
    });

    document.getElementById('quiz-send-form')?.addEventListener('submit', sendResults);
    document.getElementById('quiz-save-btn')?.addEventListener('click', saveResults);
    document.getElementById('quiz-restore-btn')?.addEventListener('click', restoreResults);

    updateProgress();

    // Back from a beach page: "#results" marks the results view of this tab.
    const saved = savedResults();
    if (saved && window.location.hash === RESULTS_HASH) {
        restoreResults();
    } else if (saved) {
        document.getElementById('quiz-restore').classList.remove('hidden');
    }
});

// The last results stay in this tab only, so Back can bring them straight back.
const RESULTS_KEY = 'bf_quiz_results';
const RESULTS_HASH = '#results';

function savedResults() {
    try {
        const saved = JSON.parse(sessionStorage.getItem(RESULTS_KEY) || 'null');
        return saved && saved.lang === QUIZ_LANG && Array.isArray(saved.data?.matches) ? saved : null;
    } catch (error) {
        return null;
    }
}

function rememberResults(data) {
    try {
        sessionStorage.setItem(RESULTS_KEY, JSON.stringify({ lang: QUIZ_LANG, data }));
    } catch (error) { /* private mode: the results link still works */ }
    window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search + RESULTS_HASH);
}

function restoreResults() {
    const saved = savedResults();
    if (!saved) return;
    document.querySelectorAll('.quiz-step').forEach(step => step.classList.add('hidden'));
    document.getElementById('quiz-nav').classList.add('hidden');
    document.getElementById('progress-bar').style.width = '100%';
    applyResults(saved.data);
    window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search + RESULTS_HASH);
}

function nextStep() {
    if (quizState.currentStep < quizState.totalSteps) {
        document.querySelector(`[data-step="${quizState.currentStep}"]`).classList.add('hidden');
        quizState.currentStep++;
        document.querySelector(`[data-step="${quizState.currentStep}"]`).classList.remove('hidden');
        updateProgress();
        updateNavigation();
    }
}

function prevStep() {
    if (quizState.currentStep > 1) {
        document.querySelector(`[data-step="${quizState.currentStep}"]`).classList.add('hidden');
        quizState.currentStep--;
        document.querySelector(`[data-step="${quizState.currentStep}"]`).classList.remove('hidden');
        updateProgress();
        updateNavigation();
    }
}

function updateProgress() {
    const progress = ((quizState.currentStep - 1) / quizState.totalSteps) * 100;
    document.getElementById('progress-bar').style.width = `${progress}%`;
}

function updateNavigation() {
    const prevBtn = document.getElementById('prev-btn');
    if (quizState.currentStep > 1) {
        prevBtn.classList.remove('hidden');
    } else {
        prevBtn.classList.add('hidden');
    }
}

async function submitQuiz() {
    // Hide current step, show loading
    document.querySelector(`[data-step="${quizState.currentStep}"]`).classList.add('hidden');
    document.getElementById('quiz-nav').classList.add('hidden');
    document.getElementById('quiz-loading').classList.remove('hidden');

    // Complete progress bar
    document.getElementById('progress-bar').style.width = '100%';

    try {
        // Call API
        const response = await fetch('/api/quiz/match.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ...quizState.answers, lang: QUIZ_LANG })
        });

        const data = await response.json();

        if (data.success) {
            rememberResults(data);
            applyResults(data);
            if (typeof window.bfTrack === 'function') {
                window.bfTrack('A2_quiz_complete', { source: 'quiz' });
            }
        } else {
            throw new Error(data.error || 'Failed to get results');
        }
    } catch (error) {
        console.error('Quiz error:', error);
        showToast(QUIZ_STRINGS.error_generic, 'error');
        restartQuiz();
    }
}

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function applyResults(data) {
    quizState.resultsToken = data.results_token || null;
    quizState.resultsUrl = data.results_url || '';
    quizState.matches = data.matches || [];
    document.getElementById('quiz-restore').classList.add('hidden');
    document.getElementById('quiz-loading').classList.add('hidden');
    document.getElementById('quiz-found').textContent = data.message || QUIZ_STRINGS.results_sub;
    renderMatches(document.getElementById('results-list'), quizState.matches.slice(0, 3));
    document.getElementById('quiz-results').classList.remove('hidden');
    linkResults();
}

// Near misses are always under their own heading and always say why.
function renderMatches(container, matches) {
    const exact = matches.filter((beach) => beach.match_type !== 'near');
    const near = matches.filter((beach) => beach.match_type === 'near');
    container.innerHTML = [
        exact.length ? `<h3 class="quiz-group">${escapeHtml(QUIZ_STRINGS.exact_heading)}</h3>` : '',
        ...exact.map(resultCard),
        near.length ? `<h3 class="quiz-group">${escapeHtml(QUIZ_STRINGS.near_heading)}</h3><p class="quiz-group-intro">${escapeHtml(QUIZ_STRINGS.near_intro)}</p>` : '',
        ...near.map(resultCard)
    ].join('');
    if (typeof window.bfSyncShelfButtons === 'function') window.bfSyncShelfButtons();
}

function resultCard(beach) {
    const near = beach.match_type === 'near';
    const image = beach.cover_image || '/images/beaches/placeholder-beach.webp';
    const chips = (beach.access_note ? [beach.access_note] : []).concat(beach.match_reasons || []);
    return `
        <article class="result-card${near ? ' is-near' : ''}" data-bf-beach-id="${escapeHtml(beach.id)}" data-bf-beach-slug="${escapeHtml(beach.slug)}" data-bf-source="quiz">
            <img src="${escapeHtml(image)}"
                 data-fallback-src="/images/beaches/placeholder-beach.webp"
                 alt="${escapeHtml(beach.name)}"
                 class="w-24 h-24 object-cover rounded-lg shrink-0">
            <div class="flex-1 min-w-0">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h4 class="font-semibold text-warm-900"><a href="${escapeHtml(beach.url)}">${escapeHtml(beach.name)}</a></h4>
                        <p class="text-sm text-warm-500">${escapeHtml(beach.municipality)}</p>
                    </div>
                    <div class="match-score ${near ? 'near' : beach.score >= 90 ? 'excellent' : beach.score >= 75 ? 'great' : 'good'}">${Number(beach.score) || 0}%</div>
                </div>
                ${near ? `<div class="quiz-miss"><b>${escapeHtml(QUIZ_STRINGS.near_badge)}</b><ul aria-label="${escapeHtml(QUIZ_STRINGS.near_label)}">${(beach.miss_reasons || []).map((miss) => `<li>${escapeHtml(miss)}</li>`).join('')}</ul></div>` : ''}
                ${chips.length ? `<ul class="quiz-why">${chips.map((reason) => `<li>${escapeHtml(reason)}</li>`).join('')}</ul>` : ''}
                <div class="quiz-card-actions">
                    <a class="quiz-details" href="${escapeHtml(beach.url)}">${escapeHtml(QUIZ_STRINGS.view_details)} →</a>
                    <a href="${escapeHtml(beach.plan_url)}" data-bf-track="planner">${escapeHtml(QUIZ_STRINGS.plan)}</a>
                    <button type="button" aria-pressed="false" data-shelf-compare="${escapeHtml(beach.id)}" data-name="${escapeHtml(beach.name)}" data-image="${escapeHtml(image)}"><span data-shelf-label>${escapeHtml(QUIZ_STRINGS.compare_add)}</span></button>
                </div>
            </div>
        </article>
    `;
}

function linkResults() {
    if (!quizState.resultsUrl) return;
    const resultsUrl = window.location.origin + quizState.resultsUrl;
    const linkEl = document.getElementById('quiz-results-link');
    const waEl = document.getElementById('quiz-whatsapp-link');
    if (linkEl) linkEl.href = resultsUrl;
    if (waEl) waEl.href = `https://wa.me/?text=${encodeURIComponent(QUIZ_STRINGS.whatsapp_share + resultsUrl)}`;
}

async function sendResults(event) {
    event.preventDefault();
    const token = quizState.resultsToken;
    const email = document.getElementById('quiz-send-email')?.value?.trim() || '';
    if (!token || !email) return;

    try {
        const fd = new FormData();
        fd.set('email', email);
        fd.set('results_token', token);
        fd.set('website', '');
        const res = await fetch('/api/send-quiz-results.php', { method: 'POST', body: fd });
        const payload = await res.json();
        if (!res.ok || !payload.success) throw new Error(payload.error || 'Send failed');

        if (typeof showToast === 'function') showToast(QUIZ_STRINGS.email_sent, 'success', 3500);
        if (typeof window.bfTrack === 'function') window.bfTrack('L1_results_sent', { source: 'quiz' });
        unlockFullList();
    } catch (err) {
        if (typeof showToast === 'function') showToast(QUIZ_STRINGS.email_error, 'error', 4000);
    }
}

async function saveResults() {
    const token = quizState.resultsToken;
    if (!token) return;

    if (!QUIZ_AUTHENTICATED) {
        // Thread the results token through login so the matches actually get saved
        // afterward (the old '/quiz?src=quiz' target restarted the SPA and lost the
        // token, so the post-login save silently never happened). /quiz-results?save=1
        // auto-saves on landing once the user is authenticated.
        const saveReturn = quizState.resultsUrl + '&save=1&src=quiz';
        if (typeof showSignupPrompt === 'function') {
            showSignupPrompt('quiz', saveReturn);
        } else {
            window.location.href = '/login?redirect=' + encodeURIComponent(saveReturn);
        }
        return;
    }

    try {
        const fd = new FormData();
        fd.set('results_token', token);
        if (QUIZ_CSRF) fd.set('csrf_token', QUIZ_CSRF);
        const res = await fetch('/api/favorites/bulk-add.php', { method: 'POST', body: fd });
        const payload = await res.json();
        if (!res.ok || !payload.success) throw new Error(payload.error || 'Save failed');

        if (typeof showToast === 'function') showToast(QUIZ_STRINGS.saved_favorites, 'success', 3000);
        unlockFullList();
    } catch (err) {
        if (typeof showToast === 'function') showToast(QUIZ_STRINGS.save_error, 'error', 4000);
    }
}

function unlockFullList() {
    if (quizState.unlocked) return;
    quizState.unlocked = true;
    const full = document.getElementById('quiz-full-list');
    const fullList = document.getElementById('results-full-list');
    if (!full || !fullList) return;
    renderMatches(fullList, (quizState.matches || []).slice(0, 8));
    full.classList.remove('hidden');
}

function restartQuiz() {
    // Reset state
    quizState.currentStep = 1;
    quizState.answers = {
        activity: null,
        group: null,
        facilities: [],
        crowd: null,
        location: null
    };

    // Reset UI
    document.querySelectorAll('.quiz-option, .quiz-option-multi, .quiz-option-wide').forEach(btn => {
        btn.classList.remove('selected');
    });

    // Show first step
    document.querySelectorAll('.quiz-step').forEach(step => step.classList.add('hidden'));
    document.querySelector('[data-step="1"]').classList.remove('hidden');

    document.getElementById('quiz-loading').classList.add('hidden');
    document.getElementById('quiz-results').classList.add('hidden');
    document.getElementById('quiz-nav').classList.remove('hidden');

    quizState.resultsToken = null;
    quizState.resultsUrl = '';
    quizState.matches = [];
    quizState.unlocked = false;
    document.getElementById('quiz-restore').classList.add('hidden');
    if (window.location.hash === RESULTS_HASH) {
        window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
    }

    document.getElementById('quiz-full-list')?.classList.add('hidden');
    const fullList = document.getElementById('results-full-list');
    if (fullList) fullList.innerHTML = '';

    updateProgress();
    updateNavigation();
}
</script>

<?php
include APP_ROOT . '/components/footer.php';
?>
