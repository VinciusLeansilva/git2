<?php /** @var string $title @var list<array> $products @var ?string $link */ ?>
<?php if ($products): ?>
<section class="container-site mt-12 sm:mt-16">
  <div class="mb-5 flex items-end justify-between gap-4">
    <div>
      <h2 class="text-2xl font-extrabold sm:text-3xl"><?= e($title) ?></h2>
      <?php if (!empty($subtitle)): ?><p class="mt-1 text-sm text-ink-muted sm:text-base"><?= e($subtitle) ?></p><?php endif; ?>
    </div>
    <?php if (!empty($link)): ?><a href="<?= e($link) ?>" class="link hidden shrink-0 items-center gap-1 text-sm sm:inline-flex">Ver todos <?= icon('chevron-right', 'h-4 w-4') ?></a><?php endif; ?>
  </div>
  <?= $this->partial('partials/product-grid', ['products' => $products]) ?>
</section>
<?php endif; ?>
