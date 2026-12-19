<?php
/**
 * Ficha da NF-e: situação, chave, o que fazer agora (transmitir, consultar, corrigir e reemitir), itens, transmissões e histórico.
 * @var \Erp\Core\View $this
 */
use Erp\Domain\Fiscal\Emissor;
use Erp\Domain\Fiscal\Tabelas;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $n['id'];
$st = (string) $n['status'];
$homolog = (int) $n['ambiente'] === 2;
$cores = ['RASCUNHO' => 'border-brand-500 bg-brand-50', 'ASSINADA' => 'border-warn bg-warn-soft', 'ENVIADA' => 'border-warn bg-warn-soft',
    'AUTORIZADA' => 'border-good bg-good-soft', 'REJEITADA' => 'border-bad bg-bad-soft', 'DENEGADA' => 'border-bad bg-bad-soft', 'CANCELADA' => 'border-line bg-ink/[0.03]',
    'INUTILIZADA' => 'border-line bg-ink/[0.03]'];

$acoes = '';
if ($temXml) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/fiscal/nfe/' . $id . '/xml')) . '">' . icon('download', 'h-4 w-4') . (in_array($st, ['AUTORIZADA', 'CANCELADA'], true) && $n['xml_autorizado'] ? 'Baixar XML autorizado' : 'Baixar XML') . '</a>';
}
if ($temXml && $st !== 'REJEITADA') {
    $acoes .= '<a class="' . ($st === 'AUTORIZADA' ? 'btn-primary' : 'btn-secondary') . '" href="' . e(url('/fiscal/nfe/' . $id . '/danfe')) . '" target="_blank" rel="noopener">'
        . icon('printer', 'h-4 w-4') . (in_array($st, ['AUTORIZADA', 'CANCELADA'], true) ? 'DANFE' : 'Pré-visualizar DANFE') . '</a>';
}
if ($n['venda_id'] && $n['operacao'] === 'VENDA') {
    $acoes .= '<a class="btn-ghost" href="' . e(url('/vendas/' . (int) $n['venda_id'])) . '">' . icon('cart', 'h-4 w-4') . 'Venda #' . e((string) $n['venda_numero']) . '</a>';
}
$servicos = ['AUTORIZACAO' => 'Autorização', 'CONSULTA' => 'Consulta', 'CANCELAMENTO' => 'Cancelamento', 'CARTA_CORRECAO' => 'Carta de correção',
    'INUTILIZACAO' => 'Inutilização', 'STATUS' => 'Status do serviço'];
$rotulosHist = ['status' => 'Situação', 'numero' => 'Número', 'serie' => 'Série', 'chave' => 'Chave', 'venda_id' => 'Venda', 'valor_total' => 'Valor total',
    'cstat' => 'Código SEFAZ', 'protocolo' => 'Protocolo'];
?>
<?php $this->insert('components/page-header', [
    'title' => 'NF-e nº ' . number_format((int) $n['numero'], 0, ',', '.') . ' · série ' . (int) $n['serie'],
    'desc' => implode(' · ', array_filter([$n['destinatario'], $n['data_emissao'] ? 'emitida em ' . dt($n['data_emissao']) : null, money($n['valor_total']) . ($n['operacao'] !== 'VENDA' ? ' sem valor comercial' : '')])),
    'crumbs' => [['Notas fiscais', '/fiscal/nfe'], ['NF-e ' . $n['numero']]],
    'actions' => $acoes,
]) ?>

