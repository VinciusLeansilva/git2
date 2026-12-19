<?php
/**
 * Linha de parcela do pedido de compra.
 * @var int|string $i posição (ou "__i__" no modelo do JS)
 * @var array{vencimento:string,valor:string,forma_pagamento_id:string} $p
 * @var array<int|string,string> $formas
 */
$k = (string) $i;
$err = static fn (string $campo): string => is_int($i) ? error_for("parcelas.$i.$campo") : '';
$cls = static fn (string $campo, string $base): string => is_int($i) ? field_class("parcelas.$i.$campo", $base) : $base;
?>
<tr data-parcela>
  <td class="tnum text-xs text-ink-muted" data-n><?= is_int($i) ? $i + 1 : '' ?></td>
  <td>
    <label class="sr-only" for="pc-venc-<?= e($k) ?>">Vencimento</label>
    <input type="date" class="<?= e($cls('vencimento', 'input input-sm w-40')) ?>" id="pc-venc-<?= e($k) ?>" name="parcelas[<?= e($k) ?>][vencimento]" value="<?= e($p['vencimento']) ?>" data-f="vencimento">
    <?= $err('vencimento') ?>
  </td>
  <td>
    <label class="sr-only" for="pc-valor-<?= e($k) ?>">Valor</label>
    <input class="<?= e($cls('valor', 'input input-sm input-num w-32')) ?>" id="pc-valor-<?= e($k) ?>" name="parcelas[<?= e($k) ?>][valor]" value="<?= e($p['valor']) ?>" data-mask="money" inputmode="decimal" autocomplete="off" placeholder="0,00" data-f="valor">
    <?= $err('valor') ?>
  </td>
  <td>
    <label class="sr-only" for="pc-forma-<?= e($k) ?>">Forma de pagamento</label>
    <select class="<?= e($cls('forma_pagamento_id', 'select input-sm w-48')) ?>" id="pc-forma-<?= e($k) ?>" name="parcelas[<?= e($k) ?>][forma_pagamento_id]" data-f="forma_pagamento_id">
      <?= options($formas, $p['forma_pagamento_id'], 'A definir') ?>
    </select>
    <?= $err('forma_pagamento_id') ?>
  </td>
  <td class="w-px"><button type="button" class="btn-icon btn-sm" data-remover-parcela aria-label="Remover parcela"><?= icon('trash', 'h-4 w-4') ?></button></td>
</tr>
