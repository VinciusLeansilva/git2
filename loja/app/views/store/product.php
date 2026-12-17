<?php
/** @var \Loja\Core\View $this @var array $p */
$this->layout('layouts/store', [
    'title' => $p['seo_title'] ?: $p['name'],
    'description' => $p['seo_description'] ?: ($p['short_description'] ?: \Loja\Core\Str::plain((string) $p['description_html'], 160)),
    'canonical' => abs_url('/produto/' . $p['slug']),
    'ogType' => 'product',
    'ogImage' => $p['images'] ? abs_url(img_url($p['images'][0]['file'], 1600)) : null,
    'jsonld' => $jsonld,
    'events' => $events,
    'hasStickyBar' => true,
    'noindex' => (bool) (int) $p['is_demo'] || $p['status'] !== 'active',
]);
$variants = array_map(static fn (array $v): array => [
    'id' => (int) $v['id'],
    'title' => $v['title'],
    'options' => array_values(array_filter([$v['option1'], $v['option2'], $v['option3']], static fn ($o) => $o !== null && $o !== '')),
    'price' => (int) $v['price_cents'],
    'compare' => $v['compare_at_cents'] !== null ? (int) $v['compare_at_cents'] : null,
    'available' => !(int) $v['track_stock'] || (int) $v['stock'] > 0,
    'stock' => (int) $v['track_stock'] ? (int) $v['stock'] : null,
    'low' => (int) $v['track_stock'] && (int) $v['stock'] > 0 && (int) $v['stock'] <= (int) $v['low_stock_threshold'],
    'sku' => $v['sku'],
], $p['variants']);
$first = null;
$wanted = (int) ($selectedVariant ?? 0);
foreach ($variants as $v) { if ($wanted && $v['id'] === $wanted && $v['available']) { $first = $v; break; } }
if (!$first) { foreach ($variants as $v) { if ($v['available']) { $first = $v; break; } } }
$first ??= $variants[0] ?? null;
$soldOut = !(int) $p['in_stock'];
$images = $p['images'];
$options = $p['option_list'];
$optionValues = [];
foreach ($options as $i => $name) {
    $vals = [];
    foreach ($variants as $v) { if (isset($v['options'][$i]) && !in_array($v['options'][$i], $vals, true)) { $vals[] = $v['options'][$i]; } }
    $optionValues[$i] = $vals;
}
$pixPercent = (float) setting('pix_discount_percent');
$breadcrumb = [];
if ($p['categories']) { $c = $p['categories'][0]; $breadcrumb[] = [$c['name'], '/categoria/' . $c['slug']]; }
$breadcrumb[] = [$p['name'], null];
?>
<div class="container-site pt-5">
  <?= $this->partial('partials/breadcrumb', ['items' => $breadcrumb]) ?>
  <?php if ((int) $p['is_demo']): ?>
    <div class="mt-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900"><strong>Produto de demonstração.</strong> Só administradores veem esta página. Cadastre seus produtos reais no painel e remova os de demonstração antes de lançar.</div>
  <?php elseif ($p['status'] !== 'active'): ?>
    <div class="mt-4 rounded-xl border border-sky-300 bg-sky-50 px-4 py-3 text-sm text-sky-900"><strong>Pré-visualização:</strong> este produto está como rascunho e não aparece para clientes.</div>
  <?php endif; ?>

  <div class="mt-5 grid gap-8 lg:grid-cols-2 lg:gap-12">
    <!-- Galeria -->
    <section aria-label="Imagens do produto" data-gallery>
      <div class="relative overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div class="flex snap-x snap-mandatory overflow-x-auto scrollbar-none" data-gallery-track>
          <?php if ($images): foreach ($images as $i => $img): ?>
            <div class="aspect-square w-full shrink-0 snap-center">
              <img src="<?= e(img_url($img['file'], 800)) ?>" srcset="<?= e(img_srcset($img['file'])) ?>" sizes="(min-width:1024px) 600px, 100vw" alt="<?= e($img['alt'] ?: $p['name']) ?>" width="<?= (int) $img['width'] ?: 800 ?>" height="<?= (int) $img['height'] ?: 800 ?>" class="h-full w-full object-contain" <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>>
            </div>
          <?php endforeach; else: ?>
            <div class="grid aspect-square w-full place-items-center bg-slate-100 text-slate-300"><?= icon('image', 'h-16 w-16') ?></div>
          <?php endif; ?>
        </div>
        <?php if (!empty($p['on_sale']) && !$soldOut): ?><span class="badge badge-sale absolute left-3 top-3 text-sm">-<?= (int) $p['discount_percent'] ?>%</span><?php endif; ?>
      </div>
      <?php if (count($images) > 1): ?>
      <div class="mt-3 flex gap-2 overflow-x-auto scrollbar-none" data-gallery-thumbs>
        <?php foreach ($images as $i => $img): ?>
          <button type="button" class="h-16 w-16 shrink-0 overflow-hidden rounded-xl border-2 border-transparent bg-white aria-[current=true]:border-primary sm:h-20 sm:w-20" data-index="<?= $i ?>" aria-label="Ver imagem <?= $i + 1 ?>" <?= $i === 0 ? 'aria-current="true"' : '' ?>>
            <img src="<?= e(img_url($img['file'], 400)) ?>" alt="" class="h-full w-full object-cover" loading="lazy">
          </button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>

    <!-- Informações e compra -->
    <section aria-labelledby="product-title">
      <?php if ($p['brand'] && !(int) $p['is_demo']): ?><p class="text-sm font-medium uppercase tracking-wider text-ink-muted"><?= e($p['brand']) ?></p><?php endif; ?>
      <h1 id="product-title" class="mt-1 text-2xl font-extrabold leading-tight sm:text-3xl"><?= e($p['name']) ?></h1>
      <div class="mt-2 flex flex-wrap items-center gap-3 text-sm text-ink-muted">
        <?php if ((int) $p['rating_count'] > 0): ?>
          <a href="#avaliacoes" class="flex items-center gap-1.5 hover:text-ink"><?= stars((float) $p['rating_avg']) ?><span><?= e(number_format((float) $p['rating_avg'], 1, ',', '')) ?> (<?= e(plural((int) $p['rating_count'], 'avaliação', 'avaliações')) ?>)</span></a>
        <?php endif; ?>
        <?php if ($p['best_seller']): ?><span class="badge bg-amber-100 text-amber-900">Mais vendido</span><?php endif; ?>
        <?php if ($first && $first['sku']): ?><span>Cód.: <span data-sku><?= e($first['sku']) ?></span></span><?php endif; ?>
      </div>

      <div class="mt-5" data-price-block>
        <?= $this->partial('partials/price', ['min' => $first['price'] ?? (int) $p['price_min_cents'], 'max' => $first['price'] ?? (int) $p['price_min_cents'], 'compare' => $first['compare'] ?? null, 'size' => 'lg']) ?>
      </div>

      <?php if ($p['short_description']): ?><p class="mt-5 text-[15px] leading-7 text-ink-soft"><?= e($p['short_description']) ?></p><?php endif; ?>

      <form action="/carrinho/adicionar" method="post" class="mt-6 space-y-5" data-ajax-cart data-product-form data-product-name="<?= e($p['name']) ?>" data-product-id="<?= (int) $p['id'] ?>" data-variants="<?= json_attr($variants) ?>" data-pix-percent="<?= e((string) $pixPercent) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="variant_id" value="<?= (int) ($first['id'] ?? 0) ?>" data-variant-input>
        <?php if (count($variants) > 1 && $options): ?>
          <?php foreach ($options as $i => $optName): ?>
            <fieldset>
              <legend class="mb-2 text-sm font-semibold"><?= e($optName) ?>: <span class="font-normal text-ink-soft" data-option-label="<?= $i ?>"><?= e($first['options'][$i] ?? '') ?></span></legend>
              <div class="flex flex-wrap gap-2">
                <?php foreach ($optionValues[$i] as $val): ?>
                  <button type="button" class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-medium transition hover:border-primary aria-[pressed=true]:border-primary aria-[pressed=true]:bg-primary aria-[pressed=true]:text-white data-[unavailable=true]:border-dashed data-[unavailable=true]:text-slate-400" data-option="<?= $i ?>" data-value="<?= e($val) ?>" aria-pressed="<?= ($first['options'][$i] ?? null) === $val ? 'true' : 'false' ?>"><?= e($val) ?></button>
                <?php endforeach; ?>
              </div>
            </fieldset>
          <?php endforeach; ?>
        <?php elseif (count($variants) > 1): ?>
          <div>
            <label for="variant-select" class="label">Opção</label>
            <select id="variant-select" class="input" data-variant-select>
              <?php foreach ($variants as $v): ?><option value="<?= $v['id'] ?>" <?= $v['available'] ? '' : 'disabled' ?> <?= ($first['id'] ?? 0) === $v['id'] ? 'selected' : '' ?>><?= e($v['title']) ?><?= $v['available'] ? '' : ' (esgotado)' ?></option><?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>

        <p class="text-sm font-medium <?= ($first['low'] ?? false) ? 'text-amber-700' : 'hidden' ?>" data-stock-note><?= ($first['low'] ?? false) ? 'Restam apenas ' . (int) $first['stock'] . ' em estoque' : '' ?></p>

        <div class="flex items-stretch gap-3">
          <div class="flex items-center rounded-xl border border-slate-300 bg-white" data-qty>
            <button type="button" class="grid h-12 w-11 place-items-center text-ink-soft hover:text-ink" data-qty-dec aria-label="Diminuir quantidade"><?= icon('minus', 'h-4 w-4') ?></button>
            <label for="qty" class="sr-only">Quantidade</label>
            <input id="qty" type="number" name="quantity" value="1" min="1" max="<?= (int) min(99, $first['stock'] ?? 99) ?>" class="h-12 w-12 border-0 p-0 text-center font-semibold focus:ring-0" data-qty-input>
            <button type="button" class="grid h-12 w-11 place-items-center text-ink-soft hover:text-ink" data-qty-inc aria-label="Aumentar quantidade"><?= icon('plus', 'h-4 w-4') ?></button>
          </div>
          <button type="submit" class="btn btn-buy btn-lg flex-1" data-add-button <?= $soldOut || !($first['available'] ?? false) ? 'disabled' : '' ?>>
            <?= icon('bag') ?> <span data-add-label><?= $soldOut ? 'Esgotado' : 'Adicionar ao carrinho' ?></span>
          </button>
        </div>
        <?php if (!$soldOut): ?>
          <button type="submit" name="buy_now" value="1" class="btn btn-primary btn-lg w-full" data-buy-now>Comprar agora</button>
        <?php elseif ($p['type'] === 'physical' && whatsapp_link()): ?>
          <a href="<?= e(whatsapp_link('Olá! Quero ser avisado(a) quando "' . $p['name'] . '" voltar ao estoque.')) ?>" target="_blank" rel="noopener" class="btn btn-outline btn-lg w-full"><?= icon('whatsapp') ?> Avise-me quando chegar</a>
        <?php endif; ?>
      </form>

      <?php if ($p['type'] === 'physical'): ?>
      <div class="mt-6 rounded-2xl border border-slate-200 bg-white p-4" data-shipping-calc>
        <p class="flex items-center gap-2 text-sm font-semibold"><?= icon('truck') ?> Calcular frete e prazo</p>
        <form class="mt-3 flex gap-2" data-shipping-form>
          <label for="cep-calc" class="sr-only">CEP</label>
          <input id="cep-calc" name="cep" inputmode="numeric" autocomplete="postal-code" maxlength="9" placeholder="00000-000" class="input input-sm flex-1" data-cep-mask>
          <button type="submit" class="btn btn-outline btn-sm">Calcular</button>
        </form>
        <a href="https://buscacepinter.correios.com.br/app/endereco/index.php" target="_blank" rel="noopener" class="mt-2 inline-block text-xs text-ink-muted underline">Não sei meu CEP</a>
        <div class="mt-3 hidden space-y-2 text-sm" data-shipping-results aria-live="polite"></div>
      </div>
      <?php endif; ?>

      <ul class="mt-6 grid gap-3 text-sm text-ink-soft sm:grid-cols-2">
        <li class="flex items-start gap-2"><span class="text-emerald-600"><?= icon('shield') ?></span>Compra segura e dados protegidos</li>
        <li class="flex items-start gap-2"><span class="text-emerald-600"><?= icon('refresh') ?></span><?= (int) setting('return_days') ?> dias para trocar ou devolver</li>
        <?php if ($p['type'] === 'digital'): ?>
          <li class="flex items-start gap-2"><span class="text-emerald-600"><?= icon('download') ?></span>Download liberado após o pagamento</li>
        <?php else: ?>
          <li class="flex items-start gap-2"><span class="text-emerald-600"><?= icon('truck') ?></span>Envio com código de rastreio</li>
        <?php endif; ?>
        <?php if ($pixPercent > 0): ?><li class="flex items-start gap-2"><span class="text-emerald-600"><?= icon('pix') ?></span><?= e(rtrim(rtrim(number_format($pixPercent, 1, ',', ''), '0'), ',')) ?>% de desconto pagando com Pix</li><?php endif; ?>
      </ul>
    </section>
  </div>

  <div class="mt-12 grid gap-10 lg:grid-cols-[1fr_380px]">
    <div class="space-y-10">
      <?php if (trim((string) $p['description_html']) !== ''): ?>
      <section aria-labelledby="desc-title">
        <h2 id="desc-title" class="text-xl font-bold sm:text-2xl">Descrição</h2>
        <div class="prose-store mt-4"><?= \Loja\Core\HtmlSanitizer::clean($p['description_html']) ?></div>
      </section>
      <?php endif; ?>
      <?php if ($p['specs']): ?>
      <section aria-labelledby="specs-title">
        <h2 id="specs-title" class="text-xl font-bold sm:text-2xl">Especificações</h2>
        <dl class="mt-4 divide-y divide-slate-100 overflow-hidden rounded-2xl border border-slate-200 bg-white text-sm">
          <?php foreach ($p['specs'] as $k => $v): ?>
            <div class="grid grid-cols-[40%_1fr] gap-4 px-4 py-3"><dt class="font-medium text-ink-soft"><?= e((string) $k) ?></dt><dd><?= e((string) $v) ?></dd></div>
          <?php endforeach; ?>
        </dl>
      </section>
      <?php endif; ?>
    </div>

    <section id="avaliacoes" aria-labelledby="rev-title" class="scroll-mt-28">
      <h2 id="rev-title" class="text-xl font-bold sm:text-2xl">Avaliações</h2>
      <?php if ((int) $p['rating_count'] > 0): ?>
        <div class="card card-pad mt-4">
          <div class="flex items-center gap-4">
            <p class="text-4xl font-extrabold"><?= e(number_format((float) $p['rating_avg'], 1, ',', '')) ?></p>
            <div><?= stars((float) $p['rating_avg'], 'h-5 w-5') ?><p class="mt-1 text-sm text-ink-muted"><?= e(plural((int) $p['rating_count'], 'avaliação', 'avaliações')) ?> de compradores verificados</p></div>
          </div>
          <div class="mt-4 space-y-1.5">
            <?php foreach ($distribution as $star => $n): $pct = (int) $p['rating_count'] ? round($n * 100 / (int) $p['rating_count']) : 0; ?>
              <div class="flex items-center gap-2 text-xs"><span class="w-3"><?= $star ?></span><?= icon('star', 'h-3.5 w-3.5 text-amber-400') ?><div class="h-2 flex-1 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full bg-amber-400" style="width: <?= (int) $pct ?>%"></div></div><span class="w-8 text-right text-ink-muted"><?= $n ?></span></div>
            <?php endforeach; ?>
          </div>
        </div>
        <ul class="mt-4 space-y-4">
          <?php foreach ($reviews as $r): ?>
            <li class="card card-pad">
              <div class="flex items-center justify-between gap-2"><?= stars((float) $r['rating']) ?><span class="text-xs text-ink-muted"><?= e(dt($r['created_at'], 'd/m/Y')) ?></span></div>
              <?php if ($r['title']): ?><p class="mt-2 font-semibold"><?= e($r['title']) ?></p><?php endif; ?>
              <?php if ($r['body']): ?><p class="mt-1 text-sm leading-6 text-ink-soft"><?= nl2br(e($r['body'])) ?></p><?php endif; ?>
              <p class="mt-3 text-xs text-ink-muted"><strong class="text-ink"><?= e($r['customer_name']) ?></strong><?php if ((int) $r['verified']): ?> · <span class="text-emerald-700">Compra verificada</span><?php endif; ?></p>
              <?php if ($r['reply']): ?><div class="mt-3 rounded-xl bg-slate-50 p-3 text-sm"><p class="text-xs font-semibold text-ink">Resposta da loja</p><p class="mt-1 text-ink-soft"><?= nl2br(e($r['reply'])) ?></p></div><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <div class="card card-pad mt-4 text-sm text-ink-muted">Este produto ainda não tem avaliações. Quem compra recebe um convite para avaliar após a entrega.</div>
      <?php endif; ?>
    </section>
  </div>

  <?php if ($related): ?>
  <section class="mt-14" aria-labelledby="rel-title">
    <h2 id="rel-title" class="mb-5 text-xl font-bold sm:text-2xl">Você também pode gostar</h2>
    <?= $this->partial('partials/product-grid', ['products' => array_slice($related, 0, 4)]) ?>
  </section>
  <?php endif; ?>
</div>

<?php if (!$soldOut): ?>
<div class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 px-4 py-3 backdrop-blur safe-bottom lg:hidden" data-sticky-buy>
  <div class="flex items-center gap-3">
    <div class="min-w-0 flex-1"><p class="truncate text-xs text-ink-muted"><?= e($p['name']) ?></p><p class="font-extrabold" data-sticky-price><?= e(money($first['price'] ?? (int) $p['price_min_cents'])) ?></p></div>
    <button type="button" class="btn btn-buy" data-sticky-add><?= icon('bag', 'h-4 w-4') ?> Comprar</button>
  </div>
</div>
<?php endif; ?>
