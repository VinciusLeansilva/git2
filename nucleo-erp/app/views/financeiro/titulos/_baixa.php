<?php
/**
 * Diálogo de baixa (recebimento/pagamento) de um título, parcial ou total. A ação é preenchida pelo botão
 * [data-fin-baixar] e o diálogo reabre sozinho com os erros quando o servidor recusa.
 * @var bool $receber @var array<string,mixed> $opcoes
 */
$reabrir = old('_dialogo') === 'baixa' ? [
    'url' => (string) old('_url'), 'rotulo' => (string) old('_rotulo'), 'parceiro' => (string) old('_parceiro'), 'saldo' => (int) old('_saldo', 0),
] : null;
$val = static fn (string $k, string $padrao = ''): string => $reabrir ? (string) old($k, $padrao) : $padrao;
?>
<dialog id="dlg-baixa" class="modal modal-lg" aria-labelledby="dlg-baixa-titulo" data-fin-dialogo-baixa data-receber="<?= $receber ? 1 : 0 ?>" data-taxa-url="<?= e(url('/api/financeiro/taxa')) ?>" <?= $reabrir ? 'data-fin-reabrir="' . json_attr($reabrir) . '"' : '' ?>>
  <form method="post" action="<?= e($reabrir ? url($reabrir['url']) : '#') ?>" data-fin-form-baixa data-once>
    <?= csrf_field() ?>
    <input type="hidden" name="_dialogo" value="baixa">
    <input type="hidden" name="_url" value="<?= e($reabrir['url'] ?? '') ?>" data-fin-b="url">
    <input type="hidden" name="_rotulo" value="<?= e($reabrir['rotulo'] ?? '') ?>" data-fin-b="rotulo">
    <input type="hidden" name="_parceiro" value="<?= e($reabrir['parceiro'] ?? '') ?>" data-fin-b="parceiro">
    <input type="hidden" name="_saldo" value="<?= (int) ($reabrir['saldo'] ?? 0) ?>" data-fin-b="saldo">
    <div class="modal-header">
      <div class="min-w-0">
        <h2 class="modal-title" id="dlg-baixa-titulo"><?= $receber ? 'Registrar recebimento' : 'Registrar pagamento' ?></h2>
        <p class="mt-1 truncate text-sm text-ink-muted"><span data-fin-txt="parceiro"><?= e($reabrir['parceiro'] ?? '') ?></span> · <span data-fin-txt="rotulo"><?= e($reabrir['rotulo'] ?? '') ?></span></p>
        <p class="mt-1 text-sm">Saldo em aberto: <strong class="tnum" data-fin-txt="saldo"><?= $reabrir ? e(money($reabrir['saldo'])) : '' ?></strong></p>
      </div>
      <button type="button" class="btn-icon btn-sm" data-dialog-close aria-label="Fechar"><?= icon('x', 'h-4 w-4') ?></button>
    </div>
    <div class="modal-body">
      <?= error_for('status') ?><?= error_for('baixa') ?>
      <div class="form-grid sm:grid-cols-2">
        <div>
          <label class="label" for="b_data">Data do <?= $receber ? 'recebimento' : 'pagamento' ?> <span class="req">*</span></label>
          <input class="<?= field_class('data_pagamento') ?>" type="date" id="b_data" name="data_pagamento" value="<?= e($val('data_pagamento', date('Y-m-d'))) ?>" max="<?= date('Y-m-d') ?>" required<?= field_aria('data_pagamento') ?>>
          <?= error_for('data_pagamento') ?>
        </div>
        <div>
          <label class="label" for="b_conta">Conta <span class="req">*</span></label>
          <select class="<?= field_class('conta_financeira_id', 'select') ?>" id="b_conta" name="conta_financeira_id" required data-fin-b="conta"<?= field_aria('conta_financeira_id') ?>>
            <option value="">Escolha o banco ou caixa</option>
            <?php foreach ($opcoes['contas'] as $c): ?>
              <option value="<?= (int) $c['id'] ?>" <?= $val('conta_financeira_id') === (string) $c['id'] ? 'selected' : '' ?>><?= e($c['nome']) ?> — saldo <?= e(money($c['saldo'])) ?></option>
            <?php endforeach; ?>
          </select>
          <?= error_for('conta_financeira_id') ?>
        </div>
        <div>
          <label class="label" for="b_forma">Forma</label>
          <select class="<?= field_class('forma_pagamento_id', 'select') ?>" id="b_forma" name="forma_pagamento_id" data-fin-b="forma">
            <option value="">Não informada</option>
            <?php foreach ($opcoes['formas'] as $fp): ?>
              <option value="<?= (int) $fp['id'] ?>" data-tipo="<?= e($fp['tipo']) ?>" data-conta="<?= (int) $fp['conta_financeira_id'] ?>" <?= $val('forma_pagamento_id') === (string) $fp['id'] ? 'selected' : '' ?>><?= e($fp['nome']) ?></option>
            <?php endforeach; ?>
          </select>
          <?= error_for('forma_pagamento_id') ?>
        </div>
        <div>
          <label class="label" for="b_valor">Valor baixado <span class="req">*</span></label>
          <div class="input-group"><span class="input-addon">R$</span>
            <input class="<?= field_class('valor') ?> input-num" id="b_valor" name="valor" inputmode="decimal" data-mask="money" value="<?= e($val('valor')) ?>" data-fin-b="valor" required<?= field_aria('valor') ?>>
          </div>
          <p class="help">Menor que o saldo = baixa parcial; o restante continua em aberto.</p>
          <?= error_for('valor') ?>
        </div>
      </div>
      <fieldset class="mt-4 rounded-md border border-line p-3">
        <legend class="px-1 text-sm font-medium text-ink-soft">Acréscimos e descontos</legend>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <?php foreach (['juros' => 'Juros', 'multa' => 'Multa', 'desconto' => 'Desconto', 'taxa' => $receber ? 'Taxa (cartão/banco)' : 'Tarifa bancária'] as $campo => $rotulo): ?>
            <div>
              <label class="label" for="b_<?= $campo ?>"><?= e($rotulo) ?></label>
              <input class="<?= field_class($campo) ?> input-num" id="b_<?= $campo ?>" name="<?= $campo ?>" inputmode="decimal" data-mask="money" value="<?= e($val($campo)) ?>" data-fin-b="<?= $campo ?>" placeholder="0,00"<?= field_aria($campo) ?>>
              <?= error_for($campo) ?>
            </div>
          <?php endforeach; ?>
        </div>
        <p class="help mt-2" data-fin-taxa-dica hidden>Taxa sugerida pela forma de pagamento: <strong data-fin-taxa-valor></strong> <button type="button" class="link" data-fin-taxa-usar>usar</button></p>
      </fieldset>
      <div class="mt-4">
        <label class="label" for="b_obs">Observação</label>
        <input class="input" id="b_obs" name="observacao" maxlength="255" value="<?= e($val('observacao')) ?>" placeholder="Ex.: comprovante PIX, nº do boleto">
      </div>
      <div class="panel-muted mt-4 flex items-center justify-between rounded-md p-3 text-sm">
        <span><?= $receber ? 'Entra na conta' : 'Sai da conta' ?></span>
        <strong class="text-base tnum" data-fin-movimento>R$ 0,00</strong>
      </div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn-ghost" data-dialog-close>Cancelar</button>
      <button class="btn-primary"><?= icon('check', 'h-4 w-4') ?><?= $receber ? 'Confirmar recebimento' : 'Confirmar pagamento' ?></button>
    </div>
  </form>
</dialog>
