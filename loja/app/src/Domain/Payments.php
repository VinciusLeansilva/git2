<?php

declare(strict_types=1);

namespace Loja\Domain;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Loja\Core\DB;
use Loja\Core\Logger;
use Loja\Core\Money;
use Loja\Core\Settings;
use Loja\Payments\MercadoPago;
use Throwable;

/**
 * Orquestra os meios de pagamento: Pix próprio, Pix/Cartão/Boleto via Mercado Pago e WhatsApp.
 */
final class Payments
{
    /** @return array<string,string> métodos disponíveis no checkout, na ordem de exibição */
    public static function available(): array
    {
        $out = [];
        if (Settings::mpConfigured()) {
            $out['pix_mp'] = 'Pix';
            if (Settings::bool('mp_card_enabled')) {
                $out['card_mp'] = 'Cartão de crédito';
            }
            if (Settings::bool('mp_boleto_enabled')) {
                $out['boleto_mp'] = 'Boleto bancário';
            }
        } elseif (Settings::pixManualConfigured()) {
            $out['pix'] = 'Pix';
        }
        if (Settings::bool('whatsapp_checkout_enabled') && Settings::get('whatsapp_number') !== '') {
            $out['whatsapp'] = 'Combinar pelo WhatsApp';
        }
        return $out;
    }

    /**
     * Inicia o pagamento logo após criar o pedido. Falhas não desfazem o pedido:
     * o cliente pode tentar de novo pela página do pedido.
     * @param array<string,mixed> $order
     * @return array{ok:bool,redirect?:string,error?:string}
     */
    public static function start(array $order): array
    {
        if ($order['payment_status'] === 'approved') {
            return ['ok' => true];
        }
        try {
            switch ($order['payment_method']) {
                case 'pix':
                    self::preparePixManual($order);
                    return ['ok' => true];
                case 'pix_mp':
                    self::createMpPix($order);
                    return ['ok' => true];
                case 'card_mp':
                case 'boleto_mp':
                    $url = self::createMpCheckout($order);
                    return ['ok' => true, 'redirect' => $url];
                case 'whatsapp':
                    $url = self::whatsappUrl($order);
                    DB::exec('UPDATE orders SET payment_url = ? WHERE id = ?', [$url, $order['id']]);
                    return ['ok' => true];
            }
        } catch (Throwable $e) {
            Logger::error('Falha ao iniciar pagamento', ['order' => $order['id'], 'method' => $order['payment_method'], 'error' => $e->getMessage()]);
            Orders::event((int) $order['id'], 'payment_error', 'Falha ao gerar pagamento: ' . mb_substr($e->getMessage(), 0, 200), [], 'sistema');
            return ['ok' => false, 'error' => 'Não foi possível gerar o pagamento agora. Tente novamente em instantes.'];
        }
        return ['ok' => false, 'error' => 'Forma de pagamento indisponível.'];
    }

    /** @param array<string,mixed> $order */
    public static function preparePixManual(array $order): void
    {
        $payload = PixBrCode::payload(
            PixBrCode::normalizeKey(Settings::get('pix_key')),
            Settings::get('pix_merchant_name'),
            Settings::get('pix_merchant_city'),
            (int) $order['total_cents'],
            'PED' . $order['number']
        );
        DB::exec('UPDATE orders SET pix_payload = ?, pix_qr_image = ? WHERE id = ?', [$payload, self::qr($payload), $order['id']]);
    }

    /** @param array<string,mixed> $order */
    public static function createMpPix(array $order): void
    {
        $minutes = max(30, (int) round((strtotime((string) $order['pix_expires_at']) - time()) / 60));
        $pix = MercadoPago::createPix($order, min($minutes, 60 * 24 * 7));
        $image = $pix['qr_code_base64'] !== '' ? 'data:image/png;base64,' . $pix['qr_code_base64'] : self::qr($pix['qr_code']);
        DB::exec(
            'UPDATE orders SET mp_payment_id = ?, pix_payload = ?, pix_qr_image = ?, payment_status = ? WHERE id = ?',
            [$pix['id'], $pix['qr_code'], $image, 'pending', $order['id']]
        );
        self::recordPayment((int) $order['id'], 'mercadopago', $pix['id'], 'pix', $pix['status'], (int) $order['total_cents'], null);
        Orders::event((int) $order['id'], 'pix_created', 'Pix gerado no Mercado Pago (pagamento ' . $pix['id'] . ').', [], 'sistema');
    }

