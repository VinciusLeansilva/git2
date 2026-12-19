<?php
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'Reembolso do pedido #' . $order['number'] . '.']);
$first = explode(' ', trim((string) $order['name']))[0];
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;">Reembolso processado</h1>
<p style="margin:0;color:#334155;">Olá, <?= e($first) ?>. O reembolso do pedido <strong>#<?= (int) $order['number'] ?></strong> (<?= e(money($order['total_cents'])) ?>) foi processado.</p>
<p style="margin:12px 0 0;color:#334155;"><?= in_array($order['payment_method'], ['card_mp'], true) ? 'No cartão, o estorno aparece em até 2 faturas, conforme o banco emissor.' : 'O valor é devolvido para a conta de origem do pagamento; dependendo do banco, pode levar alguns dias úteis.' ?></p>
<?= $this->partial('emails/_button', ['href' => $orderUrl, 'label' => 'Ver detalhes do pedido']) ?>
