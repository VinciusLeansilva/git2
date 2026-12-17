<?php

declare(strict_types=1);

namespace Loja\Http\Store;

use Loja\Core\DB;
use Loja\Core\Request;
use Loja\Core\Response;
use Loja\Core\Settings;
use Loja\Core\Str;

/** robots.txt, sitemap e catálogos para Google Merchant Center e Meta (Facebook/Instagram Shopping). */
final class FeedController extends StoreController
{
    public function robots(Request $req): Response
    {
        $lines = ['User-agent: *'];
        if (!Settings::isLive()) {
            $lines[] = 'Disallow: /';
        } else {
            foreach (['/carrinho', '/checkout', '/pedido/', '/meus-pedidos', '/admin', '/api/', '/download/', '/avaliar/', '/busca', '/newsletter/'] as $p) {
                $lines[] = 'Disallow: ' . $p;
            }
            $lines[] = '';
            $lines[] = 'Sitemap: ' . abs_url('/sitemap.xml');
        }
        return Response::text(implode("\n", $lines) . "\n")->header('Cache-Control', 'public, max-age=3600');
    }

    public function sitemap(Request $req): Response
    {
        $urls = [];
        if (Settings::isLive()) {
            $urls[] = [abs_url('/'), null, '1.0'];
            $urls[] = [abs_url('/produtos'), null, '0.8'];
            $urls[] = [abs_url('/ofertas'), null, '0.6'];
            foreach (DB::all('SELECT slug, updated_at FROM categories WHERE active = 1 AND is_demo = 0 ORDER BY position') as $c) {
                $urls[] = [abs_url('/categoria/' . $c['slug']), $c['updated_at'], '0.7'];
            }
            foreach (DB::all("SELECT slug, updated_at FROM products WHERE status = 'active' AND is_demo = 0 ORDER BY id") as $p) {
                $urls[] = [abs_url('/produto/' . $p['slug']), $p['updated_at'], '0.9'];
            }
            foreach (DB::all('SELECT slug, updated_at FROM pages WHERE active = 1') as $p) {
                $urls[] = [abs_url('/pagina/' . $p['slug']), $p['updated_at'], '0.3'];
            }
            $urls[] = [abs_url('/contato'), null, '0.3'];
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as [$loc, $mod, $prio]) {
            $xml .= '  <url><loc>' . $this->x($loc) . '</loc>' . ($mod ? '<lastmod>' . date('Y-m-d', strtotime((string) $mod)) . '</lastmod>' : '') . '<priority>' . $prio . '</priority></url>' . "\n";
        }
        $xml .= '</urlset>' . "\n";
        return Response::text($xml, 200, 'application/xml')->header('Cache-Control', 'public, max-age=3600');
    }

