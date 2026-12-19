"""Controle de ferramentas: maquina de estados, emprestimos, manutencao e depreciacao linear."""
import calendar
import sqlite3
from datetime import date

from fastapi import HTTPException

from . import contabil_service as cs


def _hoje() -> str:
    return date.today().isoformat()


# ---------- colaboradores ----------
def _col(d):
    d["ativo"] = bool(d["ativo"])
    return d


def listar_colaboradores(conn):
    return [_col(d) for d in cs.rows(conn.execute("SELECT * FROM colaboradores ORDER BY nome, id"))]


def obter_colaborador(conn, id_):
    return _col(cs.get_or_404(conn, "colaboradores", id_, "colaborador"))


def criar_colaborador(conn, d):
    try:
        cur = conn.execute("INSERT INTO colaboradores (matricula, nome, ativo) VALUES (?,?,?)",
                           (d.matricula, d.nome, int(d.ativo)))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "matricula ja existe")
    conn.commit()
    return obter_colaborador(conn, cur.lastrowid)


def atualizar_colaborador(conn, id_, d):
    obter_colaborador(conn, id_)
    try:
        conn.execute("UPDATE colaboradores SET matricula=?, nome=?, ativo=? WHERE id=?",
                     (d.matricula, d.nome, int(d.ativo), id_))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "matricula ja existe")
    conn.commit()
    return obter_colaborador(conn, id_)


def excluir_colaborador(conn, id_):
    obter_colaborador(conn, id_)
    if conn.execute("SELECT 1 FROM emprestimos WHERE colaborador_id = ? LIMIT 1", (id_,)).fetchone():
        raise HTTPException(409, "colaborador possui historico de emprestimos")
    conn.execute("DELETE FROM colaboradores WHERE id = ?", (id_,))
    conn.commit()


# ---------- ferramentas ----------
def _acumulada(conn, id_) -> int:
    return conn.execute("SELECT COALESCE(SUM(valor_cents),0) FROM depreciacoes WHERE ferramenta_id = ?",
                        (id_,)).fetchone()[0]


def _atrasada(conn, id_, hoje) -> bool:
    return conn.execute(
        "SELECT 1 FROM emprestimos WHERE ferramenta_id = ? AND data_devolucao IS NULL AND previsao_devolucao < ?",
        (id_, hoje)).fetchone() is not None


def _enriquecer(conn, f, hoje=None):
    f["atrasada"] = _atrasada(conn, f["id"], hoje or _hoje())
    f["depreciacao_acumulada_cents"] = _acumulada(conn, f["id"])
    return f


def obter_ferramenta(conn, id_, hoje=None):
    return _enriquecer(conn, cs.get_or_404(conn, "ferramentas", id_, "ferramenta"), hoje)


def listar_ferramentas(conn, hoje=None):
    return [_enriquecer(conn, f, hoje) for f in cs.rows(conn.execute("SELECT * FROM ferramentas ORDER BY id"))]


def _check_cc(conn, cc):
    if cc is not None and conn.execute("SELECT 1 FROM centros_custo WHERE id = ?", (cc,)).fetchone() is None:
        raise HTTPException(422, f"centro de custo {cc} inexistente")


def criar_ferramenta(conn, d):
    _check_cc(conn, d.centro_custo_id)
    try:
        cur = conn.execute(
            "INSERT INTO ferramentas (codigo_patrimonial, descricao, centro_custo_id, valor_aquisicao_cents,"
            " valor_residual_cents, vida_util_meses, data_aquisicao) VALUES (?,?,?,?,?,?,?)",
            (d.codigo_patrimonial, d.descricao, d.centro_custo_id, d.valor_aquisicao_cents,
             d.valor_residual_cents, d.vida_util_meses, d.data_aquisicao))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "codigo patrimonial ja existe")
    conn.commit()
    return obter_ferramenta(conn, cur.lastrowid)


