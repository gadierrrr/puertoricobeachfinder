<?php
require_once APP_ROOT . '/inc/search_landings.php';
$visitCopy = searchLandingCopy();
if (!$visitCopy || $visitCopy['intro'] === '') return;
$visitEs = getCurrentLanguage() === 'es';
$visitRelated = [];
if (!empty($visitCopy['related_beaches'])) {
    require_once APP_ROOT . '/inc/beach_links.php';
    $visitRelated = resolvePublishedBeachLinks($visitCopy['related_beaches'], getCurrentLanguage());
    // Never link a page to itself.
    $visitSelf = basename((string) $visitCopy['path']);
    $visitRelated = array_filter($visitRelated, fn($b) => $b['slug'] !== $visitSelf);
}
// On a beach's own page the planner opens with that beach already chosen.
$visitPlanUrl = routeUrl('planner', getCurrentLanguage());
if (preg_match('#^/(?:beach|es/playa)/([a-z0-9-]+)$#', (string) $visitCopy['path'], $visitMatch)) {
    $visitPlanUrl .= '?beach=' . $visitMatch[1];
}
?>
<section class="visit-planner" aria-labelledby="visit-planner-title">
    <h2 id="visit-planner-title"><?= h($visitCopy['heading']) ?></h2>
    <p><?= h($visitCopy['intro']) ?></p>
    <nav aria-label="<?= h($visitEs ? 'Planifica tu visita' : 'Plan your visit') ?>">
        <a href="<?= h($visitPlanUrl) ?>" data-bf-track="planner"><?= h(__('planner.title')) ?></a>
        <a href="<?= h(localizePath('/beaches-near-me', getCurrentLanguage())) ?>" data-bf-track="planner"><?= h($visitEs ? 'Buscar playas cerca de mí' : 'Find beaches near me') ?></a>
        <a href="<?= h(localizePath('/beaches/with-parking', getCurrentLanguage())) ?>" data-bf-track="planner"><?= h($visitEs ? 'Playas con estacionamiento' : 'Beaches with parking') ?></a>
        <a href="<?= h(localizePath('/guides/beach-safety-tips', getCurrentLanguage())) ?>" data-bf-track="planner"><?= h($visitEs ? 'Condiciones y seguridad' : 'Conditions and safety') ?></a>
    </nav>
    <?php if ($visitRelated): ?>
    <h3 class="visit-planner__subhead"><?= h($visitCopy['related_heading']) ?></h3>
    <nav aria-label="<?= h($visitCopy['related_heading']) ?>">
        <?php foreach ($visitRelated as $relatedBeach): ?>
        <a href="<?= h($relatedBeach['url']) ?>" data-bf-track="planner"><?= h($relatedBeach['name']) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
</section>
