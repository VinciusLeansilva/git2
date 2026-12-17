<?php

declare(strict_types=1);

namespace Loja\Core;

use RuntimeException;
use Throwable;

/**
 * Configuração global da aplicação: caminhos, config.php e tratamento de erros.
 */
final class App
{
    /** @var array<string,mixed> */
    private static array $config = [];
    private static bool $booted = false;

    public static function boot(?array $config = null): void
    {
        if (self::$booted && $config === null) {
            return;
        }
        date_default_timezone_set('America/Sao_Paulo');
        mb_internal_encoding('UTF-8');
        error_reporting(E_ALL);

        self::$config = $config ?? self::loadConfig();
        self::$booted = true;

        ini_set('display_errors', self::debug() ? '1' : '0');
        ini_set('log_errors', '1');
        ini_set('error_log', self::storagePath('logs/php-error.log'));

        set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
            if (!(error_reporting() & $no)) {
                return false;
            }
            throw new \ErrorException($msg, 0, $no, $file, $line);
        });
    }

    /** @return array<string,mixed> */
    private static function loadConfig(): array
    {
        $candidates = array_filter([
            getenv('LOJA_CONFIG') ?: null,
            ROOT_DIR . '/config/config.php',
        ]);
        foreach ($candidates as $file) {
            if (is_file($file)) {
                $cfg = require $file;
                if (!is_array($cfg)) {
                    throw new RuntimeException('config.php deve retornar um array.');
                }
                return $cfg;
            }
        }
        throw new RuntimeException('Arquivo de configuração não encontrado (config/config.php).');
    }

    public static function config(string $key, mixed $default = null): mixed
    {
        $value = self::$config;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public static function debug(): bool
    {
        return (bool) self::config('app.debug', false);
    }

    public static function env(): string
    {
        return (string) self::config('app.env', 'production');
    }

    public static function isTesting(): bool
    {
        return self::env() === 'testing';
    }

    /** URL base absoluta, sem barra final (ex.: https://loja.exemplo.com.br). */
    public static function url(string $path = ''): string
    {
        $base = rtrim((string) self::config('app.url', ''), '/');
        if ($path === '') {
            return $base;
        }
        return $base . '/' . ltrim($path, '/');
    }

    public static function key(): string
    {
        $key = (string) self::config('app.key', '');
        if (strlen($key) < 32) {
            throw new RuntimeException('app.key ausente ou curta demais no config.php.');
        }
        return $key;
    }

    public static function rootPath(string $path = ''): string
    {
        return ROOT_DIR . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    public static function appPath(string $path = ''): string
    {
        return APP_DIR . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    public static function storagePath(string $path = ''): string
    {
        $base = (string) self::config('paths.storage', ROOT_DIR . '/storage');
        return rtrim($base, '/') . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    public static function publicPath(string $path = ''): string
    {
        $base = self::config('paths.public');
        if (!$base) {
            $base = is_dir(ROOT_DIR . '/public_html') ? ROOT_DIR . '/public_html' : ROOT_DIR . '/public';
        }
        return rtrim((string) $base, '/') . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    public static function viewPath(string $path = ''): string
    {
        return APP_DIR . '/views' . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    public static function logException(Throwable $e, array $context = []): void
    {
        Logger::error($e->getMessage(), $context + [
            'exception' => get_class($e),
            'file' => $e->getFile() . ':' . $e->getLine(),
            'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 12),
        ]);
    }
}
