<?php

declare(strict_types=1);

namespace Loja\Core;

/** Valores monetários sempre em centavos inteiros. */
final class Money
{
    public static function format(int $cents, bool $symbol = true): string
    {
        $negative = $cents < 0;
        $abs = abs($cents);
        $str = number_format(intdiv($abs, 100), 0, ',', '.') . ',' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
        return ($negative ? '-' : '') . ($symbol ? 'R$ ' : '') . $str;
    }

    /** Converte "1.234,56", "1234.56", "1234" ou "R$ 12,90" em centavos. Retorna null se inválido. */
    public static function parse(string|int|float|null $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return $value * 100;
        }
        if (is_float($value)) {
            return (int) round($value * 100);
        }
        $v = trim(str_replace(['R$', ' ', "\u{00A0}"], '', $value));
        if ($v === '') {
            return null;
        }
        if (preg_match('/^-?\d{1,3}(\.\d{3})*(,\d{1,2})?$/', $v) || preg_match('/^-?\d+(,\d{1,2})?$/', $v)) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        } elseif (!preg_match('/^-?\d+(\.\d{1,2})?$/', $v)) {
            return null;
        }
        [$int, $dec] = array_pad(explode('.', ltrim($v, '-')), 2, '0');
        $cents = (int) $int * 100 + (int) str_pad(substr($dec, 0, 2), 2, '0');
        return str_starts_with($v, '-') ? -$cents : $cents;
    }

    /** Valor decimal com ponto, para APIs e feeds (ex.: "19.90"). */
    public static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /** Percentual de um valor em centavos, arredondado para baixo. */
    public static function percentOf(int $cents, float $percent): int
    {
        return (int) floor($cents * $percent / 100 + 1e-9);
    }
}
