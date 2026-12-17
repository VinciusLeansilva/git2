<?php
/**
 * Gráfico de barras (série única) em SVG gerado no servidor.
 * Regras visuais: barras #257de0 com no máximo 24px, só a maior barra rotulada, dica ao passar o mouse
 * e tabela equivalente em <details> para leitores de tela e conferência.
 *
 * @var list<array{label:string,value:int,tip?:string}> $data valores em centavos (ou unidade inteira)
 * @var string $caption descrição do gráfico
 * @var string $format 'money' | 'int'
 * @var int|null $height
 */
$format ??= 'money';
$height = (int) ($height ?? 220);
$fmt = static fn (int $v): string => $format === 'money' ? money($v) : number_format($v, 0, ',', '.');
$fmtShort = static function (int $v) use ($format): string {
    $n = $format === 'money' ? $v / 100 : $v;
    $abs = abs($n);
    if ($abs >= 1_000_000) {
        return number_format($n / 1_000_000, 1, ',', '.') . ' mi';
    }
    if ($abs >= 1_000) {
        return number_format($n / 1_000, 1, ',', '.') . ' mil';
    }
    return number_format($n, 0, ',', '.');
};
$n = count($data);
$max = 0;
$maxIdx = -1;
foreach ($data as $i => $p) {
    if ($p['value'] > $max) {
        $max = $p['value'];
        $maxIdx = $i;
    }
}
$W = 720;
$padL = 56;
$padR = 8;
$padT = 22;
$padB = 26;
$plotW = $W - $padL - $padR;
$plotH = $height - $padT - $padB;
$ticks = 4;
$niceMax = $max > 0 ? $max : 1;
$step = $plotW / max(1, $n);
$barW = min(24, max(4, $step * 0.6));
$labelEvery = (int) max(1, ceil($n / 12));
?>
<figure class="w-full">
  <svg viewBox="0 0 <?= $W ?> <?= $height ?>" class="h-auto w-full" role="img" aria-label="<?= e($caption) ?>">
    <?php for ($t = 0; $t <= $ticks; $t++): $y = $padT + $plotH - $plotH * $t / $ticks; $val = (int) round($niceMax * $t / $ticks); ?>
      <line x1="<?= $padL ?>" x2="<?= $W - $padR ?>" y1="<?= round($y, 1) ?>" y2="<?= round($y, 1) ?>" class="chart-grid"<?= $t === 0 ? ' stroke-width="1.5"' : '' ?>/>
      <text x="<?= $padL - 8 ?>" y="<?= round($y + 4, 1) ?>" text-anchor="end" class="chart-axis"><?= e($fmtShort($val)) ?></text>
    <?php endfor; ?>
    <?php foreach ($data as $i => $p):
        $h = $max > 0 ? max(0, $plotH * $p['value'] / $niceMax) : 0;
        $x = $padL + $step * $i + ($step - $barW) / 2;
        $y = $padT + $plotH - $h;
        $r = min(4, $barW / 2, $h);
        $tip = $p['tip'] ?? ($p['label'] . ': ' . $fmt($p['value']));
    ?>
      <g>
        <rect x="<?= round($padL + $step * $i, 1) ?>" y="<?= $padT ?>" width="<?= round($step, 1) ?>" height="<?= $plotH ?>" fill="transparent" data-tip="<?= e($tip) ?>"/>
        <?php if ($h > 0): ?>
          <path class="chart-bar" tabindex="0" data-tip="<?= e($tip) ?>" aria-label="<?= e($tip) ?>"
            d="M<?= round($x, 1) ?>,<?= round($padT + $plotH, 1) ?> V<?= round($y + $r, 1) ?> Q<?= round($x, 1) ?>,<?= round($y, 1) ?> <?= round($x + $r, 1) ?>,<?= round($y, 1) ?> H<?= round($x + $barW - $r, 1) ?> Q<?= round($x + $barW, 1) ?>,<?= round($y, 1) ?> <?= round($x + $barW, 1) ?>,<?= round($y + $r, 1) ?> V<?= round($padT + $plotH, 1) ?> Z"/>
        <?php endif; ?>
        <?php if ($i === $maxIdx && $max > 0): ?>
          <text x="<?= round($x + $barW / 2, 1) ?>" y="<?= round($y - 6, 1) ?>" text-anchor="middle" class="fill-ink text-[11px] font-semibold"><?= e($fmtShort($p['value'])) ?></text>
        <?php endif; ?>
        <?php if ($i % $labelEvery === 0 || $i === $n - 1): ?>
          <text x="<?= round($padL + $step * $i + $step / 2, 1) ?>" y="<?= $height - 8 ?>" text-anchor="middle" class="chart-axis"><?= e($p['label']) ?></text>
        <?php endif; ?>
      </g>
    <?php endforeach; ?>
  </svg>
  <details class="mt-2 text-xs text-ink-muted">
    <summary class="inline-flex items-center gap-1 hover:text-ink"><?= icon('list', 'h-3.5 w-3.5') ?>Ver dados em tabela</summary>
    <table class="table table-compact mt-2">
      <caption class="sr-only"><?= e($caption) ?></caption>
      <thead><tr><th>Período</th><th class="num">Valor</th></tr></thead>
      <tbody><?php foreach ($data as $p): ?><tr><td><?= e($p['label']) ?></td><td class="num"><?= e($fmt($p['value'])) ?></td></tr><?php endforeach; ?></tbody>
    </table>
  </details>
</figure>
