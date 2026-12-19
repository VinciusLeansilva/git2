<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$novo = empty($v['id']);
$proposta = $v['tipo'] === 'ORCAMENTO';
$action = $novo ? url('/vendas') : url('/vendas/' . (int) $v['id']);
$voltar = $novo ? url('/vendas') : url('/vendas/' . (int) $v['id']);
$err = static fn (string $campo): string => '<p class="field-error" data-err-for="' . e($campo) . '" role="alert" hidden></p>';
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => $novo ? 'Escolha o cliente, adicione moldes, peças, serviços ou componentes e confira os totais ao vivo.' : 'Emitida em ' . d($v['data_emissao']) . ($v['status'] === 'APROVADO' ? ' · pedido aprovado' : ''),
    'crumbs' => [['Vendas', '/vendas'], [$novo ? ($proposta ? 'Nova proposta' : 'Novo pedido') : '#' . $v['numero']]],
]) ?>

<?php if ($oportunidade): ?>
  <div class="alert alert-info mb-4" role="status"><?= icon('target') ?><div>Proposta vinculada à oportunidade <b><?= e($oportunidade['titulo']) ?></b> do CRM: ao aprovar, a oportunidade é marcada como ganha.</div></div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" class="pb-4" data-venda-form novalidate>
  <?= csrf_field() ?>
  <?php if (!$novo): ?>
    <input type="hidden" name="versao" value="<?= (int) $v['versao'] ?>">
    <input type="hidden" name="venda_id" value="<?= (int) $v['id'] ?>">
  <?php endif; ?>
  <?php if ($v['oportunidade_id']): ?><input type="hidden" name="oportunidade_id" value="<?= (int) $v['oportunidade_id'] ?>"><?php endif; ?>
  <?php if (count($depositos) <= 1): ?><input type="hidden" name="deposito_id" value="<?= (int) $v['deposito_id'] ?>"><?php endif; ?>

  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_300px] 2xl:grid-cols-[minmax(0,1fr)_340px]">
    <div class="min-w-0 space-y-6">
      <div class="card">
        <div class="card-header">
          <div>
            <h2 class="card-title">Cliente</h2>
            <p class="card-subtitle">Busque pelo nome, fantasia ou CNPJ. A tabela de preço do cliente é aplicada aos itens.</p>
          </div>
        </div>
        <div class="card-body form-grid">
          <div class="lg:col-span-7">
            <label class="label" for="cliente-busca">Cliente</label>
            <input class="input" id="cliente-busca" value="<?= e($clienteNome) ?>" placeholder="Nome, fantasia ou CNPJ" data-autocomplete="/api/parceiros?papel=cliente" data-target="#cliente_id" data-min-chars="2" autocomplete="off"<?= $novo && !$v['cliente_id'] ? ' autofocus' : '' ?>>
            <input type="hidden" id="cliente_id" name="cliente_id" value="<?= $v['cliente_id'] ? (int) $v['cliente_id'] : '' ?>">
            <p class="help" data-cliente-livre hidden>Cliente não cadastrado: o nome vai como texto livre. Para vender a prazo, <a class="link" href="<?= e(url('/cadastros/clientes/novo')) ?>" target="_blank" rel="noopener">cadastre o cliente</a>.</p>
            <?= $err('cliente_id') ?>
          </div>
          <div class="lg:col-span-5">
            <label class="label" for="referencia_cliente">Referência do cliente</label>
            <input class="input" id="referencia_cliente" name="referencia_cliente" value="<?= e((string) $v['referencia_cliente']) ?>" maxlength="60" placeholder="Nº da RFQ ou do pedido de compra">
          </div>
          <div class="lg:col-span-12" data-cliente-painel hidden></div>
          <?php if ($todas): ?>
            <div class="lg:col-span-4">
              <label class="label" for="vendedor_id">Vendedor</label>
              <select class="select" id="vendedor_id" name="vendedor_id"><?= options($vendedores, $v['vendedor_id']) ?></select>
              <?= $err('vendedor_id') ?>
            </div>
          <?php endif; ?>
          <div class="lg:col-span-4">
            <label class="label" for="tabela_preco_id">Tabela de preço</label>
            <select class="select" id="tabela_preco_id" name="tabela_preco_id"><?= options($tabelas, $v['tabela_preco_id'], 'Preço de venda padrão') ?></select>
            <?= $err('tabela_preco_id') ?>
          </div>
          <?php if (count($depositos) > 1): ?>
            <div class="lg:col-span-4">
              <label class="label" for="deposito_id">Depósito de saída</label>
              <select class="select" id="deposito_id" name="deposito_id"><?= options($depositos, $v['deposito_id']) ?></select>
              <?= $err('deposito_id') ?>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="card">
        <div class="card-header">
          <div>
            <h2 class="card-title">Itens</h2>
            <p class="card-subtitle">Itens sob encomenda (moldes, estampos, peças e serviços) levam especificação técnica e prazo em dias úteis.</p>
          </div>
        </div>
        <div class="border-b border-line p-4">
          <label class="label" for="busca-produto">Adicionar item</label>
          <div class="relative">
            <span class="pointer-events-none absolute left-3 top-2.5 text-ink-faint"><?= icon('search', 'h-4 w-4') ?></span>
            <input class="input pl-9" id="busca-produto" placeholder="Código, descrição ou EAN — Enter adiciona" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="busca-produto-lista" aria-autocomplete="list">
            <div id="busca-produto-lista" class="menu left-0 right-0 hidden max-h-80 w-full overflow-y-auto" role="listbox"></div>
          </div>
          <p class="help"><span class="kbd">↑</span> <span class="kbd">↓</span> escolhem · <span class="kbd">Enter</span> adiciona e leva à quantidade · <span class="kbd">Enter</span> na quantidade volta à busca</p>
          <?= $err('itens') ?>
        </div>
        <div class="table-wrap">
          <table class="table table-compact min-w-[700px]" data-itens-tabela>
            <thead>
              <tr>
                <th>Item</th><th class="w-24 text-right">Qtde.</th><th class="w-32 text-right">Preço unitário</th>
                <th class="w-32 text-right">Desconto</th><th class="w-28 text-right">Total</th><th class="w-[72px]"><span class="sr-only">Ações</span></th>
              </tr>
            </thead>
          </table>
        </div>
        <div data-itens-vazio class="px-4 py-10 text-center text-sm text-ink-muted" hidden>
          <?= icon('box', 'mx-auto mb-2 h-6 w-6 text-ink-faint') ?>
          Nenhum item ainda. Busque acima por código (ex.: <span class="font-mono">MLD-001</span>) ou descrição.
        </div>
      </div>

      <div class="card">
        <div class="card-header">
          <div>
            <h2 class="card-title">Prazo e condições</h2>
            <p class="card-subtitle">O prazo em dias úteis conta da emissão enquanto proposta e da aprovação depois que vira pedido.</p>
          </div>
        </div>
        <div class="card-body form-grid">
          <div class="lg:col-span-3">
            <label class="label" for="validade">Validade da proposta</label>
            <input type="date" class="input" id="validade" name="validade" value="<?= e((string) $v['validade']) ?>">
            <?= $err('validade') ?>
          </div>
          <div class="lg:col-span-3">
            <label class="label" for="previsao_entrega">Previsão de entrega</label>
            <input type="date" class="input" id="previsao_entrega" name="previsao_entrega" value="<?= e((string) $v['previsao_entrega']) ?>">
            <p class="help" data-prazo-info>Defina o prazo nos itens sob encomenda.</p>
            <?= $err('previsao_entrega') ?>
          </div>
          <div class="lg:col-span-6">
            <label class="label" for="condicao_pagamento">Condição de pagamento (texto da proposta)</label>
            <input class="input" id="condicao_pagamento" name="condicao_pagamento" value="<?= e((string) $v['condicao_pagamento']) ?>" maxlength="120" placeholder="Ex.: 40% no pedido, 30% no try-out e 30% na entrega">
          </div>
          <div class="lg:col-span-12">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
              <div>
                <span class="fieldset-title">Cronograma de pagamento</span>
                <p class="fieldset-desc">Marcos com percentual (soma 100%). No faturamento, cada marco vira um título com o vencimento previsto.</p>
              </div>
              <div class="flex flex-wrap gap-1.5" data-presets>
                <button type="button" class="btn-secondary btn-xs" data-preset="100E">100% na entrega</button>
                <button type="button" class="btn-secondary btn-xs" data-preset="50P50E">50% pedido / 50% entrega</button>
                <button type="button" class="btn-secondary btn-xs" data-preset="40P30T30E">40 / 30 / 30 (pedido, try-out, entrega)</button>
              </div>
            </div>
            <div class="table-wrap rounded-lg border border-line">
              <table class="table table-compact min-w-[760px]">
                <thead><tr><th>Marco</th><th>Descrição</th><th class="w-28 text-right">%</th><th class="w-32 text-right">Valor</th><th>Forma</th><th class="w-40">Vencimento</th><th class="w-10"><span class="sr-only">Remover</span></th></tr></thead>
                <tbody data-parcelas></tbody>
              </table>
            </div>
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
              <button type="button" class="btn-ghost btn-sm" data-parcela-add><?= icon('plus', 'h-4 w-4') ?>Adicionar marco</button>
              <p class="text-xs text-ink-muted tnum" data-parcelas-soma></p>
            </div>
            <?= $err('parcelas') ?>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-header"><h2 class="card-title">Observações</h2></div>
        <div class="card-body form-grid">
          <div class="lg:col-span-6">
            <label class="label" for="observacoes">Para o cliente (sai na proposta)</label>
            <textarea class="textarea" id="observacoes" name="observacoes" rows="4" maxlength="5000" placeholder="Escopo incluso, garantia, condições de try-out, frete, impostos…"><?= e((string) $v['observacoes']) ?></textarea>
          </div>
          <div class="lg:col-span-6">
            <label class="label" for="observacoes_internas">Internas (não saem na proposta)</label>
            <textarea class="textarea" id="observacoes_internas" name="observacoes_internas" rows="4" maxlength="5000" placeholder="Negociação, concorrentes, contato técnico…"><?= e((string) $v['observacoes_internas']) ?></textarea>
          </div>
        </div>
      </div>
    </div>

    <aside class="min-w-0">
      <div class="card xl:sticky xl:top-20">
        <div class="card-header"><h2 class="card-title">Resumo</h2><span class="text-xs text-ink-faint" data-previa-status aria-live="polite"></span></div>
        <dl class="card-body space-y-2 text-sm">
          <div class="flex justify-between gap-3"><dt class="text-ink-muted">Subtotal dos itens</dt><dd class="tnum" data-t="subtotal">R$ 0,00</dd></div>
          <div class="flex justify-between gap-3"><dt class="text-ink-muted">Descontos nos itens</dt><dd class="tnum" data-t="desconto_itens">R$ 0,00</dd></div>
          <div>
            <div class="flex items-center justify-between gap-3">
              <label class="text-ink-muted" for="desconto-geral">Desconto geral</label>
              <div class="input-group w-40">
                <input class="input input-sm input-num" id="desconto-geral" data-mask="money" value="<?= e(Erp\Support\Dec::cents((string) $v['desconto']) > 0 ? money_input((string) $v['desconto']) : '') ?>" placeholder="0,00" inputmode="decimal">
                <button type="button" class="input-addon text-xs font-semibold" data-desconto-geral-modo aria-label="Alternar entre valor e percentual">R$</button>
              </div>
            </div>
            <p class="mt-1 text-right text-xs text-ink-muted tnum" data-t="desconto">−R$ 0,00</p>
            <?= $err('desconto') ?>
          </div>
          <div class="flex items-center justify-between gap-3">
            <label class="text-ink-muted" for="frete">Frete</label>
            <input class="input input-sm input-num w-40" id="frete" name="frete" data-mask="money" value="<?= e(Erp\Support\Dec::cents((string) $v['frete']) > 0 ? money_input((string) $v['frete']) : '') ?>" placeholder="0,00">
          </div>
          <?= $err('frete') ?>
          <div class="divider my-3"></div>
          <div class="flex items-baseline justify-between gap-3"><dt class="font-semibold text-ink">Total</dt><dd class="text-2xl font-semibold tracking-tight text-ink tnum" data-t="total">R$ 0,00</dd></div>
          <p class="text-right text-xs text-ink-muted tnum" data-desconto-info></p>
          <p class="text-right text-xs text-ink-muted" data-margem-info hidden></p>
        </dl>
        <div class="space-y-2 border-t border-line px-5 py-4 text-sm" data-avisos hidden></div>
      </div>
    </aside>
  </div>

  <div class="sticky bottom-0 z-10 -mx-4 mt-6 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
    <span class="mr-auto text-sm text-ink-muted">Total <b class="text-ink tnum" data-t="total-barra">R$ 0,00</b></span>
    <a class="btn-ghost" href="<?= e($voltar) ?>">Cancelar</a>
    <?php if ($novo): ?>
      <?php if ($proposta): ?>
        <button type="submit" class="btn-secondary" value="PEDIDO" data-salvar-tipo title="O pedido nasce aprovado e reserva o estoque dos componentes"><?= icon('check', 'h-4 w-4') ?>Salvar como pedido</button>
        <button type="submit" class="btn-primary" value="ORCAMENTO" data-salvar-tipo data-principal><?= icon('doc', 'h-4 w-4') ?>Salvar proposta</button>
      <?php else: ?>
        <button type="submit" class="btn-secondary" value="ORCAMENTO" data-salvar-tipo><?= icon('doc', 'h-4 w-4') ?>Salvar como proposta</button>
        <button type="submit" class="btn-primary" value="PEDIDO" data-salvar-tipo data-principal><?= icon('check', 'h-4 w-4') ?>Salvar pedido</button>
      <?php endif; ?>
    <?php else: ?>
      <button type="submit" class="btn-primary" data-principal><?= icon('check', 'h-4 w-4') ?>Salvar alterações</button>
    <?php endif; ?>
  </div>
