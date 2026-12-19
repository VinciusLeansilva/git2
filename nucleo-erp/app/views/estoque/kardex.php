<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Estoque;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$pid = (int) $p['id'];
$c4 = static fn (string|int|null $v): string => Dec::format(is_int($v) ? $v : Dec::e4((string) $v), 4, 2, 4);
$acoes = '<a class="btn-secondary" href="' . e(url('/estoque/produtos/' . $pid . '/kardex.csv' . qs(['page' => null]))) . '">' . icon('download', 'h-4 w-4') . 'Exportar kardex</a>';
if ($podeComprar) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/compras/nova?produtos=' . $pid)) . '">' . icon('cart', 'h-4 w-4') . 'Comprar</a>';
}
$min = Dec::milli((string) $p['estoque_minimo']);
$abaixo = $min > 0 && $disponivel <= $min;
$filtrando = $f['deposito_id'] || $f['origem'] !== '' || $f['de'] !== '' || $f['ate'] !== '';
$un = (string) $p['unidade'];
?>
<?php $this->insert('components/page-header', [
    'title' => $p['codigo'] . ' — ' . $p['nome'],
    'desc' => implode(' · ', array_filter([$p['categoria'], 'unidade ' . $un, $p['localizacao'] ? 'local ' . $p['localizacao'] : null])),
    'crumbs' => [['Estoque', '/estoque'], [$p['codigo']]],
    'actions' => $acoes,
]) ?>

<?php if (!(int) $p['controla_estoque'] || $p['tipo'] !== 'PRODUTO'): ?>
  <div class="alert alert-info mb-6" role="status"><?= icon('info', 'h-5 w-5 shrink-0') ?><p>Este item não controla estoque (serviço ou sob encomenda): o kardex mostra só movimentos antigos, se houver.</p></div>
<?php endif; ?>

<div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
  <div class="stat card card-body">
    <span class="stat-label">Saldo</span>
    <span class="stat-value tnum <?= $tot['quantidade'] < 0 ? 'money-neg' : '' ?>"><?= e(qty($tot['quantidade'])) ?> <span class="text-base font-normal text-ink-muted"><?= e($un) ?></span></span>
    <span class="stat-foot"><?= $tot['reservado'] ? e(qty($tot['reservado'])) . ' reservado · ' : '' ?><?= e(qty($disponivel)) ?> disponível</span>
  </div>
  <div class="stat card card-body">
    <span class="stat-label">Mínimo / máximo</span>
    <span class="stat-value tnum <?= $abaixo ? 'text-amber-700' : '' ?>"><?= $min ? e(qty($min)) : '—' ?> <span class="text-base font-normal text-ink-muted">/ <?= $p['estoque_maximo'] !== null ? e(qty($p['estoque_maximo'])) : '—' ?></span></span>
    <span class="stat-foot"><?= $abaixo ? 'abaixo do ponto de reposição' : ($min ? 'acima do mínimo' : 'sem mínimo definido') ?></span>
  </div>
  <div class="stat card card-body">
    <span class="stat-label">Consumo 90 dias</span>
    <span class="stat-value tnum"><?= $consumo ? e(qty($consumo)) : '—' ?></span>
    <span class="stat-foot"><?= $cobertura === null ? 'sem saídas no período' : 'cobre ' . e(plural($cobertura, 'dia', 'dias')) ?></span>
  </div>
  <div class="stat card card-body">
    <span class="stat-label">Custo médio · valor</span>
    <?php if ($verCustos): ?>
      <span class="stat-value tnum"><?= $tot['quantidade'] > 0 ? 'R$ ' . e($c4(Dec::mulDiv($tot['valor'], 100_000, $tot['quantidade']))) : '—' ?></span>
      <span class="stat-foot"><?= e(money($tot['valor'])) ?> em estoque</span>
    <?php else: ?>
      <span class="stat-value text-ink-muted"><?= icon('lock', 'h-5 w-5') ?></span><span class="stat-foot">visível com permissão de custos</span>
    <?php endif; ?>
  </div>
</div>

