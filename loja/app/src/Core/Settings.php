<?php

declare(strict_types=1);

namespace Loja\Core;

/**
 * Configurações editáveis no painel (tabela settings). Segredos ficam cifrados.
 */
final class Settings
{
    public const ENCRYPTED = ['mp_access_token', 'mp_webhook_secret', 'smtp_pass'];

    public const DEFAULTS = [
        'store_name' => 'Loja Aula Viva',
        'store_tagline' => 'Materiais pedagógicos que transformam a sala de aula',
        'store_mode' => 'prelaunch',
        'store_email' => '',
        'store_phone' => '',
        'whatsapp_number' => '',
        'whatsapp_message' => 'Olá! Vim pela loja e tenho uma dúvida.',
        'company_name' => '',
        'cnpj' => '',
        'address' => '',
        'business_hours' => 'Segunda a sexta, das 9h às 18h',
        'logo' => '',
        'color_primary' => '#12243f',
        'color_accent' => '#059669',
        'announcement_text' => '',
        'free_shipping_above_cents' => '29900',
        'pix_discount_percent' => '5',
        'pix_key' => '',
        'pix_merchant_name' => '',
        'pix_merchant_city' => '',
        'mp_enabled' => '0',
        'mp_public_key' => '',
        'mp_access_token' => '',
        'mp_webhook_secret' => '',
        'mp_card_enabled' => '1',
        'mp_boleto_enabled' => '1',
        'installments_max' => '12',
        'installments_interest_free' => '1',
        'whatsapp_checkout_enabled' => '0',
        'pickup_enabled' => '0',
        'pickup_address' => '',
        'pickup_days' => '1',
        'order_expiration_hours' => '24',
        'mp_order_expiration_days' => '4',
        'require_cpf' => '1',
        'seo_title' => '',
        'seo_description' => '',
        'ga4_id' => '',
        'meta_pixel_id' => '',
        'google_site_verification' => '',
        'meta_domain_verification' => '',
        'mail_transport' => 'mail',
        'smtp_host' => '',
        'smtp_port' => '465',
        'smtp_user' => '',
        'smtp_pass' => '',
        'smtp_encryption' => 'ssl',
        'mail_from' => '',
        'mail_from_name' => '',
        'mail_batch_size' => '40',
        'admin_notify_email' => '',
        'abandoned_cart_enabled' => '1',
        'abandoned_cart_coupon' => '',
        'review_request_enabled' => '1',
        'review_request_days' => '7',
        'newsletter_coupon_code' => '',
        'prelaunch_headline' => 'Estamos preparando algo especial',
        'prelaunch_text' => 'Nossa loja abre em breve. Deixe seu e-mail e seja avisado(a) no lançamento.',
        'social_instagram' => '',
        'social_facebook' => '',
        'social_tiktok' => '',
        'social_youtube' => '',
        'return_days' => '7',
        'digital_download_limit' => '5',
        'digital_download_days' => '30',
        'products_per_page' => '24',
        'launched_at' => '',
    ];

    /** @var array<string,string>|null */
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $rows = [];
            try {
                foreach (DB::all('SELECT `key`, `value` FROM settings') as $r) {
                    $rows[(string) $r['key']] = (string) ($r['value'] ?? '');
                }
            } catch (\PDOException $e) {
                // Banco ainda sem migração: usa padrões.
                $rows = [];
            }
            self::$cache = array_merge(self::DEFAULTS, $rows);
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): string
    {
        $all = self::all();
        $value = $all[$key] ?? $default ?? '';
        if (in_array($key, self::ENCRYPTED, true) && $value !== '') {
            return Crypto::decrypt($value) ?? '';
        }
        return (string) $value;
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function bool(string $key): bool
    {
        return self::get($key) === '1';
    }

    public static function set(string $key, string $value): void
    {
        if (in_array($key, self::ENCRYPTED, true) && $value !== '') {
            $value = Crypto::encrypt($value);
        }
        DB::exec('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', [$key, $value]);
        self::$cache = null;
    }

    /** @param array<string,string> $values */
    public static function setMany(array $values): void
    {
        DB::tx(static function () use ($values): void {
            foreach ($values as $k => $v) {
                self::set((string) $k, (string) $v);
            }
        });
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function storeName(): string
    {
        return self::get('store_name') ?: 'Loja';
    }

    public static function isLive(): bool
    {
        return self::get('store_mode') === 'live';
    }

    public static function mpConfigured(): bool
    {
        return self::bool('mp_enabled') && self::get('mp_access_token') !== '';
    }

    public static function pixManualConfigured(): bool
    {
        return self::get('pix_key') !== '' && self::get('pix_merchant_name') !== '' && self::get('pix_merchant_city') !== '';
    }

    /** "#12243f" → "18 36 63" para variáveis CSS. */
    public static function rgb(string $hex, string $fallback): string
    {
        $hex = ltrim(trim($hex), '#');
        if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) {
            $hex = ltrim($fallback, '#');
        }
        return hexdec(substr($hex, 0, 2)) . ' ' . hexdec(substr($hex, 2, 2)) . ' ' . hexdec(substr($hex, 4, 2));
    }

    public static function rgbShade(string $hex, float $factor, string $fallback): string
    {
        $rgb = array_map('intval', explode(' ', self::rgb($hex, $fallback)));
        $out = array_map(static fn (int $c): int => (int) max(0, min(255, round($factor < 1 ? $c * $factor : $c + (255 - $c) * ($factor - 1)))), $rgb);
        return implode(' ', $out);
    }
}
