<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\Auth;
use Loja\Domain\ProductAdmin;

$this->layout('layouts/admin');
$f = static fn (string $k): string => is_scalar($filters[$k] ?? null) ? (string) $filters[$k] : '';
$statusBadge = ['active' => 'badge-green', 'draft' => 'badge-yellow', 'archived' => 'badge-gray'];
?>
<?php $this->start('actions'); ?>
  <?php if (Auth::can('manager')): ?>
    <a class="btn btn-ghost btn-sm" href="/admin/produtos/exportar"><?= icon('download', 'h-4 w-4') ?>Exportar</a>
    <a class="btn btn-outline btn-sm" href="/admin/produtos/importar"><?= icon('doc', 'h-4 w-4') ?>Importar planilha</a>
    <a class="btn btn-primary btn-sm" href="/admin/produtos/novo"><?= icon('plus', 'h-4 w-4') ?>Novo produto</a>
  <?php endif; ?>
<?php $this->end(); ?>

<form method="get" action="/admin/produtos" class="card mb-4 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-6" role="search">
  <div class="lg:col-span-2">
    <label class="label" for="q">Buscar</label>
    <input class="input input-sm" id="q" name="q" value="<?= e($f('q')) ?>" placeholder="Nome, SKU, EAN ou etiqueta">
  </div>
  <div>
    <label class="label" for="status">Situação</label>
    <select class="input input-sm" id="status" name="status" data-autosubmit>
      <option value="">Ativos e rascunhos</option>
      <?php foreach (ProductAdmin::STATUS as $k => $l): ?><option value="<?= e($k) ?>" <?= $f('status') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      <option value="todos" <?= $f('status') === 'todos' ? 'selected' : '' ?>>Todos</option>
    </select>
  </div>
  <div>
    <label class="label" for="categoria">Categoria</label>
    <select class="input input-sm" id="categoria" name="categoria" data-autosubmit>
      <option value="">Todas</option>
      <?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) $f('categoria') === $c['id'] ? 'selected' : '' ?>><?= str_repeat('— ', $c['depth']) . e($c['name']) ?></option><?php endforeach; ?>
    </select>
  </div>
  <div>
    <label class="label" for="estoque">Estoque</label>
    <select class="input input-sm" id="estoque" name="estoque" data-autosubmit>
      <option value="">Qualquer</option>
      <option value="baixo" <?= $f('estoque') === 'baixo' ? 'selected' : '' ?>>Baixo</option>
      <option value="esgotado" <?= $f('estoque') === 'esgotado' ? 'selected' : '' ?>>Esgotado</option>
    </select>
  </div>
  <div class="flex items-end gap-2">
    <button class="btn btn-primary btn-sm flex-1"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
    <a class="btn btn-ghost btn-sm" href="/admin/produtos" title="Limpar filtros"><?= icon('x', 'h-4 w-4') ?><span class="sr-only">Limpar filtros</span></a>
  </div>
  <input type="hidden" name="tipo" value="<?= e($f('tipo')) ?>">
  <input type="hidden" name="ordem" value="<?= e($f('ordem')) ?>">
</form>

