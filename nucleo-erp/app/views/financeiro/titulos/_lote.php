<?php
/**
 * Diálogo da baixa em lote: os títulos marcados (form="form-lote") são baixados pelo saldo, com a mesma data e conta.
 * @var bool $receber @var array<string,mixed> $opcoes
 */
$reabrir = old('_dialogo') === 'lote';
$val = static fn (string $k, string $padrao = ''): string => $reabrir ? (string) old($k, $padrao) : $padrao;
?>
<dialog id="dlg-lote" class="modal" aria-labelledby="dlg-lote-titulo" <?= $reabrir ? 'data-fin-reabrir="1"' : '' ?> data-fin-dialogo-lote>
  <div class="modal-header">
    <div>
      <h2 class="modal-title" id="dlg-lote-titulo"><?= $receber ? 'Receber títulos selecionados' : 'Pagar títulos selecionados' ?></h2>
      <p class="mt-1 text-sm text-ink-muted"><strong data-fin-lote-qtd>0</strong> título(s), saldo total <strong class="tnum" data-fin-lote-total>R$ 0,00</strong>. Cada um é baixado pelo saldo, sem juros nem desconto.</p>
    </div>
    <button type="button" class="btn-icon btn-sm" data-dialog-close aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
  </div>
  <div class="modal-body">
    <input type="hidden" name="_dialogo" value="lote" form="form-lote">
    <?= error_for('ids') ?>
    <div class="form-grid sm:grid-cols-2">
      <div>
        <label class="label" for="l_data">Data <span class="req">*</span></label>
        <input class="<?= field_class('data_pagamento') ?>" type="date" id="l_data" name="data_pagamento" form="form-lote" value="<?= e($val('data_pagamento', date('Y-m-d'))) ?>" max="<?= date('Y-m-d') ?>" required>
        <?= $reabrir ? error_for('data_pagamento') : '' ?>
      </div>
      <div>
        <label class="label" for="l_conta">Conta <span class="req">*</span></label>
        <select class="<?= field_class('conta_financeira_id', 'select') ?>" id="l_conta" name="conta_financeira_id" form="form-lote" required>
          <option value="">Escolha o banco ou caixa</option>
          <?php foreach ($opcoes['contas'] as $c): ?>
            <option value="<?= (int) $c['id'] ?>" <?= $val('conta_financeira_id') === (string) $c['id'] ? 'selected' : '' ?>><?= e($c['nome']) ?></option>
          <?php endforeach; ?>
        </select>
        <?= $reabrir ? error_for('conta_financeira_id') : '' ?>
      </div>
      <div>
        <label class="label" for="l_forma">Forma</label>
        <select class="select" id="l_forma" name="forma_pagamento_id" form="form-lote"><?= options(array_column($opcoes['formas'], 'nome', 'id'), $val('forma_pagamento_id') ?: null, 'Não informada') ?></select>
      </div>
      <div>
        <label class="label" for="l_obs">Observação</label>
        <input class="input" id="l_obs" name="observacao" form="form-lote" maxlength="255" value="<?= e($val('observacao')) ?>" placeholder="Baixa em lote">
      </div>
    </div>
  </div>
  <div class="modal-footer">
    <button type="button" class="btn-ghost" data-dialog-close>Cancelar</button>
    <button class="btn-primary" form="form-lote" data-fin-lote-enviar><?= icon('check', 'h-4 w-4') ?>Confirmar baixa</button>
  </div>
</dialog>
