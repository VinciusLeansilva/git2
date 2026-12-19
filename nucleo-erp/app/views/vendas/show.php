<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Vendas;
use Erp\Support\Dec;
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $v['id'];
$st = (string) $v['status'];
$aberta = in_array($st, ['ORCAMENTO', 'APROVADO'], true);
$encerrada = in_array($st, ['CANCELADO', 'PERDIDO'], true);
$hoje = date('Y-m-d');
$vencida = $st === 'ORCAMENTO' && $v['validade'] && $v['validade'] < $hoje;
$atrasada = in_array($st, ['APROVADO', 'FATURADO'], true) && $v['previsao_entrega'] && $v['previsao_entrega'] < $hoje;
$nfeAutorizada = array_filter($nfes, static fn (array $n): bool => $n['status'] === 'AUTORIZADA');
$podeNfe = $faturada && can('fiscal.emitir') && !$nfeAutorizada;
$post = static fn (string $acao): string => e(url('/vendas/' . $id . '/' . $acao));

ob_start(); ?>
  <a class="btn-secondary" href="<?= e(url('/vendas/' . $id . '/imprimir')) ?>"><?= icon('printer', 'h-4 w-4') ?>Imprimir</a>
  <?php if ($aberta && can('vendas.criar')): ?>
    <a class="btn-secondary" href="<?= e(url('/vendas/' . $id . '/editar')) ?>"><?= icon('edit', 'h-4 w-4') ?>Editar</a>
  <?php endif; ?>
  <?php if ($st === 'ORCAMENTO' && can('vendas.criar')): ?>
    <form method="post" action="<?= $post('aprovar') ?>" data-confirm="Aprovar a proposta nº <?= e((string) $v['numero']) ?>?" data-confirm-text="Ela vira pedido, reserva os componentes em estoque e a previsão de entrega passa a contar de hoje." data-confirm-label="Aprovar" data-confirm-tone="primary">
      <?= csrf_field() ?><button class="btn-primary"><?= icon('check', 'h-4 w-4') ?>Aprovar proposta</button>
    </form>
  <?php endif; ?>
  <?php if ($aberta && can('vendas.faturar')): ?>
    <button type="button" class="<?= $st === 'APROVADO' ? 'btn-primary' : 'btn-secondary' ?>" data-dialog-open="#faturar-dialog"><?= icon('receipt', 'h-4 w-4') ?>Faturar</button>
  <?php endif; ?>
  <?php if ($podeNfe): ?>
    <a class="btn-primary" href="<?= e(url('/fiscal/nfe/nova?venda_id=' . $id)) ?>"><?= icon('doc', 'h-4 w-4') ?>Emitir NF-e</a>
  <?php endif; ?>
  <?php if ($st === 'FATURADO' && can('vendas.faturar')): ?>
    <form method="post" action="<?= $post('entregar') ?>" data-confirm="Registrar a entrega do pedido nº <?= e((string) $v['numero']) ?>?" data-confirm-label="Registrar entrega" data-confirm-tone="primary">
      <?= csrf_field() ?><button class="btn-secondary"><?= icon('truck', 'h-4 w-4') ?>Registrar entrega</button>
    </form>
  <?php endif; ?>
  <details class="relative" data-dropdown>
    <summary class="btn-secondary list-none" aria-label="Mais ações"><?= icon('dots', 'h-4 w-4') ?></summary>
    <div class="menu right-0 top-full mt-1 w-64">
      <?php if (can('vendas.criar')): ?>
        <form method="post" action="<?= $post('duplicar') ?>"><?= csrf_field() ?><button class="menu-item w-full"><?= icon('copy', 'h-4 w-4') ?>Duplicar como nova proposta</button></form>
      <?php endif; ?>
      <?php if ($aberta && can('vendas.criar')): ?>
        <form method="post" action="<?= $post('perder') ?>" data-motivo="Marcar como perdida" data-confirm-text="Por que o cliente não fechou? (preço, prazo, concorrente…)" data-confirm-label="Marcar como perdida">
          <?= csrf_field() ?><button class="menu-item w-full"><?= icon('flag', 'h-4 w-4') ?>Marcar como perdida</button>
        </form>
      <?php endif; ?>
      <?php if (!$encerrada && (($aberta && can('vendas.criar')) || can('vendas.cancelar'))): ?>
        <form method="post" action="<?= $post('cancelar') ?>" data-motivo="Cancelar a venda nº <?= e((string) $v['numero']) ?>" data-confirm-text="<?= $faturada ? 'O estoque volta, os títulos são estornados e as receitas saem do resultado.' : 'A reserva de estoque é liberada.' ?>" data-confirm-label="Cancelar venda">
          <?= csrf_field() ?><button class="menu-item w-full text-bad"><?= icon('ban', 'h-4 w-4') ?>Cancelar venda</button>
        </form>
      <?php endif; ?>
    </div>
  </details>
