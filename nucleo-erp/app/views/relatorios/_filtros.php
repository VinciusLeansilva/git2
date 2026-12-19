<?php
/**
 * Cabeçalho + filtros comuns dos relatórios.
 * @var array<string,string> $f @var string $slug @var array{0:string,1:string} $info @var bool|null $semPeriodo @var string|null $extra HTML de filtros extras
 */
$semPeriodo ??= false;
$extra ??= '';
$hoje = date('Y-m-d');
$presets = [
    'Este mês' => [date('Y-m-01'), $hoje],
    'Mês passado' => [date('Y-m-01', (int) strtotime('first day of last month')), date('Y-m-t', (int) strtotime('last day of last month'))],
    'Últimos 90 dias' => [date('Y-m-d', (int) strtotime('-89 days')), $hoje],
    'Este ano' => [date('Y-01-01'), $hoje],
];
$acoes = '<a class="btn-secondary" href="' . e(url('/relatorios/' . $slug . qs(['formato' => 'csv']))) . '">' . icon('download', 'h-4 w-4') . 'CSV</a>'
    . '<button type="button" class="btn-secondary" data-imprimir>' . icon('printer', 'h-4 w-4') . 'Imprimir</button>';
$this->insert('components/page-header', [
    'title' => $info[0], 'desc' => $info[1], 'crumbs' => [['Relatórios', '/relatorios'], [$info[0]]], 'actions' => $acoes,
]);
?>
<div class="mb-2 hidden text-sm print:block"><?= e(app_name()) ?> · <?= e((string) (empresa_atual()['nome'] ?? '')) ?><?= $semPeriodo ? ' · posição em ' . e(d($hoje)) : ' · período de ' . e(d($f['de'])) . ' a ' . e(d($f['ate'])) ?> · emitido em <?= e(date('d/m/Y H:i')) ?></div>
<form method="get" class="card no-print mb-6 flex flex-wrap items-end gap-3 p-4" data-autosubmit>
  <?php if (!$semPeriodo): ?>
    <div><label class="label" for="de">De</label><input type="date" class="input" id="de" name="de" value="<?= e($f['de']) ?>"></div>
    <div><label class="label" for="ate">Até</label><input type="date" class="input" id="ate" name="ate" value="<?= e($f['ate']) ?>"></div>
  <?php endif; ?>
  <?= $extra ?>
  <?php if (!$semPeriodo): ?>
    <div class="flex flex-wrap gap-1">
      <?php foreach ($presets as $rot => [$a, $b]): ?>
        <a class="btn-ghost btn-sm <?= $f['de'] === $a && $f['ate'] === $b ? 'bg-canvas font-semibold' : '' ?>" href="<?= e(url('/relatorios/' . $slug . qs(['de' => $a, 'ate' => $b]))) ?>"><?= e($rot) ?></a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</form>
<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/relatorios.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
