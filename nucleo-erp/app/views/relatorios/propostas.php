<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info'));
$b = [['Ganhas (viraram pedido)', $p['ganhas'], $p['valor_ganho'], 'bg-good', 'text-good'], ['Perdidas', $p['perdidas'], $p['valor_perdido'], 'bg-bad', 'text-bad'], ['Em aberto', $p['abertas'], $p['valor_aberto'], 'bg-ink/30', 'text-ink-muted']];
?>
<?php if ($p['emitidas'] === 0): ?>
  <div class="card"><?php $this->insert('components/empty', ['icon' => 'doc', 'title' => 'Nenhuma proposta técnica emitida no período', 'text' => 'As propostas (orçamentos) aparecem aqui pela data de emissão.', 'action' => !can('vendas.criar') ? '' : '<a class="btn-primary" href="' . e(url('/vendas/nova')) . '">Nova proposta</a>']) ?></div>
<?php else: ?>
  <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <div class="stat"><div class="stat-label">Propostas emitidas</div><div class="stat-value tnum"><?= $p['emitidas'] ?></div><div class="stat-foot tnum"><?= e(money($p['valor'])) ?> orçados</div></div>
    <div class="stat"><div class="stat-label">Taxa de conversão</div><div class="stat-value tnum"><?= e(pct($p['conversao'], 1)) ?></div><div class="stat-foot">ganhas sobre decididas (ganhas + perdidas)</div></div>
    <div class="stat"><div class="stat-label">Valor ganho</div><div class="stat-value tnum text-good"><?= e(money($p['valor_ganho'])) ?></div><div class="stat-foot"><?= e(plural($p['ganhas'], 'proposta', 'propostas')) ?></div></div>
    <div class="stat"><div class="stat-label">Ainda em negociação</div><div class="stat-value tnum"><?= e(money($p['valor_aberto'])) ?></div><div class="stat-foot"><?= e(plural($p['abertas'], 'proposta aberta', 'propostas abertas')) ?></div></div>
  </div>
  <div class="grid gap-6 lg:grid-cols-2">
    <div class="card min-w-0">
      <div class="card-header"><h2 class="card-title">Funil das propostas</h2></div>
      <div class="card-body space-y-4">
        <?php foreach ($b as [$rot, $q, $v, $bg, $tx]): $w = $p['emitidas'] ? (int) round($q * 100 / $p['emitidas']) : 0; ?>
          <div>
            <div class="mb-1 flex justify-between gap-2 text-sm"><span><?= e($rot) ?></span><span class="tnum <?= $tx ?>"><?= $q ?> · <?= e(money($v)) ?></span></div>
            <div class="h-2 rounded-full bg-ink/10"><div class="h-2 rounded-full <?= $bg ?>" style="width: <?= $w ?>%"></div></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="card min-w-0">
      <div class="card-header"><h2 class="card-title">Por que perdemos</h2></div>
      <?php if (!$p['motivos']): ?>
        <div class="card-body text-sm text-ink-muted">Nenhuma proposta perdida no período.</div>
      <?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
          <thead><tr><th>Motivo</th><th class="text-right">Propostas</th><th class="text-right">Valor</th></tr></thead>
          <tbody><?php foreach ($p['motivos'] as $m): ?><tr><td><?= e($m['motivo']) ?></td><td class="text-right tnum"><?= $m['qtd'] ?></td><td class="whitespace-nowrap text-right tnum"><?= e(money($m['valor'])) ?></td></tr><?php endforeach; ?></tbody>
        </table></div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
