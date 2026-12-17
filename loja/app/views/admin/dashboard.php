<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\Auth;
use Loja\Domain\Dashboard;
use Loja\Domain\Orders;

$this->layout('layouts/admin');
$months = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
$monthly = count($series) > 0 && $period['days'] > 93;
$points = array_map(static function (array $s) use ($months, $monthly): array {
    $t = strtotime($s['day']);
    $m = $months[(int) date('n', $t) - 1];
    return [
        'label' => $monthly ? $m : date('d/m', $t),
        'full' => $monthly ? ucfirst($m) . ' de ' . date('Y', $t) : date('d/m/Y', $t),
        'value' => (int) $s['cents'],
        'extra' => plural((int) $s['orders'], 'pedido', 'pedidos'),
    ];
}, $series);
$compareLabel = 'vs. ' . ($period['key'] === 'mes' ? 'mesmo período anterior' : ($period['key'] === 'hoje' ? 'ontem' : $period['days'] . ' dias anteriores'));
$delta = static function (int $now, int $before) use ($compareLabel): string {
    $bp = Dashboard::change($now, $before);
    if ($bp === null) {
        return '<p class="mt-2 text-xs text-ink-muted">Sem base de comparação</p>';
    }
    $cls = $bp === 0 ? 'text-ink-muted' : ($bp > 0 ? 'text-emerald-700' : 'text-rose-700');
    $arrow = $bp === 0 ? '' : ($bp > 0 ? '▲' : '▼');
    $txt = ($bp > 0 ? '+' : ($bp < 0 ? '−' : '')) . number_format(abs($bp) / 100, 1, ',', '.') . '%';
    return '<p class="mt-2 text-xs"><span class="font-semibold ' . $cls . '"><span aria-hidden="true">' . $arrow . '</span> ' . e($txt) . '</span> <span class="text-ink-muted">' . e($compareLabel) . '</span></p>';
};
$pct = static fn (int $bp): string => number_format($bp / 100, 1, ',', '.') . '%';
$required = array_filter($checklist, static fn (array $i): bool => $i['required']);
$requiredDone = count(array_filter($required, static fn (array $i): bool => $i['done']));
$allDone = count(array_filter($checklist, static fn (array $i): bool => $i['done']));
$alerts = [
    ['to_ship', '/admin/pedidos?status=a-enviar', 'truck', 'pedido pago para enviar', 'pedidos pagos para enviar'],
    ['says_paid', '/admin/pedidos?status=pix-informado', 'pix', 'cliente informou pagamento Pix', 'clientes informaram pagamento Pix'],
    ['whatsapp', '/admin/pedidos?metodo=whatsapp&status=pending', 'whatsapp', 'pedido para combinar no WhatsApp', 'pedidos para combinar no WhatsApp'],
    ['low_stock', '/admin/produtos?estoque=baixo', 'box', 'variação com estoque baixo', 'variações com estoque baixo'],
    ['reviews', '/admin/avaliacoes?status=pending', 'star', 'avaliação aguardando moderação', 'avaliações aguardando moderação'],
    ['mismatch', '/admin/pedidos?status=alerta', 'alert', 'alerta de pagamento/estoque', 'alertas de pagamento/estoque'],
    ['emails_failed', '/admin/configuracoes#email', 'mail', 'e-mail não enviado (7 dias)', 'e-mails não enviados (7 dias)'],
];
$visibleAlerts = array_filter($alerts, static fn (array $a): bool => ($attention[$a[0]] ?? 0) > 0);
$stages = [
    ['Visitas', (int) $funnel['page_view']],
    ['Viram um produto', (int) $funnel['product_view']],
    ['Adicionaram ao carrinho', (int) $funnel['add_to_cart']],
    ['Iniciaram o checkout', (int) $funnel['checkout_start']],
    ['Fizeram pedido', (int) $funnel['orders']],
    ['Pagaram', (int) $funnel['paid']],
];
$stageMax = max(1, ...array_map(static fn (array $s): int => $s[1], $stages));
?>

