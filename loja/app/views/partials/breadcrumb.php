<?php /** @var list<array{0:string,1:?string}> $items */ ?>
<nav aria-label="Você está em" class="text-xs text-ink-muted sm:text-sm">
  <ol class="flex flex-wrap items-center gap-1">
    <li><a href="/" class="hover:text-ink">Início</a></li>
    <?php foreach ($items as [$label, $href]): ?>
      <li aria-hidden="true"><?= icon('chevron-right', 'h-3.5 w-3.5') ?></li>
      <li><?php if ($href): ?><a href="<?= e($href) ?>" class="hover:text-ink"><?= e($label) ?></a><?php else: ?><span class="text-ink-soft" aria-current="page"><?= e($label) ?></span><?php endif; ?></li>
    <?php endforeach; ?>
  </ol>
</nav>
