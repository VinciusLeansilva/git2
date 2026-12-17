<?php
/** @var \Loja\Core\View $this */

use Loja\Core\Str;
use Loja\Domain\Auth;
use Loja\Domain\Orders;

$this->layout('layouts/admin');
$isMp = in_array($o['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp'], true);
$paid = $o['payment_status'] === 'approved';
$open = !in_array($o['status'], ['canceled', 'refunded'], true);
$phoneDigits = Str::digits((string) $o['phone']);
$address = trim(implode("\n", array_filter([
    trim($o['ship_street'] . ', ' . $o['ship_number'] . ($o['ship_complement'] ? ' — ' . $o['ship_complement'] : ''), ' ,'),
    trim(($o['ship_district'] ? $o['ship_district'] . ' — ' : '') . $o['ship_city'] . ($o['ship_uf'] ? '/' . $o['ship_uf'] : '')),
    $o['ship_cep'] ? 'CEP ' . Str::formatCep((string) $o['ship_cep']) : '',
])));
$eventLabels = ['created' => 'Pedido', 'paid' => 'Pagamento', 'canceled' => 'Cancelamento', 'refunded' => 'Reembolso', 'shipped' => 'Envio', 'delivered' => 'Entrega',
    'processing' => 'Separação', 'note' => 'Anotação', 'email' => 'E-mail', 'payment_mismatch' => 'Alerta', 'stock_warning' => 'Alerta', 'says_paid' => 'Cliente'];
?>
<?php $this->start('actions'); ?>
  <a class="btn btn-ghost btn-sm" href="/admin/pedidos"><?= icon('chevron-left', 'h-4 w-4') ?>Pedidos</a>
  <a class="btn btn-outline btn-sm" href="/pedido/<?= e($o['token']) ?>" target="_blank" rel="noopener"><?= icon('eye', 'h-4 w-4') ?>Página do cliente</a>
  <?php if ((int) $o['requires_shipping']): ?>
    <a class="btn btn-outline btn-sm" href="/admin/pedidos/<?= (int) $o['id'] ?>/imprimir" target="_blank" rel="noopener"><?= icon('doc', 'h-4 w-4') ?>Imprimir separação</a>
  <?php endif; ?>
<?php $this->end(); ?>

<?php foreach ($alerts as $a): ?>
  <div class="mb-4 flex gap-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">
    <?= icon('alert', 'mt-0.5 h-4 w-4 shrink-0') ?><div><strong><?= e(dt($a['created_at'])) ?>:</strong> <?= e($a['message']) ?></div>
  </div>
