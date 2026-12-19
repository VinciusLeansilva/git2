<?php
/**
 * Testes end-to-end da API PHP (sem PHPUnit):  php tests/run.php [filtro]
 * Sobe `php -S 127.0.0.1:8090 -t public_html public_html/router-dev.php` com um diretorio de dados temporario
 * e exercita a API via HTTP (curl) com cookie jar proprio.
 */
declare(strict_types=1);

const HOST = '127.0.0.1';
const PORT = 8090;
const NS = 'http://www.portalfiscal.inf.br/nfe';
const USUARIO = 'admin';
const SENHA = 'senha-de-teste';
const CNPJ_EMP = '11.222.333/0001-81';
const CPF_OK = '529.982.247-25';
const HOMOLOG = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';

if (!extension_loaded('curl')) {
    fwrite(STDERR, "extensao curl necessaria para os testes\n");
    exit(2);
}

$ROOT = dirname(__DIR__);
$DATA = sys_get_temp_dir() . '/erp-php-test-' . getmypid();
@mkdir($DATA, 0700, true);

// ------------------------------------------------------------------ servidor
$env = array_merge(getenv(), ['ERP_DATA_DIR' => $DATA, 'ERP_TEST_FAULTS' => '1', 'PHP_CLI_SERVER_WORKERS' => '4']);
$cmd = [PHP_BINARY, '-S', HOST . ':' . PORT, '-t', "$ROOT/public_html", "$ROOT/public_html/router-dev.php"];
$server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', "$DATA/server.out", 'a'], 2 => ['file', "$DATA/server.out", 'a']],
    $pipes, $ROOT, $env);
if (!is_resource($server)) {
    fwrite(STDERR, "falha ao iniciar o servidor\n");
    exit(2);
}
register_shutdown_function(function () use ($server, $DATA) {
    $st = proc_get_status($server);
    if ($st['running']) {
        // encerra o servidor e os workers filhos
        @exec('pkill -P ' . (int)$st['pid'] . ' 2>/dev/null');
        proc_terminate($server, 15);
    }
    proc_close($server);
    rrmdir($DATA);
});
for ($i = 0; $i < 100; $i++) {
    $s = @fsockopen(HOST, PORT, $errno, $errstr, 0.1);
    if ($s) {
        fclose($s);
        break;
    }
    usleep(100_000);
}

function rrmdir(string $d): void
{
    if (!is_dir($d)) {
        return;
    }
    foreach (scandir($d) as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        is_dir("$d/$f") ? rrmdir("$d/$f") : @unlink("$d/$f");
    }
    @rmdir($d);
}

// ------------------------------------------------------------------ cliente HTTP
final class Resp
{
    public function __construct(public int $status, public array $headers, public string $body)
    {
    }

    public function json(): mixed
    {
        return json_decode($this->body, true);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function detail(): string
    {
        $d = $this->json()['detail'] ?? '';
        return is_string($d) ? $d : json_encode($d);
    }
}

final class Client
{
    public array $cookies = [];

    public function req(string $method, string $path, mixed $json = null, array $query = [], array $headers = [],
                        ?string $raw = null): Resp
    {
        $url = 'http://' . HOST . ':' . PORT . $path . ($query ? '?' . http_build_query($query) : '');
        return self::exec($this->handle($method, $url, $json, $headers, $raw), $this);
    }

    public function handle(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null)
    {
        $ch = curl_init($url);
        $h = $headers;
        if ($this->cookies) {
            $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        if ($json !== null || $raw !== null) {
            $temCt = false;
            foreach ($headers as $x) {
                $temCt = $temCt || stripos($x, 'content-type:') === 0;
            }
            if (!$temCt) {
                $h[] = 'Content-Type: application/json';
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $raw ?? json_encode($json, JSON_PRESERVE_ZERO_FRACTION));
        }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*']);
        return $ch;
    }

    public static function parse($ch, string $out, ?Client $c): Resp
    {
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $rawH = substr($out, 0, $hs);
        $body = substr($out, $hs);
        $headers = [];
        foreach (preg_split('/\r?\n/', $rawH) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))][] = trim($v);
            }
        }
        if ($c) {
            foreach ($headers['set-cookie'] ?? [] as $sc) {
                [$kv] = explode(';', $sc, 2);
                [$k, $v] = array_map('trim', explode('=', $kv, 2) + [1 => '']);
                $expired = preg_match('/max-age=0\b/i', $sc) || preg_match('/expires=Thu, 01[- ]Jan[- ]1970/i', $sc)
                    || $v === '' || $v === 'deleted';
                if ($expired) {
                    unset($c->cookies[$k]);
                } else {
                    $c->cookies[$k] = $v;
                }
            }
        }
        return new Resp($status, $headers, $body);
    }

    public static function exec($ch, ?Client $c): Resp
    {
        $out = curl_exec($ch);
        if ($out === false) {
            throw new RuntimeException('curl: ' . curl_error($ch));
        }
        return self::parse($ch, $out, $c);
    }

    public function get(string $p, array $q = [], array $h = []): Resp
    {
        return $this->req('GET', $p, null, $q, $h);
    }

    public function post(string $p, mixed $j = null, array $q = [], array $h = []): Resp
    {
        return $this->req('POST', $p, $j, $q, $h);
    }

    public function put(string $p, mixed $j = null): Resp
    {
        return $this->req('PUT', $p, $j);
    }

    public function delete(string $p): Resp
    {
        return $this->req('DELETE', $p);
    }
}

