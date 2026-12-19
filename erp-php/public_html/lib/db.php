<?php
/**
 * Acesso ao SQLite via PDO. Uma conexao por requisicao; SQL sempre parametrizado (prepared statements).
 * Esquema e plano de contas inicial identicos a versao Python (app/db.py).
 */
declare(strict_types=1);

defined('ERP_APP') || exit;

const SCHEMA_SQL = <<<'SQL'
CREATE TABLE IF NOT EXISTS empresa (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  cnpj TEXT NOT NULL DEFAULT '', ie TEXT NOT NULL DEFAULT '', razao_social TEXT NOT NULL DEFAULT '',
  nome_fantasia TEXT NOT NULL DEFAULT '', crt INTEGER NOT NULL DEFAULT 3,
  logradouro TEXT NOT NULL DEFAULT '', numero TEXT NOT NULL DEFAULT '', bairro TEXT NOT NULL DEFAULT '',
  cod_municipio TEXT NOT NULL DEFAULT '', municipio TEXT NOT NULL DEFAULT '', uf TEXT NOT NULL DEFAULT '',
  cep TEXT NOT NULL DEFAULT '', serie_nfe INTEGER NOT NULL DEFAULT 1, prox_numero_nfe INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS parceiros (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  tipo TEXT NOT NULL CHECK (tipo IN ('CLIENTE','FORNECEDOR','AMBOS')),
  cpf_cnpj TEXT NOT NULL UNIQUE, nome TEXT NOT NULL, ie TEXT NOT NULL DEFAULT '',
  ind_ie_dest INTEGER NOT NULL DEFAULT 9, logradouro TEXT NOT NULL DEFAULT '', numero TEXT NOT NULL DEFAULT '',
  bairro TEXT NOT NULL DEFAULT '', cod_municipio TEXT NOT NULL DEFAULT '', municipio TEXT NOT NULL DEFAULT '',
  uf TEXT NOT NULL DEFAULT '', cep TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '');
CREATE TABLE IF NOT EXISTS produtos (
  id INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT NOT NULL UNIQUE, descricao TEXT NOT NULL,
  ncm TEXT NOT NULL, cfop TEXT NOT NULL, unidade TEXT NOT NULL DEFAULT 'UN',
  preco_cents INTEGER NOT NULL CHECK (preco_cents >= 0),
  cst_icms TEXT NOT NULL DEFAULT '00', aliq_icms REAL NOT NULL DEFAULT 0,
  cst_pis TEXT NOT NULL DEFAULT '01', aliq_pis REAL NOT NULL DEFAULT 0,
  cst_cofins TEXT NOT NULL DEFAULT '01', aliq_cofins REAL NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS contas (
  id INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT NOT NULL UNIQUE, nome TEXT NOT NULL,
  tipo TEXT NOT NULL CHECK (tipo IN ('ATIVO','PASSIVO','PL','RECEITA','DEDUCAO','CUSTO','DESPESA')),
  natureza TEXT NOT NULL CHECK (natureza IN ('D','C')), analitica INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS centros_custo (
  id INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT NOT NULL UNIQUE, nome TEXT NOT NULL,
  ativo INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS lancamentos (
  id INTEGER PRIMARY KEY AUTOINCREMENT, data TEXT NOT NULL, historico TEXT NOT NULL DEFAULT '',
  origem TEXT NOT NULL DEFAULT 'MANUAL' CHECK (origem IN ('MANUAL','NFE','TITULO','DEPREC')), origem_id INTEGER);
CREATE TABLE IF NOT EXISTS partidas (
  id INTEGER PRIMARY KEY AUTOINCREMENT, lancamento_id INTEGER NOT NULL REFERENCES lancamentos(id),
  conta_id INTEGER NOT NULL REFERENCES contas(id), centro_custo_id INTEGER REFERENCES centros_custo(id),
  tipo TEXT NOT NULL CHECK (tipo IN ('D','C')), valor_cents INTEGER NOT NULL CHECK (valor_cents > 0));
CREATE TABLE IF NOT EXISTS nfes (
  id INTEGER PRIMARY KEY AUTOINCREMENT, numero INTEGER NOT NULL, serie INTEGER NOT NULL,
  chave TEXT NOT NULL UNIQUE, dh_emi TEXT NOT NULL, parceiro_id INTEGER NOT NULL REFERENCES parceiros(id),
  natureza_op TEXT NOT NULL, valor_total_cents INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'GERADA' CHECK (status IN ('GERADA','CANCELADA')), xml TEXT NOT NULL);
CREATE UNIQUE INDEX IF NOT EXISTS ux_nfes_serie_numero ON nfes (serie, numero);
CREATE TABLE IF NOT EXISTS nfe_itens (
  id INTEGER PRIMARY KEY AUTOINCREMENT, nfe_id INTEGER NOT NULL REFERENCES nfes(id),
  produto_id INTEGER NOT NULL REFERENCES produtos(id), qtd REAL NOT NULL,
  valor_unit_cents INTEGER NOT NULL, valor_cents INTEGER NOT NULL,
  icms_base_cents INTEGER NOT NULL DEFAULT 0, icms_valor_cents INTEGER NOT NULL DEFAULT 0,
  pis_base_cents INTEGER NOT NULL DEFAULT 0, pis_valor_cents INTEGER NOT NULL DEFAULT 0,
  cofins_base_cents INTEGER NOT NULL DEFAULT 0, cofins_valor_cents INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS titulos (
  id INTEGER PRIMARY KEY AUTOINCREMENT, tipo TEXT NOT NULL CHECK (tipo IN ('PAGAR','RECEBER')),
  parceiro_id INTEGER NOT NULL REFERENCES parceiros(id), descricao TEXT NOT NULL DEFAULT '',
  valor_cents INTEGER NOT NULL CHECK (valor_cents > 0), vencimento TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'ABERTO' CHECK (status IN ('ABERTO','PAGO','CANCELADO')),
  data_pagamento TEXT, conta_contrapartida_id INTEGER REFERENCES contas(id),
  nfe_id INTEGER REFERENCES nfes(id));
CREATE TABLE IF NOT EXISTS colaboradores (
  id INTEGER PRIMARY KEY AUTOINCREMENT, matricula TEXT NOT NULL UNIQUE, nome TEXT NOT NULL,
  ativo INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS ferramentas (
  id INTEGER PRIMARY KEY AUTOINCREMENT, codigo_patrimonial TEXT NOT NULL UNIQUE, descricao TEXT NOT NULL,
  centro_custo_id INTEGER REFERENCES centros_custo(id), valor_aquisicao_cents INTEGER NOT NULL,
  valor_residual_cents INTEGER NOT NULL DEFAULT 0, vida_util_meses INTEGER NOT NULL,
  data_aquisicao TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'DISPONIVEL' CHECK (status IN ('DISPONIVEL','EMPRESTADA','MANUTENCAO','BAIXADA')));
CREATE TABLE IF NOT EXISTS emprestimos (
  id INTEGER PRIMARY KEY AUTOINCREMENT, ferramenta_id INTEGER NOT NULL REFERENCES ferramentas(id),
  colaborador_id INTEGER NOT NULL REFERENCES colaboradores(id), data_saida TEXT NOT NULL,
  previsao_devolucao TEXT NOT NULL, data_devolucao TEXT, obs TEXT NOT NULL DEFAULT '');
CREATE TABLE IF NOT EXISTS manutencoes (
  id INTEGER PRIMARY KEY AUTOINCREMENT, ferramenta_id INTEGER NOT NULL REFERENCES ferramentas(id),
  data_inicio TEXT NOT NULL, data_fim TEXT, descricao TEXT NOT NULL DEFAULT '',
  custo_cents INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS depreciacoes (
  id INTEGER PRIMARY KEY AUTOINCREMENT, ferramenta_id INTEGER NOT NULL REFERENCES ferramentas(id),
  competencia TEXT NOT NULL, valor_cents INTEGER NOT NULL,
  lancamento_id INTEGER NOT NULL REFERENCES lancamentos(id), UNIQUE (ferramenta_id, competencia));
CREATE TABLE IF NOT EXISTS login_falhas (
  id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL, ts REAL NOT NULL);
CREATE INDEX IF NOT EXISTS ix_login_falhas_ip_ts ON login_falhas (ip, ts);
SQL;

// (codigo, nome, tipo, natureza)
const SEED_CONTAS = [
    ['1.1.01', 'Caixa', 'ATIVO', 'D'],
    ['1.1.02', 'Bancos', 'ATIVO', 'D'],
    ['1.1.03', 'Clientes', 'ATIVO', 'D'],
    ['1.2.01', 'Ferramentas (Imobilizado)', 'ATIVO', 'D'],
    ['1.2.02', 'Depreciação acumulada', 'ATIVO', 'C'],
    ['2.1.01', 'Fornecedores', 'PASSIVO', 'C'],
    ['2.1.02', 'Impostos a recolher', 'PASSIVO', 'C'],
    ['3.1.01', 'Capital social', 'PL', 'C'],
    ['4.1.01', 'Receita de vendas', 'RECEITA', 'C'],
    ['4.2.01', 'Deduções (ICMS/PIS/COFINS)', 'DEDUCAO', 'D'],
    ['5.1.01', 'CMV', 'CUSTO', 'D'],
    ['6.1.01', 'Despesas gerais', 'DESPESA', 'D'],
    ['6.1.02', 'Despesa de depreciação', 'DESPESA', 'D'],
];

const SCHEMA_VERSION = 1;

/** Diretorio de dados (banco, sessoes, logs, config). ERP_DATA_DIR permite sobrescrever (testes). */
function erp_data_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $env = getenv('ERP_DATA_DIR');
    if ($env !== false && $env !== '') {
        return $dir = rtrim($env, '/');
    }
    // Endurecimento opcional: se existir uma pasta "erp-data" AO LADO de public_html (fora da raiz web),
    // ela e usada no lugar de public_html/data.
    $fora = dirname(__DIR__, 2) . '/erp-data';
    if (is_dir($fora) && is_writable($fora)) {
        return $dir = $fora;
    }
    return $dir = dirname(__DIR__) . '/data';
}

function ensure_data_dir(): string
{
    $dir = erp_data_dir();
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("nao foi possivel criar o diretorio de dados $dir");
        }
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
    return $dir;
}

function db_path(): string
{
    return ensure_data_dir() . '/erp.sqlite';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . db_path(), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA foreign_keys = ON');
    init_db($pdo);
    return $pdo;
}

function init_db(PDO $pdo): void
{
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() >= SCHEMA_VERSION) {
        return;
    }
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < SCHEMA_VERSION) {
            $pdo->exec(SCHEMA_SQL);
            $pdo->exec('INSERT OR IGNORE INTO empresa (id) VALUES (1)');
            if ((int)$pdo->query('SELECT COUNT(*) FROM contas')->fetchColumn() === 0) {
                $st = $pdo->prepare('INSERT INTO contas (codigo, nome, tipo, natureza, analitica) VALUES (?,?,?,?,1)');
                foreach (SEED_CONTAS as $c) {
                    $st->execute($c);
                }
            }
            $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

/** Executa SQL parametrizado e retorna o statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $vals = [];
    foreach (array_values($params) as $v) {
        // float: representacao decimal mais curta (round-trip), como o Python
        $vals[] = is_float($v) ? float_repr($v) : (is_bool($v) ? (int)$v : $v);
    }
    $st->execute($vals);
    return $st;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function q_one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function q_val(string $sql, array $params = []): mixed
{
    $r = q($sql, $params)->fetchColumn();
    return $r === false ? null : $r;
}

function last_id(): int
{
    return (int)db()->lastInsertId();
}

function is_integrity_error(PDOException $e): bool
{
    // SQLSTATE 23000 = violacao de restricao (UNIQUE, CHECK, FK)
    return $e->getCode() === '23000' || str_contains($e->getMessage(), 'constraint failed');
}

function float_repr(float $f): string
{
    $prev = ini_set('serialize_precision', '-1');
    $s = var_export($f, true);
    ini_set('serialize_precision', (string)$prev);
    return $s;
}

// Transacao por requisicao: escritas usam BEGIN IMMEDIATE (serializa emissao/numeracao entre processos).
function &tx_state(): bool
{
    static $open = false;
    return $open;
}

function tx_begin(bool $write): void
{
    $open = &tx_state();
    if (!$open) {
        db()->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        $open = true;
    }
}

function tx_commit(): void
{
    $open = &tx_state();
    if ($open) {
        db()->exec('COMMIT');
        $open = false;
    }
}

function tx_rollback(): void
{
    $open = &tx_state();
    if ($open) {
        $open = false;
        db()->exec('ROLLBACK');
    }
}
