<?php
/** @var int $page @var int $pages @var callable $urlFor */
if ($pages <= 1) { return; }
$start = max(1, $page - 2);
$end = min($pages, $page + 2);
?>
<nav class="mt-10 flex items-center justify-center gap-1" aria-label="Paginação">
  <?php if ($page > 1): ?><a class="btn btn-outline btn-sm" href="<?= e($urlFor($page - 1)) ?>" rel="prev"><?= icon('chevron-left', 'h-4 w-4') ?><span class="sr-only">Anterior</span></a><?php endif; ?>
  <?php for ($i = $start; $i <= $end; $i++): ?>
    <a class="btn btn-sm <?= $i === $page ? 'btn-primary' : 'btn-outline' ?>" href="<?= e($urlFor($i)) ?>" <?= $i === $page ? 'aria-current="page"' : '' ?>><?= $i ?></a>
  <?php endfor; ?>
  <?php if ($page < $pages): ?><a class="btn btn-outline btn-sm" href="<?= e($urlFor($page + 1)) ?>" rel="next"><span class="sr-only">Próxima</span><?= icon('chevron-right', 'h-4 w-4') ?></a><?php endif; ?>
</nav>
