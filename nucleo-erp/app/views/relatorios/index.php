<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$grupos = [
    'Comercial' => ['faturamento', 'clientes', 'abc', 'propostas', 'carteira', 'vendedores'],
    'Financeiro e fiscal' => ['aging', 'nfe'],
    'Produção' => ['producao'],
];
?>
<?php $this->insert('components/page-header', [
    'title' => 'Relatórios',
    'desc' => 'Respostas para quem vende e para quem fabrica: o que foi faturado, de quem, quanto está na carteira, o que falta receber e quanto custou cada ordem de produção.',
    'crumbs' => [['Relatórios']],
]) ?>
<?php foreach ($grupos as $grupo => $slugs): ?>
  <?php $vis = array_values(array_filter($slugs, static fn (string $s): bool => isset($relatorios[$s]))); ?>
  <?php if (!$vis) { continue; } ?>
  <h2 class="mb-3 mt-6 text-xs font-semibold uppercase tracking-wider text-ink-muted first:mt-0"><?= e($grupo) ?></h2>
  <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
    <?php foreach ($vis as $s): ?>
      <?php [$tit, $desc, $ic] = $relatorios[$s]; ?>
      <a href="<?= e(url('/relatorios/' . $s)) ?>" class="card group flex items-start gap-3 p-4 transition hover:border-brand-300">
        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700"><?= icon($ic, 'h-5 w-5') ?></span>
        <span class="min-w-0">
          <span class="block font-medium text-ink group-hover:underline"><?= e($tit) ?></span>
          <span class="mt-0.5 block text-sm text-ink-muted"><?= e($desc) ?></span>
        </span>
      </a>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>
