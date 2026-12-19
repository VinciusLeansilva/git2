<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Loja\Core\Money;

final class Coupons
{
    public const TYPES = ['percent' => 'Percentual (%)', 'fixed' => 'Valor fixo (R$)', 'free_shipping' => 'Frete grátis'];

    /** @return array<string,mixed>|null */
    public static function find(string $code): ?array
    {
        $code = mb_strtoupper(trim($code));
        if ($code === '' || mb_strlen($code) > 40) {
            return null;
        }
        return DB::one('SELECT * FROM coupons WHERE code = ?', [$code]);
    }

    /**
     * @return array{ok:bool,coupon?:array<string,mixed>,error?:string}
     */
    public static function validate(string $code, int $subtotalCents, ?string $email = null, bool $lock = false): array
    {
        $code = mb_strtoupper(trim($code));
        $c = $lock
            ? DB::one('SELECT * FROM coupons WHERE code = ? FOR UPDATE', [$code])
            : self::find($code);
        if (!$c || !(int) $c['active']) {
            return ['ok' => false, 'error' => 'Cupom inválido.'];
        }
        $now = time();
        if ($c['starts_at'] && strtotime((string) $c['starts_at']) > $now) {
            return ['ok' => false, 'error' => 'Este cupom ainda não está válido.'];
        }
        if ($c['ends_at'] && strtotime((string) $c['ends_at']) < $now) {
            return ['ok' => false, 'error' => 'Este cupom expirou.'];
        }
        if ($c['max_uses'] !== null && (int) $c['uses_count'] >= (int) $c['max_uses']) {
            return ['ok' => false, 'error' => 'Este cupom atingiu o limite de usos.'];
        }
        if ((int) $c['min_subtotal_cents'] > 0 && $subtotalCents < (int) $c['min_subtotal_cents']) {
            return ['ok' => false, 'error' => 'Cupom válido para compras a partir de ' . Money::format((int) $c['min_subtotal_cents']) . '.'];
        }
        if ($email !== null && $email !== '') {
            $email = mb_strtolower($email);
            if ($c['per_customer_limit'] !== null) {
                $used = (int) DB::val('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ? AND email = ?', [$c['id'], $email]);
                if ($used >= (int) $c['per_customer_limit']) {
                    return ['ok' => false, 'error' => 'Você já utilizou este cupom.'];
                }
            }
            if ((int) $c['first_purchase_only']) {
                $paid = (int) DB::val("SELECT COUNT(*) FROM orders WHERE email = ? AND paid_at IS NOT NULL", [$email]);
                if ($paid > 0) {
                    return ['ok' => false, 'error' => 'Cupom válido apenas para a primeira compra.'];
                }
            }
        }
        return ['ok' => true, 'coupon' => $c];
    }

    /** Registra o uso do cupom dentro da transação do pedido (respeita o limite de forma atômica). */
    public static function redeem(int $couponId, int $orderId, string $email): void
    {
        $ok = DB::exec(
            'UPDATE coupons SET uses_count = uses_count + 1 WHERE id = ? AND (max_uses IS NULL OR uses_count < max_uses)',
            [$couponId]
        );
        if ($ok !== 1) {
            throw \Loja\Core\ValidationException::one('coupon', 'Este cupom acabou de atingir o limite de usos.');
        }
        DB::insert('coupon_redemptions', ['coupon_id' => $couponId, 'order_id' => $orderId, 'email' => mb_strtolower($email)]);
    }

    /** Devolve o uso do cupom quando o pedido é cancelado/expira. */
    public static function release(int $orderId): void
    {
        $rows = DB::all('SELECT coupon_id FROM coupon_redemptions WHERE order_id = ?', [$orderId]);
        foreach ($rows as $r) {
            DB::exec('UPDATE coupons SET uses_count = GREATEST(CAST(uses_count AS SIGNED) - 1, 0) WHERE id = ?', [$r['coupon_id']]);
        }
        DB::exec('DELETE FROM coupon_redemptions WHERE order_id = ?', [$orderId]);
    }

    /** @param array<string,mixed> $c */
    public static function describe(array $c): string
    {
        return match ($c['type']) {
            'percent' => (int) $c['value'] . '% de desconto',
            'fixed' => Money::format((int) $c['value']) . ' de desconto',
            'free_shipping' => 'Frete grátis',
            default => '',
        };
    }
}
