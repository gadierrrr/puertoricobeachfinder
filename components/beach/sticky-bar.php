<?php
/**
 * Beach Detail: Sticky Action Bar (Mobile)
 * Fixed bottom bar with Directions, Save, Share buttons.
 *
 * Expects: $beach, $lang, $arrival (beachArrival)
 */
?>
<!-- Sticky Quick Actions Bar (Mobile Only): Directions / Save / Share -->
<?php
$isFavorite = false;
if (isAuthenticated()) {
    $existingFav = queryOne(
        'SELECT id FROM user_favorites WHERE user_id = :user_id AND beach_id = :beach_id',
        [':user_id' => $_SESSION['user_id'], ':beach_id' => $beach['id']]
    );
    $isFavorite = (bool)$existingFav;
}
?>
<div class="beach-sticky-bar"
     aria-label="Quick actions"
     data-bf-beach-id="<?= h($beach['id']) ?>"
     data-bf-beach-slug="<?= h($beach['slug']) ?>"
     data-bf-municipality="<?= h($beach['municipality']) ?>"
     data-bf-source="beach_page_sticky">
    <a href="<?= h($arrival['external'] ? $arrival['url'] : '#getting-there') ?>"
       <?php if ($arrival['external']): ?>target="_blank" rel="noopener"<?php endif; ?>
       data-bf-track="<?= $arrival['external'] ? 'directions' : 'getting-there' ?>"
       class="sticky-directions"
       aria-label="<?= h($arrival['label']) ?>">
        <i data-lucide="navigation" class="w-4 h-4" aria-hidden="true"></i>
        <span><?= h($arrival['label']) ?></span>
    </a>

    <button type="button"
            class="sticky-secondary"
            data-action="toggleStickyFavorite"
            aria-label="<?= $isFavorite ? 'Remove from favorites' : 'Add to favorites' ?>"
            aria-pressed="<?= $isFavorite ? 'true' : 'false' ?>"
            id="sticky-favorite-btn">
        <span id="sticky-favorite-icon" aria-hidden="true"><?= $isFavorite ? '❤️' : '🤍' ?></span>
        <span><?= h(__('beach.save')) ?></span>
    </button>

    <button type="button"
            class="sticky-secondary"
            data-action="shareBeach" data-action-args='["<?= h($beach['slug']) ?>","<?= h(addslashes($beach['name'])) ?>"]'
            aria-label="<?= h(__('beach.share')) ?>">
        <i data-lucide="share-2" class="w-4 h-4" aria-hidden="true"></i>
        <span><?= h(__('beach.share')) ?></span>
    </button>
</div>

