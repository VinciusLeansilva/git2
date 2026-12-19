<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/admin/perfis')) . '">' . icon('shield', 'h-4 w-4') . 'Perfis e permissões</a>'
    . '<a class="btn-secondary" href="' . e(url('/admin/usuarios/exportar.csv' . qs())) . '">' . icon('download', 'h-4 w-4') . 'Exportar CSV</a>'
    . '<a class="btn-primary" href="' . e(url('/admin/usuarios/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Novo usuário</a>';
$filtrado = $f['q'] !== '' || $f['perfil'] !== '' || $f['situacao'] !== 'ativos';
$chips = [
    ['ativos', 'Ativos', (int) ($totais['ativos'] ?? 0), ''],
    ['bloqueados', 'Bloqueados', (int) ($totais['bloqueados'] ?? 0), 'text-bad'],
    ['sem_2fa', 'Sem 2 etapas', (int) ($totais['sem_2fa'] ?? 0), ''],
    ['sem_empresa', 'Sem empresa', (int) ($totais['sem_empresa'] ?? 0), 'text-warn'],
];
?>
<?php $this->insert('components/page-header', [
    'title' => 'Usuários',
    'desc' => sprintf('%s ativos de %s cadastrados. Cada pessoa entra com o próprio e-mail; o perfil define o que ela pode fazer.',
        number_format((int) ($totais['ativos'] ?? 0), 0, ',', '.'), number_format((int) ($totais['total'] ?? 0), 0, ',', '.')),
    'crumbs' => [['Administração'], ['Usuários']],
    'actions' => $acoes,
]) ?>

<?php if ((int) ($totais['sem_empresa'] ?? 0) > 0): ?>
  <div class="alert alert-warning mb-4" role="status">
    <?= icon('alert', 'h-5 w-5 shrink-0') ?>
    <div>
      <p class="font-medium"><?= e(plural((int) $totais['sem_empresa'], 'usuário ativo está', 'usuários ativos estão')) ?> sem empresa vinculada.</p>
      <p class="text-sm">Sem empresa a pessoa entra mas não consegue abrir nenhuma tela. <a class="link" href="<?= e(url('/admin/usuarios?situacao=sem_empresa')) ?>">Ver quem são</a>.</p>
    </div>
  </div>
<?php endif; ?>

<div class="card">
  <form method="get" class="flex flex-wrap items-end gap-3 border-b border-line p-4" role="search" data-autosubmit>
    <div class="min-w-[220px] flex-1">
      <label class="label" for="q">Buscar</label>
      <input class="input" id="q" name="q" value="<?= e($f['q']) ?>" placeholder="Nome ou e-mail" autocomplete="off">
    </div>
    <div>
      <label class="label" for="perfil">Perfil</label>
      <select class="select" id="perfil" name="perfil"><?= options($perfis, $f['perfil'], 'Todos') ?></select>
    </div>
    <div>
      <label class="label" for="situacao">Situação</label>
      <select class="select" id="situacao" name="situacao">
        <?= options(['ativos' => 'Ativos', 'bloqueados' => 'Bloqueados', 'sem_2fa' => 'Sem verificação em 2 etapas', 'troca_senha' => 'Aguardando troca de senha',
            'sem_empresa' => 'Sem empresa vinculada', 'inativos' => 'Inativos', 'todos' => 'Todos'], $f['situacao']) ?>
      </select>
    </div>
    <button class="btn-secondary"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
    <?php if ($filtrado): ?><a class="btn-ghost" href="<?= e(url('/admin/usuarios')) ?>">Limpar</a><?php endif; ?>
  </form>
  <div class="flex flex-wrap gap-2 border-b border-line px-4 py-2 text-xs">
    <?php foreach ($chips as [$k, $rot, $n, $cor]): ?>
      <a href="<?= e(url('/admin/usuarios?situacao=' . $k)) ?>" class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 hover:bg-canvas <?= $f['situacao'] === $k ? 'bg-canvas font-semibold text-ink' : 'text-ink-muted' ?>">
        <?= e($rot) ?> <span class="tnum <?= $n > 0 ? $cor : '' ?>"><?= $n ?></span>
      </a>
    <?php endforeach; ?>
  </div>

  <?php if (!$lista['rows']): ?>
    <?php $this->insert('components/empty', [
        'icon' => 'users',
        'title' => $filtrado ? 'Ninguém encontrado com estes filtros' : 'Nenhum usuário além de você',
        'text' => $filtrado ? 'Mude a situação para "Todos" ou limpe a busca.' : 'Crie o acesso de vendedores, financeiro, encarregado de produção e operadores. Cada um recebe a senha provisória por e-mail.',
        'action' => $filtrado ? '' : '<a class="btn-primary" href="' . e(url('/admin/usuarios/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Novo usuário</a>',
    ]) ?>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <?= sort_th('Nome', 'nome', $lista['sort']) ?>
            <?= sort_th('Perfil', 'perfil', $lista['sort']) ?>
            <th>Empresas</th>
            <?= sort_th('Último acesso', 'acesso', $lista['sort']) ?>
            <th>Segurança</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lista['rows'] as $r): ?>
          <?php $bloq = $r['bloqueado_ate'] !== null && strtotime((string) $r['bloqueado_ate']) > time(); ?>
          <tr class="row-link" data-href="<?= e(url('/admin/usuarios/' . (int) $r['id'])) ?>">
            <td class="max-w-[320px]">
              <div class="flex items-center gap-3">
                <span class="avatar shrink-0" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $r['nome'], 0, 1))) ?></span>
                <div class="min-w-0">
                  <a class="font-medium text-ink hover:underline" href="<?= e(url('/admin/usuarios/' . (int) $r['id'])) ?>"><?= e($r['nome']) ?></a>
                  <div class="truncate text-xs text-ink-muted"><?= e($r['email']) ?></div>
                </div>
              </div>
            </td>
            <td class="whitespace-nowrap text-sm"><?= e($r['perfil_nome']) ?></td>
            <td class="max-w-[220px] text-sm">
              <?php if ((int) $r['todas_empresas']): ?><span class="text-ink-soft">Todas</span>
              <?php elseif ($r['empresas']): ?><span class="line-clamp-2"><?= e($r['empresas']) ?></span>
              <?php else: ?><span class="badge badge-orange">Sem empresa</span><?php endif; ?>
            </td>
            <td class="whitespace-nowrap text-sm">
              <?php if ($r['ultimo_login_em']): ?>
                <?= e(dt($r['ultimo_login_em'])) ?><div class="text-xs text-ink-faint"><?= e((string) $r['ultimo_login_ip']) ?></div>
              <?php else: ?><span class="text-ink-faint">Nunca entrou</span><?php endif; ?>
            </td>
            <td>
              <div class="flex flex-wrap gap-1">
                <?php if (!(int) $r['ativo']): ?><span class="badge badge-gray">Inativo</span><?php endif; ?>
                <?php if ($bloq): ?><span class="badge badge-red"><?= icon('lock', 'h-3 w-3') ?>Bloqueado</span><?php endif; ?>
                <?php if ((int) $r['tem_2fa']): ?><span class="badge badge-green"><?= icon('shield', 'h-3 w-3') ?>2 etapas</span>
                <?php elseif ((int) $r['ativo']): ?><span class="badge badge-gray">Sem 2 etapas</span><?php endif; ?>
                <?php if ((int) $r['deve_trocar_senha'] && (int) $r['ativo']): ?><span class="badge badge-yellow">Senha provisória</span><?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php $this->insert('components/pagination', $lista) ?>
  <?php endif; ?>
</div>