<?php endforeach; ?>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="space-y-6 xl:col-span-2">
    <section class="card card-pad">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p class="text-sm text-ink-muted">Feito em <?= e(dt($o['created_at'])) ?></p>
          <div class="mt-2 flex flex-wrap gap-2">
            <span class="badge <?= e(Orders::STATUS_BADGE[$o['status']] ?? 'badge-gray') ?>"><?= e(Orders::statusLabel($o['status'])) ?></span>
            <span class="badge badge-soft">Pagamento: <?= e(Orders::PAYMENT_STATUS[$o['payment_status']] ?? $o['payment_status']) ?></span>
            <span class="badge badge-soft"><?= e(Orders::METHODS[$o['payment_method']] ?? $o['payment_method']) ?><?= $o['payment_method'] === 'pix' ? ' (chave própria)' : '' ?></span>
          </div>
        </div>
        <p class="text-right"><span class="block text-xs text-ink-muted">Total</span><span class="text-2xl font-bold tabular-nums"><?= e(money($o['total_cents'])) ?></span></p>
      </div>
      <?php if (!$paid && $o['status'] === 'pending' && $o['customer_says_paid_at']): ?>
        <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
          <strong>O cliente informou que pagou via Pix em <?= e(dt($o['customer_says_paid_at'])) ?>.</strong>
          Confira no extrato do seu banco se entrou <?= e(money($o['total_cents'])) ?> e confirme abaixo, em "Pagamento".
        </div>
      <?php elseif (!$paid && $o['status'] === 'pending' && $o['payment_method'] === 'whatsapp'): ?>
        <div class="mt-4 rounded-xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900">
          Este cliente escolheu combinar o pagamento pelo WhatsApp.
          <?php if ($phoneDigits !== ''): ?><a class="font-semibold underline" href="<?= e(whatsapp_link('Olá, ' . explode(' ', (string) $o['name'])[0] . '! Aqui é da ' . store_name() . ', sobre o seu pedido #' . $o['number'] . '.', $phoneDigits)) ?>" target="_blank" rel="noopener">Chamar no WhatsApp</a><?php endif; ?>
        </div>
      <?php endif; ?>
      <?php if ($o['status'] === 'canceled'): ?>
        <p class="mt-4 rounded-xl bg-slate-50 p-3 text-sm text-ink-soft">Cancelado em <?= e(dt($o['canceled_at'])) ?><?= $o['cancel_reason'] ? ': ' . e($o['cancel_reason']) : '' ?></p>
      <?php endif; ?>
      <?php if ($o['customer_note']): ?>
        <p class="mt-4 rounded-xl bg-slate-50 p-3 text-sm"><strong>Observação do cliente:</strong> <?= e($o['customer_note']) ?></p>
      <?php endif; ?>
    </section>

    <section class="card overflow-hidden" aria-labelledby="items-title">
      <h2 id="items-title" class="px-5 pt-4 font-semibold">Itens</h2>
      <div class="overflow-x-auto">
        <table class="adm-table mt-2">
          <thead><tr><th scope="col">Produto</th><th scope="col" class="text-right">Qtd.</th><th scope="col" class="text-right">Unitário</th><th scope="col" class="text-right">Total</th></tr></thead>
          <tbody>
          <?php foreach ($items as $i): ?>
            <tr>
              <td>
                <div class="flex items-center gap-3">
                  <img src="<?= e(img_url($i['image'], 400)) ?>" alt="" class="h-11 w-11 shrink-0 rounded-lg border border-slate-200 object-cover" loading="lazy">
                  <div class="min-w-0">
                    <?php if ($i['product_id']): ?><a class="font-medium hover:underline" href="/admin/produtos/<?= (int) $i['product_id'] ?>"><?= e($i['name']) ?></a><?php else: ?><span class="font-medium"><?= e($i['name']) ?></span><?php endif; ?>
                    <div class="text-xs text-ink-muted"><?= e(trim(($i['variant_title'] && $i['variant_title'] !== 'Padrão' ? $i['variant_title'] . ' · ' : '') . ($i['sku'] ? 'SKU ' . $i['sku'] : '') . ($i['type'] === 'digital' ? ' · digital' : ''), ' ·')) ?></div>
                  </div>
                </div>
              </td>
              <td class="text-right tabular-nums"><?= (int) $i['quantity'] ?></td>
              <td class="whitespace-nowrap text-right tabular-nums"><?= e(money($i['unit_price_cents'])) ?></td>
              <td class="whitespace-nowrap text-right font-medium tabular-nums"><?= e(money($i['total_cents'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <dl class="space-y-1.5 border-t border-slate-100 px-5 py-4 text-sm">
        <div class="flex justify-between"><dt class="text-ink-muted">Subtotal</dt><dd class="tabular-nums"><?= e(money($o['subtotal_cents'])) ?></dd></div>
        <?php if ((int) $o['discount_cents'] > 0): ?><div class="flex justify-between"><dt class="text-ink-muted">Cupom <?= e($o['coupon_code'] ?? '') ?></dt><dd class="tabular-nums text-emerald-700">− <?= e(money($o['discount_cents'])) ?></dd></div><?php endif; ?>
        <?php if ((int) $o['pix_discount_cents'] > 0): ?><div class="flex justify-between"><dt class="text-ink-muted">Desconto Pix</dt><dd class="tabular-nums text-emerald-700">− <?= e(money($o['pix_discount_cents'])) ?></dd></div><?php endif; ?>
        <?php if ((int) $o['requires_shipping']): ?><div class="flex justify-between"><dt class="text-ink-muted">Frete<?= $o['shipping_method'] ? ' (' . e($o['shipping_method']) . ')' : '' ?></dt><dd class="tabular-nums"><?= (int) $o['shipping_cents'] > 0 ? e(money($o['shipping_cents'])) : 'Grátis' ?></dd></div><?php endif; ?>
        <div class="flex justify-between border-t border-slate-100 pt-2 text-base font-bold"><dt>Total</dt><dd class="tabular-nums"><?= e(money($o['total_cents'])) ?></dd></div>
      </dl>
    </section>

    <?php if ($paid && $open && (int) $o['requires_shipping']): ?>
    <section class="card card-pad" aria-labelledby="ship-title">
      <h2 id="ship-title" class="font-semibold">Envio</h2>
      <p class="mt-1 text-sm text-ink-muted">Prazo informado ao cliente: <?= e(\Loja\Domain\Shipping::deliveryText((int) $o['shipping_days_min'], (int) $o['shipping_days_max'])) ?><?= $o['shipping_method'] ? ' · ' . e($o['shipping_method']) : '' ?></p>
      <div class="mt-4 grid gap-4 lg:grid-cols-3">
        <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/status" class="rounded-xl border border-slate-200 p-4">
          <?= csrf_field() ?><input type="hidden" name="status" value="processing">
          <p class="text-sm font-semibold">1. Separação</p>
          <p class="mt-1 text-xs text-ink-muted">Marque quando começar a preparar o pacote.</p>
          <button class="btn btn-outline btn-sm mt-3 w-full" <?= $o['status'] !== 'paid' ? 'disabled' : '' ?>><?= $o['status'] === 'paid' ? 'Marcar em separação' : 'Feito' ?></button>
        </form>
        <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/status" class="rounded-xl border border-slate-200 p-4 lg:col-span-2">
          <?= csrf_field() ?><input type="hidden" name="status" value="shipped">
          <p class="text-sm font-semibold">2. Envio <?= $o['shipped_at'] ? '<span class="badge badge-purple ml-1">enviado em ' . e(dt($o['shipped_at'], 'd/m')) . '</span>' : '' ?></p>
          <div class="mt-3 grid gap-2 sm:grid-cols-2">
            <div><label class="label" for="tracking_code">Código de rastreio</label><input class="input input-sm font-mono uppercase" id="tracking_code" name="tracking_code" value="<?= e($o['tracking_code'] ?? '') ?>" placeholder="AA123456789BR"></div>
            <div><label class="label" for="carrier">Transportadora</label><input class="input input-sm" id="carrier" name="carrier" value="<?= e($o['carrier'] ?? '') ?>" placeholder="Correios" list="carriers"></div>
            <div class="sm:col-span-2"><label class="label" for="tracking_url">Link de rastreio (opcional)</label><input class="input input-sm" type="url" id="tracking_url" name="tracking_url" value="<?= e($o['tracking_url'] ?? '') ?>" placeholder="https://"></div>
          </div>
          <datalist id="carriers"><option value="Correios"><option value="Jadlog"><option value="Loggi"><option value="Total Express"><option value="Motoboy"><option value="Entrega própria"></datalist>
          <button class="btn btn-primary btn-sm mt-3 w-full"><?= $o['shipped_at'] ? 'Atualizar rastreio' : 'Marcar como enviado e avisar o cliente' ?></button>
        </form>
      </div>
      <?php if ($o['status'] === 'shipped'): ?>
        <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/status" class="mt-4 flex justify-end">
          <?= csrf_field() ?><input type="hidden" name="status" value="delivered">
          <button class="btn btn-outline btn-sm"><?= icon('check', 'h-4 w-4') ?>3. Marcar como entregue</button>
        </form>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($downloads): ?>
    <section class="card card-pad" aria-labelledby="dl-title">
      <h2 id="dl-title" class="font-semibold">Downloads liberados</h2>
      <ul class="mt-3 divide-y divide-slate-100 text-sm">
        <?php foreach ($downloads as $d): ?>
          <li class="flex flex-wrap justify-between gap-2 py-2"><span><?= e($d['original_name'] ?? 'Arquivo') ?></span><span class="text-ink-muted"><?= (int) $d['download_count'] ?>/<?= (int) $d['max_downloads'] ?> downloads · expira <?= e(dt($d['expires_at'], 'd/m/Y')) ?></span></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <section id="historico" class="card card-pad" aria-labelledby="hist-title">
      <h2 id="hist-title" class="font-semibold">Histórico</h2>
      <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/nota" class="mt-3 flex gap-2">
        <?= csrf_field() ?>
        <label class="sr-only" for="note">Anotação interna</label>
        <input class="input input-sm flex-1" id="note" name="note" maxlength="500" placeholder="Anotação interna (o cliente não vê)" required>
        <button class="btn btn-outline btn-sm">Anotar</button>
      </form>
      <ol class="mt-4 space-y-3">
        <?php foreach ($events as $ev): ?>
          <li class="flex gap-3 text-sm">
            <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full <?= in_array($ev['type'], ['payment_mismatch', 'stock_warning'], true) ? 'bg-rose-500' : ($ev['type'] === 'note' ? 'bg-amber-400' : 'bg-slate-300') ?>"></span>
            <div class="min-w-0">
              <p><?= e($ev['message']) ?></p>
              <p class="text-xs text-ink-muted"><?= e(dt($ev['created_at'])) ?> · <?= e($eventLabels[$ev['type']] ?? ucfirst(str_replace('_', ' ', (string) $ev['type']))) ?> · <?= e($ev['actor']) ?></p>
            </div>
          </li>
        <?php endforeach; ?>
      </ol>
    </section>
  </div>

  <div class="space-y-6">
    <section class="card card-pad" aria-labelledby="cust-title">
      <h2 id="cust-title" class="font-semibold">Cliente</h2>
      <p class="mt-2 font-medium"><?= e($o['name']) ?></p>
      <ul class="mt-2 space-y-1.5 text-sm">
        <li class="flex items-center gap-2"><?= icon('mail', 'h-4 w-4 text-ink-muted') ?><a class="truncate hover:underline" href="mailto:<?= e($o['email']) ?>"><?= e($o['email']) ?></a></li>
        <?php if ($phoneDigits !== ''): ?><li class="flex items-center gap-2"><?= icon('whatsapp', 'h-4 w-4 text-emerald-600') ?><a class="hover:underline" href="<?= e(whatsapp_link('', $phoneDigits)) ?>" target="_blank" rel="noopener"><?= e(Str::formatPhone($phoneDigits)) ?></a></li><?php endif; ?>
        <?php if ($o['cpf']): ?><li class="flex items-center gap-2"><?= icon('user', 'h-4 w-4 text-ink-muted') ?>CPF <?= e(Str::formatCpf((string) $o['cpf'])) ?></li><?php endif; ?>
      </ul>
      <?php if ($customer): ?>
        <p class="mt-3 text-xs text-ink-muted"><?= plural((int) $customer['orders_count'], 'compra paga', 'compras pagas') ?> · <?= e(money((int) $customer['total_spent_cents'])) ?> no total</p>
        <a class="mt-2 inline-block text-sm font-medium text-primary hover:underline" href="/admin/clientes/<?= (int) $customer['id'] ?>">Ver cliente →</a>
      <?php endif; ?>
      <?php if ($o['utm']): ?><p class="mt-3 break-words text-xs text-ink-muted">Origem: <?= e(str_replace('&', ' · ', urldecode((string) $o['utm']))) ?></p><?php endif; ?>
    </section>

    <?php if ((int) $o['requires_shipping']): ?>
    <section class="card card-pad" aria-labelledby="addr-title">
      <div class="flex items-center justify-between">
        <h2 id="addr-title" class="font-semibold"><?= $o['shipping_method'] === 'Retirar na loja' ? 'Retirada na loja' : 'Endereço de entrega' ?></h2>
        <?php if ($address !== ''): ?><button type="button" class="btn btn-ghost btn-sm" data-copy="<?= e($o['name'] . "\n" . $address) ?>"><?= icon('copy', 'h-4 w-4') ?>Copiar</button><?php endif; ?>
      </div>
      <p class="mt-2 whitespace-pre-line text-sm"><?= e($address !== '' ? $address : 'Retirada no local.') ?></p>
    </section>
    <?php endif; ?>

    <section class="card card-pad" aria-labelledby="pay-title">
      <h2 id="pay-title" class="font-semibold">Pagamento</h2>
      <dl class="mt-2 space-y-1.5 text-sm">
        <div class="flex justify-between gap-2"><dt class="text-ink-muted">Forma</dt><dd><?= e(Orders::METHODS[$o['payment_method']] ?? '') ?></dd></div>
        <div class="flex justify-between gap-2"><dt class="text-ink-muted">Situação</dt><dd><?= e(Orders::PAYMENT_STATUS[$o['payment_status']] ?? '') ?></dd></div>
        <?php if ($o['paid_at']): ?><div class="flex justify-between gap-2"><dt class="text-ink-muted">Pago em</dt><dd><?= e(dt($o['paid_at'])) ?></dd></div><?php endif; ?>
        <?php if (!$paid && $o['pix_expires_at'] && $o['status'] === 'pending'): ?><div class="flex justify-between gap-2"><dt class="text-ink-muted">Vence em</dt><dd><?= e(dt($o['pix_expires_at'])) ?></dd></div><?php endif; ?>
        <?php if ($o['mp_payment_id']): ?><div class="flex justify-between gap-2"><dt class="text-ink-muted">ID Mercado Pago</dt><dd class="font-mono text-xs"><?= e($o['mp_payment_id']) ?></dd></div><?php endif; ?>
      </dl>
      <?php if ($payments): ?>
        <details class="mt-3 text-xs">
          <summary class="cursor-pointer text-ink-muted">Transações (<?= count($payments) ?>)</summary>
          <ul class="mt-2 space-y-1">
            <?php foreach ($payments as $pm): ?><li class="flex justify-between gap-2"><span><?= e($pm['provider'] . ' ' . $pm['provider_ref']) ?> · <?= e($pm['status']) ?></span><span class="tabular-nums"><?= e(money($pm['amount_cents'])) ?></span></li><?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>

      <div class="mt-4 space-y-3">
        <?php if ($isMp && $open && !$paid): ?>
          <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/sincronizar"><?= csrf_field() ?><button class="btn btn-outline btn-sm w-full"><?= icon('refresh', 'h-4 w-4') ?>Consultar no Mercado Pago</button></form>
        <?php endif; ?>
        <?php if (!$paid && $o['status'] !== 'refunded' && Auth::can('manager')): ?>
          <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/pago" class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-3" data-confirm="Confirmar o pagamento deste pedido? O cliente receberá a confirmação e o pedido seguirá para envio.">
            <?= csrf_field() ?>
            <p class="text-sm font-semibold">Confirmar pagamento manualmente</p>
            <label class="mt-2 flex items-start gap-2 text-xs"><input class="checkbox mt-0.5" type="checkbox" name="confirm" value="1" required>Conferi que <?= e(money($o['total_cents'])) ?> entrou na conta da loja.</label>
            <input class="input input-sm mt-2" name="note" maxlength="200" placeholder="Observação (ex.: Pix recebido no Itaú)">
            <button class="btn btn-buy btn-sm mt-2 w-full"><?= icon('check', 'h-4 w-4') ?>Confirmar pagamento</button>
          </form>
        <?php endif; ?>
        <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/reenviar" class="flex gap-2">
          <?= csrf_field() ?>
          <label class="sr-only" for="kind">E-mail para reenviar</label>
          <select class="input input-sm flex-1" id="kind" name="kind">
            <?php if ($o['status'] === 'pending'): ?><option value="created">Dados para pagamento</option><?php endif; ?>
            <?php if ($paid): ?><option value="paid">Confirmação de pagamento<?= $downloads ? ' e downloads' : '' ?></option><?php endif; ?>
            <?php if ($o['shipped_at']): ?><option value="shipped">Pedido enviado (rastreio)</option><?php endif; ?>
          </select>
          <button class="btn btn-outline btn-sm" <?= ($o['status'] === 'pending' || $paid || $o['shipped_at']) ? '' : 'disabled' ?>>Reenviar</button>
        </form>
      </div>
    </section>

    <?php if ($open && Auth::can('manager')): ?>
    <section class="card card-pad border-rose-100" aria-labelledby="danger-title">
      <h2 id="danger-title" class="font-semibold text-rose-800">Cancelar ou reembolsar</h2>
      <?php if (!$paid): ?>
        <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/cancelar" class="mt-3 space-y-2" data-confirm="Cancelar este pedido? O estoque reservado volta para a loja.">
          <?= csrf_field() ?>
          <label class="label" for="reason">Motivo</label>
          <input class="input input-sm" id="reason" name="reason" maxlength="200" placeholder="Ex.: cliente desistiu" required>
          <label class="flex items-center gap-2 text-xs"><input class="checkbox" type="checkbox" name="notify" value="1" checked>Avisar o cliente por e-mail</label>
          <button class="btn btn-danger btn-sm w-full">Cancelar pedido</button>
        </form>
      <?php else: ?>
        <form method="post" action="/admin/pedidos/<?= (int) $o['id'] ?>/reembolsar" class="mt-3 space-y-2" data-confirm="Reembolsar <?= e(money($o['total_cents'])) ?> ao cliente? Esta ação não pode ser desfeita.">
          <?= csrf_field() ?>
          <p class="text-xs text-ink-muted"><?= $isMp && $o['mp_payment_id'] ? 'O valor será estornado automaticamente pelo Mercado Pago.' : 'Devolva o valor ao cliente (ex.: Pix de volta) e registre aqui.' ?></p>
          <?php if ((int) $o['requires_shipping']): ?><label class="flex items-center gap-2 text-xs"><input class="checkbox" type="checkbox" name="restock" value="1" <?= $o['shipped_at'] ? '' : 'checked' ?>>Devolver os itens ao estoque</label><?php endif; ?>
          <label class="flex items-center gap-2 text-xs"><input class="checkbox" type="checkbox" name="confirm" value="1" required>Confirmo o reembolso de <?= e(money($o['total_cents'])) ?></label>
          <button class="btn btn-danger btn-sm w-full">Reembolsar</button>
        </form>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>
</div>
