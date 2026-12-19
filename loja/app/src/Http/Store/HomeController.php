<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\DB;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Domain\Analytics;
use Loja\Domain\Catalog;
use Loja\Domain\Coupons;
use Loja\Domain\Reviews;

final class HomeController extends StoreController
{
    public function index(Request $req): Response
    {
        Analytics::track('page_view');

        $featured = Catalog::featured(8);
        $bestSellers = Catalog::bestSellers(8);
        $newest = Catalog::newest(8);
        $onSale = Catalog::onSale(8);

        $categories = array_slice(Catalog::categoryTree(), 0, 6);
        foreach ($categories as &$c) {
            $c['cover'] = $c['image'] ?: $this->categoryCover((int) $c['id']);
        }
        unset($c);

        $heroProducts = $featured ?: ($bestSellers ?: $newest);
        $coupon = setting('newsletter_coupon_code');
        $couponRow = $coupon !== '' ? Coupons::find($coupon) : null;

        $jsonld = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => store_name(),
                'url' => abs_url('/'),
                'potentialAction' => [
                    '@type' => 'SearchAction',
                    'target' => ['@type' => 'EntryPoint', 'urlTemplate' => abs_url('/busca') . '?q={search_term_string}'],
                    'query-input' => 'required name=search_term_string',
                ],
            ],
            array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'OnlineStore',
                'name' => store_name(),
                'legalName' => setting('company_name') ?: null,
                'url' => abs_url('/'),
                'logo' => setting('logo') ? abs_url(img_url(setting('logo'), 400)) : null,
                'email' => setting('store_email') ?: null,
                'taxID' => setting('cnpj') ?: null,
                'sameAs' => array_values(array_filter(
                    [setting('social_instagram'), setting('social_facebook'), setting('social_tiktok'), setting('social_youtube')],
                    static fn (string $u): bool => str_starts_with($u, 'https://')
                )) ?: null,
            ], static fn ($v): bool => $v !== null),
        ];

        return $this->view('store/home', [
            'banners' => DB::all('SELECT * FROM banners WHERE active = 1 ORDER BY position, id LIMIT 6'),
            'heroProducts' => $heroProducts,
            'categories' => $categories,
            'featured' => $featured,
            'onSale' => $onSale,
            'hasSale' => (bool) $onSale,
            'bestSellers' => $bestSellers,
            'newest' => $newest,
            'testimonials' => Reviews::highlights(6),
            'newsletterCoupon' => ($couponRow && (int) $couponRow['active']) ? Coupons::describe($couponRow) : null,
            'jsonld' => $jsonld,
        ]);
    }

    private function categoryCover(int $categoryId): ?string
    {
        $ids = Catalog::descendantIds($categoryId);
        $file = DB::val(
            'SELECT pi.file FROM product_categories pc
             JOIN products p ON p.id = pc.product_id
             JOIN product_images pi ON pi.product_id = p.id
             WHERE pc.category_id IN (' . DB::in($ids) . ') AND ' . Catalog::visibleSql('p') . '
             ORDER BY p.featured DESC, p.sales_count DESC, pi.position, pi.id LIMIT 1',
            $ids
        );
        return $file !== null && $file !== false ? (string) $file : null;
    }
}
