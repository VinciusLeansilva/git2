<?php $this->layout('layouts/store', ['title' => 'Meus pedidos', 'noindex' => true]); ?>
<div class="container-site max-w-md pt-10">
  <div class="card card-pad">
    <h1 class="text-2xl font-extrabold">Acompanhe seu pedido</h1>
    <p class="mt-2 text-sm text-ink-muted">Informe o e-mail usado na compra e o número do pedido (está no e-mail de confirmação).</p>
    <form action="/meus-pedidos" method="post" class="mt-6 space-y-4">
      <?= csrf_field() ?>
      <div><label for="email" class="label">E-mail</label><input id="email" type="email" name="email" required autocomplete="email" value="<?= e(old('email')) ?>" class="input"></div>
      <div><label for="number" class="label">Número do pedido</label><input id="number" name="number" required inputmode="numeric" placeholder="Ex.: 1001" value="<?= e(old('number')) ?>" class="input"></div>
      <button class="btn btn-primary w-full">Ver pedido</button>
    </form>
  </div>
</div>
