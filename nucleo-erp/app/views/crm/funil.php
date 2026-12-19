<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Crm;
use Erp\Http\Crm\FunilController;

$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/crm/oportunidades' . qs())) . '">' . icon('list', 'h-4 w-4') . 'Ver em lista</a>';
if ($podeEditar) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/crm/oportunidades/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Nova oportunidade</a>';
}
$filtrado = $f['q'] !== '' || $f['responsavel'] !== '' || $f['origem'] !== '' || $f['periodo'] !== '';
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'Da RFQ à proposta técnica aprovada: cada negócio com a próxima atividade definida.',
    'crumbs' => [['CRM', '/crm'], ['Funil']],
    'actions' => $acoes,
]) ?>

<div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
  <div class="stat">
    <div class="stat-label">Em negociação</div>
    <div class="stat-value tnum" data-resumo="total"><?= e(money($resumo['total'])) ?></div>
    <div class="stat-foot"><?= e(plural($resumo['qtd'], 'oportunidade aberta', 'oportunidades abertas')) ?></div>
  </div>
  <div class="stat">
    <div class="stat-label">Previsão ponderada</div>
    <div class="stat-value tnum" data-resumo="ponderado"><?= e(money($resumo['ponderado'])) ?></div>
    <div class="stat-foot">valor × probabilidade de cada etapa</div>
  </div>
  <div class="stat">
    <div class="stat-label">Atividades atrasadas</div>
    <div class="stat-value tnum <?= $resumo['atrasadas'] ? 'text-bad' : '' ?>"><?= (int) $resumo['atrasadas'] ?></div>
    <div class="stat-foot">
      <?php if ($resumo['sem_atividade']): ?><span class="text-warn"><?= e(plural($resumo['sem_atividade'], 'negócio sem próxima atividade', 'negócios sem próxima atividade')) ?></span>
      <?php else: ?>Todos os negócios com próxima atividade<?php endif; ?>
    </div>
  </div>
  <div class="stat">
    <div class="stat-label">Ganhas no mês</div>
    <div class="stat-value tnum text-good"><?= e(money($resumo['ganhas_valor'])) ?></div>
    <div class="stat-foot"><?= e(plural($resumo['ganhas_qtd'], 'proposta aprovada', 'propostas aprovadas')) ?> em <?= e(mes_nome((int) date('n'))) ?></div>
  </div>
</div>

<form method="get" class="card mb-4 flex flex-wrap items-end gap-3 p-4" role="search" data-autosubmit>
  <div class="min-w-[200px] flex-1">
    <label class="label" for="q">Buscar</label>
    <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Oportunidade, cliente, peça ou nº da RFQ">
  </div>
  <div>
    <label class="label" for="responsavel">Responsável</label>
    <select class="select" id="responsavel" name="responsavel">
      <?= options(['' => 'Todos', 'meus' => 'Somente os meus'] + $responsaveis, $f['responsavel']) ?>
    </select>
  </div>
  <div>
    <label class="label" for="origem">Origem</label>
    <select class="select" id="origem" name="origem"><?= options($origens, $f['origem'], 'Todas') ?></select>
  </div>
  <div>
    <label class="label" for="periodo">Previsão de fechamento</label>
    <select class="select" id="periodo" name="periodo"><?= options(FunilController::PERIODOS, $f['periodo']) ?></select>
  </div>
  <?php if ($filtrado): ?><a class="btn-ghost" href="<?= e(url('/crm')) ?>">Limpar</a><?php endif; ?>
</form>

<?php if (!$colunas): ?>
  <div class="card"><?php $this->insert('components/empty', ['icon' => 'kanban', 'title' => 'Funil sem etapas', 'text' => 'Cadastre as etapas do funil para começar a acompanhar as RFQs.']) ?></div>
