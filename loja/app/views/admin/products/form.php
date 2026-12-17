<?php
/** @var \Loja\Core\View $this */

use Loja\Domain\ProductAdmin;

$this->layout('layouts/admin');
$id = $p ? (int) $p['id'] : 0;
$val = static fn (string $k, mixed $default = '') => old($k, $p[$k] ?? $default);
$type = (string) $val('type', 'physical');
$optionNames = old('option_names', null);
if (!is_array($optionNames)) {
    $optionNames = $p ? ProductAdmin::optionNames((string) ($p['option_names'] ?? '')) : [];
}
$optionNames = array_values(array_pad(array_slice(array_map('strval', $optionNames), 0, 3), 3, ''));
$hasOptions = array_filter($optionNames, static fn (string $n): bool => trim($n) !== '') !== [];
$oldVariants = old('variants', null);
$rows = is_array($oldVariants) ? $oldVariants : $variants;
$cats = old('categories', null);
$selectedCats = is_array($cats) ? array_map('intval', $cats) : $selectedCategories;
$rel = old('related', null);
$related = is_array($rel) ? array_map('intval', $rel) : $related;
$cross = old('cross_sell', null);
$crossSell = is_array($cross) ? array_map('intval', $cross) : $crossSell;
$specsText = old('specs', null) ?? ($p ? ProductAdmin::specsToText(json_decode((string) ($p['specs_json'] ?? ''), true) ?: []) : '');
$disabled = $canEdit ? '' : 'disabled';