<section class="mb-6 rounded-lg border-l-4 p-4 sm:p-5 <?= $cores[$st] ?? '' ?>" aria-labelledby="t-situacao">
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div class="min-w-0">
      <div class="flex flex-wrap items-center gap-2">
        <h2 id="t-situacao" class="text-lg font-semibold"><?= e(Emissor::rotulo($st)) ?></h2>
        <span class="badge <?= $homolog ? 'badge-yellow' : 'badge-green' ?>"><?= $homolog ? 'Homologação' : 'Produção' ?></span>
        <?php if ($n['transporte'] === 'simulado'): ?><span class="badge badge-purple">SEFAZ simulada</span><?php endif; ?>
      </div>
      <?php if ($st === 'AUTORIZADA'): ?>
        <p class="mt-1 text-sm">Protocolo <span class="font-mono font-medium"><?= e($n['protocolo']) ?></span> em <?= e(dt($n['autorizada_em'])) ?>. <?= $homolog ? 'Nota de homologação: sem valor fiscal.' : '' ?></p>
      <?php elseif ($st === 'RASCUNHO'): ?>
        <p class="mt-1 max-w-2xl text-sm">O XML foi gerado e validado no leiaute 4.00 com o número <?= (int) $n['numero'] ?> reservado. Falta assinar com o certificado A1 e transmitir à SEFAZ.
          <?php if (!$certificado): ?><?php if (can('fiscal.configurar')): ?><a class="link font-medium" href="<?= e(url('/fiscal/configuracoes#certificado')) ?>">Instalar o certificado &rarr;</a><?php else: ?>Peça a quem configura o fiscal para instalar o certificado.<?php endif; ?><?php endif; ?>
        </p>
      <?php elseif ($st === 'ASSINADA'): ?>
        <p class="mt-1 text-sm">Assinada e aguardando a SEFAZ. <?= e((string) $n['motivo_rejeicao']) ?></p>
      <?php elseif ($st === 'CANCELADA'): ?>
        <p class="mt-1 text-sm">Cancelada em <?= e(dt($n['cancelada_em'])) ?>: <?= e((string) $n['cancelamento_motivo']) ?>. A venda e o estoque não foram alterados<?= $n['venda_id'] && $n['venda_status'] !== 'CANCELADO' ? ' — <a class="link" href="' . e(url('/vendas/' . (int) $n['venda_id'])) . '">abrir a venda</a> para cancelá-la, se for o caso' : '' ?>.</p>
      <?php elseif ($st === 'INUTILIZADA'): ?>
        <p class="mt-1 text-sm">O número <?= (int) $n['numero'] ?> foi inutilizado na SEFAZ (protocolo <?= e((string) $n['protocolo']) ?>). Emita a venda em uma nova nota.</p>
      <?php elseif ($st === 'ENVIADA'): ?>
        <p class="mt-1 text-sm">A nota foi enviada e a SEFAZ não respondeu. Consulte a situação antes de transmitir de novo, para não gerar duplicidade.</p>
      <?php endif; ?>
    </div>
    <?php if ($podeEmitir): ?>
      <div class="flex flex-wrap gap-2">
        <?php if ($st === 'ASSINADA'): ?>
          <form method="post" action="<?= e(url('/fiscal/nfe/' . $id . '/transmitir')) ?>" data-once><?= csrf_field() ?><button class="btn-primary"><?= icon('send', 'h-4 w-4') ?>Transmitir à SEFAZ</button></form>
        <?php endif; ?>
        <?php if (in_array($st, ['RASCUNHO', 'REJEITADA'], true) && can('fiscal.cancelar')): ?>
          <a class="btn-ghost" href="<?= e(url('/fiscal/inutilizacoes', ['serie' => (int) $n['serie'], 'numero' => (int) $n['numero']])) ?>" title="Desistir desta nota e inutilizar o número na SEFAZ"><?= icon('ban', 'h-4 w-4') ?>Inutilizar o número</a>
        <?php endif; ?>
        <?php if (in_array($st, ['ENVIADA', 'ASSINADA'], true)): ?>
          <form method="post" action="<?= e(url('/fiscal/nfe/' . $id . '/consultar')) ?>" data-once><?= csrf_field() ?><button class="btn-secondary"><?= icon('refresh', 'h-4 w-4') ?>Consultar na SEFAZ</button></form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($explicacao): ?>
    <div class="mt-4 rounded-md border border-line bg-white/70 p-3 text-sm">
      <p><span class="font-mono font-semibold"><?= (int) $explicacao['codigo'] ?></span> — <?= e($explicacao['oficial']) ?></p>
      <p class="mt-1"><span class="font-medium">O que significa:</span> <?= e($explicacao['explicacao']) ?><?= $explicacao['item'] ? ' (item ' . (int) $explicacao['item'] . ')' : '' ?></p>
      <p class="mt-1"><span class="font-medium">Como resolver:</span> <?= e($explicacao['acao']) ?></p>
    </div>
  <?php endif; ?>

  <?php if ($n['chave']): ?>
    <div class="mt-4 flex flex-wrap items-center gap-2">
      <span class="text-xs font-medium uppercase tracking-wide text-ink-muted">Chave de acesso</span>
      <code class="break-all rounded bg-white/80 px-2 py-1 font-mono text-sm tracking-wide" id="chave"><?= e($chaveFmt) ?></code>
      <button type="button" class="btn-ghost btn-xs" data-copy="<?= e($n['chave']) ?>" title="Copiar a chave (44 dígitos)"><?= icon('copy', 'h-3.5 w-3.5') ?>Copiar</button>
    </div>
  <?php endif; ?>
