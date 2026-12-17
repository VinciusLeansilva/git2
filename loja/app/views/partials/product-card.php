<?php
/** @var array $p */
$url = '/produto/' . $p['slug'];
$soldOut = !(int) $p['in_stock'];
?>
<article class="group relative flex flex-col overflow-hidden rounded-2xl border border-slate-200/80 bg-white transition duration-200 hover:-translate-y-0.5 hover:shadow-lift">
  <a href="<?= e($url) ?>" class="relative block aspect-square overflow-hidden bg-slate-100" tabindex="-1" aria-hidden="true">
    <?php if ($p['image']): ?>
      <img src="<?= e(img_url($p['image'], 800)) ?>" srcset="<?= e(img_srcset($p['image'])) ?>" sizes="(min-width:1280px) 300px, (min-width:768px) 33vw, 50vw" alt="" loading="lazy" decoding="async" class="h-full w-full object-cover transition duration-500 group-hover:scale-[1.04] <?= $soldOut ? 'opacity-60 grayscale' : '' ?>">
      <?php if (!empty($p['image2'])): ?>
        <img src="<?= e(img_url($p['image2'], 800)) ?>" alt="" loading="lazy" decoding="async" class="absolute inset-0 h-full w-full object-cover opacity-0 transition duration-500 group-hover:opacity-100">
      <?php endif; ?>
    <?php else: ?>
      <div class="grid h-full w-full place-items-center text-slate-300"><?= icon('image', 'h-12 w-12') ?></div>
    <?php endif; ?>
    <div class="absolute left-2 top-2 flex flex-col items-start gap-1">
      <?php if ((int) ($p['is_demo'] ?? 0)): ?><span class="badge bg-amber-400 text-amber-950">DEMO</span><?php endif; ?>
      <?php if ($soldOut): ?><span class="badge bg-ink text-white">Esgotado</span>
      <?php elseif ($p['on_sale']): ?><span class="badge badge-sale">-<?= (int) $p['discount_percent'] ?>%</span><?php endif; ?>
      <?php if ($p['best_seller'] && !$soldOut): ?><span class="badge bg-amber-100 text-amber-900">Mais vendido</span>
      <?php elseif ($p['is_new'] && !$soldOut): ?><span class="badge badge-new">Novo</span><?php endif; ?>
      <?php if ($p['type'] === 'digital'): ?><span class="badge bg-violet-100 text-violet-800">Digital</span><?php endif; ?>
    </div>
  </a>
  <div class="flex flex-1 flex-col p-3 sm:p-4">
    <?php if ((int) $p['rating_count'] > 0): ?>
      <div class="mb-1 flex items-center gap-1 text-xs text-ink-muted"><?= stars((float) $p['rating_avg'], 'h-3.5 w-3.5') ?><span>(<?= (int) $p['rating_count'] ?>)</span></div>
    <?php endif; ?>
    <h3 class="line-clamp-2 min-h-[2.5rem] text-sm font-medium leading-5 text-ink"><a href="<?= e($url) ?>" class="after:absolute after:inset-0 after:content-[''] focus:outline-none"><?= e($p['name']) ?></a></h3>
    <div class="mt-2">
      <?= $this->partial('partials/price', ['min' => (int) $p['price_min_cents'], 'max' => (int) $p['price_max_cents'], 'compare' => $p['compare_at_cents'] !== null ? (int) $p['compare_at_cents'] : null]) ?>
    </div>
    <?php if ($p['low_stock']): ?><p class="mt-1 text-xs font-medium text-amber-700">Últimas <?= (int) $p['stock_total'] ?> unidades</p><?php endif; ?>
    <div class="relative z-10 mt-auto pt-3">
      <?php if (!$soldOut && !(int) $p['has_variants'] && $p['default_variant_id']): ?>
        <form action="/carrinho/adicionar" method="post" data-ajax-cart data-product-name="<?= e($p['name']) ?>" data-product-id="<?= (int) $p['id'] ?>" data-price="<?= (int) $p['price_min_cents'] ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="variant_id" value="<?= (int) $p['default_variant_id'] ?>">
          <input type="hidden" name="quantity" value="1">
          <button type="submit" class="btn btn-buy btn-sm w-full sm:text-sm"><?= icon('bag', 'h-4 w-4') ?> Comprar</button>
        </form>
      <?php else: ?>
        <a href="<?= e($url) ?>" class="btn btn-outline btn-sm w-full sm:text-sm"><?= $soldOut ? 'Ver produto' : 'Ver opções' ?></a>
      <?php endif; ?>
    </div>
  </div>
</article>
