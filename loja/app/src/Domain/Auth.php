<?php

declare(strict_types=1);

namespace Loja\Domain;

use Loja\Core\Crypto;
use Loja\Core\DB;
use Loja\Core\RateLimiter;
use Loja\Core\Session;
use Loja\Core\Totp;

/**
 * Autenticação do painel: senha com hash, bloqueio após tentativas, 2FA opcional (TOTP).
 */
final class Auth
{
    public const ROLES = ['owner' => 3, 'manager' => 2, 'operator' => 1];
    public const ROLE_LABELS = ['owner' => 'Proprietário', 'manager' => 'Gerente', 'operator' => 'Operador'];
    private const MAX_FAILS = 5;
    private const LOCK_MINUTES = 15;

    /** @var array<string,mixed>|null|false */
    private static array|null|false $user = false;

    public static function check(): bool
    {
        return self::user() !== null;
    }

    /** @return array<string,mixed>|null */
    public static function user(): ?array
    {
        if (self::$user !== false) {
            return self::$user;
        }
        $id = (int) Session::get('admin_id', 0);
        if ($id <= 0) {
            return self::$user = null;
        }
        try {
            $row = DB::one('SELECT id, name, email, role, totp_secret, active, password_hash FROM admins WHERE id = ?', [$id]);
        } catch (\PDOException) {
            return self::$user = null;
        }
        $fingerprint = (string) Session::get('admin_pw', '');
        if (!$row || !(int) $row['active'] || !hash_equals(substr(hash('sha256', (string) $row['password_hash']), 0, 16), $fingerprint)) {
            Session::forget('admin_id');
            return self::$user = null;
        }
        unset($row['password_hash']);
        return self::$user = $row;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function can(string $role): bool
    {
        $u = self::user();
        if (!$u) {
            return false;
        }
        return (self::ROLES[(string) $u['role']] ?? 0) >= (self::ROLES[$role] ?? 99);
    }

    /**
     * Valida credenciais. Retorna o admin se a senha confere (e ainda pode exigir 2FA).
     * @return array{status:'ok'|'2fa'|'invalid'|'locked'|'throttled', admin?:array<string,mixed>}
     */
    public static function attempt(string $email, string $password, string $ip): array
    {
        if (!RateLimiter::hit('login:ip:' . $ip, 20, 900)) {
            return ['status' => 'throttled'];
        }
        $email = mb_strtolower(trim($email));
        $admin = DB::one('SELECT * FROM admins WHERE email = ?', [$email]);
        if (!$admin) {
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            return ['status' => 'invalid'];
        }
        if ($admin['locked_until'] !== null && strtotime((string) $admin['locked_until']) > time()) {
            return ['status' => 'locked'];
        }
        if (!(int) $admin['active'] || !password_verify($password, (string) $admin['password_hash'])) {
            $fails = (int) $admin['failed_logins'] + 1;
            DB::exec(
                'UPDATE admins SET failed_logins = ?, locked_until = ? WHERE id = ?',
                [$fails >= self::MAX_FAILS ? 0 : $fails, $fails >= self::MAX_FAILS ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null, $admin['id']]
            );
            Audit::log('login_failed', 'admin', (string) $admin['id'], ['ip' => $ip], (int) $admin['id']);
            return ['status' => 'invalid'];
        }
        if (password_needs_rehash((string) $admin['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            DB::exec('UPDATE admins SET password_hash = ? WHERE id = ?', [Crypto::hashPassword($password), $admin['id']]);
            $admin = DB::one('SELECT * FROM admins WHERE id = ?', [$admin['id']]) ?? $admin;
        }
        if (!empty($admin['totp_secret'])) {
            Session::regenerate();
            Session::set('admin_2fa_pending', ['id' => (int) $admin['id'], 'at' => time()]);
            return ['status' => '2fa', 'admin' => $admin];
        }
        return ['status' => 'ok', 'admin' => $admin];
    }

    public static function verifyTwoFactor(string $code, string $ip): ?array
    {
        $pending = Session::get('admin_2fa_pending');
        if (!is_array($pending) || time() - (int) $pending['at'] > 600) {
            Session::forget('admin_2fa_pending');
            return null;
        }
        if (!RateLimiter::hit('2fa:' . $pending['id'], 8, 900)) {
            return null;
        }
        $admin = DB::one('SELECT * FROM admins WHERE id = ? AND active = 1', [$pending['id']]);
        if (!$admin || empty($admin['totp_secret'])) {
            return null;
        }
        $lastStep = (int) Session::get('admin_2fa_last_step', 0);
        if (!Totp::verify((string) $admin['totp_secret'], $code)) {
            Audit::log('2fa_failed', 'admin', (string) $admin['id'], ['ip' => $ip], (int) $admin['id']);
            return null;
        }
        $step = intdiv(time(), 30);
        if ($step === $lastStep) {
            return null;
        }
        Session::set('admin_2fa_last_step', $step);
        Session::forget('admin_2fa_pending');
        return $admin;
    }

    /** @param array<string,mixed> $admin */
    public static function login(array $admin, string $ip): void
    {
        Session::regenerate();
        Session::set('admin_id', (int) $admin['id']);
        Session::set('admin_pw', substr(hash('sha256', (string) $admin['password_hash']), 0, 16));
        DB::exec('UPDATE admins SET failed_logins = 0, locked_until = NULL, last_login_at = NOW(), last_login_ip = ? WHERE id = ?', [$ip, $admin['id']]);
        self::$user = false;
        Audit::log('login', 'admin', (string) $admin['id'], ['ip' => $ip], (int) $admin['id']);
    }

    public static function logout(): void
    {
        $id = self::id();
        if ($id) {
            Audit::log('logout', 'admin', (string) $id, [], $id);
        }
        Session::destroy();
        self::$user = false;
    }

    public static function reset(): void
    {
        self::$user = false;
    }

    public static function passwordProblem(string $password): ?string
    {
        if (mb_strlen($password) < 10) {
            return 'A senha precisa ter pelo menos 10 caracteres.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Use letras e números na senha.';
        }
        if (in_array(mb_strtolower($password), ['1234567890', 'senha12345', 'password123', 'qwerty12345'], true)) {
            return 'Essa senha é muito comum.';
        }
        return null;
    }
}
