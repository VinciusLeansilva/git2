<?php
/** @var \Erp\Core\View $this */
use Erp\Domain\Usuarios;
use Erp\Platform\Perms;

$this->layout('layouts/app', ['title' => $title]);
$novo = empty($p['codigo']);
$admin = !$novo && $p['codigo'] === Usuarios::PERFIL_ADMIN;
$bloqueado = $admin || !$editavel;
$sel = \Erp\Core\Session::hasOld() ? array_map('strval', (array) old('permissoes', [])) : $marcadas;
$total = in_array('*', $sel, true);
$action = $novo ? url('/admin/perfis') : url('/admin/perfis/' . $p['codigo']);
$rotulos = ['nome' => 'Nome', 'descricao' => 'Descrição', 'permissoes' => 'Permissões', 'incluidas' => 'Incluídas', 'removidas' => 'Removidas'];
$ativos = count(array_filter($usuarios, static fn (array $u): bool => (bool) (int) $u['ativo']));
?>
<?php $this->insert('components/page-header', [
    'title' => $novo ? 'Novo perfil' : (string) $p['nome'],
    'desc' => $novo ? 'Dê um nome que descreva a função e marque o que a pessoa pode fazer.' : ((int) $p['sistema'] ? 'Perfil padrão do sistema' : 'Perfil personalizado') . ' · ' . plural($ativos, 'usuário ativo', 'usuários ativos'),
    'crumbs' => [['Usuários', '/admin/usuarios'], ['Perfis', '/admin/perfis'], [$novo ? 'Novo' : (string) $p['nome']]],
]) ?>

