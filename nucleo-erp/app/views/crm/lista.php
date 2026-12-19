<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Crm;
use Erp\Http\Crm\FunilController;

$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/crm' . qs(['status' => null, 'sort' => null, 'page' => null]))) . '">' . icon('kanban', 'h-4 w-4') . 'Ver funil</a>';
if ($podeEditar) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/crm/oportunidades/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Nova oportunidade</a>';
}
$filtrado = $f['q'] !== '' || $f['responsavel'] !== '' || $f['origem'] !== '' || $f['periodo'] !== '' || $f['status'] !== '';
?>
<?php $this->insert('components/page-header', [
    'title' => $title, 'desc' => 'Todas as oportunidades, inclusive as ganhas e perdidas.',
    'crumbs' => [['CRM', '/crm'], ['Oportunidades']], 'actions' => $acoes,
]) ?>

<div class="card">
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit>
    <div class="min-w-[200px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Oportunidade, cliente, peça ou nº da RFQ">
    </div>
    <div>
      <label class="label" for="status">Situação</label>
      <select class="select" id="status" name="status"><?= options(['' => 'Todas', 'ABERTA' => 'Abertas', 'GANHA' => 'Ganhas', 'PERDIDA' => 'Perdidas'], $f['status']) ?></select>
    </div>
    <div>
      <label class="label" for="responsavel">Responsável</label>
      <select class="select" id="responsavel" name="responsavel"><?= options(['' => 'Todos', 'meus' => 'Somente os meus'] + $responsaveis, $f['responsavel']) ?></select>
    </div>
    <div>
      <label class="label" for="origem">Origem</label>
      <select class="select" id="origem" name="origem"><?= options($origens, $f['origem'], 'Todas') ?></select>
    </div>
    <div>
      <label class="label" for="periodo">Previsão</label>
      <select class="select" id="periodo" name="periodo"><?= options(FunilController::PERIODOS, $f['periodo']) ?></select>
    </div>
    <?php if ($filtrado): ?><a class="btn-ghost" href="<?= e(url('/crm/oportunidades')) ?>">Limpar</a><?php endif; ?>
  </form>
  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', ['icon' => 'target', 'title' => $filtrado ? 'Nenhuma oportunidade com estes filtros' : 'Nenhuma oportunidade ainda',
        'text' => $filtrado ? 'Limpe os filtros ou busque pelo nome do cliente.' : 'Registre a primeira RFQ recebida.']) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr>
          <?= sort_th('Oportunidade', 'titulo', $lista['sort']) ?>
          <?= sort_th('Cliente', 'cliente', $lista['sort']) ?>
          <th>Etapa</th>
          <?= sort_th('Situação', 'status', $lista['sort']) ?>
          <?= sort_th('Previsão', 'previsao', $lista['sort']) ?>
          <?= sort_th('Valor', 'valor', $lista['sort'], 'text-right') ?>
        </tr></thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <tr class="row-link" data-href="<?= e(url('/crm/oportunidades/' . (int) $r['id'])) ?>">
            <td class="max-w-[320px]">
              <a class="font-medium hover:underline" href="<?= e(url('/crm/oportunidades/' . (int) $r['id'])) ?>"><?= e($r['titulo']) ?></a>
              <div class="flex flex-wrap items-center gap-1.5 text-xs text-ink-muted"><?= e($r['responsavel'] ?? '') ?> <?= demo_badge($r) ?></div>
            </td>
            <td class="max-w-[220px] truncate text-sm"><?= e($r['cliente'] ?: ($r['contato_nome'] ? $r['contato_nome'] . ' (avulso)' : '—')) ?></td>
            <td class="whitespace-nowrap text-sm"><?= e($r['etapa'] ?? '—') ?></td>
            <td class="whitespace-nowrap">
              <?= badge($r['status'], Crm::STATUS) ?>
              <?php if ($r['status'] === 'PERDIDA' && $r['motivo_perda_tipo']): ?><div class="text-xs text-ink-muted"><?= e($r['motivo_perda_tipo']) ?></div><?php endif; ?>
              <?php if ($r['venda_numero']): ?><div class="text-xs text-ink-muted">Proposta nº <?= e((string) $r['venda_numero']) ?></div><?php endif; ?>
            </td>
            <td class="whitespace-nowrap text-sm <?= $r['status'] === 'ABERTA' && $r['previsao_fechamento'] && $r['previsao_fechamento'] < date('Y-m-d') ? 'text-bad' : '' ?>"><?= $r['previsao_fechamento'] ? e(d($r['previsao_fechamento'])) : '—' ?></td>
            <td class="whitespace-nowrap text-right tnum"><?= e(money($r['valor_estimado'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
