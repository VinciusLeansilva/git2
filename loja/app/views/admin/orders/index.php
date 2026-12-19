<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\Auth;
use Loja\Domain\Orders;
use Loja\Http\Admin\OrdersController;

$this->layout('layouts/admin');
$f = static fn (string $k): string => is_scalar($filters[$k] ?? null) ? (string) $filters[$k] : '';
$current = $f('status');
?>
<?php $this->start('actions'); ?>
  <?php if (Auth::can('manager')): ?>
    <a class="btn btn-outline btn-sm" href="<?= e(url('/admin/pedidos/exportar', array_intersect_key($filters, array_flip(['q', 'status', 'metodo', 'de', 'ate'])))) ?>"><?= icon('download', 'h-4 w-4') ?>Exportar planilha</a>
  <?php endif; ?>
<?php $this->end(); ?>

<div class="mb-4 flex gap-1 overflow-x-auto scrollbar-none" role="tablist" aria-label="Situação">
  <?php foreach (OrdersController::TABS as $key => $label): ?>
    <a href="<?= e(url('/admin/pedidos', ['status' => $key])) ?>" role="tab" aria-selected="<?= $current === $key ? 'true' : 'false' ?>"
       class="whitespace-nowrap rounded-lg px-3 py-2 text-sm font-medium <?= $current === $key ? 'bg-ink text-white' : 'text-ink-soft hover:bg-white' ?>">
      <?= e($label) ?> <span class="ml-1 rounded-full px-1.5 text-xs <?= $current === $key ? 'bg-white/20' : 'bg-slate-200' ?>"><?= (int) ($counts[$key] ?? 0) ?></span>
    </a>
  <?php endforeach; ?>
</div>

<form method="get" action="/admin/pedidos" class="card mb-4 grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-6" role="search">
  <input type="hidden" name="status" value="<?= e($current) ?>">
  <div class="lg:col-span-2">
    <label class="label" for="q">Buscar</label>
    <input class="input input-sm" id="q" name="q" value="<?= e($f('q')) ?>" placeholder="Nº, nome, e-mail, CPF, telefone ou rastreio">
  </div>
  <div>
    <label class="label" for="metodo">Pagamento</label>
    <select class="input input-sm" id="metodo" name="metodo">
      <option value="">Todos</option>
      <?php foreach (['pix' => 'Pix (chave própria)', 'pix_mp' => 'Pix (Mercado Pago)', 'card_mp' => 'Cartão', 'boleto_mp' => 'Boleto', 'whatsapp' => 'WhatsApp'] as $k => $l): ?>
        <option value="<?= e($k) ?>" <?= $f('metodo') === $k ? 'selected' : '' ?>><?= e($l) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label class="label" for="de">De</label>
    <input class="input input-sm" type="date" id="de" name="de" value="<?= e($f('de')) ?>">
  </div>
  <div>
    <label class="label" for="ate">Até</label>
    <input class="input input-sm" type="date" id="ate" name="ate" value="<?= e($f('ate')) ?>">
  </div>
  <div class="flex items-end gap-2">
    <button class="btn btn-primary btn-sm flex-1"><?= icon('search', 'h-4 w-4') ?>Filtrar</button>
    <a class="btn btn-ghost btn-sm" href="/admin/pedidos" title="Limpar filtros"><?= icon('x', 'h-4 w-4') ?><span class="sr-only">Limpar filtros</span></a>
  </div>
</form>

<div class="card overflow-hidden">
  <?php if (!$orders): ?>
    <div class="px-6 py-14 text-center">
      <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-ink-muted"><?= icon('bag', 'h-6 w-6') ?></span>
      <p class="mt-3 font-semibold">Nenhum pedido encontrado</p>
      <p class="mt-1 text-sm text-ink-muted">Ajuste os filtros ou aguarde as primeiras vendas.</p>
    </div>
  <?php else: ?>
  <div class="overflow-x-auto">
    <table class="adm-table">
      <thead>
        <tr><th scope="col">Pedido</th><th scope="col">Cliente</th><th scope="col">Pagamento</th><th scope="col">Situação</th><th scope="col">Envio</th><th scope="col" class="text-right">Total</th></tr>
      </thead>
      <tbody>
      <?php foreach ($orders as $o): ?>
        <tr>
          <td class="whitespace-nowrap"><a class="font-semibold text-primary hover:underline" href="/admin/pedidos/<?= (int) $o['id'] ?>">#<?= (int) $o['number'] ?></a><div class="text-xs text-ink-muted"><?= e(dt($o['created_at'])) ?></div></td>
          <td class="max-w-[16rem]"><div class="truncate font-medium"><?= e($o['name']) ?></div><div class="truncate text-xs text-ink-muted"><?= e($o['email']) ?></div></td>
          <td class="whitespace-nowrap"><?= e(Orders::METHODS[$o['payment_method']] ?? $o['payment_method']) ?>
            <div class="text-xs text-ink-muted"><?= e(Orders::PAYMENT_STATUS[$o['payment_status']] ?? '') ?></div>
            <?php if ($o['customer_says_paid_at'] && $o['status'] === 'pending'): ?><span class="badge badge-yellow mt-1">cliente diz que pagou</span><?php endif; ?>
          </td>
          <td><span class="badge <?= e(Orders::STATUS_BADGE[$o['status']] ?? 'badge-gray') ?>"><?= e(Orders::statusLabel($o['status'])) ?></span></td>
          <td class="text-xs text-ink-muted"><?= (int) $o['requires_shipping'] ? e($o['shipping_method'] ?? '—') : 'Digital' ?><?php if ($o['tracking_code']): ?><div class="font-mono text-ink-soft"><?= e($o['tracking_code']) ?></div><?php endif; ?><div><?= plural((int) $o['items'], 'item', 'itens') ?></div></td>
          <td class="whitespace-nowrap text-right font-semibold tabular-nums"><?= e(money($o['total_cents'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="flex justify-end border-t border-slate-100 px-5 py-3 text-sm text-ink-muted">Pagos neste filtro: <strong class="ml-1 text-ink"><?= e(money($sum)) ?></strong></div>
  <?= $this->partial('admin/partials/pagination', ['p' => $pagination]) ?>
  <?php endif; ?>
</div>
