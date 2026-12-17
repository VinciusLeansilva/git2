<?php
/** @var \Loja\Core\View $this @var array $s */
$this->layout('layouts/store', ['title' => 'Carrinho', 'noindex' => true]);
$t = $s['totals'];
?>
<div class="container-site pt-6">
  <h1 class="text-2xl font-extrabold sm:text-3xl">Seu carrinho</h1>
  <?php if (!$s['lines']): ?>
    <div class="card card-pad mt-6 text-center">
      <div class="mx-auto grid h-16 w-16 place-items-center rounded-full bg-slate-100 text-slate-400"><?= icon('bag', 'h-8 w-8') ?></div>
      <p class="mt-4 text-lg font-semibold">Seu carrinho está vazio</p>
      <p class="mt-1 text-ink-muted">Que tal dar uma olhada nos nossos produtos?</p>
      <a href="/produtos" class="btn btn-primary mt-6">Ver produtos</a>
    </div>
  <?php else: ?>
  <div class="mt-6 grid gap-8 lg:grid-cols-[1fr_380px]">
    <div class="space-y-4">
      <?php if ($s['requires_shipping'] && $s['free_shipping_above'] > 0): ?>
        <div class="card px-5 py-4 text-sm">
          <?php if ($s['free_shipping_missing'] > 0): ?>
            <p>Faltam <strong><?= e(money($s['free_shipping_missing'])) ?></strong> para você ganhar <strong class="text-emerald-700">frete grátis</strong>.</p>
          <?php else: ?>
            <p class="font-semibold text-emerald-700">🎉 Você ganhou frete grátis!</p>
          <?php endif; ?>
          <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-accent transition-all" style="width: <?= (int) $s['free_shipping_progress'] ?>%"></div></div>
        </div>
      <?php endif; ?>
      <?php if ($s['has_issues']): ?>
        <div class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">Alguns itens ficaram indisponíveis ou com estoque menor. Ajuste o carrinho antes de finalizar.</div>
      <?php endif; ?>
      <ul class="card divide-y divide-slate-100">
        <?php foreach ($s['lines'] as $l): ?>
          <li class="flex gap-4 p-4 sm:p-5">
            <a href="/produto/<?= e($l['slug']) ?>" class="h-20 w-20 shrink-0 overflow-hidden rounded-xl bg-slate-100 sm:h-24 sm:w-24">
              <?php if ($l['image']): ?><img src="<?= e(img_url($l['image'], 400)) ?>" alt="" class="h-full w-full object-cover" loading="lazy"><?php endif; ?>
            </a>
            <div class="flex min-w-0 flex-1 flex-col">
              <div class="flex justify-between gap-3">
                <div class="min-w-0">
                  <a href="/produto/<?= e($l['slug']) ?>" class="line-clamp-2 font-medium hover:text-primary"><?= e($l['name']) ?></a>
                  <?php if ((int) $l['has_variants']): ?><p class="text-sm text-ink-muted"><?= e($l['variant_title']) ?></p><?php endif; ?>
                  <?php if (!$l['available']): ?><p class="mt-1 text-sm font-medium text-rose-600">Indisponível — remova para continuar</p>
                  <?php elseif ($l['stock_issue']): ?><p class="mt-1 text-sm font-medium text-amber-700">Só temos <?= (int) $l['max_qty'] ?> em estoque</p><?php endif; ?>
                </div>
                <p class="shrink-0 font-semibold"><?= e(money($l['line_total_cents'])) ?></p>
              </div>
              <div class="mt-auto flex items-center justify-between pt-3">
                <form action="/carrinho/atualizar" method="post" class="flex items-center rounded-lg border border-slate-300" data-cart-qty-form>
                  <?= csrf_field() ?>
                  <input type="hidden" name="variant_id" value="<?= (int) $l['variant_id'] ?>">
                  <button type="submit" name="quantity" value="<?= max(0, $l['quantity'] - 1) ?>" class="grid h-9 w-9 place-items-center" aria-label="Diminuir"><?= icon('minus', 'h-4 w-4') ?></button>
                  <span class="w-8 text-center text-sm font-semibold" aria-label="Quantidade"><?= (int) $l['quantity'] ?></span>
                  <button type="submit" name="quantity" value="<?= min($l['max_qty'], $l['quantity'] + 1) ?>" class="grid h-9 w-9 place-items-center disabled:opacity-40" aria-label="Aumentar" <?= $l['quantity'] >= $l['max_qty'] ? 'disabled' : '' ?>><?= icon('plus', 'h-4 w-4') ?></button>
                </form>
                <form action="/carrinho/remover" method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="variant_id" value="<?= (int) $l['variant_id'] ?>">
                  <button type="submit" class="flex items-center gap-1 text-sm text-ink-muted hover:text-rose-600"><?= icon('trash', 'h-4 w-4') ?> Remover</button>
                </form>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
      <a href="/produtos" class="link inline-flex items-center gap-1 text-sm"><?= icon('chevron-left', 'h-4 w-4') ?> Continuar comprando</a>
    </div>

    <aside class="space-y-4 lg:sticky lg:top-28 lg:self-start">
      <div class="card card-pad">
        <h2 class="text-lg font-bold">Resumo</h2>
        <form action="/carrinho/cupom" method="post" class="mt-4">
          <?= csrf_field() ?>
          <?php if ($s['coupon_code']): ?>
            <div class="flex items-center justify-between rounded-xl border border-dashed <?= $s['coupon'] ? 'border-emerald-400 bg-emerald-50' : 'border-rose-300 bg-rose-50' ?> px-3 py-2 text-sm">
              <span><?= icon('tag', 'inline h-4 w-4') ?> <strong><?= e($s['coupon_code']) ?></strong><?= $s['coupon'] ? ' — ' . e(\Loja\Domain\Coupons::describe($s['coupon'])) : '' ?></span>
              <button formaction="/carrinho/cupom/remover" class="text-xs font-semibold text-ink-muted hover:text-rose-600">Remover</button>
            </div>
            <?php if ($s['coupon_error']): ?><p class="field-error"><?= e($s['coupon_error']) ?></p><?php endif; ?>
          <?php else: ?>
            <label for="coupon" class="label">Cupom de desconto</label>
            <div class="flex gap-2"><input id="coupon" name="code" maxlength="40" class="input input-sm uppercase" placeholder="Digite o cupom"><button class="btn btn-outline btn-sm">Aplicar</button></div>
          <?php endif; ?>
        </form>
        <dl class="mt-5 space-y-2 text-sm">
          <div class="flex justify-between"><dt class="text-ink-soft">Subtotal (<?= e(plural($s['count'], 'item', 'itens')) ?>)</dt><dd><?= e(money($t['subtotal'])) ?></dd></div>
          <?php if ($t['discount'] > 0): ?><div class="flex justify-between text-emerald-700"><dt>Desconto do cupom</dt><dd>-<?= e(money($t['discount'])) ?></dd></div><?php endif; ?>
          <?php if ($s['requires_shipping']): ?><div class="flex justify-between"><dt class="text-ink-soft">Frete</dt><dd class="text-ink-muted"><?= $s['coupon'] && $s['coupon']['type'] === 'free_shipping' ? '<span class="font-semibold text-emerald-700">Grátis</span>' : 'calculado no checkout' ?></dd></div><?php endif; ?>
          <div class="flex justify-between border-t pt-3 text-base font-bold"><dt>Total</dt><dd><?= e(money($t['total'])) ?></dd></div>
          <?php if ($s['pix_percent'] > 0 && $s['pix_total'] < $t['total']): ?><div class="flex justify-between font-semibold text-emerald-700"><dt>No Pix</dt><dd><?= e(money($s['pix_total'])) ?></dd></div><?php endif; ?>
        </dl>
        <a href="/checkout" class="btn btn-buy btn-lg mt-5 w-full <?= $s['has_issues'] ? 'pointer-events-none opacity-50' : '' ?>" <?= $s['has_issues'] ? 'aria-disabled="true"' : '' ?>><?= icon('lock', 'h-5 w-5') ?> Finalizar compra</a>
        <p class="mt-3 flex items-center justify-center gap-1 text-xs text-ink-muted"><?= icon('shield', 'h-4 w-4') ?> Pagamento 100% seguro</p>
      </div>
    </aside>
  </div>
  <?php if ($crossSell): ?>
    <section class="mt-14">
      <h2 class="mb-5 text-xl font-bold sm:text-2xl">Aproveite e leve também</h2>
      <?= $this->partial('partials/product-grid', ['products' => $crossSell]) ?>
    </section>
  <?php endif; ?>
  <?php endif; ?>
</div>
