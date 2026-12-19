<?php

declare(strict_types=1);

namespace Erp\Domain\Fiscal;

use Erp\Core\Str;

/**
 * Textos para o XML da NF-e: o leiaute só aceita caracteres até U+00FF (Latin-1), sem espaços nas pontas
 * nem quebras de linha. Travessão, aspas tipográficas e reticências viram equivalentes simples.
 */
final class Texto
{
    private const TROCAS = [
        "\u{2014}" => '-', "\u{2013}" => '-', "\u{2012}" => '-', "\u{2212}" => '-', "\u{2010}" => '-', "\u{2011}" => '-',
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'",
        "\u{2026}" => '...', "\u{2022}" => '-', "\u{00A0}" => ' ', "\u{2009}" => ' ', "\u{202F}" => ' ', "\u{2122}" => 'TM',
        "\u{2300}" => "\u{00D8}", "\u{2264}" => '<=', "\u{2265}" => '>=', "\u{2248}" => '~', "\u{00B7}" => '-',
    ];

    public static function limpar(?string $s, int $max = 0): string
    {
        $s = (string) $s;
        if (class_exists(\Normalizer::class)) {
            $s = \Normalizer::normalize($s, \Normalizer::FORM_C) ?: $s;
        }
        $s = strtr($s, self::TROCAS);
        // Fora do Latin-1: translitera para ASCII (ex.: "ł" → "l"); o que não tiver equivalente é removido.
        $s = (string) preg_replace_callback('/[^\x{0000}-\x{00FF}]/u', static fn (array $m): string => Str::ascii($m[0]), $s);
        $s = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]+/u', ' ', $s);
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        return $max > 0 ? rtrim(mb_substr($s, 0, $max)) : $s;
    }

    /** Só dígitos (CNPJ, CEP, telefone, IE). */
    public static function digitos(?string $s, int $max = 0): string
    {
        $d = (string) preg_replace('/\D/', '', (string) $s);
        return $max > 0 ? substr($d, 0, $max) : $d;
    }
}
