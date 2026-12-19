<?php

declare(strict_types=1);

namespace Loja\Tests\Integration;

use Loja\Core\DB;
use Loja\Core\Http;
use Loja\Core\Settings;
use Loja\Domain\Cart;
use Loja\Domain\Orders;
use Loja\Domain\Payments;

final class PaymentsTest extends DbTestCase
{
    private function mpOrder(string $method = 'pix_mp'): array
    {
        Settings::setMany(['mp_enabled' => '1', 'mp_access_token' => 'TEST-token', 'pix_discount_percent' => '0', 'free_shipping_above_cents' => '0']);
        [, $vid] = $this->product('Kit', 10000, 5);
        Cart::add($vid, 1);
        $ship = $this->shippingOptionFor('01310100', 10000, 500);
        return Orders::createFromCart($this->checkoutData(['shipping_option' => $ship, 'payment_method' => $method]));
    }

    public function testCreatesMercadoPagoPixAndStoresQrCode(): void
    {
        $order = $this->mpOrder();
        $captured = [];
        Http::fake(function (string $method, string $url, array $headers, ?string $body) use (&$captured): array {
            $captured = compact('method', 'url', 'headers', 'body');
            return ['status' => 201, 'body' => json_encode([
                'id' => 555001, 'status' => 'pending',
                'point_of_interaction' => ['transaction_data' => ['qr_code' => '00020101PIXMP', 'qr_code_base64' => 'iVBORw0KGgo=']],
            ])];
        });
        $res = Payments::start($order);
        $this->assertTrue($res['ok']);
        $this->assertSame('POST', $captured['method']);
        $this->assertStringEndsWith('/v1/payments', $captured['url']);
        $this->assertArrayHasKey('X-Idempotency-Key', $captured['headers']);
        $sent = json_decode((string) $captured['body'], true);
        $this->assertSame((float) ((int) $order['total_cents'] / 100), (float) $sent['transaction_amount']);
        $this->assertSame((string) $order['number'], $sent['external_reference']);
        $this->assertSame('pix', $sent['payment_method_id']);
        $o = Orders::find((int) $order['id']);
        $this->assertSame('555001', (string) $o['mp_payment_id']);
        $this->assertSame('00020101PIXMP', $o['pix_payload']);
        $this->assertSame('data:image/png;base64,iVBORw0KGgo=', $o['pix_qr_image']);
    }

    public function testApprovedPaymentMarksOrderPaid(): void
    {
        $order = $this->mpOrder();
        Payments::applyMpPayment(['id' => 777, 'status' => 'approved', 'external_reference' => (string) $order['number'],
            'transaction_amount' => (int) $order['total_cents'] / 100, 'currency_id' => 'BRL', 'payment_type_id' => 'bank_transfer']);
        $o = Orders::find((int) $order['id']);
        $this->assertSame('paid', $o['status']);
        $this->assertSame('777', (string) $o['mp_payment_id']);
        $this->assertSame(1, (int) DB::val("SELECT COUNT(*) FROM payments WHERE provider_ref = '777'"));
    }

    public function testUnderpaidPaymentIsNotAccepted(): void
    {
        $order = $this->mpOrder();
        Payments::applyMpPayment(['id' => 778, 'status' => 'approved', 'external_reference' => (string) $order['number'],
            'transaction_amount' => 1.00, 'currency_id' => 'BRL']);
        $o = Orders::find((int) $order['id']);
        $this->assertSame('pending', $o['status']);
        $this->assertSame(1, (int) DB::val("SELECT COUNT(*) FROM order_events WHERE order_id = ? AND type = 'payment_mismatch'", [$order['id']]));
    }

    public function testRejectedThenRefundedFlow(): void
    {
        $order = $this->mpOrder('card_mp');
        Payments::applyMpPayment(['id' => 801, 'status' => 'rejected', 'status_detail' => 'cc_rejected_insufficient_amount', 'external_reference' => (string) $order['number'], 'transaction_amount' => (int) $order['total_cents'] / 100]);
        $this->assertSame('rejected', Orders::find((int) $order['id'])['payment_status']);

        Payments::applyMpPayment(['id' => 802, 'status' => 'approved', 'external_reference' => (string) $order['number'], 'transaction_amount' => (int) $order['total_cents'] / 100, 'payment_type_id' => 'credit_card', 'installments' => 3]);
        $this->assertSame('paid', Orders::find((int) $order['id'])['status']);

        Payments::applyMpPayment(['id' => 802, 'status' => 'refunded', 'external_reference' => (string) $order['number'], 'transaction_amount' => (int) $order['total_cents'] / 100]);
        $o = Orders::find((int) $order['id']);
        $this->assertSame('refunded', $o['status']);
        $this->assertSame(0, (int) DB::val('SELECT orders_count FROM customers WHERE id = ?', [$o['customer_id']]));
    }

    public function testCheckoutProPreferenceRedirect(): void
    {
        $order = $this->mpOrder('boleto_mp');
        Http::fake(fn () => ['status' => 201, 'body' => json_encode(['id' => 'pref-1', 'init_point' => 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1'])]);
        $res = Payments::start($order);
        $this->assertSame('https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=pref-1', $res['redirect']);
        $this->assertSame('pref-1', Orders::find((int) $order['id'])['mp_preference_id']);
    }

    public function testApiFailureKeepsOrderAndLogsEvent(): void
    {
        $order = $this->mpOrder();
        Http::fake(fn () => ['status' => 500, 'body' => '{"message":"internal"}']);
        $res = Payments::start($order);
        $this->assertFalse($res['ok']);
        $this->assertSame('pending', Orders::find((int) $order['id'])['status']);
        $this->assertSame(1, (int) DB::val("SELECT COUNT(*) FROM order_events WHERE order_id = ? AND type = 'payment_error'", [$order['id']]));
    }
}
