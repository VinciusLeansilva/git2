from typing import Optional

from fastapi import APIRouter, Depends, Query, Response

from ..db import get_db
from ..schemas import BaixaIn, CentroCustoIn, ContaIn, LancamentoIn, TituloIn
from ..services import contabil_service as cs
from .. import schemas

router = APIRouter(tags=["contabil"])
ISO = r"^[0-9]{4}-[0-9]{2}-[0-9]{2}$"


@router.get("/contas")
def listar_contas(conn=Depends(get_db)):
    return cs.listar_contas(conn)


@router.post("/contas", status_code=201)
def criar_conta(d: ContaIn, conn=Depends(get_db)):
    r = cs.criar_conta(conn, d)
    conn.commit()
    return r


@router.get("/contas/{id_}")
def obter_conta(id_: int, conn=Depends(get_db)):
    return cs.obter_conta(conn, id_)


@router.put("/contas/{id_}")
def atualizar_conta(id_: int, d: ContaIn, conn=Depends(get_db)):
    r = cs.atualizar_conta(conn, id_, d)
    conn.commit()
    return r


@router.delete("/contas/{id_}", status_code=204)
def excluir_conta(id_: int, conn=Depends(get_db)):
    cs.excluir_conta(conn, id_)
    conn.commit()
    return Response(status_code=204)


@router.get("/centros-custo")
def listar_cc(conn=Depends(get_db)):
    return cs.listar_cc(conn)


@router.post("/centros-custo", status_code=201)
def criar_cc(d: CentroCustoIn, conn=Depends(get_db)):
    r = cs.criar_cc(conn, d)
    conn.commit()
    return r


@router.get("/centros-custo/{id_}")
def obter_cc(id_: int, conn=Depends(get_db)):
    return cs.obter_cc(conn, id_)


@router.put("/centros-custo/{id_}")
def atualizar_cc(id_: int, d: CentroCustoIn, conn=Depends(get_db)):
    r = cs.atualizar_cc(conn, id_, d)
    conn.commit()
    return r


@router.delete("/centros-custo/{id_}", status_code=204)
def excluir_cc(id_: int, conn=Depends(get_db)):
    cs.excluir_cc(conn, id_)
    conn.commit()
    return Response(status_code=204)


@router.get("/lancamentos")
def listar_lancamentos(inicio: Optional[str] = Query(None, pattern=ISO), fim: Optional[str] = Query(None, pattern=ISO),
                       conn=Depends(get_db)):
    return cs.listar_lancamentos(conn, inicio, fim)


@router.post("/lancamentos", status_code=201)
def criar_lancamento(d: LancamentoIn, conn=Depends(get_db)):
    return cs.criar_lancamento_manual(conn, d)


@router.get("/lancamentos/{id_}")
def obter_lancamento(id_: int, conn=Depends(get_db)):
    return cs.obter_lancamento(conn, id_)


@router.get("/titulos")
def listar_titulos(tipo: Optional[str] = Query(None, pattern="^(PAGAR|RECEBER)$"),
                   status: Optional[str] = Query(None, pattern="^(ABERTO|PAGO|CANCELADO)$"), conn=Depends(get_db)):
    return cs.listar_titulos(conn, tipo, status)


@router.post("/titulos", status_code=201)
def criar_titulo(d: TituloIn, conn=Depends(get_db)):
    return cs.criar_titulo(conn, d)


@router.post("/titulos/{id_}/baixar")
def baixar_titulo(id_: int, d: BaixaIn, conn=Depends(get_db)):
    return cs.baixar_titulo(conn, id_, d)


@router.post("/titulos/{id_}/cancelar")
def cancelar_titulo(id_: int, conn=Depends(get_db)):
    return cs.cancelar_titulo(conn, id_)


@router.get("/relatorios/balancete")
def balancete(inicio: Optional[str] = Query(None, pattern=ISO), fim: Optional[str] = Query(None, pattern=ISO),
              conn=Depends(get_db)):
    return cs.balancete(conn, inicio, fim)


@router.get("/relatorios/dre")
def dre(inicio: Optional[str] = Query(None, pattern=ISO), fim: Optional[str] = Query(None, pattern=ISO),
        centro_custo_id: Optional[int] = None, conn=Depends(get_db)):
    return cs.dre(conn, inicio, fim, centro_custo_id)
