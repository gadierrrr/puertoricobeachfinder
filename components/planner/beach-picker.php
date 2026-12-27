<?php
/**
 * Accent-insensitive beach chooser shared by the planner and compare pages.
 * public/assets/js/beach-picker.js fills it. The list is searched in the
 * browser, so what a visitor types is never sent anywhere.
 */
$pickerStrings = [];
foreach (['loading', 'failed', 'none', 'one', 'many', 'first', 'full'] as $pickerKey) {
    $pickerStrings[$pickerKey] = __('planner.picker_' . $pickerKey);
}
?>
<dialog class="bday-picker<?= !empty($redesignLayout) ? ' rd' : '' ?> ph-no-capture" id="beach-picker" aria-labelledby="beach-picker-title"
        data-strings="<?= h(json_encode($pickerStrings, JSON_UNESCAPED_UNICODE)) ?>">
    <div class="bday-picker__head">
        <h2 id="beach-picker-title"><?= h(__('planner.picker_title')) ?></h2>
        <button type="button" class="bday-chip" data-picker-close><?= h(__('planner.close')) ?></button>
    </div>
    <label class="bday-field">
        <span><?= h(__('planner.picker_label')) ?></span>
        <input type="search" data-picker-input autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="beach-picker-status" aria-controls="beach-picker-list">
    </label>
    <p id="beach-picker-status" class="bday-meta" role="status" data-picker-status></p>
    <button type="button" class="bday-chip" data-picker-retry hidden><?= h(__('planner.picker_retry')) ?></button>
    <ul id="beach-picker-list" class="bday-picker__list" data-picker-list></ul>
</dialog>
