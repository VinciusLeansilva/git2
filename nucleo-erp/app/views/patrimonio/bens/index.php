<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Patrimonio;

$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/patrimonio/bens/exportar.csv' . qs())) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
if ($podeEditar) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/patrimonio/bens/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Novo bem</a>';
}
$filtrado = $f['q'] !== '' || $f['categoria'] !== '' || $f['status'] !== 'ativos' || $f['centro'] !== '' || $f['local'] !== '' || $f['filtro'] !== '';
$centros = array_column(array_map(static fn (array $c): array => ['id' => $c['id'], 'r' => $c['codigo'] . ' ' . $c['nome']], $centros), 'r', 'id');
?>
<?php $this->insert('components/page-header', [
    'title' => 'Patrimônio',
    'desc' => 'Máquinas, ferramentas e instrumentos: onde está, com quem, quanto vale e quando depreciar.',
    'crumbs' => [['Patrimônio', '/patrimonio'], ['Bens']],
    'actions' => $acoes,
]) ?>

<div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
  <div class="stat"><div class="stat-label">Bens ativos</div><div class="stat-value tnum"><?= number_format((int) ($resumo['qtd'] ?? 0), 0, ',', '.') ?></div>
    <div class="stat-foot">custo de aquisição <?= e(money($resumo['aquisicao'] ?? 0)) ?></div></div>
  <div class="stat"><div class="stat-label">Valor contábil</div><div class="stat-value tnum"><?= e(money($resumo['contabil'] ?? 0)) ?></div>
    <div class="stat-foot">aquisição − depreciação acumulada</div></div>
  <a class="stat hover:border-brand-300" href="<?= e(url('/patrimonio?status=EMPRESTADO')) ?>"><div class="stat-label">Emprestados</div><div class="stat-value tnum"><?= (int) ($resumo['emprestados'] ?? 0) ?></div>
    <div class="stat-foot"><?= $resumo['atrasados'] ? '<span class="font-medium text-bad">' . e(plural((int) $resumo['atrasados'], 'devolução atrasada', 'devoluções atrasadas')) . '</span>' : 'Nenhuma devolução atrasada' ?></div></a>
  <a class="stat hover:border-brand-300" href="<?= e(url('/patrimonio?status=EM_MANUTENCAO')) ?>"><div class="stat-label">Em manutenção</div><div class="stat-value tnum <?= ($resumo['manutencao'] ?? 0) > 0 ? 'text-warn' : '' ?>"><?= (int) ($resumo['manutencao'] ?? 0) ?></div>
    <div class="stat-foot">indisponíveis para a produção</div></a>
</div>

