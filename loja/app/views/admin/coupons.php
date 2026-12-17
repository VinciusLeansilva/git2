<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\Auth;
use Loja\Domain\Coupons;

$this->layout('layouts/admin');
$canEdit = Auth::can('manager');
$v = static fn (string $k, mixed $d = '') => old($k, $edit[$k] ?? $d);
$type = (string) $v('type', 'percent');
$valueField = old('value', $edit ? ($edit['type'] === 'fixed' ? money((int) $edit['value']) : (string) $edit['value']) : '');
$valueField = str_replace('R$ ', '', (string) $valueField);
$dtLocal = static fn (?string $d): string => $d ? date('Y-m-d\TH:i', (int) strtotime($d)) : '';
$now = time();
?>
<div class="grid gap-6 xl:grid-cols-5">
  <section class="card overflow-hidden xl:col-span-3" aria-labelledby="list-title">
    <h2 id="list-title" class="px-5 pt-4 font-semibold">Cupons</h2>
    <?php if (!$coupons): ?>
      <p class="px-5 py-6 text-sm text-ink-muted">Nenhum cupom criado. Cupons de primeira compra e de carrinho abandonado aumentam a conversão.</p>
    <?php else: ?>
    <div class="overflow-x-auto">
      <table class="adm-table mt-2">
        <thead><tr><th scope="col">Código</th><th scope="col">Desconto</th><th scope="col" class="text-right">Usos</th><th scope="col" class="text-right">Vendas</th><th scope="col">Situação</th><th scope="col"><span class="sr-only">Ações</span></th></tr></thead>
        <tbody>
        <?php foreach ($coupons as $c): ?>
          <?php
            $expired = $c['ends_at'] && strtotime((string) $c['ends_at']) < $now;
            $scheduled = $c['starts_at'] && strtotime((string) $c['starts_at']) > $now;
            $exhausted = $c['max_uses'] !== null && (int) $c['uses_count'] >= (int) $c['max_uses'];
            [$label, $badge] = !(int) $c['active'] ? ['Inativo', 'badge-gray'] : ($expired ? ['Expirado', 'badge-gray'] : ($exhausted ? ['Esgotado', 'badge-gray'] : ($scheduled ? ['Agendado', 'badge-blue'] : ['Ativo', 'badge-green'])));
          ?>
          <tr>
            <td><span class="font-mono font-semibold"><?= e($c['code']) ?></span><?php if ($c['description']): ?><div class="text-xs text-ink-muted"><?= e($c['description']) ?></div><?php endif; ?></td>
            <td class="text-sm"><?= e(Coupons::describe($c)) ?></td>
            <td class="text-right tabular-nums"><?= (int) $c['uses_count'] ?><?= $c['max_uses'] !== null ? '/' . (int) $c['max_uses'] : '' ?></td>
            <td class="whitespace-nowrap text-right tabular-nums"><?= e(money((int) $c['revenue'])) ?><div class="text-xs text-ink-muted">− <?= e(money((int) $c['discount_given'])) ?></div></td>
            <td><span class="badge <?= $badge ?>"><?= $label ?></span><?php if ($c['ends_at'] && !$expired): ?><div class="mt-1 text-xs text-ink-muted">até <?= e(dt($c['ends_at'], 'd/m/Y H:i')) ?></div><?php endif; ?></td>
            <td class="whitespace-nowrap text-right">
              <?php if ($canEdit): ?>
                <a class="btn btn-ghost btn-sm" href="/admin/cupons?editar=<?= (int) $c['id'] ?>">Editar</a>
                <form method="post" action="/admin/cupons/<?= (int) $c['id'] ?>/excluir" class="inline" data-confirm="Excluir o cupom <?= e($c['code']) ?>?"><?= csrf_field() ?><button class="btn btn-ghost btn-sm text-rose-700" aria-label="Excluir <?= e($c['code']) ?>"><?= icon('trash', 'h-4 w-4') ?></button></form>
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
      <h2 id="form-title" class="font-semibold"><?= $edit ? 'Editar cupom' : 'Novo cupom' ?></h2>
      <?php if ($edit): ?><a class="text-sm text-primary hover:underline" href="/admin/cupons">+ Novo</a><?php endif; ?>
    </div>
    <form method="post" action="/admin/cupons" class="mt-4 space-y-4" data-coupon-form>
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <div>
        <label class="label" for="code">Código</label>
        <div class="flex gap-2">
          <input class="input input-sm font-mono uppercase" id="code" name="code" value="<?= e($v('code')) ?>" maxlength="40" required placeholder="BEMVINDO10">
          <button type="button" class="btn btn-outline btn-sm" data-random-code="code">Gerar</button>
        </div>
        <?= error_for('code') ?>
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="label" for="type">Tipo</label>
          <select class="input input-sm" id="type" name="type" data-coupon-type>
            <?php foreach (Coupons::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div data-coupon-value class="<?= $type === 'free_shipping' ? 'invisible' : '' ?>">
          <label class="label" for="value"><span data-coupon-value-label><?= $type === 'fixed' ? 'Valor (R$)' : 'Percentual (%)' ?></span></label>
          <input class="input input-sm" id="value" name="value" value="<?= e($valueField) ?>" inputmode="decimal">
          <?= error_for('value') ?>
        </div>
      </div>
      <div>
        <label class="label" for="description">Descrição interna</label>
        <input class="input input-sm" id="description" name="description" value="<?= e($v('description')) ?>" maxlength="200" placeholder="Ex.: campanha Instagram dezembro">
      </div>
      <div class="grid grid-cols-2 gap-3">
        <div><label class="label" for="min_subtotal">Pedido mínimo (R$)</label><input class="input input-sm" id="min_subtotal" name="min_subtotal" value="<?= e(old('min_subtotal', $edit && (int) $edit['min_subtotal_cents'] > 0 ? money((int) $edit['min_subtotal_cents'], false) : '')) ?>" inputmode="decimal" placeholder="sem mínimo"></div>
        <div><label class="label" for="max_uses">Limite total de usos</label><input class="input input-sm" type="number" min="1" id="max_uses" name="max_uses" value="<?= e($v('max_uses')) ?>" placeholder="ilimitado"></div>
        <div><label class="label" for="per_customer_limit">Usos por cliente</label><input class="input input-sm" type="number" min="1" id="per_customer_limit" name="per_customer_limit" value="<?= e($v('per_customer_limit')) ?>" placeholder="ilimitado"></div>
        <div class="flex items-end"><label class="flex items-center gap-2 pb-2 text-sm"><input class="checkbox" type="checkbox" name="first_purchase_only" value="1" <?= $v('first_purchase_only') ? 'checked' : '' ?>>Só primeira compra</label></div>
        <div><label class="label" for="starts_at">Começa em</label><input class="input input-sm" type="datetime-local" id="starts_at" name="starts_at" value="<?= e(old('starts_at', $dtLocal($edit['starts_at'] ?? null))) ?>"><?= error_for('starts_at') ?></div>
        <div><label class="label" for="ends_at">Termina em</label><input class="input input-sm" type="datetime-local" id="ends_at" name="ends_at" value="<?= e(old('ends_at', $dtLocal($edit['ends_at'] ?? null))) ?>"><?= error_for('ends_at') ?></div>
      </div>
      <label class="flex items-center gap-2 text-sm"><input class="checkbox" type="checkbox" name="active" value="1" <?= $v('active', 1) ? 'checked' : '' ?>>Ativo</label>
      <button class="btn btn-primary btn-sm w-full">Salvar cupom</button>
      <p class="help">Use o cupom em <a class="link" href="/admin/configuracoes#marketing">Configurações › Marketing</a> para oferecer na newsletter e nos lembretes de carrinho abandonado.</p>
    </form>
  </section>
  <?php endif; ?>
</div>
