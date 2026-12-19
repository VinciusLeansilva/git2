<?php /** @var \Loja\Core\View $this */ $this->layout('layouts/admin-auth'); ?>
<form method="post" action="/admin/login" class="space-y-4" novalidate>
  <?= csrf_field() ?>
  <div>
    <label class="label" for="email">E-mail</label>
    <input class="input" type="email" id="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required autofocus>
  </div>
  <div>
    <label class="label" for="password">Senha</label>
    <input class="input" type="password" id="password" name="password" autocomplete="current-password" required>
  </div>
  <button class="btn btn-primary w-full">Entrar</button>
  <p class="text-center text-xs text-ink-muted">Esqueceu a senha? Peça ao proprietário da loja para redefinir em Usuários.</p>
</form>