<div class="grid gap-6 xl:grid-cols-3">
  <form method="post" action="<?= e($action) ?>" class="min-w-0 space-y-6 xl:col-span-2" data-once data-dirty-warn novalidate data-matriz>
    <?= csrf_field() ?>
    <?php if (!$novo): ?><input type="hidden" name="versao" value="<?= (int) $p['versao'] ?>"><?php endif; ?>

    <?php if ($admin): ?>
      <div class="alert alert-info"><?= icon('shield', 'h-5 w-5 shrink-0') ?><p class="text-sm">O Administrador sempre tem <strong>acesso total</strong>, inclusive às permissões que surgirem em novas versões. Só o nome e a descrição podem mudar.</p></div>
    <?php elseif (!$editavel): ?>
      <div class="alert alert-warning"><?= icon('lock', 'h-5 w-5 shrink-0') ?><p class="text-sm">Este perfil tem permissões que o seu não tem, por isso você só pode consultá-lo.</p></div>
    <?php endif; ?>

    <div class="card">
      <div class="card-body form-grid">
        <div class="lg:col-span-5">
          <label class="label" for="nome">Nome do perfil <span class="text-bad">*</span></label>
          <input class="<?= e(field_class('nome')) ?>" id="nome" name="nome" value="<?= e(old('nome', (string) $p['nome'])) ?>" maxlength="80" required<?= !$editavel ? ' readonly' : '' ?><?= field_aria('nome') ?>>
          <?= error_for('nome') ?>
        </div>
        <div class="lg:col-span-7">
          <label class="label" for="descricao">Descrição</label>
          <input class="input" id="descricao" name="descricao" value="<?= e(old('descricao', (string) ($p['descricao'] ?? ''))) ?>" maxlength="255" placeholder="Ex.: Programa as máquinas e aponta horas, sem acesso a custos"<?= !$editavel ? ' readonly' : '' ?>>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-header flex-wrap gap-3">
        <div>
          <h2 class="card-title">Permissões</h2>
          <p class="card-subtitle"><span data-matriz-total class="tnum"><?= $total ? count(Perms::todas()) : count($sel) ?></span> de <?= count(Perms::todas()) ?> marcadas. Marque o título do grupo para liberar o módulo inteiro.</p>
        </div>
        <?php if (!$bloqueado): ?>
          <div class="flex gap-2">
            <button type="button" class="btn-ghost btn-sm" data-matriz-todos="1">Marcar tudo</button>
            <button type="button" class="btn-ghost btn-sm" data-matriz-todos="0">Limpar</button>
          </div>
        <?php endif; ?>
      </div>
      <?php if (has_error('permissoes')): ?><div class="px-5 pt-4"><?= error_for('permissoes') ?></div><?php endif; ?>
      <div class="divide-y divide-line">
        <?php foreach (Perms::CATALOGO as $grupo => $lista): ?>
          <?php $gid = 'g-' . substr(md5($grupo), 0, 8); ?>
          <fieldset class="px-5 py-4" data-matriz-grupo>
            <legend class="sr-only"><?= e($grupo) ?></legend>
            <label class="mb-2 inline-flex items-center gap-2 text-sm font-semibold text-ink">
              <input type="checkbox" class="checkbox" data-matriz-grupo-toggle aria-controls="<?= e($gid) ?>"<?= $bloqueado ? ' disabled' : '' ?>>
              <?= e($grupo) ?> <span class="text-xs font-normal text-ink-muted" data-matriz-contagem></span>
            </label>
            <div id="<?= e($gid) ?>" class="grid gap-x-6 gap-y-1.5 sm:grid-cols-2">
              <?php foreach ($lista as $perm => $desc): ?>
                <?php $ok = isset($concedivel[$perm]); $marc = $total || in_array($perm, $sel, true); ?>
                <label class="flex items-start gap-2 rounded px-1 py-0.5 text-sm <?= !$ok ? 'opacity-60' : 'hover:bg-canvas' ?>">
                  <input type="checkbox" class="checkbox mt-0.5" name="permissoes[]" value="<?= e($perm) ?>"<?= $marc ? ' checked' : '' ?><?= ($bloqueado || (!$ok && !$marc)) ? ' disabled' : '' ?> data-matriz-perm>
                  <span>
                    <?= e($desc) ?>
                    <span class="block font-mono text-[11px] text-ink-faint"><?= e($perm) ?><?= !$ok ? ' · você não tem esta permissão' : '' ?></span>
                  </span>
                </label>
                <?php if (!$ok && $marc && !$bloqueado): ?><input type="hidden" name="permissoes[]" value="<?= e($perm) ?>"><?php endif; ?>
              <?php endforeach; ?>
            </div>
          </fieldset>
        <?php endforeach; ?>
      </div>
    </div>

    <?php if (!$bloqueado || $admin): ?>
      <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-canvas/95 px-4 py-3 backdrop-blur sm:-mx-6 sm:px-6">
        <a class="btn-ghost" href="<?= e(url('/admin/perfis')) ?>">Cancelar</a>
        <button type="submit" class="btn-primary"><?= icon('check', 'h-4 w-4') ?><?= $novo ? 'Criar perfil' : 'Salvar perfil' ?></button>
      </div>
    <?php endif; ?>
  </form>

  <aside class="space-y-6">
    <?php if (!$novo): ?>
      <div class="card">
        <div class="card-header">
          <h2 class="card-title">Quem usa</h2>
          <a class="link text-sm" href="<?= e(url('/admin/usuarios/novo?perfil=' . $p['codigo'])) ?>">Novo usuário</a>
        </div>
        <?php if (!$usuarios): ?>
          <p class="card-body text-sm text-ink-muted">Ninguém usa este perfil ainda.</p>
        <?php else: ?>
          <ul class="divide-y divide-line text-sm">
            <?php foreach ($usuarios as $u): ?>
              <li class="flex items-center justify-between gap-2 px-5 py-2">
                <a class="link truncate" href="<?= e(url('/admin/usuarios/' . (int) $u['id'])) ?>"><?= e($u['nome']) ?></a>
                <?php if (!(int) $u['ativo']): ?><span class="badge badge-gray">Inativo</span><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <div class="card card-body space-y-2">
        <?php if ($editavel): ?>
          <form method="post" action="<?= e(url('/admin/perfis/' . $p['codigo'] . '/duplicar')) ?>" data-once>
            <?= csrf_field() ?>
            <button class="btn-secondary w-full"><?= icon('copy', 'h-4 w-4') ?>Duplicar perfil</button>
          </form>
        <?php endif; ?>
        <?php if (!(int) $p['sistema'] && $editavel): ?>
          <?php if (!$usuarios): ?>
            <form method="post" action="<?= e(url('/admin/perfis/' . $p['codigo'] . '/excluir')) ?>" data-motivo="Remover o perfil <?= e((string) $p['nome']) ?>" data-confirm-text="O perfil some da lista. A remoção fica registrada na auditoria." data-confirm-label="Remover">
              <?= csrf_field() ?>
              <button class="btn-danger-soft w-full"><?= icon('trash', 'h-4 w-4') ?>Remover perfil</button>
            </form>
          <?php else: ?>
            <p class="text-xs text-ink-muted">Para remover este perfil, mude antes o perfil das pessoas que o usam.</p>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <div class="card">
        <div class="card-header"><h2 class="card-title">Histórico</h2></div>
        <div class="card-body"><?php $this->insert('components/historico', ['itens' => $historico, 'rotulos' => $rotulos]) ?></div>
      </div>
    <?php else: ?>
      <div class="card card-body text-sm text-ink-soft">
        <p class="mb-2 font-medium text-ink">Dica</p>
        <p>Para começar de um perfil parecido, abra-o e use <strong>Duplicar</strong>. Você só consegue conceder permissões que o seu próprio perfil tem.</p>
      </div>
    <?php endif; ?>
  </aside>
</div>

<?php $this->start('scripts') ?>
<script src="<?= e(asset('js/admin.js')) ?>" nonce="<?= e(nonce()) ?>" defer></script>
<?php $this->end() ?>