</section>

<?php if ($n['operacao'] !== 'VENDA'): ?>
  <div class="mb-4 flex flex-wrap items-center gap-2 text-sm">
    <span class="badge badge-indigo"><?= e(\Erp\Domain\Fiscal\Remessa::TIPOS[$n['operacao']]['rotulo'] ?? $n['operacao']) ?></span>
    <?php if ($ordem): ?><span>vinculada à <a class="link" href="<?= e(url('/producao/ordens/' . (int) $ordem['id'])) ?>">OP <?= (int) $ordem['numero'] ?></a> — <?= e($ordem['descricao']) ?></span><?php endif; ?>
    <?php if ($n['bem_codigo']): ?><span>vinculada ao bem <span class="font-mono"><?= e($n['bem_codigo']) ?></span> — <?= e($n['bem_nome']) ?></span><?php endif; ?>
    <?php if ($n['chave_referenciada']): ?><span class="text-ink-muted">· referencia a NF-e <span class="font-mono text-xs"><?= e(\Erp\Domain\Fiscal\Chave::formatar((string) $n['chave_referenciada'])) ?></span></span><?php endif; ?>
  </div>
<?php endif; ?>
<?php if ($saldo || $retornos): ?>
  <?php $this->insert('fiscal/nfe/_retornos', ['n' => $n, 'saldo' => $saldo ?: [], 'retornos' => $retornos, 'podeEmitir' => $podeEmitir]) ?>
<?php endif; ?>

<?php if ($st === 'AUTORIZADA' && ($podeEmitir || $podeCancelar)): ?>
  <?php $this->insert('fiscal/nfe/_acoes_autorizada', ['n' => $n, 'horasCancelar' => $horasCancelar, 'podeCancelar' => $podeCancelar, 'podeEmitir' => $podeEmitir]) ?>
<?php endif; ?>

