<?php

declare(strict_types=1);

namespace Loja\Jobs;

use Loja\Core\App;
use Loja\Core\Crypto;
use Loja\Core\DB;
use Loja\Core\Logger;
use Loja\Core\Mailer;
use Loja\Core\RateLimiter;
use Loja\Core\Settings;
use Loja\Domain\Analytics;
use Loja\Domain\Cart;
use Loja\Domain\Coupons;
use Loja\Domain\Orders;
use Loja\Domain\Payments;
use Throwable;

/**
 * Tarefas periódicas. Rodam pelo cron da hospedagem (bin/cron.php) e, como reserva,
 * de forma "preguiçosa" ao final de requisições web.
 */
final class Scheduler
{
    /** @return array<string,array{0:int,1:callable():mixed}> */
    private static function jobs(): array
    {
        return [
            'mail' => [60, static fn () => Mailer::processQueue(max(5, Settings::int('mail_batch_size', 40)))],
            'expire_orders' => [300, static fn () => Orders::expireStale()],
            'mp_sync' => [600, static fn () => self::syncMercadoPago()],
            'abandoned_carts' => [900, static fn () => self::abandonedCarts()],
            'review_requests' => [3600, static fn () => self::reviewRequests()],
            'cleanup' => [86400, static fn () => self::cleanup()],
        ];
    }

    /** @return array<string,string> */
    public static function runDue(bool $force = false): array
    {
        if ((int) DB::val("SELECT GET_LOCK('loja_cron', 0)") !== 1) {
            return ['_lock' => 'outra execução em andamento'];
        }
        $results = [];
        try {
            DB::exec("INSERT INTO job_runs (name, last_run_at, last_status) VALUES ('_tick', NOW(), 'ok') ON DUPLICATE KEY UPDATE last_run_at = NOW()");
            $last = [];
            foreach (DB::all('SELECT name, last_run_at FROM job_runs') as $r) {
                $last[(string) $r['name']] = $r['last_run_at'] ? strtotime((string) $r['last_run_at']) : 0;
            }
            foreach (self::jobs() as $name => [$interval, $fn]) {
                if (!$force && isset($last[$name]) && $last[$name] + $interval - 30 > time()) {
                    continue;
                }
                try {
                    $out = $fn();
                    $status = 'ok' . (is_int($out) ? ' (' . $out . ')' : '');
                } catch (Throwable $e) {
                    $status = 'erro: ' . mb_substr($e->getMessage(), 0, 200);
                    App::logException($e, ['job' => $name]);
                }
                DB::exec(
                    'INSERT INTO job_runs (name, last_run_at, last_status) VALUES (?, NOW(), ?) ON DUPLICATE KEY UPDATE last_run_at = NOW(), last_status = VALUES(last_status)',
                    [$name, $status]
                );
                $results[$name] = $status;
            }
        } finally {
            DB::val("SELECT RELEASE_LOCK('loja_cron')");
        }
        return $results;
    }

    /** Reserva: roda as tarefas se o cron da hospedagem estiver parado há mais de 10 minutos. */
    public static function maybeRunLazy(): void
    {
        $tick = DB::val("SELECT last_run_at FROM job_runs WHERE name = '_tick'");
        if ($tick && strtotime((string) $tick) > time() - 600) {
            return;
        }
        self::runDue();
    }

    private static function syncMercadoPago(): int
    {
        if (!Settings::mpConfigured()) {
            return 0;
        }
        $ids = DB::col(
            "SELECT id FROM orders WHERE status = 'pending' AND payment_method IN ('pix_mp','card_mp','boleto_mp')
             AND created_at > NOW() - INTERVAL 8 DAY AND created_at < NOW() - INTERVAL 3 MINUTE
             AND (mp_payment_id IS NOT NULL OR mp_preference_id IS NOT NULL)
             ORDER BY id DESC LIMIT 30"
        );
        $n = 0;
        foreach ($ids as $id) {
            try {
                Payments::syncOrder((int) $id);
                $n++;
            } catch (Throwable $e) {
                Logger::warning('mp_sync falhou', ['order' => $id, 'error' => $e->getMessage()]);
            }
        }
        return $n;
    }

