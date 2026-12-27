<?php
/**
 * Beach day planner and the visitor's saved list. Runs without an account; the
 * plan stays on the device unless the visitor chooses to copy or share it.
 *
 * ?beach=<slug> opens a beach. A shared link may add from, date, backup and
 * times; every one is checked in beachPlanParams() and nothing is stored here.
 */
require_once $_SERVER['DOCUMENT_ROOT'] . '/../bootstrap.php';

require_once APP_ROOT . '/inc/session.php';
if (isset($_COOKIE['BEACH_FINDER_SESSION']) && session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
    session_start();
}
require_once APP_ROOT . '/inc/beach_plan.php';
require_once APP_ROOT . '/inc/security_headers.php';

$lang = getCurrentLanguage();
$params = beachPlanParams($_GET);
if ($_GET && !headers_sent()) {
    // A link can say where and when someone is going, so no shared cache keeps it.
    header('Cache-Control: private, no-store');
    header_remove('CDN-Cache-Control');
}

$planBeach = beachPlanBySlug($params['beach']);
$planMissing = !$planBeach && isset($_GET['beach']);
$facts = $planBeach ? beachPlanFacts($planBeach, $params['date'], $lang, $params['backup']) : null;
if (!$facts || !in_array($params['backup'], array_column($facts['backups'], 'slug'), true)) {
    $params['backup'] = '';
}
$accountSaves = beachPlanAccountSaves();
$today = beachPlanToday();
$plannerUrl = routeUrl('planner', $lang);

$plannerStrings = [];
foreach ([
    'date', 'from', 'timeline', 'approximate', 'backup', 'packing', 'conditions', 'costs', 'cost', 'notes', 'total',
    'unconfirmed', 'time_leave', 'time_cross', 'time_arrive', 'time_pack', 'time_back', 'time_home', 'time_yours',
    'cost_label', 'cost_amount', 'cost_remove', 'cost_invalid', 'pack_remove', 'travel_pick', 'choose_beach', 'change_beach',
    'saved_loading', 'saved_failed', 'saved_empty', 'saved_blocked', 'compare', 'comparing', 'compare_go', 'removed_named',
    'remove_failed', 'download_done', 'copied', 'file_footer', 'share_title', 'share_text', 'stored', 'offline_ready',
    'not_stored', 'other_plan', 'clear_confirm', 'cleared', 'load_failed', 'offline_failed', 'picker_full',
] as $plannerKey) {
    $plannerStrings[$plannerKey] = __('planner.' . $plannerKey);
}
$plannerStrings['arrival'] = __('planner.getting_there');
$plannerConfig = [
    'lang' => $lang,
    'today' => $today,
    'planUrl' => absoluteUrl($plannerUrl),
    'planPath' => $plannerUrl,
    'compareUrl' => routeUrl('compare', $lang),
    'csrf' => $accountSaves ? csrfToken() : '',
    'params' => $params,
    'facts' => $facts,
    's' => $plannerStrings,
];

$pageTitle = $privateAnalyticsTitle = __('planner.title');
$pageDescription = __('planner.description');
$canonicalUrl = $plannerUrl;
$robotsOverride = 'noindex, follow';
$skipMapCSS = true;
$redesignLayout = useRedesign();
$bodyClasses = 'rd-tool bday-page no-cmpbar';
// The next page must not receive this address, which can hold plan details.
$extraHead = '<meta name="referrer" content="origin">';
include APP_ROOT . '/components/header.php';

ob_start();
?>
<section class="bday-saved" id="saved" aria-labelledby="bday-saved-title">
    <h2 id="bday-saved-title" tabindex="-1"><?= h(__('planner.saved_title')) ?></h2>
    <?php if ($accountSaves): ?>
    <p class="bday-meta" data-saved-heading="account"><?= h(__('planner.saved_account')) ?></p>
    <ul class="bday-saved__list" data-saved-list="account"><?= beachPlanShelfHtml($accountSaves, $lang, 'account') ?></ul>
    <?php endif; ?>
    <p class="bday-meta" data-saved-heading="device" hidden><?= h(__('planner.saved_device')) ?></p>
    <ul class="bday-saved__list" data-saved-list="device" hidden></ul>
    <p class="bday-status" role="status" data-saved-status></p>
    <div class="bday-empty" data-saved-empty<?= $accountSaves ? ' hidden' : '' ?>>
        <p><?= h(__('planner.saved_empty')) ?></p>
        <a class="bday-btn" href="<?= h(routeUrl('home', $lang)) ?>#beaches"><?= h(__('planner.browse')) ?></a>
    </div>
    <a class="bday-btn bday-btn--main" data-saved-compare href="<?= h(routeUrl('compare', $lang)) ?>" hidden></a>
