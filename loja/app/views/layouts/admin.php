<?php
/** @var \Loja\Core\View $this */

use Loja\Core\DB;
use Loja\Core\Session;
use Loja\Core\Settings;
use Loja\Domain\Auth;

$user = Auth::user();
$flash = Session::getFlash('message');
$active = $active ?? '';
$isLive = Settings::isLive();
try {
    $badges = [
        'pedidos' => (int) DB::val("SELECT COUNT(*) FROM orders WHERE (status IN ('paid','processing') AND requires_shipping = 1) OR (status = 'pending' AND customer_says_paid_at IS NOT NULL)"),
        'avaliacoes' => (int) DB::val("SELECT COUNT(*) FROM reviews WHERE status = 'pending'"),
    ];
} catch (\Throwable) {
    $badges = [];
}
$nav = [
    ['Vendas', [
        ['painel', '/admin', 'Painel', 'chart', 'operator'],
        ['pedidos', '/admin/pedidos', 'Pedidos', 'bag', 'operator'],
        ['clientes', '/admin/clientes', 'Clientes', 'users', 'operator'],
        ['carrinhos', '/admin/carrinhos', 'Carrinhos abandonados', 'cart', 'operator'],
    ]],
    ['Catálogo', [
        ['produtos', '/admin/produtos', 'Produtos', 'box', 'operator'],
        ['categorias', '/admin/categorias', 'Categorias', 'tag', 'operator'],
        ['avaliacoes', '/admin/avaliacoes', 'Avaliações', 'star', 'operator'],
    ]],
    ['Marketing', [
        ['cupons', '/admin/cupons', 'Cupons', 'gift', 'operator'],
        ['newsletter', '/admin/newsletter', 'Newsletter', 'mail', 'operator'],
        ['banners', '/admin/banners', 'Banners', 'image', 'operator'],
        ['paginas', '/admin/paginas', 'Páginas', 'doc', 'operator'],
    ]],
    ['Loja', [
        ['frete', '/admin/frete', 'Frete e entrega', 'truck', 'operator'],
        ['configuracoes', '/admin/configuracoes', 'Configurações', 'cog', 'manager'],
        ['usuarios', '/admin/usuarios', 'Usuários', 'user', 'owner'],
        ['auditoria', '/admin/auditoria', 'Auditoria', 'shield', 'owner'],
    ]],
];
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
<body class="min-h-screen bg-slate-50 font-sans text-ink antialiased">
<a href="#conteudo" class="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 focus:rounded-lg focus:bg-white focus:px-4 focus:py-2">Pular para o conteúdo</a>

