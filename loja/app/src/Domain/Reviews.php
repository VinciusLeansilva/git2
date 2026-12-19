<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Loja\Core\Settings;
use Loja\Core\ValidationException;

/** Avaliações apenas de compradores verificados, com moderação. */
final class Reviews
{
    /** @return list<array<string,mixed>> */
    public static function forProduct(int $productId, int $limit = 20): array
    {
        return DB::all(
            "SELECT id, customer_name, rating, title, body, verified, reply, created_at FROM reviews
             WHERE product_id = ? AND status = 'approved' ORDER BY created_at DESC LIMIT ?",
            [$productId, $limit]
        );
    }

    /** @return array<int,int> contagem por nota (5..1) */
    public static function distribution(int $productId): array
    {
        $out = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        foreach (DB::all("SELECT rating, COUNT(*) AS n FROM reviews WHERE product_id = ? AND status = 'approved' GROUP BY rating", [$productId]) as $r) {
            $out[(int) $r['rating']] = (int) $r['n'];
        }
        return $out;
    }

    /** Itens do pedido que o cliente ainda pode avaliar. */
    public static function pendingForOrder(array $order): array
    {
        if ($order['payment_status'] !== 'approved' || in_array($order['status'], ['canceled', 'refunded'], true)) {
            return [];
        }
        return DB::all(
            'SELECT DISTINCT oi.product_id, oi.name, p.slug,
                    (SELECT pi.file FROM product_images pi WHERE pi.product_id = oi.product_id ORDER BY pi.position, pi.id LIMIT 1) AS image
             FROM order_items oi JOIN products p ON p.id = oi.product_id
             WHERE oi.order_id = ? AND NOT EXISTS (SELECT 1 FROM reviews r WHERE r.order_id = oi.order_id AND r.product_id = oi.product_id)',
            [$order['id']]
        );
    }

    public static function submit(array $order, int $productId, int $rating, string $title, string $body, string $displayName): void
    {
        if ($rating < 1 || $rating > 5) {
            throw ValidationException::one('rating', 'Escolha de 1 a 5 estrelas.');
        }
        $allowed = array_map(static fn (array $r): int => (int) $r['product_id'], self::pendingForOrder($order));
        if (!in_array($productId, $allowed, true)) {
            throw ValidationException::one('product', 'Este produto já foi avaliado ou não pertence ao pedido.');
        }
        $auto = false;
        $status = $auto ? 'approved' : 'pending';
        DB::insert('reviews', [
            'product_id' => $productId,
            'order_id' => (int) $order['id'],
            'customer_name' => mb_substr($displayName !== '' ? $displayName : self::shortName((string) $order['name']), 0, 120),
            'email' => (string) $order['email'],
            'rating' => $rating,
            'title' => $title !== '' ? mb_substr($title, 0, 120) : null,
            'body' => $body !== '' ? mb_substr($body, 0, 3000) : null,
            'status' => $status,
            'verified' => 1,
        ]);
        if ($status === 'approved') {
            self::refresh($productId);
        }
    }

    public static function setStatus(int $reviewId, string $status, ?string $reply = null): void
    {
        if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
            return;
        }
        $r = DB::one('SELECT product_id FROM reviews WHERE id = ?', [$reviewId]);
        if (!$r) {
            return;
        }
        DB::exec('UPDATE reviews SET status = ?, reply = ? WHERE id = ?', [$status, $reply !== null && trim($reply) !== '' ? mb_substr(trim($reply), 0, 2000) : null, $reviewId]);
        self::refresh((int) $r['product_id']);
    }

    public static function refresh(int $productId): void
    {
        $agg = DB::one("SELECT COUNT(*) AS n, COALESCE(AVG(rating), 0) AS avg FROM reviews WHERE product_id = ? AND status = 'approved'", [$productId]);
        DB::exec('UPDATE products SET rating_count = ?, rating_avg = ? WHERE id = ?', [(int) $agg['n'], round((float) $agg['avg'], 2), $productId]);
    }

    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? 'Cliente';
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) . '.' : '';
        return trim($first . ' ' . $last);
    }

    /** @return list<array<string,mixed>> depoimentos reais (4-5 estrelas, com texto) para a home */
    public static function highlights(int $limit = 6): array
    {
        return DB::all(
            "SELECT r.customer_name, r.rating, r.title, r.body, p.name AS product_name, p.slug FROM reviews r JOIN products p ON p.id = r.product_id
             WHERE r.status = 'approved' AND r.rating >= 4 AND r.body IS NOT NULL AND p.is_demo = 0 ORDER BY r.created_at DESC LIMIT ?",
            [$limit]
        );
    }
}
