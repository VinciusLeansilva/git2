<?php
$this->layout('emails/layout', [
    'subject' => $subject,
    'preheader' => $preheader ?? '',
    'footerNote' => 'Você recebe este e-mail porque se inscreveu na lista da ' . e(store_name()) . '. <a href="' . e($unsubscribeUrl) . '" style="color:#64748b;">Cancelar inscrição</a>.',
]);
?>
<div style="color:#334155;"><?= $bodyHtml ?></div>
<?php if (!empty($ctaUrl) && !empty($ctaLabel)): ?><?= $this->partial('emails/_button', ['href' => $ctaUrl, 'label' => $ctaLabel]) ?><?php endif; ?>
