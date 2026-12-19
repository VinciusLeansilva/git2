<?php
/**
 * Parcelamento: N parcelas com vencimento, valor e marco editáveis (centavos fecham no total).
 * @var bool $receber @var array<string,string> $intervalos @var int $maxParcelas
 */
$linhas = array_values(array_filter((array) old('parcelas', []), 'is_array'));
$qtd = (string) old('parcelas_qtd', '1');
?>
<section class="card" data-fin-parcelas>
  <div class="card-header flex flex-wrap items-center justify-between gap-2">
    <div>
      <h2 class="card-title">Parcelamento</h2>
      <p class="card-subtitle"><?= $receber ? 'Ferramentaria recebe por marco: sinal no pedido, aprovação do try-out e entrega.' : 'Divida a nota ou o contrato em parcelas com vencimentos próprios.' ?></p>
    </div>
    <?php if ($receber): ?>
      <button type="button" class="btn-secondary btn-sm" data-fin-marcos="<?= json_attr([['Pedido (sinal)', 30], ['Aprovação do try-out', 40], ['Entrega do molde', 30]]) ?>"><?= icon('flag', 'h-4 w-4') ?>Marcos 30/40/30</button>
    <?php endif; ?>
  </div>
  <div class="card-body">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-28">
        <label class="label" for="parcelas_qtd">Parcelas</label>
        <input class="<?= field_class('parcelas_qtd') ?> input-num" type="number" id="parcelas_qtd" name="parcelas_qtd" min="1" max="<?= $maxParcelas ?>" value="<?= e($qtd) ?>" data-fin-qtd>
      </div>
      <div>
        <label class="label" for="intervalo">Intervalo</label>
        <select class="select" id="intervalo" name="intervalo" data-fin-intervalo><?= options($intervalos, (string) old('intervalo', 'mensal')) ?></select>
      </div>
      <button type="button" class="btn-ghost btn-sm" data-fin-regerar><?= icon('refresh', 'h-4 w-4') ?>Recalcular parcelas</button>
    </div>
    <?= error_for('parcelas_qtd') ?><?= error_for('parcelas') ?>
    <div class="table-wrap mt-3" data-fin-parcelas-tabela <?= (int) $qtd > 1 ? '' : 'hidden' ?>>
      <table class="table table-compact">
        <thead><tr><th class="w-16">Nº</th><th>Vencimento</th><th class="text-right">Valor</th><th><?= $receber ? 'Marco / complemento da descrição' : 'Complemento da descrição' ?></th></tr></thead>
        <tbody data-fin-parcelas-linhas>
          <?php foreach ($linhas as $i => $l): ?>
            <tr>
              <td class="tnum text-ink-muted"><?= $i + 1 ?>/<?= count($linhas) ?></td>
              <td><input class="input" type="date" name="parcelas[<?= $i ?>][vencimento]" value="<?= e((string) ($l['vencimento'] ?? '')) ?>" required aria-label="Vencimento da parcela <?= $i + 1 ?>"></td>
              <td><input class="input input-num text-right" name="parcelas[<?= $i ?>][valor]" inputmode="decimal" data-mask="money" value="<?= e((string) ($l['valor'] ?? '')) ?>" data-fin-parcela-valor required aria-label="Valor da parcela <?= $i + 1 ?>"></td>
              <td><input class="input" name="parcelas[<?= $i ?>][descricao]" maxlength="80" value="<?= e((string) ($l['descricao'] ?? '')) ?>" aria-label="Marco da parcela <?= $i + 1 ?>"></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="2" class="text-sm text-ink-soft">Soma das parcelas</td><td class="text-right tnum font-medium" data-fin-parcelas-soma>—</td><td class="text-sm" data-fin-parcelas-dif></td></tr></tfoot>
      </table>
    </div>
  </div>
</section>
