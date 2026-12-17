<?php
/** @var \Loja\Core\View $this */

use Loja\Core\App;
use Loja\Core\Session;
use Loja\Core\Settings;
use Loja\Domain\Auth;
use Loja\Domain\Cart;
use Loja\Domain\Catalog;

$storeName = store_name();
$title = isset($title) && $title !== '' ? $title . ' | ' . $storeName : ($storeName . (setting('store_tagline') ? ' — ' . setting('store_tagline') : ''));
if (setting('seo_title') !== '' && empty($pageTitleSet) && ($isHome ?? false)) {
    $title = setting('seo_title');
}
$description = $description ?? (setting('seo_description') ?: setting('store_tagline'));
$canonical = $canonical ?? null;
$ogImage = $ogImage ?? (setting('logo') ? abs_url(img_url(setting('logo'), 800)) : null);
$categoriesNav = Catalog::categoryTree();
$cartCount = Cart::count();
$isAdmin = Auth::check();
$consent = (string) ($_COOKIE['loja_consent'] ?? '');
$marketing = $consent === 'all';
$ga4 = preg_match('/^G-[A-Z0-9]{4,15}$/', setting('ga4_id')) ? setting('ga4_id') : '';
$pixel = preg_match('/^\d{6,20}$/', setting('meta_pixel_id')) ? setting('meta_pixel_id') : '';
$pixPercent = (float) setting('pix_discount_percent');
$freeAbove = (int) setting('free_shipping_above_cents');
$announcement = setting('announcement_text');
if ($announcement === '') {
    $parts = [];
    if ($freeAbove > 0) { $parts[] = 'Frete grátis acima de ' . money($freeAbove); }
    if ($pixPercent > 0) { $parts[] = rtrim(rtrim(number_format($pixPercent, 1, ',', ''), '0'), ',') . '% OFF no Pix'; }
    $parts[] = 'Compra 100% segura';
    $announcement = implode('  •  ', $parts);
}
$flash = Session::getFlash('message');
$minimal = !empty($minimal);
$wa = whatsapp_link(setting('whatsapp_message'));
$pages = \Loja\Core\DB::all('SELECT slug, title FROM pages WHERE active = 1 AND show_in_footer = 1 ORDER BY position, id');
$config = [
    'csrf' => csrf_token(),
    'pixPercent' => $pixPercent,
    'freeShippingAbove' => $freeAbove,
    'ga4' => $ga4,
    'pixel' => $pixel,
    'marketingLoaded' => $marketing,
    'consent' => $consent,
    'installmentsMax' => (Settings::mpConfigured() && Settings::bool('mp_card_enabled')) ? Settings::int('installments_max', 12) : 0,
    'installmentsFree' => Settings::int('installments_interest_free', 1),
    'events' => $events ?? [],
];
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e(\Loja\Core\Str::limit((string) $description, 160)) ?>">
<?php if (!empty($noindex) || !Settings::isLive()): ?><meta name="robots" content="noindex, nofollow"><?php endif; ?>
<?php if ($canonical): ?><link rel="canonical" href="<?= e($canonical) ?>"><?php endif; ?>
<meta property="og:site_name" content="<?= e($storeName) ?>">
<meta property="og:locale" content="pt_BR">
<meta property="og:type" content="<?= e($ogType ?? 'website') ?>">
<meta property="og:title" content="<?= e($title) ?>">
<meta property="og:description" content="<?= e(\Loja\Core\Str::limit((string) $description, 200)) ?>">
<?php if ($canonical): ?><meta property="og:url" content="<?= e($canonical) ?>"><?php endif; ?>
<?php if ($ogImage): ?><meta property="og:image" content="<?= e($ogImage) ?>"><meta name="twitter:card" content="summary_large_image"><?php endif; ?>
<meta name="theme-color" content="<?= e(setting('color_primary') ?: '#12243f') ?>">
<?php if (setting('google_site_verification')): ?><meta name="google-site-verification" content="<?= e(setting('google_site_verification')) ?>"><?php endif; ?>
<?php if (setting('meta_domain_verification')): ?><meta name="facebook-domain-verification" content="<?= e(setting('meta_domain_verification')) ?>"><?php endif; ?>
<link rel="icon" href="<?= setting('logo') ? e(img_url(setting('logo'), 400)) : '/assets/img/favicon.svg' ?>">
<link rel="manifest" href="/site.webmanifest">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<style nonce="<?= e(nonce()) ?>">:root{--c-primary:<?= e(Settings::rgb(setting('color_primary'), '#12243f')) ?>;--c-primary-dark:<?= e(Settings::rgbShade(setting('color_primary'), 0.7, '#12243f')) ?>;--c-primary-light:<?= e(Settings::rgbShade(setting('color_primary'), 1.35, '#12243f')) ?>;--c-accent:<?= e(Settings::rgb(setting('color_accent'), '#059669')) ?>;--c-accent-dark:<?= e(Settings::rgbShade(setting('color_accent'), 0.8, '#059669')) ?>}</style>
<?php foreach (($jsonld ?? []) as $ld): ?>
<script type="application/ld+json" nonce="<?= e(nonce()) ?>"><?= json_script($ld) ?></script>
<?php endforeach; ?>
<?php if ($marketing && $ga4): ?>
<script async src="https://www.googletagmanager.com/gtag/js?id=<?= e($ga4) ?>" nonce="<?= e(nonce()) ?>"></script>
<script nonce="<?= e(nonce()) ?>">window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config',<?= json_script($ga4) ?>);</script>
<?php endif; ?>
<?php if ($marketing && $pixel): ?>
<script nonce="<?= e(nonce()) ?>">!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init',<?= json_script($pixel) ?>);fbq('track','PageView');</script>
<?php endif; ?>
<?= $this->section('head') ?>
</head>
<body class="min-h-screen flex flex-col">
<a href="#conteudo" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[100] btn btn-primary">Pular para o conteúdo</a>

