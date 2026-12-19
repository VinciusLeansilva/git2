<?php /** @var \Erp\Core\View $this */ $this->layout('layouts/auth', ['title' => 'Verificação em duas etapas']); ?>
<div class="mb-6 flex h-12 w-12 items-center justify-center rounded-xl bg-brand-50 text-brand-600"><?= icon('shield', 'h-6 w-6') ?></div>
<h1 class="text-2xl font-semibold tracking-tight">Verificação em duas etapas</h1>
<p class="mt-1.5 text-sm text-ink-muted">Olá, <?= e($nome) ?>. Digite o código de 6 dígitos do seu aplicativo autenticador.</p>
<form method="post" action="<?= e(url('/login/2fa')) ?>" class="mt-8 space-y-5" data-once>
  <?= csrf_field() ?>
  <div>
    <label class="label" for="codigo">Código</label>
    <input class="<?= e(field_class('codigo')) ?> text-center text-xl tracking-[0.5em] tnum" id="codigo" name="codigo" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus<?= field_aria('codigo') ?>>
    <?= error_for('codigo') ?>
  </div>
  <button class="btn-primary w-full py-2.5" type="submit">Verificar e entrar</button>
</form>
<form method="post" action="<?= e(url('/sair')) ?>" class="mt-6 text-center"><?= csrf_field() ?><button class="text-sm font-medium text-ink-muted hover:text-ink">Voltar ao login</button></form>
