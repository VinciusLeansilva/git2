<?php
/** @var \Loja\Core\View $this */

use Loja\Core\App;
use Loja\Core\Str;
use Loja\Domain\Auth;

$this->layout('layouts/admin');
$total = (int) ($stats['carts'] ?? 0);
$reminded = (int) ($stats['reminded'] ?? 0);
$recovered = (int) ($stats['recovered'] ?? 0);
?>
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
  <div class="flex gap-1" role="group" aria-label="Período">
    <?php foreach ([7 => '7 dias', 30 => '30 dias', 90 => '90 dias'] as $d => $label): ?>
      <a href="<?= e(url('/admin/carrinhos', ['dias' => $d === 30 ? null : $d])) ?>" aria-current="<?= $days === $d ? 'true' : 'false' ?>"
         class="rounded-lg px-3 py-2 text-sm font-medium <?= $days === $d ? 'bg-ink text-white' : 'text-ink-soft hover:bg-white' ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </div>
  <p class="text-sm">
    <?php if ($enabled): ?>
      <span class="badge badge-green"><?= icon('check', 'h-3 w-3') ?>Lembretes automáticos ligados</span>
      <span class="text-ink-muted">1º após 1 hora, 2º após 24 horas<?= $coupon !== '' ? ' com o cupom ' . e($coupon) : '' ?>.</span>
    <?php else: ?>
      <span class="badge badge-gray">Lembretes automáticos desligados</span>
    <?php endif; ?>
    <?php if (Auth::can('owner')): ?><a class="link ml-1" href="/admin/configuracoes#marketing">Configurar</a><?php endif; ?>
  </p>
</div>

<div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <div class="stat"><p class="stat-label">Carrinhos abandonados</p><p class="stat-value"><?= number_format($total, 0, ',', '.') ?></p><p class="mt-1 text-xs text-ink-muted">com e-mail informado, últimos <?= $days ?> dias</p></div>
  <div class="stat"><p class="stat-label">Receberam lembrete</p><p class="stat-value"><?= number_format($reminded, 0, ',', '.') ?></p></div>
  <div class="stat">
    <p class="stat-label">Recuperados</p>
    <p class="stat-value"><?= number_format($recovered, 0, ',', '.') ?></p>
    <p class="mt-1 text-xs text-ink-muted"><?= $reminded > 0 ? number_format($recovered / $reminded * 100, 1, ',', '.') . '% de quem recebeu lembrete' : 'nenhum lembrete enviado ainda' ?></p>
  </div>
  <div class="stat"><p class="stat-label">Receita recuperada</p><p class="stat-value"><?= e(money($recoveredRevenue)) ?></p><p class="mt-1 text-xs text-ink-muted">pedidos pagos após o lembrete</p></div>
</div>

<div class="card overflow-hidden">
  <?php if (!$carts): ?>
    <div class="px-6 py-14 text-center">
      <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-ink-muted"><?= icon('cart', 'h-6 w-6') ?></span>
      <p class="mt-3 font-semibold">Nenhum carrinho abandonado no período</p>
      <p class="mt-1 text-sm text-ink-muted">Aparecem aqui os carrinhos em que o cliente informou o e-mail no checkout e não finalizou a compra.</p>
    </div>
  <?php else: ?>
  <div class="overflow-x-auto">
    <table class="adm-table">
      <thead><tr><th scope="col">Cliente</th><th scope="col">Produtos</th><th scope="col" class="text-right">Valor</th><th scope="col">Parado desde</th><th scope="col">Lembretes</th><th scope="col"><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>
      <?php foreach ($carts as $c): ?>
        <?php
          $first = $c['name'] ? explode(' ', trim((string) $c['name']))[0] : '';
          $wa = $c['phone'] ? whatsapp_link(
              'Olá' . ($first !== '' ? ', ' . $first : '') . '! Aqui é da ' . store_name() . '. Vi que você separou ' . Str::limit((string) $c['products'], 80)
              . ' no carrinho. Ficou alguma dúvida? Seu carrinho continua salvo aqui: ' . App::url('/carrinho/recuperar/' . $c['token']),
              (string) $c['phone']
          ) : '';
        ?>
        <tr>
          <td>
            <div class="font-medium"><?= e($c['name'] ?: '—') ?></div>
            <div class="text-sm text-ink-muted"><?= e($c['email']) ?></div>
          </td>
          <td class="max-w-xs text-sm"><span class="line-clamp-2"><?= e((string) $c['products']) ?></span><span class="text-xs text-ink-muted"><?= plural((int) $c['items'], 'item', 'itens') ?></span></td>
          <td class="whitespace-nowrap text-right tabular-nums"><?= e(money((int) $c['value_cents'])) ?></td>
          <td class="whitespace-nowrap text-sm"><?= e(dt($c['last_activity_at'])) ?></td>
          <td class="text-sm">
            <?php if ((int) $c['recovery_count'] === 0): ?><span class="text-ink-muted">nenhum</span>
            <?php else: ?><?= (int) $c['recovery_count'] ?> · <span class="text-ink-muted"><?= e(dt($c['recovery_sent_at'], 'd/m H:i')) ?></span><?php endif; ?>
          </td>
          <td class="whitespace-nowrap text-right">
            <?php if ($wa !== ''): ?><a class="btn btn-whatsapp btn-sm" href="<?= e($wa) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 'h-4 w-4') ?>WhatsApp</a><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= $this->partial('admin/partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
<p class="help mt-3">Contate pelo WhatsApp apenas uma vez e com educação — mensagens insistentes geram bloqueios e denúncias do seu número.</p>
