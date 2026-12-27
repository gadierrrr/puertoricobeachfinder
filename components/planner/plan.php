<?php
/**
 * The plan for one beach. Rendered by public/beach-day.php and, when the
 * visitor changes beach or date, by /api/beach-plan.php.
 * Expects $facts (beachPlanFacts), $lang and $params (beachPlanParams).
 * Parts marked data-needs-js only work with the script and start hidden.
 */
$planTravel = $facts['travel'][$params['from']] ?? null;
$planArrival = $facts['arrivalAction'];
$planGuide = static fn(string $path): string => localizePath($path, $lang);
// From Culebra, a Culebra beach is a drive; from anywhere else it is a crossing.
$planCrosses = $planTravel ? $planTravel['kind'] === 'crossing' : $facts['crossing'] !== '';
$planIf = static fn(bool $show): string => $show ? '' : ' hidden';
?>
<article class="bday-plan" data-plan-beach="<?= h($facts['slug']) ?>" aria-labelledby="bday-plan-title">
    <header class="bday-card bday-beach">
        <img src="<?= h($facts['image']) ?>" data-fallback-src="/images/beaches/placeholder-beach.webp" alt="" width="640" height="360">
        <div class="bday-beach__text">
            <h2 id="bday-plan-title" tabindex="-1"><?= h($facts['name']) ?></h2>
            <p class="bday-meta"><?= h(implode(' · ', array_filter([$facts['town'], $facts['accessLabel']]))) ?></p>
            <?php if ($facts['dateText'] !== ''): ?><p class="bday-date"><?= h($facts['dateText']) ?></p><?php endif; ?>
            <a class="bday-link" href="<?= h($facts['url']) ?>"><?= h(__('planner.open_named', ['name' => $facts['name']])) ?></a>
        </div>
    </header>

    <section class="bday-card" aria-labelledby="bday-arrive-title">
        <h3 id="bday-arrive-title"><?= h(__('planner.getting_there')) ?></h3>
        <?php if ($facts['accessUnconfirmed']): ?><p class="bday-callout"><?= h(__('planner.access_unconfirmed')) ?></p><?php endif; ?>
        <?php if ($facts['crossing'] !== ''): ?><p class="bday-callout" data-plan-crossing<?= $planIf($planCrosses) ?>><?= h(__('planner.crossing_' . $facts['crossing'])) ?></p><?php endif; ?>
        <p data-plan-travel><?= h($planTravel['text'] ?? __('planner.travel_pick')) ?></p>
        <dl class="bday-facts">
            <div><dt><?= h(__('planner.access')) ?></dt><dd><?= h($facts['accessLabel'] ?: __('planner.unconfirmed')) ?></dd></div>
            <div><dt><?= h(__('planner.parking')) ?></dt><dd><?= h($facts['parking'] ?: __('planner.unconfirmed')) ?></dd></div>
        </dl>
        <?php if ($planArrival['note'] !== ''): ?><p class="bday-meta"><?= h($planArrival['note']) ?></p><?php endif; ?>
        <div class="bday-actions">
            <a class="bday-btn bday-btn--main" href="<?= h($planArrival['url']) ?>"<?= $planArrival['external'] ? ' target="_blank" rel="noopener"' : '' ?>><?= h($planArrival['label']) ?><?php if ($planArrival['external']): ?><span class="bday-sr"> <?= h(__('planner.cmp_opens_new')) ?></span><?php endif; ?></a>
            <?php if ($facts['crossing'] === 'island'): ?><a class="bday-btn" href="<?= h($planGuide('/guides/culebra-vs-vieques')) ?>"><?= h(__('planner.ferry_guide')) ?></a><?php endif; ?>
        </div>
    </section>

    <section class="bday-card" aria-labelledby="bday-time-title" data-needs-js hidden>
        <h3 id="bday-time-title"><?= h(__('planner.timeline')) ?></h3>
        <p class="bday-meta" data-plan-no-crossing<?= $planIf(!$planCrosses) ?>><?= h(__('planner.timeline_note')) ?></p>
        <p class="bday-meta" data-plan-crossing<?= $planIf($planCrosses) ?>><?= h(__('planner.timeline_crossing')) ?></p>
        <ol class="bday-times">
            <?php foreach (BEACH_PLAN_TIMES as $planKey): $planWater = in_array($planKey, ['cross', 'back'], true); ?>
            <li<?= $planWater ? ' data-plan-crossing' . $planIf($planCrosses) : '' ?>>
                <label for="bday-time-<?= h($planKey) ?>"><?= h(__('planner.time_' . $planKey)) ?></label>
                <input type="time" id="bday-time-<?= h($planKey) ?>" data-plan-time="<?= h($planKey) ?>">
                <span class="bday-meta" data-plan-time-note="<?= h($planKey) ?>"></span>
            </li>
            <?php endforeach; ?>
        </ol>
        <p class="bday-callout" role="status" data-plan-order hidden><?= h(__('planner.time_order')) ?></p>
        <?php if ($facts['sunset'] !== ''): ?><p class="bday-meta"><?= h(__('planner.time_sunset', ['time' => date('g:i A', strtotime($facts['sunset']))])) ?></p><?php endif; ?>
        <button type="button" class="bday-chip" data-plan-reset-times hidden><?= h(__('planner.time_reset')) ?></button>
    </section>

    <section class="bday-card" aria-labelledby="bday-backup-title">
        <h3 id="bday-backup-title"><?= h(__('planner.backup')) ?></h3>
        <?php if ($facts['backups']): ?>
        <p class="bday-meta"><?= h(__('planner.backup_note')) ?></p>
        <fieldset class="bday-options">
            <legend class="bday-sr"><?= h(__('planner.backup')) ?></legend>
            <?php foreach ($facts['backups'] as $planIndex => $planBackup): ?>
            <div class="bday-option">
                <input type="radio" name="bday-backup" id="bday-backup-<?= (int) $planIndex ?>" value="<?= h($planBackup['slug']) ?>"<?= ($params['backup'] !== '' ? $params['backup'] === $planBackup['slug'] : $planIndex === 0) ? ' checked' : '' ?>>
                <label for="bday-backup-<?= (int) $planIndex ?>"><strong><?= h($planBackup['name']) ?></strong> <span class="bday-meta"><?= h($planBackup['town']) ?></span><small><?= h($planBackup['reason']) ?></small></label>
                <a class="bday-link" href="<?= h(routeUrl('beach_detail', $lang, ['slug' => $planBackup['slug']])) ?>" aria-label="<?= h(__('planner.open_named', ['name' => $planBackup['name']])) ?>"><?= h(__('planner.open')) ?></a>
            </div>
            <?php endforeach; ?>
            <div class="bday-option" data-needs-js hidden>
                <input type="radio" name="bday-backup" id="bday-backup-none" value="none">
                <label for="bday-backup-none"><?= h(__('planner.backup_none')) ?></label>
            </div>
        </fieldset>
        <?php else: ?>
        <p><?= h(__('planner.backup_missing')) ?></p>
        <?php endif; ?>
    </section>

    <section class="bday-card" aria-labelledby="bday-pack-title">
        <h3 id="bday-pack-title"><?= h(__('planner.packing')) ?></h3>
        <ul class="bday-pack" data-plan-packing>
            <?php foreach ($facts['packing'] as $planItem): ?>
            <li<?= $planItem['crossing'] ? ' data-plan-crossing' . $planIf($planCrosses) : '' ?>>
                <input type="checkbox" id="bday-pack-<?= h($planItem['key']) ?>" data-plan-packed="<?= h($planItem['key']) ?>">
                <label for="bday-pack-<?= h($planItem['key']) ?>"><?= h($planItem['label']) ?><?php if ($planItem['why'] !== ''): ?> <small><?= h($planItem['why']) ?></small><?php endif; ?></label>
            </li>
            <?php endforeach; ?>
        </ul>
        <form class="bday-inline" data-plan-extra data-needs-js hidden>
            <label class="bday-field"><span><?= h(__('planner.pack_add')) ?></span><input type="text" maxlength="80" autocomplete="off"></label>
            <button type="submit" class="bday-btn"><?= h(__('planner.pack_add_button')) ?></button>
        </form>
        <a class="bday-link" href="<?= h($planGuide('/guides/beach-packing-list')) ?>"><?= h(__('planner.pack_guide')) ?></a>
    </section>

    <section class="bday-card" aria-labelledby="bday-weather-title">
        <h3 id="bday-weather-title"><?= h(__('planner.conditions')) ?></h3>
        <?php if ($facts['forecast']['status'] === 'ready'): ?>
        <ul class="bday-weather"><?php foreach ($facts['forecast']['lines'] as $planLine): ?><li><?= h($planLine) ?></li><?php endforeach; ?></ul>
        <p class="bday-meta"><?= h($facts['forecast']['updated']) ?></p>
        <?php else: ?>
        <p><?= h(__('planner.weather_' . $facts['forecast']['status'])) ?></p>
        <?php endif; ?>
        <p class="bday-meta"><?= h(__('planner.conditions_note')) ?></p>
        <ul class="bday-links">
            <li><a class="bday-link" href="<?= h(BEACH_PLAN_NWS_URL) ?>" target="_blank" rel="noopener"><?= h(__('planner.check_official')) ?><span class="bday-sr"> <?= h(__('planner.cmp_opens_new')) ?></span></a></li>
            <li><a class="bday-link" href="<?= h($planGuide('/guides/beach-safety-tips')) ?>"><?= h(__('planner.safety_guide')) ?></a></li>
        </ul>
    </section>

    <section class="bday-card" aria-labelledby="bday-cost-title">
        <h3 id="bday-cost-title"><?= h(__('planner.costs')) ?></h3>
        <?php if ($facts['fees']): ?>
        <p class="bday-meta"><?= h(__('planner.fee_record')) ?></p>
        <?php foreach ($facts['fees'] as $planFee): ?><p><?= h($planFee) ?></p><?php endforeach; ?>
        <?php else: ?>
        <p><?= h($facts['feeUnknown']) ?></p>
        <?php endif; ?>
        <div data-needs-js hidden>
            <p class="bday-meta"><?= h(__('planner.costs_note')) ?></p>
            <ul class="bday-costs" data-plan-costs></ul>
            <button type="button" class="bday-chip" data-plan-cost-add><?= h(__('planner.cost_add')) ?></button>
            <p class="bday-total" data-plan-total-row hidden><?= h(__('planner.total')) ?>: <output data-plan-total></output></p>
        </div>
    </section>

    <section class="bday-card" data-needs-js hidden>
        <label class="bday-field" for="bday-notes"><span class="bday-h3"><?= h(__('planner.notes')) ?></span></label>
        <p class="bday-meta" id="bday-notes-hint"><?= h(__('planner.notes_hint')) ?></p>
        <textarea id="bday-notes" rows="3" maxlength="1000" data-plan-notes aria-describedby="bday-notes-hint"></textarea>
    </section>

    <section class="bday-card bday-take" aria-labelledby="bday-take-title" data-needs-js hidden>
        <h3 id="bday-take-title"><?= h(__('planner.take')) ?></h3>
        <p class="bday-meta"><?= h(__('planner.take_note')) ?></p>
        <div class="bday-actions">
            <button type="button" class="bday-btn bday-btn--main" data-plan-take="download"><?= h(__('planner.download')) ?></button>
            <button type="button" class="bday-btn" data-plan-take="print"><?= h(__('planner.print')) ?></button>
            <button type="button" class="bday-btn" data-plan-take="text"><?= h(__('planner.copy_text')) ?></button>
            <button type="button" class="bday-btn" data-plan-take="link"><?= h(__('planner.copy_link')) ?></button>
            <button type="button" class="bday-btn" data-plan-take="whatsapp"><?= h(__('planner.whatsapp')) ?></button>
            <button type="button" class="bday-btn" data-plan-take="share" hidden><?= h(__('planner.share')) ?></button>
        </div>
        <p role="status" class="bday-status" data-plan-status></p>
        <label class="bday-field" data-plan-manual hidden><span><?= h(__('planner.copy_failed')) ?></span><textarea rows="5" readonly></textarea></label>
        <p class="bday-meta" data-plan-kept></p>
        <button type="button" class="bday-chip" data-plan-clear><?= h(__('planner.clear')) ?></button>
    </section>
</article>
