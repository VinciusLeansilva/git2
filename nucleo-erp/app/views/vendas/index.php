<?php
/** @var \Erp\Core\View $this */
use Erp\Http\Vendas\ListaController;
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
[$de, $ate] = $intervalo;
$rotuloPeriodo = $f['periodo'] === '' ? 'Todo o período'
    : ($de === $ate ? d($de) : (ListaController::PERIODOS[$f['periodo']] ?? '') . ' · ' . d($de) . ' a ' . d($ate));
$acoes = '<a class="btn-secondary" href="' . e(url('/vendas/exportar.csv' . qs(['page' => null]))) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
if (can('vendas.criar')) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/vendas/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Nova proposta</a>';
}
$filtrado = $f['q'] !== '' || $f['periodo'] !== '' || $f['tipo'] !== '' || $f['status'] !== '' || $f['vendedor_id'] || $f['cliente_id'];
$abas = ['' => 'Todas'] + array_map(static fn (array $s): string => $s[0], Status::VENDA);
$abas['ORCAMENTO'] = 'Propostas';
$totalAbas = array_sum($porSituacao);
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'Propostas técnicas, pedidos e faturamento' . ($todas ? '' : ' — você vê as vendas em que é o vendedor') . '.',
    'actions' => $acoes,
]) ?>

<div class="mb-6 grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
  <div class="stat">
    <div class="stat-label"><?= icon('doc', 'h-4 w-4') ?>Propostas e pedidos</div>
    <div class="stat-value text-lg sm:text-2xl"><?= e(number_format($totais['qtd'], 0, ',', '.')) ?></div>
    <div class="stat-foot"><?= $totais['encerradas'] ? e(plural($totais['encerradas'], 'cancelada ou perdida fora da soma', 'canceladas ou perdidas fora da soma')) : e($rotuloPeriodo) ?></div>
  </div>
  <div class="stat">
    <div class="stat-label"><?= icon('cash', 'h-4 w-4') ?>Valor total</div>
    <div class="stat-value text-lg sm:text-2xl"><?= e(money($totais['total'])) ?></div>
    <div class="stat-foot"><?= e($rotuloPeriodo) ?></div>
  </div>
  <div class="stat">
    <div class="stat-label"><?= icon('calculator', 'h-4 w-4') ?>Ticket médio</div>
    <div class="stat-value text-lg sm:text-2xl"><?= e(money($totais['ticket'])) ?></div>
    <div class="stat-foot">por proposta ou pedido</div>
  </div>
  <div class="stat">
    <div class="stat-label"><?= icon('check-circle', 'h-4 w-4') ?>Faturado</div>
    <div class="stat-value text-lg sm:text-2xl"><?= e(money($totais['faturado'])) ?></div>
    <div class="stat-foot"><?= e(plural($totais['faturadas'], 'venda faturada ou entregue', 'vendas faturadas ou entregues')) ?></div>
  </div>
</div>

