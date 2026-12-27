<?php
/** One saved beach. Expects $shelfBeach, $lang and $source ("account" or "device"). */
$shelfAccess = beachAccessProfile($shelfBeach);
$shelfMeta = array_filter([
    (string) $shelfBeach['municipality'],
    getAccessLabelTranslated((string) ($shelfBeach['access_label'] ?? '')),
    $shelfAccess['crossing'] && !$shelfAccess['boat_only'] ? __('planner.cmp_crossing_island') : '',
]);
$shelfUrl = routeUrl('beach_detail', $lang, ['slug' => (string) $shelfBeach['slug']]);
?>
<li class="bday-saved__item" data-shelf-id="<?= h((string) $shelfBeach['id']) ?>" data-shelf-source="<?= h($source) ?>"
    data-shelf-name="<?= h($shelfBeach['name']) ?>" data-shelf-image="<?= h(getBeachImageUrl($shelfBeach, 'thumb')) ?>">
    <img src="<?= h(getBeachImageUrl($shelfBeach, 'thumb')) ?>" data-fallback-src="/images/beaches/placeholder-beach.webp" alt="" width="72" height="72" loading="lazy">
    <div class="bday-saved__body">
        <a class="bday-saved__name" href="<?= h($shelfUrl) ?>"><?= h($shelfBeach['name']) ?></a>
        <p class="bday-meta"><?= h(implode(' · ', $shelfMeta)) ?></p>
    </div>
    <div class="bday-actions">
        <a class="bday-chip" href="<?= h($shelfUrl) ?>" aria-label="<?= h(__('planner.open_named', ['name' => $shelfBeach['name']])) ?>"><?= h(__('planner.open')) ?></a>
        <a class="bday-chip bday-chip--main" href="<?= h(routeUrl('planner', $lang) . '?beach=' . rawurlencode((string) $shelfBeach['slug'])) ?>" aria-label="<?= h(__('planner.plan_named', ['name' => $shelfBeach['name']])) ?>"><?= h(__('planner.plan')) ?></a>
        <button type="button" class="bday-chip" data-shelf-compare aria-pressed="false" aria-label="<?= h(__('planner.compare_named', ['name' => $shelfBeach['name']])) ?>"><?= h(__('planner.compare')) ?></button>
        <button type="button" class="bday-chip" data-shelf-remove aria-label="<?= h(__('planner.remove_named', ['name' => $shelfBeach['name']])) ?>"><?= h(__('planner.remove')) ?></button>
    </div>
</li>
