<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Loja\Core\Logger;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\ValidationException;

/**
 * Ciclo de vida do pedido: criação (com reserva de estoque), pagamento, envio, cancelamento.
 */
final class Orders
{
    public const STATUS = [
        'pending' => 'Aguardando pagamento',
        'paid' => 'Pagamento aprovado',
        'processing' => 'Em separação',
        'shipped' => 'Enviado',
        'delivered' => 'Entregue',
        'canceled' => 'Cancelado',
        'refunded' => 'Reembolsado',
    ];
    public const STATUS_BADGE = [
        'pending' => 'badge-yellow', 'paid' => 'badge-green', 'processing' => 'badge-blue', 'shipped' => 'badge-purple',
        'delivered' => 'badge-green', 'canceled' => 'badge-gray', 'refunded' => 'badge-red',
    ];
    public const METHODS = [
        'pix' => 'Pix',
        'pix_mp' => 'Pix',
        'card_mp' => 'Cartão de crédito',
        'boleto_mp' => 'Boleto bancário',
        'whatsapp' => 'Combinar pelo WhatsApp',
    ];
    public const PAYMENT_STATUS = [
        'pending' => 'Pendente', 'in_process' => 'Em análise', 'approved' => 'Aprovado', 'rejected' => 'Recusado',
        'canceled' => 'Cancelado', 'expired' => 'Expirado', 'refunded' => 'Reembolsado',
    ];

    public const NUMBER_OFFSET = 1000;

