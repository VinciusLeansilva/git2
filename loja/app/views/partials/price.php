<?php
/**
 * Bloco de preço. Variáveis: $min, $max, $compare (?int), $size ('sm'|'lg')
 */
use Loja\Core\Settings;
use Loja\Domain\Totals;

$size = $size ?? 'sm';
$pixPercent = (float) setting('pix_discount_percent');
$pixPrice = $pixPercent > 0 ? $min - \Loja\Core\Money::percentOf($min, $pixPercent) : null;
$card = Settings::mpConfigured() && Settings::bool('mp_card_enabled');
$maxInst = Totals::maxInstallments($min, Settings::int('installments_max', 12));
$freeInst = min($maxInst, Settings::int('installments_interest_free', 1));
$isRange = $max > $min;
?>
<div class="<?= $size === 'lg' ? 'space-y-1' : 'space-y-0.5' ?>">
  <?php if ($compare && $compare > $min): ?>
    <p class="<?= $size === 'lg' ? 'text-sm' : 'text-xs' ?> text-ink-muted"><span class="line-through"><?= e(money($compare)) ?></span><?php if ($size === 'lg'): ?> <span class="badge badge-sale ml-1">-<?= (int) floor(100 - $min * 100 / $compare) ?>%</span><?php endif; ?></p>
  <?php endif; ?>
  <p class="<?= $size === 'lg' ? 'text-3xl' : 'text-lg' ?> font-extrabold tracking-tight text-ink" data-price><?= $isRange ? '<span class="text-sm font-medium text-ink-muted">a partir de </span>' : '' ?><?= e(money($min)) ?></p>
  <?php if ($pixPrice !== null): ?>
    <p class="<?= $size === 'lg' ? 'text-base' : 'text-xs' ?> font-semibold text-emerald-700" data-pix-price><?= e(money($pixPrice)) ?> no Pix <span class="font-normal text-emerald-600">(<?= e(rtrim(rtrim(number_format($pixPercent, 1, ',', ''), '0'), ',')) ?>% off)</span></p>
  <?php endif; ?>
  <?php if ($card && $maxInst > 1): ?>
    <p class="<?= $size === 'lg' ? 'text-sm' : 'text-xs' ?> text-ink-muted" data-installments>
      <?php if ($freeInst > 1): ?>ou <?= $freeInst ?>x de <?= e(money(Totals::installment($min, $freeInst))) ?> sem juros<?php else: ?>ou em até <?= $maxInst ?>x no cartão<?php endif; ?>
    </p>
  <?php endif; ?>
</div>
