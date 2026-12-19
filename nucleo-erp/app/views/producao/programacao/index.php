<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Calendario;
use Erp\Domain\Producao\Fmt;
use Erp\Domain\Producao\Ordens;

$this->layout('layouts/app', ['title' => $title]);
$dias = [];
for ($i = 0; $i < 7; $i++) {
    $dias[] = Calendario::somar($segunda, $i);
}
$hoje = date('Y-m-d');
$ant = Calendario::somar($segunda, -7);
$prox = Calendario::somar($segunda, 7);
$acoes = '<a class="btn-secondary" href="' . e(url('/producao/programacao', ['semana' => $ant])) . '" aria-label="Semana anterior">' . icon('chevron-left', 'h-4 w-4') . '</a>'
    . '<a class="btn-secondary" href="' . e(url('/producao/programacao')) . '">Hoje</a>'
    . '<a class="btn-secondary" href="' . e(url('/producao/programacao', ['semana' => $prox])) . '" aria-label="Próxima semana">' . icon('chevron-right', 'h-4 w-4') . '</a>';
$cores = ['PLANEJADA' => 'bg-gray-200 text-ink', 'LIBERADA' => 'bg-brand-100 text-brand-800', 'EM_PRODUCAO' => 'bg-indigo-100 text-indigo-900', 'PAUSADA' => 'bg-yellow-100 text-yellow-900', 'EM_TRY_OUT' => 'bg-purple-100 text-purple-900'];
$totalCarga = ['p' => array_sum(array_column($carga, 'programado')), 'c' => array_sum(array_column($carga, 'capacidade'))];
$nSobre = count(array_filter($carga, static fn (array $c): bool => $c['sobrecarga']));
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'Semana de ' . d($segunda) . ' a ' . d($domingo) . ($totalCarga['c'] > 0 ? ' · ocupação geral ' . (int) round($totalCarga['p'] * 100 / $totalCarga['c']) . '%' : ''),
    'crumbs' => [['Produção'], ['Programação e carga']],
    'actions' => $acoes,
]) ?>

<?php if ($nSobre > 0): ?>
  <div class="alert alert-warning mb-4" role="status"><?= icon('alert', 'h-4 w-4') ?><div><strong><?= e(plural($nSobre, 'máquina com sobrecarga', 'máquinas com sobrecarga')) ?></strong> nesta semana: há mais horas programadas do que a capacidade. Reprograme etapas para outro dia ou recurso.</div></div>
<?php endif; ?>

