<?php
/** @var \Erp\Core\View $this */
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$pctTxt = static fn (?int $v): string => $v === null ? '—' : Dec::format($v, 4, 0, 1) . '%';
$sem = static fn (array $s): string => $s['nivel'] === 'neutro'
    ? '<span class="text-ink-faint" title="Sem orçamento e sem realizado">—</span>'
    : '<span class="badge badge-dot badge-' . e($s['cor']) . '">' . e($s['rotulo']) . '</span>';
/** Barra de consumo: largura proporcional até 150%, marca em 100%. */
$barra = static function (array $s): string {
    if ($s['pct'] === null) {
        return '';
    }
    $w = max(0, min(100, intdiv(min($s['pct'], 1_500_000), 15_000)));
    $fill = ['green' => 'bg-emerald-500', 'yellow' => 'bg-amber-500', 'red' => 'bg-rose-500'][$s['cor']] ?? 'bg-slate-400';
    return '<div class="relative mt-1 h-1.5 w-full rounded-full bg-ink/5" aria-hidden="true"><div class="absolute inset-y-0 left-0 rounded-full ' . $fill . '" style="width:' . $w . '%"></div>'
        . '<div class="absolute inset-y-[-2px] w-px bg-ink/40" style="left:66.66%"></div></div>';
};
$v = $acomp['versao'];
$qsBase = ['ano' => $ano, 'mes' => $mes, 'versao' => $versaoId ?: null, 'cc' => $esc['cc'] ?: null];
$statusBadge = static fn (array $x): string => badge((string) $x['status'], ['RASCUNHO' => ['Rascunho', 'gray'], 'APROVADO' => ['Aprovado', 'green'], 'ENCERRADO' => ['Encerrado', 'blue']])
    . ((int) $x['vigente'] ? ' <span class="badge badge-indigo">Vigente</span>' : '');
$acoes = '<a class="btn-secondary" href="' . e(url('/controladoria/orcamento/exportar.csv', $qsBase)) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>';
if ($podeAprovar) {
    $acoes = '<a class="btn-secondary" href="' . e(url('/controladoria/orcamento/solicitacoes')) . '">' . icon('check', 'h-4 w-4') . 'Solicitações'
        . ($pendentes > 0 ? ' <span class="badge badge-yellow">' . $pendentes . '</span>' : '') . '</a>' . $acoes;
}
?>
<?php $this->insert('components/page-header', [
    'title' => 'Orçamento',
    'desc' => $v ? sprintf('%s · %s · %s de %d', $v['nome'], $v['status'] === 'APROVADO' ? 'aprovado' : 'em rascunho', mes_nome($mes), $ano) : 'Sem versão de orçamento para ' . $ano,
    'crumbs' => [['Controladoria'], ['Orçamento']],
    'actions' => $acoes,
]) ?>

<div class="tabs mb-4" role="tablist">
  <?php foreach (['acompanhamento' => 'Orçado x realizado', 'versoes' => 'Versões e grade', 'politicas' => 'Políticas de controle'] as $k => $rot): ?>
    <a class="tab <?= $aba === $k ? 'tab-active' : '' ?>" role="tab" aria-selected="<?= $aba === $k ? 'true' : 'false' ?>" href="<?= e(url('/controladoria/orcamento', $qsBase + ['aba' => $k === 'acompanhamento' ? null : $k])) ?>"><?= e($rot) ?><?php if ($k === 'politicas'): ?><span class="count"><?= count($politicas) ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</div>

