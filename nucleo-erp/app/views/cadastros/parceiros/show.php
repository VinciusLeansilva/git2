<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Parceiros;
use Erp\Support\Status;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $p['id'];
$ehCliente = (bool) (int) $p['cliente'];
$ehFornecedor = (bool) ((int) $p['fornecedor'] || (int) $p['transportadora']);
$nomesVisao = ['clientes' => 'Clientes', 'fornecedores' => 'Fornecedores', 'transportadoras' => 'Transportadoras'];
$cidade = trim(($p['cidade'] ?? '') . ($p['uf'] ? '/' . $p['uf'] : ''), '/');
$tel = $p['celular'] ?: $p['telefone'];
$endereco = trim(implode(', ', array_filter([$p['logradouro'], $p['numero'], $p['complemento']])) . ($p['bairro'] ? ' — ' . $p['bairro'] : ''));

$acoes = '';
if ($ehCliente && can('vendas.criar') && (int) $p['ativo']) {
    $acoes .= '<a class="btn-primary" href="' . e(url('/vendas/nova?cliente_id=' . $id)) . '">' . icon('cart', 'h-4 w-4') . 'Nova venda</a>';
}
if ($podeEditar) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/cadastros/parceiros/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
$rotulos = [
    'nome' => 'Nome / razão social', 'fantasia' => 'Fantasia', 'documento' => 'CPF/CNPJ', 'ie' => 'Inscrição estadual', 'ie_indicador' => 'Situação no ICMS',
    'im' => 'Inscrição municipal', 'email' => 'E-mail', 'email_nfe' => 'E-mail da NF-e', 'telefone' => 'Telefone', 'celular' => 'Celular', 'cep' => 'CEP',
    'logradouro' => 'Logradouro', 'numero' => 'Número', 'complemento' => 'Complemento', 'bairro' => 'Bairro', 'cidade' => 'Cidade', 'uf' => 'UF',
    'codigo_municipio' => 'Código IBGE', 'cliente' => 'Cliente', 'fornecedor' => 'Fornecedor', 'transportadora' => 'Transportadora', 'vendedor_id' => 'Vendedor',
    'tabela_preco_id' => 'Tabela de preço', 'forma_pagamento_id' => 'Forma de pagamento', 'prazo_padrao_dias' => 'Prazo padrão (dias)',
    'limite_credito' => 'Limite de crédito', 'nascimento' => 'Nascimento', 'origem' => 'Origem', 'tags' => 'Etiquetas', 'observacoes' => 'Observações',
    'ativo' => 'Ativo', 'motivo_inativacao' => 'Motivo da inativação', 'tipo_pessoa' => 'Tipo de pessoa',
];
$usoLimite = $r['limite'] !== null && $r['limite'] > 0 ? min(100, (int) round($r['receber'] * 100 / $r['limite'])) : null;
?>
<?php $this->insert('components/page-header', [
    'title' => $p['nome'],
    'desc' => implode(' · ', array_filter([$p['fantasia'], doc_fmt($p['documento']), $cidade])),
    'crumbs' => [[$nomesVisao[$visao], '/cadastros/' . $visao], [$p['nome']]],
    'actions' => $acoes,
]) ?>

<div class="mb-6 flex flex-wrap items-center gap-2">
  <?php foreach (Parceiros::PAPEIS as $k => $rot): ?>
    <?php if ((int) $p[$k]): ?><span class="badge badge-blue"><?= e($rot) ?></span><?php endif; ?>
  <?php endforeach; ?>
  <span class="badge badge-gray"><?= e(Parceiros::TIPOS_PESSOA[$p['tipo_pessoa']] ?? '') ?></span>
  <?= demo_badge($p) ?>
  <?php if (!(int) $p['ativo']): ?>
    <span class="badge badge-red">Inativo</span>
  <?php endif; ?>
  <?php foreach (array_filter(array_map('trim', explode(',', (string) $p['tags']))) as $tag): ?>
    <span class="badge badge-teal"><?= icon('tag', 'h-3 w-3') ?><?= e($tag) ?></span>
  <?php endforeach; ?>
</div>

