<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Producao\Ordens;

$this->layout('layouts/app', ['title' => $title]);
$acoes = $podeEditar ? '<a class="btn-primary" href="' . e(url('/producao/ordens/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Nova OP</a>' : '';
$ativas = array_sum(array_map(static fn (string $s): int => $contadores[$s], Ordens::ATIVAS));
$abas = ['ativas' => ['Em aberto', $ativas]];
foreach (Ordens::STATUS as $k => [$rot]) {
    $abas[$k] = [$rot, $contadores[$k]];
}
$abas['todas'] = ['Todas', array_sum(array_intersect_key($contadores, Ordens::STATUS))];
$filtrado = $f['q'] !== '' || $f['prazo'] !== '' || $f['prioridade'] !== '' || $f['cliente_id'] > 0;
$prioCor = ['BAIXA' => 'gray', 'NORMAL' => 'blue', 'ALTA' => 'orange', 'URGENTE' => 'red'];
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'O que está em produção, em que etapa e quando vence o prazo.',
    'crumbs' => [['Produção'], ['Ordens']],
    'actions' => $acoes,
]) ?>

<?php if ($contadores['ATRASADAS'] > 0 && $f['prazo'] !== 'atrasadas'): ?>
  <div class="alert alert-warning mb-4" role="status">
    <?= icon('alert', 'h-4 w-4') ?>
    <div><strong><?= e(plural($contadores['ATRASADAS'], 'ordem atrasada', 'ordens atrasadas')) ?>.</strong> <a class="link" href="<?= e(url('/producao', ['prazo' => 'atrasadas', 'status' => 'ativas'])) ?>">Ver atrasadas</a></div>
  </div>
<?php endif; ?>

