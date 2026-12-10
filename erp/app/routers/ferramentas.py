from typing import Optional

from fastapi import APIRouter, Depends, Query, Response

from ..db import get_db
from ..schemas import (ColaboradorIn, EmprestimoIn, FerramentaIn, ManutencaoConcluirIn, ManutencaoIniciarIn)
from ..services import ferramentas_service as fs

router = APIRouter(tags=["ferramentas"])
ISO = r"^[0-9]{4}-[0-9]{2}-[0-9]{2}$"
COMP = r"^[0-9]{4}-(0[1-9]|1[0-2])$"


@router.get("/colaboradores")
def listar_col(conn=Depends(get_db)):
    return fs.listar_colaboradores(conn)


@router.post("/colaboradores", status_code=201)
def criar_col(d: ColaboradorIn, conn=Depends(get_db)):
    return fs.criar_colaborador(conn, d)


@router.get("/colaboradores/{id_}")
def obter_col(id_: int, conn=Depends(get_db)):
    return fs.obter_colaborador(conn, id_)


@router.put("/colaboradores/{id_}")
def atualizar_col(id_: int, d: ColaboradorIn, conn=Depends(get_db)):
    return fs.atualizar_colaborador(conn, id_, d)


@router.delete("/colaboradores/{id_}", status_code=204)
def excluir_col(id_: int, conn=Depends(get_db)):
    fs.excluir_colaborador(conn, id_)
    return Response(status_code=204)


@router.get("/ferramentas")
def listar(data: Optional[str] = Query(None, pattern=ISO), conn=Depends(get_db)):
    return fs.listar_ferramentas(conn, data)


@router.post("/ferramentas", status_code=201)
def criar(d: FerramentaIn, conn=Depends(get_db)):
    return fs.criar_ferramenta(conn, d)


# Rotas estaticas ANTES de /ferramentas/{id_}
@router.get("/ferramentas/alertas/atrasadas")
def atrasadas(data: Optional[str] = Query(None, pattern=ISO), conn=Depends(get_db)):
    return fs.atrasadas(conn, data)


@router.post("/ferramentas/depreciacao")
def depreciacao(competencia: str = Query(..., pattern=COMP), conn=Depends(get_db)):
    return fs.depreciar(conn, competencia)


@router.get("/ferramentas/{id_}")
def obter(id_: int, conn=Depends(get_db)):
    return fs.obter_ferramenta(conn, id_)


@router.put("/ferramentas/{id_}")
def atualizar(id_: int, d: FerramentaIn, conn=Depends(get_db)):
    return fs.atualizar_ferramenta(conn, id_, d)


@router.delete("/ferramentas/{id_}", status_code=204)
def excluir(id_: int, conn=Depends(get_db)):
    fs.excluir_ferramenta(conn, id_)
    return Response(status_code=204)


@router.post("/ferramentas/{id_}/emprestar")
def emprestar(id_: int, d: EmprestimoIn, conn=Depends(get_db)):
    return fs.emprestar(conn, id_, d)


@router.post("/ferramentas/{id_}/devolver")
def devolver(id_: int, conn=Depends(get_db)):
    return fs.devolver(conn, id_)


@router.post("/ferramentas/{id_}/manutencao/iniciar")
def man_iniciar(id_: int, d: ManutencaoIniciarIn, conn=Depends(get_db)):
    return fs.iniciar_manutencao(conn, id_, d)


@router.post("/ferramentas/{id_}/manutencao/concluir")
def man_concluir(id_: int, d: ManutencaoConcluirIn, conn=Depends(get_db)):
    return fs.concluir_manutencao(conn, id_, d)


@router.post("/ferramentas/{id_}/baixar")
def baixar(id_: int, conn=Depends(get_db)):
    return fs.baixar(conn, id_)


@router.get("/ferramentas/{id_}/historico")
def historico(id_: int, conn=Depends(get_db)):
    return fs.historico(conn, id_)
