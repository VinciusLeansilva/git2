<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\Auth;
use Loja\Http\Admin\ReviewsController;

$this->layout('layouts/admin');
$canEdit = Auth::can('manager');
$back = url('/admin/avaliacoes', array_filter(['status' => $status !== 'pending' ? ($status === '' ? 'todas' : $status) : null, 'nota' => $rating ?: null, 'pagina' => $p['page'] > 1 ? $p['page'] : null]));
$stars = static fn (int $n): string => '<span class="text-amber-500" aria-hidden="true">' . str_repeat('★', $n) . '</span><span class="text-slate-300" aria-hidden="true">' . str_repeat('★', 5 - $n) . '</span><span class="sr-only">' . $n . ' de 5 estrelas</span>';
?>
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
  <div class="flex gap-1 overflow-x-auto scrollbar-none" role="tablist" aria-label="Situação">
    <?php foreach (ReviewsController::TABS as $key => $label): ?>
      <a href="<?= e(url('/admin/avaliacoes', ['status' => $key === '' ? 'todas' : ($key === 'pending' ? null : $key)])) ?>" role="tab" aria-selected="<?= $status === $key ? 'true' : 'false' ?>"
         class="whitespace-nowrap rounded-lg px-3 py-2 text-sm font-medium <?= $status === $key ? 'bg-ink text-white' : 'text-ink-soft hover:bg-white' ?>">
        <?= e($label) ?> <span class="ml-1 rounded-full px-1.5 text-xs <?= $status === $key ? 'bg-white/20' : 'bg-slate-200' ?>"><?= (int) ($counts[$key] ?? 0) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
  <p class="text-sm text-ink-muted">
    <?php if ((int) $summary['n'] > 0): ?>
      Média publicada: <strong class="text-ink"><?= number_format((float) $summary['avg'], 1, ',', '') ?></strong> de 5 em <?= plural((int) $summary['n'], 'avaliação', 'avaliações') ?>
    <?php else: ?>
      Pedidos entregues recebem um convite para avaliar automaticamente.
    <?php endif; ?>
  </p>
</div>

<div class="space-y-4">
  <?php if (!$reviews): ?>
    <div class="card px-6 py-14 text-center">
      <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-slate-100 text-ink-muted"><?= icon('star', 'h-6 w-6') ?></span>
      <p class="mt-3 font-semibold"><?= $status === 'pending' ? 'Nada para moderar' : 'Nenhuma avaliação aqui' ?></p>
      <p class="mt-1 text-sm text-ink-muted">Só clientes com pedido pago podem avaliar — todas as avaliações são de compras verificadas.</p>
    </div>
  <?php endif; ?>

  <?php foreach ($reviews as $r): ?>
    <article class="card card-pad" aria-labelledby="rv-<?= (int) $r['id'] ?>">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p class="text-lg leading-none"><?= $stars((int) $r['rating']) ?></p>
          <h2 id="rv-<?= (int) $r['id'] ?>" class="mt-2 font-semibold"><?= e($r['title'] ?: 'Sem título') ?></h2>
          <p class="mt-1 text-sm text-ink-muted">
            <?= e($r['customer_name']) ?> sobre <a class="link" href="/produto/<?= e($r['product_slug']) ?>" target="_blank" rel="noopener"><?= e($r['product_name']) ?></a>
            · <?= e(dt($r['created_at'])) ?>
            <?php if ($r['order_number']): ?> · <a class="link" href="/admin/pedidos/<?= (int) $r['order_id'] ?>">pedido #<?= (int) $r['order_number'] ?></a><?php endif; ?>
          </p>
        </div>
        <div class="flex flex-wrap gap-1">
          <?php if ((int) $r['verified']): ?><span class="badge badge-green"><?= icon('check', 'h-3 w-3') ?>Compra verificada</span><?php endif; ?>
          <span class="badge <?= ['pending' => 'badge-yellow', 'approved' => 'badge-green', 'rejected' => 'badge-gray'][$r['status']] ?? 'badge-gray' ?>"><?= e(ReviewsController::TABS[$r['status']] ?? $r['status']) ?></span>
        </div>
      </div>
      <?php if ($r['body']): ?><p class="mt-3 whitespace-pre-line text-sm text-ink-soft"><?= e($r['body']) ?></p><?php endif; ?>

      <?php if ($canEdit): ?>
        <form method="post" action="/admin/avaliacoes/<?= (int) $r['id'] ?>" class="mt-4 border-t border-slate-100 pt-4">
          <?= csrf_field() ?>
          <input type="hidden" name="back" value="<?= e($back) ?>">
          <label class="label" for="reply-<?= (int) $r['id'] ?>">Resposta pública da loja (opcional)</label>
          <textarea class="input input-sm" id="reply-<?= (int) $r['id'] ?>" name="reply" rows="2" maxlength="2000" placeholder="Agradeça e, se houver problema, mostre como resolveu."><?= e((string) $r['reply']) ?></textarea>
          <div class="mt-3 flex flex-wrap gap-2">
            <?php if ($r['status'] !== 'approved'): ?>
              <button class="btn btn-primary btn-sm" name="status" value="approved"><?= icon('check', 'h-4 w-4') ?>Publicar</button>
            <?php else: ?>
              <button class="btn btn-outline btn-sm" name="status" value="approved">Salvar resposta</button>
            <?php endif; ?>
            <?php if ($r['status'] !== 'rejected'): ?>
              <button class="btn btn-ghost btn-sm text-rose-700" name="status" value="rejected">Recusar</button>
            <?php endif; ?>
          </div>
          <p class="help mt-2">Recuse apenas conteúdo ofensivo, dados pessoais ou spam. Avaliações negativas legítimas devem ser publicadas (Código de Defesa do Consumidor e regras das plataformas de anúncio).</p>
        </form>
      <?php elseif ($r['reply']): ?>
        <div class="mt-3 rounded-lg bg-slate-50 p-3 text-sm"><span class="font-medium">Resposta da loja:</span> <?= e($r['reply']) ?></div>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</div>
<?php if ($reviews): ?><div class="card mt-4 overflow-hidden"><?= $this->partial('admin/partials/pagination', ['p' => $p]) ?></div><?php endif; ?>