    /**
     * Cria o pedido a partir do carrinho atual. Preços, estoque, cupom e frete são recalculados aqui.
     *
     * @param array<string,mixed> $d dados já validados do checkout
     * @return array<string,mixed> pedido criado
     */
    public static function createFromCart(array $d): array
    {
        $cart = Cart::current();
        if (!$cart) {
            throw ValidationException::one('cart', 'Seu carrinho está vazio.');
        }
        $cartLines = Cart::lines($cart);
        if (!$cartLines) {
            throw ValidationException::one('cart', 'Seu carrinho está vazio.');
        }
        $method = (string) $d['payment_method'];
        $isAdmin = Auth::check();

        $orderId = DB::tx(static function () use ($cart, $cartLines, $d, $method, $isAdmin): int {
            $variantIds = array_map(static fn (array $l): int => (int) $l['variant_id'], $cartLines);
            sort($variantIds);
            $locked = DB::all(
                'SELECT v.*, p.name AS product_name, p.status AS product_status, p.is_demo, p.type, p.has_variants
                 FROM product_variants v JOIN products p ON p.id = v.product_id
                 WHERE v.id IN (' . DB::in($variantIds) . ') ORDER BY v.id FOR UPDATE',
                $variantIds
            );
            $byId = [];
            foreach ($locked as $v) {
                $byId[(int) $v['id']] = $v;
            }

            $items = [];
            $hasDemo = false;
            foreach ($cartLines as $l) {
                $v = $byId[(int) $l['variant_id']] ?? null;
                $qty = (int) $l['quantity'];
                if (!$v || !(int) $v['active'] || $v['product_status'] !== 'active' || ((int) $v['is_demo'] && !$isAdmin)) {
                    throw ValidationException::one('cart', '"' . ($l['name'] ?? 'Produto') . '" não está mais disponível. Remova-o do carrinho para continuar.');
                }
                if ((int) $v['track_stock'] && (int) $v['stock'] < $qty) {
                    $left = max(0, (int) $v['stock']);
                    throw ValidationException::one('cart', $left > 0
                        ? 'Restam apenas ' . $left . ' unidade(s) de "' . $v['product_name'] . '". Ajuste a quantidade no carrinho.'
                        : '"' . $v['product_name'] . '" acabou de esgotar. Remova-o do carrinho para continuar.');
                }
                $hasDemo = $hasDemo || (int) $v['is_demo'];
                $items[] = [
                    'variant' => $v,
                    'quantity' => $qty,
                    'unit_price_cents' => (int) $v['price_cents'],
                ];
            }

            $requiresShipping = (bool) array_filter($items, static fn (array $i): bool => $i['variant']['type'] === 'physical');
            $weight = array_sum(array_map(static fn (array $i): int => $i['variant']['type'] === 'physical' ? (int) $i['variant']['weight_g'] * $i['quantity'] : 0, $items));
            $subtotal = array_sum(array_map(static fn (array $i): int => $i['unit_price_cents'] * $i['quantity'], $items));

            $email = mb_strtolower((string) $d['email']);
            $coupon = null;
            if (!empty($cart['coupon_code'])) {
                $check = Coupons::validate((string) $cart['coupon_code'], $subtotal, $email, true);
                if (!$check['ok']) {
                    throw ValidationException::one('coupon', ($check['error'] ?? 'Cupom inválido.') . ' Remova o cupom para continuar.');
                }
                $coupon = $check['coupon'];
            }
            $couponArg = $coupon ? ['type' => (string) $coupon['type'], 'value' => (int) $coupon['value']] : null;
            $isPix = in_array($method, ['pix', 'pix_mp'], true);
            $pixPercent = (float) Settings::get('pix_discount_percent');
            $pre = Totals::compute(array_map(static fn (array $i): array => ['unit_price_cents' => $i['unit_price_cents'], 'quantity' => $i['quantity']], $items), $couponArg, 0, $isPix, $pixPercent);

            $shipping = null;
            if ($requiresShipping) {
                $shipping = Shipping::option((string) $d['cep'], $pre['subtotal'] - $pre['discount'], $weight, (string) $d['shipping_option']);
                if ($shipping === null) {
                    throw ValidationException::one('shipping_option', 'Selecione uma opção de entrega válida para o seu CEP.');
                }
            }
            $totals = Totals::compute(
                array_map(static fn (array $i): array => ['unit_price_cents' => $i['unit_price_cents'], 'quantity' => $i['quantity']], $items),
                $couponArg,
                $shipping['price_cents'] ?? 0,
                $isPix,
                $pixPercent
            );

            $customerId = self::upsertCustomer($d, $email);
            if (!empty($d['accepts_marketing'])) {
                // Opt-in explícito no checkout entra na mesma lista (com link de descadastro) da newsletter.
                Newsletter::subscribe($email, (string) $d['name'], 'checkout', (string) ($d['ip'] ?? ''));
            }
            $pickup = $shipping && $shipping['pickup'];
            $expires = match ($method) {
                'card_mp', 'boleto_mp' => date('Y-m-d H:i:s', time() + 86400 * max(1, Settings::int('mp_order_expiration_days', 4))),
                default => date('Y-m-d H:i:s', time() + 3600 * max(1, Settings::int('order_expiration_hours', 24))),
            };

            $orderId = DB::insert('orders', [
                'token' => Str::token(20),
                'customer_id' => $customerId,
                'cart_id' => (int) $cart['id'],
                'email' => $email,
                'name' => mb_substr((string) $d['name'], 0, 120),
                'phone' => Str::digits((string) ($d['phone'] ?? '')) ?: null,
                'cpf' => Str::digits((string) ($d['cpf'] ?? '')) ?: null,
                'status' => 'pending',
                'payment_method' => $method,
                'payment_status' => 'pending',
                'subtotal_cents' => $totals['subtotal'],
                'discount_cents' => $totals['discount'],
                'pix_discount_cents' => $totals['pix_discount'],
                'shipping_cents' => $totals['shipping'],
                'total_cents' => $totals['total'],
                'coupon_code' => $coupon['code'] ?? null,
                'requires_shipping' => $requiresShipping ? 1 : 0,
                'shipping_method' => $shipping['name'] ?? null,
                'shipping_days_min' => $shipping['days_min'] ?? null,
                'shipping_days_max' => $shipping['days_max'] ?? null,
                'ship_cep' => $requiresShipping && !$pickup ? Str::digits((string) $d['cep']) : null,
                'ship_street' => $requiresShipping && !$pickup ? mb_substr((string) $d['street'], 0, 160) : null,
                'ship_number' => $requiresShipping && !$pickup ? mb_substr((string) $d['number'], 0, 20) : null,
                'ship_complement' => $requiresShipping && !$pickup ? (mb_substr((string) ($d['complement'] ?? ''), 0, 80) ?: null) : null,
                'ship_district' => $requiresShipping && !$pickup ? mb_substr((string) $d['district'], 0, 80) : null,
                'ship_city' => $requiresShipping && !$pickup ? mb_substr((string) $d['city'], 0, 80) : null,
                'ship_uf' => $requiresShipping && !$pickup ? strtoupper((string) $d['uf']) : null,
                'customer_note' => ($d['note'] ?? '') !== '' ? mb_substr((string) $d['note'], 0, 500) : null,
                'internal_note' => $hasDemo ? 'Pedido de teste (contém produto de demonstração).' : null,
                'accepts_marketing' => !empty($d['accepts_marketing']) ? 1 : 0,
                'ip' => $d['ip'] ?? null,
                'user_agent' => $d['user_agent'] ?? null,
                'utm' => $cart['utm'] ?? null,
                'pix_expires_at' => $expires,
            ]);
            DB::exec('UPDATE orders SET number = ? WHERE id = ?', [$orderId + self::NUMBER_OFFSET, $orderId]);

            $productIds = [];
            foreach ($items as $i) {
                $v = $i['variant'];
                DB::insert('order_items', [
                    'order_id' => $orderId,
                    'product_id' => (int) $v['product_id'],
                    'variant_id' => (int) $v['id'],
                    'type' => $v['type'],
                    'sku' => $v['sku'],
                    'name' => mb_substr((string) $v['product_name'], 0, 200),
                    'variant_title' => (int) $v['has_variants'] ? mb_substr((string) $v['title'], 0, 200) : null,
                    'unit_price_cents' => $i['unit_price_cents'],
                    'quantity' => $i['quantity'],
                    'total_cents' => $i['unit_price_cents'] * $i['quantity'],
                    'weight_g' => (int) $v['weight_g'],
                ]);
                if ((int) $v['track_stock']) {
                    self::moveStock((int) $v['id'], -$i['quantity'], 'pedido', $orderId, true);
                }
                $productIds[(int) $v['product_id']] = true;
            }
            foreach (array_keys($productIds) as $pid) {
                Catalog::refreshAggregates($pid);
            }
            if ($coupon) {
                Coupons::redeem((int) $coupon['id'], $orderId, $email);
            }
            self::event($orderId, 'created', 'Pedido criado (' . (self::METHODS[$method] ?? $method) . ').', [], 'cliente');
            Cart::markConverted((int) $cart['id'], $orderId);
            return $orderId;
        });

        $order = self::find($orderId);
        if ((int) $order['total_cents'] === 0) {
            self::markPaid($orderId, 'Pedido com valor zero (cupom integral).', 'sistema');
            $order = self::find($orderId);
        }
        return $order;
    }