<div class="card overflow-hidden">
  <?php if (!$products): ?>
    <div class="px-6 py-14 text-center">
      <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-ink-muted"><?= icon('box', 'h-6 w-6') ?></span>
      <p class="mt-3 font-semibold">Nenhum produto encontrado</p>
      <p class="mt-1 text-sm text-ink-muted">Cadastre seu primeiro produto ou importe uma planilha.</p>
      <?php if (Auth::can('manager')): ?><a class="btn btn-primary btn-sm mt-4" href="/admin/produtos/novo"><?= icon('plus', 'h-4 w-4') ?>Novo produto</a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="overflow-x-auto">
    <table class="adm-table">
      <thead>
        <tr>
          <th scope="col"><a href="<?= e(url('/admin/produtos', array_merge($filters, ['ordem' => 'nome', 'pagina' => null]))) ?>" class="hover:text-ink">Produto</a></th>
          <th scope="col">Situação</th>
          <th scope="col" class="text-right"><a href="<?= e(url('/admin/produtos', array_merge($filters, ['ordem' => 'preco', 'pagina' => null]))) ?>" class="hover:text-ink">Preço</a></th>
          <th scope="col"><a href="<?= e(url('/admin/produtos', array_merge($filters, ['ordem' => 'estoque', 'pagina' => null]))) ?>" class="hover:text-ink">Estoque</a></th>
          <th scope="col" class="text-right"><a href="<?= e(url('/admin/produtos', array_merge($filters, ['ordem' => 'vendas', 'pagina' => null]))) ?>" class="hover:text-ink">Vendas</a></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <?php $vs = $variants[(int) $p['id']] ?? []; ?>
        <tr>
          <td>
            <div class="flex items-center gap-3">
              <img src="<?= e(img_url($p['image'], 400)) ?>" alt="" class="h-12 w-12 shrink-0 rounded-lg border border-slate-200 object-cover" loading="lazy">
              <div class="min-w-0">
                <a class="font-semibold hover:underline" href="/admin/produtos/<?= (int) $p['id'] ?>"><?= e($p['name']) ?></a>
                <div class="mt-0.5 flex flex-wrap gap-1 text-xs text-ink-muted">
                  <span><?= $p['type'] === 'digital' ? 'Digital' : 'Físico' ?></span>
                  <?php if ((int) $p['is_demo']): ?><span class="badge badge-purple">demonstração</span><?php endif; ?>
                  <?php if ((int) $p['featured']): ?><span class="badge badge-blue">destaque</span><?php endif; ?>
                  <?php if ($p['type'] === 'digital' && (int) $p['files_count'] === 0): ?><span class="badge badge-red">sem arquivo</span><?php endif; ?>
                  <?php if (!$p['image']): ?><span class="badge badge-yellow">sem foto</span><?php endif; ?>
                </div>
              </div>
            </div>
          </td>
          <td><span class="badge <?= e($statusBadge[$p['status']] ?? 'badge-gray') ?>"><?= e(ProductAdmin::STATUS[$p['status']] ?? $p['status']) ?></span></td>
          <td class="whitespace-nowrap text-right tabular-nums">
            <?= e(money($p['price_min_cents'])) ?><?= (int) $p['price_max_cents'] > (int) $p['price_min_cents'] ? ' – ' . e(money($p['price_max_cents'])) : '' ?>
            <?php if ($p['compare_at_cents']): ?><div class="text-xs text-ink-muted line-through"><?= e(money($p['compare_at_cents'])) ?></div><?php endif; ?>
          </td>
          <td class="min-w-[11rem]">
            <?php if (!$vs): ?>
              <span class="text-xs text-ink-muted">Sem variações</span>
            <?php else: ?>
              <ul class="space-y-1">
                <?php foreach (array_slice($vs, 0, 4) as $v): ?>
                  <li class="flex items-center gap-2 text-xs">
                    <?php if (count($vs) > 1): ?><span class="w-20 truncate text-ink-muted" title="<?= e($v['title']) ?>"><?= e($v['title']) ?></span><?php endif; ?>
                    <?php if ((int) $v['track_stock']): ?>
                      <label class="sr-only" for="qs-<?= (int) $v['id'] ?>">Estoque de <?= e($p['name'] . ' ' . $v['title']) ?></label>
                      <input id="qs-<?= (int) $v['id'] ?>" type="number" class="input input-sm w-20 py-1 text-right tabular-nums <?= (int) $v['stock'] <= (int) $v['low_stock_threshold'] ? 'border-amber-400 bg-amber-50' : '' ?>"
                             value="<?= (int) $v['stock'] ?>" data-quick-stock="<?= (int) $v['id'] ?>" data-seen="<?= (int) $v['stock'] ?>" data-low="<?= (int) $v['low_stock_threshold'] ?>" step="1">
                    <?php else: ?>
                      <span class="badge badge-soft">ilimitado</span>
                    <?php endif; ?>
                  </li>
                <?php endforeach; ?>
                <?php if (count($vs) > 4): ?><li><a class="text-xs text-primary hover:underline" href="/admin/produtos/<?= (int) $p['id'] ?>#variacoes">+ <?= count($vs) - 4 ?> variações</a></li><?php endif; ?>
              </ul>
            <?php endif; ?>
          </td>
          <td class="text-right tabular-nums"><?= (int) $p['sales_count'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= $this->partial('admin/partials/pagination', ['p' => $pagination]) ?>
  <?php endif; ?>
</div>
<p class="mt-3 text-xs text-ink-muted">Dica: altere o estoque direto na lista — a mudança é salva ao sair do campo.</p>
