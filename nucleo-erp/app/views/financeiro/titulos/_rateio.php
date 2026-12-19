<?php
/**
 * Rateio por centro de custo, em % ou em valor; a soma é conferida ao vivo (o servidor confere de novo).
 * @var array<string,mixed> $v @var array<string,mixed> $opcoes
 */
$linhas = array_values(array_filter((array) old('rateio', $v['rateio'] ?? []), 'is_array'));
if (!$linhas) {
    $linhas = [['centro_custo_id' => '', 'percentual' => '', 'valor' => '']];
}
$modo = (string) old('rateio_modo', 'pct') === 'valor' ? 'valor' : 'pct';
?>
<section class="card" data-fin-rateio data-modo="<?= $modo ?>">
  <div class="card-header flex flex-wrap items-center justify-between gap-2">
    <div>
      <h2 class="card-title">Rateio por centro de custo</h2>
      <p class="card-subtitle">Vazio = 100% no seu centro padrão. Ex.: usinagem CNC 70% e eletroerosão 30%.</p>
    </div>
    <div class="segmented" role="radiogroup" aria-label="Rateio em">
      <label><input type="radio" name="rateio_modo" value="pct" <?= $modo === 'pct' ? 'checked' : '' ?> data-fin-rateio-modo><span>%</span></label>
      <label><input type="radio" name="rateio_modo" value="valor" <?= $modo === 'valor' ? 'checked' : '' ?> data-fin-rateio-modo><span>R$</span></label>
    </div>
  </div>
  <div class="card-body">
    <?= error_for('rateio') ?>
    <div class="space-y-2" data-fin-rateio-linhas>
      <?php foreach ($linhas as $i => $l): ?>
        <div class="flex items-center gap-2" data-fin-rateio-linha>
          <select class="select flex-1" name="rateio[<?= $i ?>][centro_custo_id]" aria-label="Centro de custo"><?= options($opcoes['centros'], (string) ($l['centro_custo_id'] ?? ''), 'Centro de custo') ?></select>
          <div class="input-group w-36" data-fin-so="pct"><input class="input input-num text-right" name="rateio[<?= $i ?>][percentual]" inputmode="decimal" value="<?= e((string) ($l['percentual'] ?? '')) ?>" aria-label="Percentual" data-fin-rateio-pct><span class="input-addon">%</span></div>
          <div class="input-group w-40" data-fin-so="valor"><span class="input-addon">R$</span><input class="input input-num text-right" name="rateio[<?= $i ?>][valor]" inputmode="decimal" data-mask="money" value="<?= e((string) ($l['valor'] ?? '')) ?>" aria-label="Valor" data-fin-rateio-valor></div>
          <button type="button" class="btn-icon btn-sm" data-fin-rateio-remover aria-label="Remover centro"><?= icon('trash', 'h-4 w-4') ?></button>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
      <div class="flex gap-2">
        <button type="button" class="btn-secondary btn-sm" data-fin-rateio-add><?= icon('plus', 'h-4 w-4') ?>Adicionar centro</button>
        <button type="button" class="btn-ghost btn-sm" data-fin-rateio-igual>Dividir igualmente</button>
      </div>
      <p class="text-sm" aria-live="polite" data-fin-rateio-status></p>
    </div>
  </div>
</section>
