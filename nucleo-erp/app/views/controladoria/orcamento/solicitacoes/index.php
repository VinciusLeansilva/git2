<?php
/** @var \Erp\Core\View $this */
use Erp\Http\Controladoria\SolicitacoesController as S;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$abas = ['PENDENTE' => 'Pendentes', 'APROVADA' => 'Aprovadas', 'REJEITADA' => 'Rejeitadas', 'todas' => 'Todas'];
?>
<?php $this->insert('components/page-header', [
    'title' => 'Solicitações acima do orçamento',
    'desc' => 'Despesas bloqueadas pela política de orçamento. Ao aprovar, o título é lançado no contas a pagar sem nova checagem.',
    'crumbs' => [['Controladoria'], ['Orçamento', url('/controladoria/orcamento')], ['Solicitações']],
]) ?>

<div class="tabs mb-4" role="tablist">
  <?php foreach ($abas as $k => $rot): ?>
    <a class="tab <?= $status === $k ? 'tab-active' : '' ?>" role="tab" aria-selected="<?= $status === $k ? 'true' : 'false' ?>" href="<?= e(url('/controladoria/orcamento/solicitacoes', ['status' => $k === 'PENDENTE' ? null : $k])) ?>">
      <?= e($rot) ?><?php if ($k !== 'todas'): ?><span class="count"><?= (int) ($contagem[$k] ?? 0) ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
</div>

<div class="card">
  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', $status === 'PENDENTE'
        ? ['title' => 'Nenhuma despesa esperando decisão', 'text' => 'Quando alguém lançar uma despesa acima do orçamento numa conta com bloqueio, o pedido aparece aqui.', 'icon' => 'check-circle']
        : ['title' => 'Nada por aqui', 'text' => 'Nenhuma solicitação nesta situação.', 'icon' => 'inbox']) ?>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <?= sort_th('Pedido em', 'criado_em', $lista['sort']) ?>
          <th scope="col">Despesa</th>
          <th scope="col">Conta / centro</th>
          <?= sort_th('Valor', 'valor', $lista['sort'], 'num') ?>
          <?= sort_th('Acima do orçado', 'excedente', $lista['sort'], 'num') ?>
          <th scope="col">Situação</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($lista['rows'] as $s): $link = url('/controladoria/orcamento/solicitacoes/' . (int) $s['id']); ?>
          <tr data-href="<?= e($link) ?>">
            <td class="whitespace-nowrap text-ink-muted"><?= e(dt($s['criado_em'])) ?></td>
            <td><a class="font-medium text-ink hover:underline" href="<?= e($link) ?>"><?= e($s['descricao']) ?></a><div class="text-xs text-ink-muted">por <?= e($s['solicitante']) ?></div></td>
            <td class="text-[13px]"><span class="tnum text-ink-muted"><?= e($s['conta_codigo']) ?></span> <?= e($s['conta_nome']) ?>
              <?php if ($s['cc_nome']): ?><div class="text-xs text-ink-muted"><?= e($s['cc_codigo'] . ' ' . $s['cc_nome']) ?></div><?php endif; ?></td>
            <td class="num tnum"><?= e(money(Dec::cents((string) $s['valor_total']))) ?></td>
            <td class="num tnum text-bad"><?= e(money(Dec::cents((string) $s['excedente']))) ?></td>
            <td><?= badge((string) $s['status'], S::STATUS) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
