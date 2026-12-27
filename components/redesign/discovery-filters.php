<?php
/**
 * Optional trip filters plus the chips for whatever is active. Used once per
 * page by templates/redesign/home.php, in the directory or in the map view.
 * It is a plain GET form, so it also works before or without JavaScript;
 * redesign-home.js applies changes immediately and hides the submit button.
 *
 * In scope: $rdState, $rdCtx, $rdT, $lang, $chipTags, $chipLabels.
 */
$rdTripCount = ($rdState['base'] !== '' ? 1 : 0) + ($rdState['max'] ? 1 : 0) + count($rdState['need'])
    + count(array_intersect($rdState['tags'], $chipTags));
$rdChips = discoveryChips($rdState, $rdCtx);
?>
<div class="rd-refine">
  <details class="rd-filters" id="rdFilters">
    <summary><span><?= h($rdT['filters']) ?></span><b id="rdFiltersOn"<?= $rdTripCount ? '' : ' hidden' ?>><?= h(discoverySay($rdT['filters_on'], ['count' => $rdTripCount])) ?></b></summary>
    <form id="rdFilterForm" method="get" action="<?= h(routeUrl('home', $lang)) ?>">
      <?php foreach (['q' => '', 'region' => '', 'municipality' => '', 'sort' => 'score', 'view' => 'list'] as $field => $default): if ($rdState[$field] !== $default): ?>
      <input type="hidden" name="<?= $field ?>" value="<?= h($rdState[$field]) ?>">
      <?php endif; endforeach; ?>
      <?php foreach (array_diff($rdState['tags'], $chipTags) as $tag): ?>
      <input type="hidden" name="tags[]" value="<?= h($tag) ?>">
      <?php endforeach; ?>
      <label><span><?= h($rdT['base']) ?></span>
        <select name="base" id="rdBase">
          <option value=""><?= h($rdT['base_any']) ?></option>
          <?php foreach (travelBases() as $key => $base): ?>
          <option value="<?= h($key) ?>"<?= $rdState['base'] === $key ? ' selected' : '' ?>><?= h($base['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><span><?= h($rdT['max']) ?></span>
        <select name="max" id="rdMax" aria-describedby="rdMaxHint"<?= $rdState['base'] === '' ? ' disabled' : '' ?>>
          <option value=""><?= h($rdT['max_any']) ?></option>
          <?php foreach (DISCOVERY_MAX as $minutes): ?>
          <option value="<?= $minutes ?>"<?= $rdState['max'] === $minutes ? ' selected' : '' ?>><?= h(discoverySay($rdT['max_option'], ['min' => $minutes])) ?></option>
          <?php endforeach; ?>
        </select>
        <small id="rdMaxHint"<?= $rdState['base'] === '' ? '' : ' hidden' ?>><?= h($rdT['max_needs_base']) ?></small>
      </label>
      <fieldset>
        <legend><?= h($rdT['must_have']) ?></legend>
        <?php foreach (array_keys(DISCOVERY_NEEDS) as $need): ?>
        <label class="rd-tick"><input type="checkbox" name="need[]" value="<?= h($need) ?>"<?= in_array($need, $rdState['need'], true) ? ' checked' : '' ?>><span><?= h($rdT['need'][$need]) ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <fieldset>
        <legend><?= h($rdT['activity']) ?></legend>
        <?php foreach ($chipTags as $tag): ?>
        <label class="rd-tick"><input type="checkbox" name="tags[]" value="<?= h($tag) ?>"<?= in_array($tag, $rdState['tags'], true) ? ' checked' : '' ?>><span><?= h($chipLabels[$tag]) ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <p class="rd-filters-note"><?= h($rdT['filters_note']) ?></p>
      <button type="submit" class="rd-filters-go" id="rdFiltersGo"><?= h($rdT['apply']) ?></button>
    </form>
  </details>
  <div class="rd-chips" id="rdChips" role="group" aria-label="<?= h($rdT['active']) ?>"<?= $rdChips === '' ? ' hidden' : '' ?>><?= $rdChips ?></div>
</div>