</form>

<template id="tpl-item">
  <tbody class="animate-rise border-b border-line" data-item>
    <tr class="align-top">
      <td class="min-w-[180px]">
        <div class="mb-1 flex flex-wrap items-center gap-1.5 text-xs">
          <span class="text-ink-faint tnum" data-n></span>
          <span class="font-mono font-medium text-ink-muted" data-codigo></span>
          <span class="badge badge-indigo" data-badge-encomenda hidden>Sob encomenda</span>
          <span class="text-ink-faint tnum" data-estoque></span>
        </div>
        <input class="input input-sm" data-f="descricao" maxlength="160" aria-label="Descrição do item">
        <p class="field-error" data-err="produto_id" hidden></p>
        <p class="mt-1 text-xs font-medium text-amber-700" data-aviso hidden></p>
      </td>
      <td>
        <div class="input-group"><input class="input input-sm input-num" data-f="quantidade" data-mask="qty" aria-label="Quantidade"><span class="input-addon px-2 text-xs" data-unidade></span></div>
        <p class="field-error" data-err="quantidade" hidden></p>
      </td>
      <td>
        <input class="input input-sm input-num" data-f="preco" data-mask="money" aria-label="Preço unitário">
        <button type="button" class="mt-1 block w-full text-right text-xs text-ink-faint hover:text-brand-700" data-preco-tabela hidden></button>
        <p class="field-error" data-err="preco_unitario" hidden></p>
      </td>
      <td>
        <div class="input-group"><input class="input input-sm input-num" data-f="desconto" placeholder="0" inputmode="decimal" aria-label="Desconto do item"><button type="button" class="input-addon w-10 justify-center px-0 text-xs font-semibold" data-desc-modo aria-label="Alternar desconto entre percentual e valor">%</button></div>
        <p class="mt-1 text-right text-xs text-ink-faint tnum" data-desc-eq></p>
        <p class="field-error" data-err="desconto" hidden></p>
      </td>
      <td class="pt-3 text-right">
        <div class="font-medium text-ink tnum transition-colors" data-total>—</div>
        <div class="text-xs text-ink-faint tnum" data-margem></div>
      </td>
      <td class="whitespace-nowrap pt-1.5 text-right">
        <button type="button" class="btn-icon btn-sm" data-detalhes aria-expanded="false" title="Especificação técnica e prazo"><?= icon('doc', 'h-4 w-4') ?></button>
        <button type="button" class="btn-icon btn-sm hover:text-bad" data-remover title="Remover item"><?= icon('trash', 'h-4 w-4') ?></button>
      </td>
    </tr>
    <tr data-detalhe hidden>
      <td colspan="4" class="pb-4">
        <label class="label" data-label="especificacao">Especificação técnica</label>
        <textarea class="textarea" data-f="especificacao" rows="4" maxlength="5000" placeholder="Peça do cliente, material, nº de cavidades, aço do molde, tratamento, garantia, try-out e aprovação de amostras…"></textarea>
      </td>
      <td colspan="2" class="pb-4">
        <label class="label" data-label="prazo">Prazo (dias úteis)</label>
        <input class="input input-sm input-num" data-f="prazo" inputmode="numeric" maxlength="3" placeholder="—">
        <p class="help" data-prazo-item></p>
        <p class="field-error" data-err="prazo_dias_uteis" hidden></p>
      </td>
    </tr>
  </tbody>
