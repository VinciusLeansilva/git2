<?php
use Loja\Domain\Orders;
$this->layout('emails/layout', ['subject' => $subject, 'preheader' => 'Pedido #' . $order['number'] . ' recebido. Veja como concluir o pagamento.']);
$first = explode(' ', trim((string) $order['name']))[0];
$isPix = in_array($order['payment_method'], ['pix', 'pix_mp'], true);
$deadline = $order['pix_expires_at'] ? dt($order['pix_expires_at'], 'd/m/Y \à\s H:i') : null;
?>
<h1 style="margin:0 0 8px;font-size:22px;line-height:1.3;">Olá, <?= e($first) ?>! Recebemos seu pedido 🎉</h1>
<p style="margin:0;color:#334155;">Pedido <strong>#<?= (int) $order['number'] ?></strong> · Forma de pagamento: <strong><?= e(Orders::METHODS[$order['payment_method']] ?? $order['payment_method']) ?></strong></p>

<?php if ($isPix && $order['pix_payload']): ?>
  <div style="margin:22px 0;padding:18px;border-radius:12px;background:#ecfdf5;border:1px solid #a7f3d0;">
    <p style="margin:0 0 8px;font-weight:700;color:#065f46;">Pague <?= e(money($order['total_cents'])) ?> com Pix<?= $deadline ? ' até ' . e($deadline) : '' ?></p>
    <p style="margin:0 0 10px;font-size:14px;color:#065f46;">Abra o app do seu banco, escolha <em>Pix Copia e Cola</em> e cole o código abaixo:</p>
    <p style="margin:0;padding:12px;border-radius:8px;background:#ffffff;border:1px dashed #6ee7b7;font-family:Consolas,Menlo,monospace;font-size:12px;line-height:1.5;word-break:break-all;color:#0f172a;"><?= e($order['pix_payload']) ?></p>
  </div>
  <?= $this->partial('emails/_button', ['href' => $orderUrl, 'label' => 'Ver QR Code e acompanhar']) ?>
  <p style="margin:0;font-size:13px;color:#64748b;"><?= $order['payment_method'] === 'pix_mp' ? 'A confirmação é automática: assim que o Pix cair, você recebe um e-mail.' : 'Depois de pagar, toque em “Já paguei” na página do pedido para agilizar a conferência.' ?> Se o prazo vencer, o pedido é cancelado automaticamente e os itens voltam ao estoque.</p>
<?php elseif (in_array($order['payment_method'], ['card_mp', 'boleto_mp'], true)): ?>
  <p style="margin:18px 0 0;color:#334155;"><?= $order['payment_method'] === 'boleto_mp' ? 'Se ainda não gerou o boleto, use o botão abaixo. A compensação leva até 3 dias úteis.' : 'Se o pagamento ainda não foi concluído, use o botão abaixo para finalizar com segurança no Mercado Pago.' ?></p>
  <?= $this->partial('emails/_button', ['href' => $order['payment_url'] ?: $orderUrl, 'label' => $order['payment_method'] === 'boleto_mp' ? 'Abrir boleto / pagar' : 'Concluir pagamento']) ?>
<?php elseif ($order['payment_method'] === 'whatsapp'): ?>
  <p style="margin:18px 0 0;color:#334155;">Vamos combinar o pagamento pelo WhatsApp. Se ainda não falou com a gente, toque no botão abaixo — a mensagem já vai pronta com o seu pedido.</p>
  <?= $this->partial('emails/_button', ['href' => \Loja\Domain\Payments::whatsappUrl($order) ?: $orderUrl, 'label' => 'Combinar pelo WhatsApp', 'color' => '#16a34a']) ?>
<?php endif; ?>

<?= $this->partial('emails/_items', ['order' => $order, 'items' => $items]) ?>
<?= $this->partial('emails/_address', ['order' => $order]) ?>
<p style="margin:22px 0 0;font-size:14px;"><a href="<?= e($orderUrl) ?>" style="color:#0f172a;font-weight:700;">Acompanhar meu pedido →</a></p>
