<?php $this->layout('layouts/store', ['title' => $title, 'noindex' => true]); ?>
<div class="container-site max-w-lg py-16 text-center">
  <div class="card card-pad">
    <h1 class="text-2xl font-extrabold"><?= e($title) ?></h1>
    <p class="mt-3 text-ink-soft"><?= e($text) ?></p>
    <?php if (!empty($action)): ?><a href="<?= e($action[1]) ?>" class="btn btn-primary mt-6"><?= e($action[0]) ?></a><?php else: ?><a href="/" class="btn btn-outline mt-6">Voltar à loja</a><?php endif; ?>
  </div>
</div>
