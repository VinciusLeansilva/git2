<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\App;
use Loja\Core\DB;
use Loja\Core\Session;
use Throwable;

/**
 * Métricas próprias e anônimas (sem dados pessoais) para o funil de vendas do painel.
 */
final class Analytics
{
    public const TYPES = ['page_view', 'product_view', 'add_to_cart', 'checkout_start', 'order_created', 'order_paid'];

    private static function sessionHash(): string
    {
        $salt = hash_hmac('sha256', date('Y-m-d'), App::key());
        return substr(hash('sha256', Session::id() . $salt), 0, 16);
    }

    public static function track(string $type, ?int $productId = null, ?int $valueCents = null, ?string $source = null): void
    {
        if (!in_array($type, self::TYPES, true) || Auth::check() || self::isBot()) {
            return;
        }
        self::insert($type, self::sessionHash(), $productId, $valueCents, $source ?? self::source());
    }

    public static function server(string $type, ?int $productId = null, ?int $valueCents = null): void
    {
        self::insert($type, 'srv' . substr(bin2hex(random_bytes(7)), 0, 13), $productId, $valueCents, null);
    }

    private static function insert(string $type, string $hash, ?int $productId, ?int $valueCents, ?string $source): void
    {
        try {
            DB::insert('analytics_events', [
                'day' => date('Y-m-d'),
                'type' => $type,
                'session_hash' => $hash,
                'product_id' => $productId,
                'value_cents' => $valueCents,
                'source' => $source !== null ? mb_substr($source, 0, 60) : null,
            ]);
        } catch (Throwable) {
        }
    }

    private static function isBot(): bool
    {
        $ua = strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        return $ua === '' || (bool) preg_match('/bot|crawl|spider|slurp|facebookexternalhit|preview|monitor|curl|wget|python|headless/', $ua);
    }

    private static function source(): ?string
    {
        $utm = $_COOKIE['loja_utm'] ?? '';
        if (is_string($utm) && $utm !== '') {
            parse_str($utm, $u);
            if (!empty($u['utm_source'])) {
                return (string) $u['utm_source'];
            }
        }
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $host = (string) parse_url($ref, PHP_URL_HOST);
        $own = (string) parse_url(App::url(), PHP_URL_HOST);
        if ($host === '' || $host === $own) {
            return null;
        }
        return preg_replace('/^www\./', '', $host);
    }

    /** @return array<string,int> sessões distintas por etapa do funil */
    public static function funnel(string $from, string $to): array
    {
        $rows = DB::all(
            'SELECT type, COUNT(DISTINCT session_hash) AS n FROM analytics_events WHERE day BETWEEN ? AND ? GROUP BY type',
            [$from, $to]
        );
        $out = array_fill_keys(self::TYPES, 0);
        foreach ($rows as $r) {
            $out[(string) $r['type']] = (int) $r['n'];
        }
        $out['orders'] = (int) DB::val("SELECT COUNT(*) FROM orders WHERE DATE(created_at) BETWEEN ? AND ?", [$from, $to]);
        $out['paid'] = (int) DB::val("SELECT COUNT(*) FROM orders WHERE paid_at IS NOT NULL AND DATE(paid_at) BETWEEN ? AND ? AND status <> 'refunded'", [$from, $to]);
        return $out;
    }

    /** @return list<array{source:string,visits:int}> */
    public static function sources(string $from, string $to): array
    {
        return array_map(static fn (array $r): array => ['source' => (string) ($r['source'] ?? 'Direto'), 'visits' => (int) $r['n']], DB::all(
            "SELECT COALESCE(source, 'Direto / orgânico') AS source, COUNT(DISTINCT session_hash) AS n FROM analytics_events
             WHERE day BETWEEN ? AND ? AND type IN ('page_view','product_view') GROUP BY COALESCE(source, 'Direto / orgânico') ORDER BY n DESC LIMIT 8",
            [$from, $to]
        ));
    }

    public static function cleanup(int $keepDays = 400): int
    {
        return DB::exec('DELETE FROM analytics_events WHERE day < ?', [date('Y-m-d', time() - 86400 * $keepDays)]);
    }
}
