<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\PlanoContas;

$this->layout('layouts/app', ['title' => $title]);
$v = $g['versao'];
$vid = (int) $v['id'];
$status = badge((string) $v['status'], ['RASCUNHO' => ['Rascunho', 'gray'], 'APROVADO' => ['Aprovado', 'green'], 'ENCERRADO' => ['Encerrado', 'blue']])
    . ((int) $v['vigente'] ? ' <span class="badge badge-indigo">Vigente</span>' : '');
$cel = static fn (?int $c): string => $c === null ? '' : money_input($c);
$fmt = static fn (int $c): string => money($c, false);

// Agrupa as contas por tipo (receitas, deduções, custos...) na ordem da DRE.
$grupos = [];
foreach ($g['contas'] as $c) {
    $grupos[$c['tipo']][] = $c;
}
$ordem = array_keys(PlanoContas::TIPOS);
uksort($grupos, static fn (string $a, string $b): int => array_search($a, $ordem, true) <=> array_search($b, $ordem, true));
$totGrupo = [];
foreach ($grupos as $tipo => $cs) {
    $totGrupo[$tipo] = array_fill(0, 13, 0);
    foreach ($cs as $c) {
        foreach ($c['meses'] as $m => $x) {
            $totGrupo[$tipo][$m] += (int) $x;
            $totGrupo[$tipo][0] += (int) $x;
        }
    }
}

$acoes = '';
if ($podeEditar && $v['status'] !== 'RASCUNHO') {
    $acoes .= '<form method="post" action="' . e(url('/controladoria/orcamento/versoes/' . $vid . '/copiar')) . '" class="inline-flex items-center gap-2" data-once>' . csrf_field()
        . '<label class="sr-only" for="rev-nome">Nome da revisão</label><input class="input input-sm w-48" id="rev-nome" name="nome" required maxlength="80" value="' . e($v['nome'] . ' — revisão') . '">'
        . '<button class="btn-secondary" type="submit">' . icon('copy', 'h-4 w-4') . 'Criar revisão</button></form>';
}
if ($podeAprovar && $v['status'] === 'RASCUNHO') {
    $acoes .= '<form method="post" action="' . e(url('/controladoria/orcamento/versoes/' . $vid . '/aprovar')) . '" data-confirm="Aprovar ' . e($v['nome']) . '? Ela passa a ser a versão vigente de ' . (int) $v['ano'] . ' e deixa de aceitar edição.">'
        . csrf_field() . '<button class="btn-primary" type="submit">' . icon('check', 'h-4 w-4') . 'Aprovar versão</button></form>';
}
?>
<?php $this->insert('components/page-header', [
    'title' => $v['nome'],
    'desc' => 'Orçamento ' . (int) $v['ano'] . ' · valores mensais por conta para o centro de custo selecionado',
    'crumbs' => [['Controladoria'], ['Orçamento', url('/controladoria/orcamento', ['aba' => 'versoes'])], [$v['nome']]],
    'actions' => $acoes,
]) ?>

<div class="mb-4 flex flex-wrap items-center gap-3">
  <div><?= $status ?></div>
  <?php if ($v['aprovado_em']): ?><span class="text-xs text-ink-muted">Aprovada em <?= e(dt($v['aprovado_em'])) ?></span><?php endif; ?>
  <?php if ($v['observacoes']): ?><span class="text-xs text-ink-muted">· <?= e($v['observacoes']) ?></span><?php endif; ?>
</div>

<div class="mb-4 flex gap-1 overflow-x-auto border-b border-line" role="tablist" aria-label="Centros de custo">
  <?php foreach ($centros as $c): $cid = (int) $c['id']; ?>
    <a class="tab <?= $cid === $cc ? 'tab-active' : '' ?>" role="tab" aria-selected="<?= $cid === $cc ? 'true' : 'false' ?>" href="<?= e(url('/controladoria/orcamento/versoes/' . $vid, ['cc' => $cid])) ?>">
      <span class="tnum text-ink-faint"><?= e($c['codigo']) ?></span> <?= e($c['nome']) ?>
      <?php if (!empty($totaisCc[$cid])): ?><span class="count tnum"><?= e(money($totaisCc[$cid], false)) ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
</div>

<?php if (!$editavel): ?>
  <div class="alert alert-info mb-4"><?= icon('lock') ?><div>
    <?= $v['status'] === 'RASCUNHO' ? 'Você pode consultar, mas não editar orçamentos.' : 'Versão aprovada: os valores estão travados. Para mudar, crie uma revisão (os valores são copiados para um novo rascunho).' ?>
  </div></div>
<?php endif; ?>

<?php if (has_error('versao')): ?><div class="alert alert-error mb-4"><?= icon('alert') ?><div><?= e(\Erp\Core\Session::errors()['versao'] ?? '') ?></div></div><?php endif; ?>

