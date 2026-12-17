<?php /** @var \Loja\Core\View $this */ $this->layout('layouts/admin-auth'); ?>
<?php if (!$configured): ?>
  <p class="text-sm text-ink-soft">Para criar a primeira conta, defina <code class="rounded bg-slate-100 px-1">setup_code_hash</code> no arquivo de configuração do servidor (SHA-256 do código de configuração).</p>
<?php else: ?>
<form method="post" action="/admin/setup" class="space-y-4" novalidate>
  <?= csrf_field() ?>
  <p class="rounded-xl bg-slate-50 p-3 text-sm text-ink-soft">Esta é a primeira vez que o painel é aberto. Crie a conta do proprietário usando o <strong>código de configuração</strong> que você recebeu na instalação.</p>
  <div>
    <label class="label" for="setup_code">Código de configuração</label>
    <input class="input font-mono" id="setup_code" name="setup_code" autocomplete="off" required>
    <?= error_for('setup_code') ?>
  </div>
  <div>
    <label class="label" for="name">Seu nome</label>
    <input class="input" id="name" name="name" value="<?= e(old('name')) ?>" autocomplete="name" required>
    <?= error_for('name') ?>
  </div>
  <div>
    <label class="label" for="email">E-mail de acesso</label>
    <input class="input" type="email" id="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required>
    <?= error_for('email') ?>
  </div>
  <div class="grid gap-4 sm:grid-cols-2">
    <div>
      <label class="label" for="password">Senha</label>
      <input class="input" type="password" id="password" name="password" autocomplete="new-password" minlength="10" required>
      <?= error_for('password') ?>
    </div>
    <div>
      <label class="label" for="password_confirm">Repita a senha</label>
      <input class="input" type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" required>
      <?= error_for('password_confirm') ?>
    </div>
  </div>
  <p class="help">Mínimo de 10 caracteres, com letras e números.</p>
  <button class="btn btn-primary w-full">Criar conta e entrar</button>
</form>
<?php endif; ?>
