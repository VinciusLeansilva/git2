<?php

declare(strict_types=1);

namespace Loja\Payments;

use Loja\Core\App;
use Loja\Core\Http;
use Loja\Core\Money;
use Loja\Core\Settings;
use Loja\Core\Str;
use RuntimeException;

/**
 * Cliente da API do Mercado Pago (Pix, Checkout Pro, consulta e estorno).
 */
final class MercadoPago
{
    private const API = 'https://api.mercadopago.com';

    /** @return array<string,mixed> */
    private static function call(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $token = Settings::get('mp_access_token');
        if ($token === '') {
            throw new RuntimeException('Mercado Pago não configurado.');
        }
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
        if ($idempotencyKey !== null) {
            $headers['X-Idempotency-Key'] = $idempotencyKey;
        }
        $res = Http::request($method, self::API . $path, $headers, $body !== null ? (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null);
        if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($res['json'])) {
            $msg = is_array($res['json']) ? (string) ($res['json']['message'] ?? $res['json']['error'] ?? 'erro') : 'resposta inválida';
            throw new RuntimeException('Mercado Pago (' . $res['status'] . '): ' . $msg);
        }
        return $res['json'];
    }

    /** @param array<string,mixed> $order */
    private static function payer(array $order): array
    {
        $parts = preg_split('/\s+/', trim((string) $order['name'])) ?: [];
        $first = array_shift($parts) ?? '';
        $payer = [
            'email' => (string) $order['email'],
            'first_name' => $first,
            'last_name' => implode(' ', $parts),
        ];
        if (!empty($order['cpf'])) {
            $payer['identification'] = ['type' => 'CPF', 'number' => (string) $order['cpf']];
        }
        return $payer;
    }

    public static function notificationUrl(): string
    {
        return App::url('/webhooks/mercadopago');
    }

    /**
     * Cria um pagamento Pix e devolve o "copia e cola" e o QR Code.
     * @param array<string,mixed> $order
     * @return array{id:string,qr_code:string,qr_code_base64:string,expires_at:string,status:string}
     */
    public static function createPix(array $order, int $minutes): array
    {
        $expires = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->modify('+' . max(30, $minutes) . ' minutes');
        $body = [
            'transaction_amount' => (float) Money::decimal((int) $order['total_cents']),
            'description' => mb_substr(Settings::storeName() . ' - Pedido #' . $order['number'], 0, 200),
            'payment_method_id' => 'pix',
            'external_reference' => (string) $order['number'],
            'notification_url' => self::notificationUrl(),
            'date_of_expiration' => $expires->format('Y-m-d\TH:i:s.vP'),
            'payer' => self::payer($order),
        ];
        $p = self::call('POST', '/v1/payments', $body, 'pix-' . $order['token'] . '-' . substr(Str::token(4), 0, 8));
        $tx = $p['point_of_interaction']['transaction_data'] ?? [];
        if (empty($tx['qr_code'])) {
            throw new RuntimeException('Mercado Pago não retornou o código Pix.');
        }
        return [
            'id' => (string) $p['id'],
            'qr_code' => (string) $tx['qr_code'],
            'qr_code_base64' => (string) ($tx['qr_code_base64'] ?? ''),
            'expires_at' => $expires->format('Y-m-d H:i:s'),
            'status' => (string) ($p['status'] ?? 'pending'),
        ];
    }

