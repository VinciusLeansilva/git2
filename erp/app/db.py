"""Acesso ao SQLite (stdlib). Uma conexao por requisicao; SQL sempre parametrizado."""
import os
import sqlite3
import threading

SCHEMA = """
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
"""

# (codigo, nome, tipo, natureza)
SEED_CONTAS = [
    ("1.1.01", "Caixa", "ATIVO", "D"),
    ("1.1.02", "Bancos", "ATIVO", "D"),
    ("1.1.03", "Clientes", "ATIVO", "D"),
    ("1.2.01", "Ferramentas (Imobilizado)", "ATIVO", "D"),
    ("1.2.02", "Depreciação acumulada", "ATIVO", "C"),
    ("2.1.01", "Fornecedores", "PASSIVO", "C"),
    ("2.1.02", "Impostos a recolher", "PASSIVO", "C"),
    ("3.1.01", "Capital social", "PL", "C"),
    ("4.1.01", "Receita de vendas", "RECEITA", "C"),
    ("4.2.01", "Deduções (ICMS/PIS/COFINS)", "DEDUCAO", "D"),
    ("5.1.01", "CMV", "CUSTO", "D"),
    ("6.1.01", "Despesas gerais", "DESPESA", "D"),
    ("6.1.02", "Despesa de depreciação", "DESPESA", "D"),
]

_lock = threading.Lock()
_inicializados: set[str] = set()


def db_path() -> str:
    return os.environ.get("ERP_DB", "erp.db")


def init_db(conn: sqlite3.Connection) -> None:
    conn.executescript(SCHEMA)
    conn.execute("INSERT OR IGNORE INTO empresa (id) VALUES (1)")
    if conn.execute("SELECT COUNT(*) FROM contas").fetchone()[0] == 0:
        conn.executemany(
            "INSERT INTO contas (codigo, nome, tipo, natureza, analitica) VALUES (?,?,?,?,1)", SEED_CONTAS)
    conn.commit()


def connect() -> sqlite3.Connection:
    path = db_path()
    # check_same_thread=False: FastAPI pode abrir a conexao (dependencia) e usa-la
    # (endpoint sync) em threads diferentes do threadpool; cada request tem sua propria conexao.
    conn = sqlite3.connect(path, check_same_thread=False, timeout=10)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    with _lock:
        if path not in _inicializados:
            init_db(conn)
            _inicializados.add(path)
    return conn


def get_db():
    """Dependencia FastAPI: commit no sucesso, rollback em qualquer excecao."""
    conn = connect()
    try:
        yield conn
        conn.commit()
    except BaseException:
        conn.rollback()
        raise
    finally:
        conn.close()
