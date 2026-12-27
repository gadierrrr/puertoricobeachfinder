<?php
/**
 * Offline Page
 * Shown when user is offline and page isn't cached. The service worker keeps one
 * copy for every address, so it carries both languages and beach-plan-offline.js
 * shows the one that matches the address, along with any plan on the device.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/../bootstrap.php';
// This page hand-rolls its <head> (it must stay self-contained for the offline
// fallback) instead of using components/header.php, so it must pull in the CSP
// helpers itself — otherwise the cspNonceAttr() call below fatals with
// "undefined function" and the page 500s. security_headers.php also emits the
// CSP/security headers and guards against output being already sent.
require_once APP_ROOT . '/inc/security_headers.php';
require_once APP_ROOT . '/inc/helpers.php';
require_once APP_ROOT . '/inc/i18n.php';

$redesignLayout = useRedesign();
$offlineLang = getCurrentLanguage();
$offlineCopy = [
    'en' => [
        'title' => "You're Offline",
        'text' => 'We could not reach the site. Pages you have already opened may still work.',
        'plan' => 'Your saved beach day',
        'plan_note' => 'Kept on this device. Weather and times may have changed since you saved it.',
        'retry' => 'Try Again',
        'home' => 'Go to Home',
        'home_url' => '/',
    ],
    'es' => [
        'title' => 'No tienes conexión',
        'text' => 'No pudimos conectar con el sitio. Las páginas que ya abriste quizás todavía funcionen.',
        'plan' => 'Tu día de playa guardado',
        'plan_note' => 'Guardado en este dispositivo. El tiempo y las horas pueden haber cambiado desde que lo guardaste.',
        'retry' => 'Intentar otra vez',
        'home' => 'Ir al inicio',
        'home_url' => '/es',
    ],
];
?>
<!DOCTYPE html>
<html lang="<?= h($offlineLang) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Offline | Puerto Rico Beach Finder</title>
    <link rel="stylesheet" href="/assets/css/tailwind.min.css">
    <link rel="stylesheet" href="/assets/css/styles.css">
    <?php if ($redesignLayout): ?>
    <link href="https://fonts.googleapis.com/css2?family=Alfa+Slab+One&family=Hanken+Grotesk:wght@400;500;600;700&family=Saira+Semi+Condensed:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/redesign.css">
    <?php endif; ?>
</head>
<body class="bg-gray-50 min-h-screen flex items-center justify-center p-4<?= $redesignLayout ? ' redesign rd-error' : '' ?>">
    <div class="offline-page">
        <?php foreach ($offlineCopy as $copyLang => $copy): ?>
        <main lang="<?= h($copyLang) ?>" data-offline-lang="<?= h($copyLang) ?>"<?= $copyLang === $offlineLang ? '' : ' hidden' ?>>
            <div class="offline-page__icon" aria-hidden="true">🏖️</div>
            <h1><?= h($copy['title']) ?></h1>
            <p><?= h($copy['text']) ?></p>
            <section class="offline-page__plan" data-offline-plan hidden>
                <h2><?= h($copy['plan']) ?></h2>
                <p><small><?= h($copy['plan_note']) ?></small></p>
                <div data-offline-sections></div>
            </section>
            <div class="offline-page__actions">
                <button type="button" data-offline-retry><?= h($copy['retry']) ?></button>
                <a href="<?= h($copy['home_url']) ?>"><?= h($copy['home']) ?></a>
            </div>
        </main>
        <?php endforeach; ?>
    </div>
    <script src="/assets/js/beach-plan-offline.js" <?= cspNonceAttr() ?>></script>
</body>
</html>
