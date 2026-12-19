<?php
/** @var \Erp\Core\View $this */

use Erp\Core\Session;
use Erp\Core\Settings;

$brand = Settings::get('cor_primaria', '#4338ca');
$flash = Session::getFlash('message');
?>
<!doctype html>
<html lang="pt-BR" class="h-full">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(($title ?? '') !== '' ? $title . ' · ' . app_name() : app_name()) ?></title>
<meta name="robots" content="noindex, nofollow">
<link rel="preload" href="<?= e(asset('fonts/inter-latin-wght-normal.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%23<?= e(ltrim($brand, '#')) ?>'/%3E%3Cpath d='M9 23V9l14 14V9' stroke='white' stroke-width='3' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
<style>:root{--brand-50:<?= e(Settings::rgbShade($brand, 1.92, '#4338ca')) ?>;--brand-100:<?= e(Settings::rgbShade($brand, 1.85, '#4338ca')) ?>;--brand-200:<?= e(Settings::rgbShade($brand, 1.68, '#4338ca')) ?>;--brand-500:<?= e(Settings::rgbShade($brand, 1.18, '#4338ca')) ?>;--brand-600:<?= e(Settings::rgb($brand, '#4338ca')) ?>;--brand-700:<?= e(Settings::rgbShade($brand, 0.84, '#4338ca')) ?>;--brand-800:<?= e(Settings::rgbShade($brand, 0.7, '#4338ca')) ?>}</style>
</head>
<body class="h-full bg-surface">
<div class="grid min-h-full lg:grid-cols-[1.05fr_1fr]">
  <section class="relative hidden overflow-hidden bg-side lg:flex lg:flex-col lg:justify-between lg:p-12" aria-hidden="true">
    <div class="pointer-events-none absolute inset-0 opacity-[0.55]" style="background:radial-gradient(60rem 40rem at 0% 0%, rgb(var(--brand-600) / .35), transparent 60%),radial-gradient(40rem 30rem at 100% 100%, rgb(37 125 224 / .22), transparent 60%)"></div>
    <div class="relative flex items-center gap-3">
      <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-brand-600 text-white shadow-lg">
        <svg viewBox="0 0 32 32" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M9 23V9l14 14V9"/></svg>
      </span>
      <span class="text-lg font-semibold tracking-tight text-white"><?= e(app_name()) ?></span>
    </div>
    <div class="relative max-w-lg">
      <h1 class="text-[34px] font-semibold leading-tight tracking-tight text-white text-balance">Venda mais, controle tudo e feche o mês com números confiáveis.</h1>
      <p class="mt-4 text-[15px] leading-relaxed text-side-ink/70">Vendas, PDV, estoque com custo médio, compras com importação de XML, financeiro com conciliação, NF-e e controladoria gerencial — num só lugar, com trilha de auditoria à prova de adulteração.</p>
      <ul class="mt-8 grid grid-cols-2 gap-3 text-sm text-side-ink/85">
        <?php foreach ([['cash', 'PDV rápido com atalhos'], ['chart', 'DRE, DFC e EBITDA'], ['receipt', 'NF-e modelo 55'], ['shield', 'Perfis e 2FA'], ['layers', 'Estoque multidepósito'], ['check-circle', 'Conciliação OFX']] as [$ic, $tx]): ?>
          <li class="flex items-center gap-2.5 rounded-lg border border-white/10 bg-white/[0.04] px-3 py-2.5"><?= icon($ic, 'h-4 w-4 text-brand-200') ?><?= e($tx) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <p class="relative text-xs text-side-muted">Conexão protegida · Sessões expiram por inatividade · Cada ação é auditada</p>
  </section>

  <main class="flex items-center justify-center px-5 py-12 sm:px-10">
    <div class="w-full max-w-[400px]">
      <div class="mb-8 flex items-center gap-2.5 lg:hidden">
        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-brand-600 text-white">
          <svg viewBox="0 0 32 32" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M9 23V9l14 14V9"/></svg>
        </span>
        <span class="text-base font-semibold"><?= e(app_name()) ?></span>
      </div>
      <?php if (is_array($flash) && ($flash['text'] ?? '') !== ''): ?>
        <?php $ft = (string) ($flash['type'] ?? 'info'); ?>
        <div class="alert alert-<?= e(['success' => 'success', 'error' => 'error', 'warning' => 'warning'][$ft] ?? 'info') ?> mb-6" role="<?= $ft === 'error' ? 'alert' : 'status' ?>">
          <?= icon(['success' => 'check-circle', 'error' => 'x-circle', 'warning' => 'alert'][$ft] ?? 'info') ?><span><?= e($flash['text']) ?></span>
        </div>
      <?php endif; ?>
      <?= $this->section('content') ?>
    </div>
  </main>
</div>
<script src="<?= e(asset('js/app.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
</body>
</html>
