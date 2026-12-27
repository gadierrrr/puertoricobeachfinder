<?php
/**
 * Beach detail: how to get there, in order (island crossing or boat first,
 * then the last leg). Shared by the redesign and classic layouts; owns the
 * #getting-there anchor that beachArrival() links to.
 *
 * Expects: $beach, $lang, $getting (beachGettingThere), $arrival (beachArrival)
 */
$gtNotes = !empty($beach['practical_reviewed_at']) && beachAccessProfile($beach)['unconfirmed'];
?>
<section id="getting-there" class="block getthere" aria-labelledby="getthere-title">
  <h2 class="h2 getthere-title" id="getthere-title"><?= h(trustText('getting_there', $lang)) ?></h2>
  <p class="getthere-sum"><?= h($getting['summary']) ?></p>
  <?php if ($getting['steps'] !== []): ?>
  <ol class="getthere-steps">
    <?php foreach ($getting['steps'] as $gtStep): ?>
    <li>
      <b><?= h($gtStep['title']) ?></b>
      <p><?= h($gtStep['body']) ?></p>
      <?php if ($gtStep['href'] !== null):
          $gtOut = str_starts_with($gtStep['href'], 'https://'); ?>
      <a class="getthere-link" href="<?= h($gtStep['href']) ?>"<?php if ($gtOut): ?> target="_blank" rel="noopener" data-bf-track="directions"<?php endif; ?>><?= h($gtStep['link']) ?> <?= $gtOut ? '↗' : '→' ?></a>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ol>
  <?php elseif ($arrival['external']): ?>
  <a class="getthere-link" href="<?= h($arrival['url']) ?>" target="_blank" rel="noopener" data-bf-track="directions"><?= h($arrival['label']) ?> ↗</a>
  <?php endif; ?>
  <?php $gtAccess = getAccessLabelTranslated(trim((string) ($beach['access_label'] ?? '')));
  if ($gtAccess !== '' && !$gtNotes && !beachAccessProfile($beach)['boat_only']): ?>
  <p class="getthere-note"><?= h(trustText('step_access', $lang, ['access' => $gtAccess])) ?></p>
  <?php endif; ?>
  <?php if ($gtNotes): ?>
  <a class="getthere-link" href="<?= h(useRedesign() ? '#section-extended-tips' : '#section-tips') ?>"><?= h(trustText('step_check_link', $lang)) ?> →</a>
  <?php endif; ?>
</section>
