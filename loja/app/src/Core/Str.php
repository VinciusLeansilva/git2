<?php

declare(strict_types=1);

namespace Loja\Core;

final class Str
{
    public static function slug(string $text, int $max = 120): string
    {
        $text = mb_strtolower(trim($text));
        if (function_exists('transliterator_transliterate')) {
            $t = transliterator_transliterate('Any-Latin; Latin-ASCII', $text);
            if (is_string($t)) {
                $text = $t;
            }
        } else {
            $text = strtr($text, [
                'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'ë' => 'e',
                'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
                'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
            ]);
        }
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
        $text = trim($text, '-');
        if (strlen($text) > $max) {
            $text = rtrim(substr($text, 0, $max), '-');
        }
        return $text !== '' ? $text : 'item';
    }

    public static function token(int $bytes = 20): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    public static function limit(string $text, int $max, string $end = '…'): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $max - mb_strlen($end))) . $end;
    }

    public static function plain(?string $html, int $max = 0): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ' ', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return $max > 0 ? self::limit($text, $max) : $text;
    }

    /** Remove acentos para comparações e nomes curtos (Pix exige ASCII). */
    public static function ascii(string $text): string
    {
        if (function_exists('transliterator_transliterate')) {
            $t = transliterator_transliterate('Any-Latin; Latin-ASCII', $text);
            if (is_string($t)) {
                $text = $t;
            }
        }
        return preg_replace('/[^\x20-\x7E]/', '', $text) ?? '';
    }

    public static function maskEmail(string $email): string
    {
        [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $visible = mb_substr($user, 0, min(2, mb_strlen($user)));
        return $visible . str_repeat('*', max(1, mb_strlen($user) - 2)) . '@' . $domain;
    }

    public static function formatCpf(string $cpf): string
    {
        $d = self::digits($cpf);
        return strlen($d) === 11 ? substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9) : $cpf;
    }

    public static function formatCep(string $cep): string
    {
        $d = self::digits($cep);
        return strlen($d) === 8 ? substr($d, 0, 5) . '-' . substr($d, 5) : $cep;
    }

    public static function formatPhone(string $phone): string
    {
        $d = self::digits($phone);
        if (strlen($d) === 11) {
            return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 5) . '-' . substr($d, 7);
        }
        if (strlen($d) === 10) {
            return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 4) . '-' . substr($d, 6);
        }
        return $phone;
    }
}
