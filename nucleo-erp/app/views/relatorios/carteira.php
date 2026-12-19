<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$semPeriodo = true;
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info', 'semPeriodo'));
$rot = ['atrasado' => ['Atrasados', 'text-bad'], '0-7' => ['Entregar em até 7 dias', 'text-warn'], '8-30' => ['De 8 a 30 dias', ''], '31+' => ['Mais de 30 dias', ''], 'sem_prazo' => ['Sem previsão de entrega', 'text-ink-muted']];
$total = array_sum(array_column($faixas, 'total'));
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3 xl:grid-cols-6">
  <div class="stat"><div class="stat-label">Carteira total</div><div class="stat-value tnum"><?= e(money($total)) ?></div><div class="stat-foot"><?= e(plural(count($pedidos), 'pedido', 'pedidos')) ?></div></div>
  <?php foreach ($faixas as $k => $x): ?>
    <div class="stat"><div class="stat-label"><?= e($rot[$k][0]) ?></div><div class="stat-value tnum text-lg <?= $rot[$k][1] ?>"><?= e(money($x['total'])) ?></div><div class="stat-foot"><?= e(plural($x['qtd'], 'pedido', 'pedidos')) ?></div></div>
  <?php endforeach; ?>
</div>
<div class="card">
  <?php if (!$pedidos): ?>
    <?php $this->insert('components/empty', ['icon' => 'clipboard', 'title' => 'Carteira vazia', 'text' => 'Nenhum pedido aprovado aguardando faturamento.']) ?>
  <?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>Pedido</th><th>Cliente</th><th>Vendedor</th><th>Aprovado em</th><th>Entrega prevista</th><th class="text-right">Valor</th></tr></thead>
      <tbody>
      <?php foreach ($pedidos as $v): ?>
        <tr class="row-link" data-href="<?= e(url('/vendas/' . $v['id'])) ?>">
          <td class="whitespace-nowrap"><a class="font-medium hover:underline" href="<?= e(url('/vendas/' . $v['id'])) ?>">Nº <?= e((string) $v['numero']) ?></a></td>
          <td><?= e((string) $v['cliente']) ?></td>
          <td class="text-sm"><?= e((string) ($v['vendedor'] ?? '—')) ?></td>
          <td class="whitespace-nowrap text-sm"><?= e(d($v['aprovado_em'] ? substr((string) $v['aprovado_em'], 0, 10) : null)) ?: '—' ?></td>
          <td class="whitespace-nowrap text-sm">
            <?php if ($v['dias'] === null): ?><span class="text-ink-muted">sem previsão</span>
            <?php else: ?><?= e(d($v['previsao_entrega'])) ?>
              <span class="badge <?= $v['dias'] < 0 ? 'badge-red' : ($v['dias'] <= 7 ? 'badge-yellow' : 'badge-gray') ?>"><?= $v['dias'] < 0 ? e(plural(-$v['dias'], 'dia', 'dias')) . ' de atraso' : ($v['dias'] === 0 ? 'hoje' : 'em ' . e(plural($v['dias'], 'dia', 'dias'))) ?></span>
            <?php endif; ?>
          </td>
          <td class="whitespace-nowrap text-right tnum"><?= e(money($v['total'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="font-semibold"><td colspan="5">Total</td><td class="text-right tnum"><?= e(money($total)) ?></td></tr></tfoot>
    </table></div>
  <?php endif; ?>
</div>