</section>
<?php $savedSection = ob_get_clean(); ?>
<div class="<?= $redesignLayout ? 'rd ' : '' ?>bday ph-no-capture" id="beach-day" data-ph-mask>
    <header class="bday-head">
        <p class="bday-eyebrow"><?= h(__('planner.eyebrow')) ?></p>
        <h1><?= h(__('planner.title')) ?></h1>
        <p><?= h(__('planner.lead')) ?></p>
        <?php if ($facts): ?><a class="bday-link" href="#saved"><?= h(__('planner.jump_saved')) ?></a><?php else: ?><a class="bday-link" href="#plan" data-jump-plan hidden><?= h(__('planner.jump_plan')) ?></a><?php endif; ?>
    </header>
    <noscript><p class="bday-callout"><?= h(__('planner.no_script')) ?></p></noscript>
    <p class="bday-callout" data-planner-blocked role="status" hidden></p>

    <?php if (!$facts) echo $savedSection; ?>

    <section class="bday-work" id="plan" aria-labelledby="bday-setup-title">
        <div class="bday-callout" data-planner-other hidden>
            <p role="status"></p>
            <div class="bday-actions">
                <button type="button" class="bday-btn" data-planner-mine><?= h(__('planner.back_to_mine')) ?></button>
                <button type="button" class="bday-btn" data-planner-adopt><?= h(__('planner.use_this')) ?></button>
            </div>
        </div>
        <form class="bday-card bday-setup" method="get" action="<?= h($plannerUrl) ?>" data-planner-setup>
            <h2 id="bday-setup-title"><?= h(__('planner.setup_title')) ?></h2>
            <?php if ($planMissing): ?><p class="bday-callout" role="alert"><?= h(__('planner.beach_missing')) ?></p><?php endif; ?>
            <input type="hidden" name="beach" value="<?= h($facts['slug'] ?? '') ?>"<?= $facts ? '' : ' disabled' ?>>
            <div class="bday-field">
                <span id="bday-beach-label"><?= h(__('planner.beach')) ?></span>
                <div class="bday-choose">
                    <strong data-planner-beach><?= h($facts['name'] ?? '') ?></strong>
                    <button type="button" class="bday-btn<?= $facts ? '' : ' bday-btn--main' ?>" data-planner-pick aria-haspopup="dialog" data-needs-js hidden><?= h(__($facts ? 'planner.change_beach' : 'planner.choose_beach')) ?></button>
                    <noscript><a class="bday-link" href="<?= h(routeUrl('home', $lang)) ?>#beaches"><?= h(__('planner.browse')) ?></a></noscript>
                </div>
            </div>
            <label class="bday-field"><span><?= h(__('planner.date')) ?></span>
                <input type="date" name="date" min="<?= h($today) ?>" max="<?= h((new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d')) ?>" value="<?= h($params['date']) ?>">
            </label>
            <label class="bday-field"><span><?= h(__('planner.from')) ?></span>
                <select name="from">
                    <option value=""><?= h(__('planner.from_none')) ?></option>
                    <?php foreach (travelBases() as $baseKey => $base): ?>
                    <option value="<?= h($baseKey) ?>"<?= $params['from'] === $baseKey ? ' selected' : '' ?>><?= h($base['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="bday-btn" data-planner-submit><?= h(__('planner.update')) ?></button>
            <p class="bday-status" role="status" data-planner-status></p>
        </form>
        <div data-planner-detail aria-live="off"><?= $facts ? beachPlanDetailHtml($facts, $lang, $params) : '<p class="bday-hint">' . h(__('planner.start_here')) . '</p>' ?></div>
    </section>

    <?php if ($facts) echo $savedSection; ?>
    <?php include APP_ROOT . '/components/planner/beach-picker.php'; ?>
</div>
<div class="bday-print ph-no-capture" id="beach-day-print" data-ph-mask></div>
<script type="application/json" id="beach-day-config"><?= json_encode($plannerConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script defer src="/assets/js/beach-plan-core.js?v=1" <?= cspNonceAttr() ?>></script>
<script defer src="/assets/js/beach-picker.js?v=1" <?= cspNonceAttr() ?>></script>
<script defer src="/assets/js/beach-plan.js?v=1" <?= cspNonceAttr() ?>></script>
<?php include APP_ROOT . '/components/footer.php'; ?>
