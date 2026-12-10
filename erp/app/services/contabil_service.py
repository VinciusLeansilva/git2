"""Regras de controladoria: plano de contas, partidas dobradas, titulos e relatorios."""
import sqlite3
from fastapi import HTTPException

COD_CAIXA, COD_BANCOS, COD_CLIENTES = "1.1.01", "1.1.02", "1.1.03"
COD_FORNECEDORES, COD_IMPOSTOS = "2.1.01", "2.1.02"
COD_RECEITA, COD_DEDUCOES = "4.1.01", "4.2.01"
COD_DEPREC_ACUM, COD_DEPREC_DESP = "1.2.02", "6.1.02"


def rows(cur) -> list[dict]:
    return [dict(r) for r in cur.fetchall()]


def get_or_404(conn, table: str, id_: int, nome: str) -> dict:
    # table e sempre uma constante interna (nunca entrada do usuario)
    r = conn.execute(f"SELECT * FROM {table} WHERE id = ?", (id_,)).fetchone()
    if r is None:
        raise HTTPException(404, f"{nome} nao encontrado(a)")
    return dict(r)


def conta_por_codigo(conn, codigo: str) -> int:
    r = conn.execute("SELECT id FROM contas WHERE codigo = ?", (codigo,)).fetchone()
    if r is None:
        raise HTTPException(409, f"conta {codigo} nao existe no plano de contas")
    return r["id"]


# ---------- contas / centros de custo ----------
def _conta_out(d):
    d["analitica"] = bool(d["analitica"])
    return d


def listar_contas(conn):
    return [_conta_out(d) for d in rows(conn.execute("SELECT * FROM contas ORDER BY codigo"))]


def obter_conta(conn, id_):
    return _conta_out(get_or_404(conn, "contas", id_, "conta"))


def criar_conta(conn, d):
    try:
        cur = conn.execute("INSERT INTO contas (codigo, nome, tipo, natureza, analitica) VALUES (?,?,?,?,?)",
                           (d.codigo, d.nome, d.tipo, d.natureza, int(d.analitica)))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "codigo de conta ja existe")
    return obter_conta(conn, cur.lastrowid)


def atualizar_conta(conn, id_, d):
    obter_conta(conn, id_)
    try:
        conn.execute("UPDATE contas SET codigo=?, nome=?, tipo=?, natureza=?, analitica=? WHERE id=?",
                     (d.codigo, d.nome, d.tipo, d.natureza, int(d.analitica), id_))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "codigo de conta ja existe")
    return obter_conta(conn, id_)


def excluir_conta(conn, id_):
    obter_conta(conn, id_)
    if conn.execute("SELECT 1 FROM partidas WHERE conta_id = ? LIMIT 1", (id_,)).fetchone():
        raise HTTPException(409, "conta possui lancamentos")
    conn.execute("DELETE FROM contas WHERE id = ?", (id_,))


def _cc_out(d):
    d["ativo"] = bool(d["ativo"])
    return d


def listar_cc(conn):
    return [_cc_out(d) for d in rows(conn.execute("SELECT * FROM centros_custo ORDER BY codigo"))]


def obter_cc(conn, id_):
    return _cc_out(get_or_404(conn, "centros_custo", id_, "centro de custo"))


def criar_cc(conn, d):
    try:
        cur = conn.execute("INSERT INTO centros_custo (codigo, nome, ativo) VALUES (?,?,?)",
                           (d.codigo, d.nome, int(d.ativo)))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "codigo de centro de custo ja existe")
    return obter_cc(conn, cur.lastrowid)


def atualizar_cc(conn, id_, d):
    obter_cc(conn, id_)
    try:
        conn.execute("UPDATE centros_custo SET codigo=?, nome=?, ativo=? WHERE id=?",
                     (d.codigo, d.nome, int(d.ativo), id_))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "codigo de centro de custo ja existe")
    return obter_cc(conn, id_)


def excluir_cc(conn, id_):
    obter_cc(conn, id_)
    usado = conn.execute("SELECT 1 FROM partidas WHERE centro_custo_id = ? UNION ALL "
                         "SELECT 1 FROM ferramentas WHERE centro_custo_id = ? LIMIT 1", (id_, id_)).fetchone()
    if usado:
        raise HTTPException(409, "centro de custo em uso")
    conn.execute("DELETE FROM centros_custo WHERE id = ?", (id_,))


