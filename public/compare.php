<?php
/**
 * Beach Comparison Page
 * Compare up to 3 beaches side-by-side: ?beaches=id,id,id and an optional
 * starting town (?from=<travelBases key>). Works without JavaScript once beaches
 * are in the address; compare-page.js adds the chooser and remembers the choice.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/../bootstrap.php';

require_once APP_ROOT . '/inc/beach_compare.php';

$lang = getCurrentLanguage();
$beaches = beachCompareLoad($_GET['beaches'] ?? null);
$baseKey = beachPlanParams(['from' => $_GET['from'] ?? ''])['from'];
$beachIds = array_map('strval', array_column($beaches, 'id'));
$comparePath = routeUrl('compare', $lang);

/** This page's address for a given set of beaches, keeping the starting town. */
$compareUrl = static function (array $ids) use ($comparePath, $baseKey): string {
    return $ids ? $comparePath . '?beaches=' . implode(',', array_map('rawurlencode', $ids)) . ($baseKey !== '' ? '&from=' . $baseKey : '') : $comparePath;
};

// Page metadata
$pageTitle = count($beaches) > 1
    ? __('compare.title_vs', ['names' => implode(' vs ', array_column($beaches, 'name'))])
    : __('compare.title');
$pageDescription = __('planner.cmp_description');
$privateAnalyticsTitle = __('compare.title');

// Breadcrumbs
$breadcrumbs = [
    ['name' => __('nav.home'), 'url' => routeUrl('home', $lang)],
    ['name' => __('compare.title')]
];

require_once APP_ROOT . '/components/seo-schemas.php';
$extraHead = ($extraHead ?? '')
    . '<meta name="referrer" content="origin">'
    . webPageSchema($pageTitle, $pageDescription, $comparePath)
    . breadcrumbSchema([
        ['name' => __('nav.home'), 'url' => routeUrl('home', $lang)],
        ['name' => __('compare.title'), 'url' => $comparePath],
    ]);

$skipMapCSS = true;
$redesignLayout = useRedesign();
$bodyClasses = trim(($bodyClasses ?? '') . ' rd-tool no-cmpbar');
include APP_ROOT . '/components/header.php';

$rows = count($beaches) > 1 ? beachCompareRows($beaches, $baseKey, $lang) : [];
$groups = [
    'differs' => array_filter($rows, static fn(array $row): bool => $row['differs']),
    'same' => array_filter($rows, static fn(array $row): bool => !$row['differs']),
];
$canAdd = count($beaches) < BEACH_COMPARE_MAX;
$compareConfig = [
    'path' => $comparePath,
    'from' => $baseKey,
    'asked' => isset($_GET['beaches']),
    'beaches' => array_map(static fn(array $b): array => [
        'id' => (string) $b['id'], 'name' => $b['name'], 'image' => getBeachImageUrl($b, 'thumb'),
    ], $beaches),
];
?>
<section class="bg-white border-b border-warm-200 py-6 pt-24 managed-page-hero"<?= pageHeroAttributes('compare') ?>>
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="mb-4">
            <?php include APP_ROOT . '/components/breadcrumbs.php'; ?>
        </div>
        <h1 class="text-2xl md:text-3xl font-bold text-warm-900"><?= h(__('compare.title')) ?></h1>
        <p class="text-warm-500 mt-1"><?= h(__('compare.subtitle')) ?></p>
    </div>
</section>

