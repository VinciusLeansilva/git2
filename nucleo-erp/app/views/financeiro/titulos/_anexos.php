<?php
/**
 * Documentos do título (nota, boleto, contrato).
 * @var list<array<string,mixed>> $anexos @var array<string,mixed> $t @var string $base
 */
$pode = can('financeiro.lancar');
?>
<section class="card" id="anexos">
  <div class="card-header"><h2 class="card-title">Documentos</h2></div>
  <div class="card-body space-y-3">
    <?php if (!$anexos): ?>
      <p class="text-sm text-ink-muted">Nenhum documento anexado. Guarde aqui a NF-e, o boleto ou o contrato.</p>
    <?php else: ?>
      <ul class="divide-y divide-line">
        <?php foreach ($anexos as $a): ?>
          <li class="flex items-center gap-2 py-2 text-sm">
            <?= icon(str_starts_with((string) $a['mime'], 'image/') ? 'image' : 'doc', 'h-4 w-4 shrink-0 text-ink-muted') ?>
            <a class="link min-w-0 flex-1 truncate" href="<?= e(url('/financeiro/anexos/' . (int) $a['id'])) ?>" target="_blank" rel="noopener"><?= e($a['nome_original']) ?></a>
            <span class="shrink-0 text-xs text-ink-muted"><?= e(number_format(max(1, (int) round((int) $a['tamanho'] / 1024)), 0, ',', '.')) ?> KB</span>
            <?php if ($pode): ?>
              <form method="post" action="<?= e(url('/financeiro/anexos/' . (int) $a['id'] . '/remover')) ?>" data-motivo="Remover anexo"><?= csrf_field() ?>
                <button class="btn-icon btn-xs" aria-label="Remover <?= e($a['nome_original']) ?>"><?= icon('trash', 'h-3.5 w-3.5') ?></button>
              </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($pode && (int) $t['sinal'] === 1): ?>
      <form method="post" action="<?= e(url($base . '/' . (int) $t['id'] . '/anexos')) ?>" enctype="multipart/form-data" class="space-y-2" data-once>
        <?= csrf_field() ?>
        <label class="label" for="anexo">Anexar documento</label>
        <input class="<?= field_class('anexo') ?> text-sm" type="file" id="anexo" name="anexo" accept="application/pdf,image/jpeg,image/png,image/webp" required>
        <?= error_for('anexo') ?>
        <button class="btn-secondary btn-sm"><?= icon('upload', 'h-4 w-4') ?>Enviar</button>
      </form>
    <?php endif; ?>
  </div>
</section>
