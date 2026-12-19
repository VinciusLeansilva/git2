<?php
/**
 * Notas fiscais: NF-e emitidas e vendas faturadas que ainda não viraram nota.
 * @var \Erp\Core\View $this
 */
use Erp\Domain\Fiscal\Emissor;

$this->layout('layouts/app', ['title' => $title]);
$cor = ['RASCUNHO' => 'blue', 'ASSINADA' => 'yellow', 'ENVIADA' => 'yellow', 'AUTORIZADA' => 'green', 'REJEITADA' => 'red', 'DENEGADA' => 'red', 'CANCELADA' => 'gray', 'INUTILIZADA' => 'gray'];
$mapa = [];
foreach (Emissor::ROTULOS as $k => $r) {
    $mapa[$k] = [$r, $cor[$k]];
}
$acoes = '<a class="btn-ghost" href="' . e(url('/fiscal/painel')) . '">' . icon('chart', 'h-4 w-4') . 'Painel fiscal</a>';
$acoes .= '<a class="btn-ghost" href="' . e(url('/fiscal/inutilizacoes')) . '">' . icon('ban', 'h-4 w-4') . 'Inutilizar numeração</a>';
$acoes .= '<a class="btn-secondary" href="' . e(url('/fiscal/remessas')) . '">' . icon('truck', 'h-4 w-4') . 'Remessas e retornos</a>';
$acoes .= $podeConfigurar ? '<a class="btn-secondary" href="' . e(url('/fiscal/configuracoes')) . '">' . icon('cog', 'h-4 w-4') . 'Configurações fiscais</a>' : '';
$filtrando = $f['q'] !== '' || $f['status'] !== '' || $f['de'] !== '' || $f['ate'] !== '';
?>
<?php $this->insert('components/page-header', [
    'title' => 'Notas fiscais',
    'desc' => 'NF-e modelo 55 das vendas de moldes, estampos, peças e componentes. Serviços saem na NFS-e da prefeitura.',
    'actions' => $acoes,
]) ?>

<?php if ((int) $ambiente === 2): ?>
  <div class="alert alert-warning mb-4" role="status"><?= icon('flag', 'h-5 w-5 shrink-0') ?><p>Ambiente de <strong>homologação</strong>: as notas são de teste e não têm valor fiscal.</p></div>
<?php endif; ?>
<?php if (!$certificado && $podeEmitir): ?>
  <div class="alert alert-info mb-4" role="status"><?= icon('key', 'h-5 w-5 shrink-0') ?>
    <p>Sem certificado A1 instalado: o sistema gera e valida o XML e deixa a nota <strong>pronta para transmitir</strong>.<?= $podeConfigurar ? ' <a class="link font-medium" href="' . e(url('/fiscal/configuracoes#certificado')) . '">Instalar certificado &rarr;</a>' : '' ?></p>
  </div>
<?php elseif ($certificado && $certificado['dias'] !== null && $certificado['dias'] <= 30): ?>
  <div class="alert <?= $certificado['vencido'] ? 'alert-error' : 'alert-warning' ?> mb-4" role="status"><?= icon('shield', 'h-5 w-5 shrink-0') ?>
    <p><?= $certificado['vencido'] ? 'O certificado A1 venceu em ' . e(d($certificado['valido_ate'])) . ': nenhuma nota pode ser transmitida.' : 'O certificado A1 vence em ' . e(plural((int) $certificado['dias'], 'dia', 'dias')) . ' (' . e(d($certificado['valido_ate'])) . '). Renove com antecedência.' ?></p>
  </div>
<?php endif; ?>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
  <div class="stat"><div class="stat-label">Notas de venda no mês</div><div class="stat-value tnum"><?= (int) ($resumo['autorizadas_mes'] ?? 0) ?></div><div class="stat-foot tnum"><?= e(money($resumo['valor_mes'] ?? 0)) ?> faturados<?php if ((int) ($resumo['remessas_mes'] ?? 0)): ?> · <a class="link" href="<?= e(url('/fiscal/remessas')) ?>"><?= e(plural((int) $resumo['remessas_mes'], 'remessa/retorno', 'remessas/retornos')) ?></a> fora do faturamento<?php endif; ?></div></div>
  <a class="stat hover:border-brand-500" href="<?= e(url('/fiscal/nfe?aba=notas&status=REJEITADA')) ?>"><div class="stat-label">Pedem atenção</div><div class="stat-value tnum <?= (int) ($resumo['pendentes'] ?? 0) ? 'text-warn' : '' ?>"><?= (int) ($resumo['pendentes'] ?? 0) ?></div><div class="stat-foot">prontas, rejeitadas ou sem resposta</div></a>
  <a class="stat hover:border-brand-500" href="<?= e(url('/fiscal/nfe?aba=pendentes')) ?>"><div class="stat-label">Vendas faturadas sem nota</div><div class="stat-value tnum <?= $semNota ? 'text-warn' : '' ?>"><?= count($semNota) ?></div><div class="stat-foot">com mercadorias a faturar</div></a>
</div>

