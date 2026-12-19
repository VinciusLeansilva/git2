<?php
/** Layout base dos e-mails: tabelas + estilos inline (compatível com Gmail/Outlook). */
$brand = preg_match('/^#[0-9a-f]{6}$/i', setting('color_primary')) ? setting('color_primary') : '#12243f';
$accent = preg_match('/^#[0-9a-f]{6}$/i', setting('color_accent')) ? setting('color_accent') : '#059669';
$storeName = store_name();
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title><?= e($subject ?? $storeName) ?></title>
</head>
<body style="margin:0;padding:0;background:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">
<?php if (!empty($preheader)): ?><div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#f1f5f9;"><?= e($preheader) ?>&#8204;&nbsp;&#8204;&nbsp;&#8204;&nbsp;</div><?php endif; ?>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f1f5f9;">
  <tr><td align="center" style="padding:24px 12px;">
    <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;">
      <tr><td style="background:<?= e($brand) ?>;border-radius:16px 16px 0 0;padding:22px 28px;">
        <a href="<?= e(abs_url('/')) ?>" style="color:#ffffff;text-decoration:none;font-size:20px;font-weight:800;letter-spacing:-0.2px;"><?= e($storeName) ?></a>
      </td></tr>
      <tr><td style="background:#ffffff;padding:28px;border-radius:0 0 16px 16px;font-size:15px;line-height:1.6;">
        <?= $this->section('content') ?>
      </td></tr>
      <tr><td style="padding:20px 28px;text-align:center;font-size:12px;line-height:1.6;color:#64748b;">
        <?php if (setting('whatsapp_number')): ?>Dúvidas? Fale com a gente pelo <a href="<?= e(whatsapp_link(setting('whatsapp_message'))) ?>" style="color:<?= e($accent) ?>;">WhatsApp</a><?php if (setting('store_email')): ?> ou responda este e-mail<?php endif; ?>.<br><?php elseif (setting('store_email')): ?>Dúvidas? Responda este e-mail ou escreva para <?= e(setting('store_email')) ?>.<br><?php endif; ?>
        <?= e(setting('company_name') ?: $storeName) ?><?php if (setting('cnpj')): ?> · CNPJ <?= e(setting('cnpj')) ?><?php endif; ?><?php if (setting('address')): ?><br><?= e(setting('address')) ?><?php endif; ?>
        <?php if (!empty($footerNote)): ?><br><br><?= $footerNote ?><?php endif; ?>
      </td></tr>
    </table>
  </td></tr>
</table>
</body>
</html>
