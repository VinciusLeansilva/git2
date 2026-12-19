<?php
/** @var \Erp\Core\View $this */
use Erp\Platform\Perms;

$this->layout('layouts/app', ['title' => $title]);
$id = (int) $u['id'];
$bloq = $u['bloqueado_ate'] !== null && strtotime((string) $u['bloqueado_ate']) > time();
$ativo = (bool) (int) $u['ativo'];
$acoes = '';
if ($podeAlterar) {
    $acoes .= '<a class="btn-secondary" href="' . e(url('/admin/usuarios/' . $id . '/editar')) . '">' . icon('edit', 'h-4 w-4') . 'Editar</a>';
}
$rotAcesso = [
    'LOGIN' => ['Entrou', 'badge-green'], 'LOGOUT' => ['Saiu', 'badge-gray'], 'LOGIN_FALHOU' => ['Senha errada', 'badge-yellow'],
    'BLOQUEIO_LOGIN' => ['Bloqueado por tentativas', 'badge-red'], '2FA_FALHOU' => ['Código 2 etapas errado', 'badge-yellow'],
    'TROCAR_SENHA' => ['Trocou a senha', 'badge-blue'], 'ATIVAR_2FA' => ['Ativou 2 etapas', 'badge-green'], 'DESATIVAR_2FA' => ['Desativou 2 etapas', 'badge-orange'],
    'RESETAR_2FA' => ['2 etapas removida pelo admin', 'badge-orange'], 'REDEFINIR_SENHA' => ['Senha redefinida pelo admin', 'badge-blue'], 'DESBLOQUEAR' => ['Desbloqueado', 'badge-blue'],
];
$rotulos = [
    'nome' => 'Nome', 'email' => 'E-mail', 'perfil' => 'Perfil', 'todas_empresas' => 'Todas as empresas', 'centro_custo_id' => 'Centro de custo',
    'desconto_max_percentual' => 'Desconto máximo (%)', 'comissao_percentual' => 'Comissão (%)', 'telefone' => 'Celular', 'ativo' => 'Ativo',
    'motivo_inativacao' => 'Motivo da inativação', 'empresas' => 'Empresas', 'bloqueado_ate' => 'Bloqueado até', 'falhas_login' => 'Tentativas erradas',
    'deve_trocar_senha' => 'Troca de senha obrigatória', 'verificacao_2_etapas' => 'Verificação em 2 etapas', 'senha_provisoria' => 'Senha provisória', 'troca_obrigatoria' => 'Troca obrigatória',
];
$porGrupo = [];
foreach (Perms::CATALOGO as $grupo => $lista) {
    $tem = array_values(array_filter(array_keys($lista), static fn (string $p): bool => in_array('*', $perms, true) || in_array($p, $perms, true)));
    if ($tem) {
        $porGrupo[$grupo] = $tem;
    }
}
?>
<?php $this->insert('components/page-header', [
    'title' => $u['nome'],
    'desc' => $u['email'] . ' · ' . $u['perfil_nome'],
    'crumbs' => [['Usuários', '/admin/usuarios'], [(string) $u['nome']]],
    'actions' => $acoes,
]) ?>

<?php if ($senhaProvisoria): ?>
  <div class="card mb-6 border-brand-300" role="status">
    <div class="card-body flex flex-wrap items-center gap-4">
      <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700"><?= icon('key') ?></div>
      <div class="min-w-0 flex-1">
        <p class="font-semibold"><?= $senhaProvisoria['novo'] ? 'Acesso criado' : 'Nova senha provisória' ?> — anote ou copie agora</p>
        <p class="text-sm text-ink-muted">Um link para a pessoa definir a própria senha (válido por 48 h, uso único) foi enviado para <?= e($u['email']) ?> — a senha não vai no e-mail. Se preferir entregar pessoalmente, use a senha provisória ao lado: ela não aparece de novo depois que você sair desta tela e exige troca no primeiro acesso.</p>
      </div>
      <div class="flex items-center gap-2">
        <code class="rounded-lg bg-canvas px-3 py-2 font-mono text-base tracking-wider" data-senha-provisoria><?= e($senhaProvisoria['senha']) ?></code>
        <button type="button" class="btn-secondary btn-sm" data-copy="<?= e($senhaProvisoria['senha']) ?>"><?= icon('copy', 'h-4 w-4') ?>Copiar</button>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php if (!$ativo): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('ban', 'h-5 w-5 shrink-0') ?>
    <div>
      <p class="font-medium">Usuário inativo desde <?= e(dt($u['inativado_em'])) ?><?= $u['inativado_por_nome'] ? ' por ' . e($u['inativado_por_nome']) : '' ?>. Não consegue entrar.</p>
      <?php if ($u['motivo_inativacao']): ?><p class="text-sm">Motivo: <?= e($u['motivo_inativacao']) ?></p><?php endif; ?>
    </div>
  </div>
