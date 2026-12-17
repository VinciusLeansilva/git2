<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\App;
use Loja\Core\Csv;
use Loja\Core\DB;
use Loja\Core\HtmlSanitizer;
use Loja\Core\Image;
use Loja\Core\Money;
use Loja\Core\Str;
use Loja\Core\ValidationException;
use Throwable;

/**
 * Cadastro de produtos pelo painel: validação, variações, estoque, categorias,
 * produtos relacionados, imagens e importação/exportação por planilha.
 */
final class ProductAdmin
{
    public const STATUS = ['active' => 'Publicado', 'draft' => 'Rascunho', 'archived' => 'Arquivado'];
    public const TYPES = ['physical' => 'Produto físico', 'digital' => 'Produto digital (download)'];
    public const MAX_IMAGES = 12;
    private const MAX_VARIANTS = 100;

    public const CSV_COLUMNS = [
        'slug', 'nome', 'tipo', 'status', 'destaque', 'categorias', 'marca', 'resumo', 'descricao_html', 'tags',
        'opcoes', 'variacao', 'opcao1', 'opcao2', 'opcao3', 'sku', 'gtin', 'preco', 'preco_de', 'custo', 'estoque',
        'controlar_estoque', 'peso_g', 'largura_cm', 'altura_cm', 'comprimento_cm', 'seo_titulo', 'seo_descricao', 'categoria_google',
    ];

    /**
     * Cria ou atualiza um produto e suas variações.
     *
     * Chaves ausentes em categories, related, cross_sell e specs mantêm o valor atual
     * (o formulário sempre as envia; a importação por planilha não).
     *
     * @param array<string,mixed> $in
     */
    public static function save(array $in, ?int $id = null): int
    {
        $current = $id ? DB::one('SELECT * FROM products WHERE id = ?', [$id]) : null;
        if ($id && !$current) {
            throw ValidationException::one('id', 'Produto não encontrado.');
        }
        $errors = [];
        $name = self::text($in['name'] ?? '', 200);
        if (mb_strlen($name) < 2) {
            $errors['name'] = 'Informe o nome do produto.';
        }
        $type = (string) ($in['type'] ?? 'physical');
        $type = isset(self::TYPES[$type]) ? $type : 'physical';
        $status = (string) ($in['status'] ?? 'draft');
        $status = isset(self::STATUS[$status]) ? $status : 'draft';
        $optionNames = self::optionNames($in['option_names'] ?? []);
        $variants = self::parseVariants(is_array($in['variants'] ?? null) ? $in['variants'] : [], $optionNames, $type, $id, $errors);

        $slugSource = trim((string) ($in['slug'] ?? '')) !== '' ? (string) $in['slug'] : $name;
        $slug = self::uniqueSlug('products', Str::slug($slugSource, 200), $id);

        if ($errors) {
            throw new ValidationException($errors);
        }

        $data = [
            'type' => $type,
            'name' => $name,
            'slug' => $slug,
            'brand' => self::nullable($in['brand'] ?? '', 120),
            'short_description' => self::nullable($in['short_description'] ?? '', 500),
            'description_html' => self::nullable(HtmlSanitizer::clean((string) ($in['description_html'] ?? '')), 200000),
            'tags' => self::nullable($in['tags'] ?? '', 500),
            'status' => $status,
            'featured' => !empty($in['featured']) ? 1 : 0,
            'option_names' => $optionNames ? implode('|', $optionNames) : null,
            'google_category' => self::nullable($in['google_category'] ?? '', 255),
            'seo_title' => self::nullable($in['seo_title'] ?? '', 200),
            'seo_description' => self::nullable($in['seo_description'] ?? '', 320),
        ];
        if (array_key_exists('specs', $in)) {
            $specs = self::parseSpecs((string) $in['specs']);
            $data['specs_json'] = $specs ? json_encode($specs, JSON_UNESCAPED_UNICODE) : null;
        }
        if ($status === 'active' && empty($current['published_at'])) {
            $data['published_at'] = DB::now();
        }

        $categoryIds = array_key_exists('categories', $in) ? self::existingIds('categories', $in['categories']) : null;
        $relatedIds = array_key_exists('related', $in) ? self::existingIds('products', $in['related'], $id) : null;
        $crossIds = array_key_exists('cross_sell', $in) ? self::existingIds('products', $in['cross_sell'], $id) : null;

        return (int) DB::tx(static function () use ($id, $data, $variants, $categoryIds, $relatedIds, $crossIds): int {
            if ($id) {
                DB::update('products', $data, 'id = ?', [$id]);
            } else {
                $id = DB::insert('products', $data);
            }
            self::syncVariants($id, $variants);
            if ($categoryIds !== null) {
                DB::exec('DELETE FROM product_categories WHERE product_id = ?', [$id]);
                foreach ($categoryIds as $cid) {
                    DB::insert('product_categories', ['product_id' => $id, 'category_id' => $cid]);
                }
            }
            foreach (['related' => $relatedIds, 'cross_sell' => $crossIds] as $kind => $ids) {
                if ($ids === null) {
                    continue;
                }
                DB::exec('DELETE FROM product_relations WHERE product_id = ? AND kind = ?', [$id, $kind]);
                foreach (array_slice($ids, 0, 12) as $pos => $rid) {
                    DB::insert('product_relations', ['product_id' => $id, 'related_id' => $rid, 'kind' => $kind, 'position' => $pos]);
                }
            }
            Catalog::refreshAggregates($id);
            Catalog::resetCache();
            return $id;
        });
    }

