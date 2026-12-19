<?php /** Tabela de itens + totais do pedido. Espera $order e $items. */ ?>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:18px 0;border-top:1px solid #e2e8f0;font-size:14px;">
<?php foreach ($items as $it): ?>
  <tr>
    <td style="padding:12px 0;border-bottom:1px solid #e2e8f0;">
      <strong><?= e($it['name']) ?></strong><?php if (!empty($it['variant_title'])): ?><br><span style="color:#64748b;"><?= e($it['variant_title']) ?></span><?php endif; ?>
      <br><span style="color:#64748b;"><?= (int) $it['quantity'] ?> × <?= e(money($it['unit_price_cents'])) ?><?= ($it['type'] ?? '') === 'digital' ? ' · produto digital' : '' ?></span>
    </td>
    <td align="right" style="padding:12px 0;border-bottom:1px solid #e2e8f0;white-space:nowrap;vertical-align:top;"><?= e(money($it['total_cents'])) ?></td>
  </tr>
<?php endforeach; ?>
  <tr><td style="padding:10px 0 2px;color:#475569;">Subtotal</td><td align="right" style="padding:10px 0 2px;"><?= e(money($order['subtotal_cents'])) ?></td></tr>
  <?php if ((int) $order['discount_cents'] > 0): ?><tr><td style="padding:2px 0;color:#475569;">Desconto<?= $order['coupon_code'] ? ' (' . e($order['coupon_code']) . ')' : '' ?></td><td align="right" style="padding:2px 0;color:#047857;">− <?= e(money($order['discount_cents'])) ?></td></tr><?php endif; ?>
  <?php if ((int) $order['pix_discount_cents'] > 0): ?><tr><td style="padding:2px 0;color:#475569;">Desconto Pix</td><td align="right" style="padding:2px 0;color:#047857;">− <?= e(money($order['pix_discount_cents'])) ?></td></tr><?php endif; ?>
  <?php if ((int) $order['requires_shipping']): ?><tr><td style="padding:2px 0;color:#475569;">Frete<?= $order['shipping_method'] ? ' · ' . e($order['shipping_method']) : '' ?></td><td align="right" style="padding:2px 0;"><?= (int) $order['shipping_cents'] > 0 ? e(money($order['shipping_cents'])) : 'Grátis' ?></td></tr><?php endif; ?>
  <tr><td style="padding:10px 0 0;font-size:16px;font-weight:800;">Total</td><td align="right" style="padding:10px 0 0;font-size:16px;font-weight:800;"><?= e(money($order['total_cents'])) ?></td></tr>
</table>
