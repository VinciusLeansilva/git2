<?php
/**
 * Pendências (bloqueiam a emissão) e avisos (só informam) da prévia.
 * @var array<string,mixed> $p prévia (Erp\Domain\Fiscal\Previa::montar)
 */
?>
<?php if ($p['pendencias']): ?>
  <div class="alert alert-error mb-4" role="alert" id="pendencias">
    <?= icon('alert', 'h-5 w-5 shrink-0') ?>
    <div class="min-w-0">
      <p class="font-medium">Antes de emitir, resolva <?= e(plural(count($p['pendencias']), 'pendência', 'pendências')) ?>:</p>
      <ul class="mt-1 space-y-1 text-sm">
        <?php foreach ($p['pendencias'] as $pd): ?>
          <li class="flex flex-wrap items-baseline gap-x-2">
            <span><?= e($pd['texto']) ?></span>
            <?php if (!empty($pd['link'])): ?><a class="link whitespace-nowrap font-medium" href="<?= e(url($pd['link'])) ?>"><?= e($pd['acao'] ?: 'Corrigir') ?> &rarr;</a><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
<?php endif; ?>
<?php $avisos = array_merge($p['avisos'], array_map(static fn ($t) => ['texto' => $t], $p['pagamentos']['avisos'] ?? [])); ?>
<?php if ($avisos): ?>
  <div class="alert alert-info mb-4" role="status">
    <?= icon('info', 'h-5 w-5 shrink-0') ?>
    <ul class="space-y-1 text-sm">
      <?php foreach ($avisos as $a): ?>
        <li><?= e($a['texto']) ?><?php if (!empty($a['link'])): ?> <a class="link font-medium" href="<?= e(url($a['link'])) ?>">Abrir &rarr;</a><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>