$variantRow = static function (string $key, array $v) use ($optionNames, $hasOptions, $type, $disabled): string {
    $g = static fn (string $f): string => e(is_scalar($v[$f] ?? null) ? (string) $v[$f] : '');
    $name = static fn (string $f): string => 'variants[' . e($key) . '][' . $f . ']';
    $idAttr = static fn (string $f): string => 'v-' . e($key) . '-' . $f;
    ob_start(); ?>
    <div class="rounded-xl border border-slate-200 bg-white p-4" data-variant-row>
      <input type="hidden" name="<?= $name('id') ?>" value="<?= $g('id') ?>">
      <input type="hidden" name="<?= $name('stock_orig') ?>" value="<?= $g('stock_orig') ?>">
      <input type="hidden" name="<?= $name('_delete') ?>" value="" data-delete-flag>
      <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
        <?php foreach ([1, 2, 3] as $n): ?>
          <div class="<?= trim($optionNames[$n - 1]) === '' ? 'hidden' : '' ?>" data-opt="<?= $n ?>">
            <label class="label" for="<?= $idAttr('option' . $n) ?>" data-opt-label="<?= $n ?>"><?= e($optionNames[$n - 1] ?: 'Opção ' . $n) ?></label>
            <input class="input input-sm" id="<?= $idAttr('option' . $n) ?>" name="<?= $name('option' . $n) ?>" value="<?= $g('option' . $n) ?>" maxlength="100" <?= $disabled ?>>
          </div>
        <?php endforeach; ?>
        <div>
          <label class="label" for="<?= $idAttr('price') ?>">Preço (R$)</label>
          <input class="input input-sm tabular-nums" id="<?= $idAttr('price') ?>" name="<?= $name('price') ?>" value="<?= $g('price') ?>" inputmode="decimal" placeholder="0,00" required <?= $disabled ?>>
        </div>
        <div>
          <label class="label" for="<?= $idAttr('compare_at') ?>">Preço "de" (R$)</label>
          <input class="input input-sm tabular-nums" id="<?= $idAttr('compare_at') ?>" name="<?= $name('compare_at') ?>" value="<?= $g('compare_at') ?>" inputmode="decimal" placeholder="opcional" <?= $disabled ?>>
        </div>
        <div>
          <label class="label" for="<?= $idAttr('stock') ?>">Estoque</label>
          <input class="input input-sm tabular-nums" type="number" step="1" id="<?= $idAttr('stock') ?>" name="<?= $name('stock') ?>" value="<?= $g('stock') !== '' ? $g('stock') : '0' ?>" <?= $disabled ?>>
        </div>
        <div>
          <label class="label" for="<?= $idAttr('sku') ?>">SKU (código)</label>
          <input class="input input-sm" id="<?= $idAttr('sku') ?>" name="<?= $name('sku') ?>" value="<?= $g('sku') ?>" maxlength="80" <?= $disabled ?>>
        </div>
      </div>
      <details class="mt-3">
        <summary class="cursor-pointer text-xs font-semibold text-ink-muted hover:text-ink">Mais detalhes (custo, peso, medidas, EAN)</summary>
        <div class="mt-3 grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
          <div><label class="label" for="<?= $idAttr('cost') ?>">Custo (R$)</label><input class="input input-sm" id="<?= $idAttr('cost') ?>" name="<?= $name('cost') ?>" value="<?= $g('cost') ?>" inputmode="decimal" <?= $disabled ?>></div>
          <div><label class="label" for="<?= $idAttr('gtin') ?>">EAN / GTIN</label><input class="input input-sm" id="<?= $idAttr('gtin') ?>" name="<?= $name('gtin') ?>" value="<?= $g('gtin') ?>" inputmode="numeric" maxlength="14" <?= $disabled ?>></div>
          <div><label class="label" for="<?= $idAttr('low_stock_threshold') ?>">Avisar com estoque ≤</label><input class="input input-sm" type="number" min="0" id="<?= $idAttr('low_stock_threshold') ?>" name="<?= $name('low_stock_threshold') ?>" value="<?= $g('low_stock_threshold') !== '' ? $g('low_stock_threshold') : '3' ?>" <?= $disabled ?>></div>
          <div data-physical-only class="<?= $type === 'digital' ? 'hidden' : '' ?>"><label class="label" for="<?= $idAttr('weight_g') ?>">Peso (g)</label><input class="input input-sm" type="number" min="0" id="<?= $idAttr('weight_g') ?>" name="<?= $name('weight_g') ?>" value="<?= $g('weight_g') ?>" <?= $disabled ?>></div>
          <div data-physical-only class="<?= $type === 'digital' ? 'hidden' : '' ?> sm:col-span-2">
            <span class="label">Medidas da embalagem (cm)</span>
            <div class="grid grid-cols-3 gap-1.5">
              <input class="input input-sm" aria-label="Largura (cm)" placeholder="L" name="<?= $name('width_cm') ?>" value="<?= $g('width_cm') ?>" inputmode="decimal" <?= $disabled ?>>
              <input class="input input-sm" aria-label="Altura (cm)" placeholder="A" name="<?= $name('height_cm') ?>" value="<?= $g('height_cm') ?>" inputmode="decimal" <?= $disabled ?>>
              <input class="input input-sm" aria-label="Comprimento (cm)" placeholder="C" name="<?= $name('length_cm') ?>" value="<?= $g('length_cm') ?>" inputmode="decimal" <?= $disabled ?>>
            </div>
          </div>
        </div>
        <div class="mt-3 flex flex-wrap gap-4 text-sm">
          <label class="flex items-center gap-2"><input type="hidden" name="<?= $name('track_stock') ?>" value=""><input class="checkbox" type="checkbox" name="<?= $name('track_stock') ?>" value="1" <?= !empty($v['track_stock']) ? 'checked' : '' ?> <?= $disabled ?>>Controlar estoque</label>
          <label class="flex items-center gap-2"><input type="hidden" name="<?= $name('active') ?>" value=""><input class="checkbox" type="checkbox" name="<?= $name('active') ?>" value="1" <?= !array_key_exists('active', $v) || !empty($v['active']) ? 'checked' : '' ?> <?= $disabled ?>>Disponível para venda</label>
        </div>
      </details>
      <div class="mt-3 flex justify-end <?= $hasOptions ? '' : 'hidden' ?>" data-variant-remove-wrap>
        <button type="button" class="btn btn-ghost btn-sm text-rose-700" data-variant-remove <?= $disabled ?>><?= icon('trash', 'h-4 w-4') ?>Remover variação</button>
      </div>
    </div>
    <?php return (string) ob_get_clean();
};
?>
<?php $this->start('actions'); ?>
  <a class="btn btn-ghost btn-sm" href="/admin/produtos"><?= icon('chevron-left', 'h-4 w-4') ?>Produtos</a>
  <?php if ($p): ?>
    <a class="btn btn-outline btn-sm" href="/produto/<?= e($p['slug']) ?>" target="_blank" rel="noopener"><?= icon('eye', 'h-4 w-4') ?>Ver na loja</a>
    <?php if ($canEdit): ?>
      <form method="post" action="/admin/produtos/<?= $id ?>/duplicar"><?= csrf_field() ?><button class="btn btn-outline btn-sm"><?= icon('copy', 'h-4 w-4') ?>Duplicar</button></form>
      <form method="post" action="/admin/produtos/<?= $id ?>/excluir" data-confirm="<?= $soldCount > 0 ? 'Este produto já foi vendido e será arquivado (sai da loja). Continuar?' : 'Excluir este produto definitivamente?' ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm text-rose-700"><?= icon('trash', 'h-4 w-4') ?><?= $soldCount > 0 ? 'Arquivar' : 'Excluir' ?></button></form>
    <?php endif; ?>
  <?php endif; ?>
