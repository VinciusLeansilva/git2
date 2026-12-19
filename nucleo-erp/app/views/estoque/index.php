<?php
/** @var \Erp\Core\View $this */
use Erp\Http\Estoque\EstoqueController as EC;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/estoque/exportar.csv' . qs(['page' => null]))) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
$filtrando = $f['q'] !== '' || $f['categoria_id'] > 0 || $f['filtro'] !== '' || $f['deposito_id'] > 0;
$stat = static fn (string $filtro): string => e(url('/estoque' . qs(['filtro' => $filtro, 'page' => null])));
?>
<?php $this->insert('components/page-header', [
    'title' => 'Posição de estoque',
    'desc' => 'Aço, cobre, grafite, componentes e ferramentas: saldo, consumo da produção e quantos dias o estoque cobre.',
    'actions' => $acoes,
]) ?>

<div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
  <a class="stat card card-body animate-rise hover:border-brand-300" href="<?= $stat('') ?>">
    <span class="stat-label">Itens com saldo</span>
    <span class="stat-value tnum"><?= (int) ($tot['com_saldo'] ?? 0) ?></span>
    <span class="stat-foot">de <?= (int) ($tot['itens'] ?? 0) ?> controlados</span>
  </a>
  <a class="stat card card-body animate-rise hover:border-brand-300 <?= $f['filtro'] === 'abaixo_minimo' ? 'ring-2 ring-brand-500' : '' ?>" href="<?= $stat('abaixo_minimo') ?>">
    <span class="stat-label">Abaixo do mínimo</span>
    <span class="stat-value tnum <?= (int) ($tot['abaixo'] ?? 0) > 0 ? 'text-amber-700' : '' ?>"><?= (int) ($tot['abaixo'] ?? 0) ?></span>
    <span class="stat-foot">repor antes de parar a produção</span>
  </a>
  <a class="stat card card-body animate-rise hover:border-brand-300 <?= $f['filtro'] === 'sem_giro' ? 'ring-2 ring-brand-500' : '' ?>" href="<?= $stat('sem_giro') ?>">
    <span class="stat-label">Sem giro há 90 dias</span>
    <span class="stat-value tnum"><?= (int) ($tot['sem_giro'] ?? 0) ?></span>
    <span class="stat-foot">capital parado no almoxarifado</span>
  </a>
  <div class="stat card card-body animate-rise">
    <span class="stat-label">Valor em estoque</span>
    <?php if ($verCustos): ?>
      <span class="stat-value tnum"><?= e(money((string) ($tot['valor'] ?? '0'))) ?></span>
      <span class="stat-foot">pelo custo médio<?= $filtrando ? ' (filtro atual)' : '' ?></span>
    <?php else: ?>
      <span class="stat-value text-ink-muted"><?= icon('lock', 'h-5 w-5') ?></span>
      <span class="stat-foot">visível com permissão de custos</span>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" data-autosubmit>
    <div class="min-w-[220px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input id="q" type="search" name="q" value="<?= e($f['q']) ?>" class="input" placeholder="Código, descrição, EAN ou localização">
    </div>
    <div>
      <label class="label" for="filtro">Situação</label>
      <select id="filtro" name="filtro" class="select"><?= options(EC::FILTROS, $f['filtro'], 'Todos') ?></select>
    </div>
    <?php if (count($depositos) > 1): ?>
      <div>
        <label class="label" for="deposito_id">Depósito</label>
        <select id="deposito_id" name="deposito_id" class="select"><?= options($depositos, $f['deposito_id'] ?: null, 'Todos os depósitos') ?></select>
      </div>
    <?php endif; ?>
    <div>
      <label class="label" for="categoria_id">Categoria</label>
      <select id="categoria_id" name="categoria_id" class="select"><?= options($categorias, $f['categoria_id'] ?: null, 'Todas') ?></select>
    </div>
    <?php if ($filtrando): ?><a class="btn-ghost" href="<?= e(url('/estoque')) ?>">Limpar</a><?php endif; ?>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', $filtrando
        ? ['icon' => 'search', 'title' => $f['filtro'] === 'abaixo_minimo' ? 'Nada abaixo do mínimo' : 'Nenhum item encontrado', 'text' => $f['filtro'] === 'abaixo_minimo' ? 'Todo o material com mínimo definido está acima do ponto de reposição.' : 'Mude a busca ou os filtros.']
        : ['icon' => 'box', 'title' => 'Nenhum item controla estoque', 'text' => 'Marque "controla estoque" no cadastro do produto para acompanhar saldo e kardex aqui.']) ?>
  <?php else: ?>
    <div data-selecao-estoque data-url="<?= e(url('/compras/nova')) ?>">
      <?php if ($podeComprar): ?>
        <div class="flex items-center justify-between gap-3 bg-brand-50 px-4 py-2 text-sm" data-barra-selecao hidden>
          <span data-contagem-selecao>0 selecionados</span>
          <button type="button" class="btn-primary btn-sm" data-gerar-pedido><?= icon('cart', 'h-4 w-4') ?>Gerar pedido de compra</button>
        </div>
      <?php endif; ?>
      <div class="table-wrap">
        <table class="table table-compact">
          <thead><tr>
            <?php if ($podeComprar): ?><th class="w-8"><input type="checkbox" data-check-all="sel[]" aria-label="Selecionar todos"></th><?php endif; ?>
            <?= sort_th('Produto', 'codigo', $lista['sort']) ?>
            <?= sort_th('Saldo', 'saldo', $lista['sort'], 'text-right') ?>
            <th class="text-right">Reservado</th>
            <?= sort_th('Disponível', 'disponivel', $lista['sort'], 'text-right') ?>
            <th class="text-right">Mín. / máx.</th>
            <?= sort_th('Consumo 90 d', 'consumo', $lista['sort'], 'text-right') ?>
            <?= sort_th('Cobertura', 'cobertura', $lista['sort'], 'text-right') ?>
            <?php if ($verCustos): ?><th class="text-right">Custo médio</th><?= sort_th('Valor', 'valor', $lista['sort'], 'text-right') ?><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php foreach ($lista['rows'] as $r):
              $disp = Dec::milli((string) $r['disponivel']);
              $min = Dec::milli((string) $r['estoque_minimo']);
              $abaixo = $min > 0 && $disp <= $min;
              $cob = EC::cobertura($r);
          ?>
            <tr class="row-link" data-href="<?= e(url('/estoque/produtos/' . (int) $r['id'])) ?>">
              <?php if ($podeComprar): ?><td data-no-row-link><input type="checkbox" name="sel[]" value="<?= (int) $r['id'] ?>" data-check aria-label="Selecionar <?= e($r['codigo']) ?>"></td><?php endif; ?>
              <td class="min-w-[280px]">
                <a class="link font-medium" href="<?= e(url('/estoque/produtos/' . (int) $r['id'])) ?>"><?= e($r['codigo']) ?></a>
                <span><?= e($r['nome']) ?></span>
                <p class="text-xs text-ink-muted"><?= e(implode(' · ', array_filter([$r['categoria'], $r['localizacao'] ? 'local ' . $r['localizacao'] : null]))) ?></p>
              </td>
              <td class="tnum text-right whitespace-nowrap <?= Dec::milli((string) $r['saldo']) < 0 ? 'money-neg' : '' ?>"><?= e(qty($r['saldo'])) ?> <span class="text-xs text-ink-muted"><?= e($r['unidade']) ?></span></td>
              <td class="tnum text-right text-ink-muted"><?= Dec::milli((string) $r['reservado']) ? e(qty($r['reservado'])) : '—' ?></td>
              <td class="tnum text-right font-medium <?= $abaixo ? 'text-amber-700' : '' ?>">
                <?= e(qty($r['disponivel'])) ?><?php if ($abaixo): ?> <span class="badge badge-yellow ml-1">repor</span><?php endif; ?>
              </td>
              <td class="tnum text-right text-ink-muted whitespace-nowrap"><?= $min ? e(qty($r['estoque_minimo'])) : '—' ?> / <?= $r['estoque_maximo'] !== null ? e(qty($r['estoque_maximo'])) : '—' ?></td>
              <td class="tnum text-right"><?= Dec::milli((string) $r['consumo']) ? e(qty($r['consumo'])) : '<span class="text-ink-muted">—</span>' ?></td>
              <td class="tnum text-right whitespace-nowrap">
                <?php if ($cob === null): ?><span class="text-ink-muted" title="Sem saídas nos últimos 90 dias">sem giro</span>
                <?php else: ?><span class="<?= $cob < 15 ? 'font-semibold text-red-700' : ($cob < 30 ? 'text-amber-700' : '') ?>"><?= e(plural($cob, 'dia', 'dias')) ?></span><?php endif; ?>
              </td>
              <?php if ($verCustos): ?>
                <td class="tnum text-right"><?= e(Dec::format(EC::custoMedio($r), 4, 2, 4)) ?></td>
                <td class="tnum text-right whitespace-nowrap"><?= e(money($r['valor'])) ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
<p class="mt-3 text-xs text-ink-muted">Cobertura = disponível ÷ consumo médio diário dos últimos 90 dias (saídas para produção, consumo e vendas, descontados os estornos).</p>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/estoque.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
