<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info'));
$nomes = ['5101' => 'Venda de produção do estabelecimento', '6101' => 'Venda de produção (fora do estado)', '5102' => 'Venda de mercadoria de terceiros', '6102' => 'Venda de mercadoria (fora do estado)',
    '5124' => 'Industrialização por encomenda', '6124' => 'Industrialização por encomenda (fora do estado)', '5933' => 'Prestação de serviço (ISS)', '6933' => 'Prestação de serviço (ISS, fora do estado)',
    '5902' => 'Retorno de material para industrialização', '6902' => 'Retorno de material para industrialização (fora do estado)', '5949' => 'Outra saída', '6949' => 'Outra saída (fora do estado)'];
$meses = ['01' => 'jan', '02' => 'fev', '03' => 'mar', '04' => 'abr', '05' => 'mai', '06' => 'jun', '07' => 'jul', '08' => 'ago', '09' => 'set', '10' => 'out', '11' => 'nov', '12' => 'dez'];
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat"><div class="stat-label">NF-e autorizadas</div><div class="stat-value tnum"><?= $n['qtd'] ?></div><div class="stat-foot">no período</div></div>
  <div class="stat"><div class="stat-label">Valor total das notas</div><div class="stat-value tnum"><?= e(money($n['total'])) ?></div><div class="stat-foot tnum">média <?= e(money($n['qtd'] ? intdiv($n['total'], $n['qtd']) : 0)) ?></div></div>
  <div class="stat"><div class="stat-label">Canceladas</div><div class="stat-value tnum <?= $n['canceladas'] ? 'text-warn' : '' ?>"><?= $n['canceladas'] ?></div><div class="stat-foot">não entram nos totais</div></div>
</div>
<?php if ($n['qtd'] === 0): ?>
  <div class="card"><?php $this->insert('components/empty', ['icon' => 'receipt', 'title' => 'Nenhuma NF-e autorizada no período', 'text' => 'As notas aparecem aqui depois de autorizadas pela SEFAZ.', 'action' => can('fiscal.ver') ? '<a class="btn-secondary" href="' . e(url('/fiscal/nfe')) . '">Ver notas fiscais</a>' : '']) ?></div>
<?php else: ?>
  <div class="grid gap-6 xl:grid-cols-2">
    <div class="card min-w-0">
      <div class="card-header"><h2 class="card-title">Por mês de emissão</h2></div>
      <div class="card-body"><?php $this->insert('components/bar-chart', ['data' => array_map(static fn (array $m): array => ['label' => $meses[substr($m['mes'], 5, 2)] . '/' . substr($m['mes'], 2, 2), 'value' => $m['total'], 'tip' => plural($m['qtd'], 'nota', 'notas') . ' · ' . money($m['total'])], $n['meses']), 'caption' => 'Valor das NF-e autorizadas por mês', 'format' => 'money', 'height' => 200]) ?></div>
    </div>
    <div class="card min-w-0">
      <div class="card-header"><h2 class="card-title">Por CFOP</h2></div>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>CFOP</th><th class="text-right">Notas</th><th class="text-right">Valor dos itens</th><th class="text-right">%</th></tr></thead>
        <tbody><?php foreach ($n['cfops'] as $c): ?>
          <tr><td><span class="font-mono"><?= e(substr($c['cfop'], 0, 1) . '.' . substr($c['cfop'], 1)) ?></span><?php if (isset($nomes[$c['cfop']])): ?><div class="text-xs text-ink-muted"><?= e($nomes[$c['cfop']]) ?></div><?php endif; ?></td>
            <td class="text-right tnum"><?= $c['qtd'] ?></td><td class="whitespace-nowrap text-right tnum"><?= e(money($c['total'])) ?></td><td class="text-right tnum"><?= e(pct($c['participacao'], 1)) ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    </div>
  </div>
<?php endif; ?>
