<?php
/**
 * Autenticacao de administrador unico.
 *  - Credenciais em data/config.php (protegido por .htaccess), criado no primeiro acesso via POST /api/setup.
 *  - Senha com password_hash/password_verify; usuario comparado com hash_equals.
 *  - Sessao PHP (cookie erp_session: HttpOnly, SameSite=Strict, Secure sob HTTPS), validade 12h,
 *    session_regenerate_id no login; arquivos de sessao em data/sessions.
 *  - Limite de 5 falhas de login por minuto por IP, registrado no SQLite (429).
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

const SESSION_COOKIE = 'erp_session';
const SESSION_SECONDS = 12 * 3600;
const MAX_FAILS = 5;
const WINDOW_SECONDS = 60;

function config_path(): string
{
    return ensure_data_dir() . '/config.php';
}

/** @return array{usuario:string, senha_hash:string, cookie_secure?:bool|null}|null */
function load_config(): ?array
{
    static $cfg = false;
    if ($cfg !== false) {
        return $cfg;
    }
    $p = config_path();
    if (!is_file($p)) {
        return $cfg = null;
    }
    $c = include $p;
    $cfg = (is_array($c) && isset($c['usuario'], $c['senha_hash'])) ? $c : null;
    return $cfg;
}

function is_https(): bool
{
    $cfg = load_config();
    if (is_array($cfg) && array_key_exists('cookie_secure', $cfg) && is_bool($cfg['cookie_secure'])) {
        return $cfg['cookie_secure'];
    }
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function session_setup(): void
{
    $dir = ensure_data_dir() . '/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    ini_set('session.save_path', $dir);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string)SESSION_SECONDS);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_name(SESSION_COOKIE);
    session_set_cookie_params([
        'lifetime' => SESSION_SECONDS, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict',
    ]);
    session_cache_limiter('');
}

/** Retorna o usuario autenticado ou null (sem manter o lock da sessao). */
function current_user(): ?string
{
    $cfg = load_config();
    $sid = $_COOKIE[SESSION_COOKIE] ?? null;
    if ($cfg === null || !is_string($sid) || !preg_match('/^[A-Za-z0-9,-]{22,256}$/D', $sid)) {
        return null;
    }
    session_setup();
    if (!@session_start(['read_and_close' => true])) {
        return null;
    }
    $u = $_SESSION['usuario'] ?? null;
    $t = $_SESSION['login_at'] ?? 0;
    $_SESSION = [];
    if (!is_string($u) || !is_int($t) || $t + SESSION_SECONDS < time()) {
        return null;
    }
    return hash_equals($cfg['usuario'], $u) ? $u : null;
}

function require_auth(): string
{
    $u = current_user();
    if ($u === null) {
        throw new ApiError(401, 'Nao autenticado');
    }
    return $u;
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '?');
}

function _falhas_recentes(string $ip): int
{
    return (int)q_val('SELECT COUNT(*) FROM login_falhas WHERE ip = ? AND ts > ?', [$ip, microtime(true) - WINDOW_SECONDS]);
}

function _registrar_falha(string $ip): void
{
    $now = microtime(true);
    q('DELETE FROM login_falhas WHERE ts <= ?', [$now - WINDOW_SECONDS]); // evita crescimento ilimitado
    q('INSERT INTO login_falhas (ip, ts) VALUES (?, ?)', [$ip, $now]);
}

function _iniciar_sessao(string $usuario): void
{
    session_setup();
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    session_regenerate_id(true);
    $_SESSION = ['usuario' => $usuario, 'login_at' => time()];
    session_write_close();
}

