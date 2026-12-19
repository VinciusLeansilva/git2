<?php
/** @var \Loja\Core\View $this @var array $o */
use Loja\Domain\Orders;

$this->layout('layouts/store', ['title' => 'Pedido #' . $o['number'], 'noindex' => true, 'events' => $events]);
$pending = $o['status'] === 'pending';
$paid = $o['payment_status'] === 'approved';
$isPix = in_array($o['payment_method'], ['pix', 'pix_mp'], true);
$expiresTs = $o['pix_expires_at'] ? strtotime((string) $o['pix_expires_at']) : null;
$timeline = Orders::timeline($o);
$firstName = explode(' ', trim((string) $o['name']))[0];
?>
<div class="container-site max-w-4xl pt-8" data-order data-token="<?= e($o['token']) ?>" data-status="<?= e($o['status']) ?>" data-payment-status="<?= e($o['payment_status']) ?>" data-poll="<?= $pending && in_array($o['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp', 'pix'], true) ? '1' : '0' ?>">
  <div class="text-center">
    <?php if ($paid): ?>
      <div class="mx-auto grid h-16 w-16 place-items-center rounded-full bg-emerald-100 text-emerald-600"><?= icon('check', 'h-8 w-8') ?></div>
      <h1 class="mt-4 text-2xl font-extrabold sm:text-3xl">Pagamento aprovado, <?= e($firstName) ?>!</h1>
      <p class="mt-2 text-ink-muted">Pedido <strong>#<?= (int) $o['number'] ?></strong> · <?= e(Orders::statusLabel((string) $o['status'])) ?></p>
    <?php elseif ($pending): ?>
      <div class="mx-auto grid h-16 w-16 place-items-center rounded-full bg-amber-100 text-amber-600"><?= icon('clock', 'h-8 w-8') ?></div>
      <h1 class="mt-4 text-2xl font-extrabold sm:text-3xl">Pedido #<?= (int) $o['number'] ?> recebido!</h1>
      <p class="mt-2 text-ink-muted"><?= $o['payment_method'] === 'whatsapp' ? 'Agora é só combinar o pagamento com a gente pelo WhatsApp.' : 'Falta só o pagamento para confirmarmos seu pedido.' ?></p>
    <?php else: ?>
      <div class="mx-auto grid h-16 w-16 place-items-center rounded-full bg-slate-100 text-slate-500"><?= icon('x', 'h-8 w-8') ?></div>
      <h1 class="mt-4 text-2xl font-extrabold sm:text-3xl">Pedido #<?= (int) $o['number'] ?> <?= $o['status'] === 'refunded' ? 'reembolsado' : 'cancelado' ?></h1>
      <?php if ($o['cancel_reason']): ?><p class="mt-2 text-ink-muted">Motivo: <?= e($o['cancel_reason']) ?></p><?php endif; ?>
      <div class="mt-5 flex flex-wrap justify-center gap-3">
        <?php if ($o['status'] === 'canceled'): ?><form action="/pedido/<?= e($o['token']) ?>/pagar" method="post"><?= csrf_field() ?><button class="btn btn-buy"><?= icon('refresh', 'h-5 w-5') ?> Comprar novamente</button></form><?php endif; ?>
        <a href="/produtos" class="btn btn-outline">Voltar à loja</a>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($pending && $isPix && $o['pix_payload']): ?>
  <section class="card card-pad mx-auto mt-8 max-w-xl text-center" aria-labelledby="pix-title">
    <h2 id="pix-title" class="text-lg font-bold">Pague com Pix</h2>
    <p class="mt-1 text-3xl font-extrabold text-ink"><?= e(money((int) $o['total_cents'])) ?></p>
    <?php if ($expiresTs): ?><p class="mt-1 text-sm text-ink-muted">Pague até <?= e(date('d/m/Y \à\s H:i', $expiresTs)) ?> <span class="font-semibold text-amber-700" data-countdown="<?= $expiresTs ?>"></span></p><?php endif; ?>
    <?php if ($o['pix_qr_image']): ?><img src="<?= e($o['pix_qr_image']) ?>" alt="QR Code Pix do pedido <?= (int) $o['number'] ?>" class="mx-auto mt-5 h-56 w-56 rounded-xl border border-slate-200 bg-white p-2" width="224" height="224"><?php endif; ?>
    <p class="mt-5 text-sm font-medium">Pix Copia e Cola</p>
    <div class="mt-2 flex gap-2">
      <label for="pix-code" class="sr-only">Código Pix</label>
      <input id="pix-code" readonly value="<?= e($o['pix_payload']) ?>" class="input input-sm font-mono text-xs" data-copy-source>
      <button type="button" class="btn btn-primary btn-sm shrink-0" data-copy><?= icon('copy', 'h-4 w-4') ?> Copiar</button>
    </div>
    <ol class="mt-5 space-y-1 text-left text-sm text-ink-soft">
      <li>1. Abra o app do seu banco e escolha <strong>Pix → Pix Copia e Cola</strong> (ou leia o QR Code).</li>
      <li>2. Cole o código e confira o valor de <strong><?= e(money((int) $o['total_cents'])) ?></strong>.</li>
      <li>3. <?= $o['payment_method'] === 'pix_mp' ? 'Pronto! A confirmação é automática e esta página atualiza sozinha.' : 'Depois de pagar, toque em "Já paguei" para avisarmos a loja.' ?></li>
    </ol>
    <?php if ($o['payment_method'] === 'pix'): ?>
      <?php if ($o['customer_says_paid_at']): ?>
        <p class="mt-5 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800">Recebemos seu aviso! Assim que o pagamento for conferido você recebe a confirmação por e-mail.</p>
      <?php else: ?>
        <form action="/pedido/<?= e($o['token']) ?>/ja-paguei" method="post" class="mt-5"><?= csrf_field() ?><button class="btn btn-buy w-full"><?= icon('check', 'h-5 w-5') ?> Já paguei</button></form>
      <?php endif; ?>
    <?php else: ?>
      <p class="mt-5 flex items-center justify-center gap-2 text-sm text-ink-muted"><span class="h-2 w-2 animate-pulse rounded-full bg-amber-500"></span> Aguardando confirmação do pagamento…</p>
    <?php endif; ?>
  </section>
  <?php elseif ($pending && $o['payment_method'] === 'pix_mp'): ?>
  <section class="card card-pad mx-auto mt-8 max-w-xl text-center">
    <p class="text-sm text-ink-muted">Não conseguimos gerar o Pix agora.</p>
    <form action="/pedido/<?= e($o['token']) ?>/pagar" method="post" class="mt-4"><?= csrf_field() ?><button class="btn btn-buy">Gerar Pix novamente</button></form>
  </section>
  <?php elseif ($pending && in_array($o['payment_method'], ['card_mp', 'boleto_mp'], true)): ?>
  <section class="card card-pad mx-auto mt-8 max-w-xl text-center">
    <?php if ($o['payment_status'] === 'in_process'): ?>
      <p class="font-semibold">Pagamento em análise</p>
      <p class="mt-1 text-sm text-ink-muted">O Mercado Pago está analisando seu pagamento. Você receberá um e-mail assim que for aprovado.</p>
    <?php else: ?>
      <?php if ($o['payment_status'] === 'rejected'): ?><p class="mb-3 rounded-xl bg-rose-50 px-4 py-3 text-sm text-rose-800">O pagamento não foi aprovado. Tente outro cartão ou forma de pagamento.</p><?php endif; ?>
      <p class="text-sm text-ink-muted"><?= $o['payment_method'] === 'boleto_mp' ? 'Gere e pague o boleto no ambiente seguro do Mercado Pago.' : 'Conclua o pagamento com cartão no ambiente seguro do Mercado Pago.' ?></p>
      <form action="/pedido/<?= e($o['token']) ?>/pagar" method="post" class="mt-4"><?= csrf_field() ?><button class="btn btn-buy btn-lg"><?= icon('lock', 'h-5 w-5') ?> <?= $o['payment_method'] === 'boleto_mp' ? 'Ver boleto' : 'Pagar agora' ?> · <?= e(money((int) $o['total_cents'])) ?></button></form>
    <?php endif; ?>
  </section>
  <?php elseif ($pending && $o['payment_method'] === 'whatsapp' && $o['payment_url']): ?>
  <section class="card card-pad mx-auto mt-8 max-w-xl text-center">
    <a href="<?= e($o['payment_url']) ?>" target="_blank" rel="noopener" class="btn btn-whatsapp btn-lg"><?= icon('whatsapp') ?> Abrir conversa no WhatsApp</a>
    <p class="mt-3 text-sm text-ink-muted">A mensagem já vai com os itens do seu pedido.</p>
  </section>
  <?php endif; ?>

  <?php if ($downloads): ?>
  <section class="card card-pad mt-8" aria-labelledby="dl-title">
    <h2 id="dl-title" class="text-lg font-bold">Seus downloads</h2>
    <ul class="mt-4 divide-y divide-slate-100">
      <?php foreach ($downloads as $d): $left = max(0, (int) $d['max_downloads'] - (int) $d['download_count']); $expired = strtotime((string) $d['expires_at']) < time(); ?>
        <li class="flex flex-wrap items-center justify-between gap-3 py-3">
          <div><p class="font-medium"><?= e($d['original_name']) ?></p><p class="text-xs text-ink-muted"><?= $expired ? 'Link expirado' : e(plural($left, 'download restante', 'downloads restantes')) . ' · válido até ' . e(dt($d['expires_at'], 'd/m/Y')) ?></p></div>
          <?php if (!$expired && $left > 0): ?><a href="/download/<?= e($d['token']) ?>" class="btn btn-primary btn-sm"><?= icon('download', 'h-4 w-4') ?> Baixar</a><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <?php if (!$timeline['canceled']): ?>
  <section class="card card-pad mt-8" aria-label="Andamento do pedido">
    <ol class="grid gap-4 sm:grid-flow-col sm:auto-cols-fr">
      <?php foreach ($timeline['steps'] as $step): ?>
        <li class="flex items-center gap-3 sm:flex-col sm:text-center">
          <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full <?= $step['done'] ? 'bg-emerald-500 text-white' : 'bg-slate-100 text-slate-400' ?>"><?= $step['done'] ? icon('check', 'h-5 w-5') : icon('clock', 'h-5 w-5') ?></span>
          <span><span class="block text-sm font-semibold <?= $step['done'] ? '' : 'text-ink-muted' ?>"><?= e($step['label']) ?></span><?php if ($step['at']): ?><span class="block text-xs text-ink-muted"><?= e(dt($step['at'], 'd/m H:i')) ?></span><?php endif; ?></span>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($o['tracking_code']): ?>
      <div class="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-slate-50 px-4 py-3 text-sm">
        <span>Código de rastreio<?= $o['carrier'] ? ' (' . e($o['carrier']) . ')' : '' ?>: <strong class="font-mono"><?= e($o['tracking_code']) ?></strong></span>
        <?php if ($o['tracking_url']): ?><a href="<?= e($o['tracking_url']) ?>" target="_blank" rel="noopener" class="btn btn-outline btn-sm">Rastrear <?= icon('external', 'h-4 w-4') ?></a><?php endif; ?>
      </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <div class="mt-8 grid gap-6 md:grid-cols-2">
    <section class="card card-pad" aria-labelledby="items-title">
      <h2 id="items-title" class="text-lg font-bold">Itens</h2>
      <ul class="mt-4 space-y-3">
        <?php foreach ($items as $i): ?>
          <li class="flex items-center gap-3 text-sm">
            <span class="h-12 w-12 shrink-0 overflow-hidden rounded-lg bg-slate-100"><?php if ($i['image']): ?><img src="<?= e(img_url($i['image'], 400)) ?>" alt="" class="h-full w-full object-cover"><?php endif; ?></span>
            <span class="min-w-0 flex-1"><span class="line-clamp-1"><?= (int) $i['quantity'] ?>× <?= e($i['name']) ?></span><?php if ($i['variant_title']): ?><span class="text-xs text-ink-muted"><?= e($i['variant_title']) ?></span><?php endif; ?></span>
            <span class="font-medium"><?= e(money((int) $i['total_cents'])) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
      <dl class="mt-4 space-y-1.5 border-t pt-4 text-sm">
        <div class="flex justify-between"><dt class="text-ink-soft">Subtotal</dt><dd><?= e(money((int) $o['subtotal_cents'])) ?></dd></div>
        <?php if ((int) $o['discount_cents']): ?><div class="flex justify-between text-emerald-700"><dt>Cupom <?= e((string) $o['coupon_code']) ?></dt><dd>-<?= e(money((int) $o['discount_cents'])) ?></dd></div><?php endif; ?>
        <?php if ((int) $o['pix_discount_cents']): ?><div class="flex justify-between text-emerald-700"><dt>Desconto Pix</dt><dd>-<?= e(money((int) $o['pix_discount_cents'])) ?></dd></div><?php endif; ?>
        <?php if ((int) $o['requires_shipping']): ?><div class="flex justify-between"><dt class="text-ink-soft">Frete<?= $o['shipping_method'] ? ' (' . e($o['shipping_method']) . ')' : '' ?></dt><dd><?= (int) $o['shipping_cents'] ? e(money((int) $o['shipping_cents'])) : 'Grátis' ?></dd></div><?php endif; ?>
        <div class="flex justify-between border-t pt-2 text-base font-bold"><dt>Total</dt><dd><?= e(money((int) $o['total_cents'])) ?></dd></div>
        <div class="flex justify-between text-ink-muted"><dt>Pagamento</dt><dd><?= e(Orders::METHODS[$o['payment_method']] ?? '') ?> · <?= e(Orders::PAYMENT_STATUS[$o['payment_status']] ?? '') ?></dd></div>
      </dl>
    </section>
    <section class="card card-pad text-sm" aria-labelledby="ship-title">
      <h2 id="ship-title" class="text-lg font-bold"><?= (int) $o['requires_shipping'] ? 'Entrega' : 'Dados' ?></h2>
      <p class="mt-4 font-medium"><?= e($o['name']) ?></p>
      <p class="text-ink-muted"><?= e(\Loja\Core\Str::maskEmail((string) $o['email'])) ?></p>
      <?php if ($o['ship_street']): ?>
        <p class="mt-3 leading-6 text-ink-soft"><?= e($o['ship_street']) ?>, <?= e($o['ship_number']) ?><?= $o['ship_complement'] ? ' — ' . e($o['ship_complement']) : '' ?><br><?= e($o['ship_district']) ?> · <?= e($o['ship_city']) ?>/<?= e($o['ship_uf']) ?><br>CEP <?= e(\Loja\Core\Str::formatCep((string) $o['ship_cep'])) ?></p>
      <?php elseif ((int) $o['requires_shipping']): ?>
        <p class="mt-3 text-ink-soft">Retirada na loja<?= setting('pickup_address') ? ': ' . e(setting('pickup_address')) : '' ?></p>
      <?php endif; ?>
      <?php if ($o['shipping_days_max'] && (int) $o['requires_shipping']): ?><p class="mt-3 text-ink-muted">Prazo: <?= e(\Loja\Domain\Shipping::deliveryText((int) $o['shipping_days_min'], (int) $o['shipping_days_max'])) ?> após a aprovação do pagamento.</p><?php endif; ?>
      <div class="mt-6 rounded-xl bg-slate-50 p-4">
        <p class="font-semibold">Precisa de ajuda?</p>
        <p class="mt-1 text-ink-muted">Fale com a gente informando o número do pedido.</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <?php if ($wa = whatsapp_link('Olá! Tenho uma dúvida sobre o pedido #' . $o['number'] . '.')): ?><a href="<?= e($wa) ?>" target="_blank" rel="noopener" class="btn btn-whatsapp btn-sm"><?= icon('whatsapp', 'h-4 w-4') ?> WhatsApp</a><?php endif; ?>
          <?php if (setting('store_email')): ?><a href="mailto:<?= e(setting('store_email')) ?>?subject=<?= rawurlencode('Pedido #' . $o['number']) ?>" class="btn btn-outline btn-sm"><?= icon('mail', 'h-4 w-4') ?> E-mail</a><?php endif; ?>
        </div>
      </div>
    </section>
  </div>
  <p class="mt-6 text-center text-xs text-ink-muted">Guarde este link: ele dá acesso ao acompanhamento do seu pedido. Também enviamos tudo para o seu e-mail.</p>
</div>