    /** Feed RSS 2.0 do Google Merchant Center (uma linha por variação). */
    public function google(Request $req): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>' . "\n"
            . '<title>' . $this->x(store_name()) . '</title><link>' . $this->x(abs_url('/')) . '</link><description>' . $this->x(setting('store_tagline')) . '</description>' . "\n";
        foreach ($this->rows() as $r) {
            $xml .= '<item>'
                . '<g:id>' . $this->x($r['id']) . '</g:id>'
                . ($r['group'] ? '<g:item_group_id>' . $this->x($r['group']) . '</g:item_group_id>' : '')
                . '<g:title>' . $this->x($r['title']) . '</g:title>'
                . '<g:description>' . $this->x($r['description']) . '</g:description>'
                . '<g:link>' . $this->x($r['link']) . '</g:link>'
                . ($r['image'] ? '<g:image_link>' . $this->x($r['image']) . '</g:image_link>' : '')
                . implode('', array_map(fn (string $u): string => '<g:additional_image_link>' . $this->x($u) . '</g:additional_image_link>', $r['more_images']))
                . '<g:availability>' . ($r['in_stock'] ? 'in_stock' : 'out_of_stock') . '</g:availability>'
                . '<g:price>' . $r['price'] . '</g:price>'
                . ($r['sale_price'] ? '<g:sale_price>' . $r['sale_price'] . '</g:sale_price>' : '')
                . '<g:condition>new</g:condition>'
                . '<g:brand>' . $this->x($r['brand']) . '</g:brand>'
                . ($r['gtin'] ? '<g:gtin>' . $this->x($r['gtin']) . '</g:gtin>' : ($r['sku'] ? '<g:mpn>' . $this->x($r['sku']) . '</g:mpn>' : '<g:identifier_exists>no</g:identifier_exists>'))
                . ($r['google_category'] ? '<g:google_product_category>' . $this->x($r['google_category']) . '</g:google_product_category>' : '')
                . ($r['product_type'] ? '<g:product_type>' . $this->x($r['product_type']) . '</g:product_type>' : '')
                . ($r['weight_g'] > 0 ? '<g:shipping_weight>' . $r['weight_g'] . ' g</g:shipping_weight>' : '')
                . '</item>' . "\n";
        }
        $xml .= '</channel></rss>' . "\n";
        return Response::text($xml, 200, 'application/xml')->header('Cache-Control', 'public, max-age=1800');
    }

    /** Catálogo CSV para o Meta Commerce Manager (Facebook e Instagram). */
    public function meta(Request $req): Response
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['id', 'item_group_id', 'title', 'description', 'availability', 'condition', 'price', 'sale_price', 'link', 'image_link', 'additional_image_link', 'brand', 'google_product_category', 'product_type'], ',', '"', '');
        foreach ($this->rows() as $r) {
            fputcsv($out, [
                $r['id'], $r['group'] ?? '', $r['title'], $r['description'], $r['in_stock'] ? 'in stock' : 'out of stock', 'new',
                $r['price'], $r['sale_price'] ?? '', $r['link'], $r['image'] ?? '', implode(',', $r['more_images']), $r['brand'],
                $r['google_category'] ?? '', $r['product_type'] ?? '',
            ], ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return Response::text($csv, 200, 'text/csv')->header('Cache-Control', 'public, max-age=1800');
    }

    public function manifest(Request $req): Response
    {
        $icon = setting('logo') ? img_url(setting('logo'), 400) : '/assets/img/favicon.svg';
        $data = [
            'name' => store_name(),
            'short_name' => Str::limit(store_name(), 12, ''),
            'start_url' => '/',
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => setting('color_primary') ?: '#12243f',
            'lang' => 'pt-BR',
            'icons' => [['src' => $icon, 'sizes' => 'any', 'type' => str_ends_with($icon, '.svg') ? 'image/svg+xml' : 'image/webp']],
        ];
        return $this->json($data)->header('Content-Type', 'application/manifest+json')->header('Cache-Control', 'public, max-age=86400');
    }

    /** @return list<array<string,mixed>> */
    private function rows(): array
    {
        if (!Settings::isLive()) {
            return [];
        }
        $products = DB::all("SELECT * FROM products WHERE status = 'active' AND is_demo = 0 ORDER BY id");
        if (!$products) {
            return [];
        }
        $ids = array_map(static fn (array $p): int => (int) $p['id'], $products);
        $variants = $images = $cats = [];
        foreach (DB::all('SELECT * FROM product_variants WHERE active = 1 AND product_id IN (' . DB::in($ids) . ') ORDER BY position, id', $ids) as $v) {
            $variants[(int) $v['product_id']][] = $v;
        }
        foreach (DB::all('SELECT product_id, file FROM product_images WHERE product_id IN (' . DB::in($ids) . ') ORDER BY position, id', $ids) as $i) {
            $images[(int) $i['product_id']][] = abs_url(img_url((string) $i['file'], 1600));
        }
        foreach (DB::all('SELECT pc.product_id, c.name FROM product_categories pc JOIN categories c ON c.id = pc.category_id WHERE pc.product_id IN (' . DB::in($ids) . ') ORDER BY c.parent_id IS NULL DESC, c.position', $ids) as $c) {
            $cats[(int) $c['product_id']][] = (string) $c['name'];
        }

        $rows = [];
        foreach ($products as $p) {
            $pid = (int) $p['id'];
            $vs = $variants[$pid] ?? [];
            $imgs = $images[$pid] ?? [];
            $desc = Str::plain((string) ($p['description_html'] ?: $p['short_description'] ?: $p['name']), 4900);
            foreach ($vs as $v) {
                $price = (int) $v['price_cents'];
                $compare = (int) ($v['compare_at_cents'] ?? 0);
                $inStock = !(int) $v['track_stock'] || (int) $v['stock'] > 0;
                $multi = (int) $p['has_variants'] && count($vs) > 1;
                $rows[] = [
                    'id' => $v['sku'] ?: 'V' . $v['id'],
                    'group' => $multi ? 'P' . $pid : null,
                    'title' => mb_substr($p['name'] . ($multi ? ' - ' . $v['title'] : ''), 0, 150),
                    'description' => $desc,
                    'link' => abs_url('/produto/' . $p['slug']) . ($multi ? '?v=' . $v['id'] : ''),
                    'image' => $imgs[0] ?? null,
                    'more_images' => array_slice($imgs, 1, 9),
                    'in_stock' => $inStock,
                    'price' => number_format(($compare > $price ? $compare : $price) / 100, 2, '.', '') . ' BRL',
                    'sale_price' => $compare > $price ? number_format($price / 100, 2, '.', '') . ' BRL' : null,
                    'brand' => $p['brand'] ?: store_name(),
                    'gtin' => $v['gtin'] ?: null,
                    'sku' => $v['sku'] ?: null,
                    'google_category' => $p['google_category'] ?: null,
                    'product_type' => isset($cats[$pid]) ? implode(' > ', array_slice($cats[$pid], 0, 3)) : null,
                    'weight_g' => $p['type'] === 'physical' ? (int) $v['weight_g'] : 0,
                ];
            }
        }
        return $rows;
    }

    private function x(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
