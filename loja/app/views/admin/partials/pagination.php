<?php
/** @var array{total:int,page:int,pages:int,query:array<string,mixed>,path:string} $p */
if ($p['pages'] <= 1) {
    return;
}
$link = static fn (int $n): string => url($p['path'], array_merge($p['query'], ['pagina' => $n > 1 ? $n : null]));
?>
<nav class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 px-5 py-3 text-sm" aria-label="Paginação">
  <p class="text-ink-muted">Página <?= (int) $p['page'] ?> de <?= (int) $p['pages'] ?> · <?= number_format($p['total'], 0, ',', '.') ?> registros</p>
  <div class="flex gap-2">
    <?php if ($p['page'] > 1): ?><a class="btn btn-outline btn-sm" href="<?= e($link($p['page'] - 1)) ?>" rel="prev"><?= icon('chevron-left', 'h-4 w-4') ?>Anterior</a><?php endif; ?>
    <?php if ($p['page'] < $p['pages']): ?><a class="btn btn-outline btn-sm" href="<?= e($link($p['page'] + 1)) ?>" rel="next">Próxima<?= icon('chevron-right', 'h-4 w-4') ?></a><?php endif; ?>
  </div>
</nav>
