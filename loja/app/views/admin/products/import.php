<?php
/** @var \Loja\Core\View $this */
$this->layout('layouts/admin');
$help = [
    'slug' => 'Identificador do produto no endereço. Linhas com o mesmo slug são variações do mesmo produto.',
    'nome' => 'Nome do produto (obrigatório para produtos novos).',
    'tipo' => '"fisico" ou "digital".',
    'status' => '"draft" (rascunho), "active" (publicado) ou "archived".',
    'destaque' => '1 para destacar na página inicial.',
    'categorias' => 'Separe por | e use > para subcategorias. Ex.: Materiais > Matemática | Ofertas. Categorias novas são criadas.',
    'opcoes' => 'Nomes das opções separados por |. Ex.: Tamanho|Cor.',
    'opcao1' => 'Valor da 1ª opção nesta linha (ex.: P). Idem opcao2 e opcao3.',
    'preco' => 'Preço de venda. Aceita 49,90 ou 49.90.',
    'preco_de' => 'Preço "de" (riscado). Só aparece se for maior que o preço.',
    'estoque' => 'Quantidade disponível (substitui o estoque atual).',
    'controlar_estoque' => '1 para controlar estoque, 0 para venda ilimitada.',
];
?>
<?php $this->start('actions'); ?>
  <a class="btn btn-ghost btn-sm" href="/admin/produtos"><?= icon('chevron-left', 'h-4 w-4') ?>Produtos</a>
<?php $this->end(); ?>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="space-y-6 xl:col-span-2">
    <section class="card card-pad">
      <h2 class="font-semibold">1. Baixe o modelo</h2>
      <p class="mt-1 text-sm text-ink-soft">Abra no Excel, Google Planilhas ou LibreOffice, preencha uma linha por variação e salve como <strong>CSV</strong>. Para atualizar preços e estoques em massa, exporte seus produtos, edite e importe de volta.</p>
      <div class="mt-4 flex flex-wrap gap-2">
        <a class="btn btn-outline btn-sm" href="/admin/produtos/modelo.csv"><?= icon('download', 'h-4 w-4') ?>Modelo de planilha</a>
        <a class="btn btn-ghost btn-sm" href="/admin/produtos/exportar"><?= icon('download', 'h-4 w-4') ?>Exportar meus produtos</a>
      </div>
    </section>

    <section class="card card-pad">
      <h2 class="font-semibold">2. Envie a planilha</h2>
      <form method="post" action="/admin/produtos/importar" enctype="multipart/form-data" class="mt-3 space-y-3" data-confirm="Importar a planilha? Produtos com o mesmo slug serão atualizados.">
        <?= csrf_field() ?>
        <input class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-semibold hover:file:bg-slate-200" type="file" name="file" accept=".csv,text/csv" required>
        <p class="help">Até 5 MB e 5.000 linhas. Células vazias mantêm o valor atual dos produtos existentes. Fotos são adicionadas depois, na tela de cada produto.</p>
        <button class="btn btn-primary btn-sm"><?= icon('doc', 'h-4 w-4') ?>Importar</button>
      </form>
    </section>

    <?php if (is_array($report ?? null)): ?>
      <section class="card card-pad" aria-live="polite">
        <h2 class="font-semibold">Resultado</h2>
        <p class="mt-2 text-sm"><strong><?= (int) $report['created'] ?></strong> criados · <strong><?= (int) $report['updated'] ?></strong> atualizados · <strong><?= count($report['errors']) ?></strong> com erro</p>
        <?php if ($report['errors']): ?>
          <ul class="mt-3 max-h-80 list-disc space-y-1 overflow-y-auto pl-5 text-sm text-rose-800">
            <?php foreach ($report['errors'] as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <p class="mt-3 text-sm text-ink-muted">Produtos novos entram como rascunho, a menos que a coluna status diga "active". <a class="link" href="/admin/produtos?status=draft">Ver rascunhos</a></p>
      </section>
    <?php endif; ?>
  </div>

  <section class="card card-pad">
    <h2 class="font-semibold">Colunas</h2>
    <dl class="mt-3 space-y-2.5 text-sm">
      <?php foreach ($columns as $c): ?>
        <div><dt class="font-mono text-xs font-semibold"><?= e($c) ?></dt><?php if (isset($help[$c])): ?><dd class="text-xs text-ink-muted"><?= e($help[$c]) ?></dd><?php endif; ?></div>
      <?php endforeach; ?>
    </dl>
  </section>
</div>