<?php $this->end(); ?>

<?php if (!$canEdit): ?>
  <p class="mb-4 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900">Seu perfil permite consultar produtos e ajustar estoque pela lista. Para editar, peça acesso de gerente.</p>
<?php endif; ?>

<form method="post" action="<?= $p ? '/admin/produtos/' . $id : '/admin/produtos/novo' ?>" enctype="multipart/form-data" id="product-form" data-dirty-guard novalidate>
  <?= csrf_field() ?>
  <div class="grid gap-6 xl:grid-cols-3">
    <div class="space-y-6 xl:col-span-2">
      <section class="card card-pad space-y-4" aria-labelledby="basic-title">
        <h2 id="basic-title" class="font-semibold">Informações do produto</h2>
        <div>
          <label class="label" for="name">Nome</label>
          <input class="input <?= has_error('name') ? 'border-rose-400' : '' ?>" id="name" name="name" value="<?= e($val('name')) ?>" maxlength="200" required data-slug-source <?= $disabled ?>>
          <?= error_for('name') ?>
        </div>
        <div>
          <label class="label" for="short_description">Resumo <span class="font-normal text-ink-muted">(aparece perto do preço)</span></label>
          <textarea class="input" id="short_description" name="short_description" rows="2" maxlength="500" data-count="500" <?= $disabled ?>><?= e($val('short_description')) ?></textarea>
        </div>
        <div>
          <label class="label" for="description_html">Descrição completa</label>
          <textarea class="input font-mono text-xs" id="description_html" name="description_html" rows="10" data-editor <?= $disabled ?>><?= e($val('description_html')) ?></textarea>
          <p class="help">Conte benefícios, para quem é, o que vem na embalagem e como usar. Textos completos vendem mais e aparecem melhor no Google.</p>
        </div>
      </section>

      <section id="fotos" class="card card-pad" aria-labelledby="photos-title">
        <div class="flex items-baseline justify-between">
          <h2 id="photos-title" class="font-semibold">Fotos</h2>
          <span class="text-xs text-ink-muted"><?= count($images) ?>/<?= ProductAdmin::MAX_IMAGES ?> · a primeira é a capa</span>
        </div>
        <?php if ($images): ?>
          <ul class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4" data-image-list data-reorder-url="/admin/produtos/<?= $id ?>/imagens/ordem">
            <?php foreach ($images as $i => $img): ?>
              <li class="group relative overflow-hidden rounded-xl border border-slate-200 bg-slate-50" data-image-id="<?= (int) $img['id'] ?>">
                <img src="<?= e(img_url($img['file'], 400)) ?>" alt="<?= e($img['alt'] ?? '') ?>" class="aspect-square w-full object-cover" loading="lazy">
                <span class="absolute left-2 top-2 rounded-full bg-ink/80 px-2 py-0.5 text-[11px] font-semibold text-white <?= $i === 0 ? '' : 'hidden' ?>" data-cover-badge>Capa</span>
                <?php if ($canEdit): ?>
                <div class="flex items-center justify-between gap-1 border-t border-slate-200 bg-white p-1.5">
                  <div class="flex gap-1">
                    <button type="button" class="rounded-lg p-1.5 text-ink-soft hover:bg-slate-100" data-move="-1" aria-label="Mover para a esquerda"><?= icon('chevron-left', 'h-4 w-4') ?></button>
                    <button type="button" class="rounded-lg p-1.5 text-ink-soft hover:bg-slate-100" data-move="1" aria-label="Mover para a direita"><?= icon('chevron-right', 'h-4 w-4') ?></button>
                  </div>
                  <button class="rounded-lg p-1.5 text-rose-700 hover:bg-rose-50" formaction="/admin/produtos/<?= $id ?>/imagens/<?= (int) $img['id'] ?>/excluir" formmethod="post" formnovalidate data-ajax-remove="li" data-confirm-click="Remover esta foto?" aria-label="Remover foto"><?= icon('trash', 'h-4 w-4') ?></button>
                </div>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($canEdit): ?>
          <label class="mt-4 flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-slate-300 px-4 py-6 text-center hover:border-primary hover:bg-slate-50" data-dropzone>
            <?= icon('image', 'h-7 w-7 text-ink-muted') ?>
            <span class="mt-2 text-sm font-semibold">Adicionar fotos</span>
            <span class="text-xs text-ink-muted">JPG, PNG ou WebP até 12 MB. Use fundo claro e mostre o produto de vários ângulos.</span>
            <input type="file" name="images[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple class="sr-only" data-file-preview>
            <span class="mt-2 text-xs font-medium text-primary" data-file-names></span>
          </label>
          <p class="help">As fotos são otimizadas automaticamente e enviadas ao salvar.</p>
        <?php endif; ?>
      </section>

      <section id="variacoes" class="card card-pad" aria-labelledby="variants-title">
        <h2 id="variants-title" class="font-semibold">Preço, estoque e variações</h2>
        <p class="mt-1 text-sm text-ink-muted">O produto tem opções como cor ou tamanho? Dê nome às opções e crie uma variação para cada combinação.</p>
        <div class="mt-4 grid gap-3 sm:grid-cols-3">
          <?php foreach ([1, 2, 3] as $n): ?>
            <div>
              <label class="label" for="option_name_<?= $n ?>">Opção <?= $n ?></label>
              <input class="input input-sm" id="option_name_<?= $n ?>" name="option_names[]" value="<?= e($optionNames[$n - 1]) ?>" maxlength="40" placeholder="<?= ['Ex.: Cor', 'Ex.: Tamanho', 'Ex.: Material'][$n - 1] ?>" data-option-name="<?= $n ?>" <?= $disabled ?>>
            </div>
          <?php endforeach; ?>
        </div>
        <?= error_for('option_names') ?>
        <?php if (has_error('variants')): ?><div class="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert"><?= e(\Loja\Core\Session::errors()['variants']) ?></div><?php endif; ?>
        <div class="mt-4 space-y-3" data-variants>
          <?php $k = 0; foreach ($rows as $row): ?>
            <?php if (!is_array($row) || (!empty($row['_delete']) && empty($row['id']))) { continue; } ?>
            <?php if (!empty($row['_delete'])): ?>
              <input type="hidden" name="variants[d<?= $k ?>][id]" value="<?= (int) $row['id'] ?>"><input type="hidden" name="variants[d<?= $k ?>][_delete]" value="1">
            <?php else: ?>
              <?= $variantRow('r' . $k, $row) ?>
            <?php endif; ?>
          <?php $k++; endforeach; ?>
        </div>
        <template data-variant-template><?= $variantRow('__KEY__', ['id' => '', 'track_stock' => $type === 'digital' ? '' : '1', 'active' => '1', 'stock' => '0', 'stock_orig' => '0', 'low_stock_threshold' => '3']) ?></template>
        <?php if ($canEdit): ?>
          <button type="button" class="btn btn-outline btn-sm mt-3 <?= $hasOptions ? '' : 'hidden' ?>" data-variant-add><?= icon('plus', 'h-4 w-4') ?>Adicionar variação</button>
        <?php endif; ?>
        <p class="help mt-3">Preço "de" aparece riscado quando é maior que o preço — use só para promoções reais. Estoque zerado mostra o produto como esgotado.</p>
      </section>

      <section id="arquivos" class="card card-pad <?= $type === 'digital' ? '' : 'hidden' ?>" data-digital-only aria-labelledby="files-title">
        <h2 id="files-title" class="font-semibold">Arquivos para download</h2>
        <p class="mt-1 text-sm text-ink-muted">Liberados ao cliente logo após a aprovação do pagamento, com links pessoais e limite de downloads.</p>
        <?php if ($files): ?>
          <ul class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200">
            <?php foreach ($files as $file): ?>
              <li class="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
                <span class="flex min-w-0 items-center gap-2"><?= icon('doc', 'h-4 w-4 shrink-0 text-ink-muted') ?><span class="truncate"><?= e($file['original_name']) ?></span><span class="shrink-0 text-xs text-ink-muted"><?= e(number_format((int) $file['size_bytes'] / 1048576, 1, ',', '.')) ?> MB</span></span>
                <?php if ($canEdit): ?><button class="rounded-lg p-1.5 text-rose-700 hover:bg-rose-50" formaction="/admin/produtos/<?= $id ?>/arquivos/<?= (int) $file['id'] ?>/excluir" formmethod="post" formnovalidate data-ajax-remove="li" data-confirm-click="Remover este arquivo? Clientes que já compraram perdem o acesso a ele." aria-label="Remover arquivo"><?= icon('trash', 'h-4 w-4') ?></button><?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($canEdit): ?>
          <label class="mt-3 block">
            <span class="label">Enviar arquivos</span>
            <input class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-semibold hover:file:bg-slate-200" type="file" name="digital_files[]" multiple accept=".pdf,.zip,.epub,.mp3,.mp4,.docx,.xlsx,.pptx,.png,.jpg,.jpeg">
          </label>
          <p class="help">PDF, ZIP, EPUB, MP3, MP4, DOCX, XLSX, PPTX, PNG ou JPG. Os arquivos ficam fora da pasta pública do site.</p>
        <?php endif; ?>
      </section>

      <section class="card card-pad" aria-labelledby="specs-title">
        <h2 id="specs-title" class="font-semibold">Especificações técnicas</h2>
        <label class="label mt-3" for="specs">Uma por linha, no formato <code class="rounded bg-slate-100 px-1">Nome: valor</code></label>
        <textarea class="input font-mono text-sm" id="specs" name="specs" rows="5" placeholder="Material: Madeira MDF&#10;Idade indicada: a partir de 4 anos&#10;Conteúdo: 111 peças" <?= $disabled ?>><?= e((string) $specsText) ?></textarea>
      </section>

      <section class="card card-pad space-y-4" aria-labelledby="seo-title">
        <div>
          <h2 id="seo-title" class="font-semibold">Google e redes sociais</h2>
          <p class="mt-1 text-sm text-ink-muted">Opcional: por padrão usamos o nome e o resumo do produto.</p>
        </div>
        <div class="rounded-xl border border-slate-200 p-4" aria-hidden="true" data-seo-preview>
          <p class="truncate text-xs text-emerald-800"><?= e(abs_url('/produto/')) ?><span data-seo-preview-slug><?= e((string) $val('slug')) ?></span></p>
          <p class="mt-1 truncate text-lg text-[#1a0dab]" data-seo-preview-title><?= e((string) ($val('seo_title') ?: $val('name'))) ?></p>
          <p class="mt-1 line-clamp-2 text-sm text-ink-soft" data-seo-preview-desc><?= e((string) ($val('seo_description') ?: $val('short_description'))) ?></p>
        </div>
        <div>
          <label class="label" for="seo_title">Título para o Google</label>
          <input class="input input-sm" id="seo_title" name="seo_title" value="<?= e($val('seo_title')) ?>" maxlength="200" data-count="60" <?= $disabled ?>>
        </div>
        <div>
          <label class="label" for="seo_description">Descrição para o Google</label>
          <textarea class="input input-sm" id="seo_description" name="seo_description" rows="2" maxlength="320" data-count="160" <?= $disabled ?>><?= e($val('seo_description')) ?></textarea>
        </div>
        <div>
          <label class="label" for="slug">Endereço (URL)</label>
          <div class="flex items-center gap-1 text-sm"><span class="shrink-0 text-ink-muted">/produto/</span><input class="input input-sm" id="slug" name="slug" value="<?= e($val('slug')) ?>" maxlength="200" data-slug <?= $disabled ?>></div>
          <p class="help">Deixe em branco para gerar a partir do nome. Mudar o endereço de um produto já divulgado quebra links antigos.</p>
        </div>
      </section>
    </div>

    <div class="space-y-6">
      <section class="card card-pad space-y-4 xl:sticky xl:top-20" aria-labelledby="pub-title">
        <h2 id="pub-title" class="font-semibold">Publicação</h2>
        <div>
          <label class="label" for="status">Situação</label>
          <select class="input input-sm" id="status" name="status" <?= $disabled ?>>
            <?php foreach (ProductAdmin::STATUS as $k => $l): ?><option value="<?= e($k) ?>" <?= $val('status', 'draft') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
          </select>
          <p class="help">Rascunho e arquivado não aparecem na loja.</p>
        </div>
        <fieldset>
          <legend class="label">Tipo</legend>
          <div class="grid grid-cols-2 gap-2">
            <?php foreach (['physical' => ['Físico', 'truck'], 'digital' => ['Digital', 'download']] as $k => [$l, $ic]): ?>
              <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/5">
                <input class="radio" type="radio" name="type" value="<?= $k ?>" <?= $type === $k ? 'checked' : '' ?> data-type-radio <?= $disabled ?>><?= icon($ic, 'h-4 w-4 text-ink-muted') ?><?= $l ?>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <label class="flex items-center gap-2 text-sm"><input type="hidden" name="featured" value=""><input class="checkbox" type="checkbox" name="featured" value="1" <?= $val('featured') ? 'checked' : '' ?> <?= $disabled ?>>Destacar na página inicial</label>
        <?php if ($canEdit): ?>
          <button class="btn btn-primary w-full"><?= icon('check', 'h-4 w-4') ?><?= $p ? 'Salvar alterações' : 'Criar produto' ?></button>
        <?php endif; ?>
        <?php if ($p): ?>
          <p class="text-xs text-ink-muted">Criado em <?= e(dt($p['created_at'])) ?> · <?= (int) $p['sales_count'] ?> vendidos · <?= (int) $p['views_count'] ?> visualizações</p>
        <?php endif; ?>
      </section>

      <section class="card card-pad space-y-4" aria-labelledby="org-title">
        <h2 id="org-title" class="font-semibold">Organização</h2>
        <fieldset>
          <legend class="label">Categorias</legend>
          <input type="hidden" name="categories[]" value="">
          <?php if (!$categoryTree): ?>
            <p class="text-sm text-ink-muted">Nenhuma categoria. <a class="link" href="/admin/categorias">Criar categorias</a></p>
          <?php else: ?>
            <div class="max-h-60 space-y-1 overflow-y-auto rounded-xl border border-slate-200 p-3">
              <?php foreach ($categoryTree as $c): ?>
                <label class="flex items-center gap-2 text-sm" style="padding-left: <?= $c['depth'] * 1.1 ?>rem">
                  <input class="checkbox" type="checkbox" name="categories[]" value="<?= $c['id'] ?>" <?= in_array($c['id'], $selectedCats, true) ? 'checked' : '' ?> <?= $disabled ?>><?= e($c['name']) ?>
                </label>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </fieldset>
        <div>
          <label class="label" for="brand">Marca</label>
          <input class="input input-sm" id="brand" name="brand" value="<?= e($val('brand')) ?>" maxlength="120" <?= $disabled ?>>
        </div>
        <div>
          <label class="label" for="tags">Palavras-chave da busca</label>
          <input class="input input-sm" id="tags" name="tags" value="<?= e($val('tags')) ?>" maxlength="500" placeholder="alfabetização, educação infantil" <?= $disabled ?>>
          <p class="help">Separe por vírgulas. Ajuda clientes a encontrarem o produto.</p>
        </div>
        <div>
          <label class="label" for="google_category">Categoria do Google Shopping</label>
          <input class="input input-sm" id="google_category" name="google_category" value="<?= e($val('google_category')) ?>" maxlength="255" placeholder="Ex.: Brinquedos e jogos > Brinquedos educativos" <?= $disabled ?>>
        </div>
      </section>

      <?php foreach (['related' => ['Produtos relacionados', 'Aparecem em "Você também pode gostar" na página do produto.', $related], 'cross_sell' => ['Compre junto (carrinho)', 'Sugeridos no carrinho quando este produto é adicionado.', $crossSell]] as $field => [$label, $help, $selected]): ?>
        <section class="card card-pad" aria-labelledby="<?= $field ?>-title">
          <h2 id="<?= $field ?>-title" class="font-semibold"><?= e($label) ?></h2>
          <p class="mt-1 text-xs text-ink-muted"><?= e($help) ?> Sem seleção, sugerimos automaticamente.</p>
          <input type="hidden" name="<?= $field ?>[]" value="">
          <?php if ($allProducts): ?>
            <input class="input input-sm mt-3" type="search" placeholder="Filtrar produtos…" aria-label="Filtrar produtos" data-filter-list="<?= $field ?>-list">
            <div class="mt-2 max-h-52 space-y-1 overflow-y-auto rounded-xl border border-slate-200 p-3" id="<?= $field ?>-list">
              <?php foreach ($allProducts as $op): ?>
                <label class="flex items-center gap-2 text-sm" data-filter-item><input class="checkbox" type="checkbox" name="<?= $field ?>[]" value="<?= (int) $op['id'] ?>" <?= in_array((int) $op['id'], $selected, true) ? 'checked' : '' ?> <?= $disabled ?>><span class="truncate"><?= e($op['name']) ?></span></label>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <p class="mt-3 text-sm text-ink-muted">Cadastre outros produtos para relacionar.</p>
          <?php endif; ?>
        </section>
      <?php endforeach; ?>
    </div>
  </div>
</form>