<?php if ($aba === 'acompanhamento'): ?>
<div class="card mb-6 no-print">
  <form method="get" class="flex flex-wrap items-end gap-3 p-4" data-autosubmit aria-label="Filtros do orçado x realizado">
    <div>
      <label class="label" for="f-ano">Ano</label>
      <select class="select" id="f-ano" name="ano"><?= options(array_combine(array_map('strval', $anos), array_map('strval', $anos)), (string) $ano) ?></select>
    </div>
    <div>
      <label class="label" for="f-mes">Mês de referência</label>
      <select class="select" id="f-mes" name="mes"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>"<?= $m === $mes ? ' selected' : '' ?>><?= e(mes_nome($m)) ?></option><?php endfor; ?></select>
    </div>
    <?php if (count($doAno) > 1): ?>
    <div>
      <label class="label" for="f-versao">Versão</label>
      <select class="select" id="f-versao" name="versao">
        <option value="">Vigente</option>
        <?php foreach ($doAno as $x): ?><option value="<?= (int) $x['id'] ?>"<?= (int) $x['id'] === $versaoId ? ' selected' : '' ?>><?= e($x['nome']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>
    <div class="min-w-[220px]">
      <label class="label" for="f-cc">Centro de custo</label>
      <select class="select" id="f-cc" name="cc"><?= options($centros, $esc['cc'] ? (string) $esc['cc'] : '', $restrito ? 'Meus centros' : 'Todos os centros') ?></select>
    </div>
    <noscript><button class="btn-primary">Filtrar</button></noscript>
  </form>
</div>

<?php if ($restrito): ?>
  <div class="alert alert-info mb-4"><?= icon('info') ?><div>Você vê apenas os centros de custo que gerencia.</div></div>
<?php endif; ?>

<?php if (!$v): ?>
  <div class="card"><?php $this->insert('components/empty', [
      'title' => 'Nenhum orçamento para ' . $ano,
      'text' => 'Crie uma versão, preencha os valores mensais por conta e centro de custo e aprove: a partir daí o sistema compara com o realizado e alerta estouros.',
      'icon' => 'chart',
      'action' => $podeEditar ? '<a class="btn-primary" href="' . e(url('/controladoria/orcamento', ['aba' => 'versoes', 'ano' => $ano])) . '">Criar versão</a>' : null,
  ]) ?></div>
<?php else: ?>
  <?php $d = $acomp['despesas']; $r = $acomp['receitas']; ?>
  <div class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <div class="stat"><div class="stat-label">Custos e despesas em <?= e(mes_nome($mes)) ?></div>
      <div class="stat-value"><?= e(money($d['mes_real'])) ?></div>
      <div class="stat-foot"><?= $sem($d['mes_sem']) ?><span>de <?= e(money($d['mes_prev'])) ?> · <?= e($pctTxt($d['mes_sem']['pct'])) ?></span></div><?= $barra($d['mes_sem']) ?></div>
    <div class="stat"><div class="stat-label">Custos e despesas no acumulado</div>
      <div class="stat-value"><?= e(money($d['ac_real'])) ?></div>
      <div class="stat-foot"><?= $sem($d['ac_sem']) ?><span>de <?= e(money($d['ac_prev'])) ?> · <?= e($pctTxt($d['ac_sem']['pct'])) ?></span></div><?= $barra($d['ac_sem']) ?></div>
    <div class="stat"><div class="stat-label">Receitas no acumulado</div>
      <div class="stat-value"><?= e(money($r['ac_real'])) ?></div>
      <div class="stat-foot"><?= $sem($r['ac_sem']) ?><span>meta <?= e(money($r['ac_prev'])) ?> · <?= e($pctTxt($r['ac_sem']['pct'])) ?></span></div></div>
    <div class="stat"><div class="stat-label">Contas estouradas no mês</div>
      <div class="stat-value <?= $acomp['estouros'] > 0 ? 'text-bad' : '' ?>"><?= (int) $acomp['estouros'] ?></div>
      <div class="stat-foot"><span>Orçado no ano: <?= e(money($d['ano_prev'])) ?> em custos</span></div></div>
  </div>

  <?php if (!$acomp['linhas']): ?>
    <div class="card"><?php $this->insert('components/empty', ['title' => 'Nada orçado nem realizado neste recorte', 'text' => 'Troque o centro de custo ou o mês de referência.', 'icon' => 'search']) ?></div>
  <?php else: ?>
  <div class="card">
    <div class="card-header"><div><h2 class="card-title">Por conta</h2><p class="card-subtitle">Verde até 90% do orçado, amarelo até 100%, vermelho acima. Em receitas, leitura de atingimento da meta.</p></div></div>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead>
          <tr>
            <th scope="col" class="sticky left-0 z-10 min-w-[180px] bg-surface sm:min-w-[300px]">Conta</th>
            <th scope="col" class="num">Orçado no mês</th><th scope="col" class="num">Realizado</th><th scope="col" class="min-w-[140px]">Consumo do mês</th>
            <th scope="col" class="num">Orçado acum.</th><th scope="col" class="num">Realizado acum.</th><th scope="col" class="min-w-[140px]">Consumo acumulado</th>
            <th scope="col" class="num">Orçado no ano</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($acomp['linhas'] as $l): ?>
            <tr data-nivel="<?= e($l['mes_sem']['nivel']) ?>">
              <th scope="row" class="sticky left-0 z-10 bg-surface text-left font-normal">
                <span class="tnum text-ink-muted"><?= e($l['codigo']) ?></span> <span class="text-ink"><?= e($l['nome']) ?></span>
                <?php if ($l['receita']): ?><span class="badge badge-blue ml-1">Receita</span><?php endif; ?>
              </th>
              <td class="num tnum"><?= e(money($l['mes_prev'], false)) ?></td>
              <td class="num tnum"><?= e(money($l['mes_real'], false)) ?></td>
              <td><div class="flex items-center justify-between gap-2"><?= $sem($l['mes_sem']) ?><span class="tnum text-xs text-ink-muted"><?= e($pctTxt($l['mes_sem']['pct'])) ?></span></div><?= $barra($l['mes_sem']) ?></td>
              <td class="num tnum"><?= e(money($l['ac_prev'], false)) ?></td>
              <td class="num tnum"><?= e(money($l['ac_real'], false)) ?></td>
              <td><div class="flex items-center justify-between gap-2"><?= $sem($l['ac_sem']) ?><span class="tnum text-xs text-ink-muted"><?= e($pctTxt($l['ac_sem']['pct'])) ?></span></div><?= $barra($l['ac_sem']) ?></td>
              <td class="num tnum text-ink-muted"><?= e(money($l['ano_prev'], false)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr>
            <td class="sticky left-0 bg-canvas">Total de custos e despesas</td>
            <td class="num tnum"><?= e(money($d['mes_prev'], false)) ?></td><td class="num tnum"><?= e(money($d['mes_real'], false)) ?></td><td><?= $sem($d['mes_sem']) ?></td>
            <td class="num tnum"><?= e(money($d['ac_prev'], false)) ?></td><td class="num tnum"><?= e(money($d['ac_real'], false)) ?></td><td><?= $sem($d['ac_sem']) ?></td>
            <td class="num tnum"><?= e(money($d['ano_prev'], false)) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
  <?php endif; ?>
<?php endif; ?>

<?php elseif ($aba === 'versoes'): ?>
<div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
  <div class="card lg:col-span-2">
    <div class="card-header"><h2 class="card-title">Versões</h2></div>
    <?php if (!$versoes): ?>
      <?php $this->insert('components/empty', ['title' => 'Nenhuma versão criada', 'text' => 'Comece pelo orçamento do próximo ano ao lado.', 'icon' => 'chart']) ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th scope="col">Ano</th><th scope="col">Versão</th><th scope="col">Situação</th><th scope="col" class="num">Total orçado</th><th scope="col">Aprovação</th><th scope="col" class="actions"><span class="sr-only">Ações</span></th></tr></thead>
        <tbody>
          <?php foreach ($versoes as $x): ?>
            <tr data-href="<?= e(url('/controladoria/orcamento/versoes/' . (int) $x['id'])) ?>">
              <td class="tnum"><?= (int) $x['ano'] ?></td>
              <td><a class="font-medium text-ink hover:underline" href="<?= e(url('/controladoria/orcamento/versoes/' . (int) $x['id'])) ?>"><?= e($x['nome']) ?></a>
                <?php if ($x['observacoes']): ?><div class="text-xs text-ink-muted"><?= e($x['observacoes']) ?></div><?php endif; ?></td>
              <td><?= $statusBadge($x) ?></td>
              <td class="num tnum"><?= e(money(Dec::cents((string) $x['total']))) ?></td>
              <td class="text-xs text-ink-muted"><?= $x['aprovado_em'] ? e(dt($x['aprovado_em'])) . ' · ' . e((string) $x['aprovado_por_nome']) : '—' ?></td>
              <td class="actions"><a class="btn-ghost btn-sm" href="<?= e(url('/controladoria/orcamento/versoes/' . (int) $x['id'])) ?>"><?= $x['status'] === 'RASCUNHO' && $podeEditar ? 'Editar grade' : 'Ver grade' ?></a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
  <?php if ($podeEditar): ?>
  <form class="card self-start" method="post" action="<?= e(url('/controladoria/orcamento/versoes')) ?>" data-once>
    <?= csrf_field() ?>
    <div class="card-header"><h2 class="card-title">Nova versão</h2></div>
    <div class="card-body space-y-4">
      <div>
        <label class="label" for="nv-ano">Ano</label>
        <input class="<?= field_class('ano') ?>" id="nv-ano" name="ano" type="number" min="2000" max="2100" required value="<?= e((string) old('ano', (string) ((int) date('Y') + 1))) ?>" <?= field_aria('ano') ?>>
        <?= error_for('ano') ?>
      </div>
      <div>
        <label class="label" for="nv-nome">Nome</label>
        <input class="<?= field_class('nome') ?>" id="nv-nome" name="nome" maxlength="80" required placeholder="Orçamento <?= (int) date('Y') + 1 ?>" value="<?= e((string) old('nome')) ?>" <?= field_aria('nome') ?>>
        <?= error_for('nome') ?>
      </div>
      <div>
        <label class="label" for="nv-obs">Observações <span class="text-ink-faint">(opcional)</span></label>
        <textarea class="textarea" id="nv-obs" name="observacoes" rows="2" maxlength="500"><?= e((string) old('observacoes')) ?></textarea>
      </div>
      <p class="text-xs text-ink-muted">Para revisar um orçamento aprovado, abra a versão e use “Criar revisão”: os valores são copiados para um novo rascunho.</p>
    </div>
    <div class="card-footer"><button class="btn-primary" type="submit">Criar rascunho</button></div>
  </form>
  <?php endif; ?>
</div>

<?php else: ?>
<div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
  <div class="card lg:col-span-2">
    <div class="card-header"><div><h2 class="card-title">Políticas por conta e centro</h2>
      <p class="card-subtitle">Ao lançar uma despesa acima do orçado (mais a tolerância), o sistema alerta ou bloqueia e pede aprovação. Vale a regra mais específica; sem regra, vale a padrão das configurações.</p></div></div>
    <?php if (!$politicas): ?>
      <?php $this->insert('components/empty', ['title' => 'Sem políticas específicas', 'text' => 'Hoje vale apenas a regra padrão das configurações para todas as contas.', 'icon' => 'shield']) ?>
    <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th scope="col">Conta</th><th scope="col">Centro de custo</th><th scope="col">Ao estourar</th><th scope="col" class="num">Tolerância</th><th scope="col" class="actions"><span class="sr-only">Ações</span></th></tr></thead>
        <tbody>
          <?php foreach ($politicas as $p): ?>
            <tr>
              <td><?= $p['conta'] ? e($p['conta']) : '<span class="text-ink-muted">Todas as contas</span>' ?></td>
              <td><?= $p['centro'] ? e($p['centro']) : '<span class="text-ink-muted">Todos os centros</span>' ?></td>
              <td><?= $p['politica'] === 'BLOQUEIO' ? '<span class="badge badge-red">Bloqueia e pede aprovação</span>' : '<span class="badge badge-yellow">Alerta</span>' ?></td>
              <td class="num tnum"><?= e(pct($p['tolerancia_percentual'])) ?></td>
              <td class="actions">
                <?php if ($podeAprovar): ?>
                <form method="post" action="<?= e(url('/controladoria/orcamento/politicas/' . (int) $p['id'] . '/remover')) ?>" data-motivo="Remover política">
                  <?= csrf_field() ?><button class="btn-ghost btn-sm text-bad" type="submit">Remover</button>
                </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
  <?php if ($podeAprovar): ?>
  <form class="card self-start" method="post" action="<?= e(url('/controladoria/orcamento/politicas')) ?>" data-once>
    <?= csrf_field() ?>
    <div class="card-header"><h2 class="card-title">Nova política</h2></div>
    <div class="card-body space-y-4">
      <div>
        <label class="label" for="po-conta">Conta</label>
        <select class="<?= field_class('plano_conta_id', 'select') ?>" id="po-conta" name="plano_conta_id" <?= field_aria('plano_conta_id') ?>>
          <option value="">Todas as contas</option>
          <?php foreach ($contas as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (string) old('plano_conta_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['codigo'] . ' ' . $c['nome']) ?></option><?php endforeach; ?>
        </select>
        <?= error_for('plano_conta_id') ?>
      </div>
      <div>
        <label class="label" for="po-cc">Centro de custo</label>
        <select class="<?= field_class('centro_custo_id', 'select') ?>" id="po-cc" name="centro_custo_id" <?= field_aria('centro_custo_id') ?>>
          <option value="">Todos os centros</option>
          <?php foreach ($centrosTodos as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (string) old('centro_custo_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['codigo'] . ' ' . $c['nome']) ?></option><?php endforeach; ?>
        </select>
        <?= error_for('centro_custo_id') ?>
      </div>
      <div>
        <span class="label" id="lbl-pol">Ao estourar</span>
        <div class="segmented" role="radiogroup" aria-labelledby="lbl-pol">
          <label><input type="radio" class="sr-only" name="politica" value="ALERTA"<?= old('politica', 'ALERTA') === 'ALERTA' ? ' checked' : '' ?>>Alertar</label>
          <label><input type="radio" class="sr-only" name="politica" value="BLOQUEIO"<?= old('politica') === 'BLOQUEIO' ? ' checked' : '' ?>>Bloquear</label>
        </div>
        <?= error_for('politica') ?>
      </div>
      <div>
        <label class="label" for="po-tol">Tolerância (%)</label>
        <input class="<?= field_class('tolerancia') ?>" id="po-tol" name="tolerancia" inputmode="decimal" placeholder="0" value="<?= e((string) old('tolerancia')) ?>" <?= field_aria('tolerancia') ?>>
        <?= error_for('tolerancia') ?>
        <p class="help">Ex.: 5 permite gastar até 105% do orçado sem disparar.</p>
      </div>
    </div>
    <div class="card-footer"><button class="btn-primary" type="submit">Salvar política</button></div>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
