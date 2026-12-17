<?php $this->layout('layouts/store', ['title' => 'Avaliar compra', 'noindex' => true]); ?>
<div class="container-site max-w-2xl pt-8">
  <h1 class="text-2xl font-extrabold">Avalie sua compra</h1>
  <p class="mt-2 text-ink-muted">Pedido #<?= (int) $order['number'] ?> · Sua opinião ajuda outros clientes e nos ajuda a melhorar.</p>
  <?php if (!$items): ?>
    <div class="card card-pad mt-6 text-center"><p class="font-semibold">Obrigado! Você já avaliou todos os produtos deste pedido. 💙</p><a href="/" class="btn btn-primary mt-4">Voltar à loja</a></div>
  <?php endif; ?>
  <?php foreach ($items as $it): ?>
    <form action="/avaliar/<?= e($order['token']) ?>" method="post" class="card card-pad mt-6 space-y-4">
      <?= csrf_field() ?>
      <input type="hidden" name="product_id" value="<?= (int) $it['product_id'] ?>">
      <div class="flex items-center gap-3">
        <span class="h-14 w-14 shrink-0 overflow-hidden rounded-lg bg-slate-100"><?php if ($it['image']): ?><img src="<?= e(img_url($it['image'], 400)) ?>" alt="" class="h-full w-full object-cover"><?php endif; ?></span>
        <p class="font-semibold"><?= e($it['name']) ?></p>
      </div>
      <fieldset>
        <legend class="label">Sua nota</legend>
        <div class="flex flex-row-reverse justify-end gap-1" data-rating>
          <?php for ($i = 5; $i >= 1; $i--): ?>
            <input type="radio" id="r<?= (int) $it['product_id'] ?>-<?= $i ?>" name="rating" value="<?= $i ?>" class="peer sr-only" required>
            <label for="r<?= (int) $it['product_id'] ?>-<?= $i ?>" class="cursor-pointer text-slate-300 transition hover:text-amber-400 peer-checked:text-amber-400 [&:hover~label]:text-amber-400 peer-checked:[&~label]:text-amber-400" title="<?= $i ?> estrela<?= $i > 1 ? 's' : '' ?>"><svg class="h-9 w-9" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M9.05 2.93c.3-.92 1.6-.92 1.9 0l1.07 3.29a1 1 0 0 0 .95.69h3.46c.97 0 1.37 1.24.59 1.81l-2.8 2.03a1 1 0 0 0-.36 1.12l1.07 3.29c.3.92-.76 1.69-1.54 1.12l-2.8-2.03a1 1 0 0 0-1.18 0l-2.8 2.03c-.78.57-1.84-.2-1.54-1.12l1.07-3.29a1 1 0 0 0-.36-1.12L2.98 8.72c-.78-.57-.38-1.81.59-1.81h3.46a1 1 0 0 0 .95-.69l1.07-3.29z"/></svg><span class="sr-only"><?= $i ?> estrelas</span></label>
          <?php endfor; ?>
        </div>
      </fieldset>
      <div><label class="label" for="t<?= (int) $it['product_id'] ?>">Título <span class="font-normal text-ink-muted">(opcional)</span></label><input id="t<?= (int) $it['product_id'] ?>" name="title" maxlength="120" class="input"></div>
      <div><label class="label" for="b<?= (int) $it['product_id'] ?>">Comentário <span class="font-normal text-ink-muted">(opcional)</span></label><textarea id="b<?= (int) $it['product_id'] ?>" name="body" rows="4" maxlength="3000" class="input" placeholder="O que você achou do produto?"></textarea></div>
      <div><label class="label" for="n<?= (int) $it['product_id'] ?>">Nome exibido</label><input id="n<?= (int) $it['product_id'] ?>" name="display_name" maxlength="60" value="<?= e(\Loja\Domain\Reviews::shortName((string) $order['name'])) ?>" class="input"></div>
      <button class="btn btn-primary">Enviar avaliação</button>
      <p class="text-xs text-ink-muted">As avaliações passam por moderação antes de serem publicadas, com selo de compra verificada.</p>
    </form>
  <?php endforeach; ?>
</div>
