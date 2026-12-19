<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\ImportadorNfe;

$this->layout('layouts/app', ['title' => $title]);
$abas = ['PENDENTE' => 'Aguardando conferência', 'IMPORTADA' => 'Importadas', 'DESCARTADA' => 'Descartadas', 'TODAS' => 'Todas'];
$cores = ['PENDENTE' => ['Aguardando conferência', 'yellow'], 'IMPORTADA' => ['Importada', 'green'], 'DESCARTADA' => ['Descartada', 'gray']];
?>
<?php $this->insert('components/page-header', [
    'title' => $title,
    'desc' => 'Notas de aço, componentes e tratamento térmico: o XML vira compra recebida, entrada no estoque e contas a pagar.',
    'crumbs' => [['Compras', '/compras'], ['Importar XML']],
]) ?>

<?php if ($semCnpj): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('alert', 'h-5 w-5 shrink-0') ?>
    <p>O CNPJ da empresa não está cadastrado: sem ele não dá para conferir se a nota foi emitida para vocês. Peça ao administrador para completar o cadastro da empresa.</p>
  </div>
<?php endif; ?>

<form method="post" action="<?= e(url('/compras/importar-xml')) ?>" enctype="multipart/form-data" class="card mb-6 p-0" data-once data-upload-nfe>
  <?= csrf_field() ?>
  <label for="xml" class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border-2 border-dashed border-line px-6 py-8 text-center transition-colors hover:border-brand-500 hover:bg-canvas <?= has_error('xml') ? 'border-red-400' : '' ?>" data-dropzone>
    <?= icon('upload', 'h-8 w-8 text-brand-600') ?>
    <span class="text-base font-semibold text-ink">Arraste os XMLs aqui ou clique para escolher</span>
    <span class="text-sm text-ink-muted">Arquivo <code>.xml</code> autorizado (nfeProc) enviado pelo fornecedor — pode selecionar várias notas. Até 3 MB cada.</span>
    <span class="text-sm font-medium text-brand-700" data-arquivos aria-live="polite"></span>
    <input id="xml" name="xml[]" type="file" accept=".xml,application/xml,text/xml" multiple class="sr-only" required<?= field_aria('xml') ?>>
  </label>
  <?php if (has_error('xml')): ?><div class="px-6 pt-3 whitespace-pre-line"><?= error_for('xml') ?></div><?php endif; ?>
  <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-4">
    <p class="text-sm text-ink-muted"><?= icon('shield', 'h-4 w-4 inline') ?> Conferimos assinatura digital, protocolo da SEFAZ, destinatário e duplicidade antes de aceitar.</p>
    <button class="btn-primary"><?= icon('upload', 'h-4 w-4') ?>Enviar para conferência</button>
  </div>
</form>

<div class="card">
  <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4">
    <nav class="tabs border-0" aria-label="Situação">
      <?php foreach ($abas as $k => $rot): ?>
        <a class="tab <?= $status === $k ? 'tab-active' : '' ?>" href="<?= e(url('/compras/importar-xml' . qs(['status' => $k, 'page' => null]))) ?>" <?= $status === $k ? 'aria-current="page"' : '' ?>>
          <?= e($rot) ?><?php if ($k !== 'TODAS'): ?> <span class="count"><?= (int) ($contagem[$k] ?? 0) ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <form method="get" class="py-2" data-autosubmit>
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="search" name="q" value="<?= e($q) ?>" class="input input-sm w-64" placeholder="Fornecedor, CNPJ, número ou chave" aria-label="Buscar notas">
    </form>
  </div>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', $status === 'PENDENTE' && $q === ''
        ? ['icon' => 'inbox', 'title' => 'Nenhuma nota esperando conferência', 'text' => 'Quando o fornecedor mandar o XML por e-mail, envie aqui em cima: a nota fica nesta fila até alguém conferir os itens.']
        : ['icon' => 'search', 'title' => 'Nenhuma nota encontrada', 'text' => 'Troque a aba ou a busca.']) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr>
          <?= sort_th('NF-e', 'emissao', $lista['sort']) ?>
          <?= sort_th('Fornecedor', 'fornecedor', $lista['sort']) ?>
          <?= sort_th('Enviada', 'enviado', $lista['sort']) ?>
          <th>Situação</th>
          <?php if ($verCustos): ?><?= sort_th('Valor', 'valor', $lista['sort'], 'text-right') ?><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($lista['rows'] as $n): ?>
          <tr class="row-link" data-href="<?= e(url('/compras/importar-xml/' . (int) $n['id'])) ?>">
            <td>
              <a class="link font-medium" href="<?= e(url('/compras/importar-xml/' . (int) $n['id'])) ?>">Nº <?= (int) $n['numero'] ?>/<?= (int) $n['serie'] ?></a>
              <p class="text-xs text-ink-muted">emitida em <?= e(dt($n['data_emissao'], 'd/m/Y')) ?></p>
            </td>
            <td><span class="font-medium"><?= e($n['emitente_nome']) ?></span><p class="text-xs text-ink-muted"><?= e(doc_fmt($n['emitente_documento'])) ?></p></td>
            <td class="text-sm"><?= e(dt($n['criado_em'])) ?><?php if ($n['enviado_por']): ?><p class="text-xs text-ink-muted"><?= e($n['enviado_por']) ?></p><?php endif; ?></td>
            <td>
              <?= badge((string) $n['status'], $cores) ?>
              <?php if ($n['compra_numero']): ?><a class="link ml-1 text-sm" href="<?= e(url('/compras/' . (int) $n['compra_id'])) ?>">compra #<?= (int) $n['compra_numero'] ?></a><?php endif; ?>
            </td>
            <?php if ($verCustos): ?><td class="tnum text-right"><?= e(money($n['valor_total'])) ?></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/compras.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