<?php if (!$isLive): ?>
<section id="lancamento" class="card mb-6 overflow-hidden" aria-labelledby="launch-title">
  <div class="flex flex-wrap items-start gap-4 border-b border-slate-100 bg-gradient-to-r from-amber-50 to-white p-5 sm:p-6">
    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-100 text-amber-700"><?= icon('sparkles', 'h-6 w-6') ?></span>
    <div class="min-w-0 flex-1">
      <h2 id="launch-title" class="text-lg font-bold">Antes de abrir a loja</h2>
      <p class="mt-1 text-sm text-ink-soft">A vitrine está em <strong>pré-lançamento</strong>: visitantes veem a página "em breve" e podem deixar o e-mail. Você, logado, já navega pela loja completa.</p>
      <div class="mt-3 flex items-center gap-3">
        <div class="h-2 w-48 overflow-hidden rounded-full bg-amber-100" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($checklist) ?>" aria-valuenow="<?= $allDone ?>" aria-label="Progresso da lista">
          <div class="h-full rounded-full bg-amber-500" style="width: <?= round($allDone / max(1, count($checklist)) * 100) ?>%"></div>
        </div>
        <span class="text-xs font-medium text-ink-muted"><?= $allDone ?> de <?= count($checklist) ?> concluídos · obrigatórios: <?= $requiredDone ?>/<?= count($required) ?></span>
      </div>
    </div>
    <?php if (Auth::can('owner')): ?>
      <form method="post" action="/admin/lancar" class="w-full sm:w-auto" data-confirm="Abrir a loja para o público agora?">
        <?= csrf_field() ?><input type="hidden" name="mode" value="live">
        <button class="btn btn-buy w-full sm:w-auto" <?= $canLaunch ? '' : 'disabled' ?>><?= icon('sparkles', 'h-4 w-4') ?>Abrir a loja</button>
        <?php if (!$canLaunch): ?><p class="mt-1 text-center text-xs text-ink-muted">Conclua os itens obrigatórios</p><?php endif; ?>
      </form>
    <?php endif; ?>
  </div>
  <ul class="grid divide-y divide-slate-100 md:grid-cols-2 md:divide-y-0">
    <?php foreach ($checklist as $item): ?>
      <li class="flex items-start gap-3 border-slate-100 px-5 py-3.5 md:border-b md:odd:border-r">
        <?php if ($item['done']): ?>
          <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-white"><?= icon('check', 'h-3.5 w-3.5') ?><span class="sr-only">Concluído:</span></span>
        <?php else: ?>
          <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2 <?= $item['required'] ? 'border-amber-500' : 'border-slate-300' ?>"><span class="sr-only">Pendente:</span></span>
        <?php endif; ?>
        <div class="min-w-0 flex-1">
          <p class="text-sm font-semibold <?= $item['done'] ? 'text-ink-muted' : '' ?>"><?= e($item['label']) ?>
            <?php if (!$item['done'] && $item['required']): ?><span class="badge badge-yellow ml-1">obrigatório</span><?php elseif (!$item['done']): ?><span class="badge badge-soft ml-1">recomendado</span><?php endif; ?>
          </p>
          <p class="mt-0.5 text-xs text-ink-muted"><?= e($item['help']) ?></p>
        </div>
        <?php if (!$item['done']): ?><a href="<?= e($item['url']) ?>" class="shrink-0 text-xs font-semibold text-primary hover:underline">Resolver →</a><?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<?php if ($visibleAlerts): ?>
