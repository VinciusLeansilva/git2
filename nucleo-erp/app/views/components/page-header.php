<?php
/**
 * Cabeçalho de página.
 * @var string $title
 * @var string|null $desc
 * @var list<array{0:string,1?:string}>|null $crumbs
 * @var string|null $actions HTML já escapado
 */
?>
<div class="page-header">
  <div class="min-w-0">
    <?php if (!empty($crumbs)): ?>
      <nav class="breadcrumbs" aria-label="Trilha">
        <?php foreach ($crumbs as $i => $c): ?>
          <?php if ($i > 0): ?><span aria-hidden="true">/</span><?php endif; ?>
          <?php if (!empty($c[1])): ?><a href="<?= e(url($c[1])) ?>"><?= e($c[0]) ?></a><?php else: ?><span><?= e($c[0]) ?></span><?php endif; ?>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
    <h1 class="page-title"><?= e($title) ?></h1>
    <?php if (!empty($desc)): ?><p class="page-desc"><?= e($desc) ?></p><?php endif; ?>
  </div>
  <?php if (!empty($actions)): ?><div class="flex flex-wrap items-center gap-2"><?= $actions ?></div><?php endif; ?>
</div>
