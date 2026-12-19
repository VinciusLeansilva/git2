<?php /** @var \Erp\Core\View $this */ $this->layout('layouts/auth', ['title' => 'Entrar']); ?>
<h1 class="text-2xl font-semibold tracking-tight">Entrar</h1>
<p class="mt-1.5 text-sm text-ink-muted">Use seu e-mail corporativo e senha.</p>

<form method="post" action="<?= e(url('/login')) ?>" class="mt-8 space-y-5" novalidate data-once>
  <?= csrf_field() ?>
  <div>
    <label class="label" for="email">E-mail</label>
    <input class="<?= e(field_class('email')) ?>" type="email" id="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required autofocus<?= field_aria('email') ?>>
    <?= error_for('email') ?>
  </div>
  <div>
    <div class="flex items-center justify-between">
      <label class="label" for="senha">Senha</label>
    </div>
    <div class="relative">
      <input class="<?= e(field_class('senha')) ?> pr-10" type="password" id="senha" name="senha" autocomplete="current-password" required<?= field_aria('senha') ?>>
      <button type="button" class="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-ink-faint hover:text-ink" data-toggle-password="senha" aria-label="Mostrar senha"><?= icon('eye', 'h-4 w-4') ?></button>
    </div>
    <?= error_for('senha') ?>
  </div>
  <button class="btn-primary w-full py-2.5" type="submit">Entrar <?= icon('arrow-right') ?></button>
</form>
<p class="mt-8 text-center text-xs text-ink-muted">Esqueceu a senha? Peça ao administrador do sistema para gerar uma senha provisória.</p>