<?php $acoes = (string) ob_get_clean();

$this->insert('components/page-header', [
    'title' => $title,
    'desc' => ($cliente['nome'] ?? ($v['cliente_nome'] ?: 'Sem cliente')) . ($v['referencia_cliente'] ? ' · ref. ' . $v['referencia_cliente'] : '') . ' · emitida em ' . d($v['data_emissao']),
    'crumbs' => [['Vendas', '/vendas'], ['#' . $v['numero']]],
    'actions' => $acoes,
]) ?>

<div class="mb-5 flex flex-wrap items-center gap-2 text-sm">
  <?= badge($st, Status::VENDA) ?>
  <?php if ($v['tipo'] === 'PDV'): ?><?= badge('PDV', Status::VENDA_TIPO) ?><?php endif; ?>
  <?= demo_badge($v) ?>
  <?php if ($vencida): ?><span class="badge badge-orange">Validade vencida em <?= e(d($v['validade'])) ?></span><?php endif; ?>
  <?php if ($atrasada): ?><span class="badge badge-red">Entrega atrasada (previsão <?= e(d($v['previsao_entrega'])) ?>)</span><?php endif; ?>
  <?php foreach ($nfes as $n): ?>
    <a class="badge badge-<?= e(Status::NFE[$n['status']][1] ?? 'gray') ?>" href="<?= e(url('/fiscal/nfe/' . (int) $n['id'])) ?>">NF-e <?= (int) $n['numero'] ?> · <?= e(Status::NFE[$n['status']][0] ?? $n['status']) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($faturada && !$nfeAutorizada): ?>
  <div class="alert alert-<?= can('fiscal.emitir') ? 'info' : 'warning' ?> mb-5" role="status"><?= icon('doc') ?>
    <div>Venda faturada <?= $v['data_faturamento'] ? 'em ' . e(dt($v['data_faturamento'])) : '' ?> e ainda <b>sem NF-e autorizada</b>.
      <?= can('fiscal.emitir') ? 'Emita a nota pelo botão <b>Emitir NF-e</b> no topo.' : 'Peça ao responsável fiscal para emitir a nota.' ?></div>
  </div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_320px]">
  <div class="min-w-0 space-y-6">
    <section class="card" aria-labelledby="t-itens">
      <div class="card-header"><h2 class="card-title" id="t-itens">Itens</h2><span class="text-xs text-ink-muted"><?= e(plural(count($itens), 'item', 'itens')) ?></span></div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Item</th><th class="text-right">Qtde.</th><th class="text-right">Preço unit.</th><th class="text-right">Desconto</th><th class="text-right">Total</th></tr></thead>
          <tbody>
            <?php foreach ($itens as $i => $it):
                $sob = !(int) $it['controla_estoque'];
                $rItem = $resultado['itens'][(int) $it['id']] ?? null; ?>
              <tr class="align-top">
                <td class="min-w-[260px]">
                  <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                    <span class="tnum"><?= $i + 1 ?>.</span><span class="font-mono"><?= e($it['codigo']) ?></span>
                    <?php if ($sob): ?><span class="badge badge-indigo">Sob encomenda</span><?php endif; ?>
                    <?php if ($it['prazo_dias_uteis']): ?><span><?= (int) $it['prazo_dias_uteis'] ?> dias úteis</span><?php endif; ?>
                  </div>
                  <div class="font-medium text-ink"><?= e($it['descricao']) ?></div>
                  <?php if ($it['especificacao']): ?><p class="mt-1 whitespace-pre-line text-xs leading-relaxed text-ink-muted"><?= e($it['especificacao']) ?></p><?php endif; ?>
                  <?php if ($sob && in_array($st, ['APROVADO', 'FATURADO'], true)): ?>
                    <div class="mt-2 flex flex-wrap items-center gap-2 text-xs" data-op-item="<?= (int) $it['id'] ?>">
                      <?php if (isset($ops[(int) $it['id']])): ?>
                        <span class="badge badge-blue">OP nº <?= e(implode(', ', (array) $ops[(int) $it['id']])) ?></span>
                      <?php elseif (can('producao.editar')): ?>
                        <a class="btn-secondary btn-xs" href="<?= e(url('/producao/ordens/nova?venda_id=' . $id . '&item_id=' . (int) $it['id'])) ?>"><?= icon('wrench', 'h-3.5 w-3.5') ?>Abrir ordem de produção</a>
                      <?php else: ?>
                        <span class="text-ink-faint">Sem ordem de produção</span>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>
                </td>
                <td class="text-right tnum whitespace-nowrap"><?= e(qty($it['quantidade'])) ?> <span class="text-xs text-ink-faint"><?= e($it['unidade']) ?></span></td>
                <td class="whitespace-nowrap text-right tnum"><?= e(money($it['preco_unitario'])) ?></td>
                <td class="text-right tnum text-ink-muted"><?= Dec::cents((string) $it['desconto_valor']) > 0 ? '−' . e(money($it['desconto_valor'])) . '<div class="text-xs">' . e(pct($it['desconto_percentual'])) . '</div>' : '—' ?></td>
                <td class="whitespace-nowrap text-right tnum font-medium text-ink"><?= e(money($it['total'])) ?>
                  <?php if ($resultado !== null): ?><div class="text-xs font-normal text-ink-faint"><?= $rItem && $rItem['margem'] !== null ? 'margem ' . e(pct($rItem['margem'], 1)) : ($sob ? 'custo pendente (produção)' : '') ?></div><?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>

    <section class="card" aria-labelledby="t-pag">
      <div class="card-header">
        <div><h2 class="card-title" id="t-pag"><?= $titulos ? 'Títulos a receber' : 'Cronograma de pagamento' ?></h2>
          <p class="card-subtitle"><?= $titulos ? 'Gerados no faturamento; clique para abrir no financeiro.' : e($v['condicao_pagamento'] ?: 'Sem cronograma: a forma de pagamento é definida no faturamento.') ?></p></div>
      </div>
      <?php if ($titulos): ?>
        <div class="table-wrap"><table class="table">
          <thead><tr><th>Parcela</th><th>Forma</th><th>Vencimento</th><th>Situação</th><th class="text-right">Valor</th><th class="text-right">Recebido</th></tr></thead>
          <tbody>
            <?php foreach ($titulos as $t): ?>
              <tr data-href="<?= e(url('/financeiro/receber/' . (int) $t['id'])) ?>" class="row-link">
                <td class="tnum"><a class="link" href="<?= e(url('/financeiro/receber/' . (int) $t['id'])) ?>"><?= (int) $t['parcela'] ?>/<?= (int) $t['parcelas'] ?></a></td>
                <td><?= e((string) $t['forma']) ?></td>
                <td class="tnum"><?= e(d($t['data_vencimento'])) ?></td>
                <td><?= badge(Status::titulo($t), Status::TITULO) ?></td>
                <td class="text-right tnum"><?= e(money($t['valor_total'])) ?></td>
                <td class="text-right tnum text-ink-muted"><?= e(money($t['valor_liquidado'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php elseif ($marcos): ?>
        <div class="table-wrap"><table class="table">
          <thead><tr><th>Marco</th><th>Forma</th><th>Vencimento previsto</th><th class="text-right">%</th><th class="text-right">Valor</th></tr></thead>
          <tbody>
            <?php foreach ($marcos as $m): ?>
              <tr>
                <td><?= e($m['descricao'] ?: (Vendas::GATILHOS[$m['gatilho']] ?? 'Parcela ' . $m['numero'])) ?></td>
                <td><?= e((string) $m['forma']) ?></td>
                <td class="tnum"><?= e(d($m['vencimento'])) ?></td>
                <td class="text-right tnum"><?= $m['percentual'] !== null ? e(pct($m['percentual'])) : '—' ?></td>
                <td class="text-right tnum"><?= e(money($m['valor'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>

    <section class="card" aria-labelledby="t-hist">
      <div class="card-header"><h2 class="card-title" id="t-hist">Histórico</h2></div>
      <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => Erp\Http\Vendas\FichaController::ROTULOS]) ?></div>
    </section>
  </div>

  <aside class="min-w-0 space-y-6">
    <section class="card">
      <div class="card-header"><h2 class="card-title">Totais</h2></div>
      <dl class="card-body space-y-2 text-sm">
        <div class="flex justify-between"><dt class="text-ink-muted">Subtotal</dt><dd class="tnum"><?= e(money($v['subtotal'])) ?></dd></div>
        <?php if (Dec::cents((string) $v['desconto_itens']) > 0): ?><div class="flex justify-between"><dt class="text-ink-muted">Descontos nos itens</dt><dd class="tnum">−<?= e(money($v['desconto_itens'])) ?></dd></div><?php endif; ?>
        <?php if (Dec::cents((string) $v['desconto']) > 0): ?><div class="flex justify-between"><dt class="text-ink-muted">Desconto geral</dt><dd class="tnum">−<?= e(money($v['desconto'])) ?></dd></div><?php endif; ?>
        <?php if (Dec::cents((string) $v['frete']) > 0): ?><div class="flex justify-between"><dt class="text-ink-muted">Frete</dt><dd class="tnum"><?= e(money($v['frete'])) ?></dd></div><?php endif; ?>
        <div class="divider my-2"></div>
        <div class="flex items-baseline justify-between"><dt class="font-semibold">Total</dt><dd class="text-2xl font-semibold tracking-tight tnum <?= $encerrada ? 'line-through text-ink-muted' : 'text-ink' ?>"><?= e(money($v['total'])) ?></dd></div>
      </dl>
      <?php if ($resultado !== null): ?>
        <dl class="space-y-1.5 border-t border-line px-5 py-4 text-sm">
          <div class="flex justify-between"><dt class="text-ink-muted"><?= $resultado['faturada'] ? 'CMV' : 'Custo estimado' ?></dt><dd class="tnum"><?= e(money($resultado['custo'])) ?></dd></div>
          <div class="flex justify-between"><dt class="text-ink-muted">Impostos</dt><dd class="tnum"><?= e(money($resultado['impostos'])) ?></dd></div>
          <div class="flex justify-between"><dt class="text-ink-muted">Comissão</dt><dd class="tnum"><?= e(money($resultado['comissao'])) ?></dd></div>
          <div class="flex justify-between font-medium"><dt>Margem</dt><dd class="tnum"><?= $resultado['margem'] !== null ? e(pct($resultado['margem'], 1)) : '—' ?></dd></div>
          <?php if ($resultado['pendentes'] > 0): ?><p class="text-xs text-ink-muted"><?= plural((int) $resultado['pendentes'], 'item sob encomenda com custo pendente (produção)', 'itens sob encomenda com custo pendente (produção)') ?>: fora da margem.</p><?php endif; ?>
        </dl>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-header"><h2 class="card-title">Dados</h2></div>
      <dl class="card-body grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
        <div class="col-span-2"><dt class="text-xs text-ink-muted">Cliente</dt>
          <dd class="font-medium"><?php if ($cliente): ?><a class="link" href="<?= e(url('/cadastros/parceiros/' . (int) $cliente['id'])) ?>"><?= e($cliente['nome']) ?></a>
            <div class="text-xs font-normal text-ink-muted"><?= e(implode(' · ', array_filter([doc_fmt((string) $cliente['documento']), $cliente['cidade'] ? $cliente['cidade'] . '/' . $cliente['uf'] : null]))) ?></div>
          <?php else: ?><?= e($v['cliente_nome'] ?: '—') ?> <span class="text-xs text-ink-faint">(não cadastrado)</span><?php endif; ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Vendedor</dt><dd><?= e((string) ($vendedor ?? '—')) ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Tabela</dt><dd><?= e((string) ($tabela ?? 'Padrão')) ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Validade</dt><dd class="tnum <?= $vencida ? 'text-bad' : '' ?>"><?= e(d($v['validade'])) ?: '—' ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Previsão de entrega</dt><dd class="tnum <?= $atrasada ? 'text-bad' : '' ?>"><?= e(d($v['previsao_entrega'])) ?: '—' ?>
          <?php if ($v['prazo_dias_uteis']): ?><div class="text-xs text-ink-muted"><?= (int) $v['prazo_dias_uteis'] ?> dias úteis <?= $v['aprovado_em'] ? 'da aprovação' : 'da emissão' ?></div><?php endif; ?></dd></div>
        <?php if ($v['aprovado_em']): ?><div><dt class="text-xs text-ink-muted">Aprovado em</dt><dd class="tnum"><?= e(dt($v['aprovado_em'])) ?></dd></div><?php endif; ?>
        <?php if ($v['data_faturamento']): ?><div><dt class="text-xs text-ink-muted">Faturado em</dt><dd class="tnum"><?= e(dt($v['data_faturamento'])) ?></dd></div><?php endif; ?>
      </dl>
      <?php if ($v['observacoes'] || $v['observacoes_internas']): ?>
        <div class="space-y-3 border-t border-line px-5 py-4 text-sm">
          <?php if ($v['observacoes']): ?><div><p class="text-xs text-ink-muted">Para o cliente</p><p class="whitespace-pre-line"><?= e($v['observacoes']) ?></p></div><?php endif; ?>
          <?php if ($v['observacoes_internas']): ?><div><p class="text-xs text-ink-muted">Internas</p><p class="whitespace-pre-line text-ink-muted"><?= e($v['observacoes_internas']) ?></p></div><?php endif; ?>
        </div>
      <?php endif; ?>
    </section>

    <?php if ($publico && $st === 'ORCAMENTO'): ?>
      <section class="card">
        <div class="card-header"><h2 class="card-title">Enviar ao cliente</h2></div>
        <div class="card-body space-y-2 text-sm">
          <p class="text-ink-muted">Link para o cliente ver e aprovar a proposta (sem custos nem margens).</p>
          <div class="input-group"><input class="input input-sm" value="<?= e($publico) ?>" readonly aria-label="Link público da proposta" id="link-publico"><button type="button" class="input-addon" data-copy="<?= e($publico) ?>">Copiar</button></div>
          <?php $fone = (string) ($cliente['celular'] ?? $cliente['telefone'] ?? ''); if ($fone !== ''): ?>
            <a class="btn-secondary btn-sm w-full" target="_blank" rel="noopener" href="<?= e(whatsapp_link($fone, 'Olá! Segue a proposta técnica nº ' . $v['numero'] . ': ' . $publico)) ?>">Enviar por WhatsApp</a>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>
  </aside>
</div>

<?php if ($aberta && can('vendas.faturar')) { $this->insert('vendas/_faturar', ['v' => $v, 'formas' => $formas, 'plano' => $planoFaturar]); } ?>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/vendas.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
