<?php
/**
 * Gráfico de barras do saldo de caixa por período (série única, aceita valores negativos).
 * Regras visuais: barras #257de0 (até 24px, cantos de 4px), eixo zero marcado, saldo negativo em vermelho
 * sempre acompanhado de texto (dica e tabela), rótulo só no menor saldo, tabela equivalente em <details>.
 *
 * @var list<array{label:string,value:int,tip:string}> $data valores em centavos
 * @var string $caption
 */
$height = 220;
$W = 720;
$padL = 64;
$padR = 8;
$padT = 30;
$padB = 26;
$plotW = $W - $padL - $padR;
$plotH = $height - $padT - $padB;
$n = count($data);
$vals = array_column($data, 'value');
$max = max(0, ...($vals ?: [0]));
$min = min(0, ...($vals ?: [0]));
$range = max(1, $max - $min);
$y = static fn (int $v): float => $padT + $plotH * ($max - $v) / $range;
$zeroY = $y(0);
$step = $plotW / max(1, $n);
$barW = min(24, max(3, $step * 0.6));
$minIdx = $vals ? array_search(min($vals), $vals, true) : -1;
$labelEvery = (int) max(1, ceil($n / 12));
$short = static function (int $v): string {
    $r = $v / 100;
    $a = abs($r);
    return $a >= 1_000_000 ? number_format($r / 1_000_000, 1, ',', '.') . ' mi' : ($a >= 1_000 ? number_format($r / 1_000, 0, ',', '.') . ' mil' : number_format($r, 0, ',', '.'));
};
?>
<figure class="w-full">
  <svg viewBox="0 0 <?= $W ?> <?= $height ?>" class="h-auto w-full" role="img" aria-label="<?= e($caption) ?>">
    <?php for ($t = 0; $t <= 4; $t++): $val = (int) round($max - $range * $t / 4); $yy = $padT + $plotH * $t / 4; ?>
      <line x1="<?= $padL ?>" x2="<?= $W - $padR ?>" y1="<?= round($yy, 1) ?>" y2="<?= round($yy, 1) ?>" class="chart-grid"/>
      <text x="<?= $padL - 8 ?>" y="<?= round($yy + 4, 1) ?>" text-anchor="end" class="chart-axis"><?= e($short($val)) ?></text>
    <?php endfor; ?>
    <line x1="<?= $padL ?>" x2="<?= $W - $padR ?>" y1="<?= round($zeroY, 1) ?>" y2="<?= round($zeroY, 1) ?>" stroke="rgb(var(--ink-muted))" stroke-width="1.2"/>
    <?php foreach ($data as $i => $p):
        $v = $p['value'];
        $x = $padL + $step * $i + ($step - $barW) / 2;
        $top = min($y($v), $zeroY);
        $h = abs($y($v) - $zeroY);
        $r = min(4, $barW / 2, $h);
    ?>
      <g>
        <rect x="<?= round($padL + $step * $i, 1) ?>" y="<?= $padT ?>" width="<?= round($step, 1) ?>" height="<?= $plotH ?>" fill="transparent" data-tip="<?= e($p['tip']) ?>"/>
        <?php if ($h > 0.5): ?>
          <rect x="<?= round($x, 1) ?>" y="<?= round($top, 1) ?>" width="<?= round($barW, 1) ?>" height="<?= round($h, 1) ?>" rx="<?= round($r, 1) ?>"
            class="<?= $v < 0 ? 'fill-bad' : 'chart-bar' ?>" tabindex="0" data-tip="<?= e($p['tip']) ?>" aria-label="<?= e($p['tip']) ?>"/>
        <?php endif; ?>
        <?php if ($i === $minIdx && $n > 1):
            // Rótulo do menor saldo acima da área do gráfico, com linha-guia até a barra (não colide com as vizinhas).
            $cx = $x + $barW / 2;
            $anchor = $cx < $padL + 60 ? 'start' : ($cx > $W - $padR - 60 ? 'end' : 'middle');
            $barTop = $v < 0 ? $zeroY : $top;
        ?>
          <line x1="<?= round($cx, 1) ?>" x2="<?= round($cx, 1) ?>" y1="<?= $padT - 4 ?>" y2="<?= round(max($padT - 4, $barTop - 2), 1) ?>" stroke="rgb(var(--ink-muted))" stroke-width="1" stroke-dasharray="2 2"/>
          <text x="<?= round($cx, 1) ?>" y="<?= $padT - 8 ?>" text-anchor="<?= $anchor ?>" class="fill-ink text-[11px] font-semibold"><?= e('menor: ' . $short($v)) ?></text>
        <?php endif; ?>
        <?php if (($n - 1 - $i) % $labelEvery === 0): ?>
          <text x="<?= round($padL + $step * $i + $step / 2, 1) ?>" y="<?= $height - 8 ?>" text-anchor="middle" class="chart-axis"><?= e($p['label']) ?></text>
        <?php endif; ?>
      </g>
    <?php endforeach; ?>
  </svg>
  <details class="mt-2 text-xs text-ink-muted">
    <summary class="inline-flex items-center gap-1 hover:text-ink"><?= icon('list', 'h-3.5 w-3.5') ?>Ver dados em tabela</summary>
    <table class="table table-compact mt-2">
      <caption class="sr-only"><?= e($caption) ?></caption>
      <thead><tr><th>Período</th><th class="num">Saldo final</th><th>Situação</th></tr></thead>
      <tbody><?php foreach ($data as $p): ?><tr><td><?= e($p['label']) ?></td><td class="num <?= $p['value'] < 0 ? 'money-neg' : '' ?>"><?= e(money($p['value'])) ?></td><td><?= $p['value'] < 0 ? 'Saldo negativo' : 'Positivo' ?></td></tr><?php endforeach; ?></tbody>
    </table>
  </details>
</figure>
