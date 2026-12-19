<?php /** @var \Loja\Core\View $this */ $this->layout('layouts/admin-auth'); ?>
<form method="post" action="/admin/login/2fa" class="space-y-4">
  <?= csrf_field() ?>
  <p class="text-sm text-ink-soft">Abra o aplicativo autenticador (Google Authenticator, Microsoft Authenticator, Authy…) e digite o código de 6 dígitos.</p>
  <div>
    <label class="label" for="code">Código</label>
    <input class="input text-center text-2xl tracking-[0.5em]" id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus>
  </div>
  <button class="btn btn-primary w-full">Verificar</button>
  <p class="text-center text-xs"><a class="link" href="/admin/login">Entrar com outra conta</a></p>
</form>