    /**
     * Cria uma preferência do Checkout Pro (cartão em parcelas ou boleto).
     * @param array<string,mixed> $order
     * @return array{id:string,init_point:string}
     */
    public static function createPreference(array $order, string $kind): array
    {
        $excluded = $kind === 'boleto'
            ? [['id' => 'credit_card'], ['id' => 'debit_card'], ['id' => 'prepaid_card'], ['id' => 'bank_transfer'], ['id' => 'atm']]
            : [['id' => 'ticket'], ['id' => 'atm']];
        $back = App::url('/pedido/' . $order['token'] . '/retorno');
        $expires = (new \DateTimeImmutable((string) $order['pix_expires_at'], new \DateTimeZone('America/Sao_Paulo')));
        $descriptor = substr(strtoupper(preg_replace('/[^A-Za-z0-9 ]/', '', Str::ascii(Settings::storeName())) ?? 'LOJA'), 0, 13);
        $body = [
            'items' => [[
                'id' => (string) $order['number'],
                'title' => mb_substr(Settings::storeName() . ' - Pedido #' . $order['number'], 0, 250),
                'quantity' => 1,
                'currency_id' => 'BRL',
                'unit_price' => (float) Money::decimal((int) $order['total_cents']),
            ]],
            'payer' => ['email' => (string) $order['email'], 'name' => (string) $order['name']],
            'external_reference' => (string) $order['number'],
            'notification_url' => self::notificationUrl(),
            'back_urls' => ['success' => $back, 'pending' => $back, 'failure' => $back],
            'auto_return' => 'approved',
            'payment_methods' => [
                'excluded_payment_types' => $excluded,
                'installments' => max(1, min(12, Settings::int('installments_max', 12))),
            ],
            'statement_descriptor' => $descriptor !== '' ? $descriptor : 'LOJA',
            'expires' => true,
            'expiration_date_to' => $expires->format('Y-m-d\TH:i:s.vP'),
        ];
        $p = self::call('POST', '/checkout/preferences', $body, 'pref-' . $order['token'] . '-' . $kind . '-' . substr(Str::token(4), 0, 8));
        $url = (string) ($p['init_point'] ?? '');
        if ($url === '' || !str_starts_with($url, 'https://')) {
            throw new RuntimeException('Mercado Pago não retornou o link de pagamento.');
        }
        return ['id' => (string) $p['id'], 'init_point' => $url];
    }

    /** @return array<string,mixed> */
    public static function payment(string $id): array
    {
        if (!preg_match('/^\d{1,20}$/', $id)) {
            throw new RuntimeException('ID de pagamento inválido.');
        }
        return self::call('GET', '/v1/payments/' . $id);
    }

    /** @return list<array<string,mixed>> */
    public static function paymentsByReference(string $reference): array
    {
        $res = self::call('GET', '/v1/payments/search?sort=date_created&criteria=desc&limit=20&external_reference=' . rawurlencode($reference));
        return array_values(array_filter((array) ($res['results'] ?? []), 'is_array'));
    }

    /** @return array<string,mixed> */
    public static function refund(string $paymentId, string $idempotencyKey): array
    {
        if (!preg_match('/^\d{1,20}$/', $paymentId)) {
            throw new RuntimeException('ID de pagamento inválido.');
        }
        return self::call('POST', '/v1/payments/' . $paymentId . '/refunds', [], $idempotencyKey);
    }

    /** Valida a assinatura x-signature do webhook (HMAC-SHA256). */
    public static function validSignature(string $header, string $requestId, string $dataId, string $secret, int $toleranceSeconds = 900): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $kv) {
            [$k, $v] = array_pad(explode('=', trim($kv), 2), 2, '');
            $parts[trim($k)] = trim($v);
        }
        $ts = $parts['ts'] ?? '';
        $v1 = $parts['v1'] ?? '';
        if ($ts === '' || $v1 === '' || !ctype_digit($ts)) {
            return false;
        }
        $tsSeconds = strlen($ts) > 10 ? intdiv((int) $ts, 1000) : (int) $ts;
        if ($toleranceSeconds > 0 && abs(time() - $tsSeconds) > $toleranceSeconds) {
            return false;
        }
        $manifest = '';
        if ($dataId !== '') {
            $manifest .= 'id:' . (ctype_alnum($dataId) ? strtolower($dataId) : $dataId) . ';';
        }
        if ($requestId !== '') {
            $manifest .= 'request-id:' . $requestId . ';';
        }
        $manifest .= 'ts:' . $ts . ';';
        return hash_equals(hash_hmac('sha256', $manifest, $secret), $v1);
    }
}