<?php elseif ($bloq): ?>
  <div class="alert alert-error mb-6" role="status">
    <?= icon('lock', 'h-5 w-5 shrink-0') ?>
    <p class="font-medium">Bloqueado até <?= e(dt($u['bloqueado_ate'])) ?> por excesso de senhas erradas. Confirme com a pessoa antes de desbloquear.</p>
  </div>
<?php elseif (!(int) $u['todas_empresas'] && !$empresas): ?>
  <div class="alert alert-warning mb-6" role="status">
    <?= icon('alert', 'h-5 w-5 shrink-0') ?>
    <p class="font-medium">Sem empresa vinculada: a pessoa entra mas não consegue abrir nenhuma tela. <?php if ($podeAlterar): ?><a class="link" href="<?= e(url('/admin/usuarios/' . $id . '/editar')) ?>">Vincular empresa</a><?php endif; ?></p>
  </div>
<?php endif; ?>

<div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
  <div class="stat">
    <div class="stat-label">Perfil</div>
    <div class="stat-value text-lg"><?= e($u['perfil_nome']) ?></div>
    <div class="stat-foot"><a class="link" href="<?= e(url('/admin/perfis/' . $u['perfil'])) ?>">Ver permissões</a></div>
  </div>
  <div class="stat">
    <div class="stat-label">Empresas</div>
    <div class="stat-value text-lg"><?= (int) $u['todas_empresas'] ? 'Todas' : e((string) count($empresas)) ?></div>
    <div class="stat-foot truncate"><?= e(implode(', ', array_column($empresas, 'nome'))) ?: '&nbsp;' ?></div>
  </div>
  <div class="stat">
    <div class="stat-label">Último acesso</div>
    <div class="stat-value text-lg"><?= $u['ultimo_login_em'] ? e(dt($u['ultimo_login_em'])) : 'Nunca entrou' ?></div>
    <div class="stat-foot"><?= $u['ultimo_login_ip'] ? 'IP ' . e((string) $u['ultimo_login_ip']) : ((int) $u['deve_trocar_senha'] ? 'Aguardando o primeiro acesso' : '&nbsp;') ?></div>
  </div>
  <div class="stat">
    <div class="stat-label">Verificação em 2 etapas</div>
    <div class="stat-value text-lg <?= (int) $u['tem_2fa'] ? 'text-good' : 'text-ink-muted' ?>"><?= (int) $u['tem_2fa'] ? 'Ativa' : 'Desligada' ?></div>
    <div class="stat-foot"><?= (int) $u['deve_trocar_senha'] ? '<span class="text-warn">Senha provisória pendente de troca</span>' : ($u['senha_alterada_em'] ? 'Senha trocada em ' . e(d($u['senha_alterada_em'])) : '&nbsp;') ?></div>
  </div>
