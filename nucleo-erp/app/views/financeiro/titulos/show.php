<?php
/**
 * Ficha do título: dados, origem (pedido/compra/OP e nota fiscal), baixas, rateio, parcelas, anexos e histórico.
 * @var \Erp\Core\View $this
 * @var string $title @var array<string,mixed> $t @var string $tipo @var string $rota @var list<array<string,mixed>> $rateio
 * @var list<array<string,mixed>> $baixas @var list<array<string,mixed>> $parcelas @var list<array<string,mixed>> $anexos
 * @var array<string,mixed>|null $origem @var list<array<string,mixed>> $historico @var bool $periodoAberto @var array<string,mixed> $opcoes
 */
use Erp\Http\Financeiro\Tela;
use Erp\Support\Dec;
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
$receber = $tipo === 'RECEBER';
$base = '/financeiro/' . $rota;
$id = (int) $t['id'];
$aberto = Tela::aberto($t);
$valor = Dec::cents((string) $t['valor_total']);
$liquidado = Dec::cents((string) $t['valor_liquidado']);
$saldo = $aberto ? $valor - $liquidado : 0;
$manual = $t['origem'] === 'MANUAL';
$semBaixas = $liquidado === 0 && !array_filter($baixas, static fn (array $b): bool => !(int) $b['estornada']);
$podeCancelar = can('financeiro.lancar') && $manual && $t['status'] !== 'CANCELADO' && !(int) $t['estornado'] && (int) $t['sinal'] === 1 && $semBaixas && $periodoAberto;
$podeEstornar = can('financeiro.estornar') && in_array($t['origem'], ['MANUAL', 'RECORRENCIA'], true) && $t['status'] !== 'CANCELADO' && !(int) $t['estornado'] && (int) $t['sinal'] === 1 && $semBaixas && !$periodoAberto;
[$prazo, $prazoCor] = $aberto ? Tela::prazo($t['data_vencimento']) : ['', ''];
$acoes = '';
if ($aberto && can('financeiro.baixar')) {
    $acoes .= '<button type="button" class="btn-primary" data-fin-baixar="' . json_attr(['id' => $id, 'url' => url($base . '/' . $id . '/baixar'), 'rotulo' => $t['descricao'], 'parceiro' => $t['parceiro'], 'saldo' => $saldo, 'forma' => $t['forma_pagamento_id'], 'conta' => $t['conta_financeira_id']]) . '">' . icon('check', 'h-4 w-4') . ($receber ? 'Receber' : 'Pagar') . '</button>';
}
if (can('financeiro.lancar') && Tela::editavel($t)) {
    $acoes .= '<a class="btn-secondary" href="' . e(url($base . '/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
$rotulos = ['descricao' => 'Descrição', 'valor_total' => 'Valor', 'data_vencimento' => 'Vencimento', 'data_competencia' => 'Competência', 'documento' => 'Documento',
    'plano_conta_id' => 'Conta do plano', 'parceiro_id' => 'Parceiro', 'status' => 'Situação', 'valor_liquidado' => 'Liquidado', 'observacoes' => 'Observações',
    'forma_pagamento_id' => 'Forma', 'conta_financeira_id' => 'Conta prevista', 'rateio' => 'Rateio', 'motivo' => 'Motivo', 'arquivo' => 'Arquivo'];
?>
<?php $this->insert('components/page-header', [
    'title' => $t['descricao'],
    'crumbs' => [[Tela::titulo($tipo), $base], ['#' . $id]],
    'actions' => $acoes,
]) ?>

<?php if ((int) $t['sinal'] === -1): ?>
  <div class="alert-info mb-4">Lançamento de estorno do título <a class="link" href="<?= e(url($base . '/' . (int) $t['estorno_de_id'])) ?>">#<?= (int) $t['estorno_de_id'] ?></a>.</div>
<?php elseif ($t['status'] === 'CANCELADO'): ?>
  <div class="alert-error mb-4">Cancelado em <?= e(dt($t['cancelado_em'])) ?><?= $t['cancelado_por_nome'] ? ' por ' . e($t['cancelado_por_nome']) : '' ?>. Motivo: <?= e($t['motivo_cancelamento']) ?></div>
<?php elseif ((int) $t['estornado']): ?>
  <div class="alert-warning mb-4">Título estornado: a correção foi lançada em período aberto. Veja o histórico.</div>
<?php endif; ?>

<div class="mb-4 grid gap-3 sm:grid-cols-3">
  <div class="stat"><div class="stat-label">Valor</div><div class="stat-value"><?= e(money($valor)) ?></div>
    <div class="stat-foot"><?= (int) $t['parcelas'] > 1 ? 'Parcela ' . (int) $t['parcela'] . ' de ' . (int) $t['parcelas'] : 'Parcela única' ?></div></div>
  <div class="stat"><div class="stat-label"><?= $receber ? 'Recebido' : 'Pago' ?></div><div class="stat-value text-good"><?= e(money($liquidado)) ?></div>
    <div class="stat-foot"><?= $t['data_pagamento'] ? 'Última baixa em ' . e(d($t['data_pagamento'])) : 'Nenhuma baixa' ?></div></div>
  <div class="stat"><div class="stat-label">Saldo em aberto</div><div class="stat-value <?= $prazoCor === 'text-bad' ? 'text-bad' : '' ?>"><?= e(money($saldo)) ?></div>
    <div class="stat-foot"><?= badge(Status::titulo($t), Status::TITULO) ?> <span class="<?= e($prazoCor) ?>"><?= e($prazo) ?></span></div></div>
</div>

<div class="grid gap-4 lg:grid-cols-3">
  <div class="space-y-4 lg:col-span-2">
    <section class="card">
      <div class="card-header"><h2 class="card-title">Dados</h2></div>
      <dl class="card-body grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
        <div><dt class="text-ink-muted"><?= $receber ? 'Cliente' : 'Fornecedor' ?></dt>
          <dd class="font-medium"><?php if ($t['parceiro_id']): ?><a class="link" href="<?= e(url('/cadastros/parceiros/' . (int) $t['parceiro_id'])) ?>"><?= e($t['parceiro']) ?></a><span class="ml-1 font-mono text-xs text-ink-muted"><?= e(doc_fmt($t['parceiro_documento'])) ?></span><?php else: ?>—<?php endif; ?></dd></div>
        <div><dt class="text-ink-muted">Origem</dt>
          <dd class="font-medium">
            <?php if ($origem): ?>
              <?php if ($origem['url']): ?><a class="link" href="<?= e(url($origem['url'])) ?>"><?= e($origem['rotulo']) ?></a><?php else: ?><?= e($origem['rotulo']) ?><?php endif; ?>
              <?php if ($origem['nota']): ?> · <?php if ($origem['nota_url']): ?><a class="link" href="<?= e(url($origem['nota_url'])) ?>"><?= e($origem['nota']) ?></a><?php else: ?><?= e($origem['nota']) ?><?php endif; ?><?php endif; ?>
            <?php else: ?>Lançamento manual<?php endif; ?>
          </dd></div>
        <div><dt class="text-ink-muted">Documento</dt><dd class="font-mono"><?= e($t['documento'] ?: '—') ?></dd></div>
        <div><dt class="text-ink-muted">Conta do plano</dt><dd><span class="font-mono text-xs"><?= e($t['pc_codigo']) ?></span> <?= e($t['pc_nome']) ?></dd></div>
        <div><dt class="text-ink-muted">Competência</dt><dd><?= e(d($t['data_competencia'])) ?> <span class="text-ink-muted">(<?= e(competencia($t['data_competencia'])) ?>)</span></dd></div>
        <div><dt class="text-ink-muted">Vencimento</dt><dd><?= e(d($t['data_vencimento'])) ?></dd></div>
        <div><dt class="text-ink-muted">Emissão</dt><dd><?= e(d($t['data_emissao']) ?: '—') ?></dd></div>
        <div><dt class="text-ink-muted">Forma / conta prevista</dt><dd><?= e($t['forma'] ?: 'Não informada') ?> · <?= e($t['conta'] ?: 'definir na baixa') ?></dd></div>
        <div><dt class="text-ink-muted">Lançado por</dt><dd><?= e($t['criado_por_nome'] ?: 'Sistema') ?> em <?= e(dt($t['criado_em'])) ?></dd></div>
        <?php if ($t['observacoes']): ?><div class="sm:col-span-2"><dt class="text-ink-muted">Observações</dt><dd class="whitespace-pre-line"><?= e($t['observacoes']) ?></dd></div><?php endif; ?>
      </dl>
    </section>

    <section class="card">
      <nav class="tabs px-4" data-tabs role="tablist">
        <a href="#baixas" class="tab" data-tab="baixas" role="tab">Baixas<span class="count"><?= count($baixas) ?></span></a>
        <a href="#rateio" class="tab" data-tab="rateio" role="tab">Rateio<span class="count"><?= count($rateio) ?></span></a>
        <?php if (count($parcelas) > 1): ?><a href="#parcelas" class="tab" data-tab="parcelas" role="tab">Parcelas<span class="count"><?= count($parcelas) ?></span></a><?php endif; ?>
        <a href="#historico" class="tab" data-tab="historico" role="tab">Histórico</a>
      </nav>
      <div data-tab-panel="baixas"><?php $this->insert('financeiro/titulos/_baixas', ['baixas' => $baixas, 'receber' => $receber]) ?></div>
      <div data-tab-panel="rateio" hidden>
        <div class="table-wrap"><table class="table table-compact">
          <thead><tr><th>Centro de custo</th><th class="text-right">%</th><th class="text-right">Valor</th></tr></thead>
          <tbody><?php foreach ($rateio as $r): ?><tr><td><span class="font-mono text-xs"><?= e($r['cc_codigo']) ?></span> <?= e($r['cc_nome']) ?></td><td class="text-right tnum"><?= e(pct($r['percentual'])) ?></td><td class="text-right tnum"><?= e(money($r['valor'])) ?></td></tr><?php endforeach; ?></tbody>
        </table></div>
      </div>
      <?php if (count($parcelas) > 1): ?>
        <div data-tab-panel="parcelas" hidden>
          <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Parcela</th><th>Descrição</th><th>Vencimento</th><th class="text-right">Valor</th><th class="text-right">Saldo</th><th>Situação</th></tr></thead>
            <tbody>
            <?php foreach ($parcelas as $p): $pa = Tela::aberto($p); ?>
              <tr class="<?= (int) $p['id'] === $id ? 'bg-brand-50' : '' ?>">
                <td class="tnum"><?= (int) $p['parcela'] ?>/<?= (int) $p['parcelas'] ?></td>
                <td><a class="link" href="<?= e(url($base . '/' . (int) $p['id'])) ?>"><?= e($p['descricao']) ?></a></td>
                <td class="tnum"><?= e(d($p['data_vencimento'])) ?></td>
                <td class="text-right tnum"><?= e(money($p['valor_total'])) ?></td>
                <td class="text-right tnum"><?= $pa ? e(money(Dec::cents((string) $p['valor_total']) - Dec::cents((string) $p['valor_liquidado']))) : '—' ?></td>
                <td><?= badge(Status::titulo($p), Status::TITULO) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
      <?php endif; ?>
      <div data-tab-panel="historico" hidden class="p-4"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?></div>
    </section>
  </div>

  <aside class="space-y-4">
    <?php $this->insert('financeiro/titulos/_anexos', ['anexos' => $anexos, 't' => $t, 'base' => $base]) ?>
    <?php if ($podeCancelar || $podeEstornar): ?>
      <section class="card">
        <div class="card-header"><h2 class="card-title">Corrigir</h2></div>
        <div class="card-body space-y-3 text-sm">
          <?php if ($podeCancelar): ?>
            <p class="text-ink-soft">Lançado por engano? O cancelamento tira o título das listas e dos relatórios; o motivo fica no histórico.</p>
            <form method="post" action="<?= e(url($base . '/' . $id . '/cancelar')) ?>" data-motivo="Cancelar título #<?= $id ?>"><?= csrf_field() ?>
              <button class="btn-danger-soft btn-sm"><?= icon('x-circle', 'h-4 w-4') ?>Cancelar título</button></form>
          <?php endif; ?>
          <?php if ($podeEstornar): ?>
            <p class="text-ink-soft">A competência está em período fechado: o estorno lança a correção em período aberto, sem mexer no mês fechado.</p>
            <form method="post" action="<?= e(url($base . '/' . $id . '/estornar')) ?>" data-motivo="Estornar título #<?= $id ?>"><?= csrf_field() ?>
              <button class="btn-danger-soft btn-sm"><?= icon('reply', 'h-4 w-4') ?>Estornar título</button></form>
          <?php endif; ?>
        </div>
      </section>
    <?php elseif ($aberto && !$manual): ?>
      <p class="panel-muted rounded-md p-3 text-sm text-ink-soft">Título gerado por <?= e(\Erp\Domain\Titulos::origemRotulo((string) $t['origem'])) ?>: para cancelar, cancele ou estorne o documento de origem.</p>
    <?php endif; ?>
  </aside>
</div>

<?php if ($aberto && can('financeiro.baixar')): ?>
  <?php $this->insert('financeiro/titulos/_baixa', ['receber' => $receber, 'opcoes' => $opcoes]) ?>
<?php endif; ?>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/financeiro.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
