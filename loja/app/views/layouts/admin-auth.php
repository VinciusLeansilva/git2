<?php
/** @var \Loja\Core\View $this */

use Loja\Core\Session;
use Loja\Core\Settings;

$flash = Session::getFlash('message');
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e(($title ?? 'Painel') . ' · ' . store_name()) ?></title>
<link rel="icon" href="/assets/img/favicon.svg">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<style nonce="<?= e(nonce()) ?>">:root{--c-primary:<?= e(Settings::rgb(setting('color_primary'), '#12243f')) ?>;--c-primary-dark:<?= e(Settings::rgbShade(setting('color_primary'), 0.7, '#12243f')) ?>;--c-primary-light:<?= e(Settings::rgbShade(setting('color_primary'), 1.35, '#12243f')) ?>;--c-accent:<?= e(Settings::rgb(setting('color_accent'), '#059669')) ?>;--c-accent-dark:<?= e(Settings::rgbShade(setting('color_accent'), 0.8, '#059669')) ?>}</style>
</head>
<body class="flex min-h-screen items-center justify-center bg-gradient-to-br from-slate-100 via-white to-slate-100 px-4 py-10 font-sans text-ink antialiased">
  <main class="w-full max-w-md">
    <div class="mb-6 flex flex-col items-center text-center">
      <span class="flex h-12 w-12 items-center justify-center rounded-2xl bg-primary text-white shadow-lift"><?= icon('lock', 'h-6 w-6') ?></span>
      <p class="mt-3 text-sm font-semibold text-ink-muted"><?= e(store_name()) ?></p>
      <h1 class="mt-1 font-display text-2xl font-bold"><?= e($title ?? 'Painel') ?></h1>
    </div>
    <?php if ($flash): ?>
      <div class="mb-4 rounded-xl border px-4 py-3 text-sm <?= ($flash['type'] ?? '') === 'error' ? 'border-rose-200 bg-rose-50 text-rose-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900' ?>" role="<?= ($flash['type'] ?? '') === 'error' ? 'alert' : 'status' ?>"><?= e((string) ($flash['text'] ?? '')) ?></div>
    <?php endif; ?>
    <div class="card card-pad"><?= $this->section('content') ?></div>
    <p class="mt-6 text-center text-xs text-ink-muted"><a href="/" class="hover:underline">← Voltar para a loja</a></p>
  </main>
</body>
</html>
