<?php
use Loja\Domain\Coupons;
$this->layout('emails/layout', [
    'subject' => $subject,
    'preheader' => $step === 1 ? 'Seus produtos continuam no carrinho.' : 'Último lembrete sobre o seu carrinho.',
    'footerNote' => 'Você recebeu este lembrete porque informou seu e-mail no checkout. <a href="' . e($optoutUrl) . '" style="color:#64748b;">Não quero mais lembretes deste carrinho</a>.',
]);
$first = !empty($cart['name']) ? explode(' ', trim((string) $cart['name']))[0] : '';
$total = 0;
foreach ($lines as $l) { $total += (int) $l['line_total_cents']; }
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;"><?= $first !== '' ? 'Oi, ' . e($first) . '! ' : '' ?><?= $step === 1 ? 'Você deixou alguns itens no carrinho' : 'Seu carrinho continua esperando por você' ?></h1>
<p style="margin:0;color:#334155;">Guardamos tudo do jeitinho que você deixou. É só voltar e finalizar quando quiser.</p>
<?php if (!empty($coupon)): ?>
  <div style="margin:20px 0;padding:16px;border-radius:12px;background:#fff7ed;border:1px dashed #fb923c;text-align:center;">
    <p style="margin:0;font-size:14px;color:#9a3412;">Um presente para concluir sua compra: <strong><?= e(Coupons::describe($coupon)) ?></strong></p>
    <p style="margin:6px 0 0;font-size:20px;font-weight:800;letter-spacing:2px;color:#9a3412;"><?= e($coupon['code']) ?></p>
    <?php if (!empty($coupon['ends_at'])): ?><p style="margin:6px 0 0;font-size:12px;color:#9a3412;">Válido até <?= e(dt($coupon['ends_at'], 'd/m/Y')) ?></p><?php endif; ?>
  </div>
<?php endif; ?>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:18px 0;border-top:1px solid #e2e8f0;font-size:14px;">
<?php foreach ($lines as $l): ?>
  <tr>
    <td width="72" style="padding:12px 12px 12px 0;border-bottom:1px solid #e2e8f0;"><?php if ($l['image']): ?><img src="<?= e(abs_url(img_url($l['image'], 400))) ?>" width="60" height="60" alt="" style="display:block;border-radius:8px;object-fit:cover;"><?php endif; ?></td>
    <td style="padding:12px 0;border-bottom:1px solid #e2e8f0;"><strong><?= e($l['name']) ?></strong><?php if ($l['variant_title'] && (int) $l['has_variants']): ?><br><span style="color:#64748b;"><?= e($l['variant_title']) ?></span><?php endif; ?><br><span style="color:#64748b;"><?= (int) $l['quantity'] ?> × <?= e(money($l['unit_price_cents'])) ?></span></td>
    <td align="right" style="padding:12px 0;border-bottom:1px solid #e2e8f0;white-space:nowrap;"><?= e(money($l['line_total_cents'])) ?></td>
  </tr>
<?php endforeach; ?>
  <tr><td></td><td style="padding:10px 0 0;font-weight:800;">Subtotal</td><td align="right" style="padding:10px 0 0;font-weight:800;"><?= e(money($total)) ?></td></tr>
</table>
<?= $this->partial('emails/_button', ['href' => $recoverUrl, 'label' => 'Finalizar minha compra']) ?>
<?php if ((float) setting('pix_discount_percent') > 0): ?><p style="margin:0;font-size:13px;color:#047857;">Pagando com Pix você ainda ganha <?= e(rtrim(rtrim(number_format((float) setting('pix_discount_percent'), 1, ',', ''), '0'), ',')) ?>% de desconto.</p><?php endif; ?>
