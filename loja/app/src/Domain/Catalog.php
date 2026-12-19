<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;

/**
 * Consulta de produtos e categorias para a vitrine.
 */
final class Catalog
{
    public const SORTS = [
        'relevancia' => 'Mais relevantes',
        'mais-vendidos' => 'Mais vendidos',
        'novidades' => 'Novidades',
        'menor-preco' => 'Menor preço',
        'maior-preco' => 'Maior preço',
        'avaliacao' => 'Melhor avaliados',
    ];

    /** @var list<array<string,mixed>>|null */
    private static ?array $categories = null;

    /** Produtos de demonstração só aparecem para o administrador logado. */
    public static function preview(): bool
    {
        return Auth::check();
    }

    public static function visibleSql(string $alias = 'p'): string
    {
        return self::preview()
            ? "{$alias}.status = 'active'"
            : "{$alias}.status = 'active' AND {$alias}.is_demo = 0";
    }

    private static function cardSelect(): string
    {
        return 'SELECT p.id, p.name, p.slug, p.type, p.brand, p.short_description, p.price_min_cents, p.price_max_cents,
                p.compare_at_cents, p.in_stock, p.stock_total, p.has_variants, p.rating_avg, p.rating_count, p.sales_count,
                p.featured, p.is_demo, p.published_at, p.created_at,
                (SELECT pi.file FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1) AS image,
                (SELECT pi.file FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1 OFFSET 1) AS image2,
                (SELECT MIN(v.track_stock) FROM product_variants v WHERE v.product_id = p.id AND v.active = 1) AS all_tracked,
                (SELECT v.id FROM product_variants v WHERE v.product_id = p.id AND v.active = 1 ORDER BY v.position, v.id LIMIT 1) AS default_variant_id
            FROM products p';
    }

