<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$empresa = empresa_atual()['nome'] ?? app_name();
?>
<div class="no-print mb-4 flex flex-wrap items-center justify-between gap-2">
  <a class="btn-ghost" href="<?= e(url($voltar)) ?>"><?= icon('arrow-left', 'h-4 w-4') ?>Voltar</a>
  <p class="text-sm text-ink-muted"><?= e(plural(count($bens), 'etiqueta', 'etiquetas')) ?> de 90 × 40 mm. O QR code abre a ficha do bem no celular (após o login).</p>
  <button type="button" class="btn-primary" data-print><?= icon('printer', 'h-4 w-4') ?>Imprimir etiquetas</button>
</div>

<div class="print-sheet card grid grid-cols-1 gap-3 sm:grid-cols-2 print:grid-cols-2">
  <?php foreach ($bens as $x): ?>
    <section class="flex h-[40mm] items-center gap-3 overflow-hidden rounded border border-black p-2 break-inside-avoid" aria-label="Etiqueta <?= e($x['codigo']) ?>">
      <img src="<?= e($x['qr']) ?>" alt="QR code da ficha do bem <?= e($x['codigo']) ?>" class="h-[32mm] w-[32mm] shrink-0" width="121" height="121">
      <div class="min-w-0 leading-tight">
        <p class="text-[9px] uppercase tracking-wide">Patrimônio · <?= e($empresa) ?></p>
        <p class="font-mono text-[18px] font-bold" data-etiqueta-codigo><?= e($x['codigo']) ?></p>
        <p class="line-clamp-2 text-[11px] font-medium"><?= e($x['nome']) ?></p>
        <?php if ($x['numero_serie']): ?><p class="text-[9px]">S/N <?= e($x['numero_serie']) ?></p><?php endif; ?>
        <?php if ($x['localizacao']): ?><p class="text-[9px]"><?= e($x['localizacao']) ?></p><?php endif; ?>
      </div>
    </section>
  <?php endforeach; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/patrimonio.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
