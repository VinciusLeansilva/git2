<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\Money;

/**
 * Cálculo puro dos totais do pedido (sem banco). Sempre feito no servidor.
 *
 * Ordem: subtotal → cupom → desconto Pix (sobre produtos, não sobre o frete) → frete.
 */
final class Totals
{
    /**
     * @param list<array{unit_price_cents:int,quantity:int}> $lines
     * @param array{type:string,value:int}|null $coupon
     * @return array{subtotal:int,discount:int,pix_discount:int,shipping:int,total:int,free_shipping:bool}
     */
    public static function compute(array $lines, ?array $coupon, int $shippingCents, bool $pixPayment, float $pixPercent): array
    {
        $subtotal = 0;
        foreach ($lines as $line) {
            $subtotal += max(0, (int) $line['unit_price_cents']) * max(0, (int) $line['quantity']);
        }

        $discount = 0;
        $freeShipping = false;
        if ($coupon !== null) {
            $discount = match ($coupon['type']) {
                'percent' => Money::percentOf($subtotal, min(100, max(0, (int) $coupon['value']))),
                'fixed' => min($subtotal, max(0, (int) $coupon['value'])),
                default => 0,
            };
            $freeShipping = $coupon['type'] === 'free_shipping';
        }
        $discount = min($discount, $subtotal);

        $pixDiscount = 0;
        if ($pixPayment && $pixPercent > 0) {
            $pixDiscount = Money::percentOf($subtotal - $discount, min(50.0, $pixPercent));
        }

        $shipping = $freeShipping ? 0 : max(0, $shippingCents);
        $total = $subtotal - $discount - $pixDiscount + $shipping;

        return [
            'subtotal' => $subtotal,
            'discount' => $discount,
            'pix_discount' => $pixDiscount,
            'shipping' => $shipping,
            'total' => max(0, $total),
            'free_shipping' => $freeShipping,
        ];
    }

    /** Valor de cada parcela (sem juros) para exibição. */
    public static function installment(int $totalCents, int $installments): int
    {
        $installments = max(1, $installments);
        return (int) ceil($totalCents / $installments);
    }

    /** Maior número de parcelas em que a parcela mínima (R$ 5) ainda é respeitada. */
    public static function maxInstallments(int $totalCents, int $max, int $minInstallmentCents = 500): int
    {
        $n = max(1, $max);
        while ($n > 1 && intdiv($totalCents, $n) < $minInstallmentCents) {
            $n--;
        }
        return $n;
    }
}
