<?php
/** @var \Loja\Core\View $this */

use Loja\Core\Str;
use Loja\Domain\Auth;
use Loja\Domain\Orders;

$this->layout('layouts/admin');
$anon = (bool) $c['anonymized_at'];
$paidCount = (int) $c['orders_count'];
$wa = !$anon && $c['phone'] ? whatsapp_link('Olá, ' . explode(' ', trim((string) $c['name']))[0] . '! Aqui é da ' . store_name() . '.', (string) $c['phone']) : '';
?>
<?php $this->start('actions'); ?>
  <a class="btn btn-ghost btn-sm" href="/admin/clientes"><?= icon('chevron-left', 'h-4 w-4') ?>Clientes</a>
<?php $this->end(); ?>

<?php if ($anon): ?>
  <div class="mb-6 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-ink-soft" role="status">
    Dados pessoais anonimizados em <?= e(dt($c['anonymized_at'])) ?>. Os pedidos abaixo foram mantidos para fins fiscais.
  </div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-3">
  <div class="space-y-6 xl:col-span-2">
    <div class="grid gap-4 sm:grid-cols-3">
      <div class="stat"><p class="stat-label">Pedidos pagos</p><p class="stat-value"><?= $paidCount ?></p></div>
      <div class="stat"><p class="stat-label">Total gasto</p><p class="stat-value"><?= e(money((int) $c['total_spent_cents'])) ?></p></div>
      <div class="stat"><p class="stat-label">Ticket médio</p><p class="stat-value"><?= $paidCount > 0 ? e(money(intdiv((int) $c['total_spent_cents'], $paidCount))) : '—' ?></p></div>
    </div>

    <section class="card overflow-hidden" aria-labelledby="orders-title">
      <h2 id="orders-title" class="px-5 pt-4 font-semibold">Pedidos</h2>
      <?php if (!$orders): ?>
        <p class="px-5 py-6 text-sm text-ink-muted">Nenhum pedido.</p>
      <?php else: ?>
      <div class="overflow-x-auto">
        <table class="adm-table mt-2">
          <thead><tr><th scope="col">Pedido</th><th scope="col">Situação</th><th scope="col">Pagamento</th><th scope="col" class="text-right">Total</th></tr></thead>
          <tbody>
          <?php foreach ($orders as $o): ?>
            <tr>
              <td class="whitespace-nowrap"><a class="font-semibold text-primary hover:underline" href="/admin/pedidos/<?= (int) $o['id'] ?>">#<?= (int) $o['number'] ?></a><div class="text-xs text-ink-muted"><?= e(dt($o['created_at'])) ?></div></td>
              <td><span class="badge <?= Orders::STATUS_BADGE[$o['status']] ?? 'badge-gray' ?>"><?= e(Orders::STATUS[$o['status']] ?? $o['status']) ?></span></td>
              <td class="text-sm"><?= e(Orders::METHODS[$o['payment_method']] ?? $o['payment_method']) ?></td>
              <td class="whitespace-nowrap text-right tabular-nums"><?= e(money((int) $o['total_cents'])) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </section>

    <?php if ($products): ?>
    <section class="card card-pad" aria-labelledby="products-title">
      <h2 id="products-title" class="font-semibold">Produtos comprados</h2>
      <ul class="mt-3 divide-y divide-slate-100 text-sm">
        <?php foreach ($products as $pr): ?>
          <li class="flex justify-between gap-3 py-2"><span><?= e($pr['product_name']) ?></span><span class="whitespace-nowrap text-ink-muted"><?= (int) $pr['qty'] ?> un. · <?= e(dt($pr['last_at'], 'd/m/Y')) ?></span></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <?php if ($reviews): ?>
    <section class="card card-pad" aria-labelledby="reviews-title">
      <h2 id="reviews-title" class="font-semibold">Avaliações</h2>
      <ul class="mt-3 space-y-3 text-sm">
        <?php foreach ($reviews as $r): ?>
          <li>
            <span class="font-medium"><?= e($r['product_name']) ?></span>
            <span class="text-amber-500" aria-label="<?= (int) $r['rating'] ?> de 5 estrelas"><?= str_repeat('★', (int) $r['rating']) ?><span class="text-slate-300"><?= str_repeat('★', 5 - (int) $r['rating']) ?></span></span>
            <?php if ($r['body']): ?><p class="mt-1 text-ink-soft"><?= e(Str::limit((string) $r['body'], 240)) ?></p><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </div>

  <div class="space-y-6">
    <section class="card card-pad" aria-labelledby="contact-title">
      <h2 id="contact-title" class="font-semibold">Contato</h2>
      <dl class="mt-3 space-y-2 text-sm">
        <div><dt class="text-ink-muted">E-mail</dt><dd class="break-all"><?= e($c['email']) ?> <?php if (!$anon): ?><button type="button" class="ml-1 text-primary hover:underline" data-copy="<?= e($c['email']) ?>">copiar</button><?php endif; ?></dd></div>
        <?php if ($c['phone']): ?><div><dt class="text-ink-muted">Telefone</dt><dd><?= e(Str::formatPhone((string) $c['phone'])) ?><?php if ($wa): ?> · <a class="text-emerald-700 hover:underline" href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?></dd></div><?php endif; ?>
        <?php if ($c['cpf']): ?><div><dt class="text-ink-muted">CPF</dt><dd><?= e(Str::formatCpf((string) $c['cpf'])) ?></dd></div><?php endif; ?>
        <div><dt class="text-ink-muted">Cliente desde</dt><dd><?= e(date_br($c['created_at'])) ?></dd></div>
        <?php if ($c['first_order_at']): ?><div><dt class="text-ink-muted">Primeira / última compra</dt><dd><?= e(dt($c['first_order_at'], 'd/m/Y')) ?> · <?= e(dt($c['last_order_at'], 'd/m/Y')) ?></dd></div><?php endif; ?>
      </dl>
    </section>

    <?php if ($address && !$anon): ?>
    <section class="card card-pad" aria-labelledby="addr-title">
      <h2 id="addr-title" class="font-semibold">Último endereço de entrega</h2>
      <address class="mt-2 text-sm not-italic text-ink-soft">
        <?= e($address['ship_street']) ?>, <?= e($address['ship_number']) ?><?= $address['ship_complement'] ? ' — ' . e($address['ship_complement']) : '' ?><br>
        <?= e($address['ship_district']) ?> · <?= e($address['ship_city']) ?>/<?= e($address['ship_uf']) ?><br>
        CEP <?= e(Str::formatCep((string) $address['ship_cep'])) ?>
      </address>
    </section>
    <?php endif; ?>

    <section class="card card-pad" aria-labelledby="mkt-title">
      <h2 id="mkt-title" class="font-semibold">Comunicação</h2>
      <ul class="mt-3 space-y-2 text-sm">
        <li><?= (int) $c['accepts_marketing'] ? '<span class="badge badge-green">Aceita e-mails de ofertas</span>' : '<span class="badge badge-gray">Não aceita e-mails de ofertas</span>' ?>
          <?php if ($c['marketing_consent_at']): ?><div class="mt-1 text-xs text-ink-muted">Consentimento em <?= e(dt($c['marketing_consent_at'])) ?></div><?php endif; ?></li>
        <li>Newsletter:
          <?php if (!$newsletter): ?>não inscrito
          <?php elseif ($newsletter['unsubscribed_at']): ?>saiu em <?= e(dt($newsletter['unsubscribed_at'], 'd/m/Y')) ?>
          <?php else: ?>inscrito desde <?= e(dt($newsletter['consent_at'], 'd/m/Y')) ?><?php endif; ?>
        </li>
        <?php foreach ($carts as $cart): ?>
          <?php if ((int) $cart['items'] > 0): ?>
          <li>Carrinho aberto com <?= plural((int) $cart['items'], 'item', 'itens') ?> · ativo em <?= e(dt($cart['last_activity_at'])) ?><?= (int) $cart['recovery_count'] > 0 ? ' · ' . plural((int) $cart['recovery_count'], 'lembrete enviado', 'lembretes enviados') : '' ?></li>
          <?php endif; ?>
        <?php endforeach; ?>
      </ul>
    </section>

    <?php if (Auth::can('owner') && !$anon): ?>
    <section class="card card-pad border-rose-200" aria-labelledby="lgpd-title">
      <h2 id="lgpd-title" class="font-semibold text-rose-800">Excluir dados pessoais (LGPD)</h2>
      <p class="mt-2 text-sm text-ink-soft">Use quando o cliente pedir a exclusão dos dados. Nome, e-mail, telefone, CPF, carrinhos, inscrição na newsletter e e-mails na fila serão apagados ou anonimizados. Isso não pode ser desfeito.</p>
      <form method="post" action="/admin/clientes/<?= (int) $c['id'] ?>/anonimizar" class="mt-4 space-y-3" data-confirm="Anonimizar os dados deste cliente? Não é possível desfazer.">
        <?= csrf_field() ?>
        <label class="flex items-start gap-2 text-sm"><input class="checkbox mt-0.5" type="checkbox" name="orders" value="1"><span>Também apagar nome, CPF, telefone e endereço dos pedidos <span class="block text-xs text-ink-muted">Recomendado manter: a lei permite guardar os pedidos para obrigações fiscais e de defesa do consumidor.</span></span></label>
        <label class="flex items-start gap-2 text-sm"><input class="checkbox mt-0.5" type="checkbox" name="confirm" value="1" required><span>Confirmo que o cliente solicitou a exclusão</span></label>
        <?= error_for('confirm') ?>
        <button class="btn btn-danger btn-sm">Anonimizar cliente</button>
      </form>
    </section>
    <?php endif; ?>
  </div>
</div>
