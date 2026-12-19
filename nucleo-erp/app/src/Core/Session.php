<?php

declare(strict_types=1);

namespace Erp\Core;

/**
 * Sessão PHP endurecida + mensagens flash e dados de formulário anteriores.
 */
final class Session
{
    private static bool $started = false;
    /** @var array<string,mixed> */
    private static array $flashNow = [];

    public static function start(bool $secure): void
    {
        if (self::$started || PHP_SAPI === 'cli') {
            self::$started = true;
            if (!isset($_SESSION)) {
                $_SESSION = [];
            }
            self::rotateFlash();
            return;
        }
        $path = App::storagePath('sessions');
        if (is_dir($path) && is_writable($path)) {
            session_save_path($path);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', '604800');
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '200');
        session_name('erp_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        self::$started = true;
        self::rotateFlash();
    }

    private static function rotateFlash(): void
    {
        self::$flashNow = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public static function regenerate(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        unset($_SESSION['_csrf']);
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function id(): string
    {
        return PHP_SAPI === 'cli' ? 'cli' : (string) session_id();
    }

    public static function flash(string $key, mixed $value): void
    {
        $_SESSION['_flash'][$key] = $value;
    }

    public static function getFlash(string $key, mixed $default = null): mixed
    {
        return self::$flashNow[$key] ?? $default;
    }

    /** @param array<string,mixed> $input */
    public static function flashInput(array $input): void
    {
        unset($input['_csrf'], $input['password'], $input['password_confirm'], $input['current_password']);
        self::flash('_old', $input);
    }

    /** Houve envio de formulário recusado (há valores antigos para repor)? */
    public static function hasOld(): bool
    {
        return !empty(self::$flashNow['_old']);
    }

    public static function old(string $key, mixed $default = ''): mixed
    {
        $old = self::$flashNow['_old'] ?? [];
        return $old[$key] ?? $default;
    }

    /** @param array<string,string> $errors */
    public static function flashErrors(array $errors): void
    {
        self::flash('_errors', $errors);
    }

    /** @return array<string,string> */
    public static function errors(): array
    {
        return self::$flashNow['_errors'] ?? [];
    }

    public static function close(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
