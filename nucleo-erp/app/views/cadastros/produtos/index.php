<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Cadastros\ProdutosLista;

$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/cadastros/produtos/exportar.csv' . qs())) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
if ($podeEditar) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/cadastros/produtos/importar')) . '">' . icon('upload', 'h-4 w-4') . 'Importar planilha</a>';
    $acoes .= '<a class="btn-primary" href="' . e(url('/cadastros/produtos/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Novo produto</a>';
}
$filtrando = $f['q'] !== '' || $f['tipo'] !== '' || $f['categoria_id'] !== '' || $f['estoque'] !== '' || $f['filtro'] !== '' || $f['situacao'] !== 'ativos';
$atalhos = [
    ['Abaixo do mínimo', $resumo['abaixo'], ['estoque' => 'abaixo_minimo'], 'text-warn'],
    ['Sem estoque', $resumo['zerados'], ['estoque' => 'zerado'], 'text-bad'],
    ['Em promoção', $resumo['promocao'], ['filtro' => 'promocao'], 'text-good'],
];
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => sprintf('%s no catálogo. Estoque e custo da empresa %s.', plural($resumo['ativos'], 'item ativo', 'itens ativos'), (string) (empresa_atual()['nome'] ?? '')),
    'actions' => $acoes,
]) ?>

<nav class="mb-4 flex flex-wrap gap-2" aria-label="Atalhos do catálogo">
  <?php foreach ($atalhos as [$rot, $n, $q, $cor]): ?>
    <?php $ativo = array_intersect_assoc($q, $f) === $q; ?>
    <a href="<?= e(url('/cadastros/produtos', $ativo ? [] : $q)) ?>" class="inline-flex items-center gap-2 rounded-lg border px-3 py-1.5 text-sm <?= $ativo ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-line bg-surface text-ink-soft hover:border-ink/20' ?>"<?= $ativo ? ' aria-current="true"' : '' ?>>
      <span class="tnum font-semibold <?= $n > 0 ? e($cor) : 'text-ink-faint' ?>"><?= number_format($n, 0, ',', '.') ?></span><?= e($rot) ?>
    </a>
  <?php endforeach; ?>
</nav>

