<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Estoque;
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $c['id'];
$st = (string) $c['status'];
$hoje = date('Y-m-d');
$atrasado = $st === 'APROVADO' && $c['previsao_entrega'] && $c['previsao_entrega'] < $hoje;
$consumo = $itens !== [] && array_filter($itens, static fn ($i) => (int) $i['controla_estoque'] && $i['produto_tipo'] !== 'SERVICO') === [];

$acoes = '';
if ($pode['duplicar']) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/compras/nova?copiar=' . $id)) . '">' . icon('copy', 'h-4 w-4') . 'Repetir pedido</a>';
}
$acoes .= '<button type="button" class="btn-secondary" data-print>' . icon('printer', 'h-4 w-4') . 'Imprimir</button>';
if ($pode['editar']) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/compras/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
if ($pode['receber']) {
    $acoes .= '<button type="button" class="btn-primary" data-dialog-open="#receber-dialog">' . icon('truck', 'h-4 w-4') . 'Receber mercadoria</button>';
}

$etapas = [
    ['RASCUNHO', 'Rascunho', $c['criado_por_nome'], $c['criado_em']],
    ['AGUARDANDO_APROVACAO', 'Aguardando aprovação', null, null],
    ['APROVADO', 'Aprovado', $c['aprovado_por_nome'], $c['aprovado_em']],
    ['RECEBIDO', 'Recebido', null, $c['recebido_em']],
];
$ordem = ['RASCUNHO' => 0, 'AGUARDANDO_APROVACAO' => 1, 'APROVADO' => 2, 'RECEBIDO' => 3];
$atual = $ordem[$st] ?? -1;
$rotulos = [
    'status' => 'Situação', 'fornecedor_id' => 'Fornecedor', 'data_emissao' => 'Emissão', 'previsao_entrega' => 'Previsão de entrega',
    'deposito_id' => 'Depósito', 'plano_conta_id' => 'Conta', 'centro_custo_id' => 'Centro de custo', 'total' => 'Total',
    'condicao_pagamento' => 'Condição de pagamento', 'observacoes' => 'Observações', 'nfe_numero' => 'NF número', 'nfe_serie' => 'NF série',
    'nfe_chave' => 'Chave da NF-e', 'recebido_em' => 'Recebido em', 'motivo_cancelamento' => 'Motivo do cancelamento',
];
$fone = $c['fornecedor_celular'] ?: $c['fornecedor_telefone'];
?>
<?php $this->insert('components/page-header', [
    'title' => 'Pedido de compra #' . $c['numero'],
    'desc' => $c['fornecedor_nome'] . ' · emitido em ' . d($c['data_emissao']),
    'crumbs' => [['Compras', '/compras'], ['#' . $c['numero']]],
    'actions' => $acoes,
]) ?>

<div class="mb-6 flex flex-wrap items-center gap-2">
  <?= badge($st, Status::COMPRA) ?>
  <?php if ($consumo): ?><span class="badge badge-purple">Serviço/consumo — não entra no estoque</span><?php endif; ?>
  <?php if ($c['nfe_numero']): ?><span class="badge badge-gray">NF <?= e((string) $c['nfe_numero']) ?><?= $c['nfe_serie'] !== null ? '/' . e((string) $c['nfe_serie']) : '' ?></span><?php endif; ?>
  <?= demo_badge($c) ?>
</div>

<?php if ($st === 'CANCELADO'): ?>
  <div class="alert alert-danger mb-6" role="status">
    <?= icon('ban', 'h-5 w-5 shrink-0') ?>
    <div>
      <p class="font-medium">Pedido cancelado em <?= e(dt($c['cancelado_em'])) ?><?= $c['cancelado_por_nome'] ? ' por ' . e($c['cancelado_por_nome']) : '' ?>.</p>
      <?php if ($c['motivo_cancelamento']): ?><p class="text-sm">Motivo: <?= e($c['motivo_cancelamento']) ?></p><?php endif; ?>
    </div>
  </div>
<?php elseif ($atrasado): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('clock', 'h-5 w-5 shrink-0') ?>
    <div>
      <p class="font-medium">Entrega atrasada <?= e(plural((int) ((strtotime($hoje) - strtotime($c['previsao_entrega'])) / 86400), 'dia', 'dias')) ?> (previsão <?= e(d($c['previsao_entrega'])) ?>).</p>
      <p class="text-sm">Cobre o fornecedor<?= $fone ? ': ' . e(phone_fmt($fone)) : '' ?><?= $c['fornecedor_email'] ? ' · ' . e($c['fornecedor_email']) : '' ?>.</p>
    </div>
  </div>