<?php if ($isAdmin): ?>
<div class="bg-amber-400 text-amber-950 text-xs sm:text-sm">
  <div class="container-site flex items-center justify-between gap-3 py-2">
    <span class="font-medium"><?= Settings::isLive() ? 'Você está vendo a loja como administrador.' : '🔒 Pré-lançamento: só administradores veem a loja. Produtos de demonstração aparecem marcados.' ?></span>
    <a href="/admin" class="font-semibold underline underline-offset-2 whitespace-nowrap">Abrir painel →</a>
  </div>
</div>
<?php endif; ?>

<?php if ($announcement !== '' && !$minimal): ?>
<div class="bg-primary text-white">
  <p class="container-site py-2 text-center text-xs font-medium tracking-wide sm:text-sm"><?= e($announcement) ?></p>
</div>
<?php endif; ?>

<header class="sticky top-0 z-40 border-b border-slate-200/80 bg-white/95 backdrop-blur supports-[backdrop-filter]:bg-white/80">
  <div class="container-site flex h-16 items-center gap-3 sm:h-20 sm:gap-6">
    <?php if (!$minimal): ?><button type="button" class="btn-ghost -ml-2 rounded-lg p-2 lg:hidden" data-open="menu" aria-label="Abrir menu"><?= icon('menu', 'h-6 w-6') ?></button><?php endif; ?>
    <a href="/" class="flex shrink-0 items-center gap-2" aria-label="<?= e($storeName) ?> — página inicial">
      <?php if (setting('logo')): ?>
        <img src="<?= e(img_url(setting('logo'), 400)) ?>" alt="<?= e($storeName) ?>" class="h-9 w-auto sm:h-11" width="160" height="44">
      <?php else: ?>
        <span class="grid h-9 w-9 place-items-center rounded-xl bg-primary font-display text-lg font-extrabold text-white sm:h-10 sm:w-10"><?= e(mb_strtoupper(mb_substr($storeName, 0, 1))) ?></span>
        <span class="font-display text-lg font-extrabold tracking-tight text-ink sm:text-xl"><?= e($storeName) ?></span>
      <?php endif; ?>
    </a>
    <?php if ($minimal): ?>
    <p class="ml-auto flex items-center gap-2 text-sm font-medium text-emerald-700"><?= icon('lock', 'h-4 w-4') ?><span>Compra 100% segura</span></p>
    <?php else: ?>
    <form action="/busca" method="get" role="search" class="relative hidden flex-1 md:block" data-search>
      <label for="q-desktop" class="sr-only">Buscar produtos</label>
      <input id="q-desktop" name="q" type="search" autocomplete="off" value="<?= e($searchQuery ?? '') ?>" placeholder="O que você procura?" class="input rounded-full bg-slate-50 pl-11" data-search-input>
      <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-slate-400"><?= icon('search') ?></span>
      <div class="absolute inset-x-0 top-full z-50 mt-2 hidden overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-lift" data-search-results></div>
    </form>
    <nav class="ml-auto flex items-center gap-1 sm:gap-2" aria-label="Atalhos">
      <a href="/busca" class="btn-ghost rounded-lg p-2 md:hidden" aria-label="Buscar"><?= icon('search', 'h-6 w-6') ?></a>
      <a href="/meus-pedidos" class="btn-ghost hidden items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium sm:flex"><?= icon('box') ?><span>Meus pedidos</span></a>
      <button type="button" class="relative btn-ghost rounded-lg p-2" data-open="cart" aria-label="Abrir carrinho">
        <?= icon('bag', 'h-6 w-6') ?>
        <span class="absolute -right-0.5 -top-0.5 grid h-5 min-w-[1.25rem] place-items-center rounded-full bg-accent px-1 text-[11px] font-bold text-white <?= $cartCount ? '' : 'hidden' ?>" data-cart-count><?= (int) $cartCount ?></span>
      </button>
    </nav>
    <?php endif; ?>
  </div>
  <?php if ($categoriesNav && !$minimal): ?>
  <nav class="hidden border-t border-slate-100 lg:block" aria-label="Categorias">
    <ul class="container-site flex items-center gap-1 overflow-x-auto scrollbar-none py-1 text-sm font-medium">
      <li><a href="/produtos" class="block whitespace-nowrap rounded-lg px-3 py-2 text-ink-soft hover:bg-slate-100 hover:text-ink">Todos os produtos</a></li>
      <?php foreach ($categoriesNav as $c): ?>
        <li class="group relative">
          <a href="/categoria/<?= e($c['slug']) ?>" class="flex items-center gap-1 whitespace-nowrap rounded-lg px-3 py-2 text-ink-soft hover:bg-slate-100 hover:text-ink"><?= e($c['name']) ?><?php if ($c['children']): ?><?= icon('chevron-down', 'h-3.5 w-3.5 opacity-60') ?><?php endif; ?></a>
          <?php if ($c['children']): ?>
          <ul class="invisible absolute left-0 top-full z-50 min-w-[14rem] rounded-xl border border-slate-200 bg-white p-2 opacity-0 shadow-lift transition group-hover:visible group-hover:opacity-100 group-focus-within:visible group-focus-within:opacity-100">
            <?php foreach ($c['children'] as $ch): ?>
            <li><a href="/categoria/<?= e($ch['slug']) ?>" class="block rounded-lg px-3 py-2 hover:bg-slate-50"><?= e($ch['name']) ?></a></li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
      <li><a href="/ofertas" class="block whitespace-nowrap rounded-lg px-3 py-2 font-semibold text-rose-600 hover:bg-rose-50">Ofertas</a></li>
    </ul>
  </nav>
  <?php endif; ?>