    /**
     * @param array{category_id?:int,q?:string,min?:int,max?:int,in_stock?:bool,on_sale?:bool,sort?:string,type?:string} $f
     * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int,per_page:int}
     */
    public static function search(array $f, int $page = 1, int $perPage = 24): array
    {
        $where = [self::visibleSql()];
        $params = [];
        $order = 'p.featured DESC, p.sales_count DESC, p.id DESC';
        $relevance = '';

        if (!empty($f['category_id'])) {
            $ids = self::descendantIds((int) $f['category_id']);
            $where[] = 'p.id IN (SELECT pc.product_id FROM product_categories pc WHERE pc.category_id IN (' . DB::in($ids) . '))';
            array_push($params, ...$ids);
        }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $boolean = self::booleanQuery($q);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            if ($boolean !== '') {
                $where[] = '(MATCH(p.name, p.short_description, p.tags, p.brand) AGAINST (? IN BOOLEAN MODE) OR p.name LIKE ? OR p.tags LIKE ?
                    OR EXISTS (SELECT 1 FROM product_variants sv WHERE sv.product_id = p.id AND sv.sku = ?))';
                array_push($params, $boolean, $like, $like, $q);
                $relevance = 'MATCH(p.name, p.short_description, p.tags, p.brand) AGAINST (? IN BOOLEAN MODE)';
            } else {
                $where[] = '(p.name LIKE ? OR p.tags LIKE ?)';
                array_push($params, $like, $like);
            }
        }
        if (isset($f['min']) && $f['min'] > 0) {
            $where[] = 'p.price_min_cents >= ?';
            $params[] = (int) $f['min'];
        }
        if (isset($f['max']) && $f['max'] > 0) {
            $where[] = 'p.price_min_cents <= ?';
            $params[] = (int) $f['max'];
        }
        if (!empty($f['in_stock'])) {
            $where[] = 'p.in_stock = 1';
        }
        if (!empty($f['on_sale'])) {
            $where[] = 'p.compare_at_cents IS NOT NULL AND p.compare_at_cents > p.price_min_cents';
        }
        if (!empty($f['type']) && in_array($f['type'], ['physical', 'digital'], true)) {
            $where[] = 'p.type = ?';
            $params[] = $f['type'];
        }

        $sort = (string) ($f['sort'] ?? '');
        $orderParams = [];
        $order = match ($sort) {
            'mais-vendidos' => 'p.sales_count DESC, p.id DESC',
            'novidades' => 'COALESCE(p.published_at, p.created_at) DESC, p.id DESC',
            'menor-preco' => 'p.price_min_cents ASC, p.id DESC',
            'maior-preco' => 'p.price_min_cents DESC, p.id DESC',
            'avaliacao' => 'p.rating_avg DESC, p.rating_count DESC, p.id DESC',
            default => $order,
        };
        if (($sort === '' || $sort === 'relevancia') && $relevance !== '') {
            $order = $relevance . ' DESC, p.in_stock DESC, p.sales_count DESC';
            $orderParams[] = self::booleanQuery($q);
        } elseif ($sort === '' || $sort === 'relevancia') {
            $order = 'p.in_stock DESC, ' . $order;
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) DB::val('SELECT COUNT(*) FROM products p WHERE ' . $whereSql, $params);
        $perPage = max(1, min(96, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $items = DB::all(
            self::cardSelect() . ' WHERE ' . $whereSql . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?',
            array_merge($params, $orderParams, [$perPage, ($page - 1) * $perPage])
        );
        return ['items' => self::decorate($items), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
    }

    private static function booleanQuery(string $q): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q)) ?: [];
        $terms = [];
        foreach ($words as $w) {
            if (mb_strlen($w) >= 3) {
                $terms[] = '+' . $w . '*';
            }
        }
        return implode(' ', array_slice($terms, 0, 8));
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function decorate(array $items): array
    {
        $topSellers = self::topSellerIds();
        foreach ($items as &$p) {
            $p['on_sale'] = $p['compare_at_cents'] !== null && (int) $p['compare_at_cents'] > (int) $p['price_min_cents'];
            $p['discount_percent'] = $p['on_sale'] ? (int) floor(100 - ((int) $p['price_min_cents'] * 100 / (int) $p['compare_at_cents'])) : 0;
            $published = strtotime((string) ($p['published_at'] ?? $p['created_at'] ?? 'now')) ?: time();
            $p['is_new'] = $published > time() - 21 * 86400;
            $p['best_seller'] = in_array((int) $p['id'], $topSellers, true);
            $p['low_stock'] = (int) $p['in_stock'] === 1 && (int) ($p['all_tracked'] ?? 0) === 1 && (int) $p['stock_total'] <= 5;
        }
        unset($p);
        return $items;
    }

    /** Produtos realmente mais vendidos (mínimo de 3 vendas) para o selo "Mais vendido". */
    public static function topSellerIds(): array
    {
        static $ids = null;
        if ($ids === null) {
            $ids = array_map('intval', DB::col(
                "SELECT id FROM products WHERE status = 'active' AND is_demo = 0 AND sales_count >= 3 ORDER BY sales_count DESC LIMIT 8"
            ));
        }
        return $ids;
    }

    /** @return list<array<string,mixed>> */
    public static function cards(string $extraWhere, array $params, string $order, int $limit): array
    {
        $rows = DB::all(
            self::cardSelect() . ' WHERE ' . self::visibleSql() . ($extraWhere !== '' ? ' AND ' . $extraWhere : '') . ' ORDER BY ' . $order . ' LIMIT ?',
            array_merge($params, [$limit])
        );
        return self::decorate($rows);
    }

    public static function featured(int $limit = 8): array
    {
        return self::cards('p.featured = 1', [], 'p.in_stock DESC, p.sales_count DESC, p.id DESC', $limit);
    }

    public static function bestSellers(int $limit = 8): array
    {
        return self::cards('p.sales_count > 0', [], 'p.sales_count DESC, p.id DESC', $limit);
    }

    public static function newest(int $limit = 8): array
    {
        return self::cards('', [], 'COALESCE(p.published_at, p.created_at) DESC, p.id DESC', $limit);
    }

    public static function onSale(int $limit = 8): array
    {
        return self::cards('p.compare_at_cents > p.price_min_cents', [], 'p.in_stock DESC, (p.compare_at_cents - p.price_min_cents) DESC', $limit);
    }

    /** @param list<int> $ids */
    public static function byIds(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = self::cards('p.id IN (' . DB::in($ids) . ')', $ids, 'p.id', count($ids));
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $out[] = $byId[$id];
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function product(string $slug, bool $allowDraft = false): ?array
    {
        $where = $allowDraft ? "p.status IN ('active','draft')" : self::visibleSql();
        $p = DB::one('SELECT p.* FROM products p WHERE p.slug = ? AND ' . $where, [$slug]);
        if (!$p) {
            return null;
        }
        return self::hydrate($p);
    }

    /** @param array<string,mixed> $p */
    public static function hydrate(array $p): array
    {
        $id = (int) $p['id'];
        $p['variants'] = DB::all('SELECT * FROM product_variants WHERE product_id = ? AND active = 1 ORDER BY position, id', [$id]);
        $p['images'] = DB::all('SELECT * FROM product_images WHERE product_id = ? ORDER BY position, id', [$id]);
        $p['categories'] = DB::all(
            'SELECT c.* FROM categories c JOIN product_categories pc ON pc.category_id = c.id WHERE pc.product_id = ? AND c.active = 1 ORDER BY c.parent_id IS NULL, c.position',
            [$id]
        );
        $p['specs'] = json_decode((string) ($p['specs_json'] ?? ''), true) ?: [];
        $p['option_list'] = array_values(array_filter(array_map('trim', explode('|', (string) ($p['option_names'] ?? '')))));
        $decorated = self::decorate([$p + ['image' => $p['images'][0]['file'] ?? null, 'all_tracked' => self::allTracked($p['variants'])]]);
        return $decorated[0];
    }

    /** @param list<array<string,mixed>> $variants */
    private static function allTracked(array $variants): int
    {
        foreach ($variants as $v) {
            if (!(int) $v['track_stock']) {
                return 0;
            }
        }
        return $variants ? 1 : 0;
    }

    /** @param array<string,mixed> $product */
    public static function related(array $product, int $limit = 8): array
    {
        $ids = array_map('intval', DB::col(
            'SELECT related_id FROM product_relations WHERE product_id = ? ORDER BY position LIMIT ?',
            [(int) $product['id'], $limit]
        ));
        $items = self::byIds($ids);
        if (count($items) < $limit) {
            $catIds = array_map(static fn (array $c): int => (int) $c['id'], $product['categories'] ?? []);
            $exclude = array_merge([(int) $product['id']], array_map(static fn (array $i): int => (int) $i['id'], $items));
            if ($catIds) {
                $more = self::cards(
                    'p.id NOT IN (' . DB::in($exclude) . ') AND p.id IN (SELECT product_id FROM product_categories WHERE category_id IN (' . DB::in($catIds) . '))',
                    array_merge($exclude, $catIds),
                    'p.in_stock DESC, p.sales_count DESC, p.id DESC',
                    $limit - count($items)
                );
                $items = array_merge($items, $more);
            }
        }
        if (count($items) < 4) {
            $exclude = array_merge([(int) $product['id']], array_map(static fn (array $i): int => (int) $i['id'], $items));
            $items = array_merge($items, self::cards('p.id NOT IN (' . DB::in($exclude) . ')', $exclude, 'p.sales_count DESC, p.id DESC', 4 - count($items)));
        }
        return $items;
    }

    /**
     * Sugestões "compre junto" para o carrinho: relacionados dos itens que ainda não estão no carrinho.
     * @param list<int> $productIds
     */
    public static function crossSell(array $productIds, int $limit = 4): array
    {
        if (!$productIds) {
            return self::bestSellers($limit);
        }
        $ids = array_map('intval', DB::col(
            'SELECT DISTINCT related_id FROM product_relations WHERE product_id IN (' . DB::in($productIds) . ') AND related_id NOT IN (' . DB::in($productIds) . ') LIMIT ?',
            array_merge($productIds, $productIds, [$limit])
        ));
        $items = self::byIds($ids);
        if (count($items) < $limit) {
            $exclude = array_merge($productIds, array_map(static fn (array $i): int => (int) $i['id'], $items));
            $items = array_merge($items, self::cards(
                'p.in_stock = 1 AND p.id NOT IN (' . DB::in($exclude) . ')',
                $exclude,
                'p.sales_count DESC, p.featured DESC, p.id DESC',
                $limit - count($items)
            ));
        }
        return $items;
    }

    /** @return list<array{id:int,name:string,slug:string,price_min_cents:int,image:?string}> */
    public static function suggest(string $q, int $limit = 6): array
    {
        if (mb_strlen(trim($q)) < 2) {
            return [];
        }
        $res = self::search(['q' => $q], 1, $limit);
        return array_map(static fn (array $p): array => [
            'id' => (int) $p['id'],
            'name' => (string) $p['name'],
            'slug' => (string) $p['slug'],
            'price_min_cents' => (int) $p['price_min_cents'],
            'image' => $p['image'],
        ], $res['items']);
    }

    /** @return list<array<string,mixed>> */
    public static function categories(): array
    {
        if (self::$categories === null) {
            $demo = self::preview() ? '' : ' AND is_demo = 0';
            self::$categories = DB::all('SELECT * FROM categories WHERE active = 1' . $demo . ' ORDER BY position, name');
        }
        return self::$categories;
    }

    public static function resetCache(): void
    {
        self::$categories = null;
    }

    /** Categorias de primeiro nível com filhos em "children". */
    public static function categoryTree(): array
    {
        $all = self::categories();
        $byParent = [];
        foreach ($all as $c) {
            $byParent[(int) ($c['parent_id'] ?? 0)][] = $c;
        }
        $roots = $byParent[0] ?? [];
        foreach ($roots as &$r) {
            $r['children'] = $byParent[(int) $r['id']] ?? [];
        }
        unset($r);
        return $roots;
    }

    /** @return array<string,mixed>|null */
    public static function category(string $slug): ?array
    {
        foreach (self::categories() as $c) {
            if ($c['slug'] === $slug) {
                return $c;
            }
        }
        return null;
    }

    /** @return list<int> */
    public static function descendantIds(int $id): array
    {
        $all = DB::all('SELECT id, parent_id FROM categories');
        $children = [];
        foreach ($all as $c) {
            $children[(int) ($c['parent_id'] ?? 0)][] = (int) $c['id'];
        }
        $out = [$id];
        $stack = [$id];
        while ($stack) {
            $cur = array_pop($stack);
            foreach ($children[$cur] ?? [] as $child) {
                if (!in_array($child, $out, true)) {
                    $out[] = $child;
                    $stack[] = $child;
                }
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> trilha da raiz até a categoria */
    public static function breadcrumb(array $category): array
    {
        $byId = [];
        foreach (DB::all('SELECT id, parent_id, name, slug FROM categories') as $c) {
            $byId[(int) $c['id']] = $c;
        }
        $trail = [];
        $cur = $category;
        $guard = 0;
        while ($cur && $guard++ < 10) {
            array_unshift($trail, $cur);
            $cur = $cur['parent_id'] ? ($byId[(int) $cur['parent_id']] ?? null) : null;
        }
        return $trail;
    }

    public static function countVisible(): int
    {
        return (int) DB::val('SELECT COUNT(*) FROM products p WHERE ' . self::visibleSql());
    }

    /** Recalcula preços mínimos/máximos, estoque e disponibilidade a partir das variações. */
    public static function refreshAggregates(int $productId): void
    {
        $vs = DB::all('SELECT price_cents, compare_at_cents, stock, track_stock FROM product_variants WHERE product_id = ? AND active = 1', [$productId]);
        if (!$vs) {
            DB::exec('UPDATE products SET price_min_cents = 0, price_max_cents = 0, compare_at_cents = NULL, stock_total = 0, in_stock = 0, has_variants = 0 WHERE id = ?', [$productId]);
            return;
        }
        $min = PHP_INT_MAX;
        $max = 0;
        $compare = null;
        $stock = 0;
        $inStock = false;
        foreach ($vs as $v) {
            $price = (int) $v['price_cents'];
            if ($price < $min) {
                $min = $price;
                $compare = ($v['compare_at_cents'] !== null && (int) $v['compare_at_cents'] > $price) ? (int) $v['compare_at_cents'] : null;
            }
            $max = max($max, $price);
            if ((int) $v['track_stock']) {
                $stock += max(0, (int) $v['stock']);
                if ((int) $v['stock'] > 0) {
                    $inStock = true;
                }
            } else {
                $inStock = true;
            }
        }
        DB::exec(
            'UPDATE products SET price_min_cents = ?, price_max_cents = ?, compare_at_cents = ?, stock_total = ?, in_stock = ?, has_variants = ? WHERE id = ?',
            [$min, $max, $compare, $stock, $inStock ? 1 : 0, count($vs) > 1 ? 1 : 0, $productId]
        );
    }

    public static function recordView(int $productId): void
    {
        DB::exec('UPDATE products SET views_count = views_count + 1 WHERE id = ?', [$productId]);
    }
}