<div class="card">
  <div class="tabs px-4 pt-2 overflow-x-auto" role="tablist" aria-label="Situação">
    <?php foreach ($abas as $k => [$rot, $n]): ?>
      <a class="tab <?= $f['status'] === $k ? 'tab-active' : '' ?>" href="<?= e(url('/producao', ['status' => $k] + ($f['prazo'] !== '' ? ['prazo' => $f['prazo']] : []))) ?>" role="tab" aria-selected="<?= $f['status'] === $k ? 'true' : 'false' ?>"><?= e($rot) ?> <span class="count"><?= (int) $n ?></span></a>
    <?php endforeach; ?>
  </div>
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-t border-line p-4" role="search" data-autosubmit>
    <input type="hidden" name="status" value="<?= e($f['status']) ?>">
    <?php if ($f['cliente_id'] > 0): ?><input type="hidden" name="cliente_id" value="<?= (int) $f['cliente_id'] ?>"><?php endif; ?>
    <div class="min-w-[220px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Nº da OP, nº do pedido, cliente ou descrição">
    </div>
    <div>
      <label class="label" for="prazo">Prazo</label>
      <select class="select" id="prazo" name="prazo"><?= options(['atrasadas' => 'Atrasadas', 'semana' => 'Vence em 7 dias', 'mes' => 'Vence em 30 dias', 'sem_prazo' => 'Sem prazo'], $f['prazo'], 'Qualquer') ?></select>
    </div>
    <div>
      <label class="label" for="prioridade">Prioridade</label>
      <select class="select" id="prioridade" name="prioridade"><?= options(Ordens::PRIORIDADES, $f['prioridade'], 'Todas') ?></select>
    </div>
    <button class="btn-secondary"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
    <?php if ($filtrado): ?><a class="btn-ghost" href="<?= e(url('/producao', ['status' => $f['status']])) ?>">Limpar</a><?php endif; ?>
    <?php if ($f['cliente_nome'] !== ''): ?><span class="badge badge-blue">Cliente: <?= e($f['cliente_nome']) ?></span><?php endif; ?>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => 'clipboard',
        'title' => $filtrado || $f['status'] !== 'ativas' ? 'Nenhuma ordem com estes filtros' : 'Nenhuma ordem de produção em aberto',
        'text' => $podeEditar ? 'Abra uma OP a partir de um pedido aprovado (botão na tela do pedido) ou crie uma avulsa.' : 'Quando houver ordens abertas, elas aparecem aqui.',
        'action' => $podeEditar ? '<a class="btn-primary" href="' . e(url('/producao/ordens/nova')) . '">Nova OP</a>' : '',
    ]) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr>
          <?= sort_th('OP', 'numero', $lista['sort']) ?>
          <?= sort_th('Cliente e produto', 'cliente', $lista['sort']) ?>
          <?= sort_th('Situação', 'status', $lista['sort']) ?>
          <th>Progresso</th>
          <?= sort_th('Prazo', 'prazo', $lista['sort']) ?>
          <?php if ($verValores): ?><th class="text-right">Valor do pedido</th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <?php
          $dias = Ordens::diasParaPrazo($r['prazo_entrega']);
          $ativa = in_array($r['status'], Ordens::ATIVAS, true);
          $atrasada = $ativa && $dias !== null && $dias < 0;
          $risco = $ativa && !$atrasada && $r['termino_prog'] !== null && $r['prazo_entrega'] !== null && $r['termino_prog'] > $r['prazo_entrega'];
          ?>
          <tr class="row-link" data-href="<?= e(url('/producao/ordens/' . (int) $r['id'])) ?>">
            <td class="whitespace-nowrap">
              <a class="font-semibold text-ink hover:underline tnum" href="<?= e(url('/producao/ordens/' . (int) $r['id'])) ?>">OP <?= (int) $r['numero'] ?></a>
              <div class="text-xs"><span class="badge badge-<?= e($prioCor[$r['prioridade']]) ?>"><?= e(Ordens::PRIORIDADES[$r['prioridade']]) ?></span></div>
            </td>
            <td class="max-w-[380px]">
              <div class="truncate font-medium"><?= e($r['cliente_nome'] ?: 'Produção interna') ?></div>
              <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <span class="truncate"><?= e($r['descricao']) ?></span>
                <?php if ($r['venda_numero']): ?><span>· pedido <?= (int) $r['venda_numero'] ?></span><?php endif; ?>
                <?= demo_badge($r) ?>
              </div>
            </td>
            <td class="whitespace-nowrap"><?= badge($r['status'], Ordens::STATUS) ?></td>
            <td class="min-w-[120px]">
              <div class="flex items-center gap-2">
                <div class="h-1.5 w-20 overflow-hidden rounded-full bg-canvas" role="img" aria-label="<?= (int) $r['progresso'] ?>% concluído"><div class="h-1.5 rounded-full bg-chart-1" style="width: <?= (int) $r['progresso'] ?>%"></div></div>
                <span class="tnum text-xs text-ink-soft"><?= (int) $r['progresso'] ?>%</span>
              </div>
            </td>
            <td class="whitespace-nowrap text-sm">
              <?php if ($r['prazo_entrega']): ?>
                <span class="tnum"><?= e(d($r['prazo_entrega'])) ?></span>
                <?php if ($atrasada): ?><div class="text-xs font-medium text-bad"><?= e(plural(abs((int) $dias), 'dia', 'dias')) ?> de atraso</div>
                <?php elseif ($risco): ?><div class="whitespace-normal text-xs font-medium text-warn"><?= icon('alert', 'inline h-3 w-3') ?> Em risco: termina em <?= e(d($r['termino_prog'])) ?></div>
                <?php elseif ($ativa && $dias !== null): ?><div class="text-xs text-ink-muted"><?= $dias === 0 ? 'vence hoje' : 'faltam ' . e(plural((int) $dias, 'dia', 'dias')) ?></div><?php endif; ?>
              <?php else: ?><span class="text-ink-faint">Sem prazo</span><?php endif; ?>
            </td>
            <?php if ($verValores): ?><td class="whitespace-nowrap text-right tnum"><?= $r['valor_venda'] !== null ? e(money($r['valor_venda'])) : '<span class="text-ink-faint">—</span>' ?></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
