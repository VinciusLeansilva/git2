<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
?>
<div class="mx-auto max-w-lg">
  <?php $this->insert('components/page-header', ['title' => 'Alterar senha', 'crumbs' => $forcada ? [] : [['Minha conta', '/conta'], ['Senha']]]) ?>
  <?php if ($forcada): ?>
    <div class="alert alert-warning mb-5"><?= icon('key') ?><span>Por segurança, defina uma nova senha antes de continuar. Ela substitui a senha provisória recebida.</span></div>
  <?php endif; ?>
  <form method="post" action="<?= e(url('/conta/senha')) ?>" class="card" novalidate data-once>
    <?= csrf_field() ?>
    <div class="card-body space-y-4">
      <div>
        <label class="label" for="senha_atual"><?= $forcada ? 'Senha provisória' : 'Senha atual' ?></label>
        <input class="<?= e(field_class('senha_atual')) ?>" type="password" id="senha_atual" name="senha_atual" autocomplete="current-password" required<?= field_aria('senha_atual') ?>>
        <?= error_for('senha_atual') ?>
      </div>
      <div>
        <label class="label" for="senha_nova">Nova senha</label>
        <input class="<?= e(field_class('senha_nova')) ?>" type="password" id="senha_nova" name="senha_nova" autocomplete="new-password" minlength="10" required data-strength<?= field_aria('senha_nova') ?>>
        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-ink/5"><div class="h-full w-0 rounded-full transition-all" data-strength-bar></div></div>
        <?= error_for('senha_nova') ?>
        <p class="help">Mínimo de 10 caracteres com letras e números. Frases longas são ótimas senhas.</p>
      </div>
      <div>
        <label class="label" for="senha_confirmacao">Confirmar nova senha</label>
        <input class="<?= e(field_class('senha_confirmacao')) ?>" type="password" id="senha_confirmacao" name="senha_confirmacao" autocomplete="new-password" required<?= field_aria('senha_confirmacao') ?>>
        <?= error_for('senha_confirmacao') ?>
      </div>
    </div>
    <div class="card-footer">
      <?php if (!$forcada): ?><a href="<?= e(url('/conta')) ?>" class="btn-ghost">Cancelar</a><?php endif; ?>
      <button class="btn-primary">Salvar nova senha</button>
    </div>
  </form>
  <?php if ($forcada): ?>
    <form method="post" action="<?= e(url('/sair')) ?>" class="mt-4 text-center"><?= csrf_field() ?><button class="text-sm text-ink-muted hover:text-ink">Sair</button></form>
  <?php endif; ?>
</div>
