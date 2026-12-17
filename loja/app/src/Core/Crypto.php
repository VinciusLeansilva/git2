<?php

declare(strict_types=1);

namespace Loja\Core;

final class Crypto
{
    private const PREFIX = 'enc1:';

    private static function key(string $purpose): string
    {
        return hash_hmac('sha256', $purpose, App::key(), true);
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key('settings'), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Falha ao cifrar.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $value): ?string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            return $value;
        }
        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key('settings'), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }

    public static function sign(string $data, string $purpose = 'generic'): string
    {
        return hash_hmac('sha256', $data, self::key('sign:' . $purpose));
    }

    public static function verify(string $data, string $signature, string $purpose = 'generic'): bool
    {
        return hash_equals(self::sign($data, $purpose), $signature);
    }

    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($password, $algo);
    }
}
