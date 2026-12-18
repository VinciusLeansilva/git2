<?php /** @var \Erp\Core\View $this */ $this->layout('layouts/auth', ['title' => 'Instalação']);
// Valores sugeridos pela configuração do servidor (config.php → instalacao), fora do repositório.
$sugestao = (array) \Erp\Core\App::config('instalacao', []); ?>
<span class="badge badge-indigo mb-4">Primeiro acesso</span>
<h1 class="text-2xl font-semibold tracking-tight">Configurar o sistema</h1>
<p class="mt-1.5 text-sm text-ink-muted">Crie a empresa principal e o usuário administrador. O código de instalação foi entregue junto com o acesso ao servidor.</p>

<form method="post" action="<?= e(url('/instalar')) ?>" class="mt-8 space-y-5" novalidate data-once>
  <?= csrf_field() ?>
  <div>
    <label class="label" for="codigo">Código de instalação <span class="req">*</span></label>
    <input class="<?= e(field_class('codigo')) ?> font-mono" id="codigo" name="codigo" autocomplete="off" required<?= field_aria('codigo') ?>>
    <?= error_for('codigo') ?>
  </div>
  <div class="divider"></div>
  <div>
    <label class="label" for="empresa_nome">Nome da empresa <span class="req">*</span></label>
    <input class="<?= e(field_class('empresa_nome')) ?>" id="empresa_nome" name="empresa_nome" value="<?= e(old('empresa_nome', (string) ($sugestao['empresa_nome'] ?? ''))) ?>" maxlength="120" required<?= field_aria('empresa_nome') ?>>
    <?= error_for('empresa_nome') ?>
  </div>
  <div>
    <label class="label" for="empresa_cnpj">CNPJ</label>
    <input class="<?= e(field_class('empresa_cnpj')) ?>" id="empresa_cnpj" name="empresa_cnpj" value="<?= e(old('empresa_cnpj', (string) ($sugestao['empresa_cnpj'] ?? ''))) ?>" data-mask="cnpj" inputmode="numeric"<?= field_aria('empresa_cnpj') ?>>
    <?= error_for('empresa_cnpj') ?>
    <p class="help">Pode ser preenchido depois, em Administração › Empresas.</p>
  </div>
  <div class="divider"></div>
  <div>
    <label class="label" for="nome">Seu nome <span class="req">*</span></label>
    <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e(old('nome', (string) ($sugestao['responsavel'] ?? ''))) ?>" maxlength="120" autocomplete="name" required<?= field_aria('nome') ?>>
    <?= error_for('nome') ?>
  </div>
  <div>
    <label class="label" for="email">Seu e-mail <span class="req">*</span></label>
    <input class="<?= e(field_class('email')) ?>" type="email" id="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required<?= field_aria('email') ?>>
    <?= error_for('email') ?>
  </div>
  <div>
    <label class="label" for="senha">Senha <span class="req">*</span></label>
    <input class="<?= e(field_class('senha')) ?>" type="password" id="senha" name="senha" autocomplete="new-password" minlength="10" required<?= field_aria('senha') ?>>
    <?= error_for('senha') ?>
    <p class="help">Mínimo de 10 caracteres, com letras e números.</p>
  </div>
  <div>
    <label class="flex items-start gap-2.5 text-sm text-ink-soft">
      <input type="checkbox" class="checkbox mt-0.5" name="dados_exemplo" value="1"<?= old('dados_exemplo') ? ' checked' : '' ?>>
      <span>Carregar dados de demonstração <span class="text-ink-muted">(produtos, clientes e vendas fictícios, marcados como DEMO, para explorar o sistema)</span></span>
    </label>
  </div>
  <button class="btn-primary w-full py-2.5" type="submit">Concluir instalação</button>
</form>