    public static function abandonedCarts(): int
    {
        if (!Settings::bool('abandoned_cart_enabled')) {
            return 0;
        }
        $carts = DB::all(
            "SELECT c.* FROM carts c
             WHERE c.status = 'active' AND c.email IS NOT NULL AND c.recovery_count < 2
               AND EXISTS (SELECT 1 FROM cart_items ci WHERE ci.cart_id = c.id)
               AND c.last_activity_at > NOW() - INTERVAL 7 DAY
               AND ((c.recovery_count = 0 AND c.last_activity_at < NOW() - INTERVAL 1 HOUR)
                 OR (c.recovery_count = 1 AND c.recovery_sent_at < NOW() - INTERVAL 23 HOUR))
               AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.email = c.email AND o.created_at >= c.created_at)
             ORDER BY c.id LIMIT 50"
        );
        $n = 0;
        foreach ($carts as $c) {
            Cart::reset((string) $c['token']);
            $lines = array_values(array_filter(Cart::lines($c), static fn (array $l): bool => $l['available']));
            Cart::reset();
            if (!$lines) {
                DB::exec('UPDATE carts SET recovery_count = 2 WHERE id = ?', [$c['id']]);
                continue;
            }
            $step = (int) $c['recovery_count'] + 1;
            $coupon = null;
            if ($step === 2 && ($code = Settings::get('abandoned_cart_coupon')) !== '') {
                $cp = Coupons::find($code);
                $coupon = ($cp && (int) $cp['active']) ? $cp : null;
            }
            $sig = Crypto::sign((string) $c['token'], 'cart-optout');
            Mailer::template('abandoned_cart', [
                'cart' => $c,
                'lines' => $lines,
                'step' => $step,
                'coupon' => $coupon,
                'recoverUrl' => App::url('/carrinho/recuperar/' . $c['token']),
                'optoutUrl' => App::url('/carrinho/parar-lembretes/' . $c['token'] . '?s=' . $sig),
            ], (string) $c['email'], $c['name'] ? (string) $c['name'] : null,
                $step === 1 ? 'Você esqueceu algo no carrinho 🛒' : ($coupon ? 'Seu carrinho ainda está aqui — e com um presente' : 'Seus itens ainda estão reservados para você'));
            DB::exec('UPDATE carts SET recovery_count = ?, recovery_sent_at = NOW() WHERE id = ?', [$step, $c['id']]);
            $n++;
        }
        return $n;
    }

    public static function reviewRequests(): int
    {
        if (!Settings::bool('review_request_enabled')) {
            return 0;
        }
        $days = max(1, Settings::int('review_request_days', 7));
        $orders = DB::all(
            "SELECT * FROM orders
             WHERE review_request_sent_at IS NULL AND payment_status = 'approved' AND status IN ('delivered','shipped')
               AND COALESCE(delivered_at, shipped_at + INTERVAL 7 DAY) < NOW() - INTERVAL ? DAY
               AND paid_at > NOW() - INTERVAL 90 DAY
             ORDER BY id LIMIT 50",
            [$days]
        );
        $n = 0;
        foreach ($orders as $o) {
            DB::exec('UPDATE orders SET review_request_sent_at = NOW() WHERE id = ?', [$o['id']]);
            $items = \Loja\Domain\Reviews::pendingForOrder($o);
            if (!$items) {
                continue;
            }
            Mailer::template('review_request', [
                'order' => $o,
                'items' => $items,
                'reviewUrl' => App::url('/avaliar/' . $o['token']),
            ], (string) $o['email'], (string) $o['name'], 'Como foi sua experiência com o pedido #' . $o['number'] . '?');
            $n++;
        }
        return $n;
    }

    private static function cleanup(): int
    {
        $n = RateLimiter::cleanup();
        $n += DB::exec("DELETE FROM carts WHERE status = 'active' AND email IS NULL AND last_activity_at < NOW() - INTERVAL 60 DAY");
        $n += DB::exec("DELETE FROM email_queue WHERE status = 'sent' AND sent_at < NOW() - INTERVAL 90 DAY");
        $n += DB::exec('DELETE FROM webhook_events WHERE created_at < NOW() - INTERVAL 120 DAY');
        $n += Analytics::cleanup();
        $dir = App::storagePath('logs/mail');
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.html') ?: [] as $f) {
                if (filemtime($f) < time() - 86400 * 14) {
                    @unlink($f);
                }
            }
        }
        foreach (glob(App::storagePath('logs') . '/app-*.log') ?: [] as $f) {
            if (filemtime($f) < time() - 86400 * 60) {
                @unlink($f);
            }
        }
        return $n;
    }
}
