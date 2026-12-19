<?php
/** @var \Erp\Core\View $this */
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/compras/exportar.csv' . qs(['page' => null]))) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
if (can('compras.criar') || can('compras.receber')) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/compras/importar-xml')) . '">' . icon('upload', 'h-4 w-4') . 'Importar XML de NF-e</a>';
}
if ($podeCriar) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/compras/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Novo pedido de compra</a>';
}
$abas = [
    '' => 'Todos', 'ABERTOS' => 'Em andamento', 'RASCUNHO' => 'Rascunho', 'AGUARDANDO_APROVACAO' => 'Aguardando aprovação',
    'APROVADO' => 'Aprovado, a receber', 'RECEBIDO' => 'Recebido', 'CANCELADO' => 'Cancelado',
];
$contaAba = static function (string $k) use ($porStatus): int {
    if ($k === '') {
        return array_sum($porStatus);
    }
    if ($k === 'ABERTOS') {
        return ($porStatus['RASCUNHO'] ?? 0) + ($porStatus['AGUARDANDO_APROVACAO'] ?? 0) + ($porStatus['APROVADO'] ?? 0);
    }
    return $porStatus[$k] ?? 0;
};
$filtrando = $f['q'] !== '' || $f['fornecedor_id'] > 0 || $f['de'] !== '' || $f['ate'] !== '' || $f['filtro'] !== '';
$hoje = date('Y-m-d');
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'Pedidos de compra de aço, componentes, ferramentas e serviços — da aprovação ao recebimento.',
    'actions' => $acoes,
]) ?>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <a class="stat block transition-shadow hover:shadow-pop" href="<?= e(url('/compras?status=AGUARDANDO_APROVACAO')) ?>">
    <div class="stat-label"><?= icon('clock', 'h-4 w-4') ?>Aguardando aprovação</div>
    <div class="stat-value"><?= $verCustos ? e(money((string) $kpi['aguardando_valor'])) : e(number_format((int) $kpi['aguardando_qtd'], 0, ',', '.')) ?></div>
    <div class="stat-foot"><?= e(plural((int) $kpi['aguardando_qtd'], 'pedido', 'pedidos')) ?><?= (int) $kpi['aguardando_qtd'] > 0 && can('compras.aprovar') ? ' · <span class="font-medium text-warn">precisa da sua decisão</span>' : '' ?></div>
  </a>
  <a class="stat block transition-shadow hover:shadow-pop" href="<?= e(url('/compras?status=APROVADO')) ?>">
    <div class="stat-label"><?= icon('truck', 'h-4 w-4') ?>Aprovados, a receber</div>
    <div class="stat-value"><?= $verCustos ? e(money((string) $kpi['receber_valor'])) : e(number_format((int) $kpi['receber_qtd'], 0, ',', '.')) ?></div>
    <div class="stat-foot">
      <?= e(plural((int) $kpi['receber_qtd'], 'pedido', 'pedidos')) ?>
      <?php if ((int) $kpi['atrasados'] > 0): ?> · <span class="font-medium text-bad"><?= e(plural((int) $kpi['atrasados'], 'com entrega atrasada', 'com entrega atrasada')) ?></span><?php endif; ?>
    </div>
  </a>
  <div class="stat">
    <div class="stat-label"><?= icon('check-circle', 'h-4 w-4') ?>Recebido em <?= e(mes_nome((int) date('n'))) ?></div>
    <div class="stat-value"><?= $verCustos ? e(money((string) $kpi['mes_valor'])) : e(number_format((int) $kpi['mes_qtd'], 0, ',', '.')) ?></div>
    <div class="stat-foot"><?= e(plural((int) $kpi['mes_qtd'], 'pedido recebido', 'pedidos recebidos')) ?> no mês</div>
  </div>
</div>