/** POST /api/login */
function auth_login(mixed $body): array
{
    $d = validate_body(schema_login(), $body);
    $cfg = load_config();
    if ($cfg === null) {
        throw new ApiError(409, 'Sistema nao configurado: acesse /setup.php para criar o administrador');
    }
    $ip = client_ip();
    if (_falhas_recentes($ip) >= MAX_FAILS) {
        throw new ApiError(429, 'Muitas tentativas de login; aguarde um minuto', ['Retry-After' => '60']);
    }
    $okU = hash_equals($cfg['usuario'], $d['usuario']);
    $okP = password_verify($d['senha'], $cfg['senha_hash']); // sempre executado (tempo constante entre casos)
    if (!($okU && $okP)) {
        _registrar_falha($ip);
        tx_commit(); // a falha precisa persistir mesmo com a resposta de erro
        throw new ApiError(401, 'Usuario ou senha invalidos');
    }
    q('DELETE FROM login_falhas WHERE ip = ?', [$ip]);
    _iniciar_sessao($cfg['usuario']);
    return ['usuario' => $cfg['usuario']];
}

/** POST /api/logout (idempotente; nao exige sessao valida). */
function auth_logout(): array
{
    session_setup();
    $sid = $_COOKIE[SESSION_COOKIE] ?? null;
    if (is_string($sid) && preg_match('/^[A-Za-z0-9,-]{22,256}$/D', $sid)) {
        if (@session_start()) {
            $_SESSION = [];
            session_destroy();
        }
    }
    setcookie(SESSION_COOKIE, '', ['expires' => 1, 'path' => '/', 'secure' => is_https(), 'httponly' => true,
        'samesite' => 'Strict']);
    return ['ok' => true];
}

/** GET /api/setup: informa se o sistema ja foi configurado. */
function setup_status(): array
{
    return ['configurado' => load_config() !== null];
}

/** POST /api/setup: disponivel apenas enquanto nao existe config.php; cria o administrador. */
function setup_criar(mixed $body): StatusResponse
{
    if (load_config() !== null || is_file(config_path())) {
        throw new ApiError(404, 'Not Found');
    }
    $d = validate_body(schema_setup(), $body);
    // Codigo de instalacao de uso unico: impede que um visitante qualquer crie o
    // administrador entre o upload e o primeiro acesso do dono.
    $tokenFile = ensure_data_dir() . '/setup_token.txt';
    if (!is_file($tokenFile)) {
        // Falha fechada: sem codigo de instalacao, gera um e exige que o dono o leia no servidor.
        $fh = @fopen($tokenFile, 'x');
        if ($fh !== false) {
            fwrite($fh, bin2hex(random_bytes(16)) . "\n");
            fclose($fh);
            @chmod($tokenFile, 0600);
        }
        throw new ApiError(403, 'Codigo de instalacao gerado no servidor: abra data/setup_token.txt no Gerenciador de Arquivos do hPanel e informe-o aqui');
    }
    $esperado = trim((string) @file_get_contents($tokenFile));
    if ($esperado === '' || !hash_equals($esperado, trim($d['codigo']))) {
        throw new ApiError(403, 'Codigo de instalacao invalido');
    }
    $cfg = [
        'usuario' => $d['usuario'],
        'senha_hash' => password_hash($d['senha'], PASSWORD_DEFAULT),
        'criado_em' => date('c'),
        // null = detectar HTTPS automaticamente; true/false = forcar o atributo Secure do cookie
        'cookie_secure' => null,
    ];
    $php = "<?php\n// Gerado pelo setup do ERP em " . $cfg['criado_em'] . ". NAO publique este arquivo.\n"
        . "// Para trocar a senha: apague este arquivo e acesse /setup.php novamente.\n"
        . "defined('ERP_APP') || exit;\nreturn " . var_export($cfg, true) . ";\n";
    $fh = @fopen(config_path(), 'x'); // criacao exclusiva: apenas o primeiro visitante configura
    if ($fh === false) {
        throw new ApiError(404, 'Not Found');
    }
    fwrite($fh, $php);
    fclose($fh);
    @chmod(config_path(), 0600);
    @unlink($tokenFile);
    _iniciar_sessao($cfg['usuario']);
    return new StatusResponse(201, ['usuario' => $cfg['usuario']]);
}
