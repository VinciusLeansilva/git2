<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info'));
$total = array_sum(array_column($linhas, 'total'));
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat"><div class="stat-label">Clientes que compraram</div><div class="stat-value tnum"><?= count($linhas) ?></div></div>
  <div class="stat"><div class="stat-label">Faturado</div><div class="stat-value tnum"><?= e(money($total)) ?></div></div>
  <div class="stat"><div class="stat-label">Concentração nos 3 maiores</div><div class="stat-value tnum"><?= e(pct(array_sum(array_column(array_slice($linhas, 0, 3), 'participacao')), 1)) ?></div><div class="stat-foot">do faturamento</div></div>
</div>
<div class="card">
  <?php if (!$linhas): ?>
    <?php $this->insert('components/empty', ['icon' => 'building', 'title' => 'Nenhum cliente faturado no período', 'text' => 'Amplie o período.']) ?>
  <?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th class="text-right">#</th><th>Cliente</th><th class="text-right">Pedidos</th><th class="text-right">Faturado</th><th class="text-right">Ticket médio</th><th class="text-right">%</th><th>Último faturamento</th></tr></thead>
      <tbody>
      <?php foreach ($linhas as $i => $c): ?>
        <tr<?= $c['id'] ? ' class="row-link" data-href="' . e(url('/cadastros/parceiros/' . $c['id'])) . '"' : '' ?>>
          <td class="text-right tnum text-ink-muted"><?= $i + 1 ?></td>
          <td><?= $c['id'] ? '<a class="hover:underline" href="' . e(url('/cadastros/parceiros/' . $c['id'])) . '">' . e($c['nome']) . '</a>' : e($c['nome']) ?></td>
          <td class="text-right tnum"><?= $c['qtd'] ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e(money($c['total'])) ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e(money($c['ticket'])) ?></td>
          <td class="text-right tnum"><?= e(pct($c['participacao'], 1)) ?></td>
          <td class="whitespace-nowrap text-sm"><?= e(d($c['ultima'])) ?> <span class="<?= $c['dias'] > 90 ? 'text-warn' : 'text-ink-muted' ?>">(há <?= e(plural($c['dias'], 'dia', 'dias')) ?>)</span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="font-semibold"><td></td><td>Total</td><td class="text-right tnum"><?= array_sum(array_column($linhas, 'qtd')) ?></td><td class="text-right tnum"><?= e(money($total)) ?></td><td></td><td class="text-right tnum">100%</td><td></td></tr></tfoot>
    </table></div>
  <?php endif; ?>
</div>