<div class="flex min-h-screen">
  <aside id="adm-sidebar" class="fixed inset-y-0 left-0 z-40 flex w-64 -translate-x-full flex-col bg-[#0f1b2d] transition-transform duration-200 lg:translate-x-0" aria-label="Menu do painel">
    <div class="flex h-16 items-center gap-3 border-b border-white/10 px-5">
      <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-white/10 text-white"><?= icon('bag', 'h-5 w-5') ?></span>
      <div class="min-w-0">
        <p class="truncate text-sm font-semibold text-white"><?= e(store_name()) ?></p>
        <p class="text-xs text-slate-400">Painel da loja</p>
      </div>
      <button type="button" class="ml-auto rounded-lg p-1.5 text-slate-400 hover:bg-white/10 hover:text-white lg:hidden" data-adm-close aria-label="Fechar menu"><?= icon('x', 'h-5 w-5') ?></button>
    </div>
    <nav class="adm-nav flex-1 space-y-5 overflow-y-auto px-3 py-4">
      <?php foreach ($nav as [$group, $links]): ?>
        <?php $visible = array_filter($links, static fn (array $l): bool => Auth::can($l[4])); if (!$visible) { continue; } ?>
        <div>
          <p class="px-3 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500"><?= e($group) ?></p>
          <div class="space-y-0.5">
            <?php foreach ($visible as [$key, $href, $label, $ic]): ?>
              <a href="<?= e($href) ?>" class="<?= $active === $key ? 'active' : '' ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>>
                <?= icon($ic, 'h-[18px] w-[18px] shrink-0') ?><span class="flex-1"><?= e($label) ?></span>
                <?php if (!empty($badges[$key])): ?><span class="rounded-full bg-amber-400 px-2 py-0.5 text-[11px] font-bold text-slate-900"><?= (int) $badges[$key] ?></span><?php endif; ?>
              </a>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </nav>
    <div class="border-t border-white/10 p-3">
      <a href="/" target="_blank" rel="noopener" class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-slate-300 hover:bg-white/10 hover:text-white"><?= icon('external', 'h-[18px] w-[18px]') ?>Ver a loja</a>
    </div>
  </aside>
  <div class="fixed inset-0 z-30 hidden bg-slate-900/50 lg:hidden" data-adm-backdrop></div>

  <div class="flex min-w-0 flex-1 flex-col lg:pl-64">
    <header class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-slate-200 bg-white/95 px-4 backdrop-blur sm:px-6">
      <button type="button" class="rounded-lg p-2 text-ink-soft hover:bg-slate-100 lg:hidden" data-adm-open aria-label="Abrir menu" aria-controls="adm-sidebar"><?= icon('menu', 'h-5 w-5') ?></button>
      <h1 class="truncate text-base font-semibold sm:text-lg"><?= e($title ?? 'Painel') ?></h1>
      <div class="ml-auto flex items-center gap-2">
        <?php if (!$isLive): ?>
          <a href="/admin#lancamento" class="hidden items-center gap-1.5 rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-800 sm:inline-flex"><?= icon('clock', 'h-3.5 w-3.5') ?>Pré-lançamento</a>
        <?php else: ?>
          <span class="hidden items-center gap-1.5 rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800 sm:inline-flex"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Loja aberta</span>
        <?php endif; ?>
        <details class="relative" data-adm-menu>
          <summary class="flex cursor-pointer list-none items-center gap-2 rounded-xl px-2 py-1.5 hover:bg-slate-100">
            <span class="flex h-8 w-8 items-center justify-center rounded-full bg-primary text-xs font-bold text-white"><?= e(mb_strtoupper(mb_substr((string) ($user['name'] ?? '?'), 0, 1))) ?></span>
            <span class="hidden text-sm font-medium sm:block"><?= e(explode(' ', (string) ($user['name'] ?? ''))[0]) ?></span>
            <?= icon('chevron-down', 'h-4 w-4 text-ink-muted') ?>
          </summary>
          <div class="absolute right-0 mt-2 w-56 rounded-xl border border-slate-200 bg-white p-1.5 shadow-lift">
            <p class="px-3 py-2 text-xs text-ink-muted"><?= e((string) ($user['email'] ?? '')) ?><br><?= e(Auth::ROLE_LABELS[(string) ($user['role'] ?? '')] ?? '') ?></p>
            <a href="/admin/conta" class="flex items-center gap-2 rounded-lg px-3 py-2 text-sm hover:bg-slate-100"><?= icon('user', 'h-4 w-4') ?>Minha conta</a>
            <form method="post" action="/admin/sair"><?= csrf_field() ?>
              <button class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm text-rose-700 hover:bg-rose-50"><?= icon('logout', 'h-4 w-4') ?>Sair</button>
            </form>
          </div>
        </details>
      </div>
    </header>

    <main id="conteudo" class="flex-1 px-4 py-6 sm:px-6 lg:px-8">
      <?php if ($flash): ?>
        <?php $ft = (string) ($flash['type'] ?? 'info'); $fc = ['success' => 'border-emerald-200 bg-emerald-50 text-emerald-900', 'error' => 'border-rose-200 bg-rose-50 text-rose-900', 'warning' => 'border-amber-200 bg-amber-50 text-amber-900'][$ft] ?? 'border-sky-200 bg-sky-50 text-sky-900'; ?>
        <div class="mb-5 flex items-start gap-3 rounded-xl border px-4 py-3 text-sm <?= $fc ?>" role="<?= $ft === 'error' ? 'alert' : 'status' ?>">
          <?= icon($ft === 'success' ? 'check' : ($ft === 'error' ? 'alert' : 'info'), 'mt-0.5 h-4 w-4 shrink-0') ?>
          <div class="whitespace-pre-line"><?= e((string) ($flash['text'] ?? '')) ?></div>
        </div>
      <?php endif; ?>
      <?php if ($this->has('actions')): ?>
        <div class="mb-5 flex flex-wrap items-center justify-end gap-2"><?= $this->section('actions') ?></div>
      <?php endif; ?>
      <?= $this->section('content') ?>
    </main>
  </div>
</div>

<div id="toasts" class="pointer-events-none fixed bottom-4 right-4 z-50 flex w-[min(92vw,380px)] flex-col gap-2" aria-live="polite"></div>
<script nonce="<?= e(nonce()) ?>">window.ADM = <?= json_script(['csrf' => csrf_token()]) ?>;</script>
<script src="<?= e(asset('js/admin.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
</body>
</html>