<div class="card">
  <nav class="tabs px-4" aria-label="Situação do pedido">
    <?php foreach ($abas as $k => $rot): ?>
      <?php $ativa = $f['status'] === $k || ($k === '' && !isset($abas[$f['status']])); ?>
      <a class="tab<?= $ativa ? ' tab-active' : '' ?>" href="<?= e(url('/compras' . qs(['status' => $k, 'page' => null, 'filtro' => null]))) ?>"<?= $ativa ? ' aria-current="page"' : '' ?>>
        <?= e($rot) ?><span class="count"><?= e(number_format($contaAba($k), 0, ',', '.')) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit data-filtros-compras>
    <?php if ($f['status'] !== ''): ?><input type="hidden" name="status" value="<?= e($f['status']) ?>"><?php endif; ?>
    <div class="min-w-[200px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input type="search" class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Nº do pedido, NF-e, chave, fornecedor ou CNPJ">
    </div>
    <div class="w-full sm:w-64">
      <label class="label" for="fornecedor_busca">Fornecedor</label>
      <input class="input" id="fornecedor_busca" value="<?= e($fornecedorNome) ?>" placeholder="Todos os fornecedores" data-autocomplete="/api/parceiros?papel=fornecedor" data-target="#fornecedor_id" data-filtro-fornecedor>
      <input type="hidden" name="fornecedor_id" id="fornecedor_id" value="<?= $f['fornecedor_id'] > 0 ? (int) $f['fornecedor_id'] : '' ?>">
    </div>
    <div>
      <label class="label" for="de">Emitido de</label>
      <input type="date" class="input" id="de" name="de" value="<?= e($f['de']) ?>">
    </div>
    <div>
      <label class="label" for="ate">até</label>
      <input type="date" class="input" id="ate" name="ate" value="<?= e($f['ate']) ?>">
    </div>
    <div>
      <label class="label" for="filtro">Filtro</label>
      <select class="select" id="filtro" name="filtro"><?= options(['' => 'Nenhum', 'atrasados' => 'Entrega atrasada'], $f['filtro']) ?></select>
    </div>
    <button class="btn-secondary"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
    <?php if ($filtrando): ?>
      <a class="btn-ghost" href="<?= e(url('/compras' . ($f['status'] !== '' ? '?status=' . rawurlencode($f['status']) : ''))) ?>">Limpar</a>
    <?php endif; ?>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => 'truck',
        'title' => $filtrando ? 'Nenhum pedido com esses filtros' : ($f['status'] === 'AGUARDANDO_APROVACAO' ? 'Nada aguardando aprovação' : 'Nenhum pedido de compra por aqui'),
        'text' => $filtrando ? 'Confira o período, o fornecedor ou busque pelo número do pedido ou da NF-e.'
            : ($f['status'] === 'AGUARDANDO_APROVACAO' ? 'Todos os pedidos enviados já foram decididos.' : 'Registre o pedido ao fornecedor para acompanhar aprovação, entrega e custo de entrada no estoque.'),
        'action' => !$filtrando && $podeCriar ? '<a class="btn-primary" href="' . e(url('/compras/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Novo pedido de compra</a>' : '',
    ]) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <?= sort_th('Pedido', 'numero', $lista['sort']) ?>
            <?= sort_th('Fornecedor', 'fornecedor', $lista['sort']) ?>
            <?= sort_th('Emissão', 'emissao', $lista['sort']) ?>
            <?= sort_th('Entrega', 'entrega', $lista['sort']) ?>
            <?= sort_th('Situação', 'status', $lista['sort']) ?>
            <?php if ($verCustos): ?><?= sort_th('Total', 'total', $lista['sort'], 'text-right') ?><?php endif; ?>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <?php
            $link = url('/compras/' . (int) $r['id']);
            $atraso = $r['status'] === 'APROVADO' && $r['previsao_entrega'] && $r['previsao_entrega'] < $hoje
                ? (int) ((strtotime($hoje) - strtotime((string) $r['previsao_entrega'])) / 86400) : 0;
          ?>
          <tr class="row-link" data-href="<?= e($link) ?>">
            <td class="whitespace-nowrap">
              <a class="font-medium text-ink hover:underline" href="<?= e($link) ?>">#<?= e((string) $r['numero']) ?></a>
              <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <span><?= e(plural((int) $r['itens_qtd'], 'item', 'itens')) ?></span>
                <?php if ($r['nfe_numero']): ?><span>· NF <?= e((string) $r['nfe_numero']) ?></span><?php endif; ?>
                <?php if ($r['plano_conta_id']): ?><span class="badge badge-teal">Serviço/consumo</span><?php endif; ?>
                <?= demo_badge($r) ?>
              </div>
            </td>
            <td class="max-w-[320px]">
              <span class="block truncate font-medium text-ink"><?= e($r['fornecedor_nome']) ?></span>
              <span class="block truncate text-xs text-ink-muted"><?= e(implode(' · ', array_filter([doc_fmt($r['fornecedor_doc']), $r['comprador_nome'] ? 'Comprador: ' . $r['comprador_nome'] : null]))) ?></span>
            </td>
            <td class="whitespace-nowrap text-sm"><?= e(d($r['data_emissao'])) ?></td>
            <td class="whitespace-nowrap text-sm">
              <?php if ($r['status'] === 'RECEBIDO'): ?>
                <span class="text-good">Recebido <?= e(d($r['recebido_em'])) ?></span>
              <?php elseif ($r['status'] === 'CANCELADO'): ?>
                <span class="text-ink-faint">—</span>
              <?php elseif ($r['previsao_entrega']): ?>
                <span class="<?= $atraso > 0 ? 'font-medium text-bad' : 'text-ink-soft' ?>">Previsto <?= e(d($r['previsao_entrega'])) ?></span>
                <?php if ($atraso > 0): ?><div class="text-xs text-bad">atrasado <?= e(plural($atraso, 'dia', 'dias')) ?></div><?php endif; ?>
              <?php else: ?><span class="text-ink-faint">Sem previsão</span><?php endif; ?>
            </td>
            <td><?= badge((string) $r['status'], Status::COMPRA) ?></td>
            <?php if ($verCustos): ?><td class="whitespace-nowrap text-right tnum"><?= e(money((string) $r['total'])) ?></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <?php if ($verCustos): ?>
          <tfoot>
            <tr>
              <td colspan="5" class="text-right text-xs font-medium uppercase tracking-wide text-ink-muted">Total dos <?= e(number_format($lista['total'], 0, ',', '.')) ?> pedidos filtrados</td>
              <td class="whitespace-nowrap text-right tnum"><?= e(money($totalFiltrado)) ?></td>
            </tr>
          </tfoot>
        <?php endif; ?>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
  <?php if (!$verCustos): ?>
    <p class="border-t border-line px-4 py-2.5 text-xs text-ink-muted"><?= icon('lock', 'mr-1 inline h-3.5 w-3.5') ?>Valores dos pedidos ficam visíveis só para perfis com acesso a custos.</p>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/compras.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
