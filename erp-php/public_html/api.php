<?php
/**
 * ERP de Controladoria - front controller da API REST (/api/*).
 * O .htaccess reescreve /api/... para este arquivo. PHP 8.1+, PDO SQLite e DOM; sem frameworks.
 */
declare(strict_types=1);

// Nao registrar argumentos de funcoes (ex.: senhas) nos traces de excecao do log.
ini_set('zend.exception_ignore_args', '1');

const ERP_APP = true;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('America/Sao_Paulo');

require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/validators.php';
require __DIR__ . '/lib/schemas.php';
require __DIR__ . '/lib/contabil.php';
require __DIR__ . '/lib/cadastros.php';
require __DIR__ . '/lib/nfe.php';
require __DIR__ . '/lib/ferramentas.php';
require __DIR__ . '/lib/auth.php';

// Avisos/notices viram excecoes (tratadas como 500 sem vazar detalhes).
set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

const ISO_RE = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D';
const COMP_RE = '/^[0-9]{4}-(0[1-9]|1[0-2])$/D';

function body(): mixed
{
    static $b = null, $read = false;
    if (!$read) {
        $b = read_json_body();
        $read = true;
    }
    return $b;
}

function v(callable $schemaFn): array
{
    return validate_body($schemaFn(), body());
}

function created(mixed $data): StatusResponse
{
    return new StatusResponse(201, $data);
}

function no_content(): StatusResponse
{
    return new StatusResponse(204);
}

function build_router(): Router
{
    $r = new Router();

    // ---------- autenticacao / setup (publicas)
    $r->add('POST', '/login', fn() => auth_login(body()), false);
    $r->add('POST', '/logout', fn() => auth_logout(), false);
    $r->add('GET', '/me', fn() => ['usuario' => require_auth()], false);
    $r->add('GET', '/setup', fn() => setup_status(), false);
    $r->add('POST', '/setup', fn() => setup_criar(body()), false);

    // ---------- cadastros
    $r->add('GET', '/empresa', fn() => obter_empresa());
    $r->add('PUT', '/empresa', fn() => atualizar_empresa(v('schema_empresa')));
    foreach (crud_defs() as $prefix => $def) {
        $r->add('GET', "/$prefix", fn() => crud_listar($def));
        $r->add('POST', "/$prefix", fn() => created(crud_criar($def, v($def['schema']))));
        $r->add('GET', "/$prefix/{id}", fn($p) => crud_obter($def, path_int($p)));
        $r->add('PUT', "/$prefix/{id}", function ($p) use ($def) {
            $id = path_int($p);
            return crud_atualizar($def, $id, v($def['schema']));
        });
        $r->add('DELETE', "/$prefix/{id}", function ($p) use ($def) {
            crud_excluir($def, path_int($p));
            return no_content();
        });
    }

    // ---------- controladoria
    $r->add('GET', '/contas', fn() => listar_contas());
    $r->add('POST', '/contas', fn() => created(criar_conta(v('schema_conta'))));
    $r->add('GET', '/contas/{id}', fn($p) => obter_conta(path_int($p)));
    $r->add('PUT', '/contas/{id}', function ($p) {
        $id = path_int($p);
        return atualizar_conta($id, v('schema_conta'));
    });
    $r->add('DELETE', '/contas/{id}', function ($p) {
        excluir_conta(path_int($p));
        return no_content();
    });
    $r->add('GET', '/centros-custo', fn() => listar_cc());
    $r->add('POST', '/centros-custo', fn() => created(criar_cc(v('schema_centro_custo'))));
    $r->add('GET', '/centros-custo/{id}', fn($p) => obter_cc(path_int($p)));
    $r->add('PUT', '/centros-custo/{id}', function ($p) {
        $id = path_int($p);
        return atualizar_cc($id, v('schema_centro_custo'));
    });
    $r->add('DELETE', '/centros-custo/{id}', function ($p) {
        excluir_cc(path_int($p));
        return no_content();
    });
    $r->add('GET', '/lancamentos', fn() => listar_lancamentos(query_pattern('inicio', ISO_RE), query_pattern('fim', ISO_RE)));
    $r->add('POST', '/lancamentos', fn() => created(criar_lancamento_manual(v('schema_lancamento'))));
    $r->add('GET', '/lancamentos/{id}', fn($p) => obter_lancamento(path_int($p)));
    $r->add('GET', '/titulos', fn() => listar_titulos(query_pattern('tipo', '/^(PAGAR|RECEBER)$/D'),
        query_pattern('status', '/^(ABERTO|PAGO|CANCELADO)$/D')));
    $r->add('POST', '/titulos', fn() => created(criar_titulo(v('schema_titulo'))));
    $r->add('POST', '/titulos/{id}/baixar', function ($p) {
        $id = path_int($p);
        return baixar_titulo($id, v('schema_baixa'));
    });
    $r->add('POST', '/titulos/{id}/cancelar', fn($p) => cancelar_titulo(path_int($p)));
    $r->add('GET', '/relatorios/balancete', fn() => balancete(query_pattern('inicio', ISO_RE), query_pattern('fim', ISO_RE)));
    $r->add('GET', '/relatorios/dre', function () {
        $ini = query_pattern('inicio', ISO_RE);
        $fim = query_pattern('fim', ISO_RE);
        return dre($ini, $fim, query_int('centro_custo_id'));
    });

    // ---------- NF-e
    $r->add('POST', '/nfe', fn() => created(emitir_nfe(v('schema_nfe'))));
    $r->add('GET', '/nfe', fn() => listar_nfes());
    $r->add('GET', '/nfe/{id}/xml', function ($p) {
        [$xml, $chave] = obter_xml_nfe(path_int($p));
        return new RawResponse($xml, 'application/xml',
            ['Content-Disposition' => 'attachment; filename="' . $chave . '-nfe.xml"']);
    });
    $r->add('GET', '/nfe/{id}', fn($p) => obter_nfe(path_int($p)));

    // ---------- ferramentas (rotas estaticas ANTES de /ferramentas/{id})
    $r->add('GET', '/colaboradores', fn() => listar_colaboradores());
    $r->add('POST', '/colaboradores', fn() => created(criar_colaborador(v('schema_colaborador'))));
    $r->add('GET', '/colaboradores/{id}', fn($p) => obter_colaborador(path_int($p)));
    $r->add('PUT', '/colaboradores/{id}', function ($p) {
        $id = path_int($p);
        return atualizar_colaborador($id, v('schema_colaborador'));
    });
    $r->add('DELETE', '/colaboradores/{id}', function ($p) {
        excluir_colaborador(path_int($p));
        return no_content();
    });
    $r->add('GET', '/ferramentas', fn() => listar_ferramentas(query_pattern('data', ISO_RE)));
    $r->add('POST', '/ferramentas', fn() => created(criar_ferramenta(v('schema_ferramenta'))));
    $r->add('GET', '/ferramentas/alertas/atrasadas', fn() => atrasadas(query_pattern('data', ISO_RE)));
    $r->add('POST', '/ferramentas/depreciacao', fn() => depreciar(query_pattern('competencia', COMP_RE, true)));
    $r->add('GET', '/ferramentas/{id}', fn($p) => obter_ferramenta(path_int($p)));
    $r->add('PUT', '/ferramentas/{id}', function ($p) {
        $id = path_int($p);
        return atualizar_ferramenta($id, v('schema_ferramenta'));
    });
    $r->add('DELETE', '/ferramentas/{id}', function ($p) {
        excluir_ferramenta(path_int($p));
        return no_content();
    });
    $r->add('POST', '/ferramentas/{id}/emprestar', function ($p) {
        $id = path_int($p);
        return emprestar($id, v('schema_emprestimo'));
    });
    $r->add('POST', '/ferramentas/{id}/devolver', fn($p) => devolver(path_int($p)));
    $r->add('POST', '/ferramentas/{id}/manutencao/iniciar', function ($p) {
        $id = path_int($p);
        return iniciar_manutencao($id, v('schema_manutencao_iniciar'));
    });
    $r->add('POST', '/ferramentas/{id}/manutencao/concluir', function ($p) {
        $id = path_int($p);
        return concluir_manutencao($id, v('schema_manutencao_concluir'));
    });
    $r->add('POST', '/ferramentas/{id}/baixar', fn($p) => baixar_ferramenta(path_int($p)));
    $r->add('GET', '/ferramentas/{id}/historico', fn($p) => historico_ferramenta(path_int($p)));

    return $r;
}