# ---------- lancamentos ----------
def criar_lancamento(conn, data, historico, origem, origem_id, partidas) -> int:
    """Cria lancamento + partidas na transacao corrente (quem chama faz o commit).

    `partidas`: lista de dicts {conta_id, tipo, valor_cents, centro_custo_id?}.
    """
    if len(partidas) < 2:
        raise HTTPException(422, "lancamento exige ao menos 2 partidas")
    deb = sum(p["valor_cents"] for p in partidas if p["tipo"] == "D")
    cred = sum(p["valor_cents"] for p in partidas if p["tipo"] == "C")
    if deb != cred:
        raise HTTPException(422, f"partidas desbalanceadas: D={deb} C={cred}")
    for p in partidas:
        if p["valor_cents"] <= 0:
            raise HTTPException(422, "valor da partida deve ser positivo")
        c = conn.execute("SELECT analitica FROM contas WHERE id = ?", (p["conta_id"],)).fetchone()
        if c is None:
            raise HTTPException(422, f"conta {p['conta_id']} inexistente")
        if not c["analitica"]:
            raise HTTPException(422, f"conta {p['conta_id']} e sintetica; use contas analiticas")
        cc = p.get("centro_custo_id")
        if cc is not None and conn.execute("SELECT 1 FROM centros_custo WHERE id = ?", (cc,)).fetchone() is None:
            raise HTTPException(422, f"centro de custo {cc} inexistente")
    cur = conn.execute("INSERT INTO lancamentos (data, historico, origem, origem_id) VALUES (?,?,?,?)",
                       (data, historico, origem, origem_id))
    lid = cur.lastrowid
    conn.executemany(
        "INSERT INTO partidas (lancamento_id, conta_id, centro_custo_id, tipo, valor_cents) VALUES (?,?,?,?,?)",
        [(lid, p["conta_id"], p.get("centro_custo_id"), p["tipo"], p["valor_cents"]) for p in partidas])
    return lid


def obter_lancamento(conn, id_) -> dict:
    l = get_or_404(conn, "lancamentos", id_, "lancamento")
    l["partidas"] = rows(conn.execute("SELECT * FROM partidas WHERE lancamento_id = ? ORDER BY id", (id_,)))
    return l


def criar_lancamento_manual(conn, d) -> dict:
    lid = criar_lancamento(conn, d.data, d.historico, "MANUAL", None, [p.model_dump() for p in d.partidas])
    conn.commit()
    return obter_lancamento(conn, lid)


def listar_lancamentos(conn, inicio=None, fim=None):
    sql, params = "SELECT id FROM lancamentos WHERE 1=1", []
    if inicio:
        sql += " AND data >= ?"
        params.append(inicio)
    if fim:
        sql += " AND data <= ?"
        params.append(fim)
    sql += " ORDER BY data, id"
    return [obter_lancamento(conn, r["id"]) for r in conn.execute(sql, params).fetchall()]


# ---------- titulos ----------
def obter_titulo(conn, id_):
    return get_or_404(conn, "titulos", id_, "titulo")


def listar_titulos(conn, tipo=None, status=None):
    sql, params = "SELECT * FROM titulos WHERE 1=1", []
    if tipo:
        sql += " AND tipo = ?"
        params.append(tipo)
    if status:
        sql += " AND status = ?"
        params.append(status)
    return rows(conn.execute(sql + " ORDER BY vencimento, id", params))


def criar_titulo(conn, d, nfe_id=None) -> dict:
    get_or_404(conn, "parceiros", d.parceiro_id, "parceiro")
    if d.conta_contrapartida_id is not None:
        get_or_404(conn, "contas", d.conta_contrapartida_id, "conta")
    cur = conn.execute(
        "INSERT INTO titulos (tipo, parceiro_id, descricao, valor_cents, vencimento, conta_contrapartida_id, nfe_id)"
        " VALUES (?,?,?,?,?,?,?)",
        (d.tipo, d.parceiro_id, d.descricao, d.valor_cents, d.vencimento, d.conta_contrapartida_id, nfe_id))
    conn.commit()
    return obter_titulo(conn, cur.lastrowid)


def baixar_titulo(conn, id_, d) -> dict:
    t = obter_titulo(conn, id_)
    if t["status"] != "ABERTO":
        raise HTTPException(409, f"titulo esta {t['status']}; so titulos ABERTO podem ser baixados")
    permitidas = {conta_por_codigo(conn, COD_CAIXA), conta_por_codigo(conn, COD_BANCOS)}
    if d.conta_id not in permitidas:
        raise HTTPException(422, "conta de baixa deve ser Caixa ou Bancos")
    contra = t["conta_contrapartida_id"] or conta_por_codigo(
        conn, COD_CLIENTES if t["tipo"] == "RECEBER" else COD_FORNECEDORES)
    if t["tipo"] == "RECEBER":
        partidas = [{"conta_id": d.conta_id, "tipo": "D", "valor_cents": t["valor_cents"]},
                    {"conta_id": contra, "tipo": "C", "valor_cents": t["valor_cents"]}]
    else:
        partidas = [{"conta_id": contra, "tipo": "D", "valor_cents": t["valor_cents"]},
                    {"conta_id": d.conta_id, "tipo": "C", "valor_cents": t["valor_cents"]}]
    criar_lancamento(conn, d.data_pagamento, f"Baixa titulo {id_}: {t['descricao']}", "TITULO", id_, partidas)
    conn.execute("UPDATE titulos SET status='PAGO', data_pagamento=?, conta_contrapartida_id=? WHERE id=?",
                 (d.data_pagamento, contra, id_))
    conn.commit()
    return obter_titulo(conn, id_)


