<!doctype html>
<html lang="<?= e(ChatMind\I18n::locale()) ?>">
<head>
<?= ChatMind\View::partial('head', ['title' => $title ?? '']) ?>
</head>
<body class="page-bare">
<?= $content ?>
</body>
</html>