/** Caminho relativo a /api (suporta instalacao em subdiretorio). */
function api_path(): string
{
    $uri = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $uri = rawurldecode($uri);
    $pos = strpos($uri, '/api');
    $rest = $pos === false ? $uri : substr($uri, $pos + 4);
    if ($rest !== '' && $rest[0] !== '/') {
        return "\0"; // ex.: /apifoo -> nao encontrado
    }
    $rest = rtrim($rest, '/');
    return $rest === '' ? '/' : $rest;
}

function main(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    try {
        [$handler, $params, $auth] = build_router()->match($method, api_path());
        $write = !in_array($method, ['GET', 'HEAD'], true);
        if ($auth) {
            require_auth();
        }
        tx_begin($write);
        $result = $handler($params);
        tx_commit();
        if ($result instanceof RawResponse) {
            send_raw($result);
        } elseif ($result instanceof StatusResponse) {
            send_json($result->status, $result->data);
        } else {
            send_json(200, $result);
        }
    } catch (ApiError $e) {
        try {
            tx_rollback();
        } catch (Throwable) {
        }
        send_json($e->status, ['detail' => $e->detail], $e->headers);
    } catch (Throwable $e) {
        try {
            tx_rollback();
        } catch (Throwable) {
        }
        log_error(sprintf('Erro nao tratado em %s %s: %s in %s:%d%s%s', $method, api_path(), $e->getMessage(),
            $e->getFile(), $e->getLine(), PHP_EOL, $e->getTraceAsString()));
        send_json(500, ['detail' => 'Erro interno']);
    }
}

main();