<div class="card">
  <form method="get" action="<?= e(url('/vendas')) ?>" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit data-vendas-filtros>
    <?php if ($f['status'] !== ''): ?><input type="hidden" name="status" value="<?= e($f['status']) ?>"><?php endif; ?>
    <div class="min-w-[220px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input type="search" class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Nº, cliente, CNPJ, RFQ ou item (ex.: molde)" maxlength="80">
    </div>
    <div>
      <label class="label" for="periodo">Período</label>
      <select class="select" id="periodo" name="periodo" data-tip="Faturadas pela data do faturamento; as demais pela emissão."><?= options(ListaController::PERIODOS, $f['periodo']) ?></select>
    </div>
    <div class="flex gap-2" data-show-if="periodo=personalizado">
      <div>
        <label class="label" for="de">De</label>
        <input type="date" class="input" id="de" name="de" value="<?= e($f['de'] ?? '') ?>">
      </div>
      <div>
        <label class="label" for="ate">Até</label>
        <input type="date" class="input" id="ate" name="ate" value="<?= e($f['ate'] ?? '') ?>">
      </div>
    </div>
    <div>
      <label class="label" for="tipo">Tipo</label>
      <select class="select" id="tipo" name="tipo"><?= options(array_map(static fn (array $s): string => $s[0], Status::VENDA_TIPO), $f['tipo'], 'Todos') ?></select>
    </div>
    <?php if ($todas): ?>
      <div>
        <label class="label" for="vendedor_id">Vendedor</label>
        <select class="select" id="vendedor_id" name="vendedor_id"><?= options($vendedores, $f['vendedor_id'] ?: '', 'Todos') ?></select>
      </div>
    <?php endif; ?>
    <div class="min-w-[200px]">
      <label class="label" for="filtro-cliente">Cliente</label>
      <input class="input" id="filtro-cliente" value="<?= e($clienteNome) ?>" placeholder="Todos os clientes" data-autocomplete="/api/parceiros?papel=cliente" data-target="#filtro-cliente-id" data-min-chars="2">
      <input type="hidden" id="filtro-cliente-id" name="cliente_id" value="<?= $f['cliente_id'] ?: '' ?>">
    </div>
    <?php if ($filtrado): ?>
      <a class="btn-ghost" href="<?= e(url('/vendas')) ?>"><?= icon('x', 'h-4 w-4') ?>Limpar</a>
    <?php endif; ?>
  </form>

  <nav class="tabs px-4" aria-label="Situação">
    <?php foreach ($abas as $st => $rot): ?>
      <?php $n = $st === '' ? $totalAbas : ($porSituacao[$st] ?? 0); ?>
      <a class="tab<?= $f['status'] === $st ? ' tab-active' : '' ?>" href="<?= e(url('/vendas' . qs(['status' => $st, 'page' => null]))) ?>"<?= $f['status'] === $st ? ' aria-current="page"' : '' ?>>
        <?= e($rot) ?><span class="count tnum"><?= e(number_format($n, 0, ',', '.')) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => 'cart',
        'title' => $filtrado ? 'Nenhuma venda com esses filtros' : 'Nenhuma proposta ainda',
        'text' => $filtrado ? 'Amplie o período, troque a situação ou busque pelo número, cliente ou item.' : 'Monte a primeira proposta técnica: escolha o cliente, adicione moldes, peças, serviços ou componentes e envie para aprovação.',
        'action' => can('vendas.criar') ? '<a class="btn-primary" href="' . e(url('/vendas/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Nova proposta</a>' : '',
    ]) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead>
          <tr>
            <?= sort_th('Número', 'numero', $lista['sort']) ?>
            <?= sort_th('Data', 'data', $lista['sort']) ?>
            <?= sort_th('Cliente', 'cliente', $lista['sort']) ?>
            <?php if ($todas): ?><th>Vendedor</th><?php endif; ?>
            <?= sort_th('Situação', 'situacao', $lista['sort']) ?>
            <?= sort_th('Entrega', 'entrega', $lista['sort']) ?>
            <?= sort_th('Total', 'total', $lista['sort'], 'text-right') ?>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <?php
            $href = url('/vendas/' . (int) $r['id']);
            $vencida = $r['status'] === 'ORCAMENTO' && $r['validade'] !== null && (string) $r['validade'] < date('Y-m-d');
            $atrasada = in_array($r['status'], ['APROVADO', 'FATURADO'], true) && $r['previsao_entrega'] !== null && (string) $r['previsao_entrega'] < date('Y-m-d');
          ?>
          <tr data-href="<?= e($href) ?>">
            <td class="whitespace-nowrap">
              <a class="row-link" href="<?= e($href) ?>">#<?= e((string) $r['numero']) ?></a>
              <div class="mt-0.5 flex items-center gap-1"><?= badge((string) $r['tipo'], Status::VENDA_TIPO) ?><?= demo_badge($r) ?></div>
            </td>
            <td class="whitespace-nowrap tnum">
              <?= e(d($r['data_ref'])) ?>
              <?php if ($r['data_faturamento'] !== null && substr((string) $r['data_faturamento'], 0, 10) !== (string) $r['data_emissao']): ?>
                <div class="text-xs text-ink-muted">emitida em <?= e(d($r['data_emissao'])) ?></div>
              <?php endif; ?>
            </td>
            <td class="max-w-[360px]">
              <div class="truncate font-medium text-ink"><?= e($r['cliente']) ?></div>
              <div class="truncate text-xs text-ink-muted">
                <?= e((string) $r['principal']) ?><?= (int) $r['qtd_itens'] > 1 ? e(' + ' . plural((int) $r['qtd_itens'] - 1, 'item', 'itens')) : '' ?><?= $r['referencia_cliente'] ? ' · ref. ' . e($r['referencia_cliente']) : '' ?>
              </div>
            </td>
            <?php if ($todas): ?><td class="whitespace-nowrap text-sm"><?= e($r['vendedor'] ?? '—') ?></td><?php endif; ?>
            <td class="whitespace-nowrap">
              <?= badge((string) $r['status'], Status::VENDA) ?>
              <?php if ($vencida): ?><span class="badge badge-yellow" title="Validade em <?= e(d($r['validade'])) ?>">Vencida</span><?php endif; ?>
            </td>
            <td class="whitespace-nowrap text-sm tnum <?= $atrasada ? 'font-medium text-bad' : '' ?>">
              <?= $r['previsao_entrega'] ? e(d($r['previsao_entrega'])) . ($atrasada ? ' · atrasada' : '') : '<span class="text-ink-faint">—</span>' ?>
            </td>
            <td class="whitespace-nowrap text-right font-medium tnum <?= in_array($r['status'], ['CANCELADO', 'PERDIDO'], true) ? 'text-ink-faint line-through' : 'text-ink' ?>"><?= e(money($r['total'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/vendas.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
