<?php
/** E-mail com o acesso (senha provisória). @var string $nome @var string $email @var string $senha @var string $tipo @var string $link @var string $app @var string $por */
?>
<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#0f172a;line-height:1.5;max-width:560px">
  <p>Olá, <?= e($nome) ?>.</p>
  <?php if ($tipo === 'novo'): ?>
    <p><?= e($por) ?> criou o seu acesso ao <strong><?= e($app) ?></strong>.</p>
  <?php else: ?>
    <p><?= e($por) ?> gerou uma nova senha provisória para o seu acesso ao <strong><?= e($app) ?></strong>. A senha anterior deixou de valer.</p>
  <?php endif; ?>
  <table role="presentation" style="border-collapse:collapse;margin:16px 0">
    <tr><td style="padding:4px 12px 4px 0;color:#64748b">Endereço</td><td><a href="<?= e($link) ?>"><?= e($link) ?></a></td></tr>
    <tr><td style="padding:4px 12px 4px 0;color:#64748b">E-mail</td><td><?= e($email) ?></td></tr>
    <tr><td style="padding:4px 12px 4px 0;color:#64748b">Senha provisória</td><td style="font-family:Consolas,monospace;font-size:16px;letter-spacing:1px"><strong><?= e($senha) ?></strong></td></tr>
  </table>
  <p>No primeiro acesso o sistema vai pedir que você crie a sua própria senha. Não compartilhe esta mensagem.</p>
  <p style="color:#64748b;font-size:12px">Se você não esperava este e-mail, avise o administrador do sistema.</p>
</div>
