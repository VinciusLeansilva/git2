<?php
/** @var \Loja\Core\View $this */
$this->layout('layouts/store', [
    'isHome' => true,
    'canonical' => abs_url('/'),
    'jsonld' => $jsonld,
]);
?>
<?php if ($banners): ?>
<section class="relative" aria-label="Destaques" data-carousel>
  <div class="flex snap-x snap-mandatory overflow-x-auto scrollbar-none" data-carousel-track>
    <?php foreach ($banners as $i => $b): ?>
    <div class="relative w-full shrink-0 snap-start">
      <div class="relative h-[420px] overflow-hidden bg-primary sm:h-[480px]">
        <?php if ($b['image']): ?>
          <img src="<?= e(img_url($b['image'], 1600)) ?>" srcset="<?= e(img_srcset($b['image'])) ?>" sizes="100vw" alt="" class="absolute inset-0 h-full w-full object-cover" <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>>
          <div class="absolute inset-0 bg-gradient-to-r from-ink/80 via-ink/40 to-transparent"></div>
        <?php endif; ?>
        <div class="container-site relative flex h-full flex-col justify-center text-white">
          <h2 class="max-w-xl font-display text-3xl font-extrabold leading-tight text-white text-balance sm:text-5xl"><?= e($b['title']) ?></h2>
          <?php if ($b['subtitle']): ?><p class="mt-4 max-w-lg text-base text-white/90 sm:text-lg"><?= e($b['subtitle']) ?></p><?php endif; ?>
          <?php if ($b['cta_text'] && $b['cta_url']): ?><div class="mt-8"><a href="<?= e($b['cta_url']) ?>" class="btn btn-buy btn-lg"><?= e($b['cta_text']) ?></a></div><?php endif; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php if (count($banners) > 1): ?>
  <div class="absolute bottom-4 left-1/2 flex -translate-x-1/2 gap-2" data-carousel-dots>
    <?php foreach ($banners as $i => $b): ?><button type="button" class="h-2.5 w-2.5 rounded-full bg-white/60 transition aria-[current=true]:w-6 aria-[current=true]:bg-white" aria-label="Destaque <?= $i + 1 ?>" data-index="<?= $i ?>"></button><?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<?php else: ?>
<section class="relative overflow-hidden bg-primary">
  <div class="absolute -right-24 -top-24 h-96 w-96 rounded-full bg-white/5"></div>
  <div class="absolute -bottom-32 left-1/3 h-80 w-80 rounded-full bg-accent/20 blur-3xl"></div>
  <div class="container-site relative grid items-center gap-10 py-14 sm:py-20 lg:grid-cols-2">
    <div class="text-white">
      <p class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-xs font-semibold uppercase tracking-wider text-white/90"><?= icon('sparkles', 'h-4 w-4') ?> <?= e(store_name()) ?></p>
      <h1 class="mt-5 max-w-xl font-display text-4xl font-extrabold leading-[1.1] text-white text-balance sm:text-5xl"><?= e(setting('store_tagline') ?: 'Tudo o que você precisa, com entrega para todo o Brasil') ?></h1>
      <p class="mt-5 max-w-lg text-base leading-7 text-white/80 sm:text-lg"><?php $pm = \Loja\Domain\Payments::available(); $hasCard = isset($pm['card_mp']); ?>Compre com segurança, pague <?= $hasCard ? 'no Pix ou no cartão' : 'com Pix' ?> e acompanhe seu pedido em tempo real.</p>
      <div class="mt-8 flex flex-wrap gap-3">
        <a href="/produtos" class="btn btn-buy btn-lg">Ver produtos <?= icon('chevron-right', 'h-5 w-5') ?></a>
        <?php if ($hasSale): ?><a href="/ofertas" class="btn btn-lg border border-white/30 text-white hover:bg-white/10">Ver ofertas</a><?php endif; ?>
      </div>
    </div>
    <?php if ($heroProducts): ?>
    <div class="hidden grid-cols-2 gap-4 lg:grid">
      <?php foreach (array_slice($heroProducts, 0, 4) as $i => $hp): ?>
        <a href="/produto/<?= e($hp['slug']) ?>" class="group overflow-hidden rounded-2xl bg-white/10 ring-1 ring-white/15 <?= $i % 2 ? 'translate-y-8' : '' ?>">
          <?php if ($hp['image']): ?><img src="<?= e(img_url($hp['image'], 400)) ?>" alt="<?= e($hp['name']) ?>" class="aspect-square w-full object-cover transition duration-500 group-hover:scale-105" <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>><?php endif; ?>
          <div class="p-3 text-sm text-white"><p class="truncate font-medium"><?= e($hp['name']) ?></p><p class="font-bold"><?= e(money((int) $hp['price_min_cents'])) ?></p></div>
        </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($categories): ?>
