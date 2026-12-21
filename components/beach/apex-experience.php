<?php
// The real href keeps the guide navigable without JS or dialog support.
$launchText = $es ? 'Explorar en 3D' : 'Explore in 3D';
$closeText = $es ? 'Volver a la guía' : 'Back to guide';
?>
<a class="apex-entry inline-flex" data-apex-launch href="<?= h($href) ?>">
    <svg viewBox="0 0 24 24" width="22" height="22" fill="none" aria-hidden="true">
        <path d="M12 2 21 7v10l-9 5-9-5V7Z" fill="currentColor" opacity=".12"/>
        <path d="M12 2 21 7v10l-9 5-9-5V7Zm0 20V12m9-5-9 5-9-5m4.5-2.5 9 5" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
    </svg>
    <?= $launchText ?>
</a>
<dialog id="apex-explorer" aria-label="<?= h($launchText . ' · ' . ($beach['name'] ?? $slug)) ?>"
        data-scenes="<?= h(implode(' ', array_keys($slugs))) ?>" hidden>
    <button type="button" class="apex-return" autofocus>← <?= $closeText ?></button>
    <p role="status" data-failed="<?= $es ? 'No se pudo abrir la vista 3D. Puedes volver a la guía.' : 'The 3D view could not load. You can return to the guide.' ?>">
        <?= $es ? 'Abriendo la vista 3D…' : 'Opening the 3D view…' ?>
    </p>
</dialog>
