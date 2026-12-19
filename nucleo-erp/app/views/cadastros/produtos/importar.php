<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$crumbs = [['Produtos e serviços', '/cadastros/produtos'], ['Importar planilha', $etapa === 'envio' ? null : '/cadastros/produtos/importar']];
if ($etapa !== 'envio') {
    $crumbs[] = [$etapa === 'previa' ? 'Prévia' : 'Resultado'];
}
$ajuda = [
    'tipo' => 'Produto ou Serviço (vazio = Produto)', 'codigo' => 'Código interno; vazio = gerado na série da categoria', 'descricao' => 'Obrigatória',
    'ean' => 'Código de barras com dígito verificador válido', 'unidade' => 'Sigla cadastrada: UN, PC, CJ, JG, KG, M, H…', 'fracionavel' => 'Sim/Não; vazio = segue a unidade',
    'categoria' => 'Nome exato de uma categoria ativa (ou Pai › Filha)', 'ncm' => '8 dígitos', 'cest' => '7 dígitos', 'origem' => '0 a 8 (0 = nacional)',
    'grupo_tributario' => 'Nome do grupo tributário', 'preco_de_venda' => 'Ex.: 1.234,56; vazio = calculado pelo custo e margem',
    'custo' => 'Último custo de compra (só para quem vê custos)', 'margem_desejada' => 'Ex.: 40 (para 40%)', 'promocao_inicio' => 'dd/mm/aaaa',
    'promocao_fim' => 'dd/mm/aaaa', 'controla_estoque' => 'Sim/Não; Não = sob encomenda', 'estoque_minimo' => 'Ponto de pedido',
];
?>
<?php if ($etapa === 'envio'): ?>
  <?php $this->insert('components/page-header', [
      'title' => 'Importar produtos de uma planilha', 'crumbs' => $crumbs,
      'desc' => 'Traga o catálogo de outro sistema ou de uma planilha. Nada é gravado antes de você conferir a prévia.',
  ]) ?>
  <div class="grid gap-6 lg:grid-cols-5">
    <div class="card lg:col-span-3">
      <div class="card-header"><h2 class="card-title">Como funciona</h2></div>
      <ol class="card-body space-y-4 text-sm">
        <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-semibold text-brand-700">1</span>
          <div><p class="font-medium text-ink">Baixe o modelo e preencha uma linha por produto</p>
            <p class="text-ink-muted">Mantenha o cabeçalho. As duas linhas de exemplo precisam ser apagadas.</p>
            <a class="btn-secondary btn-sm mt-2" href="<?= e(url('/cadastros/produtos/importar/modelo.csv')) ?>"><?= icon('download', 'h-4 w-4') ?>Baixar modelo (CSV)</a></div></li>
        <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-semibold text-brand-700">2</span>
          <div><p class="font-medium text-ink">Salve como CSV</p><p class="text-ink-muted">No Excel ou LibreOffice: Salvar como › CSV UTF-8 (separado por ponto e vírgula). Até <?= number_format(\Erp\Domain\Cadastros\ProdutosImportacao::MAX_LINHAS, 0, ',', '.') ?> linhas e 2 MB.</p></div></li>
        <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-50 text-xs font-semibold text-brand-700">3</span>
          <div><p class="font-medium text-ink">Envie e confira a prévia</p><p class="text-ink-muted">Cada linha é validada como no cadastro. Linhas com erro ficam de fora e você baixa o relatório para corrigir.</p></div></li>
      </ol>
    </div>
    <form method="post" action="<?= e(url('/cadastros/produtos/importar')) ?>" enctype="multipart/form-data" class="card lg:col-span-2" data-once novalidate>
      <?= csrf_field() ?>
      <div class="card-header"><h2 class="card-title">Enviar planilha</h2></div>
      <div class="card-body space-y-3">
        <label class="label" for="arquivo">Arquivo CSV <span class="text-bad">*</span></label>
        <input type="file" id="arquivo" name="arquivo" accept=".csv,text/csv" class="<?= e(field_class('arquivo')) ?> file:mr-3 file:rounded-md file:border-0 file:bg-brand-50 file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-brand-700" required<?= field_aria('arquivo') ?>>
        <?= error_for('arquivo') ?>
      </div>
      <div class="card-footer flex justify-end gap-2">
        <a class="btn-ghost" href="<?= e(url('/cadastros/produtos')) ?>">Voltar</a>
        <button type="submit" class="btn-primary"><?= icon('upload', 'h-4 w-4') ?>Enviar e conferir</button>
      </div>
    </form>
  </div>
  <details class="card mt-6">
    <summary class="card-header cursor-pointer"><h2 class="card-title">Colunas aceitas</h2><span class="text-xs text-ink-muted">Obrigatórias: "Descrição" e, nos produtos, "NCM" e "Grupo tributário" (exigidos pela NF-e). Colunas a mais são ignoradas.</span></summary>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr><th>Coluna</th><th>O que informar</th></tr></thead>
        <tbody><?php foreach ($colunas as $k => [$rot]): ?><tr><td class="whitespace-nowrap font-medium"><?= e($rot) ?></td><td class="text-sm text-ink-muted"><?= e($ajuda[$k] ?? '') ?></td></tr><?php endforeach; ?></tbody>
      </table>
    </div>
  </details>

