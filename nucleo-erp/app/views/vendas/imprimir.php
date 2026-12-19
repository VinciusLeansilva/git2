<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Vendas;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$proposta = $v['status'] === 'ORCAMENTO';
$endereco = static fn (?array $p): string => $p ? implode(', ', array_filter([
    trim(($p['logradouro'] ?? '') . ' ' . ($p['numero'] ?? '')), $p['complemento'] ?? null, $p['bairro'] ?? null,
    trim(($p['cidade'] ?? '') . (!empty($p['uf']) ? '/' . $p['uf'] : '')), !empty($p['cep']) ? 'CEP ' . $p['cep'] : null,
])) : '';
$temDesconto = Dec::cents((string) $v['desconto_itens']) > 0;
?>
<div class="no-print mb-4 flex flex-wrap items-center justify-between gap-2">
  <a class="btn-ghost" href="<?= e(url('/vendas/' . (int) $v['id'])) ?>"><?= icon('arrow-left', 'h-4 w-4') ?>Voltar</a>
  <button type="button" class="btn-primary" data-print><?= icon('printer', 'h-4 w-4') ?>Imprimir ou salvar PDF</button>
</div>

<article class="print-sheet card leading-snug">
  <header class="flex items-start justify-between gap-6 border-b-2 border-black pb-3">
    <div>
      <div class="text-lg font-bold"><?= e($empresa['razao_social'] ?: $empresa['nome']) ?></div>
      <div class="text-[11px]"><?= $empresa['cnpj'] ? 'CNPJ ' . e(doc_fmt((string) $empresa['cnpj'])) : '' ?><?= $empresa['ie'] ? ' · IE ' . e($empresa['ie']) : '' ?></div>
      <div class="text-[11px]"><?= e($endereco($empresa)) ?></div>
      <div class="text-[11px]"><?= e(implode(' · ', array_filter([$empresa['telefone'], $empresa['email']]))) ?></div>
    </div>
    <div class="text-right">
      <div class="text-[11px] uppercase tracking-wide"><?= $proposta ? 'Proposta técnica e comercial' : 'Pedido de venda' ?></div>
      <div class="text-2xl font-bold">Nº <?= e((string) $v['numero']) ?></div>
      <div class="text-[11px]">Emitida em <?= e(d($v['data_emissao'])) ?><?= $proposta && $v['validade'] ? ' · válida até ' . e(d($v['validade'])) : '' ?></div>
      <?php if ($v['referencia_cliente']): ?><div class="text-[11px]">Sua referência: <b><?= e($v['referencia_cliente']) ?></b></div><?php endif; ?>
    </div>
  </header>

  <section class="mt-3 grid grid-cols-2 gap-6 text-[12px]">
    <div>
      <div class="text-[10px] uppercase text-gray-600">Cliente</div>
      <div class="font-semibold"><?= e($cliente['nome'] ?? ($v['cliente_nome'] ?: '—')) ?></div>
      <?php if ($cliente): ?>
        <div><?= $cliente['documento'] ? e(doc_fmt((string) $cliente['documento'])) : '' ?></div>
        <div><?= e($endereco($cliente)) ?></div>
        <div><?= e(implode(' · ', array_filter([$cliente['telefone'] ?? null, $cliente['email'] ?? null]))) ?></div>
      <?php endif; ?>
    </div>
    <div>
      <div class="text-[10px] uppercase text-gray-600">Responsável comercial</div>
      <div class="font-semibold"><?= e($vendedor['nome'] ?? '—') ?></div>
      <div><?= e($vendedor['email'] ?? '') ?></div>
    </div>
  </section>

  <table class="mt-4 w-full border-collapse text-[12px]">
    <thead>
      <tr class="border-b border-black text-left text-[10px] uppercase">
        <th class="py-1 pr-2">Item</th><th class="py-1 pr-2">Descrição e especificação</th><th class="py-1 pr-2 text-right">Qtde.</th>
        <th class="py-1 pr-2 text-right">Unitário</th><?php if ($temDesconto): ?><th class="py-1 pr-2 text-right">Desc.</th><?php endif; ?><th class="py-1 text-right">Total</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($itens as $i => $it): ?>
        <tr class="break-inside-avoid border-b border-gray-300 align-top">
          <td class="py-1.5 pr-2 tnum"><?= $i + 1 ?></td>
          <td class="py-1.5 pr-2">
            <div class="font-semibold"><?= e($it['descricao']) ?> <span class="font-mono text-[10px] font-normal text-gray-600"><?= e($it['codigo']) ?></span></div>
            <?php if ($it['especificacao']): ?><div class="mt-0.5 whitespace-pre-line text-[11px]"><?= e($it['especificacao']) ?></div><?php endif; ?>
            <?php if ($it['prazo_dias_uteis']): ?><div class="mt-0.5 text-[11px]">Prazo: <b><?= (int) $it['prazo_dias_uteis'] ?> dias úteis</b></div><?php endif; ?>
          </td>
          <td class="py-1.5 pr-2 text-right tnum whitespace-nowrap"><?= e(qty($it['quantidade'])) ?> <?= e($it['unidade']) ?></td>
          <td class="py-1.5 pr-2 text-right tnum"><?= e(money($it['preco_unitario'])) ?></td>
          <?php if ($temDesconto): ?><td class="py-1.5 pr-2 text-right tnum"><?= Dec::cents((string) $it['desconto_valor']) > 0 ? e(money($it['desconto_valor'])) : '' ?></td><?php endif; ?>
          <td class="py-1.5 text-right tnum font-medium"><?= e(money($it['total'])) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <div class="mt-2 flex justify-end">
    <dl class="w-64 text-[12px]">
      <div class="flex justify-between"><dt>Subtotal</dt><dd class="tnum"><?= e(money($v['subtotal'])) ?></dd></div>
      <?php if ($temDesconto): ?><div class="flex justify-between"><dt>Descontos nos itens</dt><dd class="tnum">−<?= e(money($v['desconto_itens'])) ?></dd></div><?php endif; ?>
      <?php if (Dec::cents((string) $v['desconto']) > 0): ?><div class="flex justify-between"><dt>Desconto</dt><dd class="tnum">−<?= e(money($v['desconto'])) ?></dd></div><?php endif; ?>
      <?php if (Dec::cents((string) $v['frete']) > 0): ?><div class="flex justify-between"><dt>Frete</dt><dd class="tnum"><?= e(money($v['frete'])) ?></dd></div><?php endif; ?>
      <div class="mt-1 flex justify-between border-t border-black pt-1 text-[14px] font-bold"><dt>Total</dt><dd class="tnum"><?= e(money($v['total'])) ?></dd></div>
    </dl>
  </div>

  <section class="mt-4 grid grid-cols-2 gap-6 text-[12px] break-inside-avoid">
    <div>
      <div class="text-[10px] uppercase text-gray-600">Prazo de entrega</div>
      <?php if ($v['prazo_dias_uteis']): ?>
        <p><b><?= (int) $v['prazo_dias_uteis'] ?> dias úteis</b> <?= $v['aprovado_em'] ? 'a partir da aprovação em ' . e(d(substr((string) $v['aprovado_em'], 0, 10))) : 'a partir da aprovação do pedido' ?><?= $v['previsao_entrega'] ? ' — previsão ' . e(d($v['previsao_entrega'])) : '' ?>.</p>
      <?php else: ?>
        <p><?= $v['previsao_entrega'] ? 'Previsão: ' . e(d($v['previsao_entrega'])) : 'A combinar.' ?></p>
      <?php endif; ?>
    </div>
    <div>
      <div class="text-[10px] uppercase text-gray-600">Condições de pagamento</div>
      <?php if ($v['condicao_pagamento']): ?><p><?= e($v['condicao_pagamento']) ?></p><?php endif; ?>
      <?php if ($marcos): ?>
        <table class="mt-1 w-full text-[11px]">
          <?php foreach ($marcos as $m): ?>
            <tr><td class="pr-2"><?= e($m['descricao'] ?: (Vendas::GATILHOS[$m['gatilho']] ?? 'Parcela ' . $m['numero'])) ?></td>
              <td class="pr-2 text-right tnum"><?= $m['percentual'] !== null ? e(pct($m['percentual'])) : '' ?></td>
              <td class="text-right tnum"><?= e(money($m['valor'])) ?></td>
              <td class="pl-2"><?= e((string) $m['forma']) ?></td></tr>
          <?php endforeach; ?>
        </table>
      <?php elseif (!$v['condicao_pagamento']): ?><p>A combinar.</p><?php endif; ?>
    </div>
  </section>

  <?php if ($v['observacoes']): ?>
    <section class="mt-4 text-[12px] break-inside-avoid">
      <div class="text-[10px] uppercase text-gray-600">Observações</div>
      <p class="whitespace-pre-line"><?= e($v['observacoes']) ?></p>
    </section>
  <?php endif; ?>

  <?php if ($proposta): ?>
    <section class="mt-10 grid grid-cols-2 gap-10 text-[11px] break-inside-avoid">
      <div class="border-t border-black pt-1 text-center"><?= e($empresa['razao_social'] ?: $empresa['nome']) ?></div>
      <div class="border-t border-black pt-1 text-center">De acordo — <?= e($cliente['nome'] ?? ($v['cliente_nome'] ?: 'cliente')) ?> · data: ___/___/______</div>
    </section>
  <?php endif; ?>
</article>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/vendas.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
