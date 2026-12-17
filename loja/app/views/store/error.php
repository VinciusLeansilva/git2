<?php $this->layout('layouts/store', ['title' => $status === 404 ? 'Página não encontrada' : 'Erro', 'noindex' => true]); ?>
<div class="container-site max-w-xl py-16 text-center">
  <p class="font-display text-6xl font-extrabold text-primary/20"><?= (int) $status ?></p>
  <h1 class="mt-2 text-2xl font-extrabold"><?= $status === 404 ? 'Ops! Não encontramos esta página.' : e($message) ?></h1>
  <p class="mt-3 text-ink-muted"><?= $status === 404 ? 'O link pode estar errado ou o produto saiu do catálogo. Que tal buscar?' : 'Se o problema continuar, fale com a gente.' ?></p>
  <form action="/busca" method="get" class="mx-auto mt-6 flex max-w-sm gap-2"><label for="q404" class="sr-only">Buscar</label><input id="q404" name="q" type="search" class="input" placeholder="Buscar produtos"><button class="btn btn-primary">Buscar</button></form>
  <a href="/" class="link mt-6 inline-block">Ir para a página inicial</a>
  <?php if (!empty($debug)): ?><pre class="mt-8 overflow-auto rounded-xl bg-ink p-4 text-left text-xs text-white"><?= e($debug) ?></pre><?php endif; ?>
</div>