<?php elseif ($etapa === 'previa'): ?>
  <?php $total = $analise['validas'] + $analise['invalidas']; ?>
  <?php $this->insert('components/page-header', [
      'title' => 'Confira antes de importar', 'crumbs' => $crumbs,
      'desc' => sprintf('Arquivo "%s" · %s. Nada foi gravado ainda.', $imp['nome'], plural($total, 'linha', 'linhas')),
  ]) ?>
  <div class="mb-6 grid gap-4 sm:grid-cols-2">
    <div class="stat"><div class="stat-label">Prontas para importar</div><div class="stat-value tnum text-good"><?= number_format($analise['validas'], 0, ',', '.') ?></div><div class="stat-foot">viram produtos novos, com histórico de criação</div></div>
    <div class="stat"><div class="stat-label">Com erro</div><div class="stat-value tnum <?= $analise['invalidas'] ? 'text-bad' : 'text-ink-faint' ?>"><?= number_format($analise['invalidas'], 0, ',', '.') ?></div><div class="stat-foot"><?= $analise['invalidas'] ? 'ficam de fora — corrija e envie de novo' : 'nenhuma linha recusada' ?></div></div>
  </div>
  <?php if ($analise['ignoradas']): ?>
    <div class="alert alert-warning mb-4" role="status"><?= icon('alert', 'h-5 w-5 shrink-0') ?><div>Colunas não reconhecidas e ignoradas: <b><?= e(implode(', ', $analise['ignoradas'])) ?></b>. Confira o cabeçalho no modelo.</div></div>
  <?php endif; ?>
  <?php if ($analise['sem_custos']): ?>
    <div class="alert alert-info mb-4" role="status"><?= icon('lock', 'h-5 w-5 shrink-0') ?><div>Seu perfil não vê custos: as colunas Custo e Margem desejada foram ignoradas.</div></div>
  <?php endif; ?>

  <?php if ($analise['invalidas']): ?>
    <div class="card mb-6">
      <div class="card-header">
        <div><h2 class="card-title">Linhas com erro</h2><p class="card-subtitle">O número da linha é o da planilha (a linha 1 é o cabeçalho).</p></div>
        <a class="btn-secondary btn-sm" href="<?= e(url('/cadastros/produtos/importar/erros.csv')) ?>"><?= icon('download', 'h-4 w-4') ?>Baixar relatório de erros</a>
      </div>
      <div class="table-wrap">
        <table class="table table-compact">
          <thead><tr><th class="text-right">Linha</th><th>Código</th><th>Descrição</th><th>O que corrigir</th></tr></thead>
          <tbody>
          <?php foreach (array_slice(array_filter($analise['linhas'], static fn ($l) => $l['erros']), 0, 300) as $l): ?>
            <tr>
              <td class="text-right tnum"><?= (int) $l['linha'] ?></td>
              <td class="whitespace-nowrap font-mono text-xs"><?= e($l['codigo']) ?></td>
              <td class="max-w-[280px]"><?= e($l['nome']) ?: '<span class="text-ink-faint">—</span>' ?></td>
              <td><ul class="space-y-0.5 text-sm"><?php foreach ($l['erros'] as $campo => $msg): ?><li><span class="font-medium text-bad"><?= e($campo) ?>:</span> <?= e($msg) ?></li><?php endforeach; ?></ul></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($analise['validas']): ?>
    <div class="card mb-6">
      <div class="card-header"><h2 class="card-title">Prontas para importar</h2></div>
      <div class="table-wrap">
        <table class="table table-compact">
          <thead><tr><th class="text-right">Linha</th><th>Código</th><th>Descrição</th><th class="text-right">Preço de venda</th></tr></thead>
          <tbody>
          <?php foreach (array_slice(array_filter($analise['linhas'], static fn ($l) => !$l['erros']), 0, 300) as $l): ?>
            <tr>
              <td class="text-right tnum"><?= (int) $l['linha'] ?></td>
              <td class="whitespace-nowrap font-mono text-xs"><?= e($l['codigo']) ?></td>
              <td><?= e($l['nome']) ?></td>
              <td class="whitespace-nowrap text-right tnum"><?= $l['preco'] !== '' && ($c = \Erp\Support\Dec::parse($l['preco'], 2)) !== null ? e(money($c)) : '<span class="text-xs text-ink-muted">pela margem</span>' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($analise['validas'] > 300): ?><p class="border-t border-line px-4 py-2 text-xs text-ink-muted">Mostrando as 300 primeiras.</p><?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
    <form method="post" action="<?= e(url('/cadastros/produtos/importar/cancelar')) ?>"><?= csrf_field() ?><button class="btn-ghost">Cancelar</button></form>
    <a class="btn-secondary" href="<?= e(url('/cadastros/produtos/importar')) ?>"><?= icon('upload', 'h-4 w-4') ?>Enviar outra planilha</a>
    <form method="post" action="<?= e(url('/cadastros/produtos/importar/confirmar')) ?>" data-once>
      <?= csrf_field() ?>
      <input type="hidden" name="token" value="<?= e($imp['token']) ?>">
      <button class="btn-primary"<?= $analise['validas'] ? '' : ' disabled' ?>><?= icon('check', 'h-4 w-4') ?><?= $analise['validas'] ? 'Importar ' . e(plural($analise['validas'], 'produto', 'produtos')) : 'Nada para importar' ?></button>
    </form>
  </div>

