<?php
/** @var \Loja\Core\View $this @var array $s */
$this->layout('layouts/store', ['title' => 'Finalizar compra', 'noindex' => true, 'minimal' => true, 'events' => $events]);
$t = $s['totals'];
$o = static fn (string $k, string $d = '') => (string) old($k, $prefill[$k] ?? $d);
$ufs = \Loja\Core\Validator::UFS;
$methodInfo = [
    'pix' => ['Pix', 'Aprovação em minutos. Copie o código ou leia o QR Code.', 'pix'],
    'pix_mp' => ['Pix', 'Aprovação imediata e automática.', 'pix'],
    'card_mp' => ['Cartão de crédito', 'Parcele em até ' . (int) setting('installments_max') . 'x no ambiente seguro do Mercado Pago.', 'card'],
    'boleto_mp' => ['Boleto bancário', 'Compensação em até 3 dias úteis.', 'barcode'],
    'whatsapp' => ['Combinar pelo WhatsApp', 'Finalize o pagamento conversando com a loja.', 'whatsapp'],
];
$selectedMethod = $o('payment_method', (string) array_key_first($methods));
$pixPercent = (float) setting('pix_discount_percent');
?>
<div class="container-site pt-6">
  <div class="flex items-center justify-between">
    <h1 class="text-2xl font-extrabold sm:text-3xl">Finalizar compra</h1>
    <p class="hidden items-center gap-1 text-sm text-emerald-700 sm:flex"><?= icon('lock', 'h-4 w-4') ?> Ambiente seguro</p>
  </div>

  <?php if (!$methods): ?>
    <div class="mt-6 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">Os pagamentos ainda não foram configurados pela loja. <?= \Loja\Domain\Auth::check() ? 'Configure Pix ou Mercado Pago em Configurações → Pagamentos.' : 'Tente novamente mais tarde ou fale conosco.' ?></div>
  <?php endif; ?>

  <form action="/checkout" method="post" class="mt-6 grid gap-8 lg:grid-cols-[1fr_400px]" novalidate data-checkout
        data-subtotal="<?= (int) $t['subtotal'] ?>" data-discount="<?= (int) $t['discount'] ?>" data-free-coupon="<?= $t['free_shipping'] ? '1' : '0' ?>"
        data-pix-percent="<?= e((string) $pixPercent) ?>" data-requires-shipping="<?= $s['requires_shipping'] ? '1' : '0' ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="idempotency" value="<?= e($idempotency) ?>">
    <div class="space-y-6">
      <section class="card card-pad" aria-labelledby="s1">
        <h2 id="s1" class="flex items-center gap-3 text-lg font-bold"><span class="grid h-7 w-7 place-items-center rounded-full bg-primary text-sm text-white">1</span> Seus dados</h2>
        <div class="mt-5 grid gap-4 sm:grid-cols-2">
          <div class="sm:col-span-2">
            <label for="email" class="label">E-mail</label>
            <input id="email" name="email" type="email" required autocomplete="email" maxlength="190" value="<?= e($o('email')) ?>" class="input <?= has_error('email') ? 'is-invalid' : '' ?>" data-contact>
            <?= error_for('email') ?>
            <p class="help">Usamos este e-mail para a confirmação e o acompanhamento do pedido e, se a compra não for concluída, para lembrar você do carrinho.</p>
          </div>
          <div class="sm:col-span-2">
            <label for="name" class="label">Nome completo</label>
            <input id="name" name="name" required autocomplete="name" maxlength="120" value="<?= e($o('name')) ?>" class="input <?= has_error('name') ? 'is-invalid' : '' ?>" data-contact>
            <?= error_for('name') ?>
          </div>
          <div>
            <label for="phone" class="label">Celular / WhatsApp</label>
            <input id="phone" name="phone" type="tel" required autocomplete="tel-national" inputmode="tel" maxlength="16" value="<?= e($o('phone')) ?>" placeholder="(11) 98765-4321" class="input <?= has_error('phone') ? 'is-invalid' : '' ?>" data-phone-mask data-contact>
            <?= error_for('phone') ?>
          </div>
          <?php if ($requireCpf): ?>
          <div>
            <label for="cpf" class="label">CPF <span class="font-normal text-ink-muted">(para nota fiscal)</span></label>
            <input id="cpf" name="cpf" required inputmode="numeric" maxlength="14" value="<?= e($o('cpf')) ?>" placeholder="000.000.000-00" class="input <?= has_error('cpf') ? 'is-invalid' : '' ?>" data-cpf-mask>
            <?= error_for('cpf') ?>
          </div>
          <?php endif; ?>
        </div>
      </section>

      <?php if ($s['requires_shipping']): ?>
      <section class="card card-pad" aria-labelledby="s2">
        <h2 id="s2" class="flex items-center gap-3 text-lg font-bold"><span class="grid h-7 w-7 place-items-center rounded-full bg-primary text-sm text-white">2</span> Entrega</h2>
        <div class="mt-5 grid gap-4 sm:grid-cols-6">
          <div class="sm:col-span-2">
            <label for="cep" class="label">CEP</label>
            <input id="cep" name="cep" required inputmode="numeric" autocomplete="postal-code" maxlength="9" value="<?= e($o('cep')) ?>" placeholder="00000-000" class="input <?= has_error('cep') ? 'is-invalid' : '' ?>" data-cep-mask data-checkout-cep>
            <?= error_for('cep') ?>
          </div>
          <div class="flex items-end sm:col-span-4"><p class="pb-3 text-xs text-ink-muted" data-cep-status></p></div>
          <div class="sm:col-span-4">
            <label for="street" class="label">Endereço</label>
            <input id="street" name="street" required autocomplete="address-line1" maxlength="160" value="<?= e($o('street')) ?>" class="input <?= has_error('street') ? 'is-invalid' : '' ?>">
            <?= error_for('street') ?>
          </div>
          <div class="sm:col-span-2">
            <label for="number" class="label">Número</label>
            <input id="number" name="number" required maxlength="20" value="<?= e($o('number')) ?>" class="input <?= has_error('number') ? 'is-invalid' : '' ?>">
            <?= error_for('number') ?>
          </div>
          <div class="sm:col-span-3">
            <label for="complement" class="label">Complemento <span class="font-normal text-ink-muted">(opcional)</span></label>
            <input id="complement" name="complement" autocomplete="address-line2" maxlength="80" value="<?= e($o('complement')) ?>" class="input">
          </div>
          <div class="sm:col-span-3">
            <label for="district" class="label">Bairro</label>
            <input id="district" name="district" required maxlength="80" value="<?= e($o('district')) ?>" class="input <?= has_error('district') ? 'is-invalid' : '' ?>">
            <?= error_for('district') ?>
          </div>
          <div class="sm:col-span-4">
            <label for="city" class="label">Cidade</label>
            <input id="city" name="city" required autocomplete="address-level2" maxlength="80" value="<?= e($o('city')) ?>" class="input <?= has_error('city') ? 'is-invalid' : '' ?>">
            <?= error_for('city') ?>
          </div>
          <div class="sm:col-span-2">
            <label for="uf" class="label">Estado</label>
            <select id="uf" name="uf" required autocomplete="address-level1" class="input <?= has_error('uf') ? 'is-invalid' : '' ?>">
              <option value="">UF</option>
              <?php foreach ($ufs as $uf): ?><option <?= $o('uf') === $uf ? 'selected' : '' ?>><?= $uf ?></option><?php endforeach; ?>
            </select>
            <?= error_for('uf') ?>
          </div>
        </div>
        <fieldset class="mt-6">
          <legend class="label">Forma de entrega</legend>
          <div class="space-y-2" data-shipping-options data-selected="<?= e($o('shipping_option')) ?>">
            <p class="rounded-xl border border-dashed border-slate-300 px-4 py-3 text-sm text-ink-muted">Informe o CEP para ver as opções de entrega.</p>
          </div>
          <?= error_for('shipping_option') ?>
        </fieldset>
      </section>
      <?php endif; ?>

      <section class="card card-pad" aria-labelledby="s3">
        <h2 id="s3" class="flex items-center gap-3 text-lg font-bold"><span class="grid h-7 w-7 place-items-center rounded-full bg-primary text-sm text-white"><?= $s['requires_shipping'] ? 3 : 2 ?></span> Pagamento</h2>
        <fieldset class="mt-5 space-y-3">
          <legend class="sr-only">Forma de pagamento</legend>
          <?php foreach ($methods as $key => $label): [$mTitle, $mDesc, $mIcon] = $methodInfo[$key]; ?>
            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4 transition hover:border-primary has-[:checked]:border-primary has-[:checked]:bg-primary/5">
              <input type="radio" name="payment_method" value="<?= e($key) ?>" class="radio mt-1" <?= $selectedMethod === $key ? 'checked' : '' ?> data-payment>
              <span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-slate-100 text-primary"><?= icon($mIcon) ?></span>
              <span class="flex-1">
                <span class="flex flex-wrap items-center gap-2 font-semibold"><?= e($mTitle) ?>
                  <?php if (in_array($key, ['pix', 'pix_mp'], true) && $pixPercent > 0): ?><span class="badge badge-green"><?= e(rtrim(rtrim(number_format($pixPercent, 1, ',', ''), '0'), ',')) ?>% OFF</span><?php endif; ?>
                </span>
                <span class="mt-0.5 block text-sm text-ink-muted"><?= e($mDesc) ?></span>
              </span>
            </label>
          <?php endforeach; ?>
          <?= error_for('payment_method') ?>
        </fieldset>
        <details class="mt-5 text-sm">
          <summary class="cursor-pointer font-medium text-ink-soft">Adicionar observação ao pedido</summary>
          <textarea name="note" rows="3" maxlength="500" class="input mt-2" placeholder="Ex.: ponto de referência, horário para entrega"><?= e($o('note')) ?></textarea>
        </details>
        <label class="mt-5 flex items-start gap-3 text-sm">
          <input type="checkbox" name="accepts_marketing" value="1" class="checkbox mt-0.5" <?= old('accepts_marketing') ? 'checked' : '' ?>>
          <span>Quero receber novidades e ofertas por e-mail (opcional).</span>
        </label>
      </section>
    </div>

    <aside class="lg:sticky lg:top-6 lg:self-start">
      <div class="card card-pad">
        <h2 class="text-lg font-bold">Seu pedido</h2>
        <ul class="mt-4 max-h-72 space-y-3 overflow-y-auto pr-1">
          <?php foreach ($s['lines'] as $l): if (!$l['available']) { continue; } ?>
            <li class="flex items-center gap-3 text-sm">
              <span class="relative h-14 w-14 shrink-0 overflow-hidden rounded-lg bg-slate-100">
                <?php if ($l['image']): ?><img src="<?= e(img_url($l['image'], 400)) ?>" alt="" class="h-full w-full object-cover"><?php endif; ?>
                <span class="absolute -right-1 -top-1 grid h-5 min-w-[1.25rem] place-items-center rounded-full bg-ink px-1 text-[11px] font-bold text-white"><?= (int) $l['quantity'] ?></span>
              </span>
              <span class="min-w-0 flex-1"><span class="line-clamp-2"><?= e($l['name']) ?></span><?php if ((int) $l['has_variants']): ?><span class="text-xs text-ink-muted"><?= e($l['variant_title']) ?></span><?php endif; ?></span>
              <span class="font-medium"><?= e(money($l['line_total_cents'])) ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
        <a href="/carrinho" class="mt-3 inline-block text-xs text-ink-muted underline">Editar carrinho<?= $s['coupon_code'] ? '' : ' ou aplicar cupom' ?></a>
        <dl class="mt-4 space-y-2 border-t pt-4 text-sm">
          <div class="flex justify-between"><dt class="text-ink-soft">Subtotal</dt><dd><?= e(money($t['subtotal'])) ?></dd></div>
          <?php if ($t['discount'] > 0): ?><div class="flex justify-between text-emerald-700"><dt>Cupom <?= e((string) $s['coupon_code']) ?></dt><dd>-<?= e(money($t['discount'])) ?></dd></div><?php endif; ?>
          <?php if ($s['requires_shipping']): ?><div class="flex justify-between"><dt class="text-ink-soft">Frete</dt><dd data-sum-shipping class="text-ink-muted">—</dd></div><?php endif; ?>
          <div class="hidden justify-between text-emerald-700" data-sum-pix-row><dt>Desconto Pix</dt><dd data-sum-pix></dd></div>
          <div class="flex items-baseline justify-between border-t pt-3"><dt class="text-base font-bold">Total</dt><dd class="text-2xl font-extrabold" data-sum-total><?= e(money($t['subtotal'] - $t['discount'])) ?></dd></div>
          <p class="hidden text-right text-xs text-ink-muted" data-sum-installments></p>
        </dl>
        <button type="submit" class="btn btn-buy btn-lg mt-5 w-full" data-place-order <?= $methods ? '' : 'disabled' ?>><?= icon('lock', 'h-5 w-5') ?> <span>Finalizar pedido</span></button>
        <p class="mt-3 text-center text-xs leading-5 text-ink-muted">Ao finalizar, você concorda com os <a href="/pagina/termos-de-uso" class="underline" target="_blank">termos de uso</a> e a <a href="/pagina/politica-de-privacidade" class="underline" target="_blank">política de privacidade</a>.</p>
        <div class="mt-4 flex items-center justify-center gap-4 border-t pt-4 text-xs text-ink-muted">
          <span class="flex items-center gap-1"><?= icon('shield', 'h-4 w-4') ?> Dados protegidos</span>
          <span class="flex items-center gap-1"><?= icon('refresh', 'h-4 w-4') ?> Troca em <?= (int) setting('return_days') ?> dias</span>
        </div>
      </div>
    </aside>
  </form>
</div>
