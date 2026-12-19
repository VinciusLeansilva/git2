<?php
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'Seu pedido #' . $order['number'] . ' está a caminho.']);
$first = explode(' ', trim((string) $order['name']))[0];
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;">Seu pedido está a caminho, <?= e($first) ?>! 🚚</h1>
<p style="margin:0;color:#334155;">O pedido <strong>#<?= (int) $order['number'] ?></strong> foi enviado<?= $order['carrier'] ? ' por ' . e($order['carrier']) : '' ?>.</p>
<?php if ($order['tracking_code']): ?>
  <div style="margin:20px 0;padding:16px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0;">
    <p style="margin:0;font-size:13px;color:#64748b;">Código de rastreio</p>
    <p style="margin:4px 0 0;font-size:18px;font-weight:800;letter-spacing:1px;font-family:Consolas,Menlo,monospace;"><?= e($order['tracking_code']) ?></p>
  </div>
  <?php if ($order['tracking_url']): ?><?= $this->partial('emails/_button', ['href' => $order['tracking_url'], 'label' => 'Rastrear entrega']) ?><?php endif; ?>
<?php endif; ?>
<?php if ($order['shipping_days_max']): ?><p style="margin:0;color:#334155;">Prazo estimado: <?= (int) $order['shipping_days_min'] ?> a <?= (int) $order['shipping_days_max'] ?> dias úteis.</p><?php endif; ?>
<?= $this->partial('emails/_address', ['order' => $order]) ?>
<p style="margin:22px 0 0;font-size:14px;"><a href="<?= e($orderUrl) ?>" style="color:#0f172a;font-weight:700;">Acompanhar meu pedido →</a></p>
