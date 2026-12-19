<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Loja\Core\Kernel;
use Loja\Core\Settings;
use Loja\Core\Str;
use Loja\Core\ValidationException;

/**
 * Carrinho persistido no banco, identificado por cookie (permite recuperar carrinho abandonado).
 */
final class Cart
{
    public const COOKIE = 'loja_cart';
    private const MAX_QTY = 99;
    private const MAX_LINES = 50;

    /** @var array<string,mixed>|null|false */
    private static array|null|false $current = false;
    private static ?string $tokenOverride = null;

    public static function reset(?string $token = null): void
    {
        self::$current = false;
        self::$tokenOverride = $token;
    }

    private static function token(): ?string
    {
        $t = self::$tokenOverride ?? ($_COOKIE[self::COOKIE] ?? null);
        return is_string($t) && preg_match('/^[a-f0-9]{40}$/', $t) ? $t : null;
    }

    /** @return array<string,mixed>|null */
    public static function current(bool $create = false): ?array
    {
        if (self::$current === false) {
            $token = self::token();
            self::$current = $token ? DB::one("SELECT * FROM carts WHERE token = ? AND status = 'active'", [$token]) : null;
        }
        if (self::$current === null && $create) {
            $token = Str::token(20);
            $id = DB::insert('carts', ['token' => $token, 'utm' => self::utmFromCookie()]);
            self::setCookie($token);
            self::$tokenOverride = $token;
            self::$current = DB::one('SELECT * FROM carts WHERE id = ?', [$id]);
        }
        return self::$current ?: null;
    }