    /** @return list<string> até 3 nomes de opção (ex.: Cor, Tamanho) */
    public static function optionNames(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : preg_split('/[|,]/', (string) $raw);
        $names = [];
        foreach ((array) $list as $n) {
            $n = self::text($n, 40);
            if ($n !== '' && !in_array(mb_strtolower($n), array_map('mb_strtolower', $names), true)) {
                $names[] = $n;
            }
        }
        return array_slice($names, 0, 3);
    }

    /**
     * @param array<int|string,mixed> $rows
     * @param list<string> $optionNames
     * @param array<string,string> $errors
     * @return list<array<string,mixed>>
     */
    private static function parseVariants(array $rows, array $optionNames, string $type, ?int $productId, array &$errors): array
    {
        $out = [];
        $skus = [];
        $combos = [];
        $owned = $productId ? array_map('intval', DB::col('SELECT id FROM product_variants WHERE product_id = ?', [$productId])) : [];
        $n = 0;
        foreach (array_values($rows) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $vid = (int) ($r['id'] ?? 0);
            if ($vid && !in_array($vid, $owned, true)) {
                $vid = 0;
            }
            if (!empty($r['_delete'])) {
                if ($vid) {
                    $out[] = ['id' => $vid, '_delete' => true];
                }
                continue;
            }
            $blank = trim((string) ($r['price'] ?? '')) === '' && trim((string) ($r['sku'] ?? '')) === ''
                && trim((string) ($r['title'] ?? '')) === '' && trim((string) ($r['option1'] ?? '')) === '';
            if ($blank && !$vid) {
                continue;
            }
            $n++;
            $label = 'Variação ' . $n;
            if ($n > self::MAX_VARIANTS) {
                $errors['variants'] = 'Máximo de ' . self::MAX_VARIANTS . ' variações por produto.';
                break;
            }
            $price = Money::parse((string) ($r['price'] ?? ''));
            if ($price === null || $price <= 0) {
                $errors['variants'] ??= $label . ': informe um preço maior que zero.';
            }
            $compare = Money::parse((string) ($r['compare_at'] ?? ''));
            $compare = ($compare !== null && $price !== null && $compare > $price) ? $compare : null;
            $cost = Money::parse((string) ($r['cost'] ?? ''));
            $cost = ($cost !== null && $cost >= 0) ? $cost : null;

            $options = [null, null, null];
            foreach ($optionNames as $i => $optName) {
                $val = self::text($r['option' . ($i + 1)] ?? '', 100);
                if ($val === '') {
                    $errors['variants'] ??= $label . ': preencha "' . $optName . '".';
                }
                $options[$i] = $val !== '' ? $val : null;
            }
            if ($optionNames) {
                $title = implode(' / ', array_filter($options, static fn ($o) => $o !== null));
                $key = mb_strtolower($title);
                if ($key !== '' && isset($combos[$key])) {
                    $errors['variants'] ??= 'Há duas variações iguais: ' . $title . '.';
                }
                $combos[$key] = true;
            } else {
                $title = self::text($r['title'] ?? '', 200) ?: 'Padrão';
            }

            $sku = self::text($r['sku'] ?? '', 80);
            if ($sku !== '') {
                $k = mb_strtolower($sku);
                if (isset($skus[$k])) {
                    $errors['variants'] ??= 'O SKU ' . $sku . ' está repetido.';
                }
                $skus[$k] = true;
                $taken = DB::val('SELECT product_id FROM product_variants WHERE sku = ?' . ($vid ? ' AND id <> ' . $vid : ''), [$sku]);
                if ($taken !== null && (int) $taken !== (int) $productId) {
                    $errors['variants'] ??= 'O SKU ' . $sku . ' já é usado por outro produto.';
                } elseif ($taken !== null && !$vid) {
                    $errors['variants'] ??= 'O SKU ' . $sku . ' já existe neste produto.';
                }
            }
            $gtin = Str::digits((string) ($r['gtin'] ?? ''));
            if ($gtin !== '' && !in_array(strlen($gtin), [8, 12, 13, 14], true)) {
                $errors['variants'] ??= $label . ': GTIN/EAN deve ter 8, 12, 13 ou 14 dígitos.';
            }
            $track = array_key_exists('track_stock', $r) ? !empty($r['track_stock']) : $type === 'physical';
            $out[] = [
                'id' => $vid,
                'title' => $title,
                'option1' => $options[0],
                'option2' => $options[1],
                'option3' => $options[2],
                'sku' => $sku !== '' ? $sku : null,
                'gtin' => $gtin !== '' ? $gtin : null,
                'price_cents' => (int) $price,
                'compare_at_cents' => $compare,
                'cost_cents' => $cost,
                'track_stock' => $track ? 1 : 0,
                'stock' => max(-99999, min(999999, (int) ($r['stock'] ?? 0))),
                'stock_orig' => array_key_exists('stock_orig', $r) && is_numeric($r['stock_orig']) ? (int) $r['stock_orig'] : null,
                'low_stock_threshold' => max(0, min(9999, (int) ($r['low_stock_threshold'] ?? 3))),
                'weight_g' => $type === 'digital' ? 0 : max(0, min(1000000, (int) ($r['weight_g'] ?? 0))),
                'width_cm' => self::decimal($r['width_cm'] ?? null),
                'height_cm' => self::decimal($r['height_cm'] ?? null),
                'length_cm' => self::decimal($r['length_cm'] ?? null),
                'active' => array_key_exists('active', $r) ? (!empty($r['active']) ? 1 : 0) : 1,
                'position' => $n - 1,
            ];
        }
        $active = array_filter($out, static fn (array $v): bool => empty($v['_delete']) && $v['active']);
        if (!$active && !isset($errors['variants'])) {
            $errors['variants'] = 'O produto precisa de pelo menos uma variação ativa com preço.';
        }
        if (!$optionNames && count(array_filter($out, static fn (array $v): bool => empty($v['_delete']))) > 1 && !isset($errors['variants'])) {
            $errors['option_names'] = 'Para ter mais de uma variação, informe o nome da opção (ex.: Cor ou Tamanho).';
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $variants */
    private static function syncVariants(int $productId, array $variants): void
    {
        foreach ($variants as $v) {
            if (!empty($v['_delete'])) {
                $used = (int) DB::val('SELECT COUNT(*) FROM order_items WHERE variant_id = ?', [$v['id']]);
                if ($used > 0) {
                    DB::exec('UPDATE product_variants SET active = 0, sku = NULL WHERE id = ? AND product_id = ?', [$v['id'], $productId]);
                } else {
                    DB::exec('DELETE FROM product_variants WHERE id = ? AND product_id = ?', [$v['id'], $productId]);
                }
            }
        }
        // Libera os SKUs antes de regravar: permite trocar SKUs entre variações sem violar a chave única.
        $keep = array_values(array_filter(array_map(static fn (array $v): int => empty($v['_delete']) ? (int) $v['id'] : 0, $variants)));
        if ($keep) {
            DB::exec('UPDATE product_variants SET sku = NULL WHERE product_id = ? AND id IN (' . DB::in($keep) . ')', array_merge([$productId], $keep));
        }
        foreach ($variants as $v) {
            if (!empty($v['_delete'])) {
                continue;
            }
            $stock = (int) $v['stock'];
            $orig = $v['stock_orig'];
            $row = $v;
            unset($row['id'], $row['stock'], $row['stock_orig']);
            if ($v['id']) {
                DB::update('product_variants', $row, 'id = ? AND product_id = ?', [$v['id'], $productId]);
                $current = (int) DB::val('SELECT stock FROM product_variants WHERE id = ? FOR UPDATE', [$v['id']]);
                // Ajuste relativo ao que o administrador viu na tela: preserva reservas feitas enquanto editava.
                $delta = $orig !== null ? $stock - $orig : $stock - $current;
                if ($delta !== 0) {
                    Orders::moveStock((int) $v['id'], $delta, 'ajuste manual');
                }
            } else {
                $row['product_id'] = $productId;
                $row['stock'] = 0;
                $newId = DB::insert('product_variants', $row);
                if ($stock !== 0) {
                    Orders::moveStock($newId, $stock, 'estoque inicial');
                }
            }
        }
    }

    /** Altera o estoque de uma variação direto na listagem. */
    public static function quickStock(int $variantId, int $newStock, ?int $seen): int
    {
        return (int) DB::tx(static function () use ($variantId, $newStock, $seen): int {
            $v = DB::one('SELECT id, product_id, stock FROM product_variants WHERE id = ? FOR UPDATE', [$variantId]);
            if (!$v) {
                throw ValidationException::one('stock', 'Variação não encontrada.');
            }
            $newStock = max(-99999, min(999999, $newStock));
            $delta = $seen !== null ? $newStock - $seen : $newStock - (int) $v['stock'];
            if ($delta !== 0) {
                Orders::moveStock($variantId, $delta, 'ajuste manual');
                Catalog::refreshAggregates((int) $v['product_id']);
            }
            return (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$variantId]);
        });
    }

    /** Duplica produto como rascunho (imagens e arquivos digitais são copiados). */
    public static function duplicate(int $id): int
    {
        $p = DB::one('SELECT * FROM products WHERE id = ?', [$id]);
        if (!$p) {
            throw ValidationException::one('id', 'Produto não encontrado.');
        }
        return (int) DB::tx(static function () use ($p, $id): int {
            $copy = $p;
            unset($copy['id'], $copy['created_at'], $copy['updated_at']);
            $copy['name'] = mb_substr('Cópia de ' . $p['name'], 0, 200);
            $copy['slug'] = self::uniqueSlug('products', Str::slug($p['slug'] . '-copia', 200), null);
            $copy['status'] = 'draft';
            $copy['is_demo'] = 0;
            $copy['sales_count'] = 0;
            $copy['views_count'] = 0;
            $copy['rating_avg'] = 0;
            $copy['rating_count'] = 0;
            $copy['published_at'] = null;
            $newId = DB::insert('products', $copy);
            foreach (DB::all('SELECT * FROM product_variants WHERE product_id = ? AND active = 1 ORDER BY position, id', [$id]) as $v) {
                unset($v['id'], $v['created_at'], $v['updated_at']);
                $v['product_id'] = $newId;
                $v['sku'] = null;
                $v['stock'] = 0;
                DB::insert('product_variants', $v);
            }
            DB::exec('INSERT INTO product_categories (product_id, category_id) SELECT ?, category_id FROM product_categories WHERE product_id = ?', [$newId, $id]);
            DB::exec('INSERT INTO product_relations (product_id, related_id, kind, position) SELECT ?, related_id, kind, position FROM product_relations WHERE product_id = ? AND related_id <> ?', [$newId, $id, $newId]);
            foreach (DB::all('SELECT * FROM product_images WHERE product_id = ? ORDER BY position, id', [$id]) as $img) {
                $file = self::copyImageFiles((string) $img['file']);
                if ($file !== null) {
                    DB::insert('product_images', ['product_id' => $newId, 'file' => $file, 'alt' => $img['alt'], 'width' => $img['width'], 'height' => $img['height'], 'position' => $img['position']]);
                }
            }
            foreach (DB::all('SELECT * FROM product_files WHERE product_id = ?', [$id]) as $f) {
                $dir = App::storagePath('private/files');
                $src = $dir . '/' . basename((string) $f['stored_name']);
                $ext = pathinfo((string) $f['stored_name'], PATHINFO_EXTENSION);
                $stored = Str::token(16) . ($ext !== '' ? '.' . $ext : '');
                if (is_file($src) && @copy($src, $dir . '/' . $stored)) {
                    DB::insert('product_files', ['product_id' => $newId, 'original_name' => $f['original_name'], 'stored_name' => $stored, 'size_bytes' => $f['size_bytes'], 'mime' => $f['mime']]);
                }
            }
            Catalog::refreshAggregates($newId);
            return $newId;
        });
    }

    private static function copyImageFiles(string $file): ?string
    {
        $base = dirname($file) . '/' . Str::token(10);
        foreach (Image::SIZES as $size) {
            $src = App::publicPath('uploads/' . $file . '-' . $size . '.webp');
            if (!is_file($src) || !@copy($src, App::publicPath('uploads/' . $base . '-' . $size . '.webp'))) {
                return null;
            }
        }
        return $base;
    }

    /**
     * Exclui o produto. Produtos que já foram vendidos são arquivados para preservar o histórico.
     * @return 'deleted'|'archived'
     */
    public static function delete(int $id): string
    {
        $sold = (int) DB::val('SELECT COUNT(*) FROM order_items WHERE product_id = ?', [$id]);
        if ($sold > 0) {
            DB::exec("UPDATE products SET status = 'archived', featured = 0 WHERE id = ?", [$id]);
            Catalog::resetCache();
            return 'archived';
        }
        $images = DB::col('SELECT file FROM product_images WHERE product_id = ?', [$id]);
        $files = DB::col('SELECT id FROM product_files WHERE product_id = ?', [$id]);
        foreach ($files as $fid) {
            Downloads::deleteFile((int) $fid);
        }
        DB::exec('DELETE FROM products WHERE id = ?', [$id]);
        foreach ($images as $file) {
            Image::delete((string) $file);
        }
        Catalog::resetCache();
        return 'deleted';
    }

    /**
     * @param array<int,array<string,mixed>> $uploads
     * @return array{added:int,errors:list<string>}
     */
    public static function addImages(int $productId, array $uploads, string $alt): array
    {
        $count = (int) DB::val('SELECT COUNT(*) FROM product_images WHERE product_id = ?', [$productId]);
        $pos = (int) DB::val('SELECT COALESCE(MAX(position), -1) FROM product_images WHERE product_id = ?', [$productId]);
        $added = 0;
        $errors = [];
        foreach ($uploads as $up) {
            if (($up['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($count >= self::MAX_IMAGES) {
                $errors[] = 'Limite de ' . self::MAX_IMAGES . ' imagens por produto.';
                break;
            }
            try {
                $img = Image::storeUpload($up, 'products');
                DB::insert('product_images', [
                    'product_id' => $productId, 'file' => $img['file'], 'alt' => mb_substr($alt, 0, 200),
                    'width' => $img['width'], 'height' => $img['height'], 'position' => ++$pos,
                ]);
                $count++;
                $added++;
            } catch (ValidationException $e) {
                $errors[] = basename((string) ($up['name'] ?? 'imagem')) . ': ' . $e->getMessage();
            }
        }
        return ['added' => $added, 'errors' => $errors];
    }

    public static function deleteImage(int $productId, int $imageId): bool
    {
        $file = DB::val('SELECT file FROM product_images WHERE id = ? AND product_id = ?', [$imageId, $productId]);
        if ($file === null) {
            return false;
        }
        DB::exec('DELETE FROM product_images WHERE id = ?', [$imageId]);
        Image::delete((string) $file);
        return true;
    }

    /** @param list<int|string> $ids nova ordem das imagens */
    public static function reorderImages(int $productId, array $ids): void
    {
        $owned = array_map('intval', DB::col('SELECT id FROM product_images WHERE product_id = ?', [$productId]));
        $pos = 0;
        foreach ($ids as $id) {
            $id = (int) $id;
            if (in_array($id, $owned, true)) {
                DB::exec('UPDATE product_images SET position = ? WHERE id = ?', [$pos++, $id]);
            }
        }
    }

    // ---------------------------------------------------------------- planilhas

    /** @return \Generator<int,list<mixed>> */
    public static function exportRows(): \Generator
    {
        $cats = [];
        foreach (DB::all('SELECT pc.product_id, c.name FROM product_categories pc JOIN categories c ON c.id = pc.category_id ORDER BY c.position') as $r) {
            $cats[(int) $r['product_id']][] = (string) $r['name'];
        }
        $products = DB::all('SELECT * FROM products WHERE is_demo = 0 ORDER BY id');
        foreach ($products as $p) {
            $first = true;
            foreach (DB::all('SELECT * FROM product_variants WHERE product_id = ? AND active = 1 ORDER BY position, id', [$p['id']]) as $v) {
                yield [
                    $p['slug'], $p['name'], $p['type'] === 'digital' ? 'digital' : 'fisico', $p['status'], $first && $p['featured'] ? '1' : ($first ? '0' : ''),
                    $first ? implode('|', $cats[(int) $p['id']] ?? []) : '', $first ? $p['brand'] : '', $first ? $p['short_description'] : '',
                    $first ? $p['description_html'] : '', $first ? $p['tags'] : '', $p['option_names'], $v['title'], $v['option1'], $v['option2'], $v['option3'],
                    $v['sku'], $v['gtin'], Money::format((int) $v['price_cents'], false),
                    $v['compare_at_cents'] !== null ? Money::format((int) $v['compare_at_cents'], false) : '',
                    $v['cost_cents'] !== null ? Money::format((int) $v['cost_cents'], false) : '',
                    (int) $v['stock'], (int) $v['track_stock'], (int) $v['weight_g'], $v['width_cm'], $v['height_cm'], $v['length_cm'],
                    $first ? $p['seo_title'] : '', $first ? $p['seo_description'] : '', $first ? $p['google_category'] : '',
                ];
                $first = false;
            }
        }
    }

    /** @return list<list<string>> linhas de exemplo do modelo */
    public static function templateRows(): array
    {
        return [
            ['caderno-de-atividades-exemplo', 'Caderno de Atividades (exemplo)', 'fisico', 'draft', '1', 'Materiais pedagógicos > Alfabetização', 'Sua marca',
                'Resumo curto que aparece na listagem.', '<p>Descrição completa do produto.</p>', 'alfabetização, atividades', '', 'Padrão', '', '', '',
                'CAD-001', '', '49,90', '59,90', '20,00', '30', '1', '450', '21', '29,7', '2', '', '', ''],
            ['camiseta-professor-exemplo', 'Camiseta Professor (exemplo)', 'fisico', 'draft', '0', 'Organização do professor', '', 'Camiseta 100% algodão.', '', 'camiseta',
                'Tamanho|Cor', '', 'P', 'Azul', '', 'CAM-P-AZ', '', '69,90', '', '', '10', '1', '200', '', '', '', '', '', ''],
            ['camiseta-professor-exemplo', '', '', '', '', '', '', '', '', '', '', '', 'M', 'Azul', '', 'CAM-M-AZ', '', '69,90', '', '', '8', '1', '220', '', '', '', '', '', ''],
            ['planner-digital-exemplo', 'Planner Digital (exemplo)', 'digital', 'draft', '0', 'Atividades digitais', '', 'Arquivo PDF para imprimir.', '', 'planner, pdf',
                '', 'Padrão', '', '', '', 'PLN-PDF', '', '19,90', '', '', '0', '0', '0', '', '', '', '', '', ''],
        ];
    }

    /**
     * Importa produtos de uma planilha (uma linha por variação, agrupadas pelo slug).
     * Produtos existentes são atualizados; células vazias mantêm o valor atual.
     *
     * @param list<array<string,string>> $rows
     * @return array{created:int,updated:int,errors:list<string>}
     */
    public static function import(array $rows): array
    {
        $groups = [];
        $order = [];
        foreach ($rows as $r) {
            $key = trim((string) ($r['slug'] ?? '')) !== '' ? Str::slug((string) $r['slug'], 200) : (trim((string) ($r['nome'] ?? '')) !== '' ? Str::slug((string) $r['nome'], 200) : '');
            if ($key === '') {
                $groups['__line' . $r['_line']] = [$r];
                $order[] = '__line' . $r['_line'];
                continue;
            }
            if (!isset($groups[$key])) {
                $order[] = $key;
            }
            $groups[$key][] = $r;
        }
        $created = 0;
        $updated = 0;
        $errors = [];
        foreach ($order as $key) {
            $lines = $groups[$key];
            $lineNo = (string) $lines[0]['_line'];
            if (str_starts_with($key, '__line')) {
                $errors[] = 'Linha ' . $lineNo . ': informe o slug ou o nome do produto.';
                continue;
            }
            try {
                $existing = DB::one('SELECT * FROM products WHERE slug = ?', [$key]);
                $in = self::importInput($key, $lines, $existing);
                self::save($in, $existing ? (int) $existing['id'] : null);
                $existing ? $updated++ : $created++;
            } catch (ValidationException $e) {
                $errors[] = 'Linha ' . $lineNo . ' (' . $key . '): ' . implode(' ', $e->errors);
            } catch (Throwable $e) {
                App::logException($e, ['import' => $key]);
                $errors[] = 'Linha ' . $lineNo . ' (' . $key . '): erro inesperado ao salvar.';
            }
            if (count($errors) > 50) {
                $errors[] = 'Muitos erros; importação interrompida.';
                break;
            }
        }
        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    /**
     * @param list<array<string,string>> $lines
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    private static function importInput(string $slug, array $lines, ?array $existing): array
    {
        $first = $lines[0];
        $pick = static function (string $col, string $field) use ($first, $existing): string {
            $v = trim((string) ($first[$col] ?? ''));
            return $v !== '' ? $v : (string) ($existing[$field] ?? '');
        };
        $typeRaw = mb_strtolower(Str::ascii(trim((string) ($first['tipo'] ?? ''))));
        $type = $typeRaw === '' ? (string) ($existing['type'] ?? 'physical') : (str_starts_with($typeRaw, 'dig') ? 'digital' : 'physical');
        $statusRaw = mb_strtolower(Str::ascii(trim((string) ($first['status'] ?? ''))));
        $status = match (true) {
            $statusRaw === '' => (string) ($existing['status'] ?? 'draft'),
            in_array($statusRaw, ['active', 'ativo', 'publicado', 'publicar'], true) => 'active',
            in_array($statusRaw, ['archived', 'arquivado'], true) => 'archived',
            default => 'draft',
        };
        $in = [
            'name' => $pick('nome', 'name'),
            'slug' => $slug,
            'type' => $type,
            'status' => $status,
            'featured' => trim((string) ($first['destaque'] ?? '')) !== '' ? self::truthy($first['destaque']) : (bool) ($existing['featured'] ?? false),
            'brand' => $pick('marca', 'brand'),
            'short_description' => $pick('resumo', 'short_description'),
            'description_html' => $pick('descricao_html', 'description_html'),
            'tags' => $pick('tags', 'tags'),
            'google_category' => $pick('categoria_google', 'google_category'),
            'seo_title' => $pick('seo_titulo', 'seo_title'),
            'seo_description' => $pick('seo_descricao', 'seo_description'),
        ];
        $optionsRaw = trim((string) ($first['opcoes'] ?? ''));
        $in['option_names'] = $optionsRaw !== '' ? self::optionNames($optionsRaw) : self::optionNames((string) ($existing['option_names'] ?? ''));
        if (trim((string) ($first['categorias'] ?? '')) !== '') {
            $in['categories'] = self::categoryIdsFromPaths((string) $first['categorias']);
        }

        $variants = [];
        if ($existing) {
            foreach (DB::all('SELECT * FROM product_variants WHERE product_id = ? AND active = 1 ORDER BY position, id', [$existing['id']]) as $v) {
                $variants[] = self::variantToInput($v);
            }
        }
        foreach ($lines as $line) {
            $row = [
                'title' => trim((string) ($line['variacao'] ?? '')),
                'option1' => trim((string) ($line['opcao1'] ?? '')),
                'option2' => trim((string) ($line['opcao2'] ?? '')),
                'option3' => trim((string) ($line['opcao3'] ?? '')),
                'sku' => trim((string) ($line['sku'] ?? '')),
            ];
            $match = null;
            foreach ($variants as $i => $v) {
                $sameSku = $row['sku'] !== '' && mb_strtolower((string) $v['sku']) === mb_strtolower($row['sku']);
                $sameOpts = $in['option_names'] && $row['option1'] !== '' && mb_strtolower(implode('/', [$v['option1'], $v['option2'], $v['option3']])) === mb_strtolower(implode('/', [$row['option1'], $row['option2'], $row['option3']]));
                $sameTitle = !$in['option_names'] && count($variants) === 1;
                if ($sameSku || $sameOpts || $sameTitle) {
                    $match = $i;
                    break;
                }
            }
            $target = $match !== null ? $variants[$match] : ['id' => 0, 'track_stock' => $type === 'physical' ? '1' : '0', 'active' => '1', 'stock' => '0', 'stock_orig' => '0'];
            foreach (['title', 'option1', 'option2', 'option3', 'sku'] as $f) {
                if ($row[$f] !== '') {
                    $target[$f] = $row[$f];
                }
            }
            $map = ['preco' => 'price', 'preco_de' => 'compare_at', 'custo' => 'cost', 'gtin' => 'gtin', 'peso_g' => 'weight_g',
                'largura_cm' => 'width_cm', 'altura_cm' => 'height_cm', 'comprimento_cm' => 'length_cm'];
            foreach ($map as $col => $f) {
                $val = trim((string) ($line[$col] ?? ''));
                if ($val !== '') {
                    $target[$f] = $val;
                }
            }
            $stock = trim((string) ($line['estoque'] ?? ''));
            if ($stock !== '' && is_numeric($stock)) {
                $target['stock'] = (string) (int) $stock;
            }
            if (trim((string) ($line['controlar_estoque'] ?? '')) !== '') {
                $target['track_stock'] = self::truthy($line['controlar_estoque']) ? '1' : '0';
            }
            if ($match !== null) {
                $variants[$match] = $target;
            } else {
                $variants[] = $target;
            }
        }
        $in['variants'] = $variants;
        return $in;
    }

    /** @param array<string,mixed> $v @return array<string,mixed> */
    public static function variantToInput(array $v): array
    {
        return [
            'id' => (int) $v['id'],
            'title' => (string) $v['title'],
            'option1' => (string) ($v['option1'] ?? ''),
            'option2' => (string) ($v['option2'] ?? ''),
            'option3' => (string) ($v['option3'] ?? ''),
            'sku' => (string) ($v['sku'] ?? ''),
            'gtin' => (string) ($v['gtin'] ?? ''),
            'price' => Money::format((int) $v['price_cents'], false),
            'compare_at' => $v['compare_at_cents'] !== null ? Money::format((int) $v['compare_at_cents'], false) : '',
            'cost' => $v['cost_cents'] !== null ? Money::format((int) $v['cost_cents'], false) : '',
            'stock' => (string) (int) $v['stock'],
            'stock_orig' => (string) (int) $v['stock'],
            'track_stock' => (int) $v['track_stock'] ? '1' : '',
            'low_stock_threshold' => (string) (int) $v['low_stock_threshold'],
            'weight_g' => (string) (int) $v['weight_g'],
            'width_cm' => $v['width_cm'] !== null ? (string) $v['width_cm'] : '',
            'height_cm' => $v['height_cm'] !== null ? (string) $v['height_cm'] : '',
            'length_cm' => $v['length_cm'] !== null ? (string) $v['length_cm'] : '',
            'active' => (int) $v['active'] ? '1' : '',
        ];
    }

    /** "Pai > Filho | Outra" → ids, criando as categorias que não existem. @return list<int> */
    public static function categoryIdsFromPaths(string $paths): array
    {
        $ids = [];
        foreach (array_filter(array_map('trim', explode('|', $paths))) as $path) {
            $parent = null;
            foreach (array_filter(array_map('trim', explode('>', $path))) as $name) {
                $name = mb_substr($name, 0, 120);
                $slug = Str::slug($name, 140);
                $row = DB::one(
                    'SELECT id FROM categories WHERE (LOWER(name) = LOWER(?) OR slug = ?) AND ' . ($parent === null ? 'parent_id IS NULL' : 'parent_id = ' . (int) $parent) . ' LIMIT 1',
                    [$name, $slug]
                ) ?? DB::one('SELECT id FROM categories WHERE slug = ? LIMIT 1', [$slug]);
                $parent = $row ? (int) $row['id'] : DB::insert('categories', [
                    'name' => $name,
                    'slug' => self::uniqueSlug('categories', $slug, null),
                    'parent_id' => $parent,
                    'position' => (int) DB::val('SELECT COALESCE(MAX(position), 0) + 1 FROM categories'),
                ]);
            }
            if ($parent !== null) {
                $ids[] = $parent;
            }
        }
        Catalog::resetCache();
        return array_values(array_unique($ids));
    }

    // ---------------------------------------------------------------- utilidades

    public static function uniqueSlug(string $table, string $base, ?int $exceptId): string
    {
        if (!in_array($table, ['products', 'categories', 'pages'], true)) {
            throw new \InvalidArgumentException('Tabela inválida.');
        }
        $base = $base !== '' ? $base : 'item';
        $slug = $base;
        for ($i = 2; $i < 200; $i++) {
            $taken = DB::val('SELECT id FROM `' . $table . '` WHERE slug = ?' . ($exceptId ? ' AND id <> ' . (int) $exceptId : ''), [$slug]);
            if ($taken === null) {
                return $slug;
            }
            $suffix = '-' . $i;
            $slug = mb_substr($base, 0, 200 - strlen($suffix)) . $suffix;
        }
        return mb_substr($base, 0, 180) . '-' . substr(Str::token(4), 0, 6);
    }

    /** @return array<string,string> */
    public static function parseSpecs(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $k = self::text($parts[0], 60);
            $v = self::text($parts[1], 300);
            if ($k !== '' && $v !== '') {
                $out[$k] = $v;
            }
            if (count($out) >= 30) {
                break;
            }
        }
        return $out;
    }

    /** @param array<string,string> $specs */
    public static function specsToText(array $specs): string
    {
        $lines = [];
        foreach ($specs as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        return implode("\n", $lines);
    }

    /** @return list<int> */
    private static function existingIds(string $table, mixed $ids, ?int $exclude = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : []), static fn (int $i): bool => $i > 0 && $i !== $exclude)));
        if (!$ids) {
            return [];
        }
        $found = array_map('intval', DB::col('SELECT id FROM `' . $table . '` WHERE id IN (' . DB::in($ids) . ')', $ids));
        return array_values(array_filter($ids, static fn (int $i): bool => in_array($i, $found, true)));
    }

    private static function text(mixed $v, int $max): string
    {
        $s = is_scalar($v) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v) ?? '') : '';
        return mb_substr($s, 0, $max);
    }

    private static function nullable(mixed $v, int $max): ?string
    {
        $s = self::text($v, $max);
        return $s !== '' ? $s : null;
    }

    private static function decimal(mixed $v): ?string
    {
        $s = str_replace(',', '.', trim((string) $v));
        if ($s === '' || !is_numeric($s) || (float) $s < 0 || (float) $s > 99999) {
            return null;
        }
        return number_format((float) $s, 1, '.', '');
    }

    private static function truthy(mixed $v): bool
    {
        return in_array(mb_strtolower(trim((string) $v)), ['1', 'sim', 's', 'yes', 'y', 'true', 'x', 'verdadeiro'], true);
    }
}
