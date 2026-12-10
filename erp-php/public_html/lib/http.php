<?php
/**
 * Infra HTTP: erros no formato FastAPI, respostas JSON, leitura do corpo e roteador minimo.
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

const SECURITY_HEADERS = [
    'X-Content-Type-Options' => 'nosniff',
    'X-Frame-Options' => 'DENY',
    'Referrer-Policy' => 'same-origin',
    'Content-Security-Policy' => "default-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "script-src 'self' 'unsafe-inline'; frame-ancestors 'none'",
];

const MAX_BODY_BYTES = 4 * 1024 * 1024;

/** Erro HTTP com corpo {"detail": ...} (equivalente ao HTTPException do FastAPI). */
class ApiError extends Exception
{
    /** @param string|array $detail */
    public function __construct(public int $status, public string|array $detail, public array $headers = [])
    {
        parent::__construct(is_string($detail) ? $detail : 'validation error', $status);
    }
}

/** Erro de validacao (422) no formato do FastAPI: {"detail": [{"loc": [...], "msg": "...", "type": "..."}]}. */
class ValidationFailed extends ApiError
{
    public function __construct(array $errors)
    {
        parent::__construct(422, $errors);
    }
}

/** Resposta binaria/texto nao-JSON (ex.: download do XML). */
final class RawResponse
{
    public function __construct(public string $body, public string $contentType, public array $headers = [],
                                public int $status = 200)
    {
    }
}

/** Marca resposta com status especifico (201, 204). */
final class StatusResponse
{
    public function __construct(public int $status, public mixed $data = null)
    {
    }
}

function json_out(mixed $data): string
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        | JSON_INVALID_UTF8_SUBSTITUTE);
}

function send_headers_common(): void
{
    header_remove('X-Powered-By');
    foreach (SECURITY_HEADERS as $k => $v) {
        header("$k: $v");
    }
    header('Cache-Control: no-store');
}

function send_json(int $status, mixed $data, array $headers = []): void
{
    http_response_code($status);
    send_headers_common();
    foreach ($headers as $k => $v) {
        header("$k: $v");
    }
    if ($status === 204) {
        return;
    }
    header('Content-Type: application/json');
    echo json_out($data);
}

function send_raw(RawResponse $r): void
{
    http_response_code($r->status);
    send_headers_common();
    header('Content-Type: ' . $r->contentType);
    foreach ($r->headers as $k => $v) {
        header("$k: $v");
    }
    echo $r->body;
}

/** Registra erro interno em data/logs/erp.log (nunca exposto ao cliente). */
function log_error(string $msg): void
{
    $dir = erp_data_dir() . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    @error_log('[' . date('c') . '] ' . $msg . "\n", 3, $dir . '/erp.log');
}

/**
 * Le e decodifica o corpo JSON. Retorna o valor decodificado; corpo ausente -> MISSING.
 * JSON invalido (inclusive NaN/Infinity) -> 422 json_invalid.
 */
const BODY_MISSING = "\0__missing__";

function read_json_body(): mixed
{
    $ct = strtolower($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
    if ($raw === false) {
        $raw = '';
    }
    if (strlen($raw) > MAX_BODY_BYTES) {
        throw new ApiError(413, 'Corpo da requisicao muito grande');
    }
    if ($raw === '') {
        return BODY_MISSING;
    }
    // Apenas JSON: content-type ausente ou */json (bloqueia formularios cross-site "simples").
    if ($ct !== '' && !preg_match('#^application/([a-z0-9.+-]*\+)?json\b#', $ct)) {
        throw new ValidationFailed([[
            'loc' => ['body'], 'msg' => 'Input should be a valid dictionary or object to extract fields from',
            'type' => 'model_attributes_type']]);
    }
    try {
        return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ValidationFailed([['loc' => ['body', 0], 'msg' => 'JSON decode error', 'type' => 'json_invalid']]);
    }
}

/** Roteador simples: padroes com {id} (inteiro) e verbos HTTP. */
final class Router
{
    /** @var array<int, array{0:string,1:string,2:callable,3:bool}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler, bool $auth = true): void
    {
        $this->routes[] = [$method, $pattern, $handler, $auth];
    }

    /**
     * @return array{0:callable,1:array,2:bool}
     * @throws ApiError 404/405
     */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as [$m, $pattern, $handler, $auth]) {
            $regex = '#^' . preg_replace('#\\\\\{([a-z_]+)\\\\\}#', '(?P<$1>[^/]+)', preg_quote($pattern, '#')) . '$#D';
            if (!preg_match($regex, $path, $mm)) {
                continue;
            }
            if ($m !== $method && !($m === 'GET' && $method === 'HEAD')) {
                $allowed[] = $m;
                continue;
            }
            $params = array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY);
            return [$handler, $params, $auth];
        }
        if ($allowed) {
            throw new ApiError(405, 'Method Not Allowed', ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw new ApiError(404, 'Not Found');
    }
}

/** Converte parametro de caminho em inteiro (FastAPI: id_: int -> 422 se invalido). */
function path_int(array $params, string $name = 'id'): int
{
    $v = $params[$name] ?? '';
    if (!preg_match('/^[+-]?[0-9]{1,18}$/D', $v)) {
        throw new ValidationFailed([['loc' => ['path', 'id_'],
            'msg' => 'Input should be a valid integer, unable to parse string as an integer', 'type' => 'int_parsing']]);
    }
    return (int)$v;
}

/** Parametro de query opcional validado por regex (FastAPI Query(pattern=...)). */
function query_pattern(string $name, string $regex, bool $required = false): ?string
{
    if (!array_key_exists($name, $_GET)) {
        if ($required) {
            throw new ValidationFailed([['loc' => ['query', $name], 'msg' => 'Field required', 'type' => 'missing']]);
        }
        return null;
    }
    $v = $_GET[$name];
    if (!is_string($v) || !preg_match($regex, $v)) {
        throw new ValidationFailed([['loc' => ['query', $name],
            'msg' => "String should match pattern '" . trim($regex, '/D') . "'", 'type' => 'string_pattern_mismatch']]);
    }
    return $v;
}

function query_int(string $name): ?int
{
    if (!array_key_exists($name, $_GET)) {
        return null;
    }
    $v = $_GET[$name];
    if (!is_string($v) || !preg_match('/^[+-]?[0-9]{1,18}$/D', trim($v))) {
        throw new ValidationFailed([['loc' => ['query', $name],
            'msg' => 'Input should be a valid integer, unable to parse string as an integer', 'type' => 'int_parsing']]);
    }
    return (int)trim($v);
}
