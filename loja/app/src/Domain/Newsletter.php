<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\DB;
use Loja\Core\Str;

final class Newsletter
{
    /** @return array{new:bool,coupon:?string} */
    public static function subscribe(string $email, ?string $name, string $source, string $ip): array
    {
        $email = mb_strtolower(trim($email));
        $existing = DB::one('SELECT * FROM newsletter_subscribers WHERE email = ?', [$email]);
        $coupon = \Loja\Core\Settings::get('newsletter_coupon_code') ?: null;
        if ($coupon !== null) {
            $c = Coupons::find($coupon);
            $coupon = ($c && (int) $c['active']) ? (string) $c['code'] : null;
        }
        if ($existing) {
            if ($existing['unsubscribed_at'] !== null) {
                DB::exec('UPDATE newsletter_subscribers SET unsubscribed_at = NULL, consent_at = NOW(), consent_ip = ?, source = ? WHERE id = ?', [$ip, $source, $existing['id']]);
                return ['new' => true, 'coupon' => $coupon];
            }
            return ['new' => false, 'coupon' => $coupon];
        }
        DB::insert('newsletter_subscribers', [
            'email' => $email,
            'name' => $name !== null && $name !== '' ? mb_substr($name, 0, 120) : null,
            'source' => mb_substr($source, 0, 40),
            'consent_ip' => $ip,
            'consent_at' => DB::now(),
            'unsubscribe_token' => Str::token(20),
            'coupon_code' => $coupon,
        ]);
        return ['new' => true, 'coupon' => $coupon];
    }

    public static function unsubscribe(string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return false;
        }
        return DB::exec('UPDATE newsletter_subscribers SET unsubscribed_at = NOW() WHERE unsubscribe_token = ? AND unsubscribed_at IS NULL', [$token]) > 0
            || (bool) DB::val('SELECT 1 FROM newsletter_subscribers WHERE unsubscribe_token = ?', [$token]);
    }
}