<div class="card mb-6" data-gantt data-mover-url="<?= e(url('/producao/etapas/__id__/mover')) ?>" data-pode-editar="<?= $podeEditar ? '1' : '0' ?>">
  <div class="card-header">
    <div><h2 class="card-title">Grade da semana</h2><p class="card-subtitle"><?= $podeEditar ? 'Arraste uma etapa para outro dia ou máquina, ou use "Mover para…" na tabela abaixo.' : 'Etapas programadas por máquina.' ?></p></div>
    <div class="flex flex-wrap gap-3 text-xs text-ink-soft" aria-label="Legenda">
      <?php foreach (['LIBERADA' => 'Liberada', 'EM_PRODUCAO' => 'Em produção', 'EM_TRY_OUT' => 'Try-out', 'PAUSADA' => 'Pausada', 'PLANEJADA' => 'Planejada'] as $k => $rot): ?>
        <span class="inline-flex items-center gap-1"><span class="inline-block h-3 w-3 rounded-sm <?= e(explode(' ', $cores[$k])[0]) ?> ring-1 ring-line"></span><?= e($rot) ?></span>
      <?php endforeach; ?>
      <span class="inline-flex items-center gap-1 text-bad"><?= icon('alert', 'h-3 w-3') ?>Passa do prazo</span>
    </div>
  </div>
  <div class="overflow-x-auto scrollbar-thin">
    <div class="min-w-[860px]">
      <div class="grid border-b border-line bg-canvas text-xs font-medium text-ink-muted" style="grid-template-columns: 190px repeat(7, minmax(100px, 1fr))">
        <div class="px-3 py-2">Máquina / posto</div>
        <?php foreach ($dias as $d): ?>
          <div class="px-2 py-2 text-center <?= $d === $hoje ? 'font-semibold text-brand-700' : '' ?>"><?= e(Calendario::DIAS[(int) date('N', strtotime($d . ' 12:00'))]) ?> <span class="tnum"><?= e(date('d/m', strtotime($d))) ?></span></div>
        <?php endforeach; ?>
      </div>
      <?php foreach ($recursos as $r):
        $rid = (int) $r['id'];
        $linhas = $porRecurso[$rid] ?? [];
        $lanes = [];
        $pos = [];
        foreach ($linhas as $e) {
            $ini = max(0, Calendario::diferencaDias($segunda, (string) $e['inicio_prog']));
            $fim = min(6, Calendario::diferencaDias($segunda, (string) $e['fim_prog']));
            $lane = 0;
            while (isset($lanes[$lane]) && $lanes[$lane] >= $ini) {
                $lane++;
            }
            $lanes[$lane] = $fim;
            $pos[] = [$e, $ini, $fim, $lane];
        }
        $nl = max(1, count($lanes));
        $c = $carga[$rid] ?? null;
        ?>
        <div class="grid border-b border-line" style="grid-template-columns: 190px repeat(7, minmax(100px, 1fr)); grid-auto-rows: minmax(34px, auto)" data-gantt-row data-recurso="<?= $rid ?>">
          <div class="border-r border-line px-3 py-2" style="grid-row: 1 / span <?= $nl ?>">
            <a class="block truncate text-sm font-medium text-ink hover:underline" href="<?= e(url('/producao/recursos/' . $rid)) ?>"><?= e($r['codigo']) ?></a>
            <div class="truncate text-xs text-ink-muted"><?= e($r['nome']) ?></div>
            <?php if ($r['indisponivel']): ?><div class="mt-1 text-xs font-medium text-warn"><?= icon('wrench', 'inline h-3 w-3') ?> <?= e(ucfirst($r['indisponivel'])) ?></div>
            <?php elseif ($c): ?><div class="mt-1 text-xs tnum <?= $c['sobrecarga'] ? 'font-semibold text-bad' : 'text-ink-soft' ?>"><?= (int) $c['pct'] ?>%<?= $c['sobrecarga'] ? ' · sobrecarga' : '' ?></div><?php endif; ?>
          </div>
          <?php foreach ($dias as $i => $d):
            $util = Calendario::trabalha($d, (string) $r['dias_trabalho']);
            $min = $c['dias'][$d] ?? 0;
            $sobre = $util && $min > (int) $r['capacidade_min_dia']; ?>
            <div class="border-r border-line/60 <?= $util ? ($d === $hoje ? 'bg-brand-50/40' : '') : 'bg-canvas' ?> <?= $sobre ? 'bg-red-50' : '' ?>" data-dia="<?= e($d) ?>" style="grid-column: <?= $i + 2 ?>; grid-row: 1 / span <?= $nl ?>">
              <?php if ($min > 0): ?><div class="px-1 pt-0.5 text-right text-[10px] tnum <?= $sobre ? 'font-semibold text-bad' : 'text-ink-faint' ?>"><?= e(Fmt::horas($min)) ?></div><?php endif; ?>
            </div>
          <?php endforeach; ?>
          <?php foreach ($pos as [$e, $ini, $fim, $lane]):
            $atraso = $e['prazo_entrega'] !== null && $e['fim_prog'] > $e['prazo_entrega'];
            $tit = sprintf('OP %d · %s · %s a %s · %s%s', $e['numero'], $e['operacao'], date('d/m', strtotime($e['inicio_prog'])), date('d/m', strtotime($e['fim_prog'])), Ordens::STATUS[$e['ordem_status']][0], $atraso ? ' · termina depois do prazo da OP' : ''); ?>
            <a href="<?= e(url('/producao/ordens/' . (int) $e['ordem_id'])) ?>" class="relative z-10 mx-0.5 my-0.5 flex min-w-0 items-center gap-1 overflow-hidden rounded px-1.5 py-1 text-[11px] leading-tight <?= e($cores[$e['ordem_status']] ?? 'bg-gray-200') ?> ring-1 ring-inset <?= $atraso ? 'ring-bad' : 'ring-black/10' ?>"
               style="grid-column: <?= $ini + 2 ?> / <?= $fim + 3 ?>; grid-row: <?= $lane + 1 ?>" title="<?= e($tit) ?>" aria-label="<?= e($tit) ?>"
               <?= $podeEditar ? 'draggable="true"' : '' ?> data-etapa="<?= (int) $e['id'] ?>" data-inicio="<?= e($e['inicio_prog']) ?>">
              <?php if ($atraso): ?><span class="shrink-0 text-bad"><?= icon('alert', 'h-3 w-3') ?></span><?php endif; ?>
              <span class="truncate font-semibold tnum">OP <?= (int) $e['numero'] ?></span><span class="truncate"><?= e($e['operacao']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
      <?php if (!$recursos): ?><p class="p-6 text-sm text-ink-muted">Cadastre máquinas e postos em <a class="link" href="<?= e(url('/producao/recursos')) ?>">Máquinas e recursos</a> para programar a produção.</p><?php endif; ?>
    </div>
  </div>
</div>

<div class="mb-6 grid gap-6 lg:grid-cols-2">
  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Carga por máquina</h2><p class="card-subtitle">Horas programadas (o que falta fazer) × capacidade da semana.</p></div></div>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>Recurso</th><th class="text-right">Programado</th><th class="text-right">Capacidade</th><th>Ocupação</th></tr></thead>
      <tbody>
      <?php foreach ($recursos as $r): $c = $carga[(int) $r['id']] ?? null; if (!$c) { continue; } ?>
        <tr>
          <td class="whitespace-nowrap" title="<?= e($r['nome']) ?>"><span class="font-medium"><?= e($r['codigo']) ?></span> <span class="hidden text-xs text-ink-muted xl:inline"><?= e(mb_strimwidth($r['nome'], 0, 24, '…')) ?></span></td>
          <td class="text-right tnum"><?= e(Fmt::horas($c['programado'])) ?></td><td class="text-right tnum"><?= e(Fmt::horas($c['capacidade'])) ?></td>
          <td class="min-w-[150px]">
            <div class="flex items-center gap-2">
              <div class="h-2 w-24 overflow-hidden rounded-full bg-canvas" role="img" aria-label="<?= (int) $c['pct'] ?>% de ocupação"><div class="h-2 rounded-full <?= $c['sobrecarga'] ? 'bg-bad' : ($c['pct'] >= 85 ? 'bg-warn' : 'bg-chart-1') ?>" style="width: <?= min(100, (int) $c['pct']) ?>%"></div></div>
              <span class="tnum text-xs <?= $c['sobrecarga'] ? 'font-semibold text-bad' : '' ?>"><?= (int) $c['pct'] ?>%</span>
              <?php if ($c['sobrecarga']): ?><span class="badge badge-red"><?= icon('alert', 'h-3 w-3') ?>Sobrecarga</span><?php elseif ($c['pct'] >= 85): ?><span class="badge badge-yellow">Quase cheia</span><?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>

  <div class="space-y-6">
    <div class="card">
      <div class="card-header"><div><h2 class="card-title">Em risco</h2><p class="card-subtitle">O término programado passa do prazo de entrega.</p></div><span class="badge badge-yellow"><?= count($risco['risco']) ?></span></div>
      <?php if (!$risco['risco']): ?><p class="p-4 text-sm text-ink-muted">Nenhuma OP em risco: todas terminam dentro do prazo.</p>
      <?php else: ?><ul class="divide-y divide-line">
        <?php foreach ($risco['risco'] as $r): ?>
          <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm">
            <a class="link font-medium" href="<?= e(url('/producao/ordens/' . (int) $r['id'])) ?>">OP <?= (int) $r['numero'] ?></a>
            <span class="min-w-0 flex-1 truncate text-ink-soft"><?= e($r['cliente_nome'] ?: $r['descricao']) ?></span>
            <span class="tnum text-warn"><?= icon('alert', 'inline h-3.5 w-3.5') ?> termina <?= e(d($r['termino'])) ?>, prazo <?= e(d($r['prazo_entrega'])) ?> (<?= (int) $r['dias'] ?> d depois)</span>
          </li>
        <?php endforeach; ?></ul><?php endif; ?>
    </div>
    <div class="card">
      <div class="card-header"><div><h2 class="card-title">Atrasadas</h2><p class="card-subtitle">Prazo vencido e a OP ainda não foi concluída.</p></div><span class="badge badge-red"><?= count($risco['atrasadas']) ?></span></div>
      <?php if (!$risco['atrasadas']): ?><p class="p-4 text-sm text-ink-muted">Nenhuma OP atrasada.</p>
      <?php else: ?><ul class="divide-y divide-line">
        <?php foreach ($risco['atrasadas'] as $r): ?>
          <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm">
            <a class="link font-medium" href="<?= e(url('/producao/ordens/' . (int) $r['id'])) ?>">OP <?= (int) $r['numero'] ?></a>
            <span class="min-w-0 flex-1 truncate text-ink-soft"><?= e($r['cliente_nome'] ?: $r['descricao']) ?></span>
            <span class="tnum font-medium text-bad"><?= icon('x-circle', 'inline h-3.5 w-3.5') ?> <?= e(plural((int) $r['dias'], 'dia', 'dias')) ?> de atraso (prazo <?= e(d($r['prazo_entrega'])) ?>)</span>
          </li>
        <?php endforeach; ?></ul><?php endif; ?>
    </div>
  </div>
</div>

<?php $todas = []; foreach ($porRecurso as $lista) { foreach ($lista as $e) { $todas[] = $e; } } ?>
<div class="card">
  <div class="card-header"><div><h2 class="card-title">Etapas programadas na semana</h2><p class="card-subtitle">Mesma informação da grade, em tabela, com reprogramação por formulário.</p></div></div>
  <?php if (!$todas): ?><p class="p-4 text-sm text-ink-muted">Nenhuma etapa programada nesta semana.</p>
  <?php else: ?>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th>OP</th><th>Operação</th><th>Recurso</th><th>Programado</th><th class="text-right">Falta</th><th>Situação</th><?php if ($podeEditar): ?><th>Mover para…</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($todas as $e): $rec = null; foreach ($todosRecursos as $x) { if ((int) $x['id'] === (int) $e['recurso_id']) { $rec = $x; } } ?>
        <tr>
          <td class="whitespace-nowrap"><a class="link font-medium" href="<?= e(url('/producao/ordens/' . (int) $e['ordem_id'])) ?>">OP <?= (int) $e['numero'] ?></a></td>
          <td><?= e($e['operacao']) ?></td><td><?= e($rec['codigo'] ?? '—') ?></td>
          <td class="whitespace-nowrap tnum"><?= e(d($e['inicio_prog'])) ?> a <?= e(d($e['fim_prog'])) ?></td>
          <td class="whitespace-nowrap text-right tnum"><?= e(Fmt::horas(max(0, (int) $e['minutos_previstos'] - (int) $e['minutos_apontados']))) ?></td>
          <td><?= badge($e['ordem_status'], Ordens::STATUS) ?></td>
          <?php if ($podeEditar): ?>
            <td>
              <form method="post" action="<?= e(url('/producao/etapas/' . (int) $e['id'] . '/mover')) ?>" class="flex flex-wrap items-center gap-1" data-once>
                <?= csrf_field() ?>
                <label class="sr-only" for="mv_d<?= (int) $e['id'] ?>">Nova data de início</label>
                <input type="date" class="input input-sm w-36" id="mv_d<?= (int) $e['id'] ?>" name="inicio" value="<?= e(max($e['inicio_prog'], $hoje)) ?>" min="<?= e($hoje) ?>">
                <label class="sr-only" for="mv_r<?= (int) $e['id'] ?>">Novo recurso</label>
                <select class="select input-sm w-40" id="mv_r<?= (int) $e['id'] ?>" name="recurso_id">
                  <?php foreach ($todosRecursos as $x): if ($x['tipo'] === 'TERCEIRO' && (int) $x['id'] !== (int) $e['recurso_id']) { continue; } ?>
                    <option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === (int) $e['recurso_id'] ? ' selected' : '' ?><?= $x['indisponivel'] && (int) $x['id'] !== (int) $e['recurso_id'] ? ' disabled' : '' ?>><?= e($x['codigo']) ?></option>
                  <?php endforeach; ?>
                </select>
                <button class="btn-secondary btn-xs">Mover</button>
              </form>
            </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/producao.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