def cancelar_titulo(conn, id_) -> dict:
    t = obter_titulo(conn, id_)
    if t["status"] != "ABERTO":
        raise HTTPException(409, f"titulo esta {t['status']}; so titulos ABERTO podem ser cancelados")
    conn.execute("UPDATE titulos SET status='CANCELADO' WHERE id=?", (id_,))
    conn.commit()
    return obter_titulo(conn, id_)


# ---------- relatorios ----------
def _movimento(conn, inicio, fim, cc=None):
    """Retorna {conta_id: [deb_antes, cred_antes, deb_periodo, cred_periodo]}."""
    ini = inicio or "0000-01-01"
    f = fim or "9999-12-31"
    sql = ("SELECT p.conta_id,"
           " COALESCE(SUM(CASE WHEN l.data < ? AND p.tipo='D' THEN p.valor_cents END),0) da,"
           " COALESCE(SUM(CASE WHEN l.data < ? AND p.tipo='C' THEN p.valor_cents END),0) ca,"
           " COALESCE(SUM(CASE WHEN l.data >= ? AND l.data <= ? AND p.tipo='D' THEN p.valor_cents END),0) dp,"
           " COALESCE(SUM(CASE WHEN l.data >= ? AND l.data <= ? AND p.tipo='C' THEN p.valor_cents END),0) cp"
           " FROM partidas p JOIN lancamentos l ON l.id = p.lancamento_id WHERE 1=1")
    params = [ini, ini, ini, f, ini, f]
    if cc is not None:
        sql += " AND p.centro_custo_id = ?"
        params.append(cc)
    sql += " GROUP BY p.conta_id"
    return {r["conta_id"]: (r["da"], r["ca"], r["dp"], r["cp"]) for r in conn.execute(sql, params)}


def balancete(conn, inicio=None, fim=None) -> dict:
    mov = _movimento(conn, inicio, fim)
    out, td, tc = [], 0, 0
    for c in rows(conn.execute("SELECT * FROM contas WHERE analitica = 1 ORDER BY codigo")):
        da, ca, dp, cp = mov.get(c["id"], (0, 0, 0, 0))
        if not (da or ca or dp or cp):
            continue
        sinal = 1 if c["natureza"] == "D" else -1
        anterior = sinal * (da - ca)
        final = anterior + sinal * (dp - cp)
        out.append({"conta_id": c["id"], "codigo": c["codigo"], "nome": c["nome"], "natureza": c["natureza"],
                    "saldo_anterior_cents": anterior, "debitos_cents": dp, "creditos_cents": cp,
                    "saldo_final_cents": final})
        td += dp
        tc += cp
    return {"inicio": inicio, "fim": fim, "contas": out, "total_debitos_cents": td, "total_creditos_cents": tc}


def dre(conn, inicio=None, fim=None, centro_custo_id=None) -> dict:
    mov = _movimento(conn, inicio, fim, centro_custo_id)
    tot = {"RECEITA": 0, "DEDUCAO": 0, "CUSTO": 0, "DESPESA": 0}
    for c in rows(conn.execute("SELECT id, tipo, natureza FROM contas WHERE tipo IN ('RECEITA','DEDUCAO','CUSTO','DESPESA')")):
        _, _, dp, cp = mov.get(c["id"], (0, 0, 0, 0))
        tot[c["tipo"]] += (cp - dp) if c["natureza"] == "C" else (dp - cp)
    liquida = tot["RECEITA"] - tot["DEDUCAO"]
    bruto = liquida - tot["CUSTO"]
    return {"inicio": inicio, "fim": fim, "centro_custo_id": centro_custo_id,
            "receita_bruta_cents": tot["RECEITA"], "deducoes_cents": tot["DEDUCAO"],
            "receita_liquida_cents": liquida, "custos_cents": tot["CUSTO"], "lucro_bruto_cents": bruto,
            "despesas_cents": tot["DESPESA"], "resultado_cents": bruto - tot["DESPESA"]}