    public static function setCookie(string $token): void
    {
        $_COOKIE[self::COOKIE] = $token;
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie(self::COOKIE, $token, [
                'expires' => time() + 60 * 86400,
                'path' => '/',
                'secure' => Kernel::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    private static function utmFromCookie(): ?string
    {
        $utm = $_COOKIE['loja_utm'] ?? null;
        return is_string($utm) ? mb_substr($utm, 0, 500) : null;
    }

    /** @return list<array<string,mixed>> */
    public static function lines(?array $cart = null): array
    {
        $cart ??= self::current();
        if (!$cart) {
            return [];
        }
        $rows = DB::all(
            'SELECT ci.variant_id, ci.quantity, v.title AS variant_title, v.sku, v.price_cents, v.compare_at_cents, v.stock, v.track_stock,
                    v.weight_g, v.active AS variant_active, p.id AS product_id, p.name, p.slug, p.type, p.status, p.is_demo, p.has_variants,
                    (SELECT pi.file FROM product_images pi WHERE pi.product_id = p.id ORDER BY pi.position, pi.id LIMIT 1) AS image
             FROM cart_items ci
             JOIN product_variants v ON v.id = ci.variant_id
             JOIN products p ON p.id = v.product_id
             WHERE ci.cart_id = ?
             ORDER BY ci.added_at, ci.variant_id',
            [$cart['id']]
        );
        $lines = [];
        foreach ($rows as $r) {
            $available = (int) $r['variant_active'] === 1 && $r['status'] === 'active' && (!(int) $r['is_demo'] || Auth::check());
            $maxQty = (int) $r['track_stock'] ? max(0, (int) $r['stock']) : self::MAX_QTY;
            $r['available'] = $available && $maxQty > 0;
            $r['max_qty'] = min(self::MAX_QTY, $maxQty);
            $r['quantity'] = (int) $r['quantity'];
            $r['unit_price_cents'] = (int) $r['price_cents'];
            $r['line_total_cents'] = $r['unit_price_cents'] * $r['quantity'];
            $r['stock_issue'] = $r['available'] && $r['quantity'] > $r['max_qty'];
            $lines[] = $r;
        }
        return $lines;
    }

    public static function count(): int
    {
        $token = self::token();
        if (!$token) {
            return 0;
        }
        return (int) DB::val(
            "SELECT COALESCE(SUM(ci.quantity), 0) FROM cart_items ci JOIN carts c ON c.id = ci.cart_id WHERE c.token = ? AND c.status = 'active'",
            [$token]
        );
    }

    public static function add(int $variantId, int $qty): void
    {
        $qty = max(1, min(self::MAX_QTY, $qty));
        $v = DB::one(
            'SELECT v.*, p.status, p.is_demo, p.name FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?',
            [$variantId]
        );
        if (!$v || !(int) $v['active'] || $v['status'] !== 'active' || ((int) $v['is_demo'] && !Auth::check())) {
            throw ValidationException::one('variant', 'Este produto não está disponível.');
        }
        $cart = self::current(true);
        $existing = (int) DB::val('SELECT quantity FROM cart_items WHERE cart_id = ? AND variant_id = ?', [$cart['id'], $variantId]);
        $newQty = min(self::MAX_QTY, $existing + $qty);
        if ((int) $v['track_stock']) {
            $stock = max(0, (int) $v['stock']);
            if ($stock <= 0) {
                throw ValidationException::one('variant', 'Produto esgotado no momento.');
            }
            if ($newQty > $stock) {
                throw ValidationException::one('quantity', 'Temos apenas ' . $stock . ' unidade(s) em estoque' . ($existing ? ' e você já tem ' . $existing . ' no carrinho.' : '.'));
            }
        }
        if (!$existing && (int) DB::val('SELECT COUNT(*) FROM cart_items WHERE cart_id = ?', [$cart['id']]) >= self::MAX_LINES) {
            throw ValidationException::one('cart', 'Seu carrinho atingiu o limite de itens diferentes.');
        }
        DB::exec(
            'INSERT INTO cart_items (cart_id, variant_id, quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)',
            [$cart['id'], $variantId, $newQty]
        );
        self::touch((int) $cart['id']);
    }

    public static function update(int $variantId, int $qty): void
    {
        $cart = self::current();
        if (!$cart) {
            return;
        }
        if ($qty <= 0) {
            self::remove($variantId);
            return;
        }
        $qty = min(self::MAX_QTY, $qty);
        $v = DB::one('SELECT stock, track_stock FROM product_variants WHERE id = ?', [$variantId]);
        if ($v && (int) $v['track_stock'] && $qty > (int) $v['stock']) {
            $qty = max(1, (int) $v['stock']);
            DB::exec('UPDATE cart_items SET quantity = ? WHERE cart_id = ? AND variant_id = ?', [$qty, $cart['id'], $variantId]);
            self::touch((int) $cart['id']);
            throw ValidationException::one('quantity', 'Quantidade ajustada ao estoque disponível (' . $qty . ').');
        }
        DB::exec('UPDATE cart_items SET quantity = ? WHERE cart_id = ? AND variant_id = ?', [$qty, $cart['id'], $variantId]);
        self::touch((int) $cart['id']);
    }

    public static function remove(int $variantId): void
    {
        $cart = self::current();
        if ($cart) {
            DB::exec('DELETE FROM cart_items WHERE cart_id = ? AND variant_id = ?', [$cart['id'], $variantId]);
            self::touch((int) $cart['id']);
        }
    }

    public static function setCoupon(?string $code): void
    {
        $cart = self::current(true);
        DB::exec('UPDATE carts SET coupon_code = ? WHERE id = ?', [$code !== null ? mb_strtoupper($code) : null, $cart['id']]);
        self::$current = false;
    }

    /** Guarda o contato digitado no checkout (para lembrete de carrinho abandonado). */
    public static function setContact(string $email, string $name, string $phone, bool $acceptsMarketing): void
    {
        $cart = self::current();
        if (!$cart) {
            return;
        }
        DB::exec(
            'UPDATE carts SET email = ?, name = ?, phone = ?, accepts_marketing = ?, last_activity_at = NOW() WHERE id = ?',
            [mb_strtolower($email) ?: null, $name !== '' ? mb_substr($name, 0, 120) : null, $phone !== '' ? mb_substr($phone, 0, 30) : null, $acceptsMarketing ? 1 : 0, $cart['id']]
        );
        self::$current = false;
    }

    public static function setCep(string $cep): void
    {
        $cart = self::current();
        if ($cart) {
            DB::exec('UPDATE carts SET cep = ? WHERE id = ?', [Str::digits($cep) ?: null, $cart['id']]);
            self::$current = false;
        }
    }

    private static function touch(int $cartId): void
    {
        DB::exec('UPDATE carts SET last_activity_at = NOW() WHERE id = ?', [$cartId]);
        self::$current = false;
    }

    public static function markConverted(int $cartId, int $orderId): void
    {
        DB::exec("UPDATE carts SET status = 'converted', recovered_order_id = IF(recovery_sent_at IS NOT NULL, ?, recovered_order_id) WHERE id = ?", [$orderId, $cartId]);
        self::$current = false;
    }

    /** Restaura um carrinho a partir do link do e-mail de lembrete. */
    public static function restore(string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return false;
        }
        $cart = DB::one("SELECT * FROM carts WHERE token = ? AND status = 'active'", [$token]);
        if (!$cart) {
            return false;
        }
        self::setCookie($token);
        self::reset($token);
        return true;
    }

    /**
     * Resumo do carrinho para drawer, página do carrinho e checkout.
     * @return array<string,mixed>
     */
    public static function summary(?string $cep = null, ?string $paymentMethod = null): array
    {
        $cart = self::current();
        $lines = $cart ? self::lines($cart) : [];
        $valid = array_values(array_filter($lines, static fn (array $l): bool => $l['available']));
        $count = array_sum(array_map(static fn (array $l): int => $l['quantity'], $valid));
        $requiresShipping = false;
        $weight = 0;
        foreach ($valid as $l) {
            if ($l['type'] === 'physical') {
                $requiresShipping = true;
                $weight += (int) $l['weight_g'] * $l['quantity'];
            }
        }

        $coupon = null;
        $couponError = null;
        $subtotal = array_sum(array_map(static fn (array $l): int => $l['unit_price_cents'] * min($l['quantity'], $l['max_qty']), $valid));
        if ($cart && $cart['coupon_code']) {
            $check = Coupons::validate((string) $cart['coupon_code'], $subtotal, $cart['email'] ? (string) $cart['email'] : null);
            if ($check['ok']) {
                $coupon = $check['coupon'];
            } else {
                $couponError = $check['error'];
            }
        }

        $pixPercent = (float) Settings::get('pix_discount_percent');
        $isPix = in_array($paymentMethod, ['pix', 'pix_mp'], true);
        $totals = Totals::compute(
            array_map(static fn (array $l): array => ['unit_price_cents' => $l['unit_price_cents'], 'quantity' => min($l['quantity'], $l['max_qty'])], $valid),
            $coupon ? ['type' => (string) $coupon['type'], 'value' => (int) $coupon['value']] : null,
            0,
            $isPix,
            $pixPercent
        );
        $afterDiscount = $totals['subtotal'] - $totals['discount'];
        $freeAbove = Settings::int('free_shipping_above_cents');
        $pixPreview = Totals::compute(
            array_map(static fn (array $l): array => ['unit_price_cents' => $l['unit_price_cents'], 'quantity' => min($l['quantity'], $l['max_qty'])], $valid),
            $coupon ? ['type' => (string) $coupon['type'], 'value' => (int) $coupon['value']] : null,
            0,
            true,
            $pixPercent
        );

        return [
            'cart' => $cart,
            'lines' => $lines,
            'count' => $count,
            'requires_shipping' => $requiresShipping,
            'weight_g' => $weight,
            'coupon' => $coupon,
            'coupon_code' => $cart['coupon_code'] ?? null,
            'coupon_error' => $couponError,
            'totals' => $totals,
            'after_discount' => $afterDiscount,
            'pix_total' => $pixPreview['total'],
            'pix_percent' => $pixPercent,
            'free_shipping_above' => $freeAbove,
            'free_shipping_missing' => ($requiresShipping && $freeAbove > 0) ? max(0, $freeAbove - $afterDiscount) : 0,
            'free_shipping_progress' => ($requiresShipping && $freeAbove > 0) ? min(100, (int) floor($afterDiscount * 100 / $freeAbove)) : 100,
            'has_issues' => count($valid) !== count($lines) || (bool) array_filter($valid, static fn (array $l): bool => $l['stock_issue']),
        ];
    }

    /** Dados compactos para respostas AJAX (drawer). */
    public static function json(): array
    {
        $s = self::summary();
        return [
            'count' => $s['count'],
            'subtotal' => $s['totals']['subtotal'],
            'subtotal_fmt' => money($s['totals']['subtotal']),
            'discount_fmt' => money($s['totals']['discount']),
            'total_fmt' => money($s['totals']['subtotal'] - $s['totals']['discount']),
            'pix_total_fmt' => money($s['pix_total']),
            'pix_percent' => $s['pix_percent'],
            'coupon' => $s['coupon_code'],
            'coupon_error' => $s['coupon_error'],
            'free_shipping_missing_fmt' => $s['free_shipping_missing'] > 0 ? money($s['free_shipping_missing']) : null,
            'free_shipping_progress' => $s['free_shipping_progress'],
            'requires_shipping' => $s['requires_shipping'],
            'free_shipping_enabled' => $s['free_shipping_above'] > 0,
            'lines' => array_map(static fn (array $l): array => [
                'variant_id' => (int) $l['variant_id'],
                'name' => $l['name'],
                'variant' => $l['has_variants'] ? $l['variant_title'] : null,
                'url' => '/produto/' . $l['slug'],
                'image' => img_url($l['image'], 400),
                'quantity' => $l['quantity'],
                'max_qty' => $l['max_qty'],
                'price_fmt' => money($l['unit_price_cents']),
                'total_fmt' => money($l['line_total_cents']),
                'available' => $l['available'],
            ], $s['lines']),
        ];
    }
}
