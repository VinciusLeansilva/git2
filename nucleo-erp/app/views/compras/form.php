<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$novo = empty($c['id']);
$id = (int) ($c['id'] ?? 0);
$action = $novo ? url('/compras') : url('/compras/' . $id);
$voltar = $novo ? url('/compras') : url('/compras/' . $id);
$destino = (string) old('destino', !empty($c['plano_conta_id']) ? 'consumo' : 'estoque');
$rascunho = ($c['status'] ?? 'RASCUNHO') === 'RASCUNHO';
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Novo pedido de compra' : 'Editar pedido #' . $c['numero'],
    'desc' => $novo ? 'Itens com quantidade em até 3 casas (aço por kg), custo com 4 casas e frete rateado no custo de entrada do estoque.' : 'Alterações ficam na trilha de auditoria do pedido.',
    'crumbs' => $novo ? [['Compras', '/compras'], ['Novo pedido']] : [['Compras', '/compras'], ['#' . $c['numero'], '/compras/' . $id], ['Editar']],
]) ?>

<?php if (!empty($c['copia_de'])): ?>
  <div class="alert alert-info mb-6" role="status"><?= icon('copy') ?><div>Pedido copiado do <b>#<?= (int) $c['copia_de'] ?></b>. Confira quantidades, custos e a previsão de entrega antes de salvar.</div></div>