<div class="card">
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit>
    <div class="min-w-[200px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Código, nome, marca, modelo, nº de série ou local">
    </div>
    <div>
      <label class="label" for="categoria">Categoria</label>
      <select class="select" id="categoria" name="categoria"><?= options(Patrimonio::CATEGORIAS, $f['categoria'], 'Todas') ?></select>
    </div>
    <div>
      <label class="label" for="status">Situação</label>
      <select class="select" id="status" name="status"><?= options(['ativos' => 'Ativos (não baixados)', 'DISPONIVEL' => 'Disponíveis', 'EMPRESTADO' => 'Emprestados', 'EM_MANUTENCAO' => 'Em manutenção', 'BAIXADO' => 'Baixados', 'todos' => 'Todos'], $f['status']) ?></select>
    </div>
    <?php if ($locais): ?>
      <div>
        <label class="label" for="local">Localização</label>
        <select class="select" id="local" name="local"><?= options(array_combine($locais, $locais), $f['local'], 'Todas') ?></select>
      </div>
    <?php endif; ?>
    <div>
      <label class="label" for="centro">Centro de custo</label>
      <select class="select" id="centro" name="centro"><?= options($centros, $f['centro'], 'Todos') ?></select>
    </div>
    <div>
      <label class="label" for="filtro">Filtro</label>
      <select class="select" id="filtro" name="filtro"><?= options(['' => 'Nenhum', 'atrasados' => 'Devolução atrasada', 'demo' => 'Demonstração'], $f['filtro']) ?></select>
    </div>
    <?php if ($filtrado): ?><a class="btn-ghost" href="<?= e(url('/patrimonio')) ?>">Limpar</a><?php endif; ?>
  </form>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => 'wrench',
        'title' => $filtrado ? 'Nenhum bem com estes filtros' : 'Nenhum bem cadastrado',
        'text' => $filtrado ? 'Limpe os filtros ou busque pelo código da plaqueta.' : 'Cadastre máquinas, ferramentas e instrumentos para controlar empréstimos, manutenção e depreciação.',
        'action' => $podeEditar && !$filtrado ? '<a class="btn-primary" href="' . e(url('/patrimonio/bens/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Cadastrar bem</a>' : '',
    ]) ?>
  <?php else: ?>
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-2 text-sm" data-lote hidden>
      <span data-lote-qtd class="text-ink-muted"></span>
      <button type="button" class="btn-secondary btn-sm" data-etiquetas-url="<?= e(url('/patrimonio/etiquetas')) ?>"><?= icon('qrcode', 'h-4 w-4') ?>Imprimir etiquetas</button>
    </div>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr>
          <th class="w-8"><input type="checkbox" class="checkbox" data-check-all="bem[]" aria-label="Selecionar todos"></th>
          <?= sort_th('Código', 'codigo', $lista['sort']) ?>
          <?= sort_th('Bem', 'nome', $lista['sort']) ?>
          <?= sort_th('Localização / com quem', 'local', $lista['sort']) ?>
          <?= sort_th('Situação', 'status', $lista['sort']) ?>
          <?= sort_th('Valor contábil', 'contabil', $lista['sort'], 'text-right') ?>
        </tr></thead>
        <tbody>
        <?php foreach ($lista['rows'] as $b): $atrasado = $b['devolver_ate'] && $b['devolver_ate'] < date('Y-m-d H:i:s'); ?>
          <tr class="row-link" data-href="<?= e(url('/patrimonio/bens/' . (int) $b['id'])) ?>">
            <td data-no-row-link><input type="checkbox" class="checkbox" name="bem[]" value="<?= (int) $b['id'] ?>" aria-label="Selecionar <?= e($b['codigo']) ?>"></td>
            <td class="whitespace-nowrap font-mono text-xs"><a class="hover:underline" href="<?= e(url('/patrimonio/bens/' . (int) $b['id'])) ?>"><?= e($b['codigo']) ?></a></td>
            <td class="max-w-[340px]">
              <a class="font-medium hover:underline" href="<?= e(url('/patrimonio/bens/' . (int) $b['id'])) ?>"><?= e($b['nome']) ?></a>
              <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted">
                <span><?= e(Patrimonio::CATEGORIAS[$b['categoria']] ?? $b['categoria']) ?></span>
                <?php if ($b['cc_nome']): ?><span>· <?= e($b['cc_codigo'] . ' ' . $b['cc_nome']) ?></span><?php endif; ?>
                <?= demo_badge($b) ?>
              </div>
            </td>
            <td class="text-sm">
              <?= e($b['localizacao'] ?? '—') ?>
              <?php if ($b['com_quem']): ?>
                <div class="text-xs <?= $atrasado ? 'font-semibold text-bad' : 'text-ink-muted' ?>"><?= icon('user', 'inline h-3 w-3 align-[-2px]') ?> <?= e($b['com_quem']) ?><?= $b['devolver_ate'] ? ($atrasado ? ' · atrasado desde ' : ' · até ') . e(dt($b['devolver_ate'])) : '' ?></div>
              <?php endif; ?>
            </td>
            <td class="whitespace-nowrap"><?= badge($b['status'], Patrimonio::STATUS) ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(money($b['valor_contabil'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/patrimonio.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
