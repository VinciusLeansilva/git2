<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$semPeriodo = true;
$extra = '<div><span class="label">Títulos</span><div class="segmented" role="group" aria-label="Tipo de título">'
    . '<a class="' . ($f['tipo'] === 'RECEBER' ? 'is-active' : '') . '" href="' . e(url('/relatorios/aging', ['tipo' => 'RECEBER'])) . '"' . ($f['tipo'] === 'RECEBER' ? ' aria-current="true"' : '') . '>A receber</a>'
    . '<a class="' . ($f['tipo'] === 'PAGAR' ? 'is-active' : '') . '" href="' . e(url('/relatorios/aging', ['tipo' => 'PAGAR'])) . '"' . ($f['tipo'] === 'PAGAR' ? ' aria-current="true"' : '') . '>A pagar</a></div></div>';
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info', 'semPeriodo', 'extra'));
$rot = ['a_vencer' => 'A vencer', '0-30' => 'Vencido até 30 dias', '31-60' => '31 a 60 dias', '61-90' => '61 a 90 dias', '90+' => 'Mais de 90 dias'];
$vencido = $a['total'] - $a['faixas']['a_vencer'];
$quem = $f['tipo'] === 'RECEBER' ? 'Cliente' : 'Fornecedor';
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat"><div class="stat-label">Em aberto <?= $f['tipo'] === 'RECEBER' ? 'a receber' : 'a pagar' ?></div><div class="stat-value tnum"><?= e(money($a['total'])) ?></div><div class="stat-foot"><?= e(plural($a['qtd'], 'título', 'títulos')) ?></div></div>
  <div class="stat"><div class="stat-label">Vencido</div><div class="stat-value tnum <?= $vencido > 0 ? 'text-bad' : '' ?>"><?= e(money($vencido)) ?></div><div class="stat-foot tnum"><?= $a['total'] > 0 ? e(pct(\Erp\Support\Dec::mulDiv($vencido, 1_000_000, $a['total']), 1)) . ' do saldo' : '&nbsp;' ?></div></div>
  <div class="stat"><div class="stat-label">Vencido há mais de 90 dias</div><div class="stat-value tnum <?= $a['faixas']['90+'] > 0 ? 'text-bad' : '' ?>"><?= e(money($a['faixas']['90+'])) ?></div><div class="stat-foot">risco de perda</div></div>
</div>
<?php if ($a['total'] === 0): ?>
  <div class="card"><?php $this->insert('components/empty', ['icon' => 'cash', 'title' => 'Nenhum título em aberto', 'text' => $f['tipo'] === 'RECEBER' ? 'Tudo recebido — nada a cobrar hoje.' : 'Nenhuma conta a pagar pendente.']) ?></div>
<?php else: ?>
  <div class="card mb-6 min-w-0">
    <div class="card-body"><?php $this->insert('components/bar-chart', ['data' => array_map(static fn (string $k): array => ['label' => $rot[$k], 'value' => $a['faixas'][$k]], array_keys($rot)), 'caption' => 'Saldo em aberto por faixa de vencimento', 'format' => 'money', 'height' => 180]) ?></div>
  </div>
  <div class="card">
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th><?= $quem ?></th><?php foreach ($rot as $r): ?><th class="text-right"><?= e($r) ?></th><?php endforeach; ?><th class="text-right">Total</th></tr></thead>
      <tbody>
      <?php foreach ($a['parceiros'] as $p): ?>
        <tr>
          <td><?= $p['id'] ? '<a class="hover:underline" href="' . e(url('/cadastros/parceiros/' . $p['id'])) . '">' . e($p['nome']) . '</a>' : e($p['nome']) ?> <span class="text-xs text-ink-muted">(<?= $p['qtd'] ?>)</span></td>
          <?php foreach (array_keys($rot) as $k): ?><td class="whitespace-nowrap text-right tnum <?= $p['faixas'][$k] === 0 ? 'text-ink-faint' : ($k === '90+' || $k === '61-90' ? 'text-bad' : '') ?>"><?= $p['faixas'][$k] === 0 ? '—' : e(money($p['faixas'][$k])) ?></td><?php endforeach; ?>
          <td class="whitespace-nowrap text-right font-medium tnum"><?= e(money($p['total'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="font-semibold"><td>Total</td><?php foreach (array_keys($rot) as $k): ?><td class="whitespace-nowrap text-right tnum"><?= e(money($a['faixas'][$k])) ?></td><?php endforeach; ?><td class="whitespace-nowrap text-right tnum"><?= e(money($a['total'])) ?></td></tr></tfoot>
    </table></div>
  </div>
<?php endif; ?>