    /** @param array<string,mixed> $d */
    private static function upsertCustomer(array $d, string $email): int
    {
        $accepts = !empty($d['accepts_marketing']) ? 1 : 0;
        DB::exec(
            'INSERT INTO customers (email, name, phone, cpf, accepts_marketing, marketing_consent_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), phone = COALESCE(VALUES(phone), phone), cpf = COALESCE(VALUES(cpf), cpf),
               marketing_consent_at = IF(VALUES(accepts_marketing) = 1 AND accepts_marketing = 0, NOW(), marketing_consent_at),
               accepts_marketing = GREATEST(accepts_marketing, VALUES(accepts_marketing)), anonymized_at = NULL',
            [
                $email,
                mb_substr((string) $d['name'], 0, 120),
                Str::digits((string) ($d['phone'] ?? '')) ?: null,
                Str::digits((string) ($d['cpf'] ?? '')) ?: null,
                $accepts,
                $accepts ? DB::now() : null,
            ]
        );
        return (int) DB::val('SELECT id FROM customers WHERE email = ?', [$email]);
    }

    /**
     * Ajusta estoque registrando o movimento. Com $strict, falha se não houver saldo.
     */
    public static function moveStock(int $variantId, int $delta, string $reason, ?int $orderId = null, bool $strict = false): void
    {
        if ($delta < 0 && $strict) {
            $ok = DB::exec('UPDATE product_variants SET stock = stock + ? WHERE id = ? AND stock >= ?', [$delta, $variantId, -$delta]);
            if ($ok !== 1) {
                throw ValidationException::one('cart', 'Estoque insuficiente para um dos produtos.');
            }
        } else {
            DB::exec('UPDATE product_variants SET stock = stock + ? WHERE id = ?', [$delta, $variantId]);
        }
        $after = (int) DB::val('SELECT stock FROM product_variants WHERE id = ?', [$variantId]);
        DB::insert('stock_movements', [
            'variant_id' => $variantId,
            'delta' => $delta,
            'stock_after' => $after,
            'reason' => mb_substr($reason, 0, 60),
            'order_id' => $orderId,
            'admin_id' => Auth::id(),
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM orders WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public static function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        return DB::one('SELECT * FROM orders WHERE token = ?', [$token]);
    }

    /** @return list<array<string,mixed>> */
    public static function items(int $orderId): array
    {
        return DB::all(
            'SELECT oi.*, (SELECT pi.file FROM product_images pi WHERE pi.product_id = oi.product_id ORDER BY pi.position, pi.id LIMIT 1) AS image,
                    p.slug
             FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id',
            [$orderId]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function events(int $orderId): array
    {
        return DB::all('SELECT * FROM order_events WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    public static function event(int $orderId, string $type, string $message, array $data = [], ?string $actor = null): void
    {
        $actor ??= ($u = Auth::user()) ? (string) $u['name'] : 'sistema';
        DB::insert('order_events', [
            'order_id' => $orderId,
            'type' => mb_substr($type, 0, 40),
            'message' => mb_substr($message, 0, 500),
            'data' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
            'actor' => mb_substr($actor, 0, 80),
        ]);
    }

    /**
     * Confirma o pagamento (idempotente). Reserva o estoque de novo se o pedido já havia expirado.
     */
    public static function markPaid(int $orderId, string $note, string $actor = 'sistema', ?string $mpPaymentId = null): bool
    {
        $changed = DB::tx(static function () use ($orderId, $note, $actor, $mpPaymentId): bool {
            $o = DB::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if (!$o || $o['payment_status'] === 'approved' || in_array($o['status'], ['refunded'], true)) {
                return false;
            }
            $items = DB::all('SELECT * FROM order_items WHERE order_id = ?', [$orderId]);
            if ((int) $o['stock_released'] === 1) {
                $short = [];
                foreach ($items as $i) {
                    if (!$i['variant_id']) {
                        continue;
                    }
                    $v = DB::one('SELECT stock, track_stock FROM product_variants WHERE id = ? FOR UPDATE', [$i['variant_id']]);
                    if ($v && (int) $v['track_stock']) {
                        if ((int) $v['stock'] < (int) $i['quantity']) {
                            $short[] = $i['name'];
                        }
                        self::moveStock((int) $i['variant_id'], -(int) $i['quantity'], 'pagamento após expirar', $orderId);
                    }
                }
                if ($short) {
                    self::event($orderId, 'stock_warning', 'ATENÇÃO: pagamento recebido após o pedido expirar e não há estoque suficiente de: ' . implode(', ', $short) . '.', [], 'sistema');
                }
                foreach (array_unique(array_filter(array_map(static fn (array $i): ?int => $i['product_id'] ? (int) $i['product_id'] : null, $items))) as $pid) {
                    Catalog::refreshAggregates($pid);
                }
            }
            $allDigital = $items && !array_filter($items, static fn (array $i): bool => $i['type'] === 'physical');
            DB::exec(
                "UPDATE orders SET status = ?, payment_status = 'approved', paid_at = NOW(), stock_released = 0,
                    delivered_at = IF(? = 1, NOW(), delivered_at), canceled_at = NULL, cancel_reason = NULL,
                    mp_payment_id = COALESCE(?, mp_payment_id)
                 WHERE id = ?",
                [$allDigital ? 'delivered' : 'paid', $allDigital ? 1 : 0, $mpPaymentId, $orderId]
            );
            foreach ($items as $i) {
                if ($i['product_id']) {
                    DB::exec('UPDATE products SET sales_count = sales_count + ? WHERE id = ?', [(int) $i['quantity'], $i['product_id']]);
                }
            }
            if ($o['customer_id']) {
                DB::exec(
                    'UPDATE customers SET orders_count = orders_count + 1, total_spent_cents = total_spent_cents + ?,
                        first_order_at = COALESCE(first_order_at, NOW()), last_order_at = NOW() WHERE id = ?',
                    [(int) $o['total_cents'], $o['customer_id']]
                );
            }
            Downloads::grantForOrder($orderId);
            self::event($orderId, 'paid', 'Pagamento confirmado. ' . $note, [], $actor);
            if ($allDigital) {
                self::event($orderId, 'delivered', 'Produtos digitais liberados para download.', [], 'sistema');
            }
            return true;
        });
        if ($changed) {
            $order = self::find($orderId);
            Notifier::orderPaid($order);
            Analytics::server('order_paid', null, (int) $order['total_cents']);
        }
        return $changed;
    }

    /** Cancela pedido não enviado; devolve estoque e cupom. */
    public static function cancel(int $orderId, string $reason, string $actor = 'sistema', bool $notify = true, string $paymentStatus = 'canceled'): bool
    {
        $changed = DB::tx(static function () use ($orderId, $reason, $actor, $paymentStatus): bool {
            $o = DB::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if (!$o || in_array($o['status'], ['canceled', 'refunded', 'shipped', 'delivered'], true)) {
                return false;
            }
            self::releaseStock($o);
            Coupons::release($orderId);
            DB::exec(
                "UPDATE orders SET status = 'canceled', payment_status = IF(payment_status = 'approved', payment_status, ?), canceled_at = NOW(), cancel_reason = ? WHERE id = ?",
                [$paymentStatus, mb_substr($reason, 0, 255), $orderId]
            );
            self::event($orderId, 'canceled', 'Pedido cancelado: ' . $reason, [], $actor);
            return true;
        });
        if ($changed && $notify) {
            Notifier::orderCanceled(self::find($orderId));
        }
        return $changed;
    }

    /** @param array<string,mixed> $o pedido já bloqueado na transação */
    private static function releaseStock(array $o): void
    {
        if ((int) $o['stock_released'] === 1) {
            return;
        }
        $items = DB::all('SELECT * FROM order_items WHERE order_id = ?', [$o['id']]);
        $pids = [];
        foreach ($items as $i) {
            if (!$i['variant_id']) {
                continue;
            }
            $tracked = (int) DB::val('SELECT track_stock FROM product_variants WHERE id = ?', [$i['variant_id']]);
            if ($tracked) {
                self::moveStock((int) $i['variant_id'], (int) $i['quantity'], 'devolução (pedido ' . $o['number'] . ')', (int) $o['id']);
            }
            if ($i['product_id']) {
                $pids[(int) $i['product_id']] = true;
            }
        }
        foreach (array_keys($pids) as $pid) {
            Catalog::refreshAggregates($pid);
        }
        DB::exec('UPDATE orders SET stock_released = 1 WHERE id = ?', [$o['id']]);
    }

    /** Marca como reembolsado (após estorno no Mercado Pago ou manual). */
    public static function markRefunded(int $orderId, string $note, string $actor, bool $restock): bool
    {
        $changed = DB::tx(static function () use ($orderId, $note, $actor, $restock): bool {
            $o = DB::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if (!$o || $o['status'] === 'refunded') {
                return false;
            }
            if ($restock) {
                self::releaseStock($o);
            }
            if ($o['paid_at'] !== null) {
                foreach (DB::all('SELECT product_id, quantity FROM order_items WHERE order_id = ? AND product_id IS NOT NULL', [$orderId]) as $i) {
                    DB::exec('UPDATE products SET sales_count = GREATEST(CAST(sales_count AS SIGNED) - ?, 0) WHERE id = ?', [(int) $i['quantity'], $i['product_id']]);
                }
                if ($o['customer_id']) {
                    DB::exec(
                        'UPDATE customers SET orders_count = GREATEST(CAST(orders_count AS SIGNED) - 1, 0), total_spent_cents = GREATEST(CAST(total_spent_cents AS SIGNED) - ?, 0) WHERE id = ?',
                        [(int) $o['total_cents'], $o['customer_id']]
                    );
                }
            }
            DB::exec("UPDATE orders SET status = 'refunded', payment_status = 'refunded', refunded_at = NOW() WHERE id = ?", [$orderId]);
            DB::exec('UPDATE downloads SET expires_at = NOW() WHERE order_id = ?', [$orderId]);
            self::event($orderId, 'refunded', 'Pedido reembolsado. ' . $note, [], $actor);
            return true;
        });
        if ($changed) {
            Notifier::orderRefunded(self::find($orderId));
        }
        return $changed;
    }

    /** Atualiza o status de atendimento (separação, envio, entrega). */
    public static function setFulfillment(int $orderId, string $status, array $tracking = []): bool
    {
        if (!in_array($status, ['processing', 'shipped', 'delivered'], true)) {
            throw ValidationException::one('status', 'Status inválido.');
        }
        $o = self::find($orderId);
        if (!$o || $o['payment_status'] !== 'approved' || in_array($o['status'], ['canceled', 'refunded'], true)) {
            throw ValidationException::one('status', 'Só é possível atualizar o envio de pedidos pagos.');
        }
        $fields = ['status' => $status];
        if ($status === 'shipped') {
            $fields['shipped_at'] = $o['shipped_at'] ?? DB::now();
            $code = trim((string) ($tracking['code'] ?? ''));
            if ($code !== '') {
                $fields['tracking_code'] = mb_substr($code, 0, 80);
            }
            $carrier = trim((string) ($tracking['carrier'] ?? ''));
            if ($carrier !== '') {
                $fields['carrier'] = mb_substr($carrier, 0, 60);
            }
            $url = trim((string) ($tracking['url'] ?? ''));
            if ($url !== '' && preg_match('#^https://#i', $url)) {
                $fields['tracking_url'] = mb_substr($url, 0, 255);
            } elseif ($code !== '' && preg_match('/^[A-Z]{2}\d{9}[A-Z]{2}$/', strtoupper($code))) {
                $fields['tracking_url'] = 'https://rastreamento.correios.com.br/app/index.php?objeto=' . rawurlencode(strtoupper($code));
            }
        }
        if ($status === 'delivered') {
            $fields['delivered_at'] = $o['delivered_at'] ?? DB::now();
        }
        DB::update('orders', $fields, 'id = ?', [$orderId]);
        $msg = match ($status) {
            'processing' => 'Pedido em separação.',
            'shipped' => 'Pedido enviado' . (!empty($fields['tracking_code']) ? ' (rastreio ' . $fields['tracking_code'] . ')' : '') . '.',
            'delivered' => 'Pedido entregue.',
        };
        self::event($orderId, $status, $msg);
        $order = self::find($orderId);
        if ($status === 'shipped' && $o['status'] !== 'shipped') {
            Notifier::orderShipped($order);
        } elseif ($status === 'delivered' && $o['status'] !== 'delivered') {
            Notifier::orderDelivered($order);
        }
        return true;
    }

    /** Expira pedidos pendentes cujo prazo de pagamento passou. */
    public static function expireStale(): int
    {
        $rows = DB::all(
            "SELECT id, payment_method, mp_payment_id, mp_preference_id FROM orders
             WHERE status = 'pending' AND payment_status IN ('pending','in_process','rejected')
               AND pix_expires_at IS NOT NULL AND pix_expires_at < NOW() - INTERVAL 15 MINUTE
             ORDER BY id LIMIT 100"
        );
        $n = 0;
        foreach ($rows as $r) {
            if (in_array($r['payment_method'], ['pix_mp', 'card_mp', 'boleto_mp'], true)) {
                try {
                    Payments::syncOrder((int) $r['id']);
                    $fresh = self::find((int) $r['id']);
                    if (!$fresh || $fresh['status'] !== 'pending' || $fresh['payment_status'] === 'in_process') {
                        continue;
                    }
                } catch (\Throwable $e) {
                    Logger::warning('Falha ao sincronizar antes de expirar', ['order' => $r['id'], 'error' => $e->getMessage()]);
                    continue;
                }
            }
            if (self::cancel((int) $r['id'], 'prazo de pagamento expirado', 'sistema', true, 'expired')) {
                $n++;
            }
        }
        return $n;
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUS[$status] ?? $status;
    }

    /** Etapas para a linha do tempo exibida ao cliente. */
    public static function timeline(array $o): array
    {
        $canceled = in_array($o['status'], ['canceled', 'refunded'], true);
        $steps = [
            ['key' => 'created', 'label' => 'Pedido recebido', 'at' => $o['created_at'], 'done' => true],
            ['key' => 'paid', 'label' => 'Pagamento aprovado', 'at' => $o['paid_at'], 'done' => $o['paid_at'] !== null],
        ];
        if ((int) $o['requires_shipping']) {
            $steps[] = ['key' => 'processing', 'label' => 'Em separação', 'at' => null, 'done' => in_array($o['status'], ['processing', 'shipped', 'delivered'], true)];
            $steps[] = ['key' => 'shipped', 'label' => 'Enviado', 'at' => $o['shipped_at'], 'done' => $o['shipped_at'] !== null];
        }
        $steps[] = ['key' => 'delivered', 'label' => (int) $o['requires_shipping'] ? 'Entregue' : 'Download liberado', 'at' => $o['delivered_at'], 'done' => $o['delivered_at'] !== null];
        return ['steps' => $steps, 'canceled' => $canceled];
    }
}
