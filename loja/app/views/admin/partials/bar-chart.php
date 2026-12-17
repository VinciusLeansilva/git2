<?php
/**
 * Gráfico de colunas de uma série (valores em centavos). Cor única validada (#257de0),
 * colunas finas com topo arredondado, tooltip no hover/foco e tabela acessível.
 *
 * @var list<array{label:string,full:string,value:int,extra?:string}> $points
 * @var string $caption
 */
$height = $height ?? 220;
$max = 0;
foreach ($points as $pt) {
    $max = max($max, (int) $pt['value']);
}
$maxReais = $max / 100;
$rough = $maxReais > 0 ? $maxReais / 4 : 25;
$mag = 10 ** floor(log10($rough));
$res = $rough / $mag;
$step = ($res <= 1 ? 1 : ($res <= 2 ? 2 : ($res <= 2.5 ? 2.5 : ($res <= 5 ? 5 : 10)))) * $mag;
$step = max(1, $step);
$topReais = $step * max(1, (int) ceil($maxReais / $step));
$topCents = (int) round($topReais * 100);
$compact = $topReais >= 10000;
$tick = static function (float $reais) use ($compact): string {
    if (!$compact) {
        return 'R$ ' . number_format($reais, 0, ',', '.');
    }
    if ($reais >= 1000000) {
        return 'R$ ' . rtrim(rtrim(number_format($reais / 1000000, 1, ',', '.'), '0'), ',') . ' mi';
    }
    return 'R$ ' . rtrim(rtrim(number_format($reais / 1000, 1, ',', '.'), '0'), ',') . ' mil';
};
$ticks = [];
for ($v = 0.0; $v <= $topReais + 0.001; $v += $step) {
    $ticks[] = $v;
}
$n = count($points);
$maxIndex = null;
foreach ($points as $i => $pt) {
    if ($pt['value'] > 0 && ($maxIndex === null || $pt['value'] > $points[$maxIndex]['value'])) {
        $maxIndex = $i;
    }
}
$labelIdx = $n <= 12 ? range(0, max(0, $n - 1)) : [0, intdiv($n - 1, 2), $n - 1];
?>
<figure>
  <div class="relative" style="height: <?= (int) $height ?>px">
    <div class="absolute inset-0 bottom-6 top-5 left-16">
      <?php foreach ($ticks as $t): ?>
        <div class="absolute inset-x-0 border-t border-slate-100" style="bottom: <?= round($topReais > 0 ? $t / $topReais * 100 : 0, 3) ?>%">
          <span class="absolute -left-16 w-14 -translate-y-1/2 text-right text-[11px] tabular-nums text-ink-muted"><?= e($tick($t)) ?></span>
        </div>
      <?php endforeach; ?>
      <div class="absolute inset-0 flex items-end gap-[2px]">
        <?php foreach ($points as $i => $pt): ?>
          <?php $pct = $topCents > 0 ? min(100, $pt['value'] / $topCents * 100) : 0; $sub = $pt['full'] . (!empty($pt['extra']) ? ' · ' . $pt['extra'] : ''); ?>
          <div class="group relative flex h-full min-w-0 flex-1 cursor-default items-end justify-center rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-sky-400"
               tabindex="0" role="img" aria-label="<?= e($pt['full'] . ': ' . money($pt['value']) . (!empty($pt['extra']) ? ', ' . $pt['extra'] : '')) ?>"
               data-tip="<?= e(money($pt['value'])) ?>" data-tip-sub="<?= e($sub) ?>">
            <?php if ($pt['value'] > 0): ?>
              <span class="block w-full max-w-[24px] rounded-t-[4px] bg-[#257de0] transition-colors group-hover:bg-[#1b64be] group-focus-visible:bg-[#1b64be]" style="height: max(2px, <?= round($pct, 3) ?>%)"></span>
            <?php endif; ?>
            <?php if ($i === $maxIndex): ?>
              <span class="pointer-events-none absolute whitespace-nowrap text-[11px] font-semibold tabular-nums text-ink-soft <?= $i === 0 ? 'left-0' : ($i === $n - 1 ? 'right-0' : 'left-1/2 -translate-x-1/2') ?>" style="bottom: calc(<?= round($pct, 3) ?>% + 4px)"><?= e(money($pt['value'])) ?></span>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if ($max === 0): ?>
        <div class="absolute inset-0 flex items-center justify-center"><p class="rounded-lg bg-white/90 px-3 py-1.5 text-sm text-ink-muted">Nenhuma venda paga neste período.</p></div>
      <?php endif; ?>
    </div>
    <div class="absolute inset-x-0 bottom-0 left-16 h-5">
      <?php foreach ($labelIdx as $i): ?>
        <?php $left = $n > 0 ? ($i + 0.5) / $n * 100 : 0; ?>
        <span class="absolute top-1 whitespace-nowrap text-[11px] text-ink-muted <?= $i === 0 && $n > 12 ? '' : ($i === $n - 1 && $n > 12 ? '-translate-x-full' : '-translate-x-1/2') ?>" style="left: <?= $i === 0 && $n > 12 ? '0' : round($left, 3) . '%' ?>"><?= e($points[$i]['label']) ?></span>
      <?php endforeach; ?>
    </div>
  </div>
  <figcaption class="mt-3">
    <details class="text-sm">
      <summary class="cursor-pointer text-xs font-medium text-ink-muted hover:text-ink">Ver dados em tabela</summary>
      <div class="mt-2 max-h-64 overflow-auto rounded-lg border border-slate-200">
        <table class="adm-table">
          <caption class="sr-only"><?= e($caption) ?></caption>
          <thead><tr><th scope="col">Data</th><th scope="col" class="text-right">Valor</th><th scope="col" class="text-right">Detalhe</th></tr></thead>
          <tbody>
          <?php foreach ($points as $pt): ?>
            <tr><td><?= e($pt['full']) ?></td><td class="text-right tabular-nums"><?= e(money($pt['value'])) ?></td><td class="text-right text-ink-muted"><?= e($pt['extra'] ?? '') ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </details>
  </figcaption>
</figure>
