<?php
/** @var \Loja\Core\View $this */
$this->layout('layouts/store', [
    'title' => $metaTitle,
    'description' => $metaDescription,
    'canonical' => $canonical,
    'noindex' => $noindex ?? false,
    'searchQuery' => $q ?? '',
    'jsonld' => $jsonld ?? [],
    'events' => $events ?? [],
]);
$qs = $query;
$urlFor = static function (int $page) use ($basePath, $qs): string {
    return url($basePath, array_merge($qs, ['pagina' => $page > 1 ? $page : null]));
};
?>
<div class="container-site pt-6">
  <?= $this->partial('partials/breadcrumb', ['items' => $breadcrumb]) ?>
  <div class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
    <div>
      <h1 class="text-2xl font-extrabold sm:text-3xl"><?= e($heading) ?></h1>
      <?php if (!empty($intro)): ?><p class="mt-2 max-w-2xl text-sm text-ink-muted sm:text-base"><?= e($intro) ?></p><?php endif; ?>
      <p class="mt-1 text-sm text-ink-muted"><?= e(plural($result['total'], 'produto', 'produtos')) ?></p>
    </div>
    <form method="get" action="<?= e($basePath) ?>" class="flex items-center gap-2" data-autosubmit>
      <?php foreach ($qs as $k => $v): if (in_array($k, ['ordem', 'pagina'], true) || $v === null || $v === '') { continue; } ?>
        <input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>">
      <?php endforeach; ?>
      <label for="ordem" class="text-sm text-ink-muted">Ordenar por</label>
      <select id="ordem" name="ordem" class="input input-sm w-auto">
        <?php foreach (\Loja\Domain\Catalog::SORTS as $k => $label): ?>
          <option value="<?= e($k) ?>" <?= ($qs['ordem'] ?? 'relevancia') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
      <noscript><button class="btn btn-outline btn-sm">Aplicar</button></noscript>
    </form>
  </div>

  <div class="mt-6 grid gap-8 lg:grid-cols-[240px_1fr]">
    <aside class="lg:sticky lg:top-28 lg:self-start" aria-label="Filtros">
      <details class="card group lg:open" <?= ($filtersOpen ?? false) ? 'open' : '' ?>>
        <summary class="flex cursor-pointer list-none items-center justify-between px-5 py-4 font-semibold lg:cursor-default">Filtrar <span class="lg:hidden"><?= icon('chevron-down', 'h-4 w-4 transition group-open:rotate-180') ?></span></summary>
        <form method="get" action="<?= e($basePath) ?>" class="space-y-5 border-t px-5 pb-5 pt-4 text-sm">
          <?php if (!empty($qs['q'])): ?><input type="hidden" name="q" value="<?= e($qs['q']) ?>"><?php endif; ?>
          <?php if (!empty($qs['ordem'])): ?><input type="hidden" name="ordem" value="<?= e($qs['ordem']) ?>"><?php endif; ?>
          <?php if (!empty($subcategories)): ?>
          <div>
            <p class="mb-2 font-medium">Categorias</p>
            <ul class="space-y-1.5">
              <?php foreach ($subcategories as $sc): ?><li><a class="text-ink-soft hover:text-primary" href="/categoria/<?= e($sc['slug']) ?>"><?= e($sc['name']) ?></a></li><?php endforeach; ?>
            </ul>
          </div>
          <?php endif; ?>
          <div>
            <p class="mb-2 font-medium">Preço</p>
            <div class="flex items-center gap-2">
              <label class="sr-only" for="pmin">Mínimo</label>
              <input id="pmin" name="min" inputmode="decimal" placeholder="Mín." value="<?= e($qs['min'] ?? '') ?>" class="input input-sm">
              <span class="text-ink-muted">–</span>
              <label class="sr-only" for="pmax">Máximo</label>
              <input id="pmax" name="max" inputmode="decimal" placeholder="Máx." value="<?= e($qs['max'] ?? '') ?>" class="input input-sm">
            </div>
          </div>
          <div class="space-y-2">
            <label class="flex items-center gap-2"><input type="checkbox" name="estoque" value="1" class="checkbox" <?= !empty($qs['estoque']) ? 'checked' : '' ?>> Somente disponíveis</label>
            <?php if ($basePath !== '/ofertas'): ?><label class="flex items-center gap-2"><input type="checkbox" name="promocao" value="1" class="checkbox" <?= !empty($qs['promocao']) ? 'checked' : '' ?>> Em promoção</label><?php endif; ?>
            <label class="flex items-center gap-2"><input type="checkbox" name="digital" value="1" class="checkbox" <?= !empty($qs['digital']) ? 'checked' : '' ?>> Produtos digitais</label>
          </div>
          <div class="flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm flex-1">Aplicar</button>
            <a href="<?= e(url($basePath, array_filter(['q' => $qs['q'] ?? null]))) ?>" class="btn btn-ghost btn-sm">Limpar</a>
          </div>
        </form>
      </details>
    </aside>
    <div>
      <?php if ($result['items']): ?>
        <?= $this->partial('partials/product-grid', ['products' => $result['items']]) ?>
        <?= $this->partial('partials/pagination', ['page' => $result['page'], 'pages' => $result['pages'], 'urlFor' => $urlFor]) ?>
      <?php else: ?>
        <div class="card card-pad text-center">
          <p class="text-lg font-semibold">Nenhum produto encontrado</p>
          <p class="mt-2 text-ink-muted"><?= !empty($qs['q']) ? 'Tente outras palavras ou confira nossas sugestões abaixo.' : 'Ajuste os filtros ou veja todos os produtos.' ?></p>
          <a href="/produtos" class="btn btn-primary mt-5">Ver todos os produtos</a>
        </div>
        <?php if (!empty($suggestions)): ?>
          <h2 class="mb-4 mt-10 text-xl font-bold">Você pode gostar</h2>
          <?= $this->partial('partials/product-grid', ['products' => $suggestions]) ?>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
