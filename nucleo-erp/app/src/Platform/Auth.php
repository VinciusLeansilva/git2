<?php

declare(strict_types=1);

namespace Erp\Platform;

use Erp\Core\Crypto;
use Erp\Core\DB;
use Erp\Core\HttpException;
use Erp\Core\RateLimiter;
use Erp\Core\Session;
use Erp\Core\Settings;
use Erp\Core\Totp;

/**
 * Autenticação e autorização: senha (Argon2id/Bcrypt), bloqueio após tentativas, 2FA (TOTP),
 * expiração por inatividade e duração máxima da sessão, perfis com permissões granulares.
 */
final class Auth
{
    private static bool $sistema = false;
    private const MAX_FAILS = 5;
    private const LOCK_MINUTES = 15;
    private const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    /** @var array<string,mixed>|null|false false = ainda não carregado */
    private static array|null|false $user = false;
    private static ?string $endedReason = null;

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
        $id = (int) Session::get('uid', 0);
        if ($id <= 0) {
            return self::$user = null;
        }
        $row = self::load($id);
        $fingerprint = (string) Session::get('upw', '');
        if (!$row || !(int) $row['ativo'] || !hash_equals(self::fingerprint((string) $row['senha_hash']), $fingerprint)) {
            self::endSession('Sua sessão foi encerrada. Entre novamente.');
            return self::$user = null;
        }
        $now = time();
        $idle = max(5, Settings::int('seg_inatividade_minutos', 120)) * 60;
        $max = max(1, Settings::int('seg_sessao_max_horas', 12)) * 3600;
        if ($now - (int) Session::get('u_seen', $now) > $idle) {
            self::endSession('Sua sessão expirou por inatividade. Entre novamente.');
            return self::$user = null;
        }
        if ($now - (int) Session::get('u_at', $now) > $max) {
            self::endSession('Por segurança, sua sessão expirou. Entre novamente.');
            return self::$user = null;
        }
        if ($now - (int) Session::get('u_seen', 0) >= 30) {
            Session::set('u_seen', $now);
        }
        unset($row['senha_hash'], $row['totp_secret_raw']);
        return self::$user = $row;
    }

    /** @return array<string,mixed>|null */
    private static function load(int $id): ?array
    {
        try {
            $row = DB::one(
                'SELECT u.id, u.nome, u.email, u.perfil, u.centro_custo_id, u.todas_empresas, u.comissao_percentual,
                        u.desconto_max_percentual, u.ativo, u.senha_hash, u.deve_trocar_senha, u.preferencias,
                        (u.totp_secret IS NOT NULL) AS tem_2fa, u.ultimo_login_em, p.nome AS perfil_nome, p.permissoes
                   FROM usuarios u JOIN perfis p ON p.codigo = u.perfil WHERE u.id = ?',
                [$id]
            );
        } catch (\PDOException) {
            return null;
        }
        if (!$row) {
            return null;
        }
        $perms = json_decode((string) $row['permissoes'], true);
        $row['permissoes'] = is_array($perms) ? array_values(array_map('strval', $perms)) : [];
        $prefs = $row['preferencias'] ? json_decode((string) $row['preferencias'], true) : [];
        $row['preferencias'] = is_array($prefs) ? $prefs : [];
        return $row;
    }

    private static function endSession(string $reason): void
    {
        Session::forget('uid');
        Session::forget('upw');
        self::$endedReason = $reason;
        Session::flash('message', ['type' => 'info', 'text' => $reason]);
    }

    public static function endedReason(): ?string
    {
        return self::$endedReason;
    }

    private static function fingerprint(string $hash): string
    {
        return substr(hash('sha256', 'upw|' . $hash), 0, 24);
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function nome(): string
    {
        return (string) (self::user()['nome'] ?? 'Sistema');
    }

    public static function isAdmin(): bool
    {
        return in_array('*', (array) (self::user()['permissoes'] ?? []), true);
    }

    public static function can(string $perm): bool
    {
        $u = self::user();
        return $u !== null && Perms::grants((array) $u['permissoes'], $perm);
    }

    /** @param list<string> $perms */
    public static function canAny(array $perms): bool
    {
        foreach ($perms as $p) {
            if (self::can((string) $p)) {
                return true;
            }
        }
        return false;
    }

    public static function require(string ...$perms): void
    {
        if (!self::canAny($perms)) {
            throw new HttpException(403, 'Seu perfil não tem permissão para esta ação.');
        }
    }

    /** Limite de desconto do usuário em % (escala 4), ou null quando é livre. */
    public static function descontoMaximoE4(): ?int
    {
        if (self::can('vendas.desconto_livre')) {
            return null;
        }
        $u = self::user();
        $pct = $u && $u['desconto_max_percentual'] !== null
            ? (string) $u['desconto_max_percentual']
            : (string) Settings::get('vendas_desconto_max_percentual', '10');
        return \Erp\Support\Dec::e4($pct);
    }

    /**
     * Centros de custo que o usuário pode ver (null = todos). Gestor de Área vê os centros que
     * gerencia e seus descendentes, além do centro ao qual está vinculado.
     * @return list<int>|null
     */
    public static function centrosPermitidos(): ?array
    {
        if (self::sistema() || self::can('controladoria.todos_centros')) {
            return null;
        }
        $u = self::user();
        if (!$u) {
            return [];
        }
        $roots = DB::col('SELECT id FROM centros_custo WHERE gestor_id = ?', [(int) $u['id']]);
        if ($u['centro_custo_id']) {
            $roots[] = (int) $u['centro_custo_id'];
        }
        if (!$roots) {
            return [];
        }
        $all = DB::all('SELECT id, parent_id FROM centros_custo');
        $children = [];
        foreach ($all as $r) {
            $children[(int) ($r['parent_id'] ?? 0)][] = (int) $r['id'];
        }
        $seen = [];
        $stack = array_map('intval', $roots);
        while ($stack) {
            $id = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($children[$id] ?? [] as $c) {
                $stack[] = $c;
            }
        }
        return array_keys($seen);
    }

    /**
     * @return array{status:'ok'|'2fa'|'invalid'|'locked'|'throttled', user?:array<string,mixed>}
     */
    public static function attempt(string $email, string $password, string $ip): array
    {
        if (!RateLimiter::hit('login:ip:' . $ip, 30, 900)) {
            return ['status' => 'throttled'];
        }
        $email = mb_strtolower(trim($email));
        if (!RateLimiter::hit('login:email:' . hash('sha256', $email), 15, 900)) {
            return ['status' => 'throttled'];
        }
        $u = DB::one('SELECT * FROM usuarios WHERE email = ?', [$email]);
        if (!$u) {
            password_verify($password, self::DUMMY_HASH);
            return ['status' => 'invalid'];
        }
        if ($u['bloqueado_ate'] !== null && strtotime((string) $u['bloqueado_ate']) > time()) {
            return ['status' => 'locked'];
        }
        if (!(int) $u['ativo'] || !password_verify($password, (string) $u['senha_hash'])) {
            $fails = (int) $u['falhas_login'] + 1;
            $lock = $fails >= self::MAX_FAILS;
            DB::exec(
                'UPDATE usuarios SET falhas_login = ?, bloqueado_ate = ? WHERE id = ?',
                [$lock ? 0 : $fails, $lock ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null, $u['id']]
            );
            Audit::record('usuarios', (int) $u['id'], $lock ? 'BLOQUEIO_LOGIN' : 'LOGIN_FALHOU', null, ['ip' => $ip, 'tentativas' => $fails]);
            return ['status' => $lock ? 'locked' : 'invalid'];
        }
        if (password_needs_rehash((string) $u['senha_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            DB::exec('UPDATE usuarios SET senha_hash = ? WHERE id = ?', [Crypto::hashPassword($password), $u['id']]);
            $u = DB::one('SELECT * FROM usuarios WHERE id = ?', [$u['id']]) ?? $u;
        }
        if (!empty($u['totp_secret'])) {
            Session::regenerate();
            Session::set('2fa_pending', ['id' => (int) $u['id'], 'at' => time()]);
            return ['status' => '2fa', 'user' => $u];
        }
        return ['status' => 'ok', 'user' => $u];
    }

    /** @return array<string,mixed>|null */
    public static function pendingTwoFactorUser(): ?array
    {
        $pending = Session::get('2fa_pending');
        if (!is_array($pending) || time() - (int) $pending['at'] > 600) {
            return null;
        }
        return DB::one('SELECT id, nome, email FROM usuarios WHERE id = ? AND ativo = 1', [(int) $pending['id']]);
    }

    /** @return array<string,mixed>|null */
    public static function verifyTwoFactor(string $code, string $ip): ?array
    {
        $pending = Session::get('2fa_pending');
        if (!is_array($pending) || time() - (int) $pending['at'] > 600) {
            Session::forget('2fa_pending');
            return null;
        }
        if (!RateLimiter::hit('2fa:' . (int) $pending['id'], 8, 900)) {
            return null;
        }
        $u = DB::one('SELECT * FROM usuarios WHERE id = ? AND ativo = 1', [(int) $pending['id']]);
        if (!$u || empty($u['totp_secret'])) {
            return null;
        }
        $secret = self::totpSecret((string) $u['totp_secret']);
        if (!Totp::verify($secret, $code)) {
            Audit::record('usuarios', (int) $u['id'], '2FA_FALHOU', null, ['ip' => $ip]);
            return null;
        }
        $step = intdiv(time(), 30);
        $usedKey = '2fa_used_' . (int) $u['id'];
        if ((int) Session::get($usedKey, 0) === $step) {
            return null;
        }
        Session::set($usedKey, $step);
        Session::forget('2fa_pending');
        return $u;
    }

    /** O segredo TOTP fica cifrado no banco (AES-GCM com a chave da aplicação). */
    public static function totpSecret(string $stored): string
    {
        $plain = Crypto::decrypt($stored);
        return $plain !== null && $plain !== '' ? $plain : $stored;
    }

    /** @param array<string,mixed> $u */
    public static function login(array $u, string $ip): void
    {
        Session::regenerate();
        Session::forget('2fa_pending');
        Session::set('uid', (int) $u['id']);
        Session::set('upw', self::fingerprint((string) $u['senha_hash']));
        Session::set('u_at', time());
        Session::set('u_seen', time());
        DB::exec(
            'UPDATE usuarios SET falhas_login = 0, bloqueado_ate = NULL, ultimo_login_em = NOW(), ultimo_login_ip = ? WHERE id = ?',
            [mb_substr($ip, 0, 45), $u['id']]
        );
        self::$user = false;
        Audit::record('usuarios', (int) $u['id'], 'LOGIN', null, ['ip' => $ip]);
    }

    public static function logout(): void
    {
        $id = self::id();
        if ($id) {
            Audit::record('usuarios', $id, 'LOGOUT');
        }
        Session::destroy();
        self::$user = false;
    }

    /**
     * Executa como o próprio sistema (tarefas agendadas): sem usuário, sem restrição de centro de
     * custo, e a auditoria registra "Sistema". Restaura o usuário anterior ao final.
     */
    public static function comoSistema(callable $fn): mixed
    {
        $prevUser = self::$user;
        $prevSis = self::$sistema;
        self::$user = null;
        self::$sistema = true;
        try {
            return $fn();
        } finally {
            self::$user = $prevUser;
            self::$sistema = $prevSis;
        }
    }

    public static function sistema(): bool
    {
        return self::$sistema || (PHP_SAPI === 'cli' && self::user() === null);
    }

    /** Define o usuário corrente sem sessão (linha de comando e testes). */
    public static function actingAs(?int $userId): void
    {
        self::$user = $userId ? self::load($userId) : null;
        if (self::$user) {
            unset(self::$user['senha_hash']);
        }
    }

    public static function reset(): void
    {
        self::$user = false;
        self::$endedReason = null;
    }

    public static function passwordProblem(string $password, string $email = '', string $nome = ''): ?string
    {
        if (mb_strlen($password) < 10) {
            return 'A senha precisa ter pelo menos 10 caracteres.';
        }
        if (mb_strlen($password) > 200) {
            return 'A senha pode ter no máximo 200 caracteres.';
        }
        if (!preg_match('/\pL/u', $password) || !preg_match('/\d/', $password)) {
            return 'Use letras e números na senha.';
        }
        $lower = mb_strtolower($password);
        $common = ['1234567890', 'senha12345', 'password123', 'qwerty12345', 'abc1234567', 'mudar12345', 'admin12345', 'senha@1234'];
        if (in_array($lower, $common, true) || preg_match('/^(.)\1+$/u', $password)) {
            return 'Essa senha é muito comum. Escolha outra.';
        }
        $local = mb_strtolower((string) strstr($email, '@', true));
        if ($local !== '' && mb_strlen($local) >= 4 && str_contains($lower, $local)) {
            return 'A senha não pode conter o seu e-mail.';
        }
        foreach (preg_split('/\s+/u', mb_strtolower(trim($nome))) ?: [] as $part) {
            if (mb_strlen($part) >= 4 && str_contains($lower, $part)) {
                return 'A senha não pode conter o seu nome.';
            }
        }
        return null;
    }
}