def atualizar_ferramenta(conn, id_, d):
    obter_ferramenta(conn, id_)
    _check_cc(conn, d.centro_custo_id)
    try:
        conn.execute(
            "UPDATE ferramentas SET codigo_patrimonial=?, descricao=?, centro_custo_id=?, valor_aquisicao_cents=?,"
            " valor_residual_cents=?, vida_util_meses=?, data_aquisicao=? WHERE id=?",
            (d.codigo_patrimonial, d.descricao, d.centro_custo_id, d.valor_aquisicao_cents,
             d.valor_residual_cents, d.vida_util_meses, d.data_aquisicao, id_))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "codigo patrimonial ja existe")
    conn.commit()
    return obter_ferramenta(conn, id_)


def excluir_ferramenta(conn, id_):
    f = obter_ferramenta(conn, id_)
    if f["status"] == "EMPRESTADA":
        raise HTTPException(409, "ferramenta emprestada nao pode ser excluida")
    for tabela in ("emprestimos", "manutencoes", "depreciacoes"):
        if conn.execute(f"SELECT 1 FROM {tabela} WHERE ferramenta_id = ? LIMIT 1", (id_,)).fetchone():
            raise HTTPException(409, f"ferramenta possui historico em {tabela}; use baixar")
    conn.execute("DELETE FROM ferramentas WHERE id = ?", (id_,))
    conn.commit()


# ---------- maquina de estados ----------
def _exigir_status(f, esperado: str, acao: str):
    if f["status"] != esperado:
        raise HTTPException(409, f"nao e possivel {acao}: ferramenta esta {f['status']} (esperado {esperado})")


def emprestar(conn, id_, d):
    f = obter_ferramenta(conn, id_)
    col = obter_colaborador(conn, d.colaborador_id)
    _exigir_status(f, "DISPONIVEL", "emprestar")
    if not col["ativo"]:
        raise HTTPException(409, "colaborador inativo")
    conn.execute("INSERT INTO emprestimos (ferramenta_id, colaborador_id, data_saida, previsao_devolucao, obs)"
                 " VALUES (?,?,?,?,?)", (id_, col["id"], _hoje(), d.previsao_devolucao, d.obs))
    conn.execute("UPDATE ferramentas SET status='EMPRESTADA' WHERE id=?", (id_,))
    conn.commit()
    return obter_ferramenta(conn, id_)


def devolver(conn, id_):
    f = obter_ferramenta(conn, id_)
    _exigir_status(f, "EMPRESTADA", "devolver")
    conn.execute("UPDATE emprestimos SET data_devolucao=? WHERE ferramenta_id=? AND data_devolucao IS NULL",
                 (_hoje(), id_))
    conn.execute("UPDATE ferramentas SET status='DISPONIVEL' WHERE id=?", (id_,))
    conn.commit()
    return obter_ferramenta(conn, id_)


def iniciar_manutencao(conn, id_, d):
    f = obter_ferramenta(conn, id_)
    _exigir_status(f, "DISPONIVEL", "iniciar manutencao")
    conn.execute("INSERT INTO manutencoes (ferramenta_id, data_inicio, descricao) VALUES (?,?,?)",
                 (id_, _hoje(), d.descricao))
    conn.execute("UPDATE ferramentas SET status='MANUTENCAO' WHERE id=?", (id_,))
    conn.commit()
    return obter_ferramenta(conn, id_)


def concluir_manutencao(conn, id_, d):
    f = obter_ferramenta(conn, id_)
    _exigir_status(f, "MANUTENCAO", "concluir manutencao")
    conn.execute("UPDATE manutencoes SET data_fim=?, custo_cents=? WHERE ferramenta_id=? AND data_fim IS NULL",
                 (_hoje(), d.custo_cents, id_))
    conn.execute("UPDATE ferramentas SET status='DISPONIVEL' WHERE id=?", (id_,))
    conn.commit()
    return obter_ferramenta(conn, id_)


def baixar(conn, id_):
    f = obter_ferramenta(conn, id_)
    if f["status"] in ("EMPRESTADA", "BAIXADA"):
        raise HTTPException(409, f"nao e possivel baixar ferramenta {f['status']}")
    if f["status"] == "MANUTENCAO":
        conn.execute("UPDATE manutencoes SET data_fim=? WHERE ferramenta_id=? AND data_fim IS NULL", (_hoje(), id_))
    conn.execute("UPDATE ferramentas SET status='BAIXADA' WHERE id=?", (id_,))
    conn.commit()
    return obter_ferramenta(conn, id_)


