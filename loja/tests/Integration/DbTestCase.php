<?php

declare(strict_types=1);

namespace Loja\Tests\Integration;

use Loja\Core\DB;
use Loja\Core\Http;
use Loja\Core\Migrator;
use Loja\Core\Settings;
use Loja\Domain\Auth;
use Loja\Domain\Cart;
use Loja\Domain\Catalog;
use Loja\Seed\Seeder;
use PHPUnit\Framework\TestCase;

abstract class DbTestCase extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$migrated) {
            $pdo = DB::pdo();
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach (DB::col('SHOW TABLES') as $t) {
                $pdo->exec('DROP TABLE `' . $t . '`');
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            Migrator::migrate();
            self::$migrated = true;
        }
        $pdo = DB::pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (DB::col('SHOW TABLES') as $t) {
            if ($t !== 'migrations') {
                $pdo->exec('TRUNCATE TABLE `' . $t . '`');
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        Seeder::defaults();
        Settings::flush();
        Catalog::resetCache();
        Cart::reset();
        Auth::reset();
        $_SESSION = [];
        $_COOKIE = [];
        Http::fake(null);
    }

    /** Cria produto ativo com uma variação e devolve [productId, variantId]. */
    protected function product(string $name = 'Caderno', int $price = 5000, int $stock = 10, string $type = 'physical', int $weight = 500, bool $demo = false): array
    {
        $pid = DB::insert('products', [
            'type' => $type, 'name' => $name, 'slug' => \Loja\Core\Str::slug($name) . '-' . random_int(1000, 9999),
            'status' => 'active', 'is_demo' => $demo ? 1 : 0, 'published_at' => DB::now(),
        ]);
        $vid = DB::insert('product_variants', [
            'product_id' => $pid, 'title' => 'Padrão', 'sku' => 'SKU-' . $pid, 'price_cents' => $price,
            'stock' => $stock, 'track_stock' => $type === 'physical' ? 1 : 0, 'weight_g' => $weight,
        ]);
        Catalog::refreshAggregates($pid);
        return [$pid, $vid];
    }

    /** @return array<string,mixed> */
    protected function checkoutData(array $over = []): array
    {
        return array_merge([
            'email' => 'cliente@example.com',
            'name' => 'Maria da Silva',
            'phone' => '11987654321',
            'cpf' => '52998224725',
            'payment_method' => 'pix',
            'shipping_option' => '',
            'cep' => '01310100',
            'street' => 'Avenida Paulista',
            'number' => '1000',
            'complement' => '',
            'district' => 'Bela Vista',
            'city' => 'São Paulo',
            'uf' => 'SP',
            'note' => '',
            'accepts_marketing' => false,
            'ip' => '127.0.0.1',
            'user_agent' => 'phpunit',
        ], $over);
    }

    protected function shippingOptionFor(string $cep, int $subtotal, int $weight): string
    {
        $opts = \Loja\Domain\Shipping::quote($cep, $subtotal, $weight);
        $this->assertNotEmpty($opts, 'Sem opção de frete para o CEP ' . $cep);
        return $opts[0]['id'];
    }
}
