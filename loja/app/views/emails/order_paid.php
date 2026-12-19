<?php
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'Pagamento do pedido #' . $order['number'] . ' aprovado.']);
$first = explode(' ', trim((string) $order['name']))[0];
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;">Pagamento aprovado, <?= e($first) ?>! ✅</h1>
<p style="margin:0;color:#334155;">Recebemos o pagamento do pedido <strong>#<?= (int) $order['number'] ?></strong>. Obrigado pela confiança!</p>
<?php if (!empty($downloads)): ?>
  <div style="margin:22px 0;padding:18px;border-radius:12px;background:#eff6ff;border:1px solid #bfdbfe;">
    <p style="margin:0 0 10px;font-weight:700;color:#1e3a8a;">Seus arquivos já estão liberados:</p>
    <?php foreach ($downloads as $d): ?>
      <p style="margin:0 0 8px;"><a href="<?= e(abs_url('/download/' . $d['token'])) ?>" style="color:#1d4ed8;font-weight:700;">⬇ <?= e($d['original_name']) ?></a></p>
    <?php endforeach; ?>
    <p style="margin:8px 0 0;font-size:12px;color:#475569;">Cada link pode ser usado até <?= (int) ($downloads[0]['max_downloads'] ?? setting('digital_download_limit')) ?> vezes<?= !empty($downloads[0]['expires_at']) ? ', até ' . e(dt($downloads[0]['expires_at'], 'd/m/Y')) : '' ?>. Você também encontra tudo na página do pedido.</p>
  </div>
<?php endif; ?>
<?php if ((int) $order['requires_shipping']): ?>
  <p style="margin:16px 0 0;color:#334155;">Agora vamos separar e embalar seus produtos com cuidado. Você receberá outro e-mail com o código de rastreio assim que o pedido for enviado.<?php if ($order['shipping_days_max']): ?> Prazo de entrega: <?= (int) $order['shipping_days_min'] ?> a <?= (int) $order['shipping_days_max'] ?> dias úteis após o envio.<?php endif; ?></p>
<?php endif; ?>
<?= $this->partial('emails/_items', ['order' => $order, 'items' => $items]) ?>
<?= $this->partial('emails/_address', ['order' => $order]) ?>
<?= $this->partial('emails/_button', ['href' => $orderUrl, 'label' => 'Ver meu pedido']) ?>
