import sqlite3

from fastapi import APIRouter, Depends, HTTPException, Response

from ..db import get_db
from ..schemas import EmpresaIn, ParceiroIn, ProdutoIn
from ..services import contabil_service as cs
from ..services import nfe_service

router = APIRouter(tags=["cadastros"])


@router.get("/empresa")
def get_empresa(conn=Depends(get_db)):
    return nfe_service.obter_empresa(conn)


@router.put("/empresa")
def put_empresa(d: EmpresaIn, conn=Depends(get_db)):
    return nfe_service.atualizar_empresa(conn, d)


def _crud(prefix, table, nome, schema, cols, ref_tables):
    """Gera CRUD padrao. `cols`/`table` sao constantes internas; valores sempre parametrizados."""
    ins = f"INSERT INTO {table} ({', '.join(cols)}) VALUES ({', '.join('?' * len(cols))})"
    upd = f"UPDATE {table} SET {', '.join(c + '=?' for c in cols)} WHERE id=?"

    def vals(d):
        m = d.model_dump()
        return [m[c] for c in cols]

    @router.get(f"/{prefix}")
    def listar(conn=Depends(get_db)):
        return cs.rows(conn.execute(f"SELECT * FROM {table} ORDER BY id"))

    @router.post(f"/{prefix}", status_code=201)
    def criar(d: schema, conn=Depends(get_db)):
        try:
            cur = conn.execute(ins, vals(d))
        except sqlite3.IntegrityError:
            raise HTTPException(409, f"{nome} duplicado(a)")
        conn.commit()
        return cs.get_or_404(conn, table, cur.lastrowid, nome)

    @router.get(f"/{prefix}/{{id_}}")
    def obter(id_: int, conn=Depends(get_db)):
        return cs.get_or_404(conn, table, id_, nome)

    @router.put(f"/{prefix}/{{id_}}")
    def atualizar(id_: int, d: schema, conn=Depends(get_db)):
        cs.get_or_404(conn, table, id_, nome)
        try:
            conn.execute(upd, vals(d) + [id_])
        except sqlite3.IntegrityError:
            raise HTTPException(409, f"{nome} duplicado(a)")
        conn.commit()
        return cs.get_or_404(conn, table, id_, nome)

    @router.delete(f"/{prefix}/{{id_}}", status_code=204)
    def excluir(id_: int, conn=Depends(get_db)):
        cs.get_or_404(conn, table, id_, nome)
        for t, col in ref_tables:
            if conn.execute(f"SELECT 1 FROM {t} WHERE {col} = ? LIMIT 1", (id_,)).fetchone():
                raise HTTPException(409, f"{nome} referenciado(a) em {t}")
        conn.execute(f"DELETE FROM {table} WHERE id = ?", (id_,))
        conn.commit()
        return Response(status_code=204)


_crud("parceiros", "parceiros", "parceiro", ParceiroIn,
      ["tipo", "cpf_cnpj", "nome", "ie", "ind_ie_dest", "logradouro", "numero", "bairro", "cod_municipio",
       "municipio", "uf", "cep", "email"],
      [("titulos", "parceiro_id"), ("nfes", "parceiro_id")])
_crud("produtos", "produtos", "produto", ProdutoIn,
      ["codigo", "descricao", "ncm", "cfop", "unidade", "preco_cents", "cst_icms", "aliq_icms", "cst_pis",
       "aliq_pis", "cst_cofins", "aliq_cofins"],
      [("nfe_itens", "produto_id")])
