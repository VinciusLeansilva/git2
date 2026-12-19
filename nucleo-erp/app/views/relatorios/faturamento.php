<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$extra = '<div><label class="label" for="agrupar">Agrupar por</label><select class="select" id="agrupar" name="agrupar">' . options(['mes' => 'Mês', 'semana' => 'Semana', 'dia' => 'Dia'], $f['agrupar']) . '</select></div>';
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info', 'extra'));
$total = array_sum(array_column($periodos, 'total'));
$qtd = array_sum(array_column($periodos, 'qtd'));
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat"><div class="stat-label">Faturado no período</div><div class="stat-value tnum"><?= e(money($total)) ?></div><div class="stat-foot"><?= e(plural($qtd, 'pedido faturado', 'pedidos faturados')) ?></div></div>
  <div class="stat"><div class="stat-label">Ticket médio</div><div class="stat-value tnum"><?= e(money($qtd ? intdiv($total, $qtd) : 0)) ?></div><div class="stat-foot">por pedido</div></div>
  <div class="stat"><div class="stat-label">Maior fonte de receita</div><div class="stat-value text-lg"><?= e($tipos[0]['nome'] ?? '—') ?></div><div class="stat-foot tnum"><?= $tipos ? e(pct($tipos[0]['participacao'])) . ' do faturado' : '&nbsp;' ?></div></div>
</div>
<?php if (!$periodos): ?>
  <div class="card"><?php $this->insert('components/empty', ['icon' => 'chart', 'title' => 'Nada faturado neste período', 'text' => 'Amplie o período ou confira se os pedidos já foram faturados.']) ?></div>
<?php else: ?>
  <div class="grid gap-6 xl:grid-cols-3">
    <div class="card min-w-0 xl:col-span-2">
      <div class="card-header"><h2 class="card-title">Faturamento por <?= e(['mes' => 'mês', 'semana' => 'semana', 'dia' => 'dia'][$f['agrupar']]) ?></h2></div>
      <div class="card-body"><?php $this->insert('components/bar-chart', ['data' => array_map(static fn (array $p): array => ['label' => $p['rotulo'], 'value' => $p['total'], 'tip' => $p['rotulo'] . ': ' . money($p['total']) . ' em ' . plural($p['qtd'], 'pedido', 'pedidos')], $periodos), 'caption' => 'Faturamento por período', 'format' => 'money']) ?></div>
    </div>
    <div class="card min-w-0">
      <div class="card-header"><h2 class="card-title">Por tipo de fornecimento</h2></div>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Tipo</th><th class="text-right">Faturado</th><th class="text-right">%</th></tr></thead>
        <tbody>
        <?php foreach ($tipos as $t): ?>
          <tr><td><?= e($t['nome']) ?><div class="mt-1 h-1 rounded-full bg-ink/10"><div class="h-1 rounded-full bg-chart-1" style="width: <?= (int) round($t['participacao'] / 10000) ?>%"></div></div></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(money($t['total'])) ?></td><td class="text-right tnum"><?= e(pct($t['participacao'], 1)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr class="font-semibold"><td>Total</td><td class="text-right tnum"><?= e(money(array_sum(array_column($tipos, 'total')))) ?></td><td class="text-right tnum">100%</td></tr></tfoot>
      </table></div>
    </div>
  </div>
  <div class="card mt-6">
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>Período</th><th class="text-right">Pedidos</th><th class="text-right">Faturado</th><th class="text-right">Ticket médio</th></tr></thead>
      <tbody><?php foreach ($periodos as $p): ?><tr><td><?= e($p['rotulo']) ?></td><td class="text-right tnum"><?= (int) $p['qtd'] ?></td><td class="text-right tnum"><?= e(money($p['total'])) ?></td><td class="text-right tnum"><?= e(money(intdiv($p['total'], max(1, $p['qtd'])))) ?></td></tr><?php endforeach; ?></tbody>
      <tfoot><tr class="font-semibold"><td>Total</td><td class="text-right tnum"><?= $qtd ?></td><td class="text-right tnum"><?= e(money($total)) ?></td><td class="text-right tnum"><?= e(money($qtd ? intdiv($total, $qtd) : 0)) ?></td></tr></tfoot>
    </table></div>
  </div>
<?php endif; ?>