</template>

<template id="tpl-parcela">
  <tr class="animate-rise align-top" data-parcela>
    <td><select class="select input-sm" data-p="gatilho" aria-label="Marco"><?php foreach (Erp\Domain\Vendas::GATILHOS as $g => $rot): ?><option value="<?= e($g) ?>"><?= e($rot) ?></option><?php endforeach; ?></select></td>
    <td><input class="input input-sm" data-p="descricao" maxlength="120" aria-label="Descrição do marco"></td>
    <td><input class="input input-sm input-num" data-p="percentual" data-mask="pct" aria-label="Percentual"><p class="field-error" data-err="percentual" hidden></p></td>
    <td><input class="input input-sm input-num" data-p="valor" data-mask="money" aria-label="Valor"><p class="field-error" data-err="valor" hidden></p></td>
    <td><select class="select input-sm" data-p="forma_pagamento_id" aria-label="Forma de pagamento"><option value="">Escolha…</option><?php foreach ($estado['formas'] as $f): ?><option value="<?= (int) $f['id'] ?>"><?= e($f['nome']) ?></option><?php endforeach; ?></select><p class="field-error" data-err="forma_pagamento_id" hidden></p></td>
    <td><input type="date" class="input input-sm" data-p="vencimento" aria-label="Vencimento"><p class="help" data-venc-info></p><p class="field-error" data-err="vencimento" hidden></p></td>
    <td class="text-right"><button type="button" class="btn-icon btn-sm hover:text-bad" data-parcela-remover title="Remover marco"><?= icon('x', 'h-4 w-4') ?></button></td>
  </tr>
</template>

<script type="application/json" id="venda-estado"><?= json_script($estado) ?></script>
<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/vendas.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
