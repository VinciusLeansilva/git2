<?php
/** @var \Loja\Core\View $this */

use Loja\Core\Str;
use Loja\Domain\Auth;
use Loja\Http\Admin\CustomersController;

$this->layout('layouts/admin');
$buyers = (int) ($stats['buyers'] ?? 0);
$repeat = (int) ($stats['repeat_buyers'] ?? 0);
$sortLink = static fn (string $key): string => url('/admin/clientes', array_filter(['q' => $q, 'filtro' => $filter, 'ordem' => $key !== 'recentes' ? $key : null]));
?>
<?php $this->start('actions'); ?>
  <?php if (Auth::can('manager')): ?>
    <a class="btn btn-outline btn-sm" href="<?= e(url('/admin/clientes/exportar', array_filter(['q' => $q, 'filtro' => $filter]))) ?>"><?= icon('download', 'h-4 w-4') ?>Exportar planilha</a>
  <?php endif; ?>
<?php $this->end(); ?>

<div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <div class="stat"><p class="stat-label">Clientes cadastrados</p><p class="stat-value"><?= number_format((int) ($stats['total'] ?? 0), 0, ',', '.') ?></p></div>
  <div class="stat"><p class="stat-label">Já compraram</p><p class="stat-value"><?= number_format($buyers, 0, ',', '.') ?></p></div>
  <div class="stat">
    <p class="stat-label">Taxa de recompra</p>
    <p class="stat-value"><?= $buyers > 0 ? number_format($repeat / $buyers * 100, 1, ',', '.') . '%' : '—' ?></p>
    <p class="mt-1 text-xs text-ink-muted"><?= plural($repeat, 'cliente comprou', 'clientes compraram') ?> 2+ vezes</p>
  </div>
  <div class="stat">
    <p class="stat-label">Valor médio por cliente</p>
    <p class="stat-value"><?= $buyers > 0 ? e(money(intdiv((int) $stats['spent'], $buyers))) : '—' ?></p>
    <p class="mt-1 text-xs text-ink-muted">total pago ÷ clientes que compraram</p>
  </div>
</div>

<div class="mb-4 flex gap-1 overflow-x-auto scrollbar-none" role="tablist" aria-label="Filtro">
  <?php foreach (CustomersController::FILTERS as $key => $label): ?>
    <a href="<?= e(url('/admin/clientes', array_filter(['filtro' => $key, 'q' => $q]))) ?>" role="tab" aria-selected="<?= $filter === $key ? 'true' : 'false' ?>"
       class="whitespace-nowrap rounded-lg px-3 py-2 text-sm font-medium <?= $filter === $key ? 'bg-ink text-white' : 'text-ink-soft hover:bg-white' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</div>

<form method="get" action="/admin/clientes" class="card mb-4 flex flex-wrap items-end gap-3 p-4" role="search">
  <input type="hidden" name="filtro" value="<?= e($filter) ?>">
  <div class="min-w-[16rem] flex-1">
    <label class="label" for="q">Buscar</label>
    <input class="input input-sm" id="q" name="q" value="<?= e($q) ?>" placeholder="Nome, e-mail, CPF ou telefone">
  </div>
  <button class="btn btn-primary btn-sm"><?= icon('search', 'h-4 w-4') ?>Buscar</button>
  <?php if ($q !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('/admin/clientes', array_filter(['filtro' => $filter]))) ?>">Limpar</a><?php endif; ?>
</form>

<div class="card overflow-hidden">
  <?php if (!$customers): ?>
    <div class="px-6 py-14 text-center">
      <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-ink-muted"><?= icon('users', 'h-6 w-6') ?></span>
      <p class="mt-3 font-semibold">Nenhum cliente encontrado</p>
      <p class="mt-1 text-sm text-ink-muted">Clientes aparecem aqui automaticamente quando fazem o primeiro pedido.</p>
    </div>
  <?php else: ?>
  <div class="overflow-x-auto">
    <table class="adm-table">
      <thead>
        <tr>
          <th scope="col"><a class="hover:underline" href="<?= e($sortLink('nome')) ?>">Cliente<?= $sort === 'nome' ? ' ↓' : '' ?></a></th>
          <th scope="col">Contato</th>
          <th scope="col" class="text-right"><a class="hover:underline" href="<?= e($sortLink('pedidos')) ?>">Pedidos pagos<?= $sort === 'pedidos' ? ' ↓' : '' ?></a></th>
          <th scope="col" class="text-right"><a class="hover:underline" href="<?= e($sortLink('gasto')) ?>">Total gasto<?= $sort === 'gasto' ? ' ↓' : '' ?></a></th>
          <th scope="col"><a class="hover:underline" href="<?= e($sortLink('recentes')) ?>">Última compra<?= $sort === 'recentes' ? ' ↓' : '' ?></a></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($customers as $c): ?>
        <tr>
          <td>
            <a class="font-medium text-ink hover:underline" href="/admin/clientes/<?= (int) $c['id'] ?>"><?= e($c['name'] ?: '(sem nome)') ?></a>
            <div class="mt-0.5 flex flex-wrap gap-1">
              <?php if ((int) $c['orders_count'] > 1): ?><span class="badge badge-purple">Recorrente</span><?php endif; ?>
              <?php if ((int) $c['accepts_marketing']): ?><span class="badge badge-soft">Aceita e-mails</span><?php endif; ?>
              <?php if ((int) $c['orders_count'] === 0 && (int) $c['all_orders'] > 0): ?><span class="badge badge-yellow">Pedido não pago</span><?php endif; ?>
            </div>
          </td>
          <td class="text-sm">
            <div><?= e($c['email']) ?></div>
            <?php if ($c['phone']): ?><div class="text-ink-muted"><?= e(Str::formatPhone((string) $c['phone'])) ?></div><?php endif; ?>
          </td>
          <td class="text-right tabular-nums"><?= (int) $c['orders_count'] ?><?php if ((int) $c['all_orders'] > (int) $c['orders_count']): ?><span class="text-xs text-ink-muted"> / <?= (int) $c['all_orders'] ?></span><?php endif; ?></td>
          <td class="whitespace-nowrap text-right tabular-nums"><?= e(money((int) $c['total_spent_cents'])) ?></td>
          <td class="whitespace-nowrap text-sm"><?= $c['last_order_at'] ? e(dt($c['last_order_at'], 'd/m/Y')) : '<span class="text-ink-muted">—</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= $this->partial('admin/partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