<?php endif; ?>

<?php if ($st !== 'CANCELADO'): ?>
  <ol class="card mb-6 grid grid-cols-2 gap-px overflow-hidden bg-line p-0 sm:grid-cols-4" aria-label="Etapas do pedido">
    <?php foreach ($etapas as $n => [$k, $rot, $quem, $quando]): $feito = $n <= $atual; ?>
      <li class="bg-surface px-4 py-3 <?= $n === $atual ? 'ring-2 ring-inset ring-brand-500' : '' ?>" <?= $n === $atual ? 'aria-current="step"' : '' ?>>
        <p class="flex items-center gap-2 text-sm font-medium <?= $feito ? 'text-ink' : 'text-ink-muted' ?>">
          <span class="grid h-5 w-5 place-items-center rounded-full text-xs <?= $feito ? 'bg-brand-600 text-white' : 'bg-line text-ink-muted' ?>"><?= $feito && ($n < $atual || $st === 'RECEBIDO') ? icon('check', 'h-3 w-3') : $n + 1 ?></span>
          <?= e($rot) ?>
        </p>
        <?php if ($feito && ($quem || $quando)): ?>
          <p class="mt-1 text-xs text-ink-muted"><?= $quando ? e(dt($quando)) : '' ?><?= $quem ? ' · ' . e($quem) : '' ?></p>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_320px]">
  <div class="card" data-tabs>
    <div class="tabs px-4" role="tablist">
      <button type="button" class="tab tab-active" role="tab" data-tab="itens">Itens <span class="count"><?= count($itens) ?></span></button>
      <button type="button" class="tab" role="tab" data-tab="parcelas">Parcelas e títulos <span class="count"><?= count($parcelas) ?></span></button>
      <button type="button" class="tab" role="tab" data-tab="movimentos">Estoque <span class="count"><?= count($movimentos) ?></span></button>
      <button type="button" class="tab" role="tab" data-tab="historico">Histórico</button>
    </div>

    <div data-tab-panel="itens" role="tabpanel">
      <div class="table-wrap">
        <table class="table">
          <thead><tr>
            <th>Produto</th><th class="text-right">Quantidade</th>
            <?php if ($verCustos): ?><th class="text-right">Custo unit.</th><th class="text-right">Total</th><th class="text-right" title="Custo que entra no estoque, com IPI, ST e frete rateado">Custo de entrada</th><?php endif; ?>
          </tr></thead>
          <tbody>
          <?php foreach ($itens as $i): ?>
            <tr>
              <td>
                <a class="link font-medium" href="<?= e(url('/estoque/produtos/' . (int) $i['produto_id'])) ?>"><?= e($i['codigo']) ?></a>
                <span class="text-ink"><?= e($i['produto_nome']) ?></span>
                <?php if ($i['descricao'] !== $i['produto_nome']): ?><p class="text-sm text-ink-muted"><?= e($i['descricao']) ?></p><?php endif; ?>
                <?php if ($i['codigo_fornecedor']): ?><p class="text-xs text-ink-muted">Cód. no fornecedor: <?= e($i['codigo_fornecedor']) ?></p><?php endif; ?>
                <?php if ($i['produto_tipo'] === 'SERVICO' || !(int) $i['controla_estoque']): ?><span class="badge badge-gray mt-1">Não controla estoque</span><?php endif; ?>
              </td>
              <td class="tnum text-right whitespace-nowrap"><?= e(qty($i['quantidade'])) ?> <?= e($i['unidade']) ?></td>
              <?php if ($verCustos): ?>
                <td class="tnum text-right"><?= e(Erp\Support\Dec::format(Erp\Support\Dec::e4($i['custo_unitario']), 4, 2, 4)) ?></td>
                <td class="tnum text-right"><?= e(money($i['total'])) ?></td>
                <td class="tnum text-right"><?= $i['custo_entrada_unitario'] !== null ? e(Erp\Support\Dec::format(Erp\Support\Dec::e4($i['custo_entrada_unitario']), 4, 2, 4)) : '<span class="text-ink-muted">—</span>' ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <?php if ($verCustos): ?>
            <tfoot class="text-sm">
              <tr><td colspan="3" class="text-right text-ink-muted">Subtotal</td><td class="tnum text-right"><?= e(money($c['subtotal'])) ?></td><td></td></tr>
              <?php foreach (['desconto' => 'Desconto', 'frete' => 'Frete', 'seguro' => 'Seguro', 'outras_despesas' => 'Outras despesas', 'ipi' => 'IPI', 'icms_st' => 'ICMS ST'] as $k => $rot): ?>
                <?php if ((float) $c[$k] !== 0.0): ?><tr><td colspan="3" class="text-right text-ink-muted"><?= e($rot) ?></td><td class="tnum text-right"><?= $k === 'desconto' ? '−' : '' ?><?= e(money($c[$k])) ?></td><td></td></tr><?php endif; ?>
              <?php endforeach; ?>
              <tr class="font-semibold"><td colspan="3" class="text-right">Total do pedido</td><td class="tnum text-right"><?= e(money($c['total'])) ?></td><td></td></tr>
            </tfoot>
          <?php endif; ?>
        </table>
      </div>
      <?php if (!$verCustos): ?><p class="px-4 py-3 text-sm text-ink-muted"><?= icon('lock', 'h-4 w-4 inline') ?> Valores e custos visíveis apenas para quem tem a permissão de ver custos.</p><?php endif; ?>
    </div>

    <div data-tab-panel="parcelas" role="tabpanel" hidden>
      <?php if ($parcelas === []): ?>
        <?php $this->insert('components/empty', ['icon' => 'calendar', 'title' => 'Sem parcelas', 'text' => 'As parcelas são definidas no pedido e viram títulos a pagar no recebimento.']) ?>
      <?php else: ?>
        <div class="table-wrap">
          <table class="table">
            <thead><tr><th>Parcela</th><th>Vencimento</th><th>Forma</th><?php if ($verCustos): ?><th class="text-right">Valor</th><?php endif; ?><th>Título a pagar</th></tr></thead>
            <tbody>
            <?php foreach ($parcelas as $p): ?>
              <tr>
                <td class="tnum"><?= (int) $p['numero'] ?>/<?= count($parcelas) ?></td>
                <td class="tnum"><?= e(d($p['data_vencimento'] ?? $p['vencimento'])) ?></td>
                <td><?= e($p['forma_nome'] ?? 'A definir') ?></td>
                <?php if ($verCustos): ?><td class="tnum text-right"><?= e(money($p['valor'])) ?></td><?php endif; ?>
                <td>
                  <?php if ($p['lancamento_id']): ?>
                    <a class="link" href="<?= e(url('/financeiro/pagar/' . (int) $p['lancamento_id'])) ?>">#<?= (int) $p['lancamento_id'] ?></a>
                    <?= Status::titulo(['status' => $p['titulo_status'], 'data_vencimento' => $p['data_vencimento'], 'estornado' => $p['estornado'], 'valor_liquidado' => $p['valor_liquidado']]) ?>
                  <?php else: ?>
                    <span class="text-sm text-ink-muted">Gerado ao receber</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div data-tab-panel="movimentos" role="tabpanel" hidden>
      <?php if ($movimentos === []): ?>
        <?php $this->insert('components/empty', ['icon' => 'box', 'title' => $consumo ? 'Compra de serviço/consumo' : 'Ainda sem entrada no estoque', 'text' => $consumo ? 'Este pedido não movimenta estoque: o valor vai para a conta escolhida.' : 'As entradas aparecem aqui quando a mercadoria for recebida.']) ?>
      <?php else: ?>
        <div class="table-wrap">
          <table class="table table-compact">
            <thead><tr><th>Data</th><th>Produto</th><th>Tipo</th><th class="text-right">Quantidade</th><?php if ($verCustos): ?><th class="text-right">Custo unit.</th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($movimentos as $m): ?>
              <tr>
                <td class="tnum"><?= e(dt($m['data'])) ?></td>
                <td><a class="link" href="<?= e(url('/estoque/produtos/' . (int) ($m['produto_id'] ?? 0))) ?>"><?= e($m['codigo']) ?></a> <?= e($m['produto_nome']) ?></td>
                <td><?= $m['tipo'] === 'ESTORNO' ? '<span class="badge badge-red">Estorno</span>' : '<span class="badge badge-green">Entrada</span>' ?></td>
                <td class="tnum text-right <?= (float) $m['quantidade'] < 0 ? 'money-neg' : '' ?>"><?= e(qty($m['quantidade'])) ?> <?= e($m['unidade']) ?></td>
                <?php if ($verCustos): ?><td class="tnum text-right"><?= e(Erp\Support\Dec::format(Erp\Support\Dec::e4($m['custo_unitario']), 4, 2, 4)) ?></td><?php endif; ?>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div data-tab-panel="historico" role="tabpanel" class="card-body" hidden>
      <?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?>
    </div>
  </div>

  <aside class="space-y-4">
    <div class="card card-body">
      <h2 class="text-sm font-semibold text-ink-muted">Fornecedor</h2>
      <p class="mt-1 font-medium"><a class="link" href="<?= e(url('/cadastros/parceiros/' . (int) $c['fornecedor_id'])) ?>"><?= e($c['fornecedor_nome']) ?></a></p>
      <?php if ($c['fornecedor_doc']): ?><p class="text-sm text-ink-muted"><?= e(doc_fmt($c['fornecedor_doc'])) ?></p><?php endif; ?>
      <?php if ($fone): ?><p class="mt-2 text-sm"><?= e(phone_fmt($fone)) ?> · <a class="link" href="<?= e(whatsapp_link($fone, 'Olá! Sobre o pedido de compra #' . $c['numero'] . ' da ' . 'nossa empresa.')) ?>" target="_blank" rel="noopener">WhatsApp</a></p><?php endif; ?>
      <?php if ($c['fornecedor_email']): ?><p class="text-sm"><a class="link" href="mailto:<?= e($c['fornecedor_email']) ?>"><?= e($c['fornecedor_email']) ?></a></p><?php endif; ?>
    </div>

    <div class="card card-body">
      <h2 class="text-sm font-semibold text-ink-muted">Dados do pedido</h2>
      <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
        <dt class="text-ink-muted">Entrega</dt><dd><?= $c['previsao_entrega'] ? e(d($c['previsao_entrega'])) : '—' ?></dd>
        <?php if ($c['recebido_em']): ?><dt class="text-ink-muted">Recebido</dt><dd><?= e(dt($c['recebido_em'])) ?></dd><?php endif; ?>
        <dt class="text-ink-muted">Destino</dt><dd><?= $consumo ? e(trim(($c['conta_codigo'] ?? '') . ' ' . ($c['conta_nome'] ?? ''))) ?: 'Conta padrão' : e($c['deposito_nome']) ?></dd>
        <?php if ($c['centro_nome']): ?><dt class="text-ink-muted">Centro</dt><dd><?= e($c['centro_nome']) ?></dd><?php endif; ?>
        <dt class="text-ink-muted">Pagamento</dt><dd><?= e($c['condicao_pagamento'] ?: '—') ?></dd>
        <dt class="text-ink-muted">Comprador</dt><dd><?= e($c['comprador_nome'] ?? $c['criado_por_nome'] ?? '—') ?></dd>
        <?php if ($c['nfe_chave']): ?><dt class="text-ink-muted">Chave</dt><dd class="break-all font-mono text-xs"><?= e($c['nfe_chave']) ?></dd><?php endif; ?>
      </dl>
    </div>

    <?php if ($c['observacoes']): ?>
      <div class="card card-body">
        <h2 class="text-sm font-semibold text-ink-muted">Observações</h2>
        <p class="mt-1 whitespace-pre-line text-sm"><?= e($c['observacoes']) ?></p>
      </div>
    <?php endif; ?>

    <?php if ($pode['enviar'] || $pode['aprovar'] || $pode['devolver'] || $pode['cancelar']): ?>
      <div class="card card-body space-y-2">
        <?php if ($pode['enviar']): ?>
          <form method="post" action="<?= e(url('/compras/' . $id . '/enviar')) ?>" data-confirm="Enviar o pedido #<?= (int) $c['numero'] ?> para aprovação?" data-confirm-text="Os aprovadores recebem um aviso. Você ainda pode editar até a aprovação." data-confirm-label="Enviar" data-confirm-tone="primary">
            <?= csrf_field() ?><button class="btn-primary w-full"><?= icon('send', 'h-4 w-4') ?>Enviar para aprovação</button>
          </form>
        <?php endif; ?>
        <?php if ($pode['aprovar']): ?>
          <form method="post" action="<?= e(url('/compras/' . $id . '/aprovar')) ?>" data-confirm="Aprovar o pedido #<?= (int) $c['numero'] ?>?" data-confirm-text="<?= $verCustos ? 'Total de ' . e(money($c['total'])) . '. ' : '' ?>Depois de aprovado, o pedido aguarda o recebimento da mercadoria." data-confirm-label="Aprovar" data-confirm-tone="primary">
            <?= csrf_field() ?><button class="btn-primary w-full"><?= icon('check', 'h-4 w-4') ?>Aprovar pedido</button>
          </form>
        <?php endif; ?>
        <?php if ($pode['devolver']): ?>
          <form method="post" action="<?= e(url('/compras/' . $id . '/devolver')) ?>" data-motivo="Devolver o pedido #<?= (int) $c['numero'] ?> ao comprador" data-confirm-text="O pedido volta para rascunho. Diga o que precisa ser ajustado." data-confirm-label="Devolver" data-confirm-tone="primary">
            <?= csrf_field() ?><button class="btn-secondary w-full"><?= icon('reply', 'h-4 w-4') ?>Devolver para ajuste</button>
          </form>
        <?php endif; ?>
        <?php if ($pode['cancelar']): ?>
          <form method="post" action="<?= e(url('/compras/' . $id . '/cancelar')) ?>" data-motivo="Cancelar o pedido #<?= (int) $c['numero'] ?>" data-confirm-text="<?= $st === 'RECEBIDO' ? 'As entradas no estoque serão estornadas e os títulos a pagar cancelados. Só é possível se não houver pagamento e o período estiver aberto.' : 'O pedido deixa de valer. Informe o motivo.' ?>" data-confirm-label="Cancelar pedido">
            <?= csrf_field() ?><button class="btn-danger-soft w-full"><?= icon('ban', 'h-4 w-4') ?>Cancelar pedido</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </aside>