</div>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="min-w-0 xl:col-span-2">
    <div class="card">
      <div class="tabs px-4" role="tablist" data-tabs>
        <button type="button" class="tab" role="tab" data-tab="acessos">Acessos <span class="count"><?= count($acessos) ?></span></button>
        <button type="button" class="tab" role="tab" data-tab="acoes">O que fez no sistema</button>
        <button type="button" class="tab" role="tab" data-tab="permissoes">Permissões</button>
        <button type="button" class="tab" role="tab" data-tab="historico">Histórico do cadastro</button>
      </div>

      <div data-tab-panel="acessos" role="tabpanel">
        <?php if (!$acessos): ?>
          <?php $this->insert('components/empty', ['icon' => 'clock', 'title' => 'Nenhum acesso ainda', 'text' => 'Entradas, senhas erradas e bloqueios aparecem aqui com data, hora e IP.']) ?>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Quando</th><th>Evento</th><th>IP</th><th>Navegador / observação</th></tr></thead>
              <tbody>
              <?php foreach ($acessos as $a): ?>
                <?php [$rot, $cor] = $rotAcesso[$a['acao']] ?? [$a['acao'], 'badge-gray']; ?>
                <tr>
                  <td class="whitespace-nowrap tnum"><?= e(dt($a['criado_em'], 'd/m/Y H:i:s')) ?></td>
                  <td class="whitespace-nowrap"><span class="badge <?= e($cor) ?>"><?= e($rot) ?></span></td>
                  <td class="whitespace-nowrap font-mono text-xs"><?= e((string) ($a['ip'] ?? '—')) ?></td>
                  <td class="max-w-[320px] truncate text-xs text-ink-muted" title="<?= e((string) $a['user_agent']) ?>">
                    <?= $a['motivo'] ? e('Por ' . $a['usuario_nome'] . ': ' . $a['motivo']) : e(\Erp\Core\Str::limit((string) $a['user_agent'], 80)) ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

      <div data-tab-panel="acoes" role="tabpanel" hidden>
        <?php if (!$acoesFeitas): ?>
          <?php $this->insert('components/empty', ['icon' => 'list', 'title' => 'Nenhuma ação registrada', 'text' => 'Tudo o que a pessoa criar, alterar ou cancelar aparece aqui.']) ?>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table table-compact">
              <thead><tr><th>Quando</th><th>Ação</th><th>Onde</th><th>Registro</th></tr></thead>
              <tbody>
              <?php foreach ($acoesFeitas as $a): ?>
                <tr class="<?= can('admin.auditoria') ? 'row-link' : '' ?>"<?= can('admin.auditoria') ? ' data-href="' . e(url('/admin/auditoria/' . (int) $a['id'])) . '"' : '' ?>>
                  <td class="whitespace-nowrap tnum"><?= e(dt($a['criado_em'], 'd/m/Y H:i:s')) ?></td>
                  <td class="whitespace-nowrap"><span class="badge badge-gray"><?= e((string) $a['acao']) ?></span></td>
                  <td class="text-sm"><?= e((string) $a['tabela']) ?></td>
                  <td class="font-mono text-xs"><?= e((string) ($a['registro_id'] ?? '—')) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if (can('admin.auditoria')): ?>
            <div class="card-footer"><a class="link text-sm" href="<?= e(url('/admin/auditoria?usuario_id=' . $id)) ?>">Ver tudo na auditoria</a></div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <div data-tab-panel="permissoes" role="tabpanel" class="card-body" hidden>
        <?php if (in_array('*', $perms, true)): ?>
          <p class="text-sm"><strong>Acesso total</strong> — inclusive usuários, empresas, configurações e auditoria.</p>
        <?php elseif (!$porGrupo): ?>
          <p class="text-sm text-ink-muted">O perfil não tem nenhuma permissão.</p>
        <?php else: ?>
          <div class="grid gap-4 sm:grid-cols-2">
            <?php foreach ($porGrupo as $grupo => $lista): ?>
              <div>
                <h3 class="mb-1 text-xs font-semibold uppercase tracking-wider text-ink-muted"><?= e($grupo) ?></h3>
                <ul class="space-y-0.5 text-sm">
                  <?php foreach ($lista as $p): ?><li class="flex gap-1.5"><?= icon('check', 'mt-0.5 h-3.5 w-3.5 shrink-0 text-good') ?><?= e(Perms::descricao($p)) ?></li><?php endforeach; ?>
                </ul>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <div data-tab-panel="historico" role="tabpanel" class="card-body" hidden>
        <?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?>
      </div>
    </div>
  </div>

  <aside class="space-y-6">
    <div class="card">
      <div class="card-header"><h2 class="card-title">Dados</h2></div>
      <dl class="card-body grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
        <div><dt class="text-ink-muted">Código</dt><dd class="tnum"><?= $id ?></dd></div>
        <div><dt class="text-ink-muted">Celular</dt><dd><?= e(phone_fmt($u['telefone']) ?: '—') ?></dd></div>
        <div class="col-span-2"><dt class="text-ink-muted">Centro de custo</dt><dd><?= $u['cc_nome'] ? e($u['cc_codigo'] . ' — ' . $u['cc_nome']) : '—' ?></dd></div>
        <div><dt class="text-ink-muted">Desconto máximo</dt><dd class="tnum"><?= $u['desconto_max_percentual'] !== null ? e(pct($u['desconto_max_percentual'])) : 'Padrão (' . e(pct(setting('vendas_desconto_max_percentual'))) . ')' ?></dd></div>
        <div><dt class="text-ink-muted">Comissão</dt><dd class="tnum"><?= e(pct($u['comissao_percentual'])) ?></dd></div>
        <div><dt class="text-ink-muted">Criado em</dt><dd><?= e(d($u['criado_em'])) ?></dd></div>
        <div><dt class="text-ink-muted">Criado por</dt><dd><?= e((string) ($u['criado_por_nome'] ?? '—')) ?></dd></div>
        <?php if ($emailFila): ?>
          <div class="col-span-2"><dt class="text-ink-muted">E-mail de acesso</dt>
            <dd><?= $emailFila['status'] === 'sent' ? 'Enviado em ' . e(dt($emailFila['sent_at'])) : ($emailFila['status'] === 'queued' ? 'Na fila de envio desde ' . e(dt($emailFila['created_at'])) : '<span class="text-bad">Falhou: ' . e((string) $emailFila['last_error']) . '</span>') ?></dd></div>
        <?php endif; ?>
      </dl>
    </div>

    <?php if ($podeAlterar): ?>
      <div class="card">
        <div class="card-header"><h2 class="card-title">Segurança do acesso</h2></div>
        <div class="card-body space-y-2">
          <?php if ($bloq || (int) $u['falhas_login'] > 0): ?>
            <form method="post" action="<?= e(url('/admin/usuarios/' . $id . '/desbloquear')) ?>" data-confirm="Desbloquear o acesso de <?= e($u['nome']) ?>?" data-confirm-text="As tentativas erradas serão zeradas." data-confirm-label="Desbloquear" data-confirm-tone="primary">
              <?= csrf_field() ?>
              <button class="btn-secondary w-full"><?= icon('unlock', 'h-4 w-4') ?>Desbloquear</button>
            </form>
          <?php endif; ?>
          <?php if ($ativo && !$proprio): ?>
            <form method="post" action="<?= e(url('/admin/usuarios/' . $id . '/redefinir-senha')) ?>" data-motivo="Gerar nova senha provisória para <?= e($u['nome']) ?>" data-confirm-text="A senha atual deixa de valer e as sessões abertas são encerradas. A pessoa recebe por e-mail um link para definir a nova senha. Informe o motivo (ex.: esqueceu a senha)." data-confirm-label="Gerar nova senha" data-confirm-tone="primary">
              <?= csrf_field() ?>
              <button class="btn-secondary w-full"><?= icon('key', 'h-4 w-4') ?>Gerar nova senha provisória</button>
            </form>
          <?php endif; ?>
          <?php if ((int) $u['tem_2fa'] && !$proprio): ?>
            <form method="post" action="<?= e(url('/admin/usuarios/' . $id . '/resetar-2fa')) ?>" data-motivo="Remover a verificação em duas etapas de <?= e($u['nome']) ?>" data-confirm-text="Use quando a pessoa perdeu o celular. A justificativa fica registrada na auditoria e a pessoa é avisada por e-mail." data-confirm-label="Remover 2 etapas">
              <?= csrf_field() ?>
              <button class="btn-danger-soft w-full"><?= icon('shield', 'h-4 w-4') ?>Resetar verificação em 2 etapas</button>
            </form>
          <?php endif; ?>
          <?php if ($proprio): ?>
            <p class="text-sm text-ink-muted">Este é o seu acesso. Troque a senha e a verificação em duas etapas em <a class="link" href="<?= e(url('/conta/seguranca')) ?>">Minha conta</a>.</p>
          <?php elseif ($ativo): ?>
            <form method="post" action="<?= e(url('/admin/usuarios/' . $id . '/inativar')) ?>" data-motivo="Inativar <?= e($u['nome']) ?>" data-confirm-text="A pessoa perde o acesso na hora (a sessão aberta é encerrada). O histórico dela continua na auditoria. Informe o motivo (ex.: desligamento)." data-confirm-label="Inativar">
              <?= csrf_field() ?>
              <button class="btn-danger-soft w-full"><?= icon('ban', 'h-4 w-4') ?>Inativar usuário</button>
            </form>
          <?php else: ?>
            <form method="post" action="<?= e(url('/admin/usuarios/' . $id . '/reativar')) ?>" data-motivo="Reativar <?= e($u['nome']) ?>" data-confirm-label="Reativar" data-confirm-tone="primary">
              <?= csrf_field() ?>
              <button class="btn-secondary w-full"><?= icon('refresh', 'h-4 w-4') ?>Reativar usuário</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php else: ?>
      <div class="alert alert-info"><?= icon('lock', 'h-5 w-5 shrink-0') ?><p class="text-sm">Este usuário tem acessos que o seu perfil não tem; só um administrador com acesso igual ou maior pode alterá-lo.</p></div>
    <?php endif; ?>
  </aside>
</div>
