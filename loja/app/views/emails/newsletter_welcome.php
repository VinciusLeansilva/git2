<?php
$this->layout('emails/layout', [
    'subject' => $subject,
    'preheader' => $coupon ? 'Seu cupom de boas-vindas chegou.' : 'Inscrição confirmada.',
    'footerNote' => 'Você se inscreveu na lista de novidades da ' . e(store_name()) . '. <a href="' . e($unsubscribeUrl) . '" style="color:#64748b;">Cancelar inscrição</a>.',
]);
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;">Boas-vindas! 💌</h1>
<p style="margin:0;color:#334155;">Obrigado por se inscrever. Você vai receber novidades, lançamentos e ofertas — sem exagero, prometemos.</p>
<?php if ($coupon): ?>
  <div style="margin:20px 0;padding:16px;border-radius:12px;background:#ecfdf5;border:1px dashed #34d399;text-align:center;">
    <p style="margin:0;font-size:14px;color:#065f46;">Seu cupom de boas-vindas<?= $couponText ? ': <strong>' . e($couponText) . '</strong>' : '' ?></p>
    <p style="margin:6px 0 0;font-size:22px;font-weight:800;letter-spacing:2px;color:#065f46;"><?= e($coupon) ?></p>
  </div>
<?php endif; ?>
<?= $this->partial('emails/_button', ['href' => abs_url('/'), 'label' => 'Conhecer a loja']) ?>