    /** @param array<string,mixed> $order */
    public static function createMpCheckout(array $order): string
    {
        $kind = $order['payment_method'] === 'boleto_mp' ? 'boleto' : 'card';
        $pref = MercadoPago::createPreference($order, $kind);
        DB::exec('UPDATE orders SET mp_preference_id = ?, payment_url = ? WHERE id = ?', [$pref['id'], $pref['init_point'], $order['id']]);
        return $pref['init_point'];
    }

    /** @param array<string,mixed> $order */
    public static function whatsappUrl(array $order): string
    {
        $items = Orders::items((int) $order['id']);
        $lines = ['Olá! Acabei de fazer o pedido #' . $order['number'] . ' na ' . Settings::storeName() . ':'];
        foreach ($items as $i) {
            $lines[] = '• ' . $i['quantity'] . 'x ' . $i['name'] . ($i['variant_title'] ? ' (' . $i['variant_title'] . ')' : '') . ' — ' . Money::format((int) $i['total_cents']);
        }
        $lines[] = 'Total: ' . Money::format((int) $order['total_cents']);
        $lines[] = 'Como faço o pagamento?';
        return whatsapp_link(implode("\n", $lines));
    }

    public static function qr(string $payload): string
    {
        $options = new QROptions([
            'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'outputBase64' => true,
            'svgUseFillAttributes' => true,
            'drawLightModules' => false,
        ]);
        return (new QRCode($options))->render($payload);
    }

    public static function recordPayment(int $orderId, string $provider, string $ref, ?string $method, string $status, int $amountCents, ?array $raw): void
    {
        DB::exec(
            'INSERT INTO payments (order_id, provider, provider_ref, method, status, amount_cents, raw) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), amount_cents = VALUES(amount_cents), raw = COALESCE(VALUES(raw), raw), method = COALESCE(VALUES(method), method)',
            [$orderId, $provider, $ref, $method, $status, $amountCents, $raw ? json_encode(self::slim($raw), JSON_UNESCAPED_UNICODE) : null]
        );
    }

    /** Guarda só o essencial da resposta do provedor (sem dados de cartão). */
    private static function slim(array $p): array
    {
        return array_intersect_key($p, array_flip([
            'id', 'status', 'status_detail', 'payment_method_id', 'payment_type_id', 'transaction_amount', 'installments',
            'date_created', 'date_approved', 'date_last_updated', 'external_reference', 'currency_id',
        ]));
    }

    /** Consulta o Mercado Pago e aplica o status mais recente ao pedido. */
    public static function syncOrder(int $orderId): void
    {
        $order = Orders::find($orderId);
        if (!$order || !Settings::mpConfigured()) {
            return;
        }
        $payments = [];
        if ($order['mp_payment_id']) {
            $payments[] = MercadoPago::payment((string) $order['mp_payment_id']);
        }
        if ($order['payment_method'] !== 'pix_mp' || !$order['mp_payment_id']) {
            foreach (MercadoPago::paymentsByReference((string) $order['number']) as $p) {
                $payments[] = $p;
            }
        }
        usort($payments, static fn (array $a, array $b): int => self::rank((string) ($b['status'] ?? '')) <=> self::rank((string) ($a['status'] ?? '')));
        foreach ($payments as $p) {
            self::applyMpPayment($p);
        }
    }

    private static function rank(string $status): int
    {
        return match ($status) {
            'refunded', 'charged_back' => 5,
            'approved' => 4,
            'in_process', 'authorized', 'in_mediation' => 3,
            'pending' => 2,
            default => 1,
        };
    }

