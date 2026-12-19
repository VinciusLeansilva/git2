<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Cadastros\ProdutosCadastro;
use Erp\Support\Dec;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $p['id'];
$servico = $p['tipo'] === 'SERVICO';
$controla = !$servico && (int) $p['controla_estoque'];
$un = (string) $p['unidade'];
$ativo = (bool) (int) $p['ativo'];

$acoes = '';
if ($podeEditar) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/cadastros/produtos/novo', ['copiar' => $id])) . '">' . icon('copy', 'h-4 w-4') . 'Duplicar</a>';
    $acoes .= '<a class="btn-primary" href="' . e(url('/cadastros/produtos/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
$rotulos = [
    'tipo' => 'Tipo', 'codigo' => 'Código', 'gtin' => 'EAN', 'nome' => 'Descrição', 'descricao' => 'Descrição complementar', 'observacoes' => 'Observações',
    'categoria_id' => 'Categoria', 'marca' => 'Marca', 'unidade' => 'Unidade', 'fracionavel' => 'Fracionável', 'unidade_tributavel' => 'Unidade tributável',
    'fator_tributavel' => 'Fator tributável', 'ncm' => 'NCM', 'cest' => 'CEST', 'origem' => 'Origem', 'grupo_tributario_id' => 'Grupo tributário',
    'preco_venda' => 'Preço de venda', 'preco_promocional' => 'Preço promocional', 'promocao_inicio' => 'Início da promoção', 'promocao_fim' => 'Fim da promoção',
    'custo_referencia' => 'Custo de referência', 'margem_alvo_percentual' => 'Margem desejada', 'controla_estoque' => 'Controla estoque',
    'estoque_minimo' => 'Ponto de pedido', 'estoque_maximo' => 'Estoque máximo', 'localizacao' => 'Localização', 'peso_bruto_kg' => 'Peso bruto',
    'peso_liquido_kg' => 'Peso líquido', 'comprimento_mm' => 'Comprimento', 'largura_mm' => 'Largura', 'altura_mm' => 'Altura', 'fornecedores' => 'Fornecedores',
    'ativo' => 'Ativo', 'motivo_inativacao' => 'Motivo da inativação',
];
$ncm = $p['ncm'] ? preg_replace('/^(\d{4})(\d{2})(\d{2})$/', '$1.$2.$3', (string) $p['ncm']) : null;
$cest = $p['cest'] ? preg_replace('/^(\d{2})(\d{3})(\d{2})$/', '$1.$2.$3', (string) $p['cest']) : null;
$pendenciasNfe = [];
if (!$servico) {
    if (!$p['ncm']) {
        $pendenciasNfe[] = 'NCM';
    }
    if (!$p['grupo_tributario_id']) {
        $pendenciasNfe[] = 'grupo tributário (CST/CFOP)';
    }
    if (!$p['cest'] && $p['grupo_tributario_id'] && in_array((string) $p['icms_cst'], ProdutosCadastro::CST_ST, true)) {
        $pendenciasNfe[] = 'CEST (o grupo tem substituição tributária)';
    }
}
$abaixo = $controla && Dec::milli((string) $p['estoque_minimo']) > 0 && $f['estoque'] < Dec::milli((string) $p['estoque_minimo']);
?>
<?php $this->insert('components/page-header', [
    'title' => $p['nome'],
    'desc' => implode(' · ', array_filter([$p['codigo'], $p['categoria_nome'], $p['marca']])),
    'crumbs' => [['Produtos e serviços', '/cadastros/produtos'], [(string) $p['codigo']]],
    'actions' => $acoes,
]) ?>

<div class="mb-6 flex flex-wrap items-center gap-2">
  <span class="badge badge-gray"><?= $servico ? 'Serviço' : 'Produto' ?></span>
  <?php if (!$servico && !$controla): ?><span class="badge badge-blue">Sob encomenda</span><?php endif; ?>
  <?php if ($f['em_promocao']): ?><span class="badge badge-green">Em promoção até <?= e(d($p['promocao_fim'])) ?></span><?php endif; ?>
  <?php if ($abaixo): ?><span class="badge badge-yellow">Abaixo do ponto de pedido</span><?php endif; ?>
  <?= demo_badge($p) ?>
  <?php if (!$ativo): ?><span class="badge badge-red">Inativo</span><?php endif; ?>
</div>

<?php if (!$ativo): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('ban', 'h-5 w-5 shrink-0') ?>
    <div>
      <p class="font-medium">Inativo desde <?= e(dt($p['inativado_em'])) ?><?= $p['inativado_por_nome'] ? ' por ' . e($p['inativado_por_nome']) : '' ?>. Não aparece em novos orçamentos, pedidos, compras e notas.</p>
      <?php if ($p['motivo_inativacao']): ?><p class="text-sm">Motivo: <?= e($p['motivo_inativacao']) ?></p><?php endif; ?>
    </div>
  </div>
<?php elseif ($pendenciasNfe): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('alert', 'h-5 w-5 shrink-0') ?>
    <div><p class="font-medium">Este item ainda não pode sair em NF-e: falta <?= e(implode(', ', $pendenciasNfe)) ?>.</p>
      <?php if ($podeEditar): ?><p class="text-sm"><a class="link" href="<?= e(url('/cadastros/produtos/' . $id . '/editar')) ?>">Completar os dados fiscais</a></p><?php endif; ?></div>
  </div>
<?php endif; ?>

<div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <div class="stat">
    <div class="stat-label">Preço vigente</div>
    <div class="stat-value tnum <?= $f['em_promocao'] ? 'text-good' : '' ?>"><?= $f['preco_atual'] > 0 ? e(money($f['preco_atual'])) : 'Sem preço' ?></div>
    <div class="stat-foot"><?= $f['em_promocao'] ? 'De <s>' . e(money($p['preco_venda'])) . '</s>' : 'por ' . e($un) ?></div>
  </div>
  <?php if ($custos): ?>
    <div class="stat">
      <div class="stat-label">Margem sobre o custo médio</div>
      <div class="stat-value tnum <?= $f['margem'] !== null && $f['margem'] < 0 ? 'text-bad' : ($f['margem'] !== null && $f['margem'] < 150000 ? 'text-warn' : '') ?>"><?= $f['margem'] !== null ? e(pct($f['margem'], 1)) : '—' ?></div>
      <div class="stat-foot">custo médio <?= e(Dec::format((int) $f['custo_medio'], 4, 2, 4)) ?><?= $p['margem_alvo_percentual'] !== null ? ' · alvo ' . e(pct((string) $p['margem_alvo_percentual'], 1)) : '' ?></div>
    </div>
  <?php endif; ?>
  <div class="stat">
    <div class="stat-label"><?= $controla ? 'Estoque na empresa' : 'Estoque' ?></div>
    <?php if ($controla): ?>
      <div class="stat-value tnum <?= $f['estoque'] <= 0 ? 'text-bad' : ($abaixo ? 'text-warn' : '') ?>"><?= e(qty($f['estoque'])) ?> <span class="text-base font-normal text-ink-muted"><?= e($un) ?></span></div>
      <div class="stat-foot"><?= $f['reservado'] ? e(qty($f['reservado'])) . ' reservado · ' : '' ?><?= $f['cobertura_dias'] !== null ? 'cobre ~' . e(plural($f['cobertura_dias'], 'dia', 'dias')) : 'sem saídas nos últimos 90 dias' ?></div>
    <?php else: ?>
      <div class="stat-value text-ink-muted"><?= $servico ? 'Serviço' : 'Sob encomenda' ?></div>
      <div class="stat-foot"><?= $servico ? 'Cobrado por ' . e($un) : 'Fabricado por OP; o custo vem da ordem de produção' ?></div>
    <?php endif; ?>
  </div>
  <div class="stat">
    <div class="stat-label">Vendido em 12 meses</div>
    <div class="stat-value tnum"><?= e(money($f['vendido_12m'])) ?></div>
    <div class="stat-foot"><?= e(qty($f['qtd_12m'])) ?> <?= e($un) ?> em pedidos faturados ou entregues</div>
  </div>
</div>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="space-y-6 xl:col-span-2">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Vendas por mês</h2></div>
      <div class="card-body">
        <?php if ($f['vendido_12m'] > 0): ?>
          <?php $this->insert('components/bar-chart', ['data' => $f['grafico'], 'caption' => 'Vendas do item nos últimos 12 meses', 'format' => 'money', 'height' => 200]) ?>
        <?php else: ?>
          <p class="text-sm text-ink-muted">Nenhum pedido faturado com este item nos últimos 12 meses.</p>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($controla): ?>
      <div class="card">
        <div class="card-header"><h2 class="card-title">Estoque por depósito</h2><?php if ($custos && $f['valor_estoque'] !== null): ?><span class="text-sm text-ink-muted">Valor em estoque <strong class="tnum text-ink"><?= e(money($f['valor_estoque'])) ?></strong></span><?php endif; ?></div>
        <div class="overflow-x-auto"><table class="table table-compact">
          <thead><tr><th>Depósito</th><th class="text-right">Saldo</th><th class="text-right">Reservado</th><?php if ($custos): ?><th class="text-right">Custo médio</th><?php endif; ?><th>Última entrada</th><th>Última saída</th></tr></thead>
          <tbody>
            <?php foreach ($f['depositos'] as $d): ?>
              <tr>
                <td><?= e($d['nome']) ?><?= (int) $d['padrao'] ? ' <span class="badge badge-gray">padrão</span>' : '' ?></td>
                <td class="text-right tnum <?= Dec::milli((string) $d['quantidade']) <= 0 ? 'text-bad' : '' ?>"><?= e(qty((string) $d['quantidade'])) ?></td>
                <td class="text-right tnum"><?= e(qty((string) $d['reservado'])) ?></td>
                <?php if ($custos): ?><td class="text-right tnum"><?= $d['custo_medio'] !== null ? e(Dec::format(Dec::e4((string) $d['custo_medio']), 4, 2, 4)) : '—' ?></td><?php endif; ?>
                <td><?= e(d($d['ultima_entrada_em'])) ?: '—' ?></td><td><?= e(d($d['ultima_saida_em'])) ?: '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Últimos pedidos</h2></div>
      <?php if ($f['vendas']): ?>
        <div class="overflow-x-auto"><table class="table table-compact">
          <thead><tr><th>Pedido</th><th>Data</th><th>Cliente</th><th class="text-right">Qtd.</th><th class="text-right">Preço</th><?php if ($custos): ?><th class="text-right">Margem</th><?php endif; ?></tr></thead>
          <tbody>
            <?php foreach ($f['vendas'] as $v): $pu = Dec::cents((string) $v['preco_unitario']); $cu = $v['custo_unitario'] !== null ? Dec::e4((string) $v['custo_unitario']) : null; $mg = $cu ? \Erp\Domain\Precos::margem($pu, $cu) : null; ?>
              <tr>
                <td><?= can('vendas.ver') ? '<a class="link" href="' . e(url('/vendas/' . (int) $v['id'])) . '">' . e((string) $v['numero']) . '</a>' : e((string) $v['numero']) ?></td>
                <td><?= e(d($v['data_emissao'])) ?></td><td class="max-w-56 truncate"><?= e((string) $v['cliente']) ?></td>
                <td class="text-right tnum"><?= e(qty((string) $v['quantidade'])) ?></td><td class="text-right tnum"><?= e(money($pu)) ?></td>
                <?php if ($custos): ?><td class="text-right tnum"><?= $mg !== null ? e(pct($mg, 1)) : '—' ?></td><?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php else: ?><p class="card-body text-sm text-ink-muted">Ainda não saiu em pedidos.</p><?php endif; ?>
    </div>

    <?php if ($custos && !$servico): ?>
      <div class="card">
        <div class="card-header"><h2 class="card-title">Últimas compras</h2></div>
        <?php if ($f['compras']): ?>
          <div class="overflow-x-auto"><table class="table table-compact">
            <thead><tr><th>Compra</th><th>Data</th><th>Fornecedor</th><th class="text-right">Qtd.</th><th class="text-right">Custo de entrada</th></tr></thead>
            <tbody>
              <?php foreach ($f['compras'] as $c): ?>
                <tr>
                  <td><?= can('compras.ver') ? '<a class="link" href="' . e(url('/compras/' . (int) $c['id'])) . '">' . e((string) $c['numero']) . '</a>' : e((string) $c['numero']) ?></td>
                  <td><?= e(d($c['data'])) ?></td><td class="max-w-56 truncate"><?= e((string) $c['fornecedor']) ?></td>
                  <td class="text-right tnum"><?= e(qty((string) $c['quantidade'])) ?></td>
                  <td class="text-right tnum"><?= e(Dec::format(Dec::e4((string) ($c['custo_entrada_unitario'] ?? $c['custo_unitario'])), 4, 2, 4)) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php else: ?><p class="card-body text-sm text-ink-muted"><?= $controla ? 'Nenhuma compra registrada.' : 'Item fabricado aqui: o custo vem das ordens de produção.' ?></p><?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Histórico do cadastro</h2></div>
      <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?></div>
    </div>
  </div>

  <div class="space-y-6">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Dados fiscais (NF-e)</h2></div>
      <dl class="card-body space-y-3 text-sm">
        <?php if (!$servico): ?>
          <div class="flex justify-between gap-4"><dt class="text-ink-muted">NCM</dt><dd class="font-mono <?= $ncm ? '' : 'text-bad' ?>"><?= e($ncm ?? 'falta') ?></dd></div>
          <div class="flex justify-between gap-4"><dt class="text-ink-muted">CEST</dt><dd class="font-mono"><?= e($cest ?? '—') ?></dd></div>
          <div class="flex justify-between gap-4"><dt class="text-ink-muted">EAN</dt><dd class="font-mono"><?= e($p['gtin'] ?: 'SEM GTIN') ?></dd></div>
        <?php endif; ?>
        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Origem</dt><dd class="text-right"><?= e(ProdutosCadastro::ORIGENS[(int) $p['origem']] ?? (string) $p['origem']) ?></dd></div>
        <div><dt class="text-ink-muted">Grupo tributário</dt><dd class="<?= $p['grupo_nome'] ? '' : ($servico ? 'text-ink-muted' : 'text-bad') ?>"><?= e($p['grupo_nome'] ?? ($servico ? 'Não informado' : 'Falta escolher')) ?></dd></div>
        <?php if ($p['grupo_nome']): ?>
          <div class="flex justify-between gap-4"><dt class="text-ink-muted">CFOP dentro / fora do estado</dt><dd class="whitespace-nowrap font-mono"><?= e($p['cfop_interno'] . ' / ' . $p['cfop_interestadual']) ?></dd></div>
          <div class="flex justify-between gap-4"><dt class="text-ink-muted">CST/CSOSN do ICMS</dt><dd class="font-mono"><?= e((string) $p['icms_cst']) ?></dd></div>
        <?php endif; ?>
        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Unidade comercial / tributável</dt>
          <dd class="text-right"><?= e($un) ?> / <?= e($p['unidade_tributavel'] ?? $un) ?><?php if ($p['unidade_tributavel']): ?><span class="block text-xs text-ink-muted">1 <?= e($un) ?> = <?= e(Dec::format(Dec::toScaled((string) $p['fator_tributavel'], 6), 6, 0, 6)) ?> <?= e((string) $p['unidade_tributavel']) ?></span><?php endif; ?></dd></div>
      </dl>
    </div>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Preços</h2></div>
      <dl class="card-body space-y-3 text-sm">
        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Preço de venda</dt><dd class="tnum"><?= e(money($p['preco_venda'])) ?></dd></div>
        <?php if ($p['preco_promocional'] !== null): ?>
          <div class="flex justify-between gap-4"><dt class="text-ink-muted">Promoção</dt><dd class="text-right tnum"><?= e(money($p['preco_promocional'])) ?><span class="block text-xs text-ink-muted"><?= e(d($p['promocao_inicio']) ?: 'já') ?> a <?= e(d($p['promocao_fim']) ?: 'sem fim') ?></span></dd></div>
        <?php endif; ?>
        <?php foreach ($f['tabelas'] as $t): ?>
          <div class="flex justify-between gap-4"><dt class="text-ink-muted"><?= e($t['nome']) ?></dt><dd class="text-right tnum"><?= e(money($t['preco'])) ?><span class="block text-xs text-ink-muted"><?= $t['fixo'] ? 'preço fixo' : e(($t['ajuste'] >= 0 ? '+' : '') . pct($t['ajuste'], 2)) ?></span></dd></div>
        <?php endforeach; ?>
        <?php if ($custos): ?>
          <div class="flex justify-between gap-4 border-t border-line pt-3"><dt class="text-ink-muted">Custo de referência</dt><dd class="tnum"><?= e(Dec::format(Dec::e4((string) $p['custo_referencia']), 4, 2, 4)) ?></dd></div>
        <?php endif; ?>
      </dl>
    </div>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Fornecedores</h2></div>
      <?php if ($fornecedores): ?>
        <ul class="divide-y divide-line text-sm">
          <?php foreach ($fornecedores as $fo): ?>
            <li class="px-4 py-3">
              <a class="link font-medium" href="<?= e(url('/cadastros/parceiros/' . (int) $fo['parceiro_id'])) ?>"><?= e($fo['parceiro_nome']) ?></a>
              <p class="text-ink-muted"><?= $fo['codigo_fornecedor'] ? 'Código ' . e($fo['codigo_fornecedor']) : 'Sem código' ?><?= $fo['prazo_entrega_dias'] !== null ? ' · entrega em ' . e(plural((int) $fo['prazo_entrega_dias'], 'dia', 'dias')) : '' ?>
                <?= $custos && $fo['ultimo_custo'] !== null ? ' · último custo ' . e(Dec::format(Dec::e4((string) $fo['ultimo_custo']), 4, 2, 4)) : '' ?></p>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?><p class="card-body text-sm text-ink-muted"><?= $controla ? 'Nenhum fornecedor vinculado.' : 'Fabricado internamente.' ?></p><?php endif; ?>
    </div>

    <?php if ($controla || $p['peso_bruto_kg'] || $p['comprimento_mm'] || $p['descricao'] || $p['observacoes']): ?>
      <div class="card">
        <div class="card-header"><h2 class="card-title">Detalhes</h2></div>
        <dl class="card-body space-y-3 text-sm">
          <?php if ($controla): ?>
            <div class="flex justify-between gap-4"><dt class="text-ink-muted">Ponto de pedido / máximo</dt><dd class="tnum"><?= e(qty((string) $p['estoque_minimo'])) ?> / <?= $p['estoque_maximo'] !== null ? e(qty((string) $p['estoque_maximo'])) : '—' ?></dd></div>
            <?php if ($p['localizacao']): ?><div class="flex justify-between gap-4"><dt class="text-ink-muted">Localização</dt><dd><?= e($p['localizacao']) ?></dd></div><?php endif; ?>
          <?php endif; ?>
          <?php if ($p['peso_bruto_kg'] || $p['peso_liquido_kg']): ?><div class="flex justify-between gap-4"><dt class="text-ink-muted">Peso bruto / líquido</dt><dd class="tnum"><?= e(qty((string) ($p['peso_bruto_kg'] ?? '0'))) ?> / <?= e(qty((string) ($p['peso_liquido_kg'] ?? '0'))) ?> kg</dd></div><?php endif; ?>
          <?php if ($p['comprimento_mm'] || $p['largura_mm'] || $p['altura_mm']): ?><div class="flex justify-between gap-4"><dt class="text-ink-muted">Dimensões (C × L × A)</dt><dd class="tnum"><?= e(implode(' × ', array_map(static fn ($v) => $v !== null ? qty((string) $v) : '—', [$p['comprimento_mm'], $p['largura_mm'], $p['altura_mm']]))) ?> mm</dd></div><?php endif; ?>
          <?php if ($p['descricao']): ?><div><dt class="text-ink-muted">Descrição complementar</dt><dd class="whitespace-pre-line"><?= e($p['descricao']) ?></dd></div><?php endif; ?>
          <?php if ($p['observacoes']): ?><div><dt class="text-ink-muted">Observações internas</dt><dd class="whitespace-pre-line"><?= e($p['observacoes']) ?></dd></div><?php endif; ?>
        </dl>
      </div>
    <?php endif; ?>

    <?php if ($podeEditar): ?>
      <div class="card card-body">
        <?php if ($ativo): ?>
          <form method="post" action="<?= e(url('/cadastros/produtos/' . $id . '/inativar')) ?>" data-motivo="Inativar <?= e($p['codigo']) ?>" data-confirm-text="O item sai das buscas de orçamentos, pedidos, compras e OPs, mas continua nos documentos e notas já emitidos. Informe o motivo." data-confirm-label="Inativar">
            <?= csrf_field() ?><input type="hidden" name="versao" value="<?= (int) $p['versao'] ?>">
            <button class="btn-danger-soft w-full"><?= icon('ban', 'h-4 w-4') ?>Inativar item</button>
          </form>
        <?php else: ?>
          <form method="post" action="<?= e(url('/cadastros/produtos/' . $id . '/reativar')) ?>" data-motivo="Reativar <?= e($p['codigo']) ?>" data-confirm-label="Reativar" data-confirm-tone="primary">
            <?= csrf_field() ?>
            <button class="btn-secondary w-full"><?= icon('refresh', 'h-4 w-4') ?>Reativar item</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