</header>

<?php if ($flash): ?>
<div class="container-site mt-4" role="status">
  <div class="rounded-xl border px-4 py-3 text-sm <?= ($flash['type'] ?? '') === 'error' ? 'border-rose-200 bg-rose-50 text-rose-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800' ?>"><?= e($flash['text'] ?? '') ?></div>
</div>
<?php endif; ?>

<main id="conteudo" class="flex-1">
<?= $this->section('content') ?>
</main>

<?php if (!$minimal): ?>
<section class="mt-16 border-t border-slate-200 bg-white" aria-label="Por que comprar conosco">
  <div class="container-site grid grid-cols-2 gap-6 py-8 text-sm lg:grid-cols-4">
    <div class="flex items-center gap-3"><span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"><?= icon('shield') ?></span><div><p class="font-semibold">Compra segura</p><p class="text-ink-muted">Site protegido e pagamento criptografado</p></div></div>
    <div class="flex items-center gap-3"><span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"><?= icon('pix') ?></span><div><p class="font-semibold">Pix na hora</p><p class="text-ink-muted"><?= $pixPercent > 0 ? e(rtrim(rtrim(number_format($pixPercent, 1, ',', ''), '0'), ',')) . '% de desconto no Pix' : 'Aprovação imediata' ?></p></div></div>
    <div class="flex items-center gap-3"><span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"><?= icon('truck') ?></span><div><p class="font-semibold">Entrega rastreada</p><p class="text-ink-muted"><?= $freeAbove > 0 ? 'Frete grátis acima de ' . e(money($freeAbove)) : 'Enviamos para todo o Brasil' ?></p></div></div>
    <div class="flex items-center gap-3"><span class="grid h-11 w-11 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"><?= icon('refresh') ?></span><div><p class="font-semibold">Troca fácil</p><p class="text-ink-muted"><?= (int) setting('return_days') ?> dias para trocar ou devolver</p></div></div>
  </div>
</section>

