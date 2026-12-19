<?php
/** E-mail de acesso com link de uso único. @var string $nome @var string $email @var string $tipo @var string $link @var string $login @var string $app @var string $por @var int $horas */
?>
<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#0f172a;line-height:1.5;max-width:560px">
  <p>Olá, <?= e($nome) ?>.</p>
  <?php if ($tipo === 'novo'): ?>
    <p><?= e($por) ?> criou o seu acesso ao <strong><?= e($app) ?></strong>. Seu login é <strong><?= e($email) ?></strong>.</p>
  <?php else: ?>
    <p><?= e($por) ?> pediu uma nova senha para o seu acesso ao <strong><?= e($app) ?></strong>. A senha anterior deixou de valer.</p>
  <?php endif; ?>
  <p style="margin:24px 0"><a href="<?= e($link) ?>" style="background:#4338ca;color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:bold">Definir minha senha</a></p>
  <p>O link vale por <?= (int) $horas ?> horas e só pode ser usado uma vez. Depois, entre em <a href="<?= e($login) ?>"><?= e($login) ?></a>.</p>
  <p style="color:#64748b;font-size:12px">Se o botão não funcionar, copie este endereço no navegador: <?= e($link) ?><br>Se você não esperava este e-mail, avise o administrador do sistema. Nunca enviamos senhas por e-mail.</p>
</div>
