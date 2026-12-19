<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$this->insert('relatorios/_filtros', compact('f', 'slug', 'info'));
$h = static fn (int $min): string => sprintf('%d:%02d h', intdiv($min, 60), $min % 60);
$minTotal = array_sum(array_column($recursos, 'minutos'));
?>
<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat"><div class="stat-label">Horas apontadas</div><div class="stat-value tnum"><?= e($h($minTotal)) ?></div><div class="stat-foot"><?= e(plural(count($recursos), 'recurso', 'recursos')) ?></div></div>
  <?php if ($ordens !== null): ?>
    <?php $orc = array_sum(array_column($ordens, 'orcado')); $real = array_sum(array_column($ordens, 'real')); ?>
    <div class="stat"><div class="stat-label">Custo real das OPs abertas no período</div><div class="stat-value tnum"><?= e(money($real)) ?></div><div class="stat-foot tnum">orçado <?= e(money($orc)) ?></div></div>
    <div class="stat"><div class="stat-label">Desvio</div><div class="stat-value tnum <?= $real > $orc ? 'text-bad' : 'text-good' ?>"><?= $real - $orc > 0 ? '+' : '' ?><?= e(money($real - $orc)) ?></div><div class="stat-foot tnum"><?= $orc > 0 ? e(pct(\Erp\Support\Dec::mulDiv($real - $orc, 1_000_000, $orc), 1)) . ' sobre o orçado' : 'sem orçado' ?></div></div>
  <?php else: ?>
    <div class="stat sm:col-span-2"><div class="stat-label">Custos por OP</div><div class="stat-foot">Seu perfil não inclui a permissão de ver custos de produção.</div></div>
  <?php endif; ?>
</div>
<div class="card mb-6 min-w-0">
  <div class="card-header"><h2 class="card-title">Horas por máquina / recurso</h2></div>
  <?php if (!$recursos): ?>
    <?php $this->insert('components/empty', ['icon' => 'clock', 'title' => 'Nenhuma hora apontada no período', 'text' => 'Os apontamentos encerrados das ordens de produção aparecem aqui.']) ?>
  <?php else: ?>
    <div class="card-body"><?php $this->insert('components/bar-chart', ['data' => array_map(static fn (array $r): array => ['label' => $r['codigo'], 'value' => $r['minutos'], 'tip' => $r['nome'] . ': ' . $h($r['minutos'])], $recursos), 'caption' => 'Minutos apontados por recurso', 'format' => 'int', 'height' => 180]) ?></div>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>Recurso</th><th class="text-right">Horas</th><th class="text-right">OPs</th><?php if ($ordens !== null): ?><th class="text-right">Custo</th><?php endif; ?></tr></thead>
      <tbody><?php foreach ($recursos as $r): ?><tr><td><a class="hover:underline" href="<?= e(url('/producao/recursos/' . $r['id'])) ?>"><span class="font-mono text-xs"><?= e($r['codigo']) ?></span> <?= e($r['nome']) ?></a></td><td class="text-right tnum"><?= e($h($r['minutos'])) ?></td><td class="text-right tnum"><?= $r['ordens'] ?></td><?php if ($ordens !== null): ?><td class="whitespace-nowrap text-right tnum"><?= e(money($r['custo'])) ?></td><?php endif; ?></tr><?php endforeach; ?></tbody>
    </table></div>
  <?php endif; ?>
</div>
<?php if ($ordens !== null): ?>
<div class="card min-w-0">
  <div class="card-header"><h2 class="card-title">Custo orçado × real por ordem de produção</h2></div>
  <?php if (!$ordens): ?>
    <?php $this->insert('components/empty', ['icon' => 'kanban', 'title' => 'Nenhuma OP aberta no período', 'text' => 'Ordens canceladas não entram.']) ?>
  <?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>OP</th><th>Cliente</th><th class="text-right">Horas real</th><th class="text-right">Orçado</th><th class="text-right">Real</th><th class="text-right">Desvio</th><th class="text-right">Margem</th></tr></thead>
      <tbody>
      <?php foreach ($ordens as $o): ?>
        <tr class="row-link" data-href="<?= e(url('/producao/ordens/' . $o['id'])) ?>">
          <td><a class="font-medium hover:underline" href="<?= e(url('/producao/ordens/' . $o['id'])) ?>">OP <?= e((string) $o['numero']) ?></a><div class="max-w-xs truncate text-xs text-ink-muted"><?= e((string) $o['descricao']) ?></div></td>
          <td class="text-sm"><?= e((string) $o['cliente']) ?: '—' ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e($h((int) $o['real_minutos'])) ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e(money($o['orcado'])) ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e(money($o['real'])) ?></td>
          <td class="whitespace-nowrap text-right tnum"><span class="badge badge-<?= e((string) ($o['semaforo'][2] ?? 'gray')) ?>" title="<?= e((string) ($o['semaforo'][1] ?? '')) ?>"><?= $o['desvio_pct'] === null ? '—' : ($o['desvio_pct'] > 0 ? '+' : '') . e(pct($o['desvio_pct'], 1)) ?></span></td>
          <td class="whitespace-nowrap text-right tnum"><?= $o['margem'] === null ? '<span class="text-ink-faint">sem preço</span>' : e(money($o['margem'])) . ' <span class="text-xs text-ink-muted">(' . e(pct((int) $o['margem_pct'], 1)) . ')</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</div>
<?php endif; ?>
