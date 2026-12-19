<?php
/**
 * Layout mínimo para o destinatário abrir o DANFE por link assinado (sem login, sem menu).
 * @var \Erp\Core\View $this
 */
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(($title ?? '') !== '' ? $title . ' · ' . app_name() : app_name()) ?></title>
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="bg-surface">
<main class="mx-auto max-w-5xl px-3 py-6 sm:px-6">
  <?= $this->section('content') ?>
</main>
<script src="<?= e(asset('js/app.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
</body>
</html>