<?php else: ?>
  <?php $this->insert('components/page-header', [
      'title' => 'Importação concluída', 'crumbs' => $crumbs,
      'desc' => sprintf('Arquivo "%s": %s, %s.', $res['nome'], plural(count($res['criados']), 'produto criado', 'produtos criados'), plural(count($res['erros']), 'linha recusada', 'linhas recusadas')),
      'actions' => '<a class="btn-secondary" href="' . e(url('/cadastros/produtos/importar')) . '">' . icon('upload', 'h-4 w-4') . 'Importar outra planilha</a><a class="btn-primary" href="' . e(url('/cadastros/produtos')) . '">Ver catálogo</a>',
  ]) ?>
  <?php if ($res['erros']): ?>
    <div class="alert alert-warning mb-6" role="status"><?= icon('alert', 'h-5 w-5 shrink-0') ?>
      <div class="flex flex-1 flex-wrap items-center justify-between gap-2"><span><?= e(plural(count($res['erros']), 'linha ficou', 'linhas ficaram')) ?> de fora por erro. Corrija no relatório e envie só essas linhas.</span>
        <a class="btn-secondary btn-sm" href="<?= e(url('/cadastros/produtos/importar/erros.csv')) ?>"><?= icon('download', 'h-4 w-4') ?>Baixar relatório de erros</a></div>
    </div>
  <?php endif; ?>
  <div class="card">
    <div class="card-header"><h2 class="card-title">Produtos criados</h2></div>
    <?php if (!$criados): ?>
      <?php $this->insert('components/empty', ['icon' => 'inbox', 'title' => 'Nenhum produto criado', 'text' => 'Todas as linhas tinham erro. Baixe o relatório, corrija e envie de novo.']) ?>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table table-compact">
          <thead><tr><th>Código</th><th>Descrição</th><th class="text-right">Preço de venda</th></tr></thead>
          <tbody>
          <?php foreach ($criados as $c): ?>
            <tr class="row-link" data-href="<?= e(url('/cadastros/produtos/' . (int) $c['id'])) ?>">
              <td class="whitespace-nowrap font-mono text-xs"><?= e($c['codigo']) ?></td>
              <td><a class="font-medium hover:underline" href="<?= e(url('/cadastros/produtos/' . (int) $c['id'])) ?>"><?= e($c['nome']) ?></a></td>
              <td class="whitespace-nowrap text-right tnum"><?= e(money($c['preco_venda'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>