<?php if (count($saldos) > 1): ?>
  <div class="card mb-6">
    <div class="card-header"><h2 class="card-title">Por depósito</h2></div>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr><th>Depósito</th><th class="text-right">Saldo</th><th class="text-right">Reservado</th><?php if ($verCustos): ?><th class="text-right">Custo médio</th><?php endif; ?><th>Última entrada</th><th>Última saída</th></tr></thead>
        <tbody>
        <?php foreach ($saldos as $s): ?>
          <tr>
            <td><?= e($s['deposito_nome']) ?></td>
            <td class="tnum text-right"><?= e(qty($s['quantidade'])) ?></td>
            <td class="tnum text-right"><?= e(qty($s['reservado'])) ?></td>
            <?php if ($verCustos): ?><td class="tnum text-right"><?= e($c4($s['custo_medio'])) ?></td><?php endif; ?>
            <td class="text-sm"><?= e(dt($s['ultima_entrada_em'])) ?: '—' ?></td>
            <td class="text-sm"><?= e(dt($s['ultima_saida_em'])) ?: '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<div class="card">
  <div class="card-header flex flex-wrap items-end justify-between gap-3">
    <h2 class="card-title">Kardex <span class="text-sm font-normal text-ink-muted">(<?= (int) $lista['total'] ?> <?= $lista['total'] === 1 ? 'movimento' : 'movimentos' ?>)</span></h2>
    <form method="get" class="flex flex-wrap items-end gap-2" data-autosubmit>
      <?php if (count($depositos) > 1): ?>
        <select name="deposito_id" class="select input-sm" aria-label="Depósito"><?= options($depositos, $f['deposito_id'] ?: null, 'Todos os depósitos') ?></select>
      <?php endif; ?>
      <select name="origem" class="select input-sm" aria-label="Origem"><?= options($origens, $f['origem'], 'Todas as origens') ?></select>
      <input type="date" name="de" value="<?= e($f['de']) ?>" class="input input-sm" aria-label="De">
      <input type="date" name="ate" value="<?= e($f['ate']) ?>" class="input input-sm" aria-label="Até">
      <?php if ($filtrando): ?><a class="btn-ghost btn-sm" href="<?= e(url('/estoque/produtos/' . $pid)) ?>">Limpar</a><?php endif; ?>
    </form>
  </div>
  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', ['icon' => 'layers', 'title' => $filtrando ? 'Nenhum movimento no filtro' : 'Sem movimentos ainda', 'text' => $filtrando ? 'Mude o período, o depósito ou a origem.' : 'Entradas de compra, requisições da produção, vendas e ajustes aparecem aqui, com o saldo depois de cada um.']) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr>
          <?= sort_th('Data', 'data', $lista['sort']) ?>
          <th>Movimento</th><th>Origem</th>
          <th class="text-right">Quantidade</th>
          <?php if ($verCustos): ?><th class="text-right">Custo unit.</th><?php endif; ?>
          <th class="text-right">Saldo após</th>
          <?php if ($verCustos): ?><th class="text-right">Custo médio após</th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($lista['rows'] as $m):
            $q = Dec::milli((string) $m['quantidade']);
            $link = Estoque::origemLink((string) $m['origem'], $m['origem_id'] !== null ? (int) $m['origem_id'] : null);
            $rot = Estoque::origemRotulo((string) $m['origem']);
        ?>
          <tr class="<?= $m['estornado_por_id'] ? 'text-ink-muted line-through decoration-ink-muted/40' : '' ?>">
            <td class="tnum whitespace-nowrap"><?= e(dt($m['data'])) ?><?php if (count($depositos) > 1): ?><p class="text-xs text-ink-muted"><?= e($m['deposito_nome']) ?></p><?php endif; ?></td>
            <td>
              <?= $q >= 0 ? '<span class="badge badge-green">' : '<span class="badge badge-red">' ?><?= e(Estoque::TIPOS[$m['tipo']] ?? $m['tipo']) ?></span>
              <?php if ($m['estornado_por_id']): ?><span class="badge badge-gray no-underline">estornado</span><?php endif; ?>
              <?php if ($m['observacao']): ?><p class="mt-0.5 max-w-[320px] truncate text-xs text-ink-muted" title="<?= e($m['observacao']) ?>"><?= e($m['observacao']) ?></p><?php endif; ?>
            </td>
            <td class="text-sm">
              <?php if ($link): ?><a class="link" href="<?= e(url($link)) ?>"><?= e($rot) ?> #<?= (int) $m['origem_id'] ?></a>
              <?php else: ?><?= e($rot) ?><?= $m['origem_id'] ? ' #' . (int) $m['origem_id'] : '' ?><?php endif; ?>
              <?php if ($m['documento']): ?><p class="text-xs text-ink-muted"><?= e($m['documento']) ?></p><?php endif; ?>
              <?php if ($m['usuario_nome']): ?><p class="text-xs text-ink-muted"><?= e($m['usuario_nome']) ?></p><?php endif; ?>
            </td>
            <td class="tnum text-right font-medium whitespace-nowrap <?= $q < 0 ? 'money-neg' : 'text-emerald-700' ?>"><?= $q > 0 ? '+' : '' ?><?= e(qty($q)) ?></td>
            <?php if ($verCustos): ?><td class="tnum text-right"><?= e($c4($m['custo_unitario'])) ?></td><?php endif; ?>
            <td class="tnum text-right"><?= e(qty($m['saldo_quantidade'])) ?></td>
            <?php if ($verCustos): ?><td class="tnum text-right"><?= e($c4($m['custo_medio'])) ?></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
