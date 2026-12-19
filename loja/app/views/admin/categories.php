<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\Auth;

$this->layout('layouts/admin');
$v = static fn (string $k, mixed $d = '') => old($k, $edit[$k] ?? $d);
$canEdit = Auth::can('manager');
?>
<div class="grid gap-6 xl:grid-cols-5">
  <section class="card overflow-hidden xl:col-span-3" aria-labelledby="list-title">
    <h2 id="list-title" class="px-5 pt-4 font-semibold">Categorias da loja</h2>
    <?php if (!$tree): ?>
      <p class="px-5 py-6 text-sm text-ink-muted">Nenhuma categoria ainda. Crie categorias para organizar o menu da loja.</p>
    <?php else: ?>
    <div class="overflow-x-auto">
      <table class="adm-table mt-2">
        <thead><tr><th scope="col">Nome</th><th scope="col" class="text-right">Produtos ativos</th><th scope="col">Situação</th><th scope="col"><span class="sr-only">Ações</span></th></tr></thead>
        <tbody>
        <?php foreach ($tree as $c): ?>
          <tr>
            <td><div class="flex items-center gap-2" style="padding-left: <?= (int) $c['depth'] * 1.25 ?>rem">
              <?php if ($c['depth'] > 0): ?><span class="text-slate-300" aria-hidden="true">└</span><?php endif; ?>
              <?php if ($c['image']): ?><img src="<?= e(img_url($c['image'], 400)) ?>" alt="" class="h-8 w-8 rounded-lg object-cover"><?php endif; ?>
              <div><a class="font-medium hover:underline" href="/categoria/<?= e($c['slug']) ?>" target="_blank" rel="noopener"><?= e($c['name']) ?></a><?php if ((int) $c['is_demo']): ?> <span class="badge badge-purple">demonstração</span><?php endif; ?><div class="text-xs text-ink-muted">/categoria/<?= e($c['slug']) ?></div></div>
            </div></td>
            <td class="text-right tabular-nums"><a class="hover:underline" href="/admin/produtos?categoria=<?= (int) $c['id'] ?>"><?= (int) $c['products'] ?></a></td>
            <td><span class="badge <?= (int) $c['active'] ? 'badge-green' : 'badge-gray' ?>"><?= (int) $c['active'] ? 'Visível' : 'Oculta' ?></span></td>
            <td class="whitespace-nowrap text-right">
              <?php if ($canEdit): ?>
                <a class="btn btn-ghost btn-sm" href="/admin/categorias?editar=<?= (int) $c['id'] ?>">Editar</a>
                <form method="post" action="/admin/categorias/<?= (int) $c['id'] ?>/excluir" class="inline" data-confirm="Excluir a categoria &quot;<?= e($c['name']) ?>&quot;? Os produtos não serão apagados."><?= csrf_field() ?><button class="btn btn-ghost btn-sm text-rose-700" aria-label="Excluir <?= e($c['name']) ?>"><?= icon('trash', 'h-4 w-4') ?></button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </section>

  <?php if ($canEdit): ?>
  <section class="card card-pad xl:col-span-2" aria-labelledby="form-title">
    <div class="flex items-center justify-between">
      <h2 id="form-title" class="font-semibold"><?= $edit ? 'Editar categoria' : 'Nova categoria' ?></h2>
      <?php if ($edit): ?><a class="text-sm text-primary hover:underline" href="/admin/categorias">+ Nova</a><?php endif; ?>
    </div>
    <form method="post" action="/admin/categorias" enctype="multipart/form-data" class="mt-4 space-y-4">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <div>
        <label class="label" for="name">Nome</label>
        <input class="input input-sm" id="name" name="name" value="<?= e($v('name')) ?>" maxlength="120" required>
        <?= error_for('name') ?>
      </div>
      <div>
        <label class="label" for="parent_id">Dentro de</label>
        <select class="input input-sm" id="parent_id" name="parent_id">
          <option value="">— Categoria principal —</option>
          <?php foreach ($tree as $c): ?>
            <?php if (in_array((int) $c['id'], $blocked, true)) { continue; } ?>
            <option value="<?= (int) $c['id'] ?>" <?= (int) $v('parent_id', 0) === (int) $c['id'] ? 'selected' : '' ?>><?= str_repeat('— ', (int) $c['depth']) . e($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <?= error_for('parent_id') ?>
      </div>
      <div>
        <label class="label" for="description">Descrição</label>
        <textarea class="input input-sm" id="description" name="description" rows="3" maxlength="2000"><?= e($v('description')) ?></textarea>
        <p class="help">Aparece no topo da página da categoria e ajuda no Google.</p>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="label" for="position">Ordem</label>
          <input class="input input-sm" type="number" min="0" id="position" name="position" value="<?= e($v('position', 0)) ?>">
        </div>
        <div>
          <label class="label" for="slug">Endereço</label>
          <input class="input input-sm" id="slug" name="slug" value="<?= e($v('slug')) ?>" maxlength="140" placeholder="automático">
        </div>
      </div>
      <div>
        <label class="label" for="image">Imagem (opcional)</label>
        <?php if (!empty($edit['image'])): ?>
          <div class="mb-2 flex items-center gap-3"><img src="<?= e(img_url($edit['image'], 400)) ?>" alt="" class="h-14 w-14 rounded-lg object-cover"><label class="flex items-center gap-2 text-xs"><input class="checkbox" type="checkbox" name="remove_image" value="1">Remover imagem</label></div>
        <?php endif; ?>
        <input class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-semibold" type="file" id="image" name="image" accept="image/*">
        <?= error_for('image') ?>
      </div>
      <details>
        <summary class="cursor-pointer text-xs font-semibold text-ink-muted">Google (opcional)</summary>
        <div class="mt-3 space-y-3">
          <div><label class="label" for="seo_title">Título</label><input class="input input-sm" id="seo_title" name="seo_title" value="<?= e($v('seo_title')) ?>" maxlength="200" data-count="60"></div>
          <div><label class="label" for="seo_description">Descrição</label><textarea class="input input-sm" id="seo_description" name="seo_description" rows="2" maxlength="320" data-count="160"><?= e($v('seo_description')) ?></textarea></div>
        </div>
      </details>
      <label class="flex items-center gap-2 text-sm"><input class="checkbox" type="checkbox" name="active" value="1" <?= $v('active', 1) ? 'checked' : '' ?>>Visível na loja</label>
      <button class="btn btn-primary btn-sm w-full"><?= $edit ? 'Salvar categoria' : 'Criar categoria' ?></button>
    </form>
  </section>
  <?php endif; ?>
</div>
