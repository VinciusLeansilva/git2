<?php
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'O pedido #' . $order['number'] . ' foi cancelado.']);
$first = explode(' ', trim((string) $order['name']))[0];
$expired = $order['payment_status'] === 'expired';
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;">Pedido #<?= (int) $order['number'] ?> cancelado</h1>
<p style="margin:0;color:#334155;">Olá, <?= e($first) ?>. <?= $expired ? 'Não identificamos o pagamento dentro do prazo, então o pedido foi cancelado automaticamente e os itens voltaram ao estoque.' : 'Seu pedido foi cancelado.' ?><?= (!$expired && $order['cancel_reason']) ? ' Motivo: ' . e($order['cancel_reason']) . '.' : '' ?></p>
<?php if ($order['payment_status'] === 'refunded'): ?><p style="margin:12px 0 0;color:#334155;">O valor pago foi estornado para a mesma forma de pagamento.</p><?php endif; ?>
<p style="margin:12px 0 0;color:#334155;">Se ainda quiser os produtos, é rápido fazer um novo pedido:</p>
<?= $this->partial('emails/_items', ['order' => $order, 'items' => $items]) ?>
<?= $this->partial('emails/_button', ['href' => abs_url('/'), 'label' => 'Voltar à loja']) ?>
<p style="margin:0;font-size:13px;color:#64748b;">Se você já pagou, responda este e-mail com o comprovante que resolvemos na hora.</p>