<?php if (!(int) $p['ativo']): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('ban', 'h-5 w-5 shrink-0') ?>
    <div>
      <p class="font-medium">Cadastro inativo desde <?= e(dt($p['inativado_em'])) ?><?= $p['inativado_por_nome'] ? ' por ' . e($p['inativado_por_nome']) : '' ?>.</p>
      <?php if ($p['motivo_inativacao']): ?><p class="text-sm">Motivo: <?= e($p['motivo_inativacao']) ?></p><?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <?php if ($ehCliente): ?>
    <div class="stat">
      <div class="stat-label">A receber</div>
      <div class="stat-value tnum"><?= e(money($r['receber'])) ?></div>
      <div class="stat-foot">
        <?php if ($r['receber_vencido'] > 0): ?><span class="text-bad"><?= e(money($r['receber_vencido'])) ?> vencido</span>
        <?php else: ?><span class="text-good">Nada vencido</span><?php endif; ?>
      </div>
    </div>
    <div class="stat">
      <div class="stat-label">Limite de crédito</div>
      <?php if ($r['limite'] === null): ?>
        <div class="stat-value">Sem limite</div>
        <div class="stat-foot">Vendas a prazo liberadas</div>
      <?php else: ?>
        <div class="stat-value tnum <?= $r['limite_disponivel'] < 0 ? 'text-bad' : '' ?>"><?= e(money($r['limite_disponivel'])) ?></div>
        <div class="stat-foot">disponível de <?= e(money($r['limite'])) ?></div>
        <?php if ($usoLimite !== null): ?>
          <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-ink/10" role="meter" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $usoLimite ?>" aria-label="Uso do limite">
            <div class="h-full rounded-full <?= $usoLimite >= 90 ? 'bg-bad' : ($usoLimite >= 70 ? 'bg-warn' : 'bg-good') ?>" style="width: <?= $usoLimite ?>%"></div>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    <div class="stat">
      <div class="stat-label">Compras nos últimos 12 meses</div>
      <div class="stat-value tnum"><?= e(money($r['vendas_12m_total'])) ?></div>
      <div class="stat-foot"><?= e(plural($r['vendas_12m_qtd'], 'venda', 'vendas')) ?><?= $r['vendas_12m_qtd'] ? ' · ticket médio ' . e(money($r['ticket_medio'])) : '' ?></div>
    </div>
    <div class="stat">
      <div class="stat-label">Última compra</div>
      <div class="stat-value"><?= $r['ultima_compra'] ? e(d($r['ultima_compra'])) : 'Nunca comprou' ?></div>
      <div class="stat-foot">
        <?php if ($r['dias_sem_comprar'] !== null): ?>
          <span class="<?= $r['dias_sem_comprar'] > 90 ? 'text-warn' : '' ?>">há <?= e(plural($r['dias_sem_comprar'], 'dia', 'dias')) ?></span>
        <?php else: ?>&nbsp;<?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
  <?php if ($ehFornecedor): ?>
    <div class="stat">
      <div class="stat-label">A pagar</div>
      <div class="stat-value tnum"><?= e(money($r['pagar'])) ?></div>
      <div class="stat-foot">
        <?php if ($r['pagar_vencido'] > 0): ?><span class="text-bad"><?= e(money($r['pagar_vencido'])) ?> vencido</span>
        <?php else: ?><span class="text-good">Nada vencido</span><?php endif; ?>
      </div>
    </div>
    <div class="stat">
      <div class="stat-label">Compras recebidas</div>
      <div class="stat-value tnum"><?= e(money($r['compras_total'])) ?></div>
      <div class="stat-foot"><?= e(plural($r['compras_qtd'], 'compra', 'compras')) ?><?= $r['ultima_compra_fornecedor'] ? ' · última em ' . e(d($r['ultima_compra_fornecedor'])) : '' ?></div>
    </div>
  <?php endif; ?>
