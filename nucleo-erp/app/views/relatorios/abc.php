<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info'));
$cls = ['A' => ['badge-green', 'até 80% do faturado'], 'B' => ['badge-yellow', 'de 80% a 95%'], 'C' => ['badge-gray', 'os últimos 5%']];
$res = [];
foreach (['A', 'B', 'C'] as $k) {
    $sel = array_filter($linhas, static fn (array $l): bool => $l['classe'] === $k);
    $res[$k] = ['qtd' => count($sel), 'total' => array_sum(array_column($sel, 'total')), 'part' => array_sum(array_column($sel, 'participacao'))];
}
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <?php foreach ($res as $k => $r): ?>
    <div class="stat"><div class="stat-label"><span class="badge <?= $cls[$k][0] ?>">Classe <?= $k ?></span> <?= e($cls[$k][1]) ?></div>
      <div class="stat-value tnum"><?= e(money($r['total'])) ?></div><div class="stat-foot tnum"><?= e(plural($r['qtd'], 'item', 'itens')) ?> · <?= e(pct($r['part'], 1)) ?></div></div>
  <?php endforeach; ?>
</div>
<div class="card">
  <?php if (!$linhas): ?>
    <?php $this->insert('components/empty', ['icon' => 'layers', 'title' => 'Nada faturado no período', 'text' => 'A curva aparece quando há pedidos faturados.']) ?>
  <?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>Classe</th><th>Código</th><th>Produto / serviço</th><th class="text-right">Quantidade</th><th class="text-right">Faturado</th><th class="text-right">%</th><th class="text-right">Acumulado</th></tr></thead>
      <tbody>
      <?php foreach ($linhas as $l): ?>
        <tr<?= $l['id'] ? ' class="row-link" data-href="' . e(url('/cadastros/produtos/' . $l['id'])) . '"' : '' ?>>
          <td><span class="badge <?= $cls[$l['classe']][0] ?>"><?= $l['classe'] ?></span></td>
          <td class="whitespace-nowrap font-mono text-xs"><?= e($l['codigo']) ?></td>
          <td><?= e($l['nome']) ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e(\Erp\Support\Dec::format($l['quantidade'], 3, 0, 3)) ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e(money($l['total'])) ?></td>
          <td class="text-right tnum"><?= e(pct($l['participacao'], 2)) ?></td>
          <td class="text-right tnum"><?= e(pct($l['acumulado'], 2)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="font-semibold"><td colspan="4">Total</td><td class="text-right tnum"><?= e(money(array_sum(array_column($linhas, 'total')))) ?></td><td class="text-right tnum"><?= e(pct(array_sum(array_column($linhas, 'participacao')), 2)) ?></td><td></td></tr></tfoot>
    </table></div>
  <?php endif; ?>
</div>
