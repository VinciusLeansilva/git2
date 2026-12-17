<?php $bg = $color ?? (preg_match('/^#[0-9a-f]{6}$/i', setting('color_accent')) ? setting('color_accent') : '#059669'); ?>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:22px 0;"><tr><td style="border-radius:10px;background:<?= e($bg) ?>;">
<a href="<?= e($href) ?>" style="display:inline-block;padding:14px 26px;color:#ffffff;font-weight:700;font-size:15px;text-decoration:none;border-radius:10px;"><?= e($label) ?></a>
</td></tr></table>
