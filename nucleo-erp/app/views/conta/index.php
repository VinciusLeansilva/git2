<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$acoes = ['LOGIN' => ['Entrada', 'green'], 'LOGIN_FALHOU' => ['Senha incorreta', 'yellow'], 'BLOQUEIO_LOGIN' => ['Bloqueio', 'red'], '2FA_FALHOU' => ['Código 2FA inválido', 'yellow'], 'TROCAR_SENHA' => ['Senha alterada', 'blue'], 'ATIVAR_2FA' => ['2FA ativado', 'green'], 'DESATIVAR_2FA' => ['2FA desativado', 'red']];
?>
<?php $this->insert('components/page-header', ['title' => 'Minha conta', 'desc' => 'Seus dados, senha e histórico de acesso.']) ?>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="space-y-6 lg:col-span-2">
    <form method="post" action="<?= e(url('/conta')) ?>" class="card" data-once>
      <?= csrf_field() ?>
      <div class="card-header"><h2 class="card-title">Dados pessoais</h2></div>
      <div class="card-body grid gap-4 sm:grid-cols-2">
        <div class="sm:col-span-2">
          <label class="label" for="nome">Nome</label>
          <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e(old('nome', $u['nome'])) ?>" maxlength="120" required<?= field_aria('nome') ?>>
          <?= error_for('nome') ?>
        </div>
        <div>
          <label class="label" for="email">E-mail</label>
          <input class="input" id="email" value="<?= e($u['email']) ?>" readonly>
          <p class="help">Para alterar o e-mail, fale com um administrador.</p>
        </div>
        <div>
          <label class="label" for="telefone">Telefone</label>
          <input class="<?= e(field_class('telefone')) ?>" id="telefone" name="telefone" value="<?= e(old('telefone', phone_fmt($row['telefone'] ?? ''))) ?>" data-mask="phone" inputmode="tel"<?= field_aria('telefone') ?>>
          <?= error_for('telefone') ?>
        </div>
      </div>
      <div class="card-footer"><button class="btn-primary">Salvar</button></div>
    </form>

    <div class="card">
      <div class="card-header"><h2 class="card-title">Atividade recente da conta</h2></div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Evento</th><th>Quando</th><th>IP</th><th>Navegador</th></tr></thead>
          <tbody>
          <?php foreach ($acessos as $a): ?>
            <tr>
              <td><?= badge((string) $a['acao'], $acoes) ?></td>
              <td class="whitespace-nowrap"><?= e(dt((string) $a['criado_em'], 'd/m/Y H:i:s')) ?></td>
              <td class="font-mono text-xs"><?= e((string) $a['ip']) ?></td>
              <td class="max-w-[280px] truncate text-xs text-ink-muted" title="<?= e((string) $a['user_agent']) ?>"><?= e((string) $a['user_agent']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$acessos): ?><tr><td colspan="4" class="py-8 text-center text-ink-muted">Sem eventos registrados.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <div class="space-y-6">
    <div class="card card-body">
      <div class="flex items-center gap-3">
        <span class="avatar h-12 w-12 text-base"><?= e(mb_strtoupper(mb_substr((string) $u['nome'], 0, 1))) ?></span>
        <div class="min-w-0">
          <div class="truncate font-semibold"><?= e($u['nome']) ?></div>
          <div class="text-sm text-ink-muted"><?= e($u['perfil_nome']) ?></div>
        </div>
      </div>
      <dl class="mt-5 space-y-2 text-sm">
        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Último acesso</dt><dd><?= e(dt($u['ultimo_login_em'] ?? null)) ?></dd></div>
        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Senha alterada em</dt><dd><?= e(dt($row['senha_alterada_em'] ?? null) ?: '—') ?></dd></div>
        <div class="flex justify-between gap-4"><dt class="text-ink-muted">Duas etapas (2FA)</dt><dd><?= (int) $u['tem_2fa'] ? '<span class="badge badge-green">Ativa</span>' : '<span class="badge badge-yellow">Desativada</span>' ?></dd></div>
      </dl>
      <div class="mt-5 flex flex-col gap-2">
        <a href="<?= e(url('/conta/senha')) ?>" class="btn-secondary"><?= icon('key') ?>Alterar senha</a>
        <a href="<?= e(url('/conta/seguranca')) ?>" class="btn-secondary"><?= icon('shield') ?>Verificação em duas etapas</a>
      </div>
    </div>
  </div>
</div>
