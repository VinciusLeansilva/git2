<?php

declare(strict_types=1);

namespace Loja\Tests\Integration;

use Loja\Core\DB;
use Loja\Core\Settings;
use Loja\Core\ValidationException;
use Loja\Domain\Cart;
use Loja\Domain\Downloads;
use Loja\Domain\Orders;
use Loja\Domain\Payments;

final class OrderFlowTest extends DbTestCase
{
    private function setupPix(): void
    {
        Settings::setMany(['pix_key' => 'pix@loja.com', 'pix_merchant_name' => 'Loja Teste', 'pix_merchant_city' => 'Sao Paulo', 'pix_discount_percent' => '5', 'free_shipping_above_cents' => '0']);
    }

    public function testCannotAddMoreThanStock(): void
    {
        [, $vid] = $this->product('Ábaco', 3000, 2);
        Cart::add($vid, 2);
        $this->expectException(ValidationException::class);
        Cart::add($vid, 1);
    }

    public function testOrderReservesStockAndComputesTotalsServerSide(): void
    {
        $this->setupPix();
        [$pid, $vid] = $this->product('Material Dourado', 10000, 5, 'physical', 900);
        Cart::add($vid, 2);
        $ship = $this->shippingOptionFor('01310100', 20000, 1800);
        DB::exec('UPDATE product_variants SET price_cents = 9000 WHERE id = ?', [$vid]);

        $order = Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));

        $this->assertSame(1000 + (int) $order['id'], (int) $order['number']);
        $this->assertSame(18000, (int) $order['subtotal_cents'], 'Preço atual do banco, não o do momento em que entrou no carrinho');
        $this->assertSame(900, (int) $order['pix_discount_cents']);
        $this->assertSame(1890 + 400, (int) $order['shipping_cents'], '2 kg: base + 1 kg adicional');
        $this->assertSame(18000 - 900 + 2290, (int) $order['total_cents']);
        $this->assertSame(3, (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$vid]));
        $this->assertSame(3, (int) DB::val('SELECT stock_total FROM products WHERE id = ?', [$pid]));
        $this->assertSame('converted', DB::val('SELECT status FROM carts WHERE id = ?', [$order['cart_id']]));

        $start = Payments::start($order);
        $this->assertTrue($start['ok']);
        $fresh = Orders::find((int) $order['id']);
        $this->assertStringStartsWith('000201', (string) $fresh['pix_payload']);
        $this->assertStringContainsString('PED' . $order['number'], (string) $fresh['pix_payload']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', (string) $fresh['pix_qr_image']);
    }

    public function testSecondBuyerCannotTakeLastUnit(): void
    {
        $this->setupPix();
        [, $vid] = $this->product('Último item', 5000, 1);
        Cart::add($vid, 1);
        $tokenA = (string) Cart::current()['token'];

        Cart::reset();
        $_COOKIE = [];
        Cart::add($vid, 1);
        $tokenB = (string) Cart::current()['token'];

        Cart::reset($tokenA);
        $ship = $this->shippingOptionFor('01310100', 5000, 500);
        Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));

        Cart::reset($tokenB);
        try {
            Orders::createFromCart($this->checkoutData(['shipping_option' => $ship, 'email' => 'outro@example.com']));
            $this->fail('Deveria recusar por falta de estoque');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('esgotar', $e->getMessage());
        }
        $this->assertSame(0, (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$vid]));
        $this->assertSame(1, (int) DB::val('SELECT COUNT(*) FROM orders'));
    }

    public function testPaymentIsIdempotentAndUpdatesStats(): void
    {
        $this->setupPix();
        [$pid, $vid] = $this->product('Planner', 6990, 10);
        Cart::add($vid, 3);
        $ship = $this->shippingOptionFor('20040002', 20970, 1500);
        $order = Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));
        \Loja\Core\Settings::set('admin_notify_email', 'loja@example.com');

        $this->assertTrue(Orders::markPaid((int) $order['id'], 'teste', 'admin'));
        $this->assertFalse(Orders::markPaid((int) $order['id'], 'de novo', 'admin'));

        $o = Orders::find((int) $order['id']);
        $this->assertSame('paid', $o['status']);
        $this->assertSame('approved', $o['payment_status']);
        $this->assertSame(3, (int) DB::val('SELECT sales_count FROM products WHERE id = ?', [$pid]));
        $this->assertSame(1, (int) DB::val('SELECT orders_count FROM customers WHERE email = ?', ['cliente@example.com']));
        $this->assertSame((int) $o['total_cents'], (int) DB::val('SELECT total_spent_cents FROM customers WHERE email = ?', ['cliente@example.com']));
        $this->assertSame(1, (int) DB::val("SELECT COUNT(*) FROM order_events WHERE order_id = ? AND type = 'paid'", [$order['id']]));
        $kinds = DB::col('SELECT kind FROM email_queue ORDER BY id');
        $this->assertSame(['order_paid', 'admin_paid'], $kinds, 'Um e-mail ao cliente e um aviso à loja, sem duplicar no segundo markPaid');
        $html = (string) DB::val("SELECT html FROM email_queue WHERE kind = 'order_paid'");
        $this->assertStringContainsString('#' . $o['number'], $html);
        $this->assertStringContainsString('/pedido/' . $o['token'], $html);
    }

    public function testCancelReleasesStockAndCoupon(): void
    {
        $this->setupPix();
        [, $vid] = $this->product('Jogo', 5000, 4);
        DB::insert('coupons', ['code' => 'BEMVINDO', 'type' => 'percent', 'value' => 10, 'max_uses' => 1]);
        Cart::add($vid, 2);
        Cart::setCoupon('bemvindo');
        $ship = $this->shippingOptionFor('01310100', 10000, 1000);
        $order = Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));
        $this->assertSame(1000, (int) $order['discount_cents']);
        $this->assertSame(1, (int) DB::val("SELECT uses_count FROM coupons WHERE code = 'BEMVINDO'"));
        $this->assertSame(2, (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$vid]));

        $this->assertTrue(Orders::cancel((int) $order['id'], 'cliente desistiu', 'admin'));
        $this->assertFalse(Orders::cancel((int) $order['id'], 'de novo', 'admin'));
        $this->assertSame(4, (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$vid]));
        $this->assertSame(0, (int) DB::val("SELECT uses_count FROM coupons WHERE code = 'BEMVINDO'"));
        $this->assertSame(0, (int) DB::val('SELECT COUNT(*) FROM coupon_redemptions'));
    }

    public function testCouponUsageLimitIsEnforced(): void
    {
        $this->setupPix();
        [, $vid] = $this->product('Kit', 5000, 10);
        DB::insert('coupons', ['code' => 'UNICO', 'type' => 'fixed', 'value' => 1000, 'max_uses' => 1]);
        Cart::add($vid, 1);
        Cart::setCoupon('UNICO');
        $tokenA = (string) Cart::current()['token'];
        Cart::reset();
        $_COOKIE = [];
        Cart::add($vid, 1);
        Cart::setCoupon('UNICO');
        $tokenB = (string) Cart::current()['token'];

        $ship = $this->shippingOptionFor('01310100', 4000, 500);
        Cart::reset($tokenA);
        Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));
        Cart::reset($tokenB);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/limite/');
        Orders::createFromCart($this->checkoutData(['shipping_option' => $ship, 'email' => 'b@example.com']));
    }

    public function testFirstPurchaseCouponRejectedForReturningCustomer(): void
    {
        $this->setupPix();
        [, $vid] = $this->product('Livro', 5000, 10);
        DB::insert('coupons', ['code' => 'PRIMEIRA', 'type' => 'percent', 'value' => 15, 'first_purchase_only' => 1]);
        Cart::add($vid, 1);
        $ship = $this->shippingOptionFor('01310100', 5000, 500);
        $first = Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));
        Orders::markPaid((int) $first['id'], 'ok', 'admin');

        Cart::reset();
        $_COOKIE = [];
        Cart::add($vid, 1);
        Cart::setCoupon('PRIMEIRA');
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessageMatches('/primeira compra/');
        Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));
    }

    public function testExpiredOrderReleasesStockAndLatePaymentReReserves(): void
    {
        $this->setupPix();
        [, $vid] = $this->product('Ábaco', 3000, 3);
        Cart::add($vid, 2);
        $ship = $this->shippingOptionFor('01310100', 6000, 1000);
        $order = Orders::createFromCart($this->checkoutData(['shipping_option' => $ship]));
        DB::exec('UPDATE orders SET pix_expires_at = NOW() - INTERVAL 1 HOUR WHERE id = ?', [$order['id']]);

        $this->assertSame(1, Orders::expireStale());
        $o = Orders::find((int) $order['id']);
        $this->assertSame('canceled', $o['status']);
        $this->assertSame('expired', $o['payment_status']);
        $this->assertSame(3, (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$vid]));

        $this->assertTrue(Orders::markPaid((int) $order['id'], 'Pix caiu depois', 'admin'));
        $o = Orders::find((int) $order['id']);
        $this->assertSame('paid', $o['status']);
        $this->assertSame(1, (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$vid]));
        $this->assertSame('0', (string) $o['stock_released']);
    }

    public function testDigitalOrderIsDeliveredWithDownloadLinks(): void
    {
        $this->setupPix();
        [$pid, $vid] = $this->product('Caderno de Frações (PDF)', 2490, 0, 'digital', 0);
        $tmp = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($tmp, '%PDF-1.4 teste');
        $fileId = Downloads::storeUpload($pid, ['tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 14, 'name' => 'fracoes.pdf']);
        $this->assertGreaterThan(0, $fileId);

        Cart::add($vid, 1);
        $order = Orders::createFromCart($this->checkoutData(['shipping_option' => '', 'cep' => '', 'street' => '', 'number' => '', 'district' => '', 'city' => '', 'uf' => '']));
        $this->assertSame(0, (int) $order['requires_shipping']);
        $this->assertSame(0, (int) $order['shipping_cents']);
        Orders::markPaid((int) $order['id'], 'ok', 'admin');

        $o = Orders::find((int) $order['id']);
        $this->assertSame('delivered', $o['status']);
        $links = Downloads::forOrder((int) $order['id']);
        $this->assertCount(1, $links);
        $got = Downloads::consume((string) $links[0]['token']);
        $this->assertIsArray($got);
        $this->assertSame('fracoes.pdf', $got['name']);
        DB::exec('UPDATE downloads SET download_count = max_downloads');
        $this->assertIsString(Downloads::consume((string) $links[0]['token']));
        $this->assertSame('Link inválido.', Downloads::consume(str_repeat('0', 40)));
    }

    public function testFreeShippingThresholdAndDemoProductsBlocked(): void
    {
        $this->setupPix();
        Settings::set('free_shipping_above_cents', '20000');
        $opts = \Loja\Domain\Shipping::quote('01310100', 25000, 500);
        $this->assertSame(0, $opts[0]['price_cents']);
        $this->assertTrue($opts[0]['free']);
        $opts = \Loja\Domain\Shipping::quote('01310100', 15000, 500);
        $this->assertGreaterThan(0, $opts[0]['price_cents']);
        $this->assertSame([], \Loja\Domain\Shipping::quote('00000', 1000, 100));

        [, $demoVid] = $this->product('Demo', 1000, 5, 'physical', 100, true);
        $this->expectException(ValidationException::class);
        Cart::add($demoVid, 1);
    }
}