<section class="container-site mt-10 sm:mt-14" aria-labelledby="cats-title">
  <h2 id="cats-title" class="mb-5 text-2xl font-extrabold sm:text-3xl">Compre por categoria</h2>
  <?php $colsClass = [3 => 'lg:grid-cols-3', 4 => 'lg:grid-cols-4', 5 => 'lg:grid-cols-5', 6 => 'lg:grid-cols-6'][min(6, max(3, count($categories)))]; ?>
  <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 <?= $colsClass ?>">
    <?php foreach ($categories as $c): ?>
      <a href="/categoria/<?= e($c['slug']) ?>" class="group relative flex aspect-[4/3] items-end overflow-hidden rounded-2xl bg-gradient-to-br from-primary to-primary-light p-4 text-white shadow-card">
        <?php if (!empty($c['cover'])): ?><img src="<?= e(img_url($c['cover'], 400)) ?>" alt="" loading="lazy" class="absolute inset-0 h-full w-full object-cover opacity-60 transition duration-500 group-hover:scale-105 group-hover:opacity-50"><?php endif; ?>
        <span class="absolute inset-0 bg-gradient-to-t from-ink/70 to-transparent"></span>
        <span class="relative font-display text-base font-bold leading-tight sm:text-lg"><?= e($c['name']) ?> <span class="inline-block transition group-hover:translate-x-1">→</span></span>
      </a>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?= $this->partial('partials/section-products', ['title' => 'Destaques', 'subtitle' => 'Selecionados para você', 'products' => $featured, 'link' => '/produtos']) ?>
<?= $this->partial('partials/section-products', ['title' => 'Ofertas', 'subtitle' => 'Produtos com preço reduzido', 'products' => $onSale, 'link' => '/ofertas']) ?>
<?= $this->partial('partials/section-products', ['title' => 'Mais vendidos', 'subtitle' => 'Os favoritos de quem já comprou', 'products' => $bestSellers, 'link' => '/produtos?ordem=mais-vendidos']) ?>
<?= $this->partial('partials/section-products', ['title' => 'Novidades', 'products' => $newest, 'link' => '/produtos?ordem=novidades']) ?>

<?php if (!$featured && !$onSale && !$bestSellers && !$newest): ?>
<section class="container-site mt-14 text-center">
  <div class="card card-pad mx-auto max-w-xl">
    <p class="text-lg font-semibold">Novos produtos chegando em breve!</p>
    <p class="mt-2 text-ink-muted">Cadastre seu e-mail abaixo para ser avisado(a) primeiro.</p>
  </div>
</section>
<?php endif; ?>

<?php if ($testimonials): ?>
<section class="container-site mt-16" aria-labelledby="dep-title">
  <h2 id="dep-title" class="mb-5 text-2xl font-extrabold sm:text-3xl">Quem comprou, recomenda</h2>
  <div class="grid gap-4 md:grid-cols-3">
    <?php foreach ($testimonials as $t): ?>
      <figure class="card card-pad flex flex-col">
        <?= stars((float) $t['rating']) ?>
        <?php if ($t['title']): ?><p class="mt-3 font-semibold"><?= e($t['title']) ?></p><?php endif; ?>
        <blockquote class="mt-2 flex-1 text-sm leading-6 text-ink-soft">“<?= e(\Loja\Core\Str::limit((string) $t['body'], 220)) ?>”</blockquote>
        <figcaption class="mt-4 text-xs text-ink-muted"><strong class="text-ink"><?= e($t['customer_name']) ?></strong> · comprou <a class="link" href="/produto/<?= e($t['slug']) ?>"><?= e($t['product_name']) ?></a> <span class="badge badge-green ml-1">Compra verificada</span></figcaption>
      </figure>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<section class="container-site mt-16">
  <div class="relative overflow-hidden rounded-3xl bg-gradient-to-br from-primary to-primary-light px-6 py-10 text-white sm:px-12 sm:py-14">
    <div class="absolute -right-10 -top-10 h-56 w-56 rounded-full bg-white/10"></div>
    <div class="relative grid items-center gap-6 lg:grid-cols-2">
      <div>
        <h2 class="font-display text-2xl font-extrabold text-white sm:text-3xl">Receba novidades e ofertas</h2>
        <p class="mt-2 text-white/80"><?= $newsletterCoupon ? 'Inscreva-se e ganhe um cupom de boas-vindas na primeira compra.' : 'Lançamentos e promoções direto no seu e-mail. Sem spam.' ?></p>
      </div>
      <?= $this->partial('partials/newsletter-form', ['source' => 'home', 'dark' => true]) ?>
    </div>
  </div>
</section>
