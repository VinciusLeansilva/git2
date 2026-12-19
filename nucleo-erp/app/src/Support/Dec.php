<?php

declare(strict_types=1);

namespace Erp\Support;

use Erp\Core\ValidationException;

/**
 * Aritmética decimal exata com inteiros escalados (sem ponto flutuante).
 *
 * Escalas usadas no ERP: dinheiro = 2 (centavos), quantidade = 3 (milésimos),
 * custo unitário e percentual = 4. O banco guarda DECIMAL; a conversão é feita por texto.
 */
final class Dec
{
    public const MONEY = 2;
    public const QTY = 3;
    public const COST = 4;
    public const PCT = 4;

    /** Texto decimal com ponto ("-1234.5", "1234.567") → inteiro escalado. Excesso de casas: arredonda meio para cima (longe do zero). */
    public static function toScaled(string|int|float|null $value, int $scale): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            return self::mul($value, 10 ** $scale);
        }
        if (is_float($value)) {
            $value = number_format($value, $scale + 3, '.', '');
        }
        $v = trim($value);
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $v, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new \InvalidArgumentException('Número inválido: ' . $v);
        }
        $neg = $m[1] === '-';
        $int = ltrim($m[2], '0');
        $frac = $m[3] ?? '';
        if (strlen($int) > 15) {
            throw new \OverflowException('Valor fora do limite suportado.');
        }
        $keep = substr(str_pad($frac, $scale, '0'), 0, $scale);
        $rest = (string) substr($frac, $scale);
        $n = self::mul((int) ($int === '' ? '0' : $int), 10 ** $scale) + (int) ($keep === '' ? '0' : $keep);
        if ($rest !== '' && $rest[0] >= '5') {
            $n++;
        }
        return $neg ? -$n : $n;
    }

    public static function fromScaled(int $n, int $scale): string
    {
        $neg = $n < 0;
        $a = abs($n);
        $p = 10 ** $scale;
        $s = (string) intdiv($a, $p);
        if ($scale > 0) {
            $s .= '.' . str_pad((string) ($a % $p), $scale, '0', STR_PAD_LEFT);
        }
        return ($neg ? '-' : '') . $s;
    }

    public static function cents(string|int|float|null $v): int
    {
        return self::toScaled($v, self::MONEY);
    }

    public static function money(int $cents): string
    {
        return self::fromScaled($cents, self::MONEY);
    }

    public static function milli(string|int|float|null $v): int
    {
        return self::toScaled($v, self::QTY);
    }

    public static function qty(int $milli): string
    {
        return self::fromScaled($milli, self::QTY);
    }

    public static function e4(string|int|float|null $v): int
    {
        return self::toScaled($v, self::COST);
    }

    public static function fromE4(int $v): string
    {
        return self::fromScaled($v, self::COST);
    }

    /** Multiplicação com verificação de estouro. */
    public static function mul(int $a, int $b): int
    {
        if ($a !== 0 && $b !== 0 && abs($b) > intdiv(PHP_INT_MAX, abs($a))) {
            throw new \OverflowException('Valor fora do limite suportado.');
        }
        return $a * $b;
    }

    /** round(a × b ÷ d), meio para longe do zero, sem ponto flutuante. */
    public static function mulDiv(int $a, int $b, int $d): int
    {
        if ($d === 0) {
            throw new \DivisionByZeroError('Divisão por zero.');
        }
        $p = self::mul($a, $b);
        $q = intdiv($p, $d);
        $r = $p % $d;
        if ($r !== 0 && abs($r) * 2 >= abs($d)) {
            $q += (($p < 0) xor ($d < 0)) ? -1 : 1;
        }
        return $q;
    }

    /** Total de linha: quantidade (milésimos) × preço/custo na escala informada → centavos. */
    public static function lineTotal(int $milliQty, int $unitPrice, int $unitScale = self::MONEY): int
    {
        return self::mulDiv($milliQty, $unitPrice, 10 ** (self::QTY + $unitScale - self::MONEY));
    }

    /** Percentual (escala 4, ex.: 12,5% = 125000) aplicado a centavos. */
    public static function percentOf(int $cents, int $pctE4): int
    {
        return self::mulDiv($cents, $pctE4, 1_000_000);
    }

    /**
     * Entrada do usuário (pt-BR ou com ponto) → inteiro escalado; null se vazio ou inválido.
     * "1.234,56" · "1234,5" · "12.90" · "1.234" (milhar) · "R$ 10".
     */
    public static function parse(string|int|float|null $input, int $scale): ?int
    {
        if ($input === null) {
            return null;
        }
        if (is_int($input) || is_float($input)) {
            return self::toScaled($input, $scale);
        }
        $v = trim(str_replace(['R$', ' ', "\u{00A0}", '%'], '', $input));
        if ($v === '') {
            return null;
        }
        if (str_contains($v, ',')) {
            if (!preg_match('/^-?(\d{1,3}(\.\d{3})+|\d+),\d*$/', $v) && !preg_match('/^-?(\d{1,3}(\.\d{3})+|\d+)$/', $v)) {
                return null;
            }
            $v = str_replace(['.', ','], ['', '.'], $v);
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $v)) {
            $v = str_replace('.', '', $v);
        } elseif (!preg_match('/^-?\d+(\.\d+)?$/', $v)) {
            return null;
        }
        try {
            return self::toScaled(rtrim($v, '.'), $scale);
        } catch (\InvalidArgumentException|\OverflowException) {
            return null;
        }
    }

    /** Como parse(), mas lança erro de validação no campo informado. */
    public static function require(string|int|float|null $input, int $scale, string $field, string $label, bool $allowZero = false, bool $allowNegative = false): int
    {
        $v = self::parse($input, $scale);
        if ($v === null) {
            throw ValidationException::one($field, 'Informe ' . $label . ' válido.');
        }
        if (!$allowNegative && $v < 0) {
            throw ValidationException::one($field, ucfirst($label) . ' não pode ser negativo.');
        }
        if (!$allowZero && $v === 0) {
            throw ValidationException::one($field, ucfirst($label) . ' deve ser maior que zero.');
        }
        return $v;
    }

    /**
     * Divide um total em partes proporcionais aos pesos, com soma exata (método do maior resto).
     * @param array<array-key,int> $weights pesos não negativos
     * @return array<array-key,int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum <= 0) {
            throw new \InvalidArgumentException('Pesos inválidos para rateio.');
        }
        $sign = $total < 0 ? -1 : 1;
        $abs = abs($total);
        $out = [];
        $rest = [];
        $acc = 0;
        foreach ($weights as $k => $w) {
            if ($w < 0) {
                throw new \InvalidArgumentException('Peso negativo no rateio.');
            }
            $p = self::mul($abs, $w);
            $out[$k] = intdiv($p, $sum);
            $rest[$k] = $p % $sum;
            $acc += $out[$k];
        }
        $left = $abs - $acc;
        arsort($rest);
        foreach (array_keys($rest) as $k) {
            if ($left <= 0) {
                break;
            }
            $out[$k]++;
            $left--;
        }
        return array_map(static fn (int $v): int => $v * $sign, $out);
    }

    /** Formatação pt-BR de inteiro escalado, com casas mínimas/máximas. */
    public static function format(int $n, int $scale, int $minDecimals = 2, ?int $maxDecimals = null): string
    {
        $maxDecimals ??= $scale;
        if ($maxDecimals < $scale) {
            $n = self::mulDiv($n, 1, 10 ** ($scale - $maxDecimals));
            $scale = $maxDecimals;
        }
        $neg = $n < 0;
        $a = abs($n);
        $p = 10 ** $scale;
        $int = number_format(intdiv($a, $p), 0, ',', '.');
        $frac = $scale > 0 ? str_pad((string) ($a % $p), $scale, '0', STR_PAD_LEFT) : '';
        $frac = substr($frac, 0, $maxDecimals);
        $frac = rtrim($frac, '0');
        if (strlen($frac) < $minDecimals) {
            $frac = str_pad($frac, $minDecimals, '0');
        }
        return ($neg && $a !== 0 ? '-' : '') . $int . ($frac !== '' ? ',' . $frac : '');
    }
}
