<?php
/** @var \Erp\Core\View $this */
$this->layout('layouts/app', ['title' => $title]);
$acoes = '<a class="btn-secondary" href="' . e(url('/admin/usuarios')) . '">' . icon('users', 'h-4 w-4') . 'Usuários</a>'
    . '<a class="btn-primary" href="' . e(url('/admin/perfis/novo')) . '">' . icon('plus', 'h-4 w-4') . 'Novo perfil</a>';
?>
<?php $this->insert('components/page-header', [
    'title' => 'Perfis de acesso',
    'desc' => 'O perfil diz o que cada pessoa pode ver e fazer. Ajuste os padrões ou crie perfis próprios (ex.: "Encarregado da eletroerosão").',
    'crumbs' => [['Administração'], ['Usuários', '/admin/usuarios'], ['Perfis']],
    'actions' => $acoes,
]) ?>

<div class="card">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr><th>Perfil</th><th class="text-right">Usuários ativos</th><th>Permissões</th><th class="text-right"><span class="sr-only">Ações</span></th></tr>
      </thead>
      <tbody>
      <?php foreach ($perfis as $p): ?>
        <?php $pctPerm = $total > 0 ? (int) round($p['qtd'] * 100 / $total) : 0; ?>
        <tr class="row-link" data-href="<?= e(url('/admin/perfis/' . $p['codigo'])) ?>">
          <td class="max-w-[420px]">
            <a class="font-medium text-ink hover:underline" href="<?= e(url('/admin/perfis/' . $p['codigo'])) ?>"><?= e($p['nome']) ?></a>
            <?= (int) $p['sistema'] ? '<span class="badge badge-gray ml-1">Padrão</span>' : '<span class="badge badge-purple ml-1">Personalizado</span>' ?>
            <?php if (!$p['editavel']): ?><span class="badge badge-yellow ml-1" data-tip="Tem permissões que o seu perfil não tem"><?= icon('lock', 'h-3 w-3') ?>Somente leitura</span><?php endif; ?>
            <div class="text-xs text-ink-muted"><?= e((string) ($p['descricao'] ?? '')) ?></div>
          </td>
          <td class="whitespace-nowrap text-right tnum">
            <?php if ((int) $p['usuarios_ativos'] > 0): ?>
              <a class="link" href="<?= e(url('/admin/usuarios?perfil=' . $p['codigo'])) ?>"><?= (int) $p['usuarios_ativos'] ?></a>
            <?php else: ?><span class="text-ink-faint">0</span><?php endif; ?>
            <?php if ($p['inativos'] > 0): ?><div class="text-xs text-ink-faint">+<?= (int) $p['inativos'] ?> inativo<?= $p['inativos'] > 1 ? 's' : '' ?></div><?php endif; ?>
          </td>
          <td class="min-w-[180px]">
            <div class="flex items-center gap-2">
              <div class="h-1.5 w-24 overflow-hidden rounded-full bg-ink/10" role="meter" aria-valuemin="0" aria-valuemax="<?= (int) $total ?>" aria-valuenow="<?= (int) $p['qtd'] ?>" aria-label="Permissões do perfil">
                <div class="h-full rounded-full bg-chart-1" style="width: <?= $pctPerm ?>%"></div>
              </div>
              <span class="whitespace-nowrap text-sm tnum"><?= in_array('*', $p['permissoes'], true) ? 'Acesso total' : (int) $p['qtd'] . ' de ' . (int) $total ?></span>
            </div>
          </td>
          <td class="whitespace-nowrap text-right">
            <form method="post" action="<?= e(url('/admin/perfis/' . $p['codigo'] . '/duplicar')) ?>" class="inline" data-once>
              <?= csrf_field() ?>
              <button class="btn-ghost btn-sm" <?= $p['editavel'] ? '' : 'disabled' ?> data-tip="Cria um perfil personalizado a partir deste"><?= icon('copy', 'h-4 w-4') ?>Duplicar</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<p class="mt-3 text-xs text-ink-muted">Mudanças nas permissões valem no próximo clique de quem usa o perfil. O perfil Administrador sempre tem acesso total, e o sistema nunca fica sem um administrador ativo.</p>