<section class="mb-6" aria-label="Precisa da sua atenção">
  <div class="flex flex-wrap gap-2">
    <?php foreach ($visibleAlerts as [$key, $href, $ic, $one, $many]): ?>
      <a href="<?= e($href) ?>" class="inline-flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2 text-sm font-medium text-amber-900 hover:border-amber-300 hover:bg-amber-100">
        <?= icon($ic, 'h-4 w-4') ?><strong><?= (int) $attention[$key] ?></strong> <?= e((int) $attention[$key] === 1 ? $one : $many) ?> <span aria-hidden="true">→</span>
      </a>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<div class="mb-4 flex flex-wrap items-center gap-2" role="group" aria-label="Período">
  <?php foreach (Dashboard::PERIODS as $key => $label): ?>
    <a href="/admin?periodo=<?= e($key) ?>" class="rounded-lg px-3 py-1.5 text-sm font-medium <?= $period['key'] === $key ? 'bg-ink text-white' : 'bg-white text-ink-soft ring-1 ring-slate-200 hover:bg-slate-50' ?>"<?= $period['key'] === $key ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?>
  <span class="text-xs text-ink-muted"><?= e(date('d/m/Y', strtotime($period['from']))) ?> a <?= e(date('d/m/Y', strtotime($period['to']))) ?></span>
</div>

<section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Indicadores do período">
  <div class="stat">
    <p class="stat-label">Faturamento</p>
    <p class="stat-value"><?= e(money($kpis['revenue'])) ?></p>
    <?= $delta($kpis['revenue'], $prev['revenue']) ?>
  </div>
  <div class="stat">
    <p class="stat-label">Pedidos pagos</p>
    <p class="stat-value"><?= number_format($kpis['orders'], 0, ',', '.') ?></p>
    <?= $delta($kpis['orders'], $prev['orders']) ?>
  </div>
  <div class="stat">
    <p class="stat-label">Ticket médio</p>
    <p class="stat-value"><?= e(money($kpis['avg_ticket'])) ?></p>
    <?= $delta($kpis['avg_ticket'], $prev['avg_ticket']) ?>
  </div>
  <div class="stat">
    <p class="stat-label">Conversão</p>
    <p class="stat-value"><?= e($pct($kpis['conversion_bp'])) ?></p>
    <p class="mt-2 text-xs text-ink-muted"><?= number_format($kpis['visitors'], 0, ',', '.') ?> visitantes · <?= plural($kpis['new_customers'], 'cliente novo', 'clientes novos') ?></p>
  </div>
</section>

<div class="mt-6 grid gap-6 xl:grid-cols-3">
  <section class="card card-pad xl:col-span-2" aria-labelledby="rev-title">
    <div class="mb-4 flex items-baseline justify-between gap-3">
      <h2 id="rev-title" class="font-semibold">Faturamento <?= $monthly ? 'por mês' : 'por dia' ?></h2>
      <p class="text-xs text-ink-muted">Pedidos pagos, sem reembolsados</p>
    </div>
    <?= $this->partial('admin/partials/bar-chart', ['points' => $points, 'caption' => 'Faturamento ' . ($monthly ? 'por mês' : 'por dia') . ' — ' . $period['label']]) ?>
  </section>

  <section class="card card-pad" aria-labelledby="funnel-title">
    <h2 id="funnel-title" class="font-semibold">Funil de vendas</h2>
    <p class="mt-0.5 text-xs text-ink-muted">Sessões únicas no período (visitas de administradores não contam)</p>
    <ol class="mt-4 space-y-3">
      <?php foreach ($stages as $i => [$label, $value]): ?>
        <?php $prevValue = $i > 0 ? $stages[$i - 1][1] : 0; ?>
        <li>
          <div class="flex items-baseline justify-between gap-2 text-sm">
            <span class="font-medium"><?= e($label) ?></span>
            <?php if ($i > 0): ?><span class="text-xs text-ink-muted"><?= $prevValue > 0 ? e(number_format(min(999, $value / $prevValue * 100), 1, ',', '.')) . '% da etapa anterior' : '—' ?></span><?php endif; ?>
          </div>
          <div class="mt-1 flex items-center gap-2">
            <div class="h-3 flex-1">
              <?php if ($value > 0): ?><div class="h-3 rounded-r-[4px] bg-[#257de0]" style="width: max(2px, <?= round($value / $stageMax * 100, 2) ?>%)"></div><?php endif; ?>
            </div>
            <span class="w-14 text-right text-sm font-semibold tabular-nums"><?= number_format($value, 0, ',', '.') ?></span>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
  </section>
