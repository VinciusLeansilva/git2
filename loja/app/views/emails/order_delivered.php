<?php
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'Pedido #' . $order['number'] . ' concluído.']);
$first = explode(' ', trim((string) $order['name']))[0];
$digital = !(int) $order['requires_shipping'];
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;"><?= $digital ? 'Tudo pronto' : 'Pedido entregue' ?>, <?= e($first) ?>! 💙</h1>
<p style="margin:0;color:#334155;">O pedido <strong>#<?= (int) $order['number'] ?></strong> foi concluído. Esperamos que você aproveite muito!</p>
<p style="margin:14px 0 0;color:#334155;">Algum problema? Você tem <?= (int) setting('return_days') ?> dias para solicitar troca ou devolução — é só responder este e-mail ou falar com a gente.</p>
<?= $this->partial('emails/_button', ['href' => $orderUrl, 'label' => 'Ver meu pedido']) ?>