<?php endif; ?>
<footer class="bg-ink text-slate-300 <?= $minimal ? 'mt-16' : '' ?>">
  <?php if (!$minimal): ?>
  <div class="container-site grid gap-10 py-12 md:grid-cols-2 lg:grid-cols-4">
    <div>
      <p class="font-display text-lg font-bold text-white"><?= e($storeName) ?></p>
      <p class="mt-2 text-sm leading-6 text-slate-400"><?= e(setting('store_tagline')) ?></p>
      <div class="mt-4 flex gap-3 text-sm">
        <?php foreach (['instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'youtube' => 'YouTube'] as $k => $label): ?>
          <?php if (preg_match('#^https://#', setting('social_' . $k))): ?><a href="<?= e(setting('social_' . $k)) ?>" target="_blank" rel="noopener" class="hover:text-white"><?= e($label) ?></a><?php endif; ?>
        <?php endforeach; ?>
      </div>
    </div>
    <div>
      <p class="text-sm font-semibold uppercase tracking-wider text-white">Institucional</p>
      <ul class="mt-3 space-y-2 text-sm">
        <?php foreach ($pages as $pg): ?><li><a class="hover:text-white" href="/pagina/<?= e($pg['slug']) ?>"><?= e($pg['title']) ?></a></li><?php endforeach; ?>
      </ul>
    </div>
    <div>
      <p class="text-sm font-semibold uppercase tracking-wider text-white">Atendimento</p>
      <ul class="mt-3 space-y-2 text-sm">
        <li><a class="hover:text-white" href="/meus-pedidos">Acompanhar pedido</a></li>
        <li><a class="hover:text-white" href="/contato">Fale conosco</a></li>
        <?php if (setting('store_email')): ?><li><a class="hover:text-white" href="mailto:<?= e(setting('store_email')) ?>"><?= e(setting('store_email')) ?></a></li><?php endif; ?>
        <?php if ($wa): ?><li><a class="hover:text-white" href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp</a></li><?php endif; ?>
        <li class="text-slate-400"><?= e(setting('business_hours')) ?></li>
      </ul>
    </div>
    <div>
      <p class="text-sm font-semibold uppercase tracking-wider text-white">Formas de pagamento</p>
      <div class="mt-3 flex flex-wrap gap-2 text-xs font-semibold">
        <?php
          $avail = \Loja\Domain\Payments::available();
          $badges = [];
          if (isset($avail['pix']) || isset($avail['pix_mp'])) { $badges[] = 'Pix'; }
          if (isset($avail['card_mp'])) { array_push($badges, 'Visa', 'Mastercard', 'Elo', 'Hipercard', 'Amex'); }
          if (isset($avail['boleto_mp'])) { $badges[] = 'Boleto'; }
          if (isset($avail['whatsapp'])) { $badges[] = 'Combinar pelo WhatsApp'; }
        ?>
        <?php foreach ($badges as $pm): ?><span class="rounded-md bg-white/10 px-2 py-1 text-white"><?= e($pm) ?></span><?php endforeach; ?>
      </div>
      <p class="mt-4 flex items-center gap-2 text-sm text-slate-400"><?= icon('lock', 'h-4 w-4') ?> Site seguro (HTTPS)</p>
    </div>
  </div>
  <?php endif; ?>
  <div class="border-t border-white/10">
    <div class="container-site py-5 text-xs leading-5 text-slate-400">
      <p>© <?= date('Y') ?> <?= e(setting('company_name') ?: $storeName) ?><?php if (setting('cnpj')): ?> · CNPJ <?= e(setting('cnpj')) ?><?php endif; ?><?php if (setting('address')): ?> · <?= e(setting('address')) ?><?php endif; ?></p>
      <p>Preços e condições válidos para compras no site. Imagens meramente ilustrativas.<?php if ($minimal): ?> · <a href="/pagina/trocas-e-devolucoes" class="underline hover:text-white">Trocas e devoluções</a> · <a href="/pagina/politica-de-privacidade" class="underline hover:text-white">Privacidade</a> · <a href="/pagina/termos-de-uso" class="underline hover:text-white">Termos de uso</a><?php endif; ?></p>
    </div>
  </div>
</footer>

<?php if ($wa): ?>
<a href="<?= e($wa) ?>" target="_blank" rel="noopener" class="fixed bottom-5 right-5 z-40 grid h-14 w-14 place-items-center rounded-full bg-[#25D366] text-white shadow-lift transition hover:scale-105 <?= !empty($hasStickyBar) ? 'bottom-24 lg:bottom-5' : '' ?>" aria-label="Falar no WhatsApp"><?= icon('whatsapp', 'h-7 w-7') ?></a>
<?php endif; ?>

<!-- Menu mobile -->
<div class="fixed inset-0 z-50 hidden" data-panel="menu" role="dialog" aria-modal="true" aria-label="Menu">
  <div class="absolute inset-0 bg-ink/50 animate-fade-in" data-close></div>
  <div class="absolute inset-y-0 left-0 flex w-[86%] max-w-sm flex-col bg-white shadow-lift">
    <div class="flex items-center justify-between border-b px-5 py-4"><span class="font-display text-lg font-bold">Menu</span><button type="button" class="btn-ghost rounded-lg p-2" data-close aria-label="Fechar menu"><?= icon('x') ?></button></div>
    <form action="/busca" method="get" class="border-b p-4"><label for="q-mobile" class="sr-only">Buscar</label><input id="q-mobile" type="search" name="q" placeholder="Buscar produtos" class="input"></form>
    <nav class="flex-1 overflow-y-auto p-3 text-[15px]">
      <a href="/produtos" class="block rounded-lg px-3 py-3 font-medium hover:bg-slate-50">Todos os produtos</a>
      <?php foreach ($categoriesNav as $c): ?>
        <a href="/categoria/<?= e($c['slug']) ?>" class="block rounded-lg px-3 py-3 font-medium hover:bg-slate-50"><?= e($c['name']) ?></a>
        <?php foreach ($c['children'] as $ch): ?><a href="/categoria/<?= e($ch['slug']) ?>" class="block rounded-lg py-2 pl-7 pr-3 text-ink-soft hover:bg-slate-50"><?= e($ch['name']) ?></a><?php endforeach; ?>
      <?php endforeach; ?>
      <a href="/ofertas" class="block rounded-lg px-3 py-3 font-semibold text-rose-600 hover:bg-rose-50">Ofertas</a>
      <hr class="my-3">
      <a href="/meus-pedidos" class="block rounded-lg px-3 py-3 hover:bg-slate-50">Meus pedidos</a>
      <a href="/contato" class="block rounded-lg px-3 py-3 hover:bg-slate-50">Atendimento</a>
    </nav>
  </div>
</div>

<!-- Carrinho lateral -->
<div class="fixed inset-0 z-50 hidden" data-panel="cart" role="dialog" aria-modal="true" aria-labelledby="cart-title">
  <div class="absolute inset-0 bg-ink/50 animate-fade-in" data-close></div>
  <aside class="absolute inset-y-0 right-0 flex w-full max-w-md flex-col bg-white shadow-lift animate-slide-in">
    <div class="flex items-center justify-between border-b px-5 py-4">
      <h2 id="cart-title" class="text-lg font-bold">Seu carrinho</h2>
      <button type="button" class="btn-ghost rounded-lg p-2" data-close aria-label="Fechar carrinho"><?= icon('x') ?></button>
    </div>
    <div class="hidden border-b bg-emerald-50/60 px-5 py-3 text-sm" data-cart-free></div>
    <div class="flex-1 overflow-y-auto px-5 py-4" data-cart-lines><div class="skeleton h-20"></div></div>
    <div class="space-y-3 border-t bg-slate-50 px-5 py-4 safe-bottom" data-cart-footer>
      <div class="flex justify-between text-sm"><span class="text-ink-soft">Subtotal</span><strong data-cart-subtotal>R$ 0,00</strong></div>
      <p class="hidden text-sm text-emerald-700" data-cart-pix></p>
      <a href="/checkout" class="btn btn-buy btn-lg w-full">Finalizar compra</a>
      <a href="/carrinho" class="btn btn-outline w-full">Ver carrinho completo</a>
    </div>
  </aside>
</div>

<div class="pointer-events-none fixed inset-x-0 bottom-4 z-[60] flex flex-col items-center gap-2 px-4" data-toasts aria-live="polite"></div>

<?php if ($consent === ''): ?>
<div class="fixed inset-x-3 bottom-3 z-[55] mx-auto max-w-3xl rounded-2xl border border-slate-200 bg-white p-4 shadow-lift sm:inset-x-6 sm:p-5" data-cookie-banner role="region" aria-label="Aviso de cookies">
  <p class="text-sm leading-6 text-ink-soft">Usamos cookies essenciais para o carrinho funcionar e, com sua permissão, cookies de medição e marketing para melhorar sua experiência. Veja a <a href="/pagina/politica-de-privacidade" class="link">política de privacidade</a>.</p>
  <div class="mt-3 flex flex-wrap gap-2">
    <button type="button" class="btn btn-primary btn-sm" data-consent="all">Aceitar todos</button>
    <button type="button" class="btn btn-outline btn-sm" data-consent="essential">Somente essenciais</button>
  </div>
</div>
<?php endif; ?>

<script nonce="<?= e(nonce()) ?>">window.LOJA = <?= json_script($config) ?>;</script>
<script src="<?= e(asset('js/app.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?= $this->section('scripts') ?>
</body>
</html>