<div class="card">
  <div class="tabs px-4" role="tablist">
    <a class="tab <?= $aba === 'notas' ? 'tab-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'notas' ? 'true' : 'false' ?>" href="<?= e(url('/fiscal/nfe')) ?>">Notas emitidas <span class="count"><?= (int) $lista['total'] ?></span></a>
    <a class="tab <?= $aba === 'pendentes' ? 'tab-active' : '' ?>" role="tab" aria-selected="<?= $aba === 'pendentes' ? 'true' : 'false' ?>" href="<?= e(url('/fiscal/nfe?aba=pendentes')) ?>">Vendas sem nota <span class="count"><?= count($semNota) ?></span></a>
  </div>

  <?php if ($aba === 'pendentes'): ?>
    <?php if (!$semNota): ?>
      <?php $this->insert('components/empty', ['icon' => 'check-circle', 'title' => 'Toda venda faturada já tem nota', 'text' => 'Quando uma venda de molde, estampo ou peça for faturada, ela aparece aqui para emitir a NF-e.']) ?>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Venda</th><th>Faturada em</th><th>Cliente</th><th class="text-right">Total da venda</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($semNota as $v): ?>
            <tr>
              <td class="whitespace-nowrap"><a class="font-medium hover:underline" href="<?= e(url('/vendas/' . (int) $v['id'])) ?>">#<?= e((string) $v['numero']) ?></a></td>
              <td class="whitespace-nowrap text-sm"><?= e(d($v['data_faturamento'])) ?></td>
              <td class="text-sm"><?= e($v['cliente'] ?? 'Sem cliente') ?><?= $v['uf'] ? ' <span class="text-ink-muted">· ' . e($v['uf']) . '</span>' : '' ?></td>
              <td class="whitespace-nowrap text-right tnum"><?= e(money($v['total'])) ?></td>
              <td class="whitespace-nowrap text-right">
                <?php if ($podeEmitir): ?><a class="btn-primary btn-sm" href="<?= e(url('/fiscal/nfe/nova', ['venda_id' => (int) $v['id']])) ?>"><?= icon('receipt', 'h-4 w-4') ?>Emitir NF-e</a><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  <?php else: ?>
    <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit>
      <div class="min-w-[220px] flex-1">
        <label class="label" for="q">Buscar</label>
        <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Número da nota ou da venda, chave, cliente ou CNPJ">
      </div>
      <div>
        <label class="label" for="status">Situação</label>
        <select class="select" id="status" name="status"><?= options(Emissor::ROTULOS, $f['status'], 'Todas') ?></select>
      </div>
      <div><label class="label" for="de">De</label><input class="input" type="date" id="de" name="de" value="<?= e($f['de']) ?>"></div>
      <div><label class="label" for="ate">Até</label><input class="input" type="date" id="ate" name="ate" value="<?= e($f['ate']) ?>"></div>
      <button class="btn-secondary"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
      <?php if ($filtrando): ?><a class="btn-ghost" href="<?= e(url('/fiscal/nfe')) ?>">Limpar</a><?php endif; ?>
    </form>
    <?php if (!$lista['rows']): ?>
      <?php $this->insert('components/empty', $filtrando
          ? ['icon' => 'search', 'title' => 'Nenhuma nota com esses filtros', 'text' => 'Busque pelo número, pela chave de 44 dígitos ou pelo nome do cliente.']
          : ['icon' => 'receipt', 'title' => 'Nenhuma NF-e emitida ainda', 'text' => 'Fature uma venda de molde, estampo ou peça e emita a nota pela aba "Vendas sem nota".']) ?>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr>
              <?= sort_th('Número', 'numero', $lista['sort']) ?>
              <?= sort_th('Emissão', 'emissao', $lista['sort']) ?>
              <?= sort_th('Destinatário', 'destinatario', $lista['sort']) ?>
              <th>Venda</th>
              <th>Situação</th>
              <?= sort_th('Valor', 'valor', $lista['sort'], 'text-right') ?>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($lista['rows'] as $r): ?>
            <tr class="row-link" data-href="<?= e(url('/fiscal/nfe/' . (int) $r['id'])) ?>">
              <td class="whitespace-nowrap">
                <a class="font-medium hover:underline" href="<?= e(url('/fiscal/nfe/' . (int) $r['id'])) ?>"><?= e(number_format((int) $r['numero'], 0, ',', '.')) ?></a>
                <span class="text-xs text-ink-muted">série <?= (int) $r['serie'] ?></span>
                <?php if ((int) $r['ambiente'] === 2): ?><span class="badge badge-yellow">homolog.</span><?php endif; ?>
              </td>
              <td class="whitespace-nowrap text-sm"><?= e(dt($r['data_emissao'])) ?></td>
              <td class="max-w-[280px] text-sm"><?= e($r['destinatario'] ?? '—') ?><div class="font-mono text-xs text-ink-muted"><?= e(doc_fmt($r['destinatario_doc'])) ?></div></td>
              <td class="whitespace-nowrap text-sm"><?= $r['operacao'] !== 'VENDA' ? '<span class="badge badge-indigo" title="Sem valor comercial: não é venda e não entra no faturamento">' . e(str_starts_with((string) $r['operacao'], 'REMESSA') ? 'Remessa' : 'Retorno') . ' — não é venda</span>' : ($r['venda_id'] ? '#' . e((string) $r['venda_numero']) : '—') ?></td>
              <td><?= badge((string) $r['status'], $mapa) ?><?= $r['cstat'] && $r['status'] === 'REJEITADA' ? ' <span class="font-mono text-xs text-bad">' . (int) $r['cstat'] . '</span>' : '' ?></td>
              <?php if ($r['operacao'] !== 'VENDA'): ?>
                <td class="whitespace-nowrap text-right tnum text-ink-muted" title="Valor do material, sem valor comercial"><?= e(money($r['valor_total'])) ?><div class="text-xs">sem valor comercial</div></td>
              <?php else: ?>
                <td class="whitespace-nowrap text-right tnum"><?= e(money($r['valor_total'])) ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php $this->insert('components/pagination', $lista) ?>
    <?php endif; ?>
  <?php endif; ?>
</div>
