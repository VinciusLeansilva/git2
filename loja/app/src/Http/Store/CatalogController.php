<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Domain\Analytics;
use Loja\Domain\Catalog;

final class CatalogController extends StoreController
{
    public function all(Request $req): Response
    {
        return $this->listing($req, '/produtos', [], [
            'heading' => 'Todos os produtos',
            'metaTitle' => 'Todos os produtos',
            'metaDescription' => 'Conheça todos os produtos da ' . store_name() . '. ' . setting('store_tagline'),
            'breadcrumb' => [['Todos os produtos', null]],
            'subcategories' => Catalog::categoryTree(),
        ]);
    }

    public function sale(Request $req): Response
    {
        return $this->listing($req, '/ofertas', ['on_sale' => true], [
            'heading' => 'Ofertas',
            'intro' => 'Produtos com preço reduzido. Os valores podem mudar a qualquer momento.',
            'metaTitle' => 'Ofertas',
            'metaDescription' => 'Ofertas e produtos com desconto na ' . store_name() . '.',
            'breadcrumb' => [['Ofertas', null]],
            'subcategories' => Catalog::categoryTree(),
        ]);
    }

    public function category(Request $req): Response
    {
        $cat = Catalog::category($req->param('slug'));
        if (!$cat) {
            $this->notFound();
        }
        $trail = Catalog::breadcrumb($cat);
        $crumbs = [];
        foreach ($trail as $i => $c) {
            $crumbs[] = [$c['name'], $i === count($trail) - 1 ? null : '/categoria/' . $c['slug']];
        }
        $children = array_values(array_filter(Catalog::categories(), static fn (array $c): bool => (int) ($c['parent_id'] ?? 0) === (int) $cat['id']));
        $path = '/categoria/' . $cat['slug'];

        $jsonld = [[
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(static fn (int $i, array $c): array => [
                '@type' => 'ListItem', 'position' => $i + 1, 'name' => $c['name'], 'item' => abs_url('/categoria/' . $c['slug']),
            ], array_keys($trail), $trail),
        ]];

        return $this->listing($req, $path, ['category_id' => (int) $cat['id']], [
            'heading' => $cat['name'],
            'intro' => $cat['description'] ? Str::plain((string) $cat['description'], 300) : null,
            'metaTitle' => $cat['seo_title'] ?: $cat['name'],
            'metaDescription' => $cat['seo_description'] ?: ($cat['description'] ? Str::plain((string) $cat['description'], 160) : $cat['name'] . ' na ' . store_name() . '.'),
            'breadcrumb' => $crumbs,
            'subcategories' => $children,
            'jsonld' => $jsonld,
        ]);
    }

    public function search(Request $req): Response
    {
        $q = mb_substr(trim($req->query('q')), 0, 100);
        $events = $q !== '' ? [['name' => 'search', 'params' => ['search_term' => $q]]] : [];
        return $this->listing($req, '/busca', ['q' => $q], [
            'heading' => $q !== '' ? 'Resultados para “' . $q . '”' : 'Buscar produtos',
            'metaTitle' => $q !== '' ? 'Busca: ' . $q : 'Buscar produtos',
            'metaDescription' => 'Encontre produtos na ' . store_name() . '.',
            'breadcrumb' => [['Busca', null]],
            'subcategories' => Catalog::categoryTree(),
            'noindex' => true,
            'q' => $q,
            'events' => $events,
        ]);
    }

    /** Sugestões da busca do cabeçalho (AJAX). */
    public function suggest(Request $req): Response
    {
        $q = mb_substr(trim($req->query('q')), 0, 60);
        $items = array_map(static fn (array $p): array => $p + [
            'price_fmt' => money($p['price_min_cents']),
            'image_url' => img_url($p['image'], 400),
            'url' => '/produto/' . $p['slug'],
        ], Catalog::suggest($q, 6));
        return $this->json(['items' => $items, 'all_url' => url('/busca', ['q' => $q])])
            ->header('Cache-Control', 'private, max-age=60');
    }

    /**
     * @param array<string,mixed> $base filtros fixos da página
     * @param array<string,mixed> $meta dados de apresentação
     */
    private function listing(Request $req, string $basePath, array $base, array $meta): Response
    {
        Analytics::track('page_view');
        $query = [
            'q' => $base['q'] ?? null,
            'ordem' => array_key_exists($req->query('ordem'), Catalog::SORTS) ? $req->query('ordem') : null,
            'pagina' => null,
            'min' => $this->money($req->query('min')),
            'max' => $this->money($req->query('max')),
            'estoque' => $req->query('estoque') === '1' ? '1' : null,
            'promocao' => $req->query('promocao') === '1' && empty($base['on_sale']) ? '1' : null,
            'digital' => $req->query('digital') === '1' ? '1' : null,
        ];
        if ($query['q'] === null || $query['q'] === '') {
            $query['q'] = null;
        }
        $page = max(1, min(500, (int) $req->query('pagina', '1')));

        $filters = $base + [
            'min' => $query['min'] !== null ? (int) round((float) $query['min'] * 100) : 0,
            'max' => $query['max'] !== null ? (int) round((float) $query['max'] * 100) : 0,
            'in_stock' => $query['estoque'] === '1',
            'on_sale' => !empty($base['on_sale']) || $query['promocao'] === '1',
            'type' => $query['digital'] === '1' ? 'digital' : null,
            'sort' => $query['ordem'] ?? ((isset($base['q']) && $base['q'] !== '') ? 'relevancia' : 'mais-vendidos'),
        ];
        $result = Catalog::search($filters, $page, max(8, min(60, Settings::int('products_per_page', 24))));
        if ($page > 1 && $page > $result['pages']) {
            return $this->redirect(url($basePath, array_filter($query, static fn ($v): bool => $v !== null && $v !== '')));
        }

        $hasFilters = $query['min'] !== null || $query['max'] !== null || $query['estoque'] || $query['promocao'] || $query['digital'] || $query['ordem'];
        $canonicalQuery = $page > 1 ? ['pagina' => $page] : [];
        $listItems = array_map(fn (array $p): array => $this->gaItem((int) $p['id'], (string) $p['name'], (int) $p['price_min_cents']), array_slice($result['items'], 0, 12));
        $events = $meta['events'] ?? [];
        if ($listItems) {
            $events[] = ['name' => 'view_item_list', 'params' => ['item_list_name' => $meta['heading'], 'items' => $listItems]];
        }

        return $this->view('store/catalog', array_merge(['intro' => null, 'jsonld' => [], 'q' => ''], $meta, [
            'basePath' => $basePath,
            'query' => $query,
            'result' => $result,
            'noindex' => !empty($meta['noindex']) || $hasFilters,
            'filtersOpen' => $hasFilters,
            'canonical' => abs_url($basePath) . ($canonicalQuery ? '?' . http_build_query($canonicalQuery) : ''),
            'suggestions' => $result['total'] === 0 ? (Catalog::bestSellers(4) ?: Catalog::newest(4)) : [],
            'events' => $events,
        ]));
    }

    /** "49,90" | "49.9" | "50" → "49.90" (string normalizada em reais) ou null. */
    private function money(string $v): ?string
    {
        $v = trim(str_replace(['R$', ' '], '', $v));
        if ($v === '') {
            return null;
        }
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }
        if (!is_numeric($v) || (float) $v <= 0 || (float) $v > 1000000) {
            return null;
        }
        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }
}