</div>

<?php if ($pode['receber']): ?>
  <dialog id="receber-dialog" class="modal" aria-labelledby="receber-title">
    <form method="post" action="<?= e(url('/compras/' . $id . '/receber')) ?>" data-once novalidate>
      <?= csrf_field() ?>
      <div class="modal-header">
        <div>
          <h2 class="modal-title" id="receber-title">Receber pedido #<?= (int) $c['numero'] ?></h2>
          <p class="mt-1 text-sm text-ink-muted"><?= $consumo ? 'Serviço/consumo: não entra no estoque.' : 'Os itens entram no ' . e($c['deposito_nome']) . ' pelo custo de entrada.' ?> As parcelas viram títulos a pagar.</p>
        </div>
        <button type="button" class="btn-icon btn-sm" aria-label="Fechar" data-dialog-close><?= icon('x', 'h-4 w-4') ?></button>
      </div>
      <div class="modal-body grid gap-4 sm:grid-cols-2">
        <div>
          <label class="label" for="rec-data">Data do recebimento <span class="req">*</span></label>
          <input id="rec-data" class="<?= field_class('data', 'input') ?>" type="date" name="data" value="<?= e(old('data', $hoje)) ?>" min="<?= e($c['data_emissao']) ?>" max="<?= e($hoje) ?>" required <?= field_aria('data') ?>>
          <?= error_for('data') ?>
        </div>
        <div class="grid grid-cols-[1fr_80px] gap-2">
          <div>
            <label class="label" for="rec-num">NF número</label>
            <input id="rec-num" class="<?= field_class('nfe_numero', 'input') ?>" name="nfe_numero" inputmode="numeric" maxlength="9" value="<?= e(old('nfe_numero', (string) ($c['nfe_numero'] ?? ''))) ?>" <?= field_aria('nfe_numero') ?>>
            <?= error_for('nfe_numero') ?>
          </div>
          <div>
            <label class="label" for="rec-serie">Série</label>
            <input id="rec-serie" class="<?= field_class('nfe_serie', 'input') ?>" name="nfe_serie" inputmode="numeric" maxlength="3" value="<?= e(old('nfe_serie', (string) ($c['nfe_serie'] ?? ''))) ?>" <?= field_aria('nfe_serie') ?>>
            <?= error_for('nfe_serie') ?>
          </div>
        </div>
        <div class="sm:col-span-2">
          <label class="label" for="rec-chave">Chave de acesso da NF-e</label>
          <input id="rec-chave" class="<?= field_class('nfe_chave', 'input') ?> font-mono" name="nfe_chave" inputmode="numeric" maxlength="54" value="<?= e(old('nfe_chave', (string) ($c['nfe_chave'] ?? ''))) ?>" placeholder="44 dígitos (opcional)" <?= field_aria('nfe_chave') ?>>
          <?= error_for('nfe_chave') ?>
          <p class="help">Com a chave, número e série são preenchidos e conferidos com o CNPJ do fornecedor.</p>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn-secondary" data-dialog-close>Voltar</button>
        <button class="btn-primary"><?= icon('truck', 'h-4 w-4') ?>Confirmar recebimento</button>
      </div>
    </form>
  </dialog>
  <?php if (has_error('data') || has_error('nfe_chave') || has_error('nfe_numero') || has_error('nfe_serie')): ?>
    <span hidden data-abrir-dialogo="#receber-dialog"></span>
  <?php endif; ?>
<?php endif; ?>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/compras.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
