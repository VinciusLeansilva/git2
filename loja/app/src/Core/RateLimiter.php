<?php

declare(strict_types=1);

namespace Loja\Core;

final class RateLimiter
{
    /** Registra uma tentativa; retorna false quando o limite da janela foi excedido. */
    public static function hit(string $bucket, int $max, int $windowSeconds): bool
    {
        $key = substr($bucket, 0, 190);
        DB::exec(
            'INSERT INTO rate_limits (bucket, hits, reset_at) VALUES (?, 1, NOW() + INTERVAL ? SECOND)
             ON DUPLICATE KEY UPDATE
               hits = IF(reset_at <= NOW(), 1, hits + 1),
               reset_at = IF(reset_at <= NOW(), NOW() + INTERVAL ? SECOND, reset_at)',
            [$key, $windowSeconds, $windowSeconds]
        );
        $hits = (int) DB::val('SELECT hits FROM rate_limits WHERE bucket = ?', [$key]);
        return $hits <= $max;
    }

    public static function clear(string $bucket): void
    {
        DB::exec('DELETE FROM rate_limits WHERE bucket = ?', [substr($bucket, 0, 190)]);
    }

    public static function cleanup(): int
    {
        return DB::exec('DELETE FROM rate_limits WHERE reset_at < NOW() - INTERVAL 1 DAY');
    }
}
