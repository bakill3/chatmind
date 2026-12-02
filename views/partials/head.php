<?php
/** @var string|null $title */
use ChatMind\Http\Csrf;
use ChatMind\I18n;

$pageTitle = isset($title) && $title !== '' ? $title . ' · ChatMind' : 'ChatMind: replies that sound like you';
?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($pageTitle) ?></title>
<meta name="description" content="<?= e(t('meta.description')) ?>">
<meta name="csrf-token" content="<?= e(Csrf::token()) ?>">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#eef1f7">
<link rel="icon" href="/assets/img/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<script src="<?= e(asset('js/theme.js')) ?>"></script>
<script type="application/json" id="cm-i18n"><?= json_encode(I18n::group('js.'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
