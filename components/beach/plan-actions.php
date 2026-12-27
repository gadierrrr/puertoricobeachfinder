<?php
/**
 * "Plan this beach" link and add-to-compare toggle for one beach.
 * The compare list lives on this device (window.BFShelf, beach-shelf.js).
 *
 * Expects: $planBeach (id, slug, name, cover_image), $lang
 */
?>
<div class="planrow">
  <a class="planrow-btn" href="<?= h(routeUrl('planner', $lang) . '?beach=' . rawurlencode((string) $planBeach['slug'])) ?>" data-bf-track="planner"><?= h(trustText('plan_this_beach', $lang)) ?> →</a>
  <button class="planrow-btn" type="button" aria-pressed="false"
          data-shelf-compare="<?= h((string) $planBeach['id']) ?>"
          data-name="<?= h((string) $planBeach['name']) ?>"
          data-image="<?= h(getBeachImageUrl($planBeach, 'thumb')) ?>"><span aria-hidden="true">⇄</span> <span data-shelf-label><?= h(trustText('compare_add', $lang)) ?></span></button>
</div>
<?php include __DIR__ . '/plan-actions-script.php'; ?>
