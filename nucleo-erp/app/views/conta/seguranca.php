<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
?>
<div class="mx-auto max-w-2xl">
  <?php $this->insert('components/page-header', ['title' => 'Verificação em duas etapas', 'desc' => 'Proteja sua conta com um código do celular além da senha.', 'crumbs' => [['Minha conta', '/conta'], ['Segurança']]]) ?>
  <?php if ((int) $u['tem_2fa']): ?>
    <div class="card">
      <div class="card-body flex items-start gap-4">
        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-good-soft text-good"><?= icon('shield') ?></div>
        <div>
          <h2 class="font-semibold">A verificação em duas etapas está ativa</h2>
          <p class="mt-1 text-sm text-ink-muted">Ao entrar, pediremos o código de 6 dígitos do seu aplicativo autenticador.</p>
        </div>
      </div>
      <?php if (!$obrigatorio): ?>
        <form method="post" action="<?= e(url('/conta/seguranca/2fa/desativar')) ?>" class="card-footer justify-between" data-once>
          <?= csrf_field() ?>
          <div class="flex-1">
            <label class="sr-only" for="senha">Senha</label>
            <input class="<?= e(field_class('senha')) ?> max-w-xs" type="password" id="senha" name="senha" placeholder="Sua senha para confirmar" autocomplete="current-password" required>
            <?= error_for('senha') ?>
          </div>
          <button class="btn-danger-soft">Desativar</button>
        </form>
      <?php else: ?>
        <div class="card-footer justify-start text-xs text-ink-muted">Obrigatória para administradores nesta empresa.</div>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="card">
      <div class="card-body grid gap-6 sm:grid-cols-[200px_1fr]">
        <div class="flex flex-col items-center">
          <img src="<?= e($qr) ?>" alt="QR Code para configurar o aplicativo autenticador" class="h-48 w-48 rounded-lg border border-line bg-white p-2">
        </div>
        <div>
          <ol class="list-decimal space-y-2 pl-5 text-sm text-ink-soft">
            <li>Instale um aplicativo autenticador (Google Authenticator, Microsoft Authenticator, Authy ou 1Password).</li>
            <li>Escaneie o QR Code ao lado. Se preferir, digite a chave manualmente:</li>
          </ol>
          <div class="mt-3 flex items-center gap-2">
            <code class="rounded-lg bg-canvas px-3 py-2 font-mono text-sm tracking-wider" data-copy-source><?= e(trim(chunk_split((string) $secret, 4, ' '))) ?></code>
            <button type="button" class="btn-secondary btn-sm" data-copy="<?= e((string) $secret) ?>"><?= icon('copy') ?>Copiar</button>
          </div>
          <form method="post" action="<?= e(url('/conta/seguranca/2fa/ativar')) ?>" class="mt-5" data-once>
            <?= csrf_field() ?>
            <label class="label" for="codigo">3. Digite o código exibido no aplicativo</label>
            <div class="flex gap-2">
              <input class="<?= e(field_class('codigo')) ?> max-w-[160px] text-center tracking-[0.3em] tnum" id="codigo" name="codigo" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" required<?= field_aria('codigo') ?>>
              <button class="btn-primary">Ativar</button>
            </div>
            <?= error_for('codigo') ?>
          </form>
        </div>
      </div>
    </div>
  <?php endif; ?>
</div>