</div>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="min-w-0 xl:col-span-2">
    <div class="card">
      <div class="tabs px-4" role="tablist" data-tabs>
        <button type="button" class="tab" role="tab" data-tab="titulos">Títulos em aberto <span class="count"><?= count($titulos) ?></span></button>
        <?php if ($ehCliente): ?><button type="button" class="tab" role="tab" data-tab="vendas">Vendas</button><?php endif; ?>
        <?php if ((int) $p['fornecedor']): ?><button type="button" class="tab" role="tab" data-tab="compras">Compras</button><?php endif; ?>
        <button type="button" class="tab" role="tab" data-tab="historico">Histórico</button>
      </div>

      <div data-tab-panel="titulos" role="tabpanel">
        <?php if (!$titulos): ?>
          <?php $this->insert('components/empty', ['icon' => 'check-circle', 'title' => 'Nenhum título em aberto', 'text' => 'Tudo quitado com este cadastro.']) ?>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Vencimento</th><th>Descrição</th><th>Forma</th><th>Situação</th><th class="text-right">Saldo</th></tr></thead>
              <tbody>
              <?php foreach ($titulos as $t): ?>
                <?php $saldo = Erp\Support\Dec::cents((string) $t['valor_total']) - Erp\Support\Dec::cents((string) $t['valor_liquidado']); ?>
                <tr class="row-link" data-href="<?= e(url('/financeiro/' . ($t['tipo'] === 'RECEBER' ? 'receber' : 'pagar') . '/' . (int) $t['id'])) ?>">
                  <td class="whitespace-nowrap"><?= e(d($t['data_vencimento'])) ?></td>
                  <td class="max-w-[280px]">
                    <a class="hover:underline" href="<?= e(url('/financeiro/' . ($t['tipo'] === 'RECEBER' ? 'receber' : 'pagar') . '/' . (int) $t['id'])) ?>"><?= e($t['descricao']) ?></a>
                    <div class="text-xs text-ink-muted"><?= $t['tipo'] === 'RECEBER' ? 'A receber' : 'A pagar' ?><?= (int) $t['parcelas'] > 1 ? ' · parcela ' . (int) $t['parcela'] . '/' . (int) $t['parcelas'] : '' ?><?= $t['documento'] ? ' · doc. ' . e($t['documento']) : '' ?></div>
                  </td>
                  <td class="whitespace-nowrap text-sm"><?= e($t['forma'] ?? '—') ?></td>
                  <td><?= badge(Status::titulo($t), Status::TITULO) ?></td>
                  <td class="whitespace-nowrap text-right tnum <?= $t['tipo'] === 'PAGAR' ? 'money-neg' : '' ?>"><?= e(money($saldo)) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <?php if ($ehCliente): ?>
        <div data-tab-panel="vendas" role="tabpanel" hidden>
          <?php if (!$vendas): ?>
            <?php $this->insert('components/empty', ['icon' => 'cart', 'title' => 'Nenhuma venda ainda', 'text' => 'As vendas e orçamentos deste cliente aparecem aqui.']) ?>
          <?php else: ?>
            <div class="table-wrap">
              <table class="table table-compact">
                <thead><tr><th>Número</th><th>Data</th><th>Vendedor</th><th>Situação</th><th class="text-right">Total</th></tr></thead>
                <tbody>
                <?php foreach ($vendas as $vd): ?>
                  <tr class="row-link" data-href="<?= e(url('/vendas/' . (int) $vd['id'])) ?>">
                    <td class="whitespace-nowrap"><a class="font-medium hover:underline" href="<?= e(url('/vendas/' . (int) $vd['id'])) ?>">#<?= e((string) $vd['numero']) ?></a> <?= badge((string) $vd['tipo'], Status::VENDA_TIPO) ?></td>
                    <td class="whitespace-nowrap"><?= e(d($vd['data_emissao'])) ?></td>
                    <td class="text-sm"><?= e($vd['vendedor'] ?? '—') ?></td>
                    <td><?= badge((string) $vd['status'], Status::VENDA) ?></td>
                    <td class="whitespace-nowrap text-right tnum"><?= e(money($vd['total'])) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if ((int) $p['fornecedor']): ?>
        <div data-tab-panel="compras" role="tabpanel" hidden>
          <?php if (!$compras): ?>
            <?php $this->insert('components/empty', ['icon' => 'truck', 'title' => 'Nenhuma compra ainda', 'text' => 'Pedidos de compra e notas recebidas deste fornecedor aparecem aqui.']) ?>
          <?php else: ?>
            <div class="table-wrap">
              <table class="table table-compact">
                <thead><tr><th>Pedido</th><th>Data</th><th>NF-e</th><th>Situação</th><th class="text-right">Total</th></tr></thead>
                <tbody>
                <?php foreach ($compras as $c): ?>
                  <tr class="row-link" data-href="<?= e(url('/compras/' . (int) $c['id'])) ?>">
                    <td class="whitespace-nowrap"><a class="font-medium hover:underline" href="<?= e(url('/compras/' . (int) $c['id'])) ?>">#<?= e((string) $c['numero']) ?></a></td>
                    <td class="whitespace-nowrap"><?= e(d($c['data_emissao'])) ?></td>
                    <td class="text-sm"><?= e($c['nfe_numero'] ?? '—') ?></td>
                    <td><?= badge((string) $c['status'], Status::COMPRA) ?></td>
                    <td class="whitespace-nowrap text-right tnum"><?= e(money($c['total'])) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div data-tab-panel="historico" role="tabpanel" class="card-body" hidden>
        <?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?>
      </div>
    </div>
  </div>

  <aside class="space-y-6">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Contato</h2></div>
      <dl class="card-body space-y-3 text-sm">
        <?php if ($tel): ?>
          <div>
            <dt class="text-ink-muted">Telefone</dt>
            <dd class="flex flex-wrap items-center gap-2">
              <a class="link" href="tel:<?= e(preg_replace('/\D/', '', (string) $tel)) ?>"><?= e(phone_fmt($tel)) ?></a>
              <?php if ($p['celular']): ?><a class="btn-ghost btn-xs" href="<?= e(whatsapp_link((string) $p['celular'])) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 'h-3.5 w-3.5') ?>WhatsApp</a><?php endif; ?>
            </dd>
          </div>
        <?php endif; ?>
        <?php if ($p['email']): ?>
          <div><dt class="text-ink-muted">E-mail</dt><dd><a class="link break-all" href="mailto:<?= e($p['email']) ?>"><?= e($p['email']) ?></a></dd></div>
        <?php endif; ?>
        <?php if ($p['email_nfe']): ?>
          <div><dt class="text-ink-muted">E-mail da NF-e</dt><dd class="break-all"><?= e($p['email_nfe']) ?></dd></div>
        <?php endif; ?>
        <?php if ($endereco !== '' || $cidade !== ''): ?>
          <div>
            <dt class="text-ink-muted">Endereço</dt>
            <dd><?= e($endereco) ?><?= $endereco !== '' ? '<br>' : '' ?><?= e($cidade) ?><?= $p['cep'] ? ' · CEP ' . e(cep_fmt($p['cep'])) : '' ?></dd>
          </div>
        <?php endif; ?>
        <?php if (!$tel && !$p['email'] && $endereco === '' && $cidade === ''): ?>
          <p class="text-ink-muted">Sem dados de contato. <?php if ($podeEditar): ?><a class="link" href="<?= e(url('/cadastros/parceiros/' . $id . '/editar')) ?>">Completar cadastro</a><?php endif; ?></p>
        <?php endif; ?>
      </dl>
    </div>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Dados fiscais e comerciais</h2></div>
      <dl class="card-body grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
        <div><dt class="text-ink-muted">Código</dt><dd class="tnum"><?= $id ?></dd></div>
        <div><dt class="text-ink-muted">ICMS</dt><dd><?= e(Parceiros::IE_INDICADOR[(int) $p['ie_indicador']] ?? '—') ?></dd></div>
        <div><dt class="text-ink-muted">Inscrição estadual</dt><dd class="font-mono text-xs"><?= e($p['ie'] ?: '—') ?></dd></div>
        <?php if ($p['tipo_pessoa'] === 'F' && $p['nascimento']): ?>
          <div><dt class="text-ink-muted">Nascimento</dt><dd><?= e(d($p['nascimento'])) ?></dd></div>
        <?php endif; ?>
        <?php if ($ehCliente): ?>
          <div><dt class="text-ink-muted">Vendedor</dt><dd><?= e($p['vendedor_nome'] ?? '—') ?></dd></div>
          <div><dt class="text-ink-muted">Tabela de preço</dt><dd><?= e($p['tabela_nome'] ?? 'Padrão') ?></dd></div>
          <div><dt class="text-ink-muted">Forma preferida</dt><dd><?= e($p['forma_nome'] ?? '—') ?></dd></div>
          <div><dt class="text-ink-muted">Prazo padrão</dt><dd><?= $p['prazo_padrao_dias'] !== null ? e(plural((int) $p['prazo_padrao_dias'], 'dia', 'dias')) : '—' ?></dd></div>
          <div><dt class="text-ink-muted">Origem</dt><dd><?= e($p['origem'] ?? '—') ?></dd></div>
        <?php endif; ?>
        <div><dt class="text-ink-muted">Cadastrado em</dt><dd><?= e(d($p['criado_em'])) ?></dd></div>
      </dl>
      <?php if ($p['observacoes']): ?>
        <div class="border-t border-line px-5 py-4 text-sm">
          <div class="mb-1 text-ink-muted">Observações</div>
          <p class="whitespace-pre-line"><?= e($p['observacoes']) ?></p>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($podeEditar): ?>
      <div class="card card-body">
        <?php if ((int) $p['ativo']): ?>
          <form method="post" action="<?= e(url('/cadastros/parceiros/' . $id . '/inativar')) ?>" data-motivo="Inativar <?= e($p['nome']) ?>" data-confirm-text="O cadastro sai das buscas de novas vendas e compras, mas continua nos documentos já emitidos. Informe o motivo." data-confirm-label="Inativar">
            <?= csrf_field() ?>
            <button class="btn-danger-soft w-full"><?= icon('ban', 'h-4 w-4') ?>Inativar cadastro</button>
          </form>
        <?php else: ?>
          <form method="post" action="<?= e(url('/cadastros/parceiros/' . $id . '/reativar')) ?>" data-motivo="Reativar <?= e($p['nome']) ?>" data-confirm-label="Reativar" data-confirm-tone="primary">
            <?= csrf_field() ?>
            <button class="btn-secondary w-full"><?= icon('refresh', 'h-4 w-4') ?>Reativar cadastro</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </aside>
</div>