def historico(conn, id_):
    obter_ferramenta(conn, id_)
    q = lambda t, o: cs.rows(conn.execute(f"SELECT * FROM {t} WHERE ferramenta_id = ? ORDER BY {o}", (id_,)))
    return {"emprestimos": q("emprestimos", "id"), "manutencoes": q("manutencoes", "id"),
            "depreciacoes": q("depreciacoes", "competencia")}


def atrasadas(conn, hoje=None):
    hoje = hoje or _hoje()
    ids = conn.execute(
        "SELECT DISTINCT e.ferramenta_id AS fid FROM emprestimos e WHERE e.data_devolucao IS NULL"
        " AND e.previsao_devolucao < ? ORDER BY e.ferramenta_id", (hoje,)).fetchall()
    out = []
    for r in ids:
        f = obter_ferramenta(conn, r["fid"], hoje)
        e = conn.execute("SELECT * FROM emprestimos WHERE ferramenta_id = ? AND data_devolucao IS NULL",
                         (r["fid"],)).fetchone()
        f["emprestimo"] = dict(e)
        col = conn.execute("SELECT nome FROM colaboradores WHERE id = ?", (e["colaborador_id"],)).fetchone()
        f["colaborador_id"] = e["colaborador_id"]
        f["colaborador_nome"] = col["nome"] if col else None
        f["previsao_devolucao"] = e["previsao_devolucao"]
        out.append(f)
    return out


# ---------- depreciacao ----------
def _meses_entre(aquisicao: str, competencia: str) -> int:
    a, c = int(aquisicao[:4]) * 12 + int(aquisicao[5:7]), int(competencia[:4]) * 12 + int(competencia[5:7])
    return c - a


def depreciar(conn, competencia: str) -> dict:
    ano, mes = int(competencia[:4]), int(competencia[5:7])
    data_lanc = f"{competencia}-{calendar.monthrange(ano, mes)[1]:02d}"
    conta_desp = cs.conta_por_codigo(conn, cs.COD_DEPREC_DESP)
    conta_acum = cs.conta_por_codigo(conn, cs.COD_DEPREC_ACUM)
    gerados, ignoradas = [], 0
    for f in cs.rows(conn.execute("SELECT * FROM ferramentas WHERE status <> 'BAIXADA' ORDER BY id")):
        n = _meses_entre(f["data_aquisicao"], competencia)
        if n < 1 or n > f["vida_util_meses"]:
            continue
        if conn.execute("SELECT 1 FROM depreciacoes WHERE ferramenta_id=? AND competencia=?",
                        (f["id"], competencia)).fetchone():
            ignoradas += 1
            continue
        depreciavel = f["valor_aquisicao_cents"] - f["valor_residual_cents"]
        mensal = (2 * depreciavel + f["vida_util_meses"]) // (2 * f["vida_util_meses"])  # half-up
        saldo = depreciavel - _acumulada(conn, f["id"])  # nunca ultrapassa o valor depreciavel
        valor = saldo if n == f["vida_util_meses"] else min(mensal, saldo)  # ultimo mes leva o saldo
        if valor <= 0:
            continue
        lid = cs.criar_lancamento(conn, data_lanc, f"Depreciacao {competencia} - {f['codigo_patrimonial']}",
                                  "DEPREC", f["id"], [
            {"conta_id": conta_desp, "tipo": "D", "valor_cents": valor, "centro_custo_id": f["centro_custo_id"]},
            {"conta_id": conta_acum, "tipo": "C", "valor_cents": valor}])
        conn.execute("INSERT INTO depreciacoes (ferramenta_id, competencia, valor_cents, lancamento_id)"
                     " VALUES (?,?,?,?)", (f["id"], competencia, valor, lid))
        gerados.append({"ferramenta_id": f["id"], "valor_cents": valor, "lancamento_id": lid})
    conn.commit()
    return {"competencia": competencia, "gerados": gerados, "ja_existentes": ignoradas,
            "total_cents": sum(g["valor_cents"] for g in gerados)}
