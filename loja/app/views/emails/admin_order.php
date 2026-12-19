<?php
use Loja\Domain\Orders;
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => $headline]);
?>
<h1 style="margin:0 0 6px;font-size:20px;"><?= e($headline) ?></h1>
<p style="margin:0;color:#334155;">Pedido <strong>#<?= (int) $order['number'] ?></strong> · <?= e(money($order['total_cents'])) ?> · <?= e(Orders::METHODS[$order['payment_method']] ?? $order['payment_method']) ?></p>
<p style="margin:14px 0 0;font-size:14px;color:#334155;"><strong>Cliente:</strong> <?= e($order['name']) ?> · <?= e($order['email']) ?><?= $order['phone'] ? ' · ' . e(\Loja\Core\Str::formatPhone((string) $order['phone'])) : '' ?></p>
<?php if ($order['customer_note']): ?><p style="margin:8px 0 0;font-size:14px;color:#334155;"><strong>Observação:</strong> <?= e($order['customer_note']) ?></p><?php endif; ?>
<?= $this->partial('emails/_items', ['order' => $order, 'items' => $items]) ?>
<?= $this->partial('emails/_address', ['order' => $order]) ?>
<?= $this->partial('emails/_button', ['href' => abs_url('/admin/pedidos/' . (int) $order['id']), 'label' => 'Abrir no painel', 'color' => '#0f172a']) ?>
