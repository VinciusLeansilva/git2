<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info'));
?>
<div class="card">
  <?php if (!$linhas): ?>
    <?php $this->insert('components/empty', ['icon' => 'chart', 'title' => 'Nada faturado no período', 'text' => 'Amplie o período.']) ?>
  <?php else: ?>
    <div class="card-body"><?php $this->insert('components/bar-chart', ['data' => array_map(static fn (array $l): array => ['label' => $l['nome'], 'value' => $l['total']], $linhas), 'caption' => 'Faturamento por vendedor', 'format' => 'money', 'height' => 180]) ?></div>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>Vendedor</th><th class="text-right">Pedidos</th><th class="text-right">Faturado</th><th class="text-right">Ticket médio</th><th class="text-right">%</th><th class="text-right">Comissão</th></tr></thead>
      <tbody><?php foreach ($linhas as $l): ?><tr><td><?= e($l['nome']) ?></td><td class="text-right tnum"><?= $l['qtd'] ?></td><td class="whitespace-nowrap text-right tnum"><?= e(money($l['total'])) ?></td><td class="whitespace-nowrap text-right tnum"><?= e(money($l['ticket'])) ?></td><td class="text-right tnum"><?= e(pct($l['participacao'], 1)) ?></td><td class="whitespace-nowrap text-right tnum"><?= e(money($l['comissao'])) ?></td></tr><?php endforeach; ?></tbody>
      <tfoot><tr class="font-semibold"><td>Total</td><td class="text-right tnum"><?= array_sum(array_column($linhas, 'qtd')) ?></td><td class="text-right tnum"><?= e(money(array_sum(array_column($linhas, 'total')))) ?></td><td></td><td class="text-right tnum">100%</td><td class="text-right tnum"><?= e(money(array_sum(array_column($linhas, 'comissao')))) ?></td></tr></tfoot>
    </table></div>
  <?php endif; ?>
</div>