<div class="<?= $redesignLayout ? 'rd ' : '' ?>bday bday--wide ph-no-capture" id="compare" style="--cmp-n:<?= max(1, count($beaches)) ?>">
    <?php if (!$beaches): ?>
    <div class="bday-card">
        <h2><?= h(__('compare.no_beaches_selected')) ?></h2>
        <p><?= h(__('compare.empty_state_description')) ?></p>
        <div class="bday-actions">
            <button type="button" class="bday-btn bday-btn--main" data-compare-add aria-haspopup="dialog" hidden><?= h(__('compare.add_first_beach')) ?></button>
            <a class="bday-btn" href="<?= h(routeUrl('home', $lang)) ?>#beaches"><?= h(__('planner.browse')) ?></a>
            <a class="bday-btn" href="<?= h(routeUrl('planner', $lang)) ?>#saved"><?= h(__('planner.saved_title')) ?></a>
        </div>
    </div>
    <?php else: ?>
    <ul class="cmp-beaches">
        <?php foreach ($beaches as $beach):
            $beachUrl = routeUrl('beach_detail', $lang, ['slug' => (string) $beach['slug']]);
            $arrival = beachArrival($beach, $lang); ?>
        <li>
            <img src="<?= h(getBeachImageUrl($beach, 'medium')) ?>" data-fallback-src="/images/beaches/placeholder-beach.webp" alt="" width="400" height="220">
            <div class="cmp-beaches__body">
                <a href="<?= h($beachUrl) ?>"><?= h($beach['name']) ?></a>
                <p class="bday-meta"><?= h((string) $beach['municipality']) ?></p>
                <a class="bday-chip bday-chip--main" href="<?= h(routeUrl('planner', $lang) . '?beach=' . rawurlencode((string) $beach['slug'])) ?>" aria-label="<?= h(__('planner.plan_named', ['name' => $beach['name']])) ?>"><?= h(__('planner.plan')) ?></a>
                <a class="bday-chip" href="<?= h($arrival['url']) ?>"<?= $arrival['external'] ? ' target="_blank" rel="noopener"' : '' ?> aria-label="<?= h(__('planner.cmp_directions_named', ['label' => $arrival['label'], 'name' => $beach['name']]) . ($arrival['external'] ? ' ' . __('planner.cmp_opens_new') : '')) ?>"><?= h($arrival['label']) ?></a>
                <?php if ($arrival['note'] !== ''): ?><small><?= h($arrival['note']) ?></small><?php endif; ?>
                <a class="bday-chip" href="<?= h($compareUrl(array_values(array_diff($beachIds, [(string) $beach['id']])))) ?>" data-compare-remove="<?= h((string) $beach['id']) ?>" aria-label="<?= h(__('compare.aria_remove_named', ['name' => $beach['name']])) ?>"><?= h(__('planner.remove')) ?></a>
            </div>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php if (count($beaches) === 1): ?><p class="bday-callout"><?= h(__('compare.add_more_prompt')) ?></p><?php endif; ?>
    <div class="cmp-base">
        <?php if ($canAdd): ?><button type="button" class="bday-btn bday-btn--main" data-compare-add aria-haspopup="dialog" hidden><?= h(__('compare.add_beach')) ?></button><?php endif; ?>
        <a class="bday-btn" href="<?= h($comparePath) ?>" data-compare-clear><?= h(__('compare.clear_all')) ?></a>
    </div>
    <?php endif; ?>

    <?php if ($rows): ?>
    <form class="cmp-base" method="get" action="<?= h($comparePath) ?>" data-compare-base>
        <input type="hidden" name="beaches" value="<?= h(implode(',', $beachIds)) ?>">
        <label class="bday-field"><span><?= h(__('planner.cmp_from')) ?></span>
            <select name="from">
                <option value=""><?= h(__('planner.cmp_from_none')) ?></option>
                <?php foreach (travelBases() as $key => $base): ?>
                <option value="<?= h($key) ?>"<?= $baseKey === $key ? ' selected' : '' ?>><?= h($base['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="bday-btn"><?= h(__('planner.cmp_show')) ?></button>
    </form>
    <?php // Explicit roles: the grid layout in _planner.css would otherwise drop table semantics. ?>
    <table class="cmp" role="table">
        <caption><?= h(__('planner.cmp_caption')) ?>. <?= h(__('planner.cmp_note')) ?></caption>
        <thead role="rowgroup">
            <tr role="row">
                <td role="cell"></td>
                <?php foreach ($beaches as $beach): ?><th scope="col" role="columnheader"><?= h($beach['name']) ?></th><?php endforeach; ?>
            </tr>
        </thead>
        <?php foreach ($groups as $groupKey => $groupRows): if (!$groupRows && $groupKey === 'same') continue; ?>
        <tbody class="cmp--<?= h($groupKey) ?>" role="rowgroup">
            <tr role="row"><th class="cmp__group" scope="rowgroup" role="rowheader"><?= h(__('planner.cmp_' . $groupKey)) ?></th></tr>
            <?php if (!$groupRows): ?><tr role="row"><td role="cell" class="cmp__none"><?= h(__('planner.cmp_none_differ')) ?></td></tr><?php endif; ?>
            <?php foreach ($groupRows as $row): ?>
            <tr role="row" data-compare-row="<?= h($row['key']) ?>">
                <th scope="row" role="rowheader"><?= h($row['label']) ?></th>
                <?php foreach ($row['cells'] as $cell): ?>
                <td role="cell" class="is-<?= h($cell['tone']) ?>"><?= h($cell['text']) ?><?php if ($cell['small'] !== ''): ?><small><?= h($cell['small']) ?></small><?php endif; ?></td>
                <?php endforeach; ?>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>
    <?php include APP_ROOT . '/components/planner/beach-picker.php'; ?>
</div>
<script type="application/json" id="compare-config"><?= json_encode($compareConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script defer src="/assets/js/beach-plan-core.js?v=1" <?= cspNonceAttr() ?>></script>
<script defer src="/assets/js/beach-picker.js?v=1" <?= cspNonceAttr() ?>></script>
<script defer src="/assets/js/compare-page.js?v=1" <?= cspNonceAttr() ?>></script>

<?php include APP_ROOT . '/components/footer.php'; ?>
