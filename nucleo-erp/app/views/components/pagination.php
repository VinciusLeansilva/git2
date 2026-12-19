<?php
/** @var int $page @var int $pages @var int $total @var int $perPage */
if ($pages <= 1 && $total <= $perPage) {
    echo '<div class="border-t border-line px-4 py-3 text-xs text-ink-muted">' . e(plural($total, 'registro', 'registros')) . '</div>';
    return;
}
$from = ($page - 1) * $perPage + 1;
$to = min($total, $page * $perPage);
$window = array_unique(array_filter([1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages], static fn ($p) => $p >= 1 && $p <= $pages));
sort($window);
?>
<nav class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3" aria-label="Paginação">
  <p class="text-xs text-ink-muted">Mostrando <b class="text-ink"><?= number_format($from, 0, ',', '.') ?>–<?= number_format($to, 0, ',', '.') ?></b> de <b class="text-ink"><?= number_format($total, 0, ',', '.') ?></b></p>
  <div class="flex items-center gap-1">
    <a class="btn-secondary btn-xs <?= $page <= 1 ? 'pointer-events-none opacity-40' : '' ?>" href="<?= e(qs(['page' => max(1, $page - 1)])) ?>" aria-label="Página anterior"><?= icon('chevron-left', 'h-3.5 w-3.5') ?></a>
    <?php $prev = 0; foreach ($window as $p): ?>
      <?php if ($prev && $p > $prev + 1): ?><span class="px-1 text-xs text-ink-faint">…</span><?php endif; ?>
      <a class="btn-xs <?= $p === $page ? 'btn-primary' : 'btn-ghost' ?>" href="<?= e(qs(['page' => $p])) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
    <?php $prev = $p; endforeach; ?>
    <a class="btn-secondary btn-xs <?= $page >= $pages ? 'pointer-events-none opacity-40' : '' ?>" href="<?= e(qs(['page' => min($pages, $page + 1)])) ?>" aria-label="Próxima página"><?= icon('chevron-right', 'h-3.5 w-3.5') ?></a>
  </div>
</nav>