<?php if ($previa): ?>
  <section class="card mb-6" aria-labelledby="t-corrigir">
    <div class="card-header">
      <h2 id="t-corrigir" class="card-title"><?= $st === 'REJEITADA' ? 'Corrigir e reemitir' : 'Gerar de novo' ?></h2>
      <span class="text-sm text-ink-muted">Mesmo número (<?= (int) $n['numero'] ?>), dados atualizados da venda e dos cadastros</span>
    </div>
    <div class="card-body">
      <?php $this->insert('fiscal/nfe/_pendencias', ['p' => $previa]) ?>
      <form method="post" action="<?= e(url('/fiscal/nfe/' . $id . '/reemitir')) ?>" data-once>
        <?= csrf_field() ?>
        <?php $this->insert('fiscal/nfe/_opcoes', ['o' => $previa['opcoes'], 'transportadoras' => $transportadoras]) ?>
        <div class="mt-4 flex flex-wrap items-center gap-3">
          <button class="btn-primary" <?= $previa['pendencias'] ? 'disabled' : '' ?>><?= icon($certificado ? 'send' : 'refresh', 'h-4 w-4') ?><?= $certificado ? 'Assinar e transmitir' : 'Gerar XML de novo' ?></button>
          <span class="text-sm text-ink-muted">Novo total: <span class="tnum font-medium text-ink"><?= e(money(Erp\Support\Dec::money((int) $previa['totais']['vNF']))) ?></span></span>
        </div>
      </form>
    </div>
  </section>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="min-w-0 xl:col-span-2">
    <div class="card">
      <div class="tabs px-4" role="tablist" data-tabs>
        <button type="button" class="tab" role="tab" data-tab="itens">Itens <span class="count"><?= count($itens) ?></span></button>
        <button type="button" class="tab" role="tab" data-tab="eventos" id="eventos">Eventos <span class="count"><?= count($eventos) ?></span></button>
        <button type="button" class="tab" role="tab" data-tab="transmissoes">Comunicação com a SEFAZ <span class="count"><?= count($transmissoes) ?></span></button>
        <button type="button" class="tab" role="tab" data-tab="historico">Histórico</button>
      </div>
      <div data-tab-panel="itens" role="tabpanel">
        <div class="table-wrap">
          <table class="table table-compact">
            <thead><tr><th>#</th><th>Produto</th><th>NCM</th><th>CFOP</th><th>CSOSN/CST</th><th class="text-right">Qtd.</th><th class="text-right">Unitário</th><th class="text-right">Total</th></tr></thead>
            <tbody>
            <?php foreach ($itens as $it): ?>
              <tr>
                <td class="tnum text-ink-muted"><?= (int) $it['numero_item'] ?></td>
                <td class="max-w-[300px]"><div class="font-medium"><?= e($it['descricao']) ?></div><div class="font-mono text-xs text-ink-muted"><?= e($it['codigo']) ?></div></td>
                <td class="font-mono text-xs"><?= e($it['ncm']) ?></td>
                <td class="font-mono text-sm font-semibold"><?= e($it['cfop']) ?></td>
                <td class="text-xs" title="<?= e(Tabelas::rotuloTributacao((string) $it['icms_cst'])) ?>"><?= e($it['icms_cst']) ?></td>
                <td class="whitespace-nowrap text-right tnum"><?= e(qty($it['quantidade'])) ?> <span class="text-xs text-ink-muted"><?= e($it['unidade']) ?></span></td>
                <td class="whitespace-nowrap text-right tnum"><?= e(money($it['valor_unitario'])) ?></td>
                <td class="whitespace-nowrap text-right tnum font-medium"><?= e(money($it['valor_total'])) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <div data-tab-panel="eventos" role="tabpanel" hidden>
        <?php $this->insert('fiscal/nfe/_eventos', ['n' => $n, 'eventos' => $eventos, 'horasCancelar' => $horasCancelar, 'podeCancelar' => $podeCancelar, 'podeEmitir' => $podeEmitir]) ?>
      </div>
      <div data-tab-panel="transmissoes" role="tabpanel" hidden>
        <?php if (!$transmissoes): ?>
          <?php $this->insert('components/empty', ['icon' => 'send', 'title' => 'Ainda não falamos com a SEFAZ', 'text' => 'Cada envio, consulta e evento aparece aqui com o código e a mensagem devolvidos.']) ?>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Quando</th><th>Serviço</th><th>Código</th><th>Mensagem</th><th class="text-right">Tempo</th></tr></thead>
              <tbody>
              <?php foreach ($transmissoes as $t): ?>
                <tr>
                  <td class="whitespace-nowrap text-sm"><?= e(dt($t['criado_em'], 'd/m/Y H:i:s')) ?><div class="text-xs text-ink-muted"><?= e($t['usuario'] ?? 'Sistema') ?></div></td>
                  <td class="text-sm"><?= e($servicos[$t['servico']] ?? $t['servico']) ?><?= $t['transporte'] === 'simulado' ? ' <span class="badge badge-purple">simulada</span>' : '' ?></td>
                  <td><span class="badge <?= (int) $t['sucesso'] ? 'badge-green' : 'badge-red' ?> font-mono"><?= e((string) ($t['cstat'] ?? '—')) ?></span></td>
                  <td class="max-w-[360px] text-sm"><?= e($t['motivo']) ?><?= $t['protocolo'] ? '<div class="font-mono text-xs text-ink-muted">prot. ' . e($t['protocolo']) . '</div>' : '' ?></td>
                  <td class="whitespace-nowrap text-right text-xs tnum text-ink-muted"><?= $t['duracao_ms'] !== null ? (int) $t['duracao_ms'] . ' ms' : '—' ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
      <div data-tab-panel="historico" role="tabpanel" hidden>
        <?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulosHist]) ?>
      </div>
    </div>
  </div>

  <aside class="space-y-6">
    <section class="card card-body text-sm" aria-labelledby="t-resumo">
      <h2 id="t-resumo" class="card-subtitle mb-3">Resumo</h2>
      <dl class="space-y-2">
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Natureza</dt><dd class="text-right"><?= e($n['natureza_operacao']) ?></dd></div>
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Destinatário</dt><dd class="text-right"><?= $n['destinatario_id'] ? '<a class="link" data-destinatario="' . (int) $n['destinatario_id'] . '" href="' . e(url('/cadastros/parceiros/' . (int) $n['destinatario_id'])) . '">' . e($n['destinatario']) . '</a>' : '—' ?><div class="font-mono text-xs text-ink-muted"><?= e(doc_fmt($n['destinatario_doc'])) ?></div></dd></div>
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Frete</dt><dd class="text-right"><?= e(Tabelas::MODALIDADE_FRETE[(int) $n['modalidade_frete']] ?? '—') ?><?= $n['transportadora'] ? '<div class="text-xs">' . e($n['transportadora']) . '</div>' : '' ?></dd></div>
        <div class="flex justify-between gap-3"><dt class="text-ink-muted">Produtos</dt><dd class="tnum"><?= e(money($n['valor_produtos'])) ?></dd></div>
        <?php if (Erp\Support\Dec::cents((string) $n['valor_desconto']) > 0): ?><div class="flex justify-between gap-3"><dt class="text-ink-muted">Desconto</dt><dd class="tnum">−<?= e(money($n['valor_desconto'])) ?></dd></div><?php endif; ?>
        <?php if (Erp\Support\Dec::cents((string) $n['valor_frete']) > 0): ?><div class="flex justify-between gap-3"><dt class="text-ink-muted">Frete</dt><dd class="tnum"><?= e(money($n['valor_frete'])) ?></dd></div><?php endif; ?>
        <?php if ($n['operacao'] !== 'VENDA'): ?>
          <div class="flex justify-between gap-3 border-t border-line pt-2 font-medium"><dt>Valor do material</dt><dd class="tnum"><?= e(money($n['valor_total'])) ?></dd></div>
          <p class="text-xs text-ink-soft">Sem valor comercial: não é venda, não gera cobrança e não entra no faturamento.</p>
        <?php else: ?>
          <div class="flex justify-between gap-3 border-t border-line pt-2 font-medium"><dt>Total da nota</dt><dd class="tnum"><?= e(money($n['valor_total'])) ?></dd></div>
        <?php endif; ?>
        <?php if (Erp\Support\Dec::cents((string) $n['valor_servicos_fora']) > 0): ?><div class="flex justify-between gap-3 text-xs"><dt class="text-ink-muted">Serviços fora (NFS-e)</dt><dd class="tnum"><?= e(money($n['valor_servicos_fora'])) ?></dd></div><?php endif; ?>
      </dl>
      <?php if ($n['informacoes_complementares']): ?>
        <p class="mt-3 border-t border-line pt-3 text-xs text-ink-soft"><?= nl2br(e($n['informacoes_complementares'])) ?></p>
      <?php endif; ?>
      <p class="mt-3 text-xs text-ink-muted">Criada por <?= e($n['criado_por_nome'] ?? 'sistema') ?> em <?= e(dt($n['criado_em'])) ?> · <?= e(plural((int) $n['tentativas'], 'tentativa', 'tentativas')) ?> de envio</p>
    </section>
  </aside>
</div>
