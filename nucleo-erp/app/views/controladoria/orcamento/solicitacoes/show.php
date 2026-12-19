<?php
/** @var \Erp\Core\View $this */
use Erp\Http\Controladoria\SolicitacoesController as S;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $s['id'];
$valor = Dec::cents((string) $s['valor_total']);
$exc = Dec::cents((string) $s['excedente']);
$pctRateio = static function (mixed $p): string {
    if ($p === null || $p === '') {
        return '';
    }
    return is_int($p) ? pct($p) : e((string) $p) . '%';
};
?>
<?php $this->insert('components/page-header', [
    'title' => $s['descricao'],
    'desc' => 'Solicitação #' . $id . ' · pedida por ' . $s['solicitante'] . ' em ' . dt($s['criado_em']),
    'crumbs' => [['Controladoria'], ['Solicitações', url('/controladoria/orcamento/solicitacoes')], ['#' . $id]],
]) ?>

<div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
  <div class="space-y-6 lg:col-span-2">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Despesa pedida</h2><?= badge((string) $s['status'], S::STATUS) ?></div>
      <dl class="grid grid-cols-1 gap-x-6 gap-y-4 p-5 text-sm sm:grid-cols-2">
        <div><dt class="text-xs text-ink-muted">Valor total</dt><dd class="text-xl font-semibold tnum text-ink"><?= e(money($valor)) ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Acima do orçado</dt><dd class="text-xl font-semibold tnum text-bad"><?= e(money($exc)) ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Conta</dt><dd><span class="tnum text-ink-muted"><?= e($s['conta_codigo']) ?></span> <?= e($s['conta_nome']) ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Centro de custo principal</dt><dd><?= $s['cc_nome'] ? e($s['cc_codigo'] . ' ' . $s['cc_nome']) : '—' ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Fornecedor</dt><dd><?= $parceiro ? e((string) $parceiro) : '—' ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Competência / vencimento</dt><dd class="tnum"><?= e(competencia($payload['data_competencia'] ?? null)) ?> · <?= e(d($payload['data_vencimento'] ?? null)) ?></dd></div>
        <?php if (!empty($payload['documento'])): ?><div><dt class="text-xs text-ink-muted">Documento</dt><dd><?= e((string) $payload['documento']) ?></dd></div><?php endif; ?>
        <div class="sm:col-span-2"><dt class="text-xs text-ink-muted">Justificativa do solicitante</dt><dd class="mt-1 whitespace-pre-line rounded-lg bg-canvas px-3 py-2 text-ink"><?= e($s['justificativa']) ?></dd></div>
      </dl>
      <?php if ($rateio): ?>
        <div class="border-t border-line px-5 py-4">
          <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-muted">Rateio</h3>
          <ul class="space-y-1 text-sm">
            <?php foreach ($rateio as $r): ?><li class="flex justify-between gap-3"><span><?= e($r['centro']) ?></span><span class="tnum text-ink-muted"><?= $r['valor'] !== null ? e(money($r['valor'])) : $pctRateio($r['percentual']) ?></span></li><?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
      <?php if ($parcelas): ?>
        <div class="border-t border-line px-5 py-4">
          <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-muted"><?= e(plural(count($parcelas), 'parcela', 'parcelas')) ?></h3>
          <ul class="space-y-1 text-sm">
            <?php foreach ($parcelas as $i => $p): ?><li class="flex justify-between gap-3"><span><?= $i + 1 ?>ª · <?= e(d((string) ($p['vencimento'] ?? ''))) ?></span><span class="tnum"><?= e(money((int) ($p['valor'] ?? 0))) ?></span></li><?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($consumo): ?>
    <div class="card">
      <div class="card-header"><div><h2 class="card-title">Orçamento da conta no centro · <?= e(mes_nome($consumo['mes'])) ?>/<?= (int) $consumo['ano'] ?></h2>
        <p class="card-subtitle">Situação atual, sem esta despesa.</p></div>
        <span class="badge badge-dot badge-<?= e($consumo['sem']['cor']) ?>"><?= e($consumo['sem']['rotulo']) ?></span></div>
      <dl class="grid grid-cols-3 gap-4 p-5 text-sm">
        <div><dt class="text-xs text-ink-muted">Orçado</dt><dd class="tnum font-medium"><?= e(money($consumo['previsto'])) ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Já realizado</dt><dd class="tnum font-medium"><?= e(money($consumo['realizado'])) ?></dd></div>
        <div><dt class="text-xs text-ink-muted">Com esta despesa</dt><dd class="tnum font-medium <?= $consumo['realizado'] + $valor > $consumo['previsto'] ? 'text-bad' : '' ?>"><?= e(money($consumo['realizado'] + $valor)) ?></dd></div>
      </dl>
    </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Histórico</h2></div>
      <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico]) ?></div>
    </div>
  </div>

  <div class="space-y-6">
    <?php if ($s['status'] !== 'PENDENTE'): ?>
      <div class="card card-body text-sm">
        <h2 class="card-title mb-2"><?= $s['status'] === 'APROVADA' ? 'Aprovada' : 'Rejeitada' ?></h2>
        <p class="text-ink-muted">Por <?= e((string) $s['decisor']) ?> em <?= e(dt($s['decidido_em'])) ?>.</p>
        <?php if ($s['parecer']): ?><p class="mt-3 whitespace-pre-line rounded-lg bg-canvas px-3 py-2"><?= e($s['parecer']) ?></p><?php endif; ?>
        <?php if ($s['lancamento_id'] && $podeTitulo): ?>
          <a class="btn-secondary mt-4" href="<?= e(url('/financeiro/pagar/' . (int) $s['lancamento_id'])) ?>"><?= icon('external', 'h-4 w-4') ?>Ver título no contas a pagar</a>
        <?php endif; ?>
      </div>
    <?php elseif ($podeDecidir): ?>
      <?php if ($propria): ?>
        <div class="alert alert-warning"><?= icon('alert') ?><div>Você fez este pedido: outra pessoa com permissão de aprovação precisa decidir.</div></div>
      <?php else: ?>
      <form class="card" method="post" action="<?= e(url('/controladoria/orcamento/solicitacoes/' . $id . '/aprovar')) ?>" data-confirm="Aprovar e lançar <?= e(money($valor)) ?> no contas a pagar?">
        <?= csrf_field() ?>
        <div class="card-header"><h2 class="card-title">Decidir</h2></div>
        <div class="card-body">
          <label class="label" for="parecer">Parecer <span class="text-ink-faint">(opcional na aprovação)</span></label>
          <textarea class="textarea" id="parecer" name="parecer" maxlength="500" rows="3"></textarea>
        </div>
        <div class="card-footer"><button class="btn-primary" type="submit"><?= icon('check', 'h-4 w-4') ?>Aprovar e lançar</button></div>
      </form>
      <form method="post" action="<?= e(url('/controladoria/orcamento/solicitacoes/' . $id . '/rejeitar')) ?>" data-motivo="Rejeitar solicitação">
        <?= csrf_field() ?>
        <button class="btn-danger w-full" type="submit"><?= icon('x', 'h-4 w-4') ?>Rejeitar com parecer</button>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <div class="card card-body text-sm text-ink-muted">Aguardando decisão de um aprovador do orçamento.</div>
    <?php endif; ?>
  </div>
</div>
