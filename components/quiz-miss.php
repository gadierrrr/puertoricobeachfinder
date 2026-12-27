<?php
/**
 * Why a quiz result is not a full match, plus anything to know before going.
 *
 * Expects: $view (quizSavedMatchView), $qrLang, $missBeach (current record or null)
 */
$missAccess = $missBeach !== null ? beachGettingThere($missBeach, $qrLang)['access'] : '';
?>
<?php if ($view['type'] === 'near'): ?>
<div class="quiz-miss"><b><?= h(trustText('near_badge', $qrLang)) ?></b><ul aria-label="<?= h(trustText('near_label', $qrLang)) ?>"><?php foreach ($view['misses'] as $miss): ?><li><?= h($miss) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<?php if ($missAccess !== ''): ?>
<p class="quiz-access"><?= h($missAccess) ?></p>
<?php endif; ?>