<form method="post" action="<?= e(url('/controladoria/orcamento/versoes/' . $vid)) ?>" class="card" <?= $editavel ? 'data-grade' : '' ?> aria-label="Grade do orçamento">
  <?= csrf_field() ?>
  <input type="hidden" name="cc" value="<?= $cc ?>">
  <input type="hidden" name="versao" value="<?= (int) $v['versao'] ?>">
  <div class="card-header">
    <div>
      <h2 class="card-title"><?= e($g['centro']['codigo'] . ' ' . $g['centro']['nome']) ?></h2>
      <p class="card-subtitle"><?= $editavel ? 'Enter desce, Shift+Enter sobe, Alt+setas mudam de mês. Células vazias = sem orçamento.' : 'Somente leitura.' ?></p>
    </div>
    <?php if ($editavel): ?>
      <div class="flex items-center gap-3">
        <span class="text-xs font-medium text-warn" data-grade-alterada hidden role="status">Alterações não salvas</span>
        <button class="btn-primary" type="submit"><?= icon('check', 'h-4 w-4') ?>Salvar grade</button>
      </div>
    <?php endif; ?>
  </div>
  <?php if (!$g['contas']): ?>
    <?php $this->insert('components/empty', ['title' => 'Nenhuma conta de resultado no plano', 'text' => 'Cadastre contas analíticas no plano de contas para orçar.', 'icon' => 'list']) ?>
  <?php else: ?>
  <div class="table-wrap max-h-[70vh] overflow-y-auto">
    <table class="table table-compact text-[13px]">
      <thead class="sticky top-0 z-20">
        <tr>
          <th scope="col" class="sticky left-0 z-30 min-w-[240px] bg-surface">Conta</th>
          <?php for ($m = 1; $m <= 12; $m++): ?><th scope="col" class="num min-w-[104px]"><?= e(mes_nome($m, true)) ?></th><?php endfor; ?>
          <th scope="col" class="num min-w-[120px]">Total</th>
          <?php if ($editavel): ?><th scope="col" class="actions"><span class="sr-only">Ações rápidas</span></th><?php endif; ?>
        </tr>
      </thead>
      <?php foreach ($grupos as $tipo => $cs): ?>
        <tbody>
          <tr class="bg-canvas/70">
            <th scope="rowgroup" class="sticky left-0 z-10 bg-canvas text-left text-xs font-semibold uppercase tracking-wide text-ink-muted"><?= e(PlanoContas::TIPOS[$tipo] ?? $tipo) ?></th>
            <?php for ($m = 1; $m <= 12; $m++): ?><td class="num tnum text-xs font-semibold text-ink-muted" data-total-grupo="<?= e($tipo) ?>" data-mes="<?= $m ?>"><?= e($fmt($totGrupo[$tipo][$m])) ?></td><?php endfor; ?>
            <td class="num tnum text-xs font-semibold text-ink" data-total-grupo="<?= e($tipo) ?>" data-mes="0"><?= e($fmt($totGrupo[$tipo][0])) ?></td>
            <?php if ($editavel): ?><td></td><?php endif; ?>
          </tr>
          <?php foreach ($cs as $c): $id = (int) $c['id']; $tot = array_sum(array_map('intval', $c['meses'])); ?>
            <tr>
              <th scope="row" class="sticky left-0 z-10 bg-surface text-left font-normal">
                <span class="tnum text-ink-muted"><?= e($c['codigo']) ?></span> <span class="text-ink"><?= e($c['nome']) ?></span>
                <?php if (!$c['ativo']): ?><span class="badge badge-gray ml-1">Inativa</span><?php endif; ?>
              </th>
              <?php for ($m = 1; $m <= 12; $m++): $k = 'v[' . $id . '][' . $m . ']'; ?>
                <td class="px-1">
                  <?php if ($editavel): ?>
                    <input class="<?= field_class($k) ?> input-sm input-num w-full" name="<?= e($k) ?>" value="<?= e((string) old($k, $cel($c['meses'][$m]))) ?>" data-mask="money"
                      data-conta="<?= $id ?>" data-mes="<?= $m ?>" data-grupo="<?= e($tipo) ?>" aria-label="<?= e($c['nome'] . ' — ' . mes_nome($m)) ?>" <?= field_aria($k) ?>>
                    <?= error_for($k) ?>
                  <?php else: ?>
                    <span class="block text-right tnum <?= $c['meses'][$m] === null ? 'text-ink-faint' : '' ?>"><?= $c['meses'][$m] === null ? '—' : e($fmt($c['meses'][$m])) ?></span>
                  <?php endif; ?>
                </td>
              <?php endfor; ?>
              <td class="num tnum font-medium text-ink" data-total-conta="<?= $id ?>"><?= e($fmt($tot)) ?></td>
              <?php if ($editavel): ?>
                <td class="actions">
                  <details class="relative">
                    <summary class="btn-ghost btn-xs cursor-pointer list-none" aria-label="Ações rápidas para <?= e($c['nome']) ?>"><?= icon('dots', 'h-4 w-4') ?></summary>
                    <div class="absolute right-0 z-40 mt-1 w-60 rounded-lg border border-line bg-surface p-1 text-left shadow-lg">
                      <button type="button" class="block w-full rounded px-3 py-2 text-left text-[13px] hover:bg-canvas" data-acao="copiar" data-linha="<?= $id ?>">Repetir o 1º valor nos meses seguintes</button>
                      <button type="button" class="block w-full rounded px-3 py-2 text-left text-[13px] hover:bg-canvas" data-acao="distribuir" data-linha="<?= $id ?>">Distribuir valor anual em 12 meses</button>
                      <button type="button" class="block w-full rounded px-3 py-2 text-left text-[13px] hover:bg-canvas" data-acao="crescer" data-linha="<?= $id ?>">Crescer % ao mês a partir de janeiro</button>
                      <button type="button" class="block w-full rounded px-3 py-2 text-left text-[13px] text-bad hover:bg-canvas" data-acao="zerar" data-linha="<?= $id ?>">Zerar a linha</button>
                    </div>
                  </details>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      <?php endforeach; ?>
    </table>
  </div>
  <?php if ($editavel): ?>
    <div class="card-footer"><span class="mr-auto text-xs text-ink-muted">Cada célula alterada fica registrada na auditoria com o valor anterior.</span><button class="btn-primary" type="submit">Salvar grade</button></div>
  <?php endif; ?>
  <?php endif; ?>
</form>

<div class="card mt-6">
  <div class="card-header"><h2 class="card-title">Histórico da versão</h2></div>
  <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?></div>
</div>

<script src="<?= e(asset('js/controladoria.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