<?php elseif ($novo && $linhas && !\Erp\Core\Session::hasOld()): ?>
  <div class="alert alert-info mb-6" role="status"><?= icon('sparkles') ?><div>Quantidades sugeridas para repor até o estoque máximo (ou o dobro do mínimo, considerando o consumo da produção e das vendas nos últimos 90 dias). Custos: último preço pago.</div></div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_320px]" data-once data-dirty-warn novalidate
      data-pedido-compra data-ver-custos="<?= $verCustos ? '1' : '0' ?>">
  <?= csrf_field() ?>
  <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $c['versao'] ?>"><?php endif; ?>

  <div class="min-w-0 space-y-6">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Fornecedor e entrega</h2></div>
      <div class="card-body form-grid">
        <div class="lg:col-span-6">
          <label class="label" for="fornecedor_busca">Fornecedor <span class="req">*</span></label>
          <input class="<?= e(field_class('fornecedor_id')) ?>" id="fornecedor_busca" value="<?= e($fornecedorNome) ?>" placeholder="Busque por nome, fantasia ou CNPJ"
                 data-autocomplete="/api/parceiros?papel=fornecedor" data-target="#fornecedor_id" data-fornecedor<?= field_aria('fornecedor_id') ?>>
          <input type="hidden" name="fornecedor_id" id="fornecedor_id" value="<?= e((string) old('fornecedor_id', (string) ($c['fornecedor_id'] ?? ''))) ?>">
          <?= error_for('fornecedor_id') ?>
          <?php if (can('fornecedores.editar')): ?>
            <p class="help">Fornecedor novo? <a class="link" href="<?= e(url('/cadastros/fornecedores/novo')) ?>" target="_blank" rel="noopener">Cadastrar em outra aba</a> e volte aqui.</p>
          <?php endif; ?>
        </div>
        <div class="lg:col-span-3">
          <label class="label" for="data_emissao">Data do pedido</label>
          <input type="date" class="<?= e(field_class('data_emissao')) ?>" id="data_emissao" name="data_emissao" value="<?= e((string) old('data_emissao', (string) ($c['data_emissao'] ?? date('Y-m-d')))) ?>" max="<?= e(date('Y-m-d')) ?>"<?= field_aria('data_emissao') ?>>
          <?= error_for('data_emissao') ?>
        </div>
        <div class="lg:col-span-3">
          <label class="label" for="previsao_entrega">Previsão de entrega</label>
          <input type="date" class="<?= e(field_class('previsao_entrega')) ?>" id="previsao_entrega" name="previsao_entrega" value="<?= e((string) old('previsao_entrega', (string) ($c['previsao_entrega'] ?? ''))) ?>"<?= field_aria('previsao_entrega') ?>>
          <?= error_for('previsao_entrega') ?>
        </div>
        <div class="lg:col-span-6">
          <span class="label" id="lbl-destino">Destino da compra</span>
          <div class="segmented flex-wrap" role="radiogroup" aria-labelledby="lbl-destino">
            <label><input type="radio" class="sr-only" name="destino" value="estoque"<?= $destino !== 'consumo' ? ' checked' : '' ?>>Estoque (material, componentes, ferramentas)</label>
            <label><input type="radio" class="sr-only" name="destino" value="consumo"<?= $destino === 'consumo' ? ' checked' : '' ?>>Serviço ou consumo</label>
          </div>
          <p class="help" data-show-if="destino=estoque">Entra no estoque pelo custo de entrada; vira custo quando é consumido na produção ou vendido.</p>
          <p class="help" data-show-if="destino=consumo">Tratamento térmico, calibração, usinagem de terceiros: não entra no estoque e a despesa vai para a conta escolhida.</p>
        </div>
        <div class="lg:col-span-6" data-show-if="destino=estoque">
          <label class="label" for="deposito_id">Depósito de entrada</label>
          <select class="<?= e(field_class('deposito_id', 'select')) ?>" id="deposito_id" name="deposito_id"<?= field_aria('deposito_id') ?>>
            <?= options(array_column($depositos, 'nome', 'id'), (string) old('deposito_id', (string) $depositoId)) ?>
          </select>
          <?= error_for('deposito_id') ?>
        </div>
        <div class="lg:col-span-6" data-show-if="destino=consumo">
          <label class="label" for="plano_conta_id">Conta da despesa <span class="req">*</span></label>
          <select class="<?= e(field_class('plano_conta_id', 'select')) ?>" id="plano_conta_id" name="plano_conta_id"<?= field_aria('plano_conta_id') ?>>
            <option value="">Escolha a conta…</option>
            <?php foreach ($contas as $grupo => $ops): ?>
              <optgroup label="<?= e($grupo) ?>"><?= options($ops, (string) old('plano_conta_id', (string) ($c['plano_conta_id'] ?? ''))) ?></optgroup>
            <?php endforeach; ?>
          </select>
          <?= error_for('plano_conta_id') ?>
        </div>
        <div class="lg:col-span-6" data-show-if="destino=consumo">
          <label class="label" for="centro_custo_id">Centro de custo</label>
          <select class="<?= e(field_class('centro_custo_id', 'select')) ?>" id="centro_custo_id" name="centro_custo_id"<?= field_aria('centro_custo_id') ?>>
            <?= options(array_column(array_map(static fn (array $cc): array => ['id' => $cc['id'], 'n' => $cc['codigo'] . ' — ' . $cc['nome']], $centros), 'n', 'id'), (string) old('centro_custo_id', (string) ($c['centro_custo_id'] ?? '')), 'Centro padrão do usuário') ?>
          </select>
          <?= error_for('centro_custo_id') ?>
        </div>
        <?php if (has_error('plano_conta_id') && $destino !== 'consumo'): ?>
          <div class="lg:col-span-12"><?= error_for('plano_conta_id') ?></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-header">
        <div>
          <h2 class="card-title">Itens</h2>
          <p class="card-subtitle">Busque pelo código, nome ou EAN e tecle Enter para incluir. Medidas do bloco viram sugestão de peso em kg.</p>
        </div>
      </div>
      <div class="border-b border-line p-4">
        <label class="label" for="busca_item">Adicionar item</label>
        <div class="relative max-w-xl" data-busca-item>
          <input class="input" id="busca_item" placeholder="Ex.: MAT-001, aço H13, fresa 10 mm…" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="busca_item_lista" aria-autocomplete="list" data-busca-produto>
          <div class="menu left-0 right-0 hidden max-h-80 w-full overflow-y-auto" id="busca_item_lista" role="listbox" data-busca-lista></div>
        </div>
        <?= error_for('itens') ?>
      </div>
      <div class="table-wrap">
        <table class="table table-compact">
          <thead>
            <tr>
              <th class="w-8">#</th><th>Produto</th><th>Descrição / código no fornecedor</th><th class="text-right">Quantidade</th>
              <th class="text-right">Custo unit. (R$)</th><th class="text-right">Desconto</th><th class="text-right">IPI</th><th class="text-right">ICMS-ST</th>
              <th class="text-right">Total</th><th><span class="sr-only">Ações</span></th>
            </tr>
          </thead>
          <tbody data-itens>
            <?php foreach ($linhas as $i => $l): ?>
              <?php $this->insert('compras/_item', ['i' => $i, 'p' => $l['produto'], 'v' => $l['v']]) ?>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="px-4 py-10 text-center text-sm text-ink-muted<?= $linhas ? ' hidden' : '' ?>" data-itens-vazio>
        <?= icon('box', 'mx-auto mb-2 h-6 w-6 text-ink-faint') ?>
        Nenhum item ainda. Comece pela busca acima — o último preço pago aparece ao escolher o produto.
      </div>
    </div>

    <div class="card">
      <div class="card-header">
        <div>
          <h2 class="card-title">Frete, despesas e desconto</h2>
          <p class="card-subtitle">Rateados entre os itens pelo valor e somados (ou abatidos) no custo de entrada.</p>
        </div>
      </div>
      <div class="card-body form-grid">
        <?php foreach (['frete' => 'Frete', 'seguro' => 'Seguro', 'outras_despesas' => 'Outras despesas', 'desconto_extra' => 'Desconto no total'] as $campo => $rot): ?>
          <div class="lg:col-span-3">
            <label class="label" for="<?= e($campo) ?>"><?= e($rot) ?></label>
            <div class="input-group">
              <span class="input-addon">R$</span>
              <input class="<?= e(field_class($campo)) ?> input-num" id="<?= e($campo) ?>" name="<?= e($campo) ?>" value="<?= e((string) old($campo, $campo !== 'desconto_extra' && !empty($c[$campo]) && (string) $c[$campo] !== '0.00' ? money_input((string) $c[$campo]) : '')) ?>" data-mask="money" inputmode="decimal" autocomplete="off" placeholder="0,00" data-calc<?= field_aria($campo) ?>>
            </div>
            <?= error_for($campo) ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-header">
        <div>
          <h2 class="card-title">Pagamento</h2>
          <p class="card-subtitle">Viram títulos a pagar no recebimento. Sem parcelas, vence 30 dias após a data do pedido.</p>
        </div>
      </div>
      <div class="card-body space-y-4">
        <div class="flex flex-wrap items-end gap-3">
          <div class="w-full sm:w-72">
            <label class="label" for="condicao_pagamento">Condição de pagamento</label>
            <input class="input" id="condicao_pagamento" name="condicao_pagamento" value="<?= e((string) old('condicao_pagamento', (string) ($c['condicao_pagamento'] ?? ''))) ?>" maxlength="120" placeholder="Ex.: 28/56/84 dias, à vista">
          </div>
          <button type="button" class="btn-secondary" data-gerar-parcelas><?= icon('calendar', 'h-4 w-4') ?>Gerar parcelas pela condição</button>
          <button type="button" class="btn-ghost" data-add-parcela><?= icon('plus', 'h-4 w-4') ?>Adicionar parcela</button>
        </div>
        <?= error_for('parcelas') ?>
        <div class="table-wrap<?= $parcelas ? '' : ' hidden' ?>" data-parcelas-wrap>
          <table class="table table-compact">
            <thead><tr><th class="w-10">Nº</th><th>Vencimento</th><th class="text-right">Valor</th><th>Forma de pagamento</th><th><span class="sr-only">Ações</span></th></tr></thead>
            <tbody data-parcelas>
              <?php foreach ($parcelas as $i => $p): ?>
                <?php $this->insert('compras/_parcela', ['i' => $i, 'p' => $p, 'formas' => $formas]) ?>
              <?php endforeach; ?>
            </tbody>
            <tfoot><tr><td colspan="2" class="text-right text-xs font-medium text-ink-muted">Soma das parcelas</td><td class="text-right tnum" data-parcelas-soma>—</td><td colspan="2" class="text-xs" data-parcelas-dif></td></tr></tfoot>
          </table>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Observações</h2></div>
      <div class="card-body">
        <label class="sr-only" for="observacoes">Observações</label>
        <textarea class="textarea" id="observacoes" name="observacoes" rows="3" maxlength="5000" placeholder="Instruções ao fornecedor (certificado de material, corte, embalagem) e anotações internas"><?= e((string) old('observacoes', (string) ($c['observacoes'] ?? ''))) ?></textarea>
      </div>
    </div>
  </div>

  <aside class="min-w-0">
    <div class="card xl:sticky xl:top-20">
      <div class="card-header"><h2 class="card-title">Resumo</h2><span class="text-xs text-ink-muted" data-calc-estado aria-live="polite"></span></div>
      <dl class="card-body space-y-2 text-sm">
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Itens</dt><dd class="tnum" data-r="itens">0</dd></div>
        <div class="flex justify-between gap-3" data-r-wrap="peso" hidden><dt class="text-ink-muted">Peso (itens em kg)</dt><dd class="tnum" data-r="peso_kg">—</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Subtotal</dt><dd class="tnum" data-r="subtotal">—</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Descontos</dt><dd class="tnum" data-r="desconto">—</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Frete, seguro e outras</dt><dd class="tnum" data-r="acessorios">—</dd></div>
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">IPI + ICMS-ST</dt><dd class="tnum" data-r="impostos">—</dd></div>
        <div class="flex items-baseline justify-between gap-3 border-t border-line pt-3"><dt class="font-medium text-ink">Total do pedido</dt><dd class="text-xl font-semibold tnum text-ink" data-r="total">—</dd></div>
      </dl>
      <div class="card-footer flex-col items-stretch">
        <?php if ($rascunho): ?>
          <button type="submit" class="btn-primary" name="_acao" value="enviar"><?= icon('send', 'h-4 w-4') ?>Salvar e enviar para aprovação</button>
          <button type="submit" class="btn-secondary" name="_acao" value="rascunho"><?= icon('check', 'h-4 w-4') ?>Salvar rascunho</button>
        <?php else: ?>
          <button type="submit" class="btn-primary" name="_acao" value="salvar"><?= icon('check', 'h-4 w-4') ?>Salvar alterações</button>
        <?php endif; ?>
        <a class="btn-ghost" href="<?= e($voltar) ?>">Cancelar</a>
      </div>
    </div>
  </aside>
</form>

<template id="tpl-item"><?php $this->insert('compras/_item', ['i' => '__i__', 'p' => null, 'v' => []]) ?></template>
<template id="tpl-parcela"><?php $this->insert('compras/_parcela', ['i' => '__i__', 'p' => ['vencimento' => '', 'valor' => '', 'forma_pagamento_id' => (string) ($formaPadrao ?? '')], 'formas' => $formas]) ?></template>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/compras.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