// ------------------------------------------------------------------ mini framework de testes
final class AssertFail extends Exception
{
}

$TESTS = [];
function test(string $name, callable $fn): void
{
    global $TESTS;
    $TESTS[$name] = $fn;
}

function ok(bool $cond, string $msg = ''): void
{
    if (!$cond) {
        throw new AssertFail($msg ?: 'assercao falhou');
    }
}

function eq(mixed $exp, mixed $got, string $msg = ''): void
{
    if ($exp !== $got) {
        throw new AssertFail(($msg ? "$msg: " : '') . 'esperado ' . var_export($exp, true) . ', obtido ' . var_export($got, true));
    }
}

function st(int $exp, Resp $r, string $msg = ''): Resp
{
    if ($r->status !== $exp) {
        throw new AssertFail(($msg ? "$msg: " : '') . "status esperado $exp, obtido {$r->status}: " . substr($r->body, 0, 400));
    }
    return $r;
}

function reset_db(): void
{
    global $DATA;
    foreach (['erp.sqlite', 'erp.sqlite-journal', 'erp.sqlite-wal', 'erp.sqlite-shm'] as $f) {
        @unlink("$DATA/$f");
    }
}

function db_direct(): PDO
{
    global $DATA;
    $p = new PDO("sqlite:$DATA/erp.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $p->exec('PRAGMA busy_timeout = 5000');
    return $p;
}

function login(Client $c): Client
{
    st(200, $c->post('/api/login', ['usuario' => USUARIO, 'senha' => SENHA]), 'login');
    return $c;
}

function client(): Client
{
    return login(new Client());
}

function empresa_payload(int $crt = 3): array
{
    return ['cnpj' => CNPJ_EMP, 'ie' => '123456789012', 'razao_social' => 'Empresa Teste Ltda', 'nome_fantasia' => 'Teste',
        'crt' => $crt, 'logradouro' => 'Rua A', 'numero' => '100', 'bairro' => 'Centro', 'cod_municipio' => '3550308',
        'municipio' => 'Sao Paulo', 'uf' => 'SP', 'cep' => '01001000', 'serie_nfe' => 1];
}

function mk_empresa(Client $c, int $crt = 3): array
{
    return st(200, $c->put('/api/empresa', empresa_payload($crt)))->json();
}

function mk_parceiro(Client $c): array
{
    return st(201, $c->post('/api/parceiros', ['tipo' => 'CLIENTE', 'cpf_cnpj' => CPF_OK, 'nome' => 'Cliente Um',
        'ind_ie_dest' => 9, 'logradouro' => 'Rua B', 'numero' => '5', 'bairro' => 'Bairro', 'cod_municipio' => '3550308',
        'municipio' => 'Sao Paulo', 'uf' => 'SP', 'cep' => '01001000', 'email' => 'c@x.com']))->json();
}

function prod_body(string $codigo = 'P1', array $kw = []): array
{
    return array_merge(['codigo' => $codigo, 'descricao' => 'Produto 1', 'ncm' => '84713012', 'cfop' => '5102',
        'unidade' => 'UN', 'preco_cents' => 10000, 'cst_icms' => '00', 'aliq_icms' => 18.0, 'cst_pis' => '01',
        'aliq_pis' => 1.65, 'cst_cofins' => '01', 'aliq_cofins' => 7.6], $kw);
}

function mk_produto(Client $c, string $codigo = 'P1', array $kw = []): array
{
    return st(201, $c->post('/api/produtos', prod_body($codigo, $kw)))->json();
}

function conta_id(Client $c, string $codigo): int
{
    foreach ($c->get('/api/contas')->json() as $x) {
        if ($x['codigo'] === $codigo) {
            return $x['id'];
        }
    }
    throw new AssertFail("conta $codigo");
}

function emitir(Client $c, array $parc, array $prod, int|float $qtd = 2, array $extra = []): Resp
{
    return $c->post('/api/nfe', array_merge(['parceiro_id' => $parc['id'], 'vencimento' => '2026-06-30', 'forma_pag' => '01',
        'itens' => [['produto_id' => $prod['id'], 'qtd' => $qtd]]], $extra));
}

/** Retorna DOMXPath com prefixo n registrado. */
function xml_of(Client $c, array $nfe): DOMXPath
{
    $r = st(200, $c->get("/api/nfe/{$nfe['id']}/xml"));
    $d = new DOMDocument();
    ok($d->loadXML($r->body) === true, 'XML bem formado');
    $x = new DOMXPath($d);
    $x->registerNamespace('n', NS);
    return $x;
}

function xv(DOMXPath $x, string $q): ?string
{
    $n = $x->query($q);
    return $n->length ? $n->item(0)->textContent : null;
}

/** DV da chave calculado de forma independente. */
function dv_chave(string $c43): int
{
    $s = 0;
    $w = 2;
    foreach (array_reverse(str_split($c43)) as $d) {
        $s += (int)$d * $w;
        $w = $w === 9 ? 2 : $w + 1;
    }
    $r = $s % 11;
    return $r < 2 ? 0 : 11 - $r;
}

function cents(string $v): int
{
    [$i, $f] = explode('.', $v);
    return (int)$i * 100 + (int)$f;
}

function lanc(Client $c, array $partidas, string $data = '2026-03-10', string $hist = 'x'): Resp
{
    return $c->post('/api/lancamentos', ['data' => $data, 'historico' => $hist, 'partidas' => $partidas]);
}

function P(int $cid, string $tipo, int $v, ?int $cc = null): array
{
    return ['conta_id' => $cid, 'tipo' => $tipo, 'valor_cents' => $v, 'centro_custo_id' => $cc];
}

function mk_tool(Client $c, string $cod = 'F1', array $kw = []): array
{
    return st(201, $c->post('/api/ferramentas', array_merge(['codigo_patrimonial' => $cod, 'descricao' => 'Furadeira',
        'valor_aquisicao_cents' => 120000, 'valor_residual_cents' => 12000, 'vida_util_meses' => 12,
        'data_aquisicao' => '2026-01-15'], $kw)))->json();
}

function mk_col(Client $c, string $mat = 'M1', bool $ativo = true): array
{
    return st(201, $c->post('/api/colaboradores', ['matricula' => $mat, 'nome' => 'Joao', 'ativo' => $ativo]))->json();
}

function deprec(Client $c, string $comp): array
{
    return st(200, $c->post('/api/ferramentas/depreciacao', null, ['competencia' => $comp]))->json();
}

foreach (glob(__DIR__ . '/cases/*.php') as $f) {
    require $f;
}

// ------------------------------------------------------------------ execucao
$filtro = $argv[1] ?? '';
$pass = $fail = 0;
$falhas = [];
$t0 = microtime(true);
$first = true;
foreach ($TESTS as $name => $fn) {
    if ($filtro !== '' && !str_contains($name, $filtro) && !str_starts_with($name, '00_')) {
        continue;
    }
    if (!str_starts_with($name, '00_')) {
        reset_db();
    }
    try {
        $fn();
        $pass++;
        echo "  ok   $name\n";
    } catch (Throwable $e) {
        $fail++;
        $falhas[] = $name;
        echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . "\n";
        if (!$e instanceof AssertFail) {
            echo '       ' . $e->getFile() . ':' . $e->getLine() . "\n";
        }
    }
}
printf("\n%d passaram, %d falharam (%.1fs)\n", $pass, $fail, microtime(true) - $t0);
if ($fail) {
    echo "Falhas: " . implode(', ', $falhas) . "\n";
    if (is_file("$DATA/logs/erp.log")) {
        echo "\n--- data/logs/erp.log ---\n" . substr(file_get_contents("$DATA/logs/erp.log"), -3000) . "\n";
    }
}
exit($fail ? 1 : 0);