<?php else: ?>
  <?php if ($podeEditar): ?>
    <p class="mb-2 text-xs text-ink-muted" id="kanban-ajuda">
      Arraste os cartões entre as etapas. Pelo teclado: foque um cartão, tecle <span class="kbd">Espaço</span> para pegar,
      <span class="kbd">←</span> <span class="kbd">→</span> troca de etapa, <span class="kbd">↑</span> <span class="kbd">↓</span> muda a posição,
      <span class="kbd">Espaço</span> solta e <span class="kbd">Esc</span> cancela. Ou use o menu <b>Mover para…</b> de cada cartão.
    </p>
  <?php endif; ?>
  <div class="kanban scrollbar-thin" data-kanban data-editavel="<?= $podeEditar ? '1' : '0' ?>" data-mover-url="<?= e(url('/api/crm/oportunidades')) ?>">
    <?php foreach ($colunas as $col): ?>
      <section class="kanban-col" data-col data-etapa="<?= (int) $col['id'] ?>" data-prob="<?= (int) $col['probabilidade'] ?>" data-nome="<?= e($col['nome']) ?>" aria-labelledby="col-<?= (int) $col['id'] ?>">
        <header class="border-b border-line px-3 py-2.5" style="border-top: 3px solid <?= e(preg_match('/^#[0-9a-fA-F]{6}$/', (string) $col['cor']) ? $col['cor'] : '#64748b') ?>; border-top-left-radius: .75rem; border-top-right-radius: .75rem">
          <div class="flex items-center justify-between gap-2">
            <h2 class="truncate text-sm font-semibold" id="col-<?= (int) $col['id'] ?>"><?= e($col['nome']) ?></h2>
            <span class="badge badge-gray tnum" data-col-qtd title="Oportunidades nesta etapa"><?= count($col['cards']) ?></span>
          </div>
          <div class="mt-1 flex items-baseline justify-between gap-2 text-xs text-ink-muted">
            <span class="tnum font-medium text-ink" data-col-total><?= e(money($col['total'])) ?></span>
            <span class="tnum" data-tip="Valor ponderado pela probabilidade da etapa (<?= (int) $col['probabilidade'] ?>%)"><span data-col-ponderado><?= e(money($col['ponderado'])) ?></span> · <?= (int) $col['probabilidade'] ?>%</span>
          </div>
        </header>
        <div class="flex min-h-[140px] flex-1 flex-col gap-2 p-2" data-list role="list" aria-label="Oportunidades em <?= e($col['nome']) ?>">
          <?php foreach ($col['cards'] as $c): ?>
            <?php $this->insert('crm/_card', ['c' => $c, 'podeEditar' => $podeEditar, 'colunas' => $colunas]) ?>
          <?php endforeach; ?>
          <p class="m-auto px-2 py-6 text-center text-xs text-ink-faint" data-col-vazia<?= $col['cards'] ? ' hidden' : '' ?>>
            <?= $podeEditar ? 'Nenhum negócio aqui. Arraste um cartão para esta etapa.' : 'Nenhum negócio nesta etapa.' ?>
          </p>
        </div>
        <?php if ($podeEditar): ?>
          <a class="mx-2 mb-2 flex items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 text-xs font-medium text-ink-muted hover:bg-surface hover:text-ink" href="<?= e(url('/crm/oportunidades/nova?etapa_id=' . (int) $col['id'])) ?>">
            <?= icon('plus', 'h-3.5 w-3.5') ?>Nova em <?= e($col['nome']) ?>
          </a>
        <?php endif; ?>
      </section>
    <?php endforeach; ?>
  </div>
  <?php if (!$resumo['qtd']): ?>
    <div class="card mt-2">
      <?php $this->insert('components/empty', [
          'icon' => 'target',
          'title' => $filtrado ? 'Nenhuma oportunidade com estes filtros' : 'Funil vazio',
          'text' => $filtrado ? 'Limpe os filtros ou procure pelo nome do cliente.' : 'Registre a primeira RFQ recebida: peça, material, cavidades e prazo desejado.',
          'action' => $podeEditar && !$filtrado ? '<a class="btn-primary" href="' . e(url('/crm/oportunidades/nova')) . '">' . icon('plus', 'h-4 w-4') . 'Nova oportunidade</a>' : '',
      ]) ?>
    </div>
  <?php endif; ?>
<?php endif; ?>

<div class="sr-only" aria-live="assertive" data-live></div>

<?php if ($podeEditar): ?>
  <?php $this->insert('crm/_proxima-dialog', ['sugestoes' => $sugestoes]) ?>
<?php endif; ?>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/crm.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