</div>

<div class="mt-6 grid gap-6 xl:grid-cols-3">
  <section class="card overflow-hidden xl:col-span-2" aria-labelledby="recent-title">
    <div class="flex items-center justify-between px-5 py-4">
      <h2 id="recent-title" class="font-semibold">Últimos pedidos</h2>
      <a href="/admin/pedidos" class="text-sm font-medium text-primary hover:underline">Ver todos</a>
    </div>
    <?php if (!$recent): ?>
      <p class="px-5 pb-6 text-sm text-ink-muted">Nenhum pedido ainda. Assim que alguém comprar, ele aparece aqui — e você recebe um e-mail.</p>
    <?php else: ?>
    <div class="overflow-x-auto">
      <table class="adm-table">
        <thead><tr><th scope="col">Pedido</th><th scope="col">Cliente</th><th scope="col">Situação</th><th scope="col" class="text-right">Total</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $o): ?>
          <tr>
            <td><a class="font-semibold text-primary hover:underline" href="/admin/pedidos/<?= (int) $o['id'] ?>">#<?= (int) $o['number'] ?></a><div class="text-xs text-ink-muted"><?= e(dt($o['created_at'])) ?></div></td>
            <td class="max-w-[14rem] truncate"><?= e($o['name']) ?><div class="text-xs text-ink-muted"><?= e(Orders::METHODS[$o['payment_method']] ?? '') ?></div></td>
            <td><span class="badge <?= e(Orders::STATUS_BADGE[$o['status']] ?? 'badge-gray') ?>"><?= e(Orders::statusLabel($o['status'])) ?></span></td>
            <td class="text-right font-semibold tabular-nums"><?= e(money($o['total_cents'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </section>

  <div class="space-y-6">
    <section class="card card-pad" aria-labelledby="top-title">
      <h2 id="top-title" class="font-semibold">Mais vendidos no período</h2>
      <?php if (!$top): ?>
        <p class="mt-3 text-sm text-ink-muted">Sem vendas pagas no período.</p>
      <?php else: ?>
        <ol class="mt-3 space-y-2.5">
          <?php foreach ($top as $i => $t): ?>
            <li class="flex items-center gap-3 text-sm">
              <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-bold text-ink-soft"><?= $i + 1 ?></span>
              <span class="min-w-0 flex-1 truncate"><?php if ($t['product_id']): ?><a class="hover:underline" href="/admin/produtos/<?= (int) $t['product_id'] ?>"><?= e($t['name']) ?></a><?php else: ?><?= e($t['name']) ?><?php endif; ?></span>
              <span class="text-right"><span class="block font-semibold tabular-nums"><?= e(money((int) $t['revenue'])) ?></span><span class="block text-xs text-ink-muted"><?= plural((int) $t['qty'], 'unidade', 'unidades') ?></span></span>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </section>

    <section class="card card-pad" aria-labelledby="src-title">
      <h2 id="src-title" class="font-semibold">Origem das visitas</h2>
      <?php if (!$sources): ?>
        <p class="mt-3 text-sm text-ink-muted">Ainda sem visitas registradas. Use links com <code class="rounded bg-slate-100 px-1 text-xs">?utm_source=instagram</code> para saber de onde vêm suas vendas.</p>
      <?php else: ?>
        <?php $srcMax = max(1, ...array_map(static fn (array $s): int => $s['visits'], $sources)); ?>
        <ul class="mt-3 space-y-2.5">
          <?php foreach ($sources as $s): ?>
            <li class="text-sm">
              <div class="flex justify-between gap-2"><span class="truncate"><?= e($s['source']) ?></span><span class="font-semibold tabular-nums"><?= number_format($s['visits'], 0, ',', '.') ?></span></div>
              <div class="mt-1 h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-[#257de0]" style="width: max(2px, <?= round($s['visits'] / $srcMax * 100, 2) ?>%)"></div></div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  </div>
</div>

<div class="mt-6 grid gap-6 xl:grid-cols-3">
  <section class="card overflow-hidden xl:col-span-2" aria-labelledby="stock-title">
    <div class="flex items-center justify-between px-5 py-4">
      <h2 id="stock-title" class="font-semibold">Estoque baixo</h2>
      <a href="/admin/produtos?estoque=baixo" class="text-sm font-medium text-primary hover:underline">Ver todos</a>
    </div>
    <?php if (!$lowStock): ?>
      <p class="px-5 pb-6 text-sm text-ink-muted">Nenhuma variação publicada está abaixo do estoque mínimo.</p>
    <?php else: ?>
      <div class="overflow-x-auto">
        <table class="adm-table">
          <thead><tr><th scope="col">Produto</th><th scope="col">SKU</th><th scope="col" class="text-right">Estoque</th></tr></thead>
          <tbody>
          <?php foreach ($lowStock as $v): ?>
            <tr>
              <td><a class="font-medium hover:underline" href="/admin/produtos/<?= (int) $v['product_id'] ?>"><?= e($v['name']) ?></a><?php if ($v['title'] !== 'Padrão'): ?><div class="text-xs text-ink-muted"><?= e($v['title']) ?></div><?php endif; ?></td>
              <td class="text-ink-muted"><?= e($v['sku'] ?? '—') ?></td>
              <td class="text-right"><span class="badge <?= (int) $v['stock'] <= 0 ? 'badge-red' : 'badge-yellow' ?>"><?= (int) $v['stock'] <= 0 ? 'Esgotado' : (int) $v['stock'] . ' un.' ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <section class="card card-pad" aria-labelledby="demo-title">
    <h2 id="demo-title" class="font-semibold">Produtos de demonstração</h2>
    <?php if ($demoCount > 0): ?>
      <p class="mt-2 text-sm text-ink-soft">Há <?= plural($demoCount, 'produto', 'produtos') ?> de exemplo, visíveis só para administradores. Remova quando cadastrar os seus.</p>
      <?php if (Auth::can('manager')): ?>
        <form method="post" action="/admin/demo/remover" class="mt-4" data-confirm="Remover todos os produtos de demonstração?"><?= csrf_field() ?><button class="btn btn-outline btn-sm"><?= icon('trash', 'h-4 w-4') ?>Remover demonstração</button></form>
      <?php endif; ?>
    <?php else: ?>
      <p class="mt-2 text-sm text-ink-soft">Quer ver como a vitrine fica com produtos? Crie um catálogo de exemplo (visível só para administradores).</p>
      <?php if (Auth::can('manager')): ?>
        <form method="post" action="/admin/demo/criar" class="mt-4"><?= csrf_field() ?><button class="btn btn-outline btn-sm"><?= icon('sparkles', 'h-4 w-4') ?>Criar demonstração</button></form>
      <?php endif; ?>
    <?php endif; ?>
    <?php if ($isLive && Auth::can('owner')): ?>
      <details class="mt-6 border-t border-slate-100 pt-4 text-sm">
        <summary class="cursor-pointer text-xs font-medium text-ink-muted">Fechar a loja temporariamente</summary>
        <form method="post" action="/admin/lancar" class="mt-3" data-confirm="Voltar ao pré-lançamento? Visitantes verão a página 'em breve'.">
          <?= csrf_field() ?><input type="hidden" name="mode" value="prelaunch">
          <button class="btn btn-outline btn-sm">Voltar ao pré-lançamento</button>
        </form>
      </details>
    <?php endif; ?>
  </section>
</div>