    /**
     * Aplica um pagamento do Mercado Pago ao pedido correspondente (external_reference = número do pedido).
     * @param array<string,mixed> $p
     */
    public static function applyMpPayment(array $p): void
    {
        $number = (int) ($p['external_reference'] ?? 0);
        $order = $number > 0 ? DB::one('SELECT * FROM orders WHERE number = ?', [$number]) : null;
        if (!$order) {
            Logger::warning('Pagamento MP sem pedido correspondente', ['payment' => $p['id'] ?? null, 'ref' => $p['external_reference'] ?? null]);
            return;
        }
        $status = (string) ($p['status'] ?? '');
        $paidCents = (int) round(((float) ($p['transaction_amount'] ?? 0)) * 100);
        $method = (string) ($p['payment_type_id'] ?? $p['payment_method_id'] ?? '');
        self::recordPayment((int) $order['id'], 'mercadopago', (string) $p['id'], $method, $status, $paidCents, $p);

        switch ($status) {
            case 'approved':
                if (($p['currency_id'] ?? 'BRL') !== 'BRL' || $paidCents + 1 < (int) $order['total_cents']) {
                    Orders::event((int) $order['id'], 'payment_mismatch', 'Pagamento aprovado com valor divergente (' . Money::format($paidCents) . '). Verifique manualmente.', [], 'sistema');
                    Logger::warning('Valor divergente no pagamento MP', ['order' => $order['id'], 'paid' => $paidCents, 'total' => $order['total_cents']]);
                    return;
                }
                $label = match ($method) {
                    'credit_card' => 'Cartão de crédito' . (!empty($p['installments']) ? ' em ' . (int) $p['installments'] . 'x' : ''),
                    'debit_card' => 'Cartão de débito',
                    'ticket' => 'Boleto',
                    'bank_transfer' => 'Pix',
                    default => 'Mercado Pago',
                };
                Orders::markPaid((int) $order['id'], $label . ' (Mercado Pago ' . $p['id'] . ').', 'Mercado Pago', (string) $p['id']);
                break;
            case 'pending':
            case 'in_process':
            case 'authorized':
            case 'in_mediation':
                if ($order['payment_status'] !== 'approved' && $order['status'] === 'pending') {
                    $new = $status === 'pending' ? 'pending' : 'in_process';
                    if ($order['payment_status'] !== $new) {
                        DB::exec('UPDATE orders SET payment_status = ?, mp_payment_id = COALESCE(mp_payment_id, ?) WHERE id = ?', [$new, (string) $p['id'], $order['id']]);
                        if ($new === 'in_process') {
                            Orders::event((int) $order['id'], 'payment_in_process', 'Pagamento em análise no Mercado Pago.', [], 'Mercado Pago');
                        }
                    }
                }
                break;
            case 'rejected':
                if ($order['payment_status'] !== 'approved' && $order['status'] === 'pending') {
                    DB::exec("UPDATE orders SET payment_status = 'rejected' WHERE id = ?", [$order['id']]);
                    Orders::event((int) $order['id'], 'payment_rejected', 'Pagamento recusado (' . ($p['status_detail'] ?? '') . ').', [], 'Mercado Pago');
                }
                break;
            case 'refunded':
            case 'charged_back':
                if ($order['status'] !== 'refunded' && (string) $order['mp_payment_id'] === (string) $p['id']) {
                    Orders::markRefunded((int) $order['id'], $status === 'charged_back' ? 'Chargeback no Mercado Pago.' : 'Estorno no Mercado Pago.', 'Mercado Pago', false);
                }
                break;
        }
    }

    /** Estorna no Mercado Pago (se aplicável) e marca o pedido como reembolsado. */
    public static function refund(int $orderId, bool $restock): void
    {
        $order = Orders::find($orderId);
        if (!$order) {
            return;
        }
        if (in_array($order['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp'], true) && $order['mp_payment_id'] && $order['payment_status'] === 'approved') {
            MercadoPago::refund((string) $order['mp_payment_id'], 'refund-' . $order['token']);
            Orders::markRefunded($orderId, 'Estorno solicitado ao Mercado Pago.', (string) (Auth::user()['name'] ?? 'admin'), $restock);
            return;
        }
        Orders::markRefunded($orderId, 'Reembolso manual registrado.', (string) (Auth::user()['name'] ?? 'admin'), $restock);
    }
}
