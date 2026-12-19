<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Domain\Analytics;
use Loja\Domain\Auth;
use Loja\Domain\Catalog;
use Loja\Domain\Reviews;

final class ProductController extends StoreController
{
    public function show(Request $req): Response
    {
        $isAdmin = Auth::check();
        $p = Catalog::product($req->param('slug'), $isAdmin);
        if (!$p) {
            $this->notFound();
        }
        if (!$isAdmin) {
            Catalog::recordView((int) $p['id']);
            Analytics::track('page_view');
            Analytics::track('product_view', (int) $p['id'], (int) $p['price_min_cents']);
        }

        $first = $p['variants'][0] ?? null;
        $events = [$this->event('view_item', (int) $p['price_min_cents'], [
            $this->gaItem((int) $p['id'], (string) $p['name'], (int) $p['price_min_cents'], 1, null, $first['sku'] ?? null),
        ])];

        return $this->view('store/product', [
            'p' => $p,
            'reviews' => Reviews::forProduct((int) $p['id'], 20),
            'distribution' => Reviews::distribution((int) $p['id']),
            'related' => Catalog::related($p, 8),
            'jsonld' => $this->jsonld($p),
            'events' => $events,
            'selectedVariant' => (int) $req->query('v', '0'),
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function jsonld(array $p): array
    {
        $url = abs_url('/produto/' . $p['slug']);
        $images = array_map(static fn (array $i): string => abs_url(img_url((string) $i['file'], 1600)), $p['images']);
        $available = (bool) (int) $p['in_stock'];
        $prices = array_map(static fn (array $v): int => (int) $v['price_cents'], $p['variants']) ?: [(int) $p['price_min_cents']];
        $low = min($prices);
        $high = max($prices);
        $returnDays = max(7, (int) Settings::get('return_days'));

        $seller = ['@type' => 'Organization', 'name' => setting('company_name') ?: store_name()];
        $policy = [
            '@type' => 'MerchantReturnPolicy',
            'applicableCountry' => 'BR',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => $returnDays,
            'returnMethod' => 'https://schema.org/ReturnByMail',
            'returnFees' => 'https://schema.org/FreeReturn',
        ];
        $availability = $available ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
        if (count($p['variants']) > 1 && $low !== $high) {
            $offers = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => 'BRL',
                'lowPrice' => number_format($low / 100, 2, '.', ''),
                'highPrice' => number_format($high / 100, 2, '.', ''),
                'offerCount' => count($p['variants']),
                'availability' => $availability,
                'url' => $url,
                'seller' => $seller,
            ];
        } else {
            $offers = [
                '@type' => 'Offer',
                'priceCurrency' => 'BRL',
                'price' => number_format($low / 100, 2, '.', ''),
                'availability' => $availability,
                'itemCondition' => 'https://schema.org/NewCondition',
                'url' => $url,
                'seller' => $seller,
                'hasMerchantReturnPolicy' => $policy,
            ];
        }

        $product = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $p['name'],
            'description' => Str::plain((string) ($p['description_html'] ?: $p['short_description'] ?: $p['name']), 5000),
            'image' => $images ?: null,
            'sku' => $p['variants'][0]['sku'] ?? null,
            'gtin' => $p['variants'][0]['gtin'] ?? null,
            'brand' => ['@type' => 'Brand', 'name' => $p['brand'] ?: store_name()],
            'category' => $p['categories'][0]['name'] ?? null,
            'offers' => $offers,
        ], static fn ($v): bool => $v !== null && $v !== '' && $v !== []);

        // Só publica nota quando há avaliações reais e aprovadas.
        if ((int) $p['rating_count'] > 0) {
            $product['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => number_format((float) $p['rating_avg'], 1, '.', ''),
                'reviewCount' => (int) $p['rating_count'],
                'bestRating' => '5',
                'worstRating' => '1',
            ];
        }

        $crumbs = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Início', 'item' => abs_url('/')]];
        if ($p['categories']) {
            $c = $p['categories'][0];
            $crumbs[] = ['@type' => 'ListItem', 'position' => 2, 'name' => $c['name'], 'item' => abs_url('/categoria/' . $c['slug'])];
        }
        $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $p['name'], 'item' => $url];

        return [$product, ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $crumbs]];
    }
}
