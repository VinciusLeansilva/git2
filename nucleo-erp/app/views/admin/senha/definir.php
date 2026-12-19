<?php /** @var \Erp\Core\View $this */ $this->layout('layouts/auth', ['title' => 'Definir senha']); ?>
<?php if (!$u): ?>
  <h1 class="text-2xl font-semibold tracking-tight">Link inválido ou vencido</h1>
  <p class="mt-3 text-sm text-ink-muted">Este link já foi usado, passou de <?= (int) $horas ?> horas ou foi substituído por um mais novo. Peça ao administrador do sistema um novo acesso.</p>
  <a class="btn-primary mt-8 w-full py-2.5" href="<?= e(url('/login')) ?>">Ir para o login <?= icon('arrow-right') ?></a>
<?php else: ?>
  <h1 class="text-2xl font-semibold tracking-tight">Defina sua senha</h1>
  <p class="mt-1.5 text-sm text-ink-muted">Olá, <?= e($u['nome']) ?>. Seu login é <strong><?= e($u['email']) ?></strong>. Link válido até <?= e(dt($u['expira_em'])) ?>.</p>
  <form method="post" action="<?= e(url('/definir-senha/' . $token)) ?>" class="mt-8 space-y-5" novalidate data-once>
    <?= csrf_field() ?>
    <input type="text" name="username" value="<?= e($u['email']) ?>" autocomplete="username" class="sr-only" tabindex="-1" aria-hidden="true" readonly>
    <div>
      <label class="label" for="senha_nova">Nova senha</label>
      <div class="relative">
        <input class="<?= e(field_class('senha_nova')) ?> pr-10" type="password" id="senha_nova" name="senha_nova" autocomplete="new-password" required autofocus data-strength<?= field_aria('senha_nova') ?>>
        <button type="button" class="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-ink-faint hover:text-ink" data-toggle-password="senha_nova" aria-label="Mostrar senha"><?= icon('eye', 'h-4 w-4') ?></button>
      </div>
      <p class="help">Mínimo de 10 caracteres, com letras e números, sem o seu nome ou e-mail.</p>
      <?= error_for('senha_nova') ?>
    </div>
    <div>
      <label class="label" for="senha_confirmacao">Repita a senha</label>
      <input class="<?= e(field_class('senha_confirmacao')) ?>" type="password" id="senha_confirmacao" name="senha_confirmacao" autocomplete="new-password" required<?= field_aria('senha_confirmacao') ?>>
      <?= error_for('senha_confirmacao') ?>
    </div>
    <button class="btn-primary w-full py-2.5" type="submit">Salvar senha e entrar <?= icon('arrow-right') ?></button>
  </form>
<?php endif; ?>
