<?php
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'Conte para a gente o que achou da sua compra.']);
$first = explode(' ', trim((string) $order['name']))[0];
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;">E aí, <?= e($first) ?>, o que achou? ⭐</h1>
<p style="margin:0;color:#334155;">Sua opinião sobre o pedido <strong>#<?= (int) $order['number'] ?></strong> ajuda outros clientes a escolher melhor — e nos ajuda a melhorar. Leva menos de 1 minuto.</p>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:18px 0;font-size:14px;">
<?php foreach ($items as $it): ?>
  <tr>
    <td width="72" style="padding:8px 12px 8px 0;"><?php if ($it['image']): ?><img src="<?= e(abs_url(img_url($it['image'], 400))) ?>" width="56" height="56" alt="" style="display:block;border-radius:8px;"><?php endif; ?></td>
    <td style="padding:8px 0;"><strong><?= e($it['name']) ?></strong></td>
  </tr>
<?php endforeach; ?>
</table>
<?= $this->partial('emails/_button', ['href' => $reviewUrl, 'label' => 'Avaliar minha compra']) ?>