<div class="card">
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit>
    <div class="min-w-[220px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input type="search" class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Descrição, código, EAN, marca ou NCM" autofocus data-busca-lista>
    </div>
    <div>
      <label class="label" for="categoria_id">Categoria</label>
      <select class="select max-w-[220px]" id="categoria_id" name="categoria_id"><?= options($categorias, $f['categoria_id'], 'Todas') ?></select>
    </div>
    <div>
      <label class="label" for="tipo">Tipo</label>
      <select class="select" id="tipo" name="tipo"><?= options(['PRODUTO' => 'Produtos', 'SERVICO' => 'Serviços'], $f['tipo'], 'Todos') ?></select>
    </div>
    <div>
      <label class="label" for="estoque">Estoque</label>
      <select class="select" id="estoque" name="estoque"><?= options(ProdutosLista::ESTOQUE, $f['estoque'], 'Qualquer') ?></select>
    </div>
    <div>
      <label class="label" for="situacao">Situação</label>
      <select class="select" id="situacao" name="situacao"><?= options(['ativos' => 'Ativos', 'inativos' => 'Inativos', 'todos' => 'Todos'], $f['situacao']) ?></select>
    </div>
    <div>
      <label class="label" for="filtro">Mostrar</label>
      <select class="select" id="filtro" name="filtro"><?= options(ProdutosLista::FILTROS, $f['filtro'], 'Todos') ?></select>
    </div>
    <?php if ($filtrando): ?>
      <a class="btn-ghost" href="<?= e(url('/cadastros/produtos')) ?>"><?= icon('x', 'h-4 w-4') ?>Limpar</a>
    <?php endif; ?>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php if ($filtrando): ?>
      <?php $this->insert('components/empty', [
          'icon' => 'search', 'title' => $f['q'] !== '' ? 'Nada encontrado para "' . $f['q'] . '"' : 'Nenhum item com esses filtros',
          'text' => 'Confira a grafia, busque pelo código ou EAN, ou limpe os filtros para ver o catálogo inteiro.',
          'action' => '<a class="btn-secondary" href="' . e(url('/cadastros/produtos')) . '">Limpar filtros</a>',
      ]) ?>
    <?php else: ?>
      <?php $this->insert('components/empty', [
          'icon' => 'box', 'title' => 'O catálogo ainda está vazio',
          'text' => 'Cadastre componentes, matérias-primas, ferramentais sob encomenda e serviços por hora — ou traga tudo de uma planilha.',
          'action' => $podeEditar ? '<div class="flex flex-wrap justify-center gap-2"><a class="btn-primary" href="' . e(url('/cadastros/produtos/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Cadastrar produto</a><a class="btn-secondary" href="' . e(url('/cadastros/produtos/importar')) . '">' . icon('upload', 'h-4 w-4') . 'Importar planilha</a></div>' : null,
      ]) ?>
    <?php endif; ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead>
          <tr>
            <?= sort_th('Código', 'codigo', $lista['sort']) ?>
            <?= sort_th('Descrição', 'nome', $lista['sort']) ?>
            <th>Un.</th>
            <?= sort_th('Preço', 'preco', $lista['sort'], 'text-right') ?>
            <?= sort_th('Estoque', 'estoque', $lista['sort'], 'text-right') ?>
            <?php if ($custos): ?><?= sort_th('Margem', 'margem', $lista['sort'], 'text-right') ?><?php endif; ?>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <?php
            $link = url('/cadastros/produtos/' . (int) $r['id']);
            $qtd = \Erp\Support\Dec::milli((string) $r['estoque_qtd']);
            $min = \Erp\Support\Dec::milli((string) $r['estoque_minimo']);
          ?>
          <tr class="row-link" data-href="<?= e($link) ?>">
            <td class="whitespace-nowrap font-mono text-xs"><a class="hover:underline" href="<?= e($link) ?>"><?= e($r['codigo']) ?></a></td>
            <td class="min-w-[260px] max-w-[420px]">
              <a class="font-medium text-ink hover:underline" href="<?= e($link) ?>"><?= e($r['nome']) ?></a>
              <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-muted">
                <?php if ($r['gtin']): ?><span class="inline-flex items-center gap-1 font-mono"><?= icon('barcode', 'h-3 w-3') ?><?= e($r['gtin']) ?></span><?php endif; ?>
                <?php if ($r['categoria_nome']): ?><span class="truncate"><?= e($r['categoria_nome']) ?></span><?php endif; ?>
                <?php if ($r['tipo'] === 'SERVICO'): ?><span class="badge badge-indigo">Serviço</span><?php elseif (!$r['controla']): ?><span class="badge badge-teal">Sob encomenda</span><?php endif; ?>
                <?php if (!(int) $r['ativo']): ?><span class="badge badge-gray">Inativo</span><?php endif; ?>
                <?= demo_badge($r) ?>
              </div>
            </td>
            <td class="whitespace-nowrap text-sm"><?= e($r['unidade']) ?></td>
            <td class="whitespace-nowrap text-right tnum">
              <?php if ($r['em_promocao']): ?>
                <span class="font-semibold text-good"><?= e(money($r['preco_atual'])) ?></span>
                <div class="text-xs text-ink-faint"><s><?= e(money($r['preco_venda'])) ?></s><?= $r['promocao_fim'] ? ' até ' . e(dt($r['promocao_fim'], 'd/m')) : '' ?></div>
              <?php elseif ($r['preco_atual'] > 0): ?>
                <?= e(money($r['preco_atual'])) ?>
              <?php else: ?><span class="text-xs text-warn">Sem preço</span><?php endif; ?>
            </td>
            <td class="whitespace-nowrap text-right tnum">
              <?php if ($r['tipo'] === 'SERVICO' || !$r['controla']): ?>
                <span class="text-ink-faint">—</span>
              <?php else: ?>
                <span class="<?= $qtd <= 0 ? 'font-medium text-bad' : ($min > 0 && $qtd < $min ? 'font-medium text-warn' : '') ?>"><?= e(qty($qtd)) ?></span>
                <?php if ($min > 0 && $qtd < $min): ?><div class="text-xs text-ink-muted">mín. <?= e(qty($min)) ?></div><?php endif; ?>
              <?php endif; ?>
            </td>
            <?php if ($custos): ?>
              <td class="whitespace-nowrap text-right tnum">
                <?php if ($r['margem'] === null): ?><span class="text-ink-faint">—</span>
                <?php else: ?><span class="<?= $r['margem'] < 0 ? 'font-medium text-bad' : ($r['margem'] < 150000 ? 'text-warn' : '') ?>"><?= e(pct($r['margem'], 1)) ?></span><?php endif; ?>
              </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/produtos.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
