<?php $this->layout('layouts/store', ['title' => $page['title'], 'description' => \Loja\Core\Str::plain($html, 160), 'canonical' => abs_url('/pagina/' . $page['slug'])]); ?>
<div class="container-site max-w-3xl pt-6">
  <?= $this->partial('partials/breadcrumb', ['items' => [[$page['title'], null]]]) ?>
  <article class="card card-pad mt-5 sm:p-10">
    <h1 class="text-2xl font-extrabold sm:text-3xl"><?= e($page['title']) ?></h1>
    <div class="prose-store mt-6"><?= $html ?></div>
    <p class="mt-8 text-xs text-ink-muted">Atualizado em <?= e(dt($page['updated_at'], 'd/m/Y')) ?></p>
  </article>
</div>
