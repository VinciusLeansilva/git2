<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\Money;
use Loja\Core\Str;

/**
 * Gera o "Pix Copia e Cola" (BR Code estático, padrão EMV do Banco Central).
 */
final class PixBrCode
{
    public static function payload(string $key, string $merchantName, string $merchantCity, int $amountCents, string $txid, string $description = ''): string
    {
        $key = trim($key);
        if ($key === '') {
            throw new \InvalidArgumentException('Chave Pix não configurada.');
        }
        $name = mb_strtoupper(Str::ascii($merchantName));
        $city = mb_strtoupper(Str::ascii($merchantCity));
        $name = substr($name !== '' ? $name : 'LOJA', 0, 25);
        $city = substr($city !== '' ? $city : 'BRASIL', 0, 15);
        $txid = substr(preg_replace('/[^A-Za-z0-9]/', '', $txid) ?: '***', 0, 25);

        $gui = self::field('00', 'br.gov.bcb.pix') . self::field('01', $key);
        $description = substr(Str::ascii($description), 0, 40);
        if ($description !== '' && strlen($gui) + strlen($description) + 4 <= 99) {
            $gui .= self::field('02', $description);
        }

        $payload = self::field('00', '01')
            . self::field('26', $gui)
            . self::field('52', '0000')
            . self::field('53', '986');
        if ($amountCents > 0) {
            $payload .= self::field('54', Money::decimal($amountCents));
        }
        $payload .= self::field('58', 'BR')
            . self::field('59', $name)
            . self::field('60', $city)
            . self::field('62', self::field('05', $txid))
            . '6304';
        return $payload . self::crc16($payload);
    }

    private static function field(string $id, string $value): string
    {
        $len = strlen($value);
        if ($len > 99) {
            throw new \InvalidArgumentException('Campo Pix ' . $id . ' longo demais.');
        }
        return $id . str_pad((string) $len, 2, '0', STR_PAD_LEFT) . $value;
    }

    /** CRC16-CCITT (polinômio 0x1021, valor inicial 0xFFFF). */
    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }
        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }

    /** Normaliza a chave: telefone recebe +55, CPF/CNPJ só dígitos, e-mail minúsculo, aleatória mantida. */
    public static function normalizeKey(string $key): string
    {
        $key = trim($key);
        if (filter_var($key, FILTER_VALIDATE_EMAIL)) {
            return mb_strtolower($key);
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key)) {
            return strtolower($key);
        }
        $digits = Str::digits($key);
        if (str_starts_with($key, '+')) {
            return '+' . $digits;
        }
        if (strlen($digits) === 11 && \Loja\Core\Validator::cpf($digits)) {
            return $digits;
        }
        if (strlen($digits) === 14) {
            return $digits;
        }
        if (strlen($digits) === 10 || strlen($digits) === 11) {
            return '+55' . $digits;
        }
        return $key;
    }
}
